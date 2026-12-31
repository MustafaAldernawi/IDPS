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

    /** Columns shared by every record that waits for independent approval. */
    private function record(Blueprint $t): void
    {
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
        $t->foreign('facility_id')->references('id')->on('facilities');
        $t->foreign('unit_id')->references('id')->on('refinery_units');
        $t->foreign('unit_code')->references('code')->on('measurement_units');
        $t->foreign('created_by')->references('id')->on('users');
        $t->foreign('approved_by')->references('id')->on('users');
    }

    private function tankRecord(Blueprint $t): void
    {
        $this->record($t);
        $this->id($t, 'tank_id');
        $this->id($t, 'product_id');
        $t->dateTime('occurred_at', 6);
        $t->date('business_date');
        $t->decimal('quantity', 20, 6);
        $t->foreign('tank_id')->references('id')->on('tanks');
        $t->foreign('product_id')->references('id')->on('product_catalog');
        $t->index(['tank_id', 'status', 'occurred_at']);
    }

    public function up(): void
    {
        Schema::table('tanks', function (Blueprint $t): void {
            $this->id($t, 'crude_id')->nullable()->change();
            $t->string('content_kind', 16)->default('crude');
            $this->id($t, 'product_id')->nullable();
            $t->foreign('product_id')->references('id')->on('product_catalog');
        });
        DB::statement("ALTER TABLE tanks ADD CONSTRAINT chk_tanks_content CHECK ((content_kind = 'crude' AND crude_id IS NOT NULL AND product_id IS NULL) OR (content_kind = 'product' AND product_id IS NOT NULL AND crude_id IS NULL))");

        Schema::create('vessel_calls', function (Blueprint $t): void {
            $this->id($t, 'id')->primary();
            $this->id($t, 'facility_id');
            $t->string('vessel_name', 255);
            $t->string('purpose', 24);
            $t->string('berth', 64)->nullable();
            $t->string('source_reference', 500);
            $t->text('notes')->nullable();
            $t->string('status', 24)->default('scheduled')->index();
            $t->unsignedInteger('lock_version')->default(1);
            $t->dateTime('expected_at', 6);
            foreach (['arrived_at', 'operation_started_at', 'departed_at'] as $time) {
                $t->dateTime($time, 6)->nullable();
            }
            $this->id($t, 'created_by');
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('facility_id')->references('id')->on('facilities');
            $t->foreign('created_by')->references('id')->on('users');
        });
        Schema::table('crude_receipts', function (Blueprint $t): void {
            $this->id($t, 'vessel_call_id')->nullable();
            $t->foreign('vessel_call_id')->references('id')->on('vessel_calls');
        });

        Schema::create('product_receipts', function (Blueprint $t): void {
            $this->tankRecord($t);
            $t->string('source_kind', 16);
            $this->id($t, 'source_unit_id')->nullable();
            $t->string('supplier_name', 255)->nullable();
            $t->string('transport_mode', 16)->nullable();
            $this->id($t, 'vessel_call_id')->nullable();
            $t->foreign('source_unit_id')->references('id')->on('refinery_units');
            $t->foreign('vessel_call_id')->references('id')->on('vessel_calls');
        });
        DB::statement("ALTER TABLE product_receipts ADD CONSTRAINT chk_product_receipts CHECK (quantity > 0 AND (
            (source_kind = 'production' AND source_unit_id IS NOT NULL AND supplier_name IS NULL AND transport_mode IS NULL AND vessel_call_id IS NULL)
            OR (source_kind = 'import' AND source_unit_id IS NULL AND supplier_name IS NOT NULL AND transport_mode IS NOT NULL)))");

        Schema::table('blend_batches', function (Blueprint $t): void {
            $this->id($t, 'tank_id')->nullable();
            $t->dateTime('occurred_at', 6)->nullable();
            $t->foreign('tank_id')->references('id')->on('tanks');
            $t->index(['tank_id', 'status', 'occurred_at']);
        });
        Schema::table('blend_components', function (Blueprint $t): void {
            $this->id($t, 'tank_id')->nullable();
            $t->foreign('tank_id')->references('id')->on('tanks');
        });
        Schema::table('laboratory_samples', function (Blueprint $t): void {
            $this->id($t, 'tank_id')->nullable();
            $this->id($t, 'blend_batch_id')->nullable();
            $t->foreign('tank_id')->references('id')->on('tanks');
            $t->foreign('blend_batch_id')->references('id')->on('blend_batches');
        });

        Schema::create('quality_releases', function (Blueprint $t): void {
            $this->tankRecord($t);
            $this->id($t, 'blend_batch_id')->nullable();
            $t->foreign('blend_batch_id')->references('id')->on('blend_batches');
        });
        DB::statement('ALTER TABLE quality_releases ADD CONSTRAINT chk_quality_releases CHECK (quantity > 0)');

        Schema::create('product_shipments', function (Blueprint $t): void {
            $this->tankRecord($t);
            $this->id($t, 'release_id');
            $t->string('destination_kind', 16);
            $t->string('region', 32)->nullable();
            $t->string('destination_name', 255);
            $t->string('transport_mode', 16);
            $this->id($t, 'vessel_call_id')->nullable();
            $t->foreign('release_id')->references('id')->on('quality_releases');
            $t->foreign('vessel_call_id')->references('id')->on('vessel_calls');
        });
        DB::statement("ALTER TABLE product_shipments ADD CONSTRAINT chk_product_shipments CHECK (quantity > 0 AND (
            (destination_kind = 'local' AND region IS NOT NULL) OR (destination_kind = 'export' AND region IS NULL AND transport_mode = 'sea')))");

        Schema::create('utility_outputs', function (Blueprint $t): void {
            $this->record($t);
            $t->date('business_date')->nullable();
            $t->string('shift_code', 32)->nullable();
            $t->string('utility_code', 32);
            $t->decimal('quantity', 20, 6)->nullable();
        });
        DB::statement('ALTER TABLE utility_outputs ADD CONSTRAINT chk_utility_outputs CHECK (quantity IS NULL OR quantity >= 0)');

        Schema::table('users', function (Blueprint $t): void {
            $t->boolean('must_change_password')->default(false);
            $t->dateTime('password_expires_at', 6)->nullable();
        });
    }

    /** Drops product tanks and every record tied to them. Back up first if real records exist. */
    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['must_change_password', 'password_expires_at']));
        foreach (['utility_outputs', 'product_shipments', 'quality_releases', 'product_receipts'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('laboratory_samples', function (Blueprint $t): void {
            $t->dropForeign(['tank_id']);
            $t->dropForeign(['blend_batch_id']);
            $t->dropColumn(['tank_id', 'blend_batch_id']);
        });
        Schema::table('blend_components', function (Blueprint $t): void {
            $t->dropForeign(['tank_id']);
            $t->dropColumn('tank_id');
        });
        Schema::table('blend_batches', function (Blueprint $t): void {
            $t->dropForeign(['tank_id']);
            $t->dropIndex(['tank_id', 'status', 'occurred_at']);
            $t->dropColumn(['tank_id', 'occurred_at']);
        });
        Schema::table('crude_receipts', function (Blueprint $t): void {
            $t->dropForeign(['vessel_call_id']);
            $t->dropColumn('vessel_call_id');
        });
        Schema::dropIfExists('vessel_calls');
        $products = DB::table('tanks')->where('content_kind', 'product')->pluck('id');
        DB::table('tank_transfers')->whereIn('tank_id', $products)->delete();
        DB::table('tank_measurements')->whereIn('tank_id', $products)->delete();
        DB::table('tanks')->whereIn('id', $products)->delete();
        DB::statement('ALTER TABLE tanks DROP CONSTRAINT chk_tanks_content');
        Schema::table('tanks', function (Blueprint $t): void {
            $t->dropForeign(['product_id']);
            $t->dropColumn(['product_id', 'content_kind']);
            $this->id($t, 'crude_id')->nullable(false)->change();
        });
    }
};
