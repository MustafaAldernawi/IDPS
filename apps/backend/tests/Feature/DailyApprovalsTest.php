<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DailyReportPdf;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DailyApprovalsTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-04-19';

    private string $facility;

    /** @var array<string, User> */
    private array $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-04-20 12:00:00');
        $this->facility = DB::table('facilities')->where('code', 'ZAWIYA')->value('id');
        foreach (['supervisor' => 'DAILY_SUPERVISOR', 'coordinator' => 'DAILY_COORDINATOR', 'manager' => 'DAILY_MANAGER'] as $key => $role) {
            $this->users[$key] = $this->actor([$role]);
        }
    }

    /** @param list<string> $roles */
    private function actor(array $roles, ?string $facility = null): User
    {
        $user = User::factory()->create();
        foreach ($roles as $role) {
            DB::table('user_roles')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'role_id' => DB::table('roles')->where('code', $role)->value('id'), 'facility_id' => $facility]);
        }

        return $user;
    }

    /** @return array<string, mixed> */
    private function report(string $as = 'supervisor'): array
    {
        return $this->actingAs($this->users[$as])->getJson("/api/v1/daily-report?facility_id=$this->facility&date=".self::DAY)->assertOk()->json('data');
    }

    private function save(string $capacity): TestResponse
    {
        $version = $this->report()['sheet']['lock_version'] ?? 0;

        return $this->putJson('/api/v1/daily-report', ['facility_id' => $this->facility, 'date' => self::DAY, 'lock_version' => $version, 'source_reference' => 'تقرير تجريبي', 'values' => [['metric' => 'capacity.CDU_1', 'quantity' => $capacity]]]);
    }

    private function approve(string $step, ?User $user = null, ?string $fingerprint = null): TestResponse
    {
        $fingerprint ??= $this->report()['approval']['fingerprint'];

        return $this->actingAs($user ?? $this->users[$step])->postJson('/api/v1/daily-report/approve', ['facility_id' => $this->facility, 'date' => self::DAY, 'step' => $step, 'fingerprint' => $fingerprint]);
    }

    private function approveAll(): void
    {
        foreach (array_keys($this->users) as $step) {
            $this->approve($step)->assertOk();
        }
    }

    /** @param array<string, mixed> $extra */
    private function insertRecord(string $table, array $extra): void
    {
        DB::table($table)->insert($extra + ['id' => (string) Str::uuid(), 'facility_id' => $this->facility, 'period_month' => '2026-04', 'business_date' => self::DAY, 'unit_code' => 't', 'source_reference' => 'x', 'created_by' => $this->users['supervisor']->id, 'available_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_three_people_approve_in_order_and_the_day_is_locked(): void
    {
        $this->approve('supervisor')->assertConflict();
        $this->save('90')->assertCreated();
        $this->approve('coordinator')->assertConflict();
        $this->approve('manager', $this->users['supervisor'])->assertForbidden();
        $this->approve('supervisor')->assertOk()->assertJsonPath('data.approval.state', 'in_review')->assertJsonPath('data.approval.next_step', 'coordinator');
        $this->save('95')->assertConflict();
        $this->approve('manager')->assertConflict();
        $this->approve('coordinator')->assertOk();
        $pending = $this->approve('manager')->assertOk()->json('data.approval');
        $this->assertSame(['approved', null, 1], [$pending['state'], $pending['next_step'], $pending['revision_no']]);
        $this->assertSame([$this->users['supervisor']->name, $this->users['coordinator']->name, $this->users['manager']->name], array_column($pending['steps'], 'approver_name'));
        $this->save('95')->assertConflict();
        $this->approve('supervisor')->assertConflict();
        $this->assertSame(3, DB::table('audit_logs')->where('resource_type', 'daily-reports')->where('action', 'approve')->count());
    }

    public function test_one_person_cannot_approve_twice(): void
    {
        $both = $this->actor(['DAILY_SUPERVISOR', 'DAILY_COORDINATOR']);
        $this->save('90')->assertCreated();
        $this->approve('supervisor', $both)->assertOk()->assertJsonPath('data.approval.may_approve', false);
        $this->approve('coordinator', $both)->assertForbidden();
        $this->approve('coordinator')->assertOk();
    }

    public function test_approvers_approve_the_frozen_figures_they_saw(): void
    {
        $this->save('90')->assertCreated();
        $stale = $this->report()['approval']['fingerprint'];
        $crude = DB::table('crude_catalog')->value('id');
        $this->insertRecord('crude_feed_records', ['crude_id' => $crude, 'quantity' => '10000', 'status' => 'approved']);
        $this->approve('supervisor', null, $stale)->assertConflict();
        $this->approve('supervisor')->assertOk();

        DB::table('crude_feed_records')->update(['quantity' => '12000']);
        $data = $this->report('coordinator');
        $this->assertSame(['10000.000000', true], [$data['crude']['processed'], $data['approval']['sources_changed']]);
        $this->approve('coordinator')->assertOk();
        $this->approve('manager')->assertOk()->assertJsonPath('data.crude.processed', '10000.000000');
    }

    public function test_a_returned_report_is_edited_and_approved_again(): void
    {
        $this->save('90')->assertCreated();
        $version = $this->approve('supervisor')->assertOk()->json('data.approval.version_id');
        $return = fn (string $as, string $reason = 'الرقم يحتاج مراجعة') => $this->actingAs($this->users[$as])->postJson('/api/v1/daily-report/return', ['version_id' => $version, 'reason' => $reason]);
        $return('manager')->assertForbidden();
        $return('coordinator', 'قصير')->assertUnprocessable();
        $pending = $return('coordinator')->assertOk()->json('data.approval');
        $this->assertSame(['draft', 'الرقم يحتاج مراجعة', $this->users['coordinator']->name], [$pending['state'], $pending['returned']['reason'], $pending['returned']['by']]);
        $return('coordinator')->assertConflict();
        $this->save('95')->assertOk();
        $this->approveAll();
        $pending = $this->report()['approval'];
        $this->assertSame([1, ['approved', 'returned']], [$pending['revision_no'], array_column($pending['versions'], 'status')]);
    }

    public function test_a_correction_keeps_the_approved_version_until_it_is_approved_again(): void
    {
        $this->save('90')->assertCreated();
        $this->approveAll();
        $first = $this->report()['approval']['version_id'];
        $correct = fn (string $as) => $this->actingAs($this->users[$as])->postJson('/api/v1/daily-report/correct', ['facility_id' => $this->facility, 'date' => self::DAY, 'reason' => 'خطأ في نسبة الطاقة']);
        $correct('manager')->assertForbidden();
        $correct('supervisor')->assertOk()->assertJsonPath('data.approval.state', 'correcting');
        $correct('supervisor')->assertConflict();
        $this->save('80')->assertOk();
        $this->assertSame('approved', DB::table('daily_report_versions')->where('id', $first)->value('status'));
        $this->approve('supervisor')->assertOk();
        $this->approve('coordinator')->assertOk();
        $this->assertSame('approved', DB::table('daily_report_versions')->where('id', $first)->value('status'));
        $pending = $this->approve('manager')->assertOk()->json('data.approval');
        $this->assertSame(['approved', 2, ['approved', 'superseded']], [$pending['state'], $pending['revision_no'], array_column($pending['versions'], 'status')]);

        $old = $this->getJson("/api/v1/daily-report/versions/$first")->assertOk()->json('data');
        $this->assertSame(['90.000000', 'superseded'], [$old['sheet']['values']['capacity.CDU_1']['quantity'], $old['version']['status']]);
        $this->actingAs($this->actor(['LAB_ENGINEER']))->getJson("/api/v1/daily-report/versions/$first")->assertForbidden();
    }

    public function test_quality_decisions_come_before_the_first_approval(): void
    {
        $this->save('90')->assertCreated();
        $this->insertRecord('laboratory_samples', ['parameter_code' => 'FLASH_POINT', 'quantity' => '50', 'status' => 'submitted']);
        $this->assertCount(1, $this->report()['approval']['blockers']);
        $this->approve('supervisor')->assertConflict();
        DB::table('laboratory_samples')->update(['status' => 'approved']);
        $this->approve('supervisor')->assertOk();
    }

    public function test_the_next_approver_sees_the_waiting_report(): void
    {
        $this->save('90')->assertCreated();
        $this->approve('supervisor')->assertOk();
        $waiting = fn (string $as): array => array_column($this->actingAs($this->users[$as])->getJson('/api/v1/pending-work')->assertOk()->json('data.approvals'), 'count', 'resource');
        $this->assertSame([['daily-reports' => 1], [], []], [$waiting('coordinator'), $waiting('manager'), $waiting('supervisor')]);
        $this->assertSame([self::DAY], $this->report('coordinator')['approval']['waiting_dates']);
    }

    public function test_approving_follows_the_facility_scope(): void
    {
        $other = (string) Str::uuid();
        DB::table('facilities')->insert(['id' => $other, 'code' => 'OTHER', 'name_ar' => 'مرفق آخر', 'timezone_name' => 'Africa/Tripoli']);
        $this->save('90')->assertCreated();
        $this->approve('supervisor', $this->actor(['DAILY_SUPERVISOR'], $other))->assertForbidden();
    }

    public function test_an_altered_snapshot_is_refused(): void
    {
        $this->save('90')->assertCreated();
        $this->approve('supervisor')->assertOk();
        $fingerprint = $this->report()['approval']['fingerprint'];
        DB::table('daily_report_versions')->update(['snapshot' => DB::raw("REPLACE(snapshot, '90.000000', '99.000000')")]);
        $this->approve('coordinator', null, $fingerprint)->assertStatus(500);
        $this->assertSame(1, DB::table('daily_report_approvals')->count());
    }

    public function test_the_database_keeps_one_version_in_force(): void
    {
        $this->save('90')->assertCreated();
        $this->approveAll();
        $row = (array) DB::table('daily_report_versions')->first();
        unset($row['active_key']);
        $this->expectException(QueryException::class);
        DB::table('daily_report_versions')->insert(['id' => (string) Str::uuid(), 'attempt_no' => 2] + $row);
    }

    private function pdf(string $form, string $extra = ''): TestResponse
    {
        return $this->get("/api/v1/daily-report/pdf?facility_id=$this->facility&date=".self::DAY."&form=$form$extra", ['Accept' => 'application/json']);
    }

    /** @param array<string, mixed> $changes */
    private function dispatch(string $version, array $changes = []): TestResponse
    {
        return $this->postJson('/api/v1/daily-report/dispatches', $changes + ['version_id' => $version, 'form' => 'both', 'recipient' => 'الإدارة العامة', 'channel' => 'email', 'sent_at' => '2026-04-20T14:00']);
    }

    public function test_both_forms_are_printed_for_readers_only(): void
    {
        $this->save('90')->assertCreated();
        $this->approveAll();
        $id = $this->report()['approval']['version_id'];
        foreach (['detailed', 'summary'] as $form) {
            foreach (['', "&version_id=$id"] as $extra) {
                $response = $this->pdf($form, $extra)->assertOk()->assertHeader('Content-Type', 'application/pdf');
                $this->assertStringStartsWith('%PDF-', $response->getContent());
            }
        }
        $this->assertSame(4, DB::table('audit_logs')->where('resource_id', $id)->where('action', 'export')->count());
        $this->pdf('other')->assertUnprocessable();
        $this->pdf('summary', '&version_id='.Str::uuid())->assertNotFound();
        $this->actingAs($this->actor(['LAB_ENGINEER']));
        $this->pdf('summary')->assertForbidden();
    }

    public function test_printed_text_follows_the_state_and_shows_unknown_as_a_dash(): void
    {
        $this->save('90')->assertCreated();
        $report = json_decode(json_encode($this->report()), true);
        $labels = [];
        View::composer('reports.daily-*', function ($view) use (&$labels): void {
            $data = $view->getData();
            if (isset($data['state'])) {
                $labels[$data['version']['status']] = [$data['state'], $data['value']('capacity.CDU_1'), $data['value']('capacity.CDU_2'), $data['n']('1234567.500000'), $data['n']('0.000000')];
            }
        });
        foreach (['approved', 'draft', 'superseded'] as $status) {
            app(DailyReportPdf::class)->render('summary', $report, ['id' => null, 'status' => $status] + $report['approval'], 'مصفاة');
        }
        $this->assertSame(['', '90', '—', '1,234,567.5', '0'], $labels['approved']);
        $this->assertSame('مسودة غير معتمدة', $labels['draft'][0]);
        $this->assertStringContainsString('نسخة قديمة', $labels['superseded'][0]);
    }

    public function test_sending_is_recorded_for_the_version_in_force(): void
    {
        $this->save('90')->assertCreated();
        $draft = $this->approve('supervisor')->assertOk()->json('data.approval.version_id');
        $this->dispatch($draft)->assertConflict();
        $this->approve('coordinator')->assertOk();
        $this->approve('manager')->assertOk();
        $this->dispatch($draft, ['sent_at' => '2026-04-20T13:59'])->assertUnprocessable();
        $this->dispatch($draft, ['sent_at' => '2026-04-20T14:01'])->assertUnprocessable();
        $log = $this->dispatch($draft)->assertCreated()->json('data.approval.dispatches');
        $this->assertSame(['الإدارة العامة', '2026-04-20 12:00:00.000000', 1], [$log[0]['recipient'], $log[0]['sent_at'], $log[0]['revision_no']]);
        $this->dispatch($draft)->assertConflict();

        $cancel = "/api/v1/daily-report/dispatches/{$log[0]['id']}/cancel";
        $this->postJson($cancel, ['reason' => 'قصير'])->assertUnprocessable();
        $this->actingAs($this->actor(['PRODUCTION_ENGINEER']))->postJson($cancel, ['reason' => 'سُجلت الجهة بالخطأ'])->assertForbidden();
        $this->dispatch($draft)->assertForbidden();
        $this->actingAs($this->users['manager'])->postJson($cancel, ['reason' => 'سُجلت الجهة بالخطأ'])->assertOk()->assertJsonPath('data.approval.dispatches.0.cancel_reason', 'سُجلت الجهة بالخطأ');
        $this->postJson($cancel, ['reason' => 'سُجلت الجهة بالخطأ'])->assertConflict();
        $this->dispatch($draft)->assertCreated()->assertJsonCount(2, 'data.approval.dispatches');
    }
}
