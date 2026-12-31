<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $uuid = static fn (Blueprint $t, string $name) => $t->char($name, 36)->charset('ascii')->collation('ascii_bin');

        Schema::create('tanks', function (Blueprint $t) use ($uuid): void {
            $uuid($t, 'id')->primary();
            $uuid($t, 'facility_id');
            $uuid($t, 'crude_id');
            $t->string('code', 64)->unique();
            $t->string('name_ar', 255);
            $t->decimal('capacity', 20, 6);
            $t->string('unit_code', 64);
            $t->boolean('active')->default(true);
            $t->foreign('facility_id')->references('id')->on('facilities');
            $t->foreign('crude_id')->references('id')->on('crude_catalog');
            $t->foreign('unit_code')->references('code')->on('measurement_units');
        });
        DB::statement('ALTER TABLE tanks ADD CONSTRAINT chk_tanks_capacity CHECK (capacity > 0)');

        $record = static function (Blueprint $t) use ($uuid): void {
            $uuid($t, 'id')->primary();
            $uuid($t, 'facility_id');
            $uuid($t, 'unit_id')->nullable();
            $uuid($t, 'tank_id');
            $t->dateTime('occurred_at', 6);
            $t->char('period_month', 7)->index();
            $t->date('business_date');
            $t->decimal('quantity', 20, 6);
            $t->string('unit_code', 64);
            $t->string('source_reference', 500);
            $t->text('notes')->nullable();
            $t->string('status', 24)->default('draft')->index();
            $t->unsignedInteger('revision_no')->default(1);
            $uuid($t, 'replaces_id')->nullable()->index();
            $uuid($t, 'created_by');
            $uuid($t, 'approved_by')->nullable();
            $t->dateTime('available_at', 6);
            $t->dateTime('approved_at', 6)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('facility_id')->references('id')->on('facilities');
            $t->foreign('unit_id')->references('id')->on('refinery_units');
            $t->foreign('tank_id')->references('id')->on('tanks');
            $t->foreign('unit_code')->references('code')->on('measurement_units');
            $t->foreign('created_by')->references('id')->on('users');
            $t->foreign('approved_by')->references('id')->on('users');
            $t->index(['tank_id', 'status', 'occurred_at']);
        };
        Schema::create('crude_receipts', function (Blueprint $t) use ($record, $uuid): void {
            $record($t);
            $uuid($t, 'crude_id');
            $t->string('source_name', 255);
            $t->string('transport_mode', 16);
            $t->string('carrier_name', 255);
            $t->decimal('carrier_quantity', 20, 6)->nullable();
            $t->foreign('crude_id')->references('id')->on('crude_catalog');
        });
        Schema::create('tank_transfers', function (Blueprint $t) use ($record, $uuid): void {
            $record($t);
            $t->string('destination_kind', 16);
            $uuid($t, 'to_tank_id')->nullable();
            $uuid($t, 'destination_unit_id')->nullable();
            $t->string('utility_name', 255)->nullable();
            $t->foreign('to_tank_id')->references('id')->on('tanks');
            $t->foreign('destination_unit_id')->references('id')->on('refinery_units');
            $t->index(['to_tank_id', 'status', 'occurred_at']);
        });
        Schema::create('tank_measurements', function (Blueprint $t) use ($record): void {
            $record($t);
        });
        DB::statement('ALTER TABLE crude_receipts ADD CONSTRAINT chk_crude_receipts_qty CHECK (quantity > 0 AND (carrier_quantity IS NULL OR carrier_quantity > 0))');
        DB::statement("ALTER TABLE tank_transfers ADD CONSTRAINT chk_tank_transfers CHECK (quantity > 0 AND (
            (destination_kind = 'tank' AND to_tank_id IS NOT NULL AND to_tank_id <> tank_id AND destination_unit_id IS NULL AND utility_name IS NULL)
            OR (destination_kind = 'unit' AND destination_unit_id IS NOT NULL AND to_tank_id IS NULL AND utility_name IS NULL)
            OR (destination_kind = 'utility' AND utility_name IS NOT NULL AND to_tank_id IS NULL AND destination_unit_id IS NULL)))");
        DB::statement('ALTER TABLE tank_measurements ADD CONSTRAINT chk_tank_measurements_qty CHECK (quantity >= 0)');
    }

    /** Drops tanks and every recorded movement. Back up first if real records exist. */
    public function down(): void
    {
        foreach (['tank_measurements', 'tank_transfers', 'crude_receipts', 'tanks'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
