<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Publishes approved facility-level monthly production entered by form as monthly observations,
 * the series used by datasets and forecasts. Daily, shift and unit records are never rolled up.
 * An approved imported fact keeps its place; a different entered value is reported as a conflict.
 */
class MonthlyProduction
{
    public static function publish(object $record, ?object $replaced): void
    {
        $previous = $replaced ? DB::table('monthly_observations')->where('production_record_id', $replaced->id)->where('status', 'approved')->lockForUpdate()->first() : null;
        if ($previous) {
            DB::table('monthly_observations')->where('id', $previous->id)->update(['status' => 'superseded']);
        }
        if ($record->unit_id !== null || $record->business_date !== null || $record->shift_code !== null || $record->unit_code !== 't' || $record->quantity === null) {
            return;
        }
        $fact = ['facility_id' => $record->facility_id, 'period_month' => $record->period_month, 'metric_code' => 'product', 'item_code' => DB::table('product_catalog')->where('id', $record->product_id)->value('code'), 'actual_or_target' => 'actual', 'report_status' => 'actual'];
        if (DB::table('monthly_observations')->where($fact)->where('status', 'approved')->lockForUpdate()->exists()) {
            return;
        }
        DB::table('monthly_observations')->insert($fact + ['id' => (string) Str::uuid(), 'production_record_id' => $record->id, 'quantity' => $record->quantity, 'unit_code' => 't', 'revision_no' => ($previous->revision_no ?? 0) + 1, 'supersedes_id' => $previous?->id, 'status' => 'approved', 'available_at' => $record->available_at, 'created_by' => $record->created_by, 'approved_by' => $record->approved_by, 'approved_at' => $record->approved_at]);
    }

    /** @return list<string> months whose approved entered value differs from the approved observation */
    public static function conflicts(string $facilityId, string $productCode): array
    {
        return DB::table('production_records as r')->join('product_catalog as p', 'p.id', '=', 'r.product_id')
            ->join('monthly_observations as o', fn ($join) => $join->on('o.facility_id', '=', 'r.facility_id')->on('o.period_month', '=', 'r.period_month')->on('o.item_code', '=', 'p.code'))
            ->where('r.facility_id', $facilityId)->where('p.code', $productCode)->where('r.status', 'approved')
            ->whereNull('r.unit_id')->whereNull('r.business_date')->whereNull('r.shift_code')->where('r.unit_code', 't')->whereNotNull('r.quantity')
            ->where('o.status', 'approved')->where('o.metric_code', 'product')->where('o.actual_or_target', 'actual')->where('o.report_status', 'actual')
            ->where(fn (Builder $query) => $query->whereColumn('o.quantity', '!=', 'r.quantity')->orWhere('o.unit_code', '!=', 't'))
            ->distinct()->orderBy('r.period_month')->pluck('r.period_month')->all();
    }
}
