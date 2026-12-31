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

    private function record(Blueprint $t): void
    {
        $this->id($t, 'id')->primary();
        $this->id($t, 'facility_id');
        $this->id($t, 'unit_id');
        $t->char('period_month', 7);
        $t->date('business_date')->nullable();
        $t->string('shift_code', 32)->nullable();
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
        $t->foreign('facility_id')->references('id')->on('facilities');
        $t->foreign('unit_id')->references('id')->on('refinery_units');
        $t->foreign('unit_code')->references('code')->on('measurement_units');
        $t->foreign('created_by')->references('id')->on('users');
        $t->foreign('approved_by')->references('id')->on('users');
        $t->index(['unit_id', 'period_month', 'status']);
    }

    public function up(): void
    {
        Schema::create('unit_operations', function (Blueprint $t): void {
            $this->record($t);
            $this->id($t, 'product_id')->nullable();
            $t->decimal('quantity', 20, 6)->nullable();
            $t->decimal('operating_days', 5, 3);
            $t->string('stop_reason', 1000)->nullable();
            $t->foreign('product_id')->references('id')->on('product_catalog');
        });
        DB::statement('ALTER TABLE unit_operations ADD CONSTRAINT chk_unit_operations CHECK (operating_days BETWEEN 0 AND 31 AND (quantity IS NULL OR quantity >= 0))');
        Schema::create('unit_feed_targets', function (Blueprint $t): void {
            $this->record($t);
            $t->decimal('quantity', 20, 6);
        });
        DB::statement('ALTER TABLE unit_feed_targets ADD CONSTRAINT chk_unit_feed_targets CHECK (quantity >= 0)');
    }

    /** Drops unit operating records and feed targets. Back up first if real records exist. */
    public function down(): void
    {
        Schema::dropIfExists('unit_feed_targets');
        Schema::dropIfExists('unit_operations');
    }
};
