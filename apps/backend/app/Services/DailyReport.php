<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The refinery's daily production report for one facility and day.
 *
 * Quantities that already have a record are read from approved records only. The sheet stores just
 * what has no other home: figures the refinery prints without a confirmed formula, the Benghazi
 * plant, oil cans, weather, port state and remarks. Anything unknown stays null, never zero.
 */
class DailyReport
{
    /** Rows of the printed report, in its order. */
    private const PRODUCTS = ['LPG', 'LIGHT_NAPHTHA', 'HEAVY_NAPHTHA', 'REFORMATE', 'UNPROCESSED_NAPHTHA', 'GASOLINE_95', 'KEROSENE', 'DIESEL', 'HEAVY_FUEL_OIL'];

    private const ASPHALT = ['ASPHALT', 'VACUUM_GAS_OIL'];

    private const WEATHER = ['good', 'moderate', 'bad'];

    private const PORT = ['open', 'closed'];

    /** @return array<string, array{0: string, 1: string}> metric => unit and largest accepted value */
    public static function metrics(): array
    {
        $groups = [
            'capacity' => [['CDU_1', 'CDU_2', 'ASPHALT_ZAWIYA', 'ASPHALT_BENGHAZI'], 'percent', '150'],
            'operating_days' => [['REFINERY', 'ASPHALT_ZAWIYA', 'ASPHALT_BENGHAZI'], 'day', '9999'],
            'ullage' => [[...self::PRODUCTS, ...self::ASPHALT, 'BENGHAZI_ASPHALT', 'BENGHAZI_VACUUM_GAS_OIL'], 'day', '9999'],
            'barrels' => [['processed', 'received', 'stock'], 'bbl', '99999999999'],
            'year' => [['processed_t', 'received_t'], 't', '99999999999'],
            'year_barrels' => [['processed', 'received'], 'bbl', '99999999999'],
            'benghazi' => [['feed', 'topped_stock', 'asphalt', 'vgo', 'asphalt_stock', 'vgo_stock', 'asphalt_ready', 'vgo_ready'], 't', '99999999999'],
            'cans' => [['1L', '4L', '20L', '200L'], 'can', '99999999999'],
        ];
        $metrics = [];
        foreach ($groups as $group => [$items, $unit, $limit]) {
            foreach ($items as $item) {
                $metrics[$group.'.'.$item] = [$unit, $limit];
            }
        }

        return $metrics;
    }

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate($this->scope());
        $this->authorizeReading($request, $data['facility_id']);

        return response()->json(['data' => (new DailyApprovals($this))->present($request, $data['facility_id'], $data['date'])]);
    }

    /** Approvers read what they approve even without a planning role. */
    public function authorizeReading(Request $request, string $facility): void
    {
        $this->authorize($request, ['planning.read', ...DailyApprovals::permissions()], $facility);
    }

    public function save(Request $request): JsonResponse
    {
        $metrics = self::metrics();
        $data = $request->validate($this->scope() + [
            'lock_version' => 'required|integer|min:0',
            'source_reference' => 'required|string|max:500',
            'weather_code' => 'nullable|in:'.implode(',', self::WEATHER),
            'port_code' => 'nullable|in:'.implode(',', self::PORT),
            'remarks' => 'nullable|string|max:5000',
            'values' => 'present|array|max:'.count($metrics),
            'values.*.metric' => 'required|string|distinct|in:'.implode(',', array_keys($metrics)),
            'values.*.quantity' => ['nullable', 'regex:/^\d{1,11}(\.\d{1,6})?$/'],
            'values.*.flag' => 'nullable|in:at_least,shutdown',
        ]);
        $this->authorize($request, ['planning.write'], $data['facility_id']);
        $values = $this->checked($data['values'], $metrics);

        return DB::transaction(function () use ($request, $data, $values): JsonResponse {
            // Serializes two first saves of the same day, and saving against approving; later saves are ordered by the version.
            DailyApprovals::lock($data['facility_id']);
            abort_if(DailyApprovals::locked($data['facility_id'], $data['date']) !== null, 409, 'التقرير قيد الاعتماد أو معتمد. لا يمكن تعديله قبل إرجاعه أو فتح تصحيح.');
            $old = DB::table('daily_sheets')->where('facility_id', $data['facility_id'])->where('business_date', $data['date'])->lockForUpdate()->first();
            abort_unless((int) $data['lock_version'] === ($old->lock_version ?? 0), 409, 'حفظ شخص آخر بيانات هذا اليوم. حدّث الصفحة ثم أعد التعديل.');
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            $row = ['lock_version' => ($old->lock_version ?? 0) + 1, 'updated_by' => $request->user()->id, 'updated_at' => $now];
            foreach (['source_reference', 'weather_code', 'port_code', 'remarks'] as $field) {
                $row[$field] = $data[$field] ?? null;
            }
            $before = $old === null ? null : (array) $old + ['values' => $this->values($old->id)];
            if ($old === null) {
                $row += ['id' => (string) Str::uuid(), 'facility_id' => $data['facility_id'], 'business_date' => $data['date'], 'created_by' => $request->user()->id, 'created_at' => $now];
                DB::table('daily_sheets')->insert($row);
            } else {
                DB::table('daily_sheets')->where('id', $old->id)->update($row);
                DB::table('daily_sheet_values')->where('sheet_id', $old->id)->delete();
            }
            $id = $old->id ?? $row['id'];
            DB::table('daily_sheet_values')->insert(array_map(fn (array $value) => ['sheet_id' => $id] + $value, $values));
            Governance::audit($request, $old === null ? 'create' : 'update', 'daily-sheets', $id, $before, array_merge((array) $old, $row, ['values' => $this->values($id)]));

            return response()->json(['data' => (new DailyApprovals($this))->present($request, $data['facility_id'], $data['date'])], $old === null ? 201 : 200);
        });
    }

    /** @return array<string, mixed> */
    public function scope(): array
    {
        return ['facility_id' => 'required|uuid|exists:facilities,id', 'date' => 'required|date_format:Y-m-d|before_or_equal:'.now(TankMovement::TIMEZONE)->format('Y-m-d')];
    }

    /** @param list<string> $permissions any of them is enough */
    private function authorize(Request $request, array $permissions, string $facility): void
    {
        foreach ($permissions as $permission) {
            $facilities = TankLedger::facilities($request, $permission);
            if ($facilities === null || in_array($facility, $facilities, true)) {
                return;
            }
        }
        abort(403, 'لا تملك صلاحية التقرير اليومي لهذا المرفق.');
    }

    /**
     * @param  list<array<string, mixed>>  $values
     * @param  array<string, array{0: string, 1: string}>  $metrics
     * @return list<array{metric: string, quantity: ?string, unit_code: string, flag: ?string}>
     */
    private function checked(array $values, array $metrics): array
    {
        $result = [];
        foreach ($values as $value) {
            [$metric, $quantity, $flag] = [$value['metric'], $value['quantity'] ?? null, $value['flag'] ?? null];
            if ($quantity === null && $flag === null) {
                continue;
            }
            [$unit, $limit] = $metrics[$metric];
            abort_if($flag === 'shutdown' && (! str_starts_with($metric, 'capacity.') || $quantity !== null), 422, 'حالة «متوقفة» تخص الوحدات فقط، وبدون نسبة طاقة.');
            abort_if($flag === 'at_least' && (! str_starts_with($metric, 'ullage.') || $quantity === null), 422, 'علامة «أو أكثر» تخص أيام الفراغ فقط، ومعها رقم.');
            abort_if($quantity !== null && bccomp((string) $quantity, $limit, 6) > 0, 422, $unit === 'percent' ? 'نسبة الطاقة أكبر من '.$limit.'%.' : 'إحدى القيم أكبر من الحد المقبول.');
            abort_if($unit === 'can' && $quantity !== null && bccomp((string) $quantity, bcadd((string) $quantity, '0', 0), 6) !== 0, 422, 'عدد العبوات رقم صحيح.');
            $result[] = ['metric' => $metric, 'quantity' => $quantity === null ? null : (string) $quantity, 'unit_code' => $unit, 'flag' => $flag];
        }

        return $result;
    }

    /** @return array<string, array{quantity: ?string, flag: ?string}> */
    private function values(string $sheet): array
    {
        return DB::table('daily_sheet_values')->where('sheet_id', $sheet)->orderBy('metric')->get()
            ->mapWithKeys(fn (object $row) => [$row->metric => ['quantity' => $row->quantity, 'flag' => $row->flag]])->all();
    }

    /** @return array<string, mixed> */
    public function report(string $facility, string $date): array
    {
        $start = CarbonImmutable::parse($date, TankMovement::TIMEZONE);
        $from = $start->utc()->format('Y-m-d H:i:s.u');
        $until = $start->addDay()->utc()->subMicrosecond()->min(CarbonImmutable::now('UTC'))->format('Y-m-d H:i:s.u');
        $sheet = DB::table('daily_sheets as s')->join('users as u', 'u.id', '=', 's.updated_by')->where('s.facility_id', $facility)->where('s.business_date', $date)
            ->first(['s.id', 's.lock_version', 's.source_reference', 's.weather_code', 's.port_code', 's.remarks', 's.updated_at', 'u.name as updated_by_name']);
        $values = $sheet === null ? [] : $this->values($sheet->id);
        $stocks = $this->stocks($facility, $until);
        $ready = $this->ready($facility, $until);
        $produced = $this->approved('production_records', $facility)->where('business_date', $date)->get()->groupBy('product_id')->map(fn (Collection $rows) => TankLedger::facilityTotal($rows->all()));
        $crude = $this->crude($facility, $date, $stocks['crude'], $values);
        $year = $this->year($facility, $start, $values);

        return [
            'facility_id' => $facility, 'date' => $date, 'as_of' => $until,
            'sheet' => $sheet === null ? null : (array) $sheet + ['values' => (object) $values],
            'crude' => $crude,
            'year' => $year,
            'products' => $this->products($produced, $stocks['products'], $ready),
            'asphalt' => [
                'feed' => $this->asphaltFeed($facility, $date),
                'topped_stock' => $this->stockOf('TOPPED_CRUDE', $stocks['products']),
                'products' => $this->productRows(self::ASPHALT, $produced, $stocks['products'], $ready),
            ],
            'fuel' => $this->fuel($facility, $date),
            'port' => [...$this->vessels($facility, $from, $until), ...$this->shipments($facility, $start)],
            'pending_count' => $this->pending($facility, $date),
            'warnings' => $this->warnings($crude, $year),
        ];
    }

    private function approved(string $table, string $facility): Builder
    {
        return DB::table($table)->where('facility_id', $facility)->where('status', 'approved')->where('unit_code', 't')->orderBy('id');
    }

    /** @param array{quantity: ?string, conflict: bool}|null $total */
    private static function status(?array $total): string
    {
        return ($total['conflict'] ?? false) ? 'source_conflict' : (($total['quantity'] ?? null) === null ? 'missing_actual' : 'valid');
    }

    /**
     * Stock at the end of the day per crude and product. One tank without a reading leaves the
     * total unknown, because a partial sum would look like a real stock.
     *
     * @return array{crude: array<string, mixed>, products: array<string, array<string, mixed>>}
     */
    private function stocks(string $facility, string $until): array
    {
        $tanks = DB::table('tanks')->where('facility_id', $facility)->where('active', true)->orderBy('code')->get()
            ->map(fn (object $tank) => ['key' => $tank->crude_id !== null ? 'crude' : $tank->product_id] + TankLedger::balance($tank, $until))->groupBy('key')
            ->map(function (Collection $group): array {
                $unknown = $group->filter(fn (array $tank) => $tank['balance'] === null || $tank['unit_code'] !== 't')->pluck('name_ar')->values()->all();
                $conflict = $group->contains(fn (array $tank) => in_array($tank['balance_status'], ['negative_balance', 'over_capacity'], true));
                $sum = fn (string $field): string => $group->reduce(fn (string $total, array $tank) => bcadd($total, $tank[$field], 6), '0');
                $stock = $unknown === [] && ! $conflict ? $sum('balance') : null;

                return ['stock' => $stock, 'free_space' => $stock === null ? null : bcsub($sum('capacity'), $stock, 6), 'stock_status' => $conflict ? 'source_conflict' : ($unknown === [] ? 'valid' : 'balance_unknown'), 'unknown_tanks' => $unknown];
            });

        return ['crude' => $tanks->get('crude') ?? self::noTanks(), 'products' => $tanks->except('crude')->all()];
    }

    /** @return array<string, mixed> */
    private static function noTanks(): array
    {
        return ['stock' => null, 'free_space' => null, 'stock_status' => 'no_tanks', 'unknown_tanks' => []];
    }

    /**
     * @param  array<string, array<string, mixed>>  $stocks
     * @return array<string, mixed>
     */
    private function stockOf(string $code, array $stocks): array
    {
        return $stocks[DB::table('product_catalog')->where('code', $code)->value('id')] ?? self::noTanks();
    }

    /**
     * Two separate states at the end of the day, per product: approved by quality and free (ready),
     * and agreed for export but not shipped (allocated). A tonne is only ever in one of them.
     *
     * @return array<string, array{ready: string, allocated: string}>
     */
    private function ready(string $facility, string $until): array
    {
        $shipped = fn (string $column): Collection => DB::table('product_shipments')->where('facility_id', $facility)->where('status', 'approved')->where('occurred_at', '<=', $until)->whereNotNull($column)->groupBy($column)->selectRaw($column.', SUM(quantity) AS quantity')->pluck('quantity', $column);
        [$released, $exported] = [$shipped('release_id'), $shipped('allocation_id')];
        $ready = [];
        foreach ($this->approved('quality_releases', $facility)->where('occurred_at', '<=', $until)->get() as $release) {
            $ready[$release->product_id] ??= ['ready' => '0', 'allocated' => '0'];
            $ready[$release->product_id]['ready'] = bcadd($ready[$release->product_id]['ready'], bcsub($release->quantity, (string) ($released[$release->id] ?? '0'), 6), 6);
        }
        foreach ($this->approved('export_allocations', $facility)->where('occurred_at', '<=', $until)->get() as $allocation) {
            $ready[$allocation->product_id] ??= ['ready' => '0', 'allocated' => '0'];
            $left = bcsub($allocation->quantity, (string) ($exported[$allocation->id] ?? '0'), 6);
            $ready[$allocation->product_id]['ready'] = bcsub($ready[$allocation->product_id]['ready'], $left, 6);
            $ready[$allocation->product_id]['allocated'] = bcadd($ready[$allocation->product_id]['allocated'], $left, 6);
        }

        return $ready;
    }

    /**
     * The printed rows, then any other product that was produced or is in a tank, so nothing recorded is left out.
     *
     * @param  array<string, array<string, mixed>>  $stocks
     * @param  array<string, array{ready: string, allocated: string}>  $ready
     * @return list<array<string, mixed>>
     */
    private function products(Collection $produced, array $stocks, array $ready): array
    {
        $others = DB::table('product_catalog')->whereIn('id', [...$produced->keys(), ...array_keys($stocks)])->whereNotIn('code', [...self::PRODUCTS, ...self::ASPHALT, 'TOPPED_CRUDE'])->orderBy('code')->pluck('code')->all();

        return $this->productRows([...self::PRODUCTS, ...$others], $produced, $stocks, $ready);
    }

    /**
     * @param  list<string>  $codes
     * @param  array<string, array<string, mixed>>  $stocks
     * @param  array<string, array{ready: string, allocated: string}>  $ready
     * @return list<array<string, mixed>>
     */
    private function productRows(array $codes, Collection $produced, array $stocks, array $ready): array
    {
        $catalog = DB::table('product_catalog')->whereIn('code', $codes)->get(['id', 'code', 'name_ar'])->keyBy('code');

        return array_map(function (string $code) use ($catalog, $produced, $stocks, $ready): array {
            $product = $catalog->get($code);
            $total = $product === null ? null : $produced->get($product->id);

            return ['code' => $code, 'name_ar' => $product?->name_ar, 'produced' => $total['quantity'] ?? null, 'produced_status' => self::status($total), 'ready' => $ready[$product?->id]['ready'] ?? null, 'allocated' => $ready[$product?->id]['allocated'] ?? null]
                + ($stocks[$product?->id] ?? self::noTanks());
        }, $codes);
    }

    /**
     * @param  array<string, mixed>  $stock
     * @param  array<string, array{quantity: ?string, flag: ?string}>  $values
     * @return array<string, mixed>
     */
    private function crude(string $facility, string $date, array $stock, array $values): array
    {
        $names = DB::table('crude_catalog')->pluck('name_ar', 'id');
        $feeds = $this->approved('crude_feed_records', $facility)->where('business_date', $date)->get()->groupBy('crude_id')->map(fn (Collection $rows) => TankLedger::facilityTotal($rows->all()));
        $processed = $this->sum($feeds);
        $receipts = $this->approved('crude_receipts', $facility)->where('business_date', $date)->get();
        $received = $receipts->isEmpty() ? null : $receipts->reduce(fn (string $sum, object $row) => bcadd($sum, $row->quantity, 6), '0');
        $ratio = fn (?string $tonnes, string $metric): ?string => self::ratio($values['barrels.'.$metric]['quantity'] ?? null, $tonnes);

        return [
            'processed' => $processed['quantity'], 'processed_status' => self::status($processed), 'processed_ratio' => $ratio($processed['quantity'], 'processed'),
            'mix' => $feeds->map(fn (array $total, string $id) => ['id' => $id, 'crude_name' => $names[$id], 'quantity' => $total['quantity'], 'share_pct' => $processed['quantity'] === null ? null : self::rounded(EngineeringService::percentage($total['quantity'], $processed['quantity']))])->values()->all(),
            'received' => $received, 'received_status' => $received === null ? 'no_records' : 'valid', 'received_ratio' => $ratio($received, 'received'),
            'stock_ratio' => $ratio($stock['stock'], 'stock'),
        ] + $stock;
    }

    /**
     * @param  Collection<string, array{quantity: ?string, conflict: bool}>  $totals
     * @return array{quantity: ?string, conflict: bool}
     */
    private function sum(Collection $totals): array
    {
        if ($totals->contains('conflict', true)) {
            return ['quantity' => null, 'conflict' => true];
        }

        return ['quantity' => $totals->whereNotNull('quantity')->reduce(fn (?string $sum, array $total) => bcadd($sum ?? '0', $total['quantity'], 6)), 'conflict' => false];
    }

    private static function ratio(?string $barrels, ?string $tonnes): ?string
    {
        return $barrels === null || $tonnes === null || bccomp($tonnes, '0', 6) <= 0 ? null : bcdiv($barrels, $tonnes, 3);
    }

    private static function rounded(?string $value): ?string
    {
        return $value === null ? null : bcadd($value, '0.005', 2);
    }

    /**
     * Totals from 1 January. A cumulative figure typed from the paper report is the starting point for
     * the days after it, so a year that began before the system was used can still be continued.
     *
     * @param  array<string, array{quantity: ?string, flag: ?string}>  $values
     * @return array<string, array<string, mixed>>
     */
    private function year(string $facility, CarbonImmutable $day, array $values): array
    {
        $sheets = DB::table('daily_sheets as s')->join('daily_sheet_values as v', 'v.sheet_id', '=', 's.id')->where('s.facility_id', $facility)
            ->whereBetween('s.business_date', [$day->startOfYear()->format('Y-m-d'), $day->format('Y-m-d')])->whereNotNull('v.quantity')
            ->orderBy('s.business_date')->get(['s.business_date', 'v.metric', 'v.quantity'])->groupBy('metric')->map(fn (Collection $rows) => $rows->pluck('quantity', 'business_date'));
        $result = [];
        foreach (['processed', 'received'] as $kind) {
            $anchor = $sheets->get('year.'.$kind.'_t', collect())->filter(fn (string $quantity, string $date) => $date < $day->format('Y-m-d'));
            $base = $anchor->keys()->last();
            $first = $base === null ? $day->startOfYear() : CarbonImmutable::parse($base, TankMovement::TIMEZONE)->addDay();
            $movement = $kind === 'processed' ? $this->processedSince($facility, $first, $day) : $this->receivedSince($facility, $first, $day, $base !== null);
            $computed = $movement['quantity'] === null ? null : bcadd($base === null ? '0' : $anchor[$base], $movement['quantity'], 6);
            $printed = $values['year.'.$kind.'_t']['quantity'] ?? null;
            $printedBarrels = $values['year_barrels.'.$kind]['quantity'] ?? null;
            $barrels = $computed === null ? null : $this->barrels($sheets, $kind, $base, $movement['days']);
            $tonnes = $printed ?? $computed;
            $result[$kind] = [
                'quantity' => $tonnes, 'computed' => $computed, 'difference' => $printed === null || $computed === null ? null : bcsub($printed, $computed, 6),
                'barrels' => $printedBarrels ?? $barrels, 'ratio' => self::ratio($printedBarrels ?? $barrels, $tonnes),
                'base_date' => $base, 'missing_days' => $movement['missing'],
                'status' => $tonnes !== null ? 'valid' : ($movement['conflict'] ? 'source_conflict' : 'insufficient_data'),
            ];
        }

        return $result;
    }

    /**
     * A whole month may come from its monthly record; otherwise every day needs a record.
     *
     * @return array{quantity: ?string, conflict: bool, missing: int, days: list<string>}
     */
    private function processedSince(string $facility, CarbonImmutable $first, CarbonImmutable $last): array
    {
        $rows = $this->approved('crude_feed_records', $facility)->whereNotNull('quantity')->whereBetween('period_month', [$first->format('Y-m'), $last->format('Y-m')])->get()->groupBy('period_month');
        [$total, $missing, $conflict, $days] = ['0', 0, false, []];
        for ($month = $first->startOfMonth(); $month->lte($last); $month = $month->addMonth()) {
            $start = $month->max($first);
            $end = $month->endOfMonth()->startOfDay()->min($last);
            $records = $rows->get($month->format('Y-m'), collect());
            $whole = $start->isSameDay($month) && $end->isSameDay($month->endOfMonth());
            for ($day = $start; $day->lte($end); $day = $day->addDay()) {
                $days[] = $day->format('Y-m-d');
            }
            if (! $whole || ! $records->contains(fn (object $row) => $row->business_date === null)) {
                $records = $records->whereBetween('business_date', [$start->format('Y-m-d'), $end->format('Y-m-d')]);
                $missing += (int) $start->diffInDays($end) + 1 - $records->pluck('business_date')->unique()->count();
            }
            $sum = $this->sum($records->groupBy('crude_id')->map(fn (Collection $group) => TankLedger::facilityTotal($group->all())));
            $conflict = $conflict || $sum['conflict'];
            $total = bcadd($total, $sum['quantity'] ?? '0', 6);
        }

        return ['quantity' => $conflict || $missing > 0 ? null : $total, 'conflict' => $conflict, 'missing' => $missing, 'days' => $days];
    }

    /**
     * A day without a receipt cannot be told from a forgotten one, so receipts are added only to a typed total.
     *
     * @return array{quantity: ?string, conflict: bool, missing: int, days: list<string>}
     */
    private function receivedSince(string $facility, CarbonImmutable $first, CarbonImmutable $last, bool $anchored): array
    {
        $rows = $this->approved('crude_receipts', $facility)->whereBetween('business_date', [$first->format('Y-m-d'), $last->format('Y-m-d')])->get(['business_date', 'quantity']);

        return ['quantity' => $anchored ? $rows->reduce(fn (string $sum, object $row) => bcadd($sum, $row->quantity, 6), '0') : null, 'conflict' => false, 'missing' => 0, 'days' => $rows->pluck('business_date')->unique()->values()->all()];
    }

    /**
     * Barrels are the reported figure, never converted from tonnes, so every counted day needs one.
     *
     * @param  Collection<string, Collection<string, string>>  $sheets
     * @param  list<string>  $days
     */
    private function barrels(Collection $sheets, string $kind, ?string $base, array $days): ?string
    {
        $total = $base === null ? '0' : $sheets->get('year_barrels.'.$kind, collect())->get($base);
        $daily = $sheets->get('barrels.'.$kind, collect());
        foreach ($days as $day) {
            $total = $total === null || ! $daily->has($day) ? null : bcadd($total, $daily[$day], 6);
        }

        return $total;
    }

    /** Topped crude sent from tanks to the Zawiya asphalt unit during the day. */
    private function asphaltFeed(string $facility, string $date): ?string
    {
        $quantity = DB::table('tank_transfers as m')->join('tanks as t', 't.id', '=', 'm.tank_id')->join('product_catalog as p', 'p.id', '=', 't.product_id')->join('refinery_units as u', 'u.id', '=', 'm.destination_unit_id')
            ->where('m.facility_id', $facility)->where('m.status', 'approved')->where('m.unit_code', 't')->where('m.business_date', $date)->where('p.code', 'TOPPED_CRUDE')->where('u.code', 'ASPHALT_ZAWIYA')->sum('m.quantity');

        return bccomp((string) $quantity, '0', 6) > 0 ? (string) $quantity : null;
    }

    /** @return list<array<string, mixed>> */
    private function fuel(string $facility, string $date): array
    {
        $rows = $this->approved('energy_consumptions', $facility)->where('business_date', $date)->get();
        $result = [];
        foreach (['HEAVY_FUEL_OIL' => ['HEAVY_FUEL_OIL', 'HFO'], 'DIESEL' => ['DIESEL']] as $code => $names) {
            $totals = $rows->whereIn('carrier_code', $names)->groupBy('carrier_code')->map(fn (Collection $group) => TankLedger::facilityTotal($group->all()));
            // Two names of one fuel on the same day may be the same consumption entered twice.
            $total = $totals->count() > 1 ? ['quantity' => null, 'conflict' => true] : $totals->first();
            $result[] = ['code' => $code, 'quantity' => $total['quantity'] ?? null, 'fuel_status' => self::status($total)];
        }

        return $result;
    }

    /**
     * Ships expected, waiting, berthed or departed during the day, with the state at its end.
     *
     * @return list<array<string, mixed>>
     */
    private function vessels(string $facility, string $from, string $until): array
    {
        $calls = DB::table('vessel_calls')->where('facility_id', $facility)->where('status', '!=', 'cancelled')
            ->where(fn (Builder $q) => $q->where('arrived_at', '<=', $until)->orWhere(fn (Builder $expected) => $expected->where(fn (Builder $late) => $late->whereNull('arrived_at')->orWhere('arrived_at', '>', $until))->whereBetween('expected_at', [$from, $until])))
            ->where(fn (Builder $q) => $q->whereNull('departed_at')->orWhere('departed_at', '>=', $from))->orderBy('expected_at')->orderBy('id')->get();
        $moved = [];
        foreach (['product_shipments', 'crude_shipments', 'crude_receipts', 'product_receipts'] as $table) {
            foreach ($this->approved($table, $facility)->whereIn('vessel_call_id', $calls->pluck('id'))->where('occurred_at', '<=', $until)->get(['vessel_call_id', 'quantity']) as $row) {
                $moved[$row->vessel_call_id] = bcadd($moved[$row->vessel_call_id] ?? '0', $row->quantity, 6);
            }
        }

        return $calls->map(fn (object $call) => [
            'id' => $call->id, 'carrier' => $call->vessel_name, 'number' => $call->voyage_no, 'purpose' => $call->purpose, 'cargo' => $call->cargo_name,
            'planned_quantity' => $call->planned_quantity, 'quantity' => $moved[$call->id] ?? null, 'business_date' => null,
            'port_status' => match (true) {
                $call->departed_at !== null && $call->departed_at <= $until => 'departed',
                $call->operation_started_at !== null && $call->operation_started_at <= $until => 'operating',
                $call->berthed_at !== null && $call->berthed_at <= $until => 'berthed',
                $call->arrived_at !== null && $call->arrived_at <= $until => 'arrived',
                default => 'scheduled',
            },
        ])->all();
    }

    /**
     * Pipeline and truck shipments of the day and the day before, as the printed report lists both.
     *
     * @return list<array<string, mixed>>
     */
    private function shipments(string $facility, CarbonImmutable $day): array
    {
        return DB::table('product_shipments as s')->join('product_catalog as p', 'p.id', '=', 's.product_id')->where('s.facility_id', $facility)->where('s.status', 'approved')->where('s.unit_code', 't')->whereNull('s.vessel_call_id')
            ->whereIn('s.business_date', [$day->format('Y-m-d'), $day->subDay()->format('Y-m-d')])->orderBy('s.occurred_at')->orderBy('s.id')
            ->get(['s.id', 's.destination_name', 's.source_reference', 's.transport_mode', 'p.name_ar', 's.quantity', 's.business_date'])
            ->map(fn (object $row) => ['id' => $row->id, 'carrier' => $row->destination_name, 'number' => $row->source_reference, 'purpose' => $row->transport_mode, 'cargo' => $row->name_ar, 'planned_quantity' => null, 'quantity' => $row->quantity, 'business_date' => $row->business_date, 'port_status' => 'shipped'])->all();
    }

    /** Records of the day that are not approved yet, and so are missing from the figures above. */
    private function pending(string $facility, string $date): int
    {
        return array_sum(array_map(fn (string $table) => DB::table($table)->where('facility_id', $facility)->where('business_date', $date)->whereIn('status', ['draft', 'submitted'])->count(),
            ['production_records', 'crude_feed_records', 'crude_receipts', 'energy_consumptions', 'tank_transfers', 'tank_measurements', 'product_receipts', 'product_shipments', 'crude_shipments', 'quality_releases', 'export_allocations']));
    }

    /**
     * @param  array<string, mixed>  $crude
     * @param  array<string, array<string, mixed>>  $year
     * @return list<string>
     */
    private function warnings(array $crude, array $year): array
    {
        $warnings = [];
        $ratios = ['المكرر اليومي' => $crude['processed_ratio'], 'المستلم اليومي' => $crude['received_ratio'], 'رصيد الخام' => $crude['stock_ratio'], 'المكرر من بداية السنة' => $year['processed']['ratio'], 'المستلم من بداية السنة' => $year['received']['ratio']];
        foreach ($ratios as $name => $ratio) {
            if ($ratio !== null && (bccomp($ratio, '6', 3) < 0 || bccomp($ratio, '10', 3) > 0)) {
                $warnings[] = $name.': '.$ratio.' برميل للطن خارج المدى المعقول (6 إلى 10). راجع الطن والبرميل.';
            }
        }
        foreach (['processed' => 'المكرر من بداية السنة', 'received' => 'المستلم من بداية السنة'] as $kind => $name) {
            if ($year[$kind]['difference'] !== null && bccomp($year[$kind]['difference'], '0', 6) !== 0) {
                $warnings[] = $name.': الرقم المكتوب يختلف عن المحسوب من السجلات بفرق '.rtrim(rtrim($year[$kind]['difference'], '0'), '.').' طن.';
            }
        }

        return $warnings;
    }
}
