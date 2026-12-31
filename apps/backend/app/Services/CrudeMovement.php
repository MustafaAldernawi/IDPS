<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Crude receipts, tank transfers and tank measurements. Balances are always derived from
 * approved records, never stored, so corrections and late entries cannot leave them stale.
 */
class CrudeMovement
{
    public const TABLES = ['crude-receipts' => 'crude_receipts', 'tank-transfers' => 'tank_transfers', 'tank-measurements' => 'tank_measurements'];

    private const TIMEZONE = 'Africa/Tripoli';

    /** @return array<string, mixed> */
    public static function rules(string $resource): array
    {
        $quantity = 'regex:/^\d{1,14}(\.\d{1,6})?$/';

        return [
            'facility_id' => 'required|uuid|exists:facilities,id',
            'tank_id' => 'required|uuid|exists:tanks,id',
            'occurred_at' => 'required|date|before_or_equal:now',
            'quantity' => $resource === 'tank-measurements' ? ['required', $quantity] : ['required', $quantity, 'numeric', 'gt:0'],
            'source_reference' => 'required|string|max:500',
            'notes' => 'nullable|string|max:2000',
            'replaces_id' => 'nullable|uuid',
        ] + match ($resource) {
            'crude-receipts' => [
                'crude_id' => 'required|uuid|exists:crude_catalog,id',
                'source_name' => 'required|string|max:255',
                'transport_mode' => 'required|in:sea,pipeline',
                'carrier_name' => 'required|string|max:255',
                'carrier_quantity' => ['nullable', $quantity, 'numeric', 'gt:0'],
            ],
            'tank-transfers' => [
                'destination_kind' => 'required|in:unit,utility,tank',
                'to_tank_id' => 'nullable|required_if:destination_kind,tank|prohibited_unless:destination_kind,tank|uuid|different:tank_id|exists:tanks,id',
                'destination_unit_id' => 'nullable|required_if:destination_kind,unit|prohibited_unless:destination_kind,unit|uuid|exists:refinery_units,id',
                'utility_name' => 'nullable|required_if:destination_kind,utility|prohibited_unless:destination_kind,utility|string|max:255',
            ],
            default => [],
        };
    }

    /**
     * Check the tanks and fill what follows from them. Runs in the caller's transaction; the
     * tank rows stay locked so their unit and crude cannot change underneath the record.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function prepare(array $data): array
    {
        $ids = array_values(array_filter([$data['tank_id'], $data['to_tank_id'] ?? null]));
        $tanks = DB::table('tanks')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($tanks as $tank) {
            abort_unless($tank->facility_id === $data['facility_id'], 422, 'الخزان لا يتبع المرفق المختار.');
            abort_unless((bool) $tank->active, 422, 'الخزان معطّل: '.$tank->name_ar);
        }
        $tank = $tanks[$data['tank_id']];
        abort_if(isset($data['crude_id']) && $data['crude_id'] !== $tank->crude_id, 422, 'نوع الخام لا يطابق الخام المخصص لهذا الخزان.');
        if (! empty($data['to_tank_id'])) {
            $to = $tanks[$data['to_tank_id']];
            abort_unless($to->crude_id === $tank->crude_id && $to->unit_code === $tank->unit_code, 422, 'النقل متاح فقط بين خزانين لهما نفس الخام ونفس وحدة القياس.');
        }
        if (! empty($data['destination_unit_id'])) {
            abort_unless(DB::table('refinery_units')->where('id', $data['destination_unit_id'])->where('facility_id', $data['facility_id'])->exists(), 422, 'الوحدة لا تتبع المرفق المختار.');
        }
        $time = CarbonImmutable::parse($data['occurred_at']);
        $local = $time->setTimezone(self::TIMEZONE);

        return ['occurred_at' => $time->utc()->format('Y-m-d H:i:s.u'), 'period_month' => $local->format('Y-m'), 'business_date' => $local->format('Y-m-d'), 'unit_code' => $tank->unit_code, 'available_at' => now('UTC')->format('Y-m-d H:i:s.u')] + $data;
    }

    /** The same movement approved twice would be counted twice. */
    public static function ensureNotRepeated(string $table, object $row, ?object $original): void
    {
        DB::table('tanks')->whereIn('id', array_filter([$row->tank_id, $row->to_tank_id ?? null]))->orderBy('id')->lockForUpdate()->get();
        $columns = match ($table) {
            'crude_receipts' => ['source_reference'],
            'tank_transfers' => ['to_tank_id', 'destination_unit_id', 'utility_name'],
            default => [],
        };
        $query = DB::table($table)->where('status', 'approved')->when($original, fn (Builder $q) => $q->where('id', '!=', $original->id));
        foreach (['tank_id', 'occurred_at', ...$columns] as $column) {
            $query->where($column, $row->{$column});
        }
        // A locking read sees approvals committed while this transaction waited; a plain read would not.
        abort_if($query->lockForUpdate()->first(['id']) !== null, 409, 'يوجد سجل معتمد لنفس الخزان ونفس الوقت. صحّحه بمراجعة تصحيحية بدل اعتماد سجل ثانٍ.');
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public static function names(array $record): array
    {
        $record['tank_name'] = DB::table('tanks')->where('id', $record['tank_id'])->value('name_ar');
        if (isset($record['destination_kind'])) {
            $record['destination_name'] = match ($record['destination_kind']) {
                'tank' => DB::table('tanks')->where('id', $record['to_tank_id'])->value('name_ar'),
                'unit' => DB::table('refinery_units')->where('id', $record['destination_unit_id'])->value('name_ar'),
                default => $record['utility_name'],
            };
        }

        return $record;
    }

    public static function tankInUse(string $tankId): bool
    {
        foreach (self::TABLES as $table) {
            if (DB::table($table)->where('tank_id', $tankId)->exists()) {
                return true;
            }
        }

        return DB::table('tank_transfers')->where('to_tank_id', $tankId)->exists();
    }

    public function balances(Request $request): JsonResponse
    {
        $data = $request->validate(['period_month' => 'nullable|date_format:Y-m']);
        $facilities = $this->readableFacilities($request);
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $period = $data['period_month'] ?? now(self::TIMEZONE)->format('Y-m');
        $tanks = DB::table('tanks as t')->join('crude_catalog as c', 'c.id', '=', 't.crude_id')
            ->when($facilities !== null, fn (Builder $q) => $q->whereIn('t.facility_id', $facilities))
            ->orderBy('t.code')->get(['t.*', 'c.name_ar as crude_name']);

        return response()->json(['data' => [
            'as_of' => $now,
            'period_month' => $period,
            'tanks' => $tanks->map(fn (object $tank) => $this->balance($tank, $now))->all(),
            'feed_comparison' => $this->feedComparison($facilities, $period),
        ]]);
    }

    /** @return array<string, mixed> */
    private function balance(object $tank, string $now): array
    {
        $readings = DB::table('tank_measurements')->where('tank_id', $tank->id)->where('status', 'approved')->where('occurred_at', '<=', $now)->orderByDesc('occurred_at')->limit(2)->get();
        $last = $readings->first();
        $previous = $readings->get(1);
        $pending = 0;
        foreach (self::TABLES as $table) {
            $pending += DB::table($table)->whereIn('status', ['draft', 'submitted'])->where(function (Builder $q) use ($table, $tank): void {
                $q->where('tank_id', $tank->id);
                if ($table === 'tank_transfers') {
                    $q->orWhere('to_tank_id', $tank->id);
                }
            })->count();
        }
        $incoming = $outgoing = $balance = $difference = null;
        if ($last) {
            [$incoming, $outgoing] = $this->flows($tank->id, $last->occurred_at, $now);
            $balance = bcsub(bcadd($last->quantity, $incoming, 6), $outgoing, 6);
        }
        if ($previous) {
            [$in, $out] = $this->flows($tank->id, $previous->occurred_at, $last->occurred_at);
            $difference = bcsub($last->quantity, bcsub(bcadd($previous->quantity, $in, 6), $out, 6), 6);
        }

        return [
            'id' => $tank->id, 'facility_id' => $tank->facility_id, 'code' => $tank->code, 'name_ar' => $tank->name_ar, 'crude_name' => $tank->crude_name,
            'capacity' => $tank->capacity, 'unit_code' => $tank->unit_code, 'active' => (bool) $tank->active,
            'balance' => $balance, 'incoming' => $incoming, 'outgoing' => $outgoing,
            'fill_pct' => $balance === null ? null : bcdiv(bcmul($balance, '100', 6), $tank->capacity, 2),
            'last_measurement' => $last?->quantity, 'last_measured_at' => $last?->occurred_at, 'measurement_difference' => $difference,
            'pending_count' => $pending,
            'balance_status' => match (true) {
                $balance === null => 'balance_unknown',
                bccomp($balance, '0', 6) < 0 => 'negative_balance',
                bccomp($balance, $tank->capacity, 6) > 0 => 'over_capacity',
                default => 'balance_ok',
            },
        ];
    }

    /**
     * A movement recorded at the exact time of a measurement is already part of that measurement.
     *
     * @return array{0: string, 1: string} approved quantities in and out after $from up to $to
     */
    private function flows(string $tankId, string $from, string $to): array
    {
        $sum = fn (string $table, string $column): string => (string) (DB::table($table)->where($column, $tankId)->where('status', 'approved')
            ->where('occurred_at', '>', $from)->where('occurred_at', '<=', $to)->sum('quantity') ?: '0');

        return [bcadd($sum('crude_receipts', 'tank_id'), $sum('tank_transfers', 'to_tank_id'), 6), bcadd($sum('tank_transfers', 'tank_id'), '0', 6)];
    }

    /**
     * Crude sent to units beside the processed crude entered for the same month. Shown together, never added.
     *
     * @param  list<string>|null  $facilities
     * @return list<array<string, mixed>>
     */
    private function feedComparison(?array $facilities, string $period): array
    {
        $rows = [];
        $sent = DB::table('tank_transfers as m')->join('tanks as t', 't.id', '=', 'm.tank_id')
            ->where('m.status', 'approved')->where('m.destination_kind', 'unit')->where('m.period_month', $period)
            ->when($facilities !== null, fn (Builder $q) => $q->whereIn('m.facility_id', $facilities))
            ->groupBy('m.facility_id', 't.crude_id', 'm.unit_code')->selectRaw('m.facility_id, t.crude_id, m.unit_code, SUM(m.quantity) AS quantity')->get();
        foreach ($sent as $row) {
            $rows[$row->facility_id.'|'.$row->crude_id.'|'.$row->unit_code]['sent'] = $row->quantity;
        }
        $feeds = DB::table('crude_feed_records')->where('status', 'approved')->where('period_month', $period)
            ->when($facilities !== null, fn (Builder $q) => $q->whereIn('facility_id', $facilities))->get()
            ->groupBy(fn (object $row) => $row->facility_id.'|'.$row->crude_id.'|'.$row->unit_code);
        foreach ($feeds as $key => $records) {
            $rows[$key]['processed'] = $this->processed($records->all());
        }
        $crudes = DB::table('crude_catalog')->pluck('name_ar', 'id');
        $result = [];
        foreach ($rows as $key => $row) {
            [$facility, $crude, $unit] = explode('|', $key);
            $sentQuantity = $row['sent'] ?? null;
            $processed = $row['processed'] ?? ['quantity' => null, 'conflict' => false];
            $result[] = [
                'id' => $key, 'facility_id' => $facility, 'crude_name' => $crudes[$crude], 'unit_code' => $unit,
                'sent_quantity' => $sentQuantity, 'processed_quantity' => $processed['quantity'],
                'difference' => $sentQuantity === null || $processed['quantity'] === null ? null : bcsub($sentQuantity, $processed['quantity'], 6),
                'comparison_status' => match (true) {
                    $processed['conflict'] => 'source_conflict',
                    $processed['quantity'] === null => 'missing_processed',
                    $sentQuantity === null => 'missing_sent',
                    default => 'comparable',
                },
            ];
        }

        return $result;
    }

    /**
     * A facility record already covers its units, so unit records are used only without one.
     *
     * @param  array<object>  $records
     * @return array{quantity: ?string, conflict: bool}
     */
    private function processed(array $records): array
    {
        $scopes = collect($records)->groupBy(fn (object $row) => $row->unit_id ?? '')->map(fn ($rows) => PeriodTotal::resolve($rows));
        if ($scopes->has('') && ($scopes['']['conflict'] || $scopes['']['quantity'] !== null)) {
            return $scopes[''];
        }
        if ($scopes->contains('conflict', true)) {
            return ['quantity' => null, 'conflict' => true];
        }

        return ['quantity' => $scopes->whereNotNull('quantity')->reduce(fn (?string $sum, array $total) => bcadd($sum ?? '0', $total['quantity'], 6)), 'conflict' => false];
    }

    /** @return list<string>|null null means every facility */
    private function readableFacilities(Request $request): ?array
    {
        $scopes = DB::table('user_roles as ur')->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('ur.user_id', $request->user()->id)->where('p.code', 'movement.read')->whereNull('ur.unit_id')->pluck('ur.facility_id');
        abort_if($scopes->isEmpty(), 403);

        return $scopes->containsStrict(null) ? null : $scopes->unique()->values()->all();
    }
}
