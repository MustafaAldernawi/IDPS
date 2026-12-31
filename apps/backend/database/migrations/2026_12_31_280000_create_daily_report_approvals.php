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
        Schema::create('daily_report_versions', function (Blueprint $t): void {
            $this->id($t, 'id')->primary();
            $this->id($t, 'facility_id');
            $t->date('business_date');
            $t->unsignedInteger('attempt_no');
            $t->unsignedInteger('revision_no');
            $t->string('status', 16);
            $t->string('next_step', 16)->nullable();
            // Kept as text: a JSON column reorders keys, and the fingerprint covers the exact bytes.
            $t->longText('snapshot');
            $t->char('sha256', 64)->charset('ascii')->collation('ascii_bin');
            $t->char('content_sha256', 64)->charset('ascii')->collation('ascii_bin');
            $t->text('correction_reason')->nullable();
            $this->id($t, 'created_by');
            $t->dateTime('created_at', 6);
            $this->id($t, 'returned_by')->nullable();
            $t->dateTime('returned_at', 6)->nullable();
            $t->text('return_reason')->nullable();
            // One version in approval and one in force per day; MySQL ignores the null of the others.
            $t->string('active_key', 80)->charset('ascii')->collation('ascii_bin')->nullable()->storedAs("CASE WHEN status IN ('in_review', 'approved') THEN CONCAT(facility_id, '|', business_date, '|', status) END")->unique();
            $t->unique(['facility_id', 'business_date', 'attempt_no'], 'daily_report_versions_attempt_unique');
            $t->index(['status', 'next_step']);
            $t->foreign('facility_id')->references('id')->on('facilities');
            $t->foreign('created_by')->references('id')->on('users');
            $t->foreign('returned_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE daily_report_versions ADD CONSTRAINT chk_daily_report_versions CHECK (status IN ('in_review', 'approved', 'returned', 'superseded') AND (status = 'in_review') = (next_step IS NOT NULL) AND (status = 'returned') = (return_reason IS NOT NULL))");
        Schema::create('daily_report_approvals', function (Blueprint $t): void {
            $this->id($t, 'id')->primary();
            $this->id($t, 'version_id');
            $t->string('step', 16);
            $this->id($t, 'user_id');
            $t->string('approver_name', 255);
            $t->char('sha256', 64)->charset('ascii')->collation('ascii_bin');
            $t->dateTime('approved_at', 6);
            $t->unique(['version_id', 'step']);
            $t->unique(['version_id', 'user_id']);
            $t->foreign('version_id')->references('id')->on('daily_report_versions');
            $t->foreign('user_id')->references('id')->on('users');
        });
        Schema::table('daily_sheets', fn (Blueprint $t) => $t->text('correction_reason')->nullable());
    }

    /** Drops every approved report. Back up first if real records exist. */
    public function down(): void
    {
        Schema::table('daily_sheets', fn (Blueprint $t) => $t->dropColumn('correction_reason'));
        Schema::dropIfExists('daily_report_approvals');
        Schema::dropIfExists('daily_report_versions');
    }
};
