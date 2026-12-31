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
        Schema::create('berths', function (Blueprint $t): void {
            $this->id($t, 'id')->primary();
            $this->id($t, 'facility_id');
            $t->string('code', 64)->unique();
            $t->string('name_ar', 255);
            $t->boolean('active')->default(true);
            $t->foreign('facility_id')->references('id')->on('facilities');
        });
        Schema::table('vessel_calls', function (Blueprint $t): void {
            $this->id($t, 'berth_id')->nullable();
            $t->dateTime('berthed_at', 6)->nullable();
            $t->foreign('berth_id')->references('id')->on('berths');
            $t->index(['berth_id', 'berthed_at']);
        });

        Schema::create('berth_closures', function (Blueprint $t): void {
            $this->id($t, 'id')->primary();
            $this->id($t, 'facility_id');
            $this->id($t, 'berth_id');
            $t->string('reason_code', 32);
            $t->dateTime('started_at', 6);
            $t->dateTime('ended_at', 6)->nullable();
            $t->string('source_reference', 500);
            $t->text('notes')->nullable();
            $t->string('status', 24)->default('recorded');
            $t->unsignedInteger('lock_version')->default(1);
            $this->id($t, 'created_by');
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('facility_id')->references('id')->on('facilities');
            $t->foreign('berth_id')->references('id')->on('berths');
            $t->foreign('created_by')->references('id')->on('users');
            $t->index(['berth_id', 'started_at']);
        });
        DB::statement('ALTER TABLE berth_closures ADD CONSTRAINT chk_berth_closures CHECK (ended_at IS NULL OR ended_at > started_at)');

        Schema::create('crude_shipments', function (Blueprint $t): void {
            $this->id($t, 'id')->primary();
            $this->id($t, 'facility_id');
            $this->id($t, 'unit_id')->nullable();
            $t->char('period_month', 7)->index();
            $t->string('origin_kind', 16);
            $this->id($t, 'tank_id')->nullable();
            $t->string('depot_name', 255)->nullable();
            $this->id($t, 'crude_id');
            $t->string('owner_name', 255);
            $t->string('destination_name', 255);
            $this->id($t, 'vessel_call_id')->nullable();
            $t->dateTime('occurred_at', 6);
            $t->date('business_date');
            $t->decimal('quantity', 20, 6);
            $t->string('unit_code', 64);
            $t->decimal('quantity_bbl', 20, 6)->nullable();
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
            $t->foreign('tank_id')->references('id')->on('tanks');
            $t->foreign('crude_id')->references('id')->on('crude_catalog');
            $t->foreign('vessel_call_id')->references('id')->on('vessel_calls');
            $t->foreign('unit_code')->references('code')->on('measurement_units');
            $t->foreign('created_by')->references('id')->on('users');
            $t->foreign('approved_by')->references('id')->on('users');
            $t->index(['tank_id', 'status', 'occurred_at']);
        });
        DB::statement("ALTER TABLE crude_shipments ADD CONSTRAINT chk_crude_shipments CHECK (quantity > 0 AND (quantity_bbl IS NULL OR quantity_bbl > 0) AND (
            (origin_kind = 'tank' AND tank_id IS NOT NULL AND depot_name IS NULL) OR (origin_kind = 'depot' AND tank_id IS NULL AND depot_name IS NOT NULL)))");
    }

    /** Drops crude shipments, berths and closures. Back up first if real records exist. */
    public function down(): void
    {
        Schema::dropIfExists('crude_shipments');
        Schema::dropIfExists('berth_closures');
        DB::table('vessel_calls')->where('status', 'berthed')->update(['status' => 'arrived']);
        Schema::table('vessel_calls', function (Blueprint $t): void {
            $t->dropForeign(['berth_id']);
            $t->dropIndex(['berth_id', 'berthed_at']);
            $t->dropColumn(['berth_id', 'berthed_at']);
        });
        Schema::dropIfExists('berths');
    }
};
