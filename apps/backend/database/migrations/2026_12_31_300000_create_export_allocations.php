<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function id(Blueprint $t, string $name): ColumnDefinition
    {
        return $t->char($name, 36)->charset('ascii')->collation('ascii_bin');
    }

    public function up(): void
    {
        Schema::create('export_allocations', function (Blueprint $t): void {
            $this->id($t, 'id')->primary();
            $this->id($t, 'facility_id');
            $this->id($t, 'unit_id')->nullable();
            $t->char('period_month', 7)->index();
            $t->string('unit_code', 64);
            $t->string('source_reference', 500);
            $t->text('notes')->nullable();
            $t->string('status', 24)->default('draft')->index();
            $t->unsignedInteger('revision_no')->default(1);
            $this->id($t, 'replaces_id')->nullable()->index();
            $this->id($t, 'created_by');
            $this->id($t, 'approved_by')->nullable();
            foreach (['available_at', 'created_at', 'updated_at'] as $time) {
                $t->dateTime($time, 6);
            }
            $t->dateTime('approved_at', 6)->nullable();
            $this->id($t, 'tank_id');
            $this->id($t, 'product_id');
            $t->dateTime('occurred_at', 6);
            $t->date('business_date');
            $t->decimal('quantity', 20, 6);
            $this->id($t, 'release_id');
            $t->string('buyer_name', 255);
            $this->id($t, 'vessel_call_id')->nullable();
            $t->index(['tank_id', 'status', 'occurred_at']);
            foreach (['facility_id' => 'facilities', 'unit_id' => 'refinery_units', 'created_by' => 'users', 'approved_by' => 'users', 'tank_id' => 'tanks', 'product_id' => 'product_catalog', 'release_id' => 'quality_releases', 'vessel_call_id' => 'vessel_calls'] as $column => $table) {
                $t->foreign($column)->references('id')->on($table);
            }
            $t->foreign('unit_code')->references('code')->on('measurement_units');
        });
        DB::statement('ALTER TABLE export_allocations ADD CONSTRAINT chk_export_allocations CHECK (quantity > 0)');
        Schema::table('product_shipments', function (Blueprint $t): void {
            // Null on exports recorded before this step existed.
            $this->id($t, 'allocation_id')->nullable();
            $t->foreign('allocation_id')->references('id')->on('export_allocations');
        });
        DB::statement("ALTER TABLE product_shipments ADD CONSTRAINT chk_product_shipments_allocation CHECK (allocation_id IS NULL OR destination_kind = 'export')");
    }

    /** Drops every export release and its link to shipments. Back up first if real records exist. */
    public function down(): void
    {
        DB::statement('ALTER TABLE product_shipments DROP CONSTRAINT chk_product_shipments_allocation');
        Schema::table('product_shipments', function (Blueprint $t): void {
            $t->dropForeign(['allocation_id']);
            $t->dropColumn('allocation_id');
        });
        Schema::dropIfExists('export_allocations');
    }
};
