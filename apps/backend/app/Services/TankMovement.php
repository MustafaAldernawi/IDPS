<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Rules for every record that puts material into a tank, takes it out, measures it or releases it. */
class TankMovement
{
    public const TIMEZONE = 'Africa/Tripoli';

    public const TABLES = [
        'crude-receipts' => 'crude_receipts', 'tank-transfers' => 'tank_transfers', 'tank-measurements' => 'tank_measurements',
        'product-receipts' => 'product_receipts', 'quality-releases' => 'quality_releases', 'export-allocations' => 'export_allocations', 'product-shipments' => 'product_shipments', 'crude-shipments' => 'crude_shipments',
    ];

    private const QUANTITY = 'regex:/^\d{1,14}(\.\d{1,6})?$/';

    /** @return array<string, mixed> */
    public static function rules(string $resource): array
    {
        $vessel = 'nullable|prohibited_unless:transport_mode,sea|uuid|exists:vessel_calls,id';

        return [
            'facility_id' => 'required|uuid|exists:facilities,id',
            'tank_id' => $resource === 'crude-shipments' ? 'nullable|required_if:origin_kind,tank|prohibited_unless:origin_kind,tank|uuid|exists:tanks,id' : 'required|uuid|exists:tanks,id',
            'occurred_at' => 'required|date|before_or_equal:now',
            'quantity' => $resource === 'tank-measurements' ? ['required', self::QUANTITY] : ['required', self::QUANTITY, 'numeric', 'gt:0'],
            'source_reference' => 'required|string|max:500',
            'notes' => 'nullable|string|max:2000',
            'replaces_id' => 'nullable|uuid',
        ] + match ($resource) {
            'crude-receipts' => [
                'crude_id' => 'required|uuid|exists:crude_catalog,id',
                'source_name' => 'required|string|max:255',
                'transport_mode' => 'required|in:sea,pipeline',
                'carrier_name' => 'required|string|max:255',
                'carrier_quantity' => ['nullable', self::QUANTITY, 'numeric', 'gt:0'],
                'vessel_call_id' => $vessel,
            ],
            'tank-transfers' => [
                'destination_kind' => 'required|in:unit,utility,tank',
                'to_tank_id' => 'nullable|required_if:destination_kind,tank|prohibited_unless:destination_kind,tank|uuid|different:tank_id|exists:tanks,id',
                'destination_unit_id' => 'nullable|required_if:destination_kind,unit|prohibited_unless:destination_kind,unit|uuid|exists:refinery_units,id',
                'utility_name' => 'nullable|required_if:destination_kind,utility|prohibited_unless:destination_kind,utility|string|max:255',
            ],
            'product-receipts' => [
                'product_id' => 'required|uuid|exists:product_catalog,id',
                'source_kind' => 'required|in:production,import',
                'source_unit_id' => 'nullable|required_if:source_kind,production|prohibited_unless:source_kind,production|uuid|exists:refinery_units,id',
                'supplier_name' => 'nullable|required_if:source_kind,import|prohibited_unless:source_kind,import|string|max:255',
                'transport_mode' => 'nullable|required_if:source_kind,import|prohibited_unless:source_kind,import|in:sea,pipeline,road',
                'vessel_call_id' => $vessel,
            ],
            'quality-releases' => [
                'blend_batch_id' => 'nullable|uuid|exists:blend_batches,id',
            ],
            'export-allocations' => [
                'release_id' => 'required|uuid|exists:quality_releases,id',
                'buyer_name' => 'required|string|max:255',
                'vessel_call_id' => 'nullable|uuid|exists:vessel_calls,id',
            ],
            'product-shipments' => [
                'release_id' => 'nullable|required_if:destination_kind,local|uuid|exists:quality_releases,id',
                'allocation_id' => 'nullable|prohibited_unless:destination_kind,export|uuid|exists:export_allocations,id',
                'destination_kind' => 'required|in:local,export',
                'region' => 'nullable|required_if:destination_kind,local|prohibited_unless:destination_kind,local|in:western_region,other_region',
                'destination_name' => 'required|string|max:255',
                'transport_mode' => 'required|in:sea,pipeline,road',
                'vessel_call_id' => $vessel,
            ],
            'crude-shipments' => [
                'origin_kind' => 'required|in:tank,depot',
                'depot_name' => 'nullable|required_if:origin_kind,depot|prohibited_unless:origin_kind,depot|string|max:255',
                'crude_id' => 'required|uuid|exists:crude_catalog,id',
                'owner_name' => 'required|string|max:255',
                'destination_name' => 'required|string|max:255',
                'quantity_bbl' => ['nullable', self::QUANTITY, 'numeric', 'gt:0'],
                'vessel_call_id' => 'nullable|uuid|exists:vessel_calls,id',
            ],
            default => [],
        };
    }

    /**
     * Check the tanks and fill what follows from them. Runs in the caller's transaction; the
     * tank rows stay locked so their unit and content cannot change underneath the record.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function prepare(string $resource, array $data): array
    {
        $data['tank_id'] ??= null;
        $tanks = self::tanks([$data['tank_id'], $data['to_tank_id'] ?? null], $data['facility_id']);
        // Crude exported straight from the depot never enters a refinery tank and is reported in tonnes.
        $tank = $data['tank_id'] === null ? (object) ['crude_id' => $data['crude_id'], 'unit_code' => 't'] : $tanks[$data['tank_id']];
        if (in_array($resource, ['crude-receipts', 'crude-shipments'], true)) {
            abort_unless($data['crude_id'] === $tank->crude_id, 422, 'نوع الخام لا يطابق الخام المخصص لهذا الخزان.');
        } elseif ($resource === 'product-receipts') {
            abort_unless($data['product_id'] === $tank->product_id, 422, 'المنتج لا يطابق محتوى هذا الخزان.');
        } elseif (in_array($resource, ['quality-releases', 'export-allocations', 'product-shipments'], true)) {
            abort_if($tank->product_id === null, 422, 'اختر خزان منتج، وليس خزان خام.');
            $data['product_id'] = $tank->product_id;
        }
        if (! empty($data['to_tank_id'])) {
            $to = $tanks[$data['to_tank_id']];
            abort_unless($to->crude_id === $tank->crude_id && $to->product_id === $tank->product_id && $to->unit_code === $tank->unit_code, 422, 'النقل متاح فقط بين خزانين لهما نفس المحتوى ونفس وحدة القياس.');
        }
        foreach (['destination_unit_id', 'source_unit_id'] as $unit) {
            if (! empty($data[$unit])) {
                abort_unless(DB::table('refinery_units')->where('id', $data[$unit])->where('facility_id', $data['facility_id'])->exists(), 422, 'الوحدة لا تتبع المرفق المختار.');
            }
        }
        if (! empty($data['blend_batch_id'])) {
            self::batch($data['blend_batch_id'], $data['facility_id'], $data['tank_id']);
        }
        if (($data['destination_kind'] ?? null) === 'export') {
            abort_unless($data['transport_mode'] === 'sea', 422, 'التصدير يكون عبر البحر.');
        }
        if (! empty($data['vessel_call_id'])) {
            $purpose = ['crude-receipts' => 'discharge_crude', 'product-receipts' => 'discharge_material', 'product-shipments' => 'load_product', 'export-allocations' => 'load_product', 'crude-shipments' => 'load_crude'][$resource];
            $call = DB::table('vessel_calls')->where('id', $data['vessel_call_id'])->first();
            abort_unless($call->facility_id === $data['facility_id'] && $call->purpose === $purpose, 422, 'رحلة السفينة لا تطابق المرفق أو نوع العملية.');
            // An export is agreed before its ship arrives; a movement needs the ship at the port.
            $states = $resource === 'export-allocations' ? ['scheduled', 'arrived', 'berthed', 'operating'] : ['arrived', 'berthed', 'operating', 'departed'];
            abort_unless(in_array($call->status, $states, true), 422, $resource === 'export-allocations' ? 'رحلة السفينة ملغاة أو انتهت.' : 'لم يُسجّل وصول السفينة بعد.');
        }
        if ($resource === 'product-shipments') {
            $data = self::exportSource($data);
        }
        if (in_array($resource, ['product-shipments', 'export-allocations'], true)) {
            abort_unless(DB::table('quality_releases')->where('id', $data['release_id'])->where('tank_id', $data['tank_id'])->where('status', 'approved')->exists(), 422, 'اختر اعتماد جودة ساريًا لنفس الخزان.');
        }

        if (! empty($data['quantity_bbl']) && $tank->unit_code === 't') {
            // Any crude weighs between about 0.10 and 0.17 t per barrel; outside that the two numbers were mixed up.
            $barrels = bcdiv($data['quantity_bbl'], $data['quantity'], 6);
            abort_if(bccomp($barrels, '6', 6) < 0 || bccomp($barrels, '10', 6) > 0, 422, 'الكمية بالبرميل لا تتناسب مع الكمية بالطن. راجع الرقمين.');
        }

        return self::times($data['occurred_at']) + ['unit_code' => $tank->unit_code, 'available_at' => now('UTC')->format('Y-m-d H:i:s.u')] + $data;
    }

    /**
     * An export ships what was agreed, so its quality approval follows from the export release.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function exportSource(array $data): array
    {
        $data['allocation_id'] ??= null;
        $data['release_id'] ??= null;
        if ($data['destination_kind'] !== 'export') {
            return $data;
        }
        $old = empty($data['replaces_id']) ? null : DB::table('product_shipments')->where('id', $data['replaces_id'])->first(['destination_kind', 'allocation_id', 'release_id']);
        if ($data['allocation_id'] === null) {
            // Only a correction of an export recorded before allocations existed goes without one.
            abort_unless($old?->destination_kind === 'export' && $old->allocation_id === null, 422, 'اختر الإفراج للتصدير الخاص بهذه الشحنة.');
            $data['release_id'] ??= $old->release_id;

            return $data;
        }
        $allocation = DB::table('export_allocations')->where('id', $data['allocation_id'])->first();
        abort_unless(($allocation->status === 'approved' || $old?->allocation_id === $allocation->id) && $allocation->tank_id === $data['tank_id'], 422, 'اختر إفراجًا للتصدير معتمدًا لنفس الخزان.');
        $data['release_id'] = $allocation->release_id;

        return $data;
    }

    /**
     * A blend moves stock only when every tank is named; otherwise it stays a document without stock effect.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function prepareBlend(array $data): array
    {
        $sources = array_column($data['components'], 'tank_id');
        if (empty($data['tank_id'])) {
            abort_if(array_filter($sources) !== [] || ! empty($data['occurred_at']), 422, 'حدّد خزان الناتج ووقت الخلط وخزان كل مكوّن، أو اتركها كلها فارغة.');

            return $data;
        }
        abort_unless(count(array_filter($sources)) === count($data['components']) && ! empty($data['occurred_at']) && $data['quantity'] !== null, 422, 'حدّد وقت الخلط والكمية وخزان كل مكوّن حتى تُخصم المكونات من المخزون.');
        $tanks = self::tanks([$data['tank_id'], ...$sources], $data['facility_id']);
        foreach ([$data, ...$data['components']] as $item) {
            $tank = $tanks[$item['tank_id']];
            abort_unless($tank->product_id === $item['product_id'] && $tank->unit_code === $item['unit_code'], 422, 'المنتج أو وحدة القياس لا يطابقان الخزان: '.$tank->name_ar);
        }
        $units = array_unique([$data['unit_code'], ...array_column($data['components'], 'unit_code')]);
        if (count($units) === 1 && DB::table('measurement_units')->where('code', $units[0])->value('dimension') === 'mass') {
            $sum = array_reduce($data['components'], fn (string $total, array $item) => bcadd($total, $item['quantity'], 6), '0');
            abort_if(bccomp($data['quantity'], $sum, 6) > 0, 422, 'وزن الناتج أكبر من مجموع المكونات.');
        }
        $times = self::times($data['occurred_at']);
        abort_unless($times['period_month'] === $data['period_month'], 422, 'وقت الخلط خارج شهر القياس.');

        return ['occurred_at' => $times['occurred_at'], 'business_date' => $data['business_date'] ?? $times['business_date']] + $data;
    }

    /** @param array<string, mixed> $data */
    public static function checkSample(array $data): void
    {
        if (! empty($data['blend_batch_id'])) {
            $batch = self::batch($data['blend_batch_id'], $data['facility_id'], $data['tank_id'] ?? null);
            abort_unless($batch->product_id === ($data['product_id'] ?? null), 422, 'منتج العينة لا يطابق دفعة الخلط.');
        }
        if (! empty($data['tank_id'])) {
            abort_unless(self::tanks([$data['tank_id']], $data['facility_id'])[$data['tank_id']]->product_id === ($data['product_id'] ?? null), 422, 'منتج العينة لا يطابق محتوى الخزان.');
        }
    }

    /**
     * Taken before any other read of an approval, so what follows sees every approval that finished first.
     */
    public static function lockTanks(string $resource, object $row): void
    {
        if ($resource !== 'blend-batches' && ! isset(self::TABLES[$resource])) {
            return;
        }
        if ($row->tank_id === null && $resource === 'crude-shipments') {
            DB::table('facilities')->where('id', $row->facility_id)->lockForUpdate()->first(['id']);

            return;
        }
        $ids = [$row->tank_id, $row->to_tank_id ?? null];
        if ($resource === 'blend-batches') {
            $ids = [...$ids, ...DB::table('blend_components')->where('blend_batch_id', $row->id)->lockForUpdate()->pluck('tank_id')->all()];
        }
        DB::table('tanks')->whereIn('id', array_values(array_unique(array_filter($ids))))->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** The same movement approved twice would be counted twice. */
    public static function ensureNotRepeated(string $table, object $row, ?object $original): void
    {
        $columns = match ($table) {
            'tank_transfers' => ['to_tank_id', 'destination_unit_id', 'utility_name'],
            'tank_measurements' => [],
            'crude_shipments' => ['source_reference', 'crude_id'],
            default => ['source_reference'],
        };
        $query = DB::table($table)->where('status', 'approved')->when($original, fn (Builder $q) => $q->where('id', '!=', $original->id));
        foreach (['tank_id', 'occurred_at', ...$columns] as $column) {
            $query->where($column, $row->{$column});
        }
        // A locking read sees approvals committed while this transaction waited; a plain read would not.
        abort_if($query->lockForUpdate()->first(['id']) !== null, 409, 'يوجد سجل معتمد لنفس الوقت والمستند أو الخزان. صحّحه بمراجعة تصحيحية بدل اعتماد سجل ثانٍ.');
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public static function names(array $record): array
    {
        $name = fn (string $table, ?string $id, string $column = 'name_ar') => $id === null ? null : DB::table($table)->where('id', $id)->value($column);
        $record['tank_name'] = $name('tanks', $record['tank_id'] ?? null);
        if (array_key_exists('utility_name', $record) || ($record['destination_kind'] ?? null) === 'tank') {
            $record['destination_name'] = match ($record['destination_kind']) {
                'tank' => $name('tanks', $record['to_tank_id']),
                'unit' => $name('refinery_units', $record['destination_unit_id']),
                default => $record['utility_name'],
            };
        }
        if (isset($record['origin_kind'])) {
            $record['origin_name'] = $record['tank_name'] ?? $record['depot_name'];
        }
        if (isset($record['source_kind'])) {
            $record['source_name'] = $record['source_kind'] === 'production' ? $name('refinery_units', $record['source_unit_id']) : $record['supplier_name'];
        }
        if (! empty($record['vessel_call_id'])) {
            $record['vessel_name'] = $name('vessel_calls', $record['vessel_call_id'], 'vessel_name');
        }
        if (! empty($record['blend_batch_id'])) {
            $record['batch_code'] = $name('blend_batches', $record['blend_batch_id'], 'batch_code');
        }
        if (! empty($record['release_id'])) {
            $record['release_reference'] = $name('quality_releases', $record['release_id'], 'source_reference');
        }

        if (! empty($record['allocation_id'])) {
            $record['allocation_reference'] = $name('export_allocations', $record['allocation_id'], 'source_reference');
        }

        return $record;
    }

    public static function tankInUse(string $tankId): bool
    {
        $columns = array_map(fn (string $table) => [$table, 'tank_id'], [...array_values(self::TABLES), 'blend_batches', 'blend_components', 'laboratory_samples']);
        foreach ([...$columns, ['tank_transfers', 'to_tank_id']] as [$table, $column]) {
            if (DB::table($table)->where($column, $tankId)->exists()) {
                return true;
            }
        }

        return false;
    }

    public static function localDate(string $utc): string
    {
        return CarbonImmutable::parse($utc, 'UTC')->setTimezone(self::TIMEZONE)->format('Y-m-d');
    }

    /** @return array{occurred_at: string, period_month: string, business_date: string} */
    private static function times(string $value): array
    {
        $utc = CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s.u');
        $date = self::localDate($utc);

        return ['occurred_at' => $utc, 'period_month' => substr($date, 0, 7), 'business_date' => $date];
    }

    /**
     * @param  list<string|null>  $ids
     * @return array<string, object>
     */
    private static function tanks(array $ids, string $facilityId): array
    {
        $tanks = DB::table('tanks')->whereIn('id', array_values(array_unique(array_filter($ids))))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($tanks as $tank) {
            abort_unless($tank->facility_id === $facilityId, 422, 'الخزان لا يتبع المرفق المختار.');
            abort_unless((bool) $tank->active, 422, 'الخزان معطّل: '.$tank->name_ar);
        }

        return $tanks->all();
    }

    private static function batch(string $id, string $facilityId, ?string $tankId): object
    {
        $batch = DB::table('blend_batches')->where('id', $id)->first();
        abort_unless($batch->facility_id === $facilityId && $batch->status === 'approved', 422, 'اختر دفعة خلط معتمدة من نفس المرفق.');
        abort_if($tankId !== null && $batch->tank_id !== $tankId, 422, 'دفعة الخلط ليست في هذا الخزان.');

        return $batch;
    }
}
