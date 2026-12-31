<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blend_batches', function (Blueprint $t) {
            $t->string('batch_code', 64)->nullable();
        });
        Schema::table('monthly_observations', function (Blueprint $t) {
            $t->uuid('source_file_id')->charset('ascii')->collation('ascii_bin')->nullable()->change();
            $t->uuid('import_row_id')->charset('ascii')->collation('ascii_bin')->nullable()->change();
            $t->uuid('production_record_id')->charset('ascii')->collation('ascii_bin')->nullable()->unique();
            $t->foreign('production_record_id')->references('id')->on('production_records');
        });

        // Approval is the first moment an imported value is known to be usable, so nothing earlier is assumed.
        DB::table('monthly_observations')->whereNull('available_at')->whereNotNull('approved_at')->update(['available_at' => DB::raw('approved_at')]);

        $records = DB::table('production_records as r')->join('product_catalog as p', 'p.id', '=', 'r.product_id')
            ->where('r.status', 'approved')->whereNull('r.unit_id')->whereNull('r.business_date')->whereNull('r.shift_code')->where('r.unit_code', 't')->whereNotNull('r.quantity')
            ->get(['r.*', 'p.code as product_code'])->groupBy(fn (object $row) => $row->facility_id.'|'.$row->period_month.'|'.$row->product_code);
        foreach ($records as $group) {
            $record = $group->first();
            $fact = ['facility_id' => $record->facility_id, 'period_month' => $record->period_month, 'metric_code' => 'product', 'item_code' => $record->product_code, 'actual_or_target' => 'actual', 'report_status' => 'actual'];
            if ($group->count() > 1 || DB::table('monthly_observations')->where($fact)->where('status', 'approved')->exists()) {
                continue;
            }
            DB::table('monthly_observations')->insert($fact + ['id' => (string) Str::uuid(), 'production_record_id' => $record->id, 'quantity' => $record->quantity, 'unit_code' => 't', 'status' => 'approved', 'available_at' => $record->available_at, 'created_by' => $record->created_by, 'approved_by' => $record->approved_by, 'approved_at' => $record->approved_at]);
        }
    }

    /** Published copies are removed; their production records stay. Fails if a forecast evaluation already cites one. */
    public function down(): void
    {
        $published = DB::table('monthly_observations')->whereNotNull('production_record_id')->pluck('id');
        DB::table('monthly_observations')->whereIn('supersedes_id', $published)->update(['supersedes_id' => null]);
        DB::table('monthly_observations')->whereIn('id', $published)->delete();
        Schema::table('monthly_observations', function (Blueprint $t) {
            $t->dropForeign(['production_record_id']);
            $t->dropUnique(['production_record_id']);
            $t->dropColumn('production_record_id');
            $t->uuid('source_file_id')->charset('ascii')->collation('ascii_bin')->nullable(false)->change();
            $t->uuid('import_row_id')->charset('ascii')->collation('ascii_bin')->nullable(false)->change();
        });
        Schema::table('blend_batches', function (Blueprint $t) {
            $t->dropColumn('batch_code');
        });
    }
};
