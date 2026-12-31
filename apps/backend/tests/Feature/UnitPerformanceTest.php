<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccessControl;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class UnitPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private User $reviewer;

    private string $facility;

    private string $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-03-20 12:00:00');
        $this->facility = DB::table('facilities')->where('code', 'ZAWIYA')->value('id');
        $this->unit = DB::table('refinery_units')->where('code', 'ASPHALT_ZAWIYA')->value('id');
        $this->operator = $this->actor(['engineering.read', 'production.write', 'planning.write']);
        $this->reviewer = $this->actor(['engineering.read', 'production.approve', 'planning.approve']);
    }

    /** @param list<string> $permissions */
    private function actor(array $permissions, ?string $facility = null, ?string $unit = null): User
    {
        $user = User::factory()->create();
        $role = (string) Str::uuid();
        DB::table('roles')->insert(['id' => $role, 'code' => 'T'.Str::random(8), 'name_ar' => 'دور '.$role]);
        AccessControl::saveVersion($role, 1, ['name_ar' => 'دور', 'description' => null, 'department_id' => null, 'active' => true, 'permissions' => $permissions], 'test', null);
        DB::table('user_roles')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'role_id' => $role, 'facility_id' => $facility, 'unit_id' => $unit]);

        return $user;
    }

    private function product(string $code): string
    {
        return DB::table('product_catalog')->where('code', $code)->value('id');
    }

    /** @param array<string, mixed> $fields */
    private function create(string $resource, string $month, array $fields): TestResponse
    {
        return $this->actingAs($this->operator)->postJson("/api/v1/$resource", $fields + ['facility_id' => $this->facility, 'unit_id' => $this->unit, 'period_month' => $month, 'unit_code' => 't', 'source_reference' => 'synthetic', 'available_at' => '2026-03-01T00:00:00Z']);
    }

    /** @param array<string, mixed> $fields */
    private function submitted(string $resource, string $month, array $fields): string
    {
        $id = $this->create($resource, $month, $fields)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/$resource/$id/submit")->assertOk();

        return $id;
    }

    private function decide(string $resource, string $id, string $action = 'approve'): TestResponse
    {
        return $this->actingAs($this->reviewer)->postJson("/api/v1/$resource/$id/$action", ['reason' => 'قرار مراجعة تجريبي']);
    }

    /** @param array<string, mixed> $fields */
    private function approved(string $resource, string $month, array $fields): string
    {
        $id = $this->submitted($resource, $month, $fields);
        $this->decide($resource, $id)->assertOk();

        return $id;
    }

    /** @return array<string, mixed> */
    private function performance(string $from, string $to): array
    {
        return $this->actingAs($this->operator)->getJson("/api/v1/unit-performance?unit_id=$this->unit&period_from=$from&period_to=$to")->assertOk()->json('data');
    }

    public function test_asphalt_unit_reproduces_the_reported_yields_and_factors(): void
    {
        $this->approved('unit-operations', '2026-01', ['operating_days' => '0', 'quantity' => '0', 'stop_reason' => 'عدم توفر سعة تخزينية', 'product_id' => $this->product('TOPPED_CRUDE')]);
        $this->approved('unit-operations', '2026-02', ['operating_days' => '21', 'quantity' => '48707', 'stop_reason' => 'صيانة', 'product_id' => $this->product('TOPPED_CRUDE')]);
        $this->approved('unit-feed-targets', '2026-01', ['quantity' => '55404']);
        $this->approved('unit-feed-targets', '2026-02', ['quantity' => '55404']);
        $this->approved('production-records', '2026-02', ['product_id' => $this->product('ASPHALT'), 'quantity' => '28682']);
        $this->approved('production-records', '2026-02', ['product_id' => $this->product('VACUUM_GAS_OIL'), 'quantity' => '18263']);

        $data = $this->performance('2026-01', '2026-02');

        $this->assertSame([59, '35.59', '43.96', 'valid'], [$data['totals']['calendar_days'], $data['totals']['service_factor'], $data['totals']['productivity_factor'], $data['totals']['unit_status']]);
        $this->assertSame('38.000', $data['totals']['stopped_days']);
        $yields = collect($data['products']['rows'])->pluck('yield_pct', 'product_name');
        $this->assertEquals(['أسفلت' => '58.89', 'ديزل خوائي' => '37.5'], $yields->all());
        $this->assertSame(['1762.000000', '3.62'], [$data['products']['difference'], $data['products']['difference_pct']]);
    }

    public function test_a_missing_month_is_never_counted_as_zero(): void
    {
        $this->approved('unit-operations', '2026-01', ['operating_days' => '31', 'quantity' => '1000', 'product_id' => $this->product('TOPPED_CRUDE')]);
        $this->approved('unit-feed-targets', '2026-01', ['quantity' => '2000']);
        $this->submitted('unit-operations', '2026-02', ['operating_days' => '28', 'quantity' => '900', 'product_id' => $this->product('TOPPED_CRUDE')]);

        $data = $this->performance('2026-01', '2026-02');

        $this->assertSame(['100', '50', 'valid'], [$data['months'][0]['service_factor'], $data['months'][0]['productivity_factor'], $data['months'][0]['unit_status']]);
        $this->assertSame([null, null, 'missing_actual'], [$data['months'][1]['service_factor'], $data['months'][1]['feed'], $data['months'][1]['unit_status']]);
        $this->assertNull($data['totals']['service_factor']);
        $this->assertNull($data['totals']['feed']);
        $this->assertNull($data['products']['difference']);
    }

    public function test_crude_feed_records_supply_the_feed_and_disagreement_is_a_conflict(): void
    {
        foreach (['SHARARA' => '850', 'HAMADA' => '150'] as $crude => $quantity) {
            foreach (['2026-01', '2026-02'] as $month) {
                $this->approved('crude-feed-records', $month, ['crude_id' => DB::table('crude_catalog')->where('code', $crude)->value('id'), 'quantity' => $quantity]);
            }
        }
        $this->approved('unit-operations', '2026-01', ['operating_days' => '31', 'quantity' => null]);
        $this->approved('unit-operations', '2026-02', ['operating_days' => '28', 'quantity' => '999']);

        $months = $this->performance('2026-01', '2026-02')['months'];

        $this->assertSame(['1000.000000', 'missing_target'], [$months[0]['feed'], $months[0]['unit_status']]);
        $this->assertSame([null, 'source_conflict'], [$months[1]['feed'], $months[1]['unit_status']]);
    }

    public function test_impossible_entries_and_second_approvals_are_refused(): void
    {
        $this->create('unit-operations', '2026-02', ['operating_days' => '29', 'quantity' => '1'])->assertStatus(422);
        $this->create('unit-operations', '2026-02', ['operating_days' => '20', 'quantity' => '1'])->assertStatus(422);
        $this->create('unit-operations', '2026-02', ['operating_days' => '0', 'quantity' => '1', 'stop_reason' => 'توقف'])->assertStatus(422);
        $this->create('unit-operations', '2026-03', ['operating_days' => '31', 'quantity' => '1'])->assertStatus(422);
        $this->create('unit-operations', '2026-02', ['operating_days' => '28', 'quantity' => '1', 'unit_id' => null])->assertStatus(422);
        $this->create('unit-feed-targets', '2026-02', ['quantity' => null])->assertStatus(422);

        $first = $this->approved('unit-operations', '2026-02', ['operating_days' => '28', 'quantity' => '10']);
        $second = $this->submitted('unit-operations', '2026-02', ['operating_days' => '28', 'quantity' => '20']);
        $this->decide('unit-operations', $second)->assertStatus(409);
        $this->approved('unit-operations', '2026-02', ['operating_days' => '27', 'quantity' => '30', 'stop_reason' => 'صيانة', 'replaces_id' => $first, 'notes' => 'تصحيح القراءة']);
        $this->assertSame('30.000000', $this->performance('2026-02', '2026-02')['totals']['feed']);
    }

    public function test_indicators_need_permission_and_stay_inside_the_scope(): void
    {
        $this->approved('unit-operations', '2026-02', ['operating_days' => '28', 'quantity' => '10']);
        $url = "/api/v1/unit-performance?unit_id=$this->unit&period_from=2026-02&period_to=2026-02";
        $this->actingAs($this->actor(['quality.read']))->getJson($url)->assertForbidden();
        $elsewhere = (string) Str::uuid();
        DB::table('facilities')->insert(['id' => $elsewhere, 'code' => 'OTHER', 'name_ar' => 'مرفق آخر']);
        $this->actingAs($this->actor(['engineering.read'], $elsewhere))->getJson($url)->assertOk()->assertJsonPath('data.totals.feed', null);
        $this->actingAs($this->operator)->getJson("/api/v1/unit-performance?unit_id=$this->unit&period_from=2025-01&period_to=2026-02")->assertStatus(422);
    }

    public function test_pending_work_lists_only_what_this_user_can_decide(): void
    {
        $id = $this->submitted('unit-operations', '2026-02', ['operating_days' => '28', 'quantity' => '10']);
        $this->create('unit-operations', '2026-01', ['operating_days' => '31', 'quantity' => '10'])->assertCreated();
        $list = fn (User $user) => $this->actingAs($user)->getJson('/api/v1/pending-work')->assertOk()->json('data');

        $waiting = $list($this->reviewer);
        $this->assertSame([1, 'unit-operations', 1], [$waiting['total'], $waiting['approvals'][0]['resource'], $waiting['approvals'][0]['count']]);
        $this->assertSame(0, $list($this->operator)['total']);
        $this->assertSame(0, $list($this->actor(['quality.approve']))['total']);
        $elsewhere = (string) Str::uuid();
        DB::table('facilities')->insert(['id' => $elsewhere, 'code' => 'OTHER', 'name_ar' => 'مرفق آخر']);
        $this->assertSame(0, $list($this->actor(['production.approve'], $elsewhere))['total']);

        // The author never sees their own record as waiting for them, even with approval permission.
        DB::table('unit_operations')->where('id', $id)->update(['created_by' => $this->reviewer->id]);
        $this->assertSame(0, $list($this->reviewer)['total']);
        DB::table('unit_operations')->where('id', $id)->update(['created_by' => $this->operator->id]);

        $this->decide('unit-operations', $id, 'reject')->assertOk();
        $this->assertSame(0, $list($this->reviewer)['total']);
        $this->assertSame([['id' => 'unit-operations', 'resource' => 'unit-operations', 'count' => 1]], $list($this->operator)['returned']);
        $this->submitted('unit-operations', '2026-02', ['operating_days' => '28', 'quantity' => '11', 'replaces_id' => $id, 'notes' => 'تصحيح بعد الرفض']);
        $this->assertSame([], $list($this->operator)['returned']);
    }

    public function test_pending_work_covers_the_reviews_with_their_own_screens(): void
    {
        $common = ['facility_id' => $this->facility, 'source_reference' => 'synthetic', 'created_by' => $this->operator->id, 'created_at' => now()];
        DB::table('unit_status_intervals')->insert($common + ['id' => (string) Str::uuid(), 'unit_id' => $this->unit, 'state' => 'trip', 'started_at' => now(), 'known_at' => now(), 'status' => 'pending']);
        DB::table('quality_specifications')->insert($common + ['id' => (string) Str::uuid(), 'product_id' => $this->product('ASPHALT'), 'parameter_code' => 'X', 'name_ar' => 'X', 'unit_code' => 't', 'spec_min' => '1', 'effective_from' => '2026-01-01', 'version' => 1, 'status' => 'pending']);
        $reviewer = $this->actor(['production.approve', 'quality.approve', 'planning.approve', 'imports.approve', 'events.approve', 'movement.approve', 'distribution.approve']);

        $rows = $this->actingAs($reviewer)->getJson('/api/v1/pending-work')->assertOk()->json('data.approvals');
        $this->assertEqualsCanonicalizing(['unit-status-intervals', 'quality-specifications'], array_column($rows, 'resource'));

        // A specification covers the whole facility, so a reviewer limited to one unit does not get it.
        $limited = $this->actor(['production.approve', 'quality.approve'], $this->facility, $this->unit);
        $rows = $this->actingAs($limited)->getJson('/api/v1/pending-work')->assertOk()->json('data.approvals');
        $this->assertSame(['unit-status-intervals'], array_column($rows, 'resource'));
    }
}
