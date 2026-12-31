<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Tank balances and the monthly movement summary. Everything is derived from approved
 * records and never stored, so corrections and late entries cannot leave it stale.
 */
class TankLedger
{
    private const RECORDS = ['crude_receipts', 'product_receipts', 'tank_transfers', 'tank_measurements', 'product_shipments', 'crude_shipments'];

    public function balances(Request $request): JsonResponse
    {
        $data = $request->validate(['period_month' => 'nullable|date_format:Y-m']);
        $facilities = self::facilities($request, 'movement.read');
        abort_if($facilities === [], 403);
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $period = $data['period_month'] ?? now(TankMovement::TIMEZONE)->format('Y-m');
        $tanks = self::within(DB::table('tanks as t')->leftJoin('crude_catalog as c', 'c.id', '=', 't.crude_id')->leftJoin('product_catalog as p', 'p.id', '=', 't.product_id'), 't.facility_id', $facilities)
            ->orderBy('t.content_kind')->orderBy('t.code')->get(['t.*', 'c.name_ar as crude_name', 'p.name_ar as product_name']);

        return response()->json(['data' => [
            'as_of' => $now,
            'period_month' => $period,
            'tanks' => $tanks->map(fn (object $tank) => self::balance($tank, $now) + ['content_name' => $tank->crude_name ?? $tank->product_name])->all(),
            'feed_comparison' => $this->feedComparison($facilities, $period),
        ]]);
    }

    /** Each part is returned only to a reader of that area; null means no access, not zero. */
    public function summary(Request $request): JsonResponse
    {
        $data = $request->validate(['period_month' => 'nullable|date_format:Y-m']);
        $period = $data['period_month'] ?? now(TankMovement::TIMEZONE)->format('Y-m');
        $distribution = self::facilities($request, 'distribution.read');
        $movement = self::facilities($request, 'movement.read');
        $production = self::facilities($request, 'production.read');
        abort_if($distribution === [] && $movement === [] && $production === [], 403);

        return response()->json(['data' => [
            'period_month' => $period,
            'shipments' => $distribution === [] ? null : self::within(DB::table('product_shipments as s')->join('product_catalog as p', 'p.id', '=', 's.product_id'), 's.facility_id', $distribution)
                ->where('s.status', 'approved')->where('s.period_month', $period)
                ->groupBy('p.name_ar', 's.destination_kind', 's.region', 's.transport_mode', 's.unit_code')
                ->orderBy('p.name_ar')->orderBy('s.destination_kind')
                ->selectRaw('p.name_ar AS product_name, s.destination_kind, s.region, s.transport_mode, s.unit_code, SUM(s.quantity) AS quantity, COUNT(*) AS shipment_count')->get(),
            'crude_exports' => $distribution === [] ? null : $this->crudeExports($distribution, $period),
            'releases' => $distribution === [] ? null : self::within(DB::table('quality_releases as r')->join('product_catalog as p', 'p.id', '=', 'r.product_id')->join('tanks as t', 't.id', '=', 'r.tank_id'), 'r.facility_id', $distribution)
                ->where('r.status', 'approved')->orderByDesc('r.occurred_at')->get(['r.id', 'r.source_reference', 'r.quantity', 'r.unit_code', 'p.name_ar as product_name', 't.name_ar as tank_name'])
                ->map(fn (object $row) => (array) $row + ['remaining_quantity' => QualityRelease::available($row)])
                ->filter(fn (array $row) => bccomp($row['remaining_quantity'], '0', 6) > 0)->values(),
            'allocations' => $distribution === [] ? null : self::within(DB::table('export_allocations as a')->join('product_catalog as p', 'p.id', '=', 'a.product_id')->join('tanks as t', 't.id', '=', 'a.tank_id'), 'a.facility_id', $distribution)
                ->where('a.status', 'approved')->orderByDesc('a.occurred_at')->get(['a.id', 'a.source_reference', 'a.buyer_name', 'a.quantity', 'a.unit_code', 'p.name_ar as product_name', 't.name_ar as tank_name'])
                ->map(fn (object $row) => (array) $row + ['remaining_quantity' => ExportAllocation::remaining($row)])
                ->filter(fn (array $row) => bccomp($row['remaining_quantity'], '0', 6) > 0)->values(),
            'crude_use' => $movement === [] ? null : $this->crudeUse($movement, $period),
            'utilities' => $production === [] ? null : $this->utilities($production, $period),
        ]]);
    }

    /** @return array<string, mixed> */
    public static function balance(object $tank, string $now): array
    {
        $readings = DB::table('tank_measurements')->where('tank_id', $tank->id)->where('status', 'approved')->where('occurred_at', '<=', $now)->orderByDesc('occurred_at')->limit(2)->get();
        $last = $readings->first();
        $previous = $readings->get(1);
        $incoming = $outgoing = $balance = $difference = null;
        if ($last) {
            [$incoming, $outgoing] = self::flows($tank->id, $last->occurred_at, $now);
            $balance = bcsub(bcadd($last->quantity, $incoming, 6), $outgoing, 6);
        }
        if ($previous) {
            [$in, $out] = self::flows($tank->id, $previous->occurred_at, $last->occurred_at);
            $difference = bcsub($last->quantity, bcsub(bcadd($previous->quantity, $in, 6), $out, 6), 6);
        }

        return [
            'id' => $tank->id, 'facility_id' => $tank->facility_id, 'code' => $tank->code, 'name_ar' => $tank->name_ar, 'content_kind' => $tank->content_kind,
            'capacity' => $tank->capacity, 'unit_code' => $tank->unit_code, 'active' => (bool) $tank->active,
            'balance' => $balance, 'incoming' => $incoming, 'outgoing' => $outgoing,
            'fill_pct' => $balance === null ? null : bcdiv(bcmul($balance, '100', 6), $tank->capacity, 2),
            'last_measurement' => $last?->quantity, 'last_measured_at' => $last?->occurred_at, 'measurement_difference' => $difference,
            'pending_count' => self::pending($tank->id),
            'balance_status' => match (true) {
                $balance === null => 'balance_unknown',
                bccomp($balance, '0', 6) < 0 => 'negative_balance',
                bccomp($balance, $tank->capacity, 6) > 0 => 'over_capacity',
                default => 'balance_ok',
            },
        ];
    }

    public static function lastInflowAt(string $tankId, string $until): ?string
    {
        return collect(self::inflows($tankId))->map(fn (Builder $query) => $query->where('occurred_at', '<=', $until)->max('occurred_at'))->filter()->max();
    }

    /** @return list<Builder> */
    private static function inflows(string $tankId): array
    {
        return array_map(fn (array $source) => DB::table($source[0])->where($source[1], $tankId)->where('status', 'approved'), [
            ['crude_receipts', 'tank_id'], ['product_receipts', 'tank_id'], ['tank_transfers', 'to_tank_id'], ['blend_batches', 'tank_id'],
        ]);
    }

    /**
     * A movement recorded at the exact time of a measurement is already part of that measurement.
     *
     * @return array{0: string, 1: string} approved quantities in and out after $from up to $to
     */
    private static function flows(string $tankId, string $from, string $to): array
    {
        $sum = fn (array $queries, string $time, string $quantity): string => array_reduce($queries, fn (string $total, Builder $query) => bcadd($total, (string) ($query->where($time, '>', $from)->where($time, '<=', $to)->sum($quantity) ?: '0'), 6), '0');
        $components = DB::table('blend_components as c')->join('blend_batches as b', 'b.id', '=', 'c.blend_batch_id')->where('c.tank_id', $tankId)->where('b.status', 'approved');
        $outgoing = array_map(fn (string $table) => DB::table($table)->where('tank_id', $tankId)->where('status', 'approved'), ['tank_transfers', 'product_shipments', 'crude_shipments']);

        return [$sum(self::inflows($tankId), 'occurred_at', 'quantity'), bcadd($sum($outgoing, 'occurred_at', 'quantity'), $sum([$components], 'b.occurred_at', 'c.quantity'), 6)];
    }

    private static function pending(string $tankId): int
    {
        $open = ['draft', 'submitted'];
        $count = array_sum(array_map(fn (string $table) => DB::table($table)->whereIn('status', $open)->where(function (Builder $q) use ($table, $tankId): void {
            $q->where('tank_id', $tankId);
            if ($table === 'tank_transfers') {
                $q->orWhere('to_tank_id', $tankId);
            }
        })->count(), self::RECORDS));

        return $count + DB::table('blend_batches as b')->whereIn('b.status', $open)
            ->where(fn (Builder $q) => $q->where('b.tank_id', $tankId)->orWhereExists(fn (Builder $c) => $c->selectRaw('1')->from('blend_components as c')->whereColumn('c.blend_batch_id', 'b.id')->where('c.tank_id', $tankId)))->count();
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
        $sent = self::within(DB::table('tank_transfers as m')->join('tanks as t', 't.id', '=', 'm.tank_id'), 'm.facility_id', $facilities)
            ->where('m.status', 'approved')->where('m.destination_kind', 'unit')->where('m.period_month', $period)->whereNotNull('t.crude_id')
            ->groupBy('m.facility_id', 't.crude_id', 'm.unit_code')->selectRaw('m.facility_id, t.crude_id, m.unit_code, SUM(m.quantity) AS quantity')->get();
        foreach ($sent as $row) {
            $rows[$row->facility_id.'|'.$row->crude_id.'|'.$row->unit_code]['sent'] = $row->quantity;
        }
        $feeds = self::within(DB::table('crude_feed_records'), 'facility_id', $facilities)->where('status', 'approved')->where('period_month', $period)->get()
            ->groupBy(fn (object $row) => $row->facility_id.'|'.$row->crude_id.'|'.$row->unit_code);
        foreach ($feeds as $key => $records) {
            $rows[$key]['processed'] = self::facilityTotal($records->all());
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
     * Barrels are the reported figure, never converted from tonnes, so a total needs every shipment to have one.
     *
     * @param  list<string>|null  $facilities
     * @return list<array<string, mixed>>
     */
    private function crudeExports(?array $facilities, string $period): array
    {
        return self::within(DB::table('crude_shipments as s')->join('crude_catalog as c', 'c.id', '=', 's.crude_id'), 's.facility_id', $facilities)
            ->where('s.status', 'approved')->where('s.period_month', $period)
            ->groupBy('c.name_ar', 's.origin_kind', 's.unit_code')->orderBy('c.name_ar')->orderBy('s.origin_kind')
            ->selectRaw('c.name_ar AS crude_name, s.origin_kind, s.unit_code, SUM(s.quantity) AS quantity, CASE WHEN COUNT(s.quantity_bbl) = COUNT(*) THEN SUM(s.quantity_bbl) END AS quantity_bbl, COUNT(*) AS shipment_count')->get()
            ->map(fn (object $row) => ['id' => $row->crude_name.'|'.$row->origin_kind.'|'.$row->unit_code] + (array) $row)->all();
    }

    /**
     * How crude leaving the tanks was split between refining units and utilities, per measurement unit.
     *
     * @param  list<string>|null  $facilities
     * @return list<array<string, mixed>>
     */
    private function crudeUse(?array $facilities, string $period): array
    {
        $rows = self::within(DB::table('tank_transfers as m')->join('tanks as t', 't.id', '=', 'm.tank_id'), 'm.facility_id', $facilities)
            ->where('m.status', 'approved')->where('m.period_month', $period)->whereNotNull('t.crude_id')->whereIn('m.destination_kind', ['unit', 'utility'])
            ->groupBy('m.unit_code', 'm.destination_kind')->orderBy('m.unit_code')->orderBy('m.destination_kind')
            ->selectRaw('m.unit_code, m.destination_kind, SUM(m.quantity) AS quantity')->get();
        $totals = [];
        foreach ($rows as $row) {
            $totals[$row->unit_code] = bcadd($totals[$row->unit_code] ?? '0', $row->quantity, 6);
        }

        return $rows->map(fn (object $row) => ['id' => $row->unit_code.'|'.$row->destination_kind] + (array) $row + ['share_pct' => bcdiv(bcmul($row->quantity, '100', 6), $totals[$row->unit_code], 2)])->all();
    }

    /**
     * @param  list<string>|null  $facilities
     * @return list<array<string, mixed>>
     */
    private function utilities(?array $facilities, string $period): array
    {
        $result = [];
        $groups = self::within(DB::table('utility_outputs'), 'facility_id', $facilities)->where('status', 'approved')->where('period_month', $period)->orderBy('utility_code')->get()
            ->groupBy(fn (object $row) => $row->facility_id.'|'.$row->utility_code.'|'.$row->unit_code);
        foreach ($groups as $key => $records) {
            [$facility, $utility, $unit] = explode('|', $key);
            $total = self::facilityTotal($records->all());
            $result[] = ['id' => $key, 'facility_id' => $facility, 'utility_code' => $utility, 'unit_code' => $unit, 'quantity' => $total['quantity'], 'total_status' => $total['conflict'] ? 'source_conflict' : 'valid'];
        }

        return $result;
    }

    /**
     * A facility record already covers its units, so unit records are used only without one.
     *
     * @param  array<object>  $records
     * @return array{quantity: ?string, conflict: bool}
     */
    public static function facilityTotal(array $records): array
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

    /** @param list<string>|null $facilities */
    private static function within(Builder $query, string $column, ?array $facilities): Builder
    {
        return $facilities === null ? $query : $query->whereIn($column, $facilities);
    }

    /** @return list<string>|null null means every facility, an empty list means no access */
    public static function facilities(Request $request, string $permission): ?array
    {
        $scopes = DB::table('user_roles as ur')->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('ur.user_id', $request->user()->id)->where('p.code', $permission)->whereNull('ur.unit_id')->pluck('ur.facility_id');

        return $scopes->containsStrict(null) ? null : $scopes->unique()->values()->all();
    }
}
