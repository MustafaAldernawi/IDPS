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

class MarineOperationsTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private User $reviewer;

    private string $facility;

    private string $crude;

    /** @var list<string> */
    private array $berths;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-04-20 12:00:00');
        $this->facility = DB::table('facilities')->where('code', 'ZAWIYA')->value('id');
        $this->crude = DB::table('crude_catalog')->where('code', 'SHARARA')->value('id');
        $this->berths = DB::table('berths')->orderBy('code')->pluck('id')->all();
        $this->operator = $this->actor(['catalogs.read', 'movement.read', 'movement.write', 'distribution.read', 'distribution.write', 'marine.write']);
        $this->reviewer = $this->actor(['movement.approve', 'distribution.approve']);
    }

    /** @param list<string> $permissions */
    private function actor(array $permissions, ?string $facility = null): User
    {
        $user = User::factory()->create();
        $role = (string) Str::uuid();
        DB::table('roles')->insert(['id' => $role, 'code' => 'T'.Str::random(8), 'name_ar' => 'دور '.$role]);
        AccessControl::saveVersion($role, 1, ['name_ar' => 'دور', 'description' => null, 'department_id' => null, 'active' => true, 'permissions' => $permissions], 'test', null);
        DB::table('user_roles')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'role_id' => $role, 'facility_id' => $facility]);

        return $user;
    }

    /** @param array<string, mixed> $data */
    private function send(string $path, array $data): TestResponse
    {
        return $this->actingAs($this->operator)->postJson("/api/v1/$path", $data + ['facility_id' => $this->facility, 'source_reference' => 'synthetic:'.Str::random(6)]);
    }

    /** @param array<string, mixed> $data */
    private function submitted(string $resource, array $data): string
    {
        $id = $this->send($resource, $data)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/$resource/$id/submit")->assertOk();

        return $id;
    }

    private function approve(string $resource, string $id): TestResponse
    {
        return $this->actingAs($this->reviewer)->postJson("/api/v1/$resource/$id/approve", ['reason' => 'قرار مراجعة تجريبي']);
    }

    /** @param array<string, string> $times */
    private function vessel(int $berth, string $purpose, array $times): string
    {
        $id = $this->send('vessel-calls', ['vessel_name' => 'سفينة '.Str::random(4), 'purpose' => $purpose, 'expected_at' => '2026-03-01T00:00:00Z'])->assertCreated()->json('data.id');
        $version = 1;
        foreach ($times as $action => $at) {
            $this->step($id, $action, $version++, $at, $berth)->assertOk();
        }

        return $id;
    }

    private function step(string $id, string $action, int $version, string $at, int $berth = 0): TestResponse
    {
        return $this->actingAs($this->operator)->postJson("/api/v1/vessel-calls/$id/$action", ['lock_version' => $version, 'at' => $at] + ($action === 'berth' ? ['berth_id' => $this->berths[$berth]] : []));
    }

    /** @param array<string, mixed> $fields */
    private function export(array $fields = []): array
    {
        return $fields + ['origin_kind' => 'depot', 'depot_name' => 'مستودع أكاكوس', 'crude_id' => $this->crude, 'occurred_at' => '2026-03-05T06:00:00Z', 'quantity' => '628882', 'quantity_bbl' => '4875516', 'owner_name' => 'شركة أكاكوس', 'destination_name' => 'ميناء تجريبي'];
    }

    public function test_occupancy_counts_berthed_time_and_closures_outside_it(): void
    {
        // March 2026 in Libya: 31 days from 2026-02-28 22:00 UTC. Waiting from the 1st to the 2nd is not occupancy.
        $this->vessel(0, 'load_crude', ['arrive' => '2026-03-01T00:00:00Z', 'berth' => '2026-03-02T00:00:00Z', 'start' => '2026-03-02T03:00:00Z', 'depart' => '2026-03-08T04:48:00Z']);
        $this->vessel(0, 'discharge_material', ['arrive' => '2026-02-20T00:00:00Z', 'berth' => '2026-02-25T00:00:00Z', 'start' => '2026-02-25T03:00:00Z', 'depart' => '2026-03-01T22:00:00Z']);
        $this->send('berth-closures', ['berth_id' => $this->berths[0], 'reason_code' => 'weather', 'started_at' => '2026-03-07T04:48:00Z', 'ended_at' => '2026-03-11T04:48:00Z'])->assertCreated();
        $cancelled = $this->send('berth-closures', ['berth_id' => $this->berths[1], 'reason_code' => 'weather', 'started_at' => '2026-03-07T00:00:00Z'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/berth-closures/$cancelled/cancel", ['lock_version' => 1, 'reason' => 'سُجّل على مرسى خاطئ'])->assertOk();

        $data = $this->actingAs($this->operator)->getJson('/api/v1/berth-occupancy?period_from=2026-03&period_to=2026-03')->assertOk()->json('data');
        $first = $data['berths'][0];
        // 6.2 + 1 days occupied of 31; closed for 3 days after the first vessel left.
        $this->assertSame(['23.23', '9.68', '0.00', '0.00', '67.10'], [$first['occupancy_pct'], $first['weather_pct'], $first['emergency_maintenance_pct'], $first['planned_maintenance_pct'], $first['free_pct']]);
        $this->assertSame([1, 1, 0], [$first['vessel_count'], $first['loading_count'], $first['discharge_count']]);
        $this->assertSame([null, 'no_records'], [$data['berths'][1]['occupancy_pct'], $data['berths'][1]['occupancy_status']]);
        $this->assertSame(0, $data['unplaced_calls']);
    }

    public function test_a_berth_holds_one_vessel_at_a_time(): void
    {
        $first = $this->vessel(0, 'load_crude', ['arrive' => '2026-03-01T00:00:00Z', 'berth' => '2026-03-05T00:00:00Z']);
        $second = $this->vessel(0, 'load_crude', ['arrive' => '2026-03-02T00:00:00Z']);
        $this->step($second, 'start', 2, '2026-03-06T00:00:00Z')->assertConflict();
        $this->step($second, 'berth', 2, '2026-03-06T00:00:00Z')->assertConflict();
        // An earlier stay entered late is accepted, but it may not run into the vessel that followed.
        $this->step($second, 'berth', 2, '2026-03-03T00:00:00Z')->assertOk();
        $this->step($second, 'start', 3, '2026-03-03T01:00:00Z')->assertOk();
        $this->step($second, 'depart', 4, '2026-03-05T01:00:00Z')->assertConflict();
        $this->step($second, 'depart', 4, '2026-03-05T00:00:00Z')->assertOk();
        $third = $this->vessel(1, 'load_crude', ['arrive' => '2026-03-02T00:00:00Z', 'berth' => '2026-03-06T00:00:00Z']);
        $this->assertNotSame($first, $third);
        DB::table('berths')->where('id', $this->berths[2])->update(['active' => false]);
        $fourth = $this->vessel(1, 'load_crude', ['arrive' => '2026-03-02T00:00:00Z']);
        $this->step($fourth, 'berth', 2, '2026-03-06T00:00:00Z', 2)->assertUnprocessable();
    }

    public function test_recorded_times_are_corrected_with_a_reason_and_stay_consistent(): void
    {
        $times = ['arrive' => '2026-03-01T00:00:00Z', 'berth' => '2026-03-02T00:00:00Z', 'start' => '2026-03-02T03:00:00Z', 'depart' => '2026-03-20T00:00:00Z'];
        $id = $this->vessel(0, 'load_crude', $times);
        $fix = fn (string $call, int $version, array $fields) => $this->actingAs($this->operator)->postJson("/api/v1/vessel-calls/$call/correct", $fields + ['lock_version' => $version, 'reason' => 'أُدخل اليوم بالخطأ']);
        $fix($id, 5, ['departed_at' => '2026-03-02T02:00:00Z'])->assertUnprocessable();
        $fix($id, 5, ['departed_at' => '2026-05-01T00:00:00Z'])->assertUnprocessable();
        $fix($id, 5, ['departed_at' => null])->assertUnprocessable();
        $fix($id, 5, ['departed_at' => '2026-03-20T00:00:00Z'])->assertUnprocessable();
        $fix($id, 5, ['departed_at' => '2026-03-08T00:00:00Z', 'reason' => 'قصير'])->assertUnprocessable();
        $fix($id, 4, ['departed_at' => '2026-03-08T00:00:00Z'])->assertConflict();
        $fix($id, 5, ['departed_at' => '2026-03-08T00:00:00Z'])->assertOk()->assertJsonPath('data.status', 'departed')->assertJsonPath('data.lock_version', 6);
        $log = DB::table('audit_logs')->where('resource_id', $id)->where('action', 'correct')->sole();
        $this->assertSame(['2026-03-20 00:00:00.000000', '2026-03-08 00:00:00.000000', 'أُدخل اليوم بالخطأ'], [json_decode($log->before_json)->departed_at, json_decode($log->after_json)->departed_at, $log->reason]);
        $occupancy = $this->getJson('/api/v1/berth-occupancy?period_from=2026-03&period_to=2026-03')->assertOk()->json('data.berths.0.occupancy_pct');
        $this->assertSame('19.35', $occupancy);

        // The freed days may be used by another vessel, and then the first one cannot take them back.
        $next = $this->vessel(0, 'load_crude', ['arrive' => '2026-03-08T00:00:00Z', 'berth' => '2026-03-10T00:00:00Z']);
        $fix($id, 6, ['departed_at' => '2026-03-12T00:00:00Z'])->assertConflict();
        $fix($next, 3, ['berthed_at' => '2026-03-09T00:00:00Z', 'operation_started_at' => '2026-03-09T00:00:00Z'])->assertUnprocessable();
        $fix($next, 3, ['berthed_at' => '2026-03-07T00:00:00Z', 'arrived_at' => '2026-03-06T00:00:00Z'])->assertConflict();
        DB::table('berths')->where('id', $this->berths[1])->update(['active' => false]);
        $fix($next, 3, ['berth_id' => $this->berths[1]])->assertUnprocessable();
        $fix($next, 3, ['berth_id' => $this->berths[2], 'berthed_at' => '2026-03-09T00:00:00Z'])->assertOk();

        // A call from before berths existed can be placed afterwards, but only with both the berth and the time.
        DB::table('vessel_calls')->where('id', $id)->update(['berth_id' => null, 'berthed_at' => null]);
        $fix($id, 6, ['berthed_at' => '2026-03-02T00:00:00Z'])->assertUnprocessable();
        $fix($id, 6, ['berthed_at' => '2026-03-02T00:00:00Z', 'berth_id' => $this->berths[0]])->assertOk();

        $scheduled = $this->vessel(0, 'load_crude', []);
        $fix($scheduled, 1, ['arrived_at' => '2026-03-01T00:00:00Z'])->assertConflict();
        $this->actingAs($this->reviewer)->postJson("/api/v1/vessel-calls/$id/correct", ['lock_version' => 7, 'reason' => 'أُدخل اليوم بالخطأ', 'arrived_at' => '2026-03-01T01:00:00Z'])->assertForbidden();
    }

    public function test_closures_do_not_overlap_and_end_once(): void
    {
        $closure = ['berth_id' => $this->berths[0], 'reason_code' => 'planned_maintenance', 'started_at' => '2026-03-10T00:00:00Z'];
        $id = $this->send('berth-closures', $closure)->assertCreated()->json('data.id');
        $this->send('berth-closures', ['started_at' => '2026-04-01T00:00:00Z'] + $closure)->assertConflict();
        $this->send('berth-closures', ['started_at' => '2026-03-01T00:00:00Z', 'ended_at' => '2026-03-10T00:00:00Z'] + $closure)->assertCreated();
        $end = fn (int $version, string $at) => $this->postJson("/api/v1/berth-closures/$id/end", ['lock_version' => $version, 'at' => $at]);
        $end(1, '2026-03-09T00:00:00Z')->assertUnprocessable();
        $end(1, '2026-03-12T00:00:00Z')->assertOk();
        $end(2, '2026-03-13T00:00:00Z')->assertConflict();
        $elsewhere = (string) Str::uuid();
        DB::table('facilities')->insert(['id' => $elsewhere, 'code' => 'OTHER', 'name_ar' => 'مرفق آخر']);
        $this->actingAs($this->actor(['marine.write'], $elsewhere))->postJson('/api/v1/berth-closures', $closure + ['source_reference' => 'x'])->assertForbidden();
        $this->getJson('/api/v1/berth-closures')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/berth-occupancy?period_from=2026-03&period_to=2026-03')->assertOk()->assertJsonCount(0, 'data.berths');
        $this->actingAs($this->actor(['catalogs.read']))->getJson('/api/v1/berth-occupancy?period_from=2026-03&period_to=2026-03')->assertForbidden();
        $this->actingAs($this->operator)->getJson('/api/v1/berth-occupancy?period_from=2025-01&period_to=2026-01')->assertUnprocessable();
    }

    public function test_depot_crude_is_exported_without_touching_a_tank(): void
    {
        $this->approve('crude-shipments', $this->submitted('crude-shipments', $this->export(['source_reference' => 'BL-1'])))->assertOk()->assertJsonPath('data.origin_name', 'مستودع أكاكوس');
        $repeat = $this->submitted('crude-shipments', $this->export(['source_reference' => 'BL-1']));
        $this->approve('crude-shipments', $repeat)->assertConflict();
        $summary = fn () => $this->actingAs($this->operator)->getJson('/api/v1/movement-summary?period_month=2026-03')->assertOk()->json('data.crude_exports');
        $this->assertSame(['depot', '628882.000000', '4875516.000000', 1], [$summary()[0]['origin_kind'], $summary()[0]['quantity'], $summary()[0]['quantity_bbl'], $summary()[0]['shipment_count']]);
        // One shipment without barrels leaves the barrel total unknown instead of short.
        $this->approve('crude-shipments', $this->submitted('crude-shipments', $this->export(['quantity_bbl' => null, 'quantity' => '100', 'occurred_at' => '2026-03-06T06:00:00Z'])))->assertOk();
        $this->assertSame(['628982.000000', null], [$summary()[0]['quantity'], $summary()[0]['quantity_bbl']]);
    }

    public function test_crude_from_a_refinery_tank_lowers_its_balance(): void
    {
        $tank = (string) Str::uuid();
        DB::table('tanks')->insert(['id' => $tank, 'facility_id' => $this->facility, 'crude_id' => $this->crude, 'code' => 'CR', 'name_ar' => 'خزان خام', 'capacity' => '1000', 'unit_code' => 't']);
        $this->approve('tank-measurements', $this->submitted('tank-measurements', ['tank_id' => $tank, 'quantity' => '900', 'occurred_at' => '2026-03-01T06:00:00Z']))->assertOk();
        $fields = $this->export(['origin_kind' => 'tank', 'depot_name' => null, 'tank_id' => $tank, 'quantity' => '400', 'quantity_bbl' => '3100']);
        $this->approve('crude-shipments', $this->submitted('crude-shipments', $fields))->assertOk();
        $balance = collect($this->actingAs($this->operator)->getJson('/api/v1/tank-balances')->assertOk()->json('data.tanks'))->firstWhere('id', $tank);
        $this->assertSame('500.000000', $balance['balance']);
        $this->send('crude-shipments', ['crude_id' => DB::table('crude_catalog')->where('code', 'HAMADA')->value('id')] + $fields)->assertUnprocessable();
    }

    public function test_impossible_exports_are_refused(): void
    {
        $this->send('crude-shipments', $this->export(['quantity' => '4875516', 'quantity_bbl' => '628882']))->assertUnprocessable();
        $this->send('crude-shipments', $this->export(['origin_kind' => 'tank']))->assertUnprocessable();
        $this->send('crude-shipments', $this->export(['quantity' => '0']))->assertUnprocessable();
        $products = $this->vessel(0, 'load_product', ['arrive' => '2026-03-01T00:00:00Z']);
        $this->send('crude-shipments', $this->export(['vessel_call_id' => $products]))->assertUnprocessable();
        $crude = $this->vessel(0, 'load_crude', ['arrive' => '2026-03-01T00:00:00Z', 'berth' => '2026-03-02T00:00:00Z']);
        $this->send('crude-shipments', $this->export(['vessel_call_id' => $crude]))->assertCreated();
        $this->actingAs($this->actor(['distribution.read']))->postJson('/api/v1/crude-shipments', $this->export(['facility_id' => $this->facility, 'source_reference' => 'x']))->assertForbidden();
    }
}
