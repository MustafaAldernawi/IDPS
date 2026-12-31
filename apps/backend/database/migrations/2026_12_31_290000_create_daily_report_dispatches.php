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
        Schema::create('daily_report_dispatches', function (Blueprint $t): void {
            $this->id($t, 'id')->primary();
            $this->id($t, 'version_id');
            $t->string('form', 16);
            $t->string('recipient', 255);
            $t->string('channel', 16);
            $t->dateTime('sent_at', 6);
            $t->text('note')->nullable();
            $this->id($t, 'created_by');
            $t->dateTime('created_at', 6);
            $this->id($t, 'cancelled_by')->nullable();
            $t->dateTime('cancelled_at', 6)->nullable();
            $t->text('cancel_reason')->nullable();
            $t->index(['version_id', 'sent_at']);
            $t->foreign('version_id')->references('id')->on('daily_report_versions');
            $t->foreign('created_by')->references('id')->on('users');
            $t->foreign('cancelled_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE daily_report_dispatches ADD CONSTRAINT chk_daily_report_dispatches CHECK (form IN ('detailed', 'summary', 'both') AND channel IN ('email', 'paper', 'other') AND (cancelled_at IS NULL) = (cancel_reason IS NULL) AND (cancelled_at IS NULL) = (cancelled_by IS NULL))");
    }

    /** Drops the sending log. Back up first if real records exist. */
    public function down(): void
    {
        Schema::dropIfExists('daily_report_dispatches');
    }
};
