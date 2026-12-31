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
        Schema::create('daily_sheets', function (Blueprint $t): void {
            $this->id($t, 'id')->primary();
            $this->id($t, 'facility_id');
            $t->date('business_date');
            $t->string('weather_code', 16)->nullable();
            $t->string('port_code', 16)->nullable();
            $t->text('remarks')->nullable();
            $t->string('source_reference', 500);
            $t->unsignedInteger('lock_version')->default(1);
            $this->id($t, 'created_by');
            $this->id($t, 'updated_by');
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['facility_id', 'business_date']);
            $t->foreign('facility_id')->references('id')->on('facilities');
            $t->foreign('created_by')->references('id')->on('users');
            $t->foreign('updated_by')->references('id')->on('users');
        });
        Schema::create('daily_sheet_values', function (Blueprint $t): void {
            $this->id($t, 'sheet_id');
            $t->string('metric', 64)->charset('ascii')->collation('ascii_bin');
            $t->decimal('quantity', 20, 6)->nullable();
            $t->string('unit_code', 16);
            $t->string('flag', 16)->nullable();
            $t->primary(['sheet_id', 'metric']);
            $t->foreign('sheet_id')->references('id')->on('daily_sheets');
        });
        DB::statement("ALTER TABLE daily_sheet_values ADD CONSTRAINT chk_daily_sheet_values CHECK ((quantity IS NOT NULL AND quantity >= 0 AND (flag IS NULL OR flag = 'at_least')) OR (quantity IS NULL AND flag IS NOT NULL AND flag = 'shutdown'))");
        Schema::table('vessel_calls', function (Blueprint $t): void {
            $t->string('voyage_no', 64)->nullable();
            $t->string('cargo_name', 255)->nullable();
            $t->decimal('planned_quantity', 20, 6)->nullable();
        });
    }

    /** Drops the daily sheets and the cargo details of vessel calls. Back up first if real records exist. */
    public function down(): void
    {
        Schema::table('vessel_calls', fn (Blueprint $t) => $t->dropColumn(['voyage_no', 'cargo_name', 'planned_quantity']));
        Schema::dropIfExists('daily_sheet_values');
        Schema::dropIfExists('daily_sheets');
    }
};
