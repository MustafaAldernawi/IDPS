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

class DailyReportTest extends TestCase
{
    use RefreshDatabase;

    private User $planner;

    private User $operator;

    private User $reviewer;

    private string $facility;

    /** @var array<string, string> */
    private array $crudes;

    /** @var array<string, string> */
    private array $products;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-04-20 12:00:00');
        $this->facility = DB::table('facilities')->where('code', 'ZAWIYA')->value('id');
        $this->crudes = DB::table('crude_catalog')->pluck('id', 'code')->all();
        $this->products = DB::table('product_catalog')->pluck('id', 'code')->all();
        $this->planner = $this->actor(['planning.read', 'planning.write']);
        $this->operator = $this->actor(['production.write', 'movement.write', 'marine.write', 'marine.read']);
        $this->reviewer = $this->actor(['production.approve', 'movement.approve']);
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
    private function record(string $resource, array $data, bool $approve = true): string
    {
        $data += ['facility_id' => $this->facility, 'source_reference' => 'مستند تجريبي'];
        if (isset($data['business_date'])) {
            $data += ['period_month' => substr($data['business_date'], 0, 7), 'unit_code' => 't', 'available_at' => '2026-04-20T08:00:00Z'];
        }
        $id = $this->actingAs($this->operator)->postJson('/api/v1/'.$resource, $data)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/$resource/$id/submit")->assertOk();
        if ($approve) {
            $this->actingAs($this->reviewer)->postJson("/api/v1/$resource/$id/approve", ['reason' => 'قرار مراجعة تجريبي'])->assertOk();
        }

        return $id;
    }

    private function feed(string $crude, string $date, string $quantity, bool $approve = true): void
    {
        $this->record('crude-feed-records', ['crude_id' => $this->crudes[$crude], 'business_date' => $date, 'quantity' => $quantity], $approve);
    }

    private function tank(string $code, string $kind, string $content, string $capacity): string
    {
        $id = (string) Str::uuid();
        DB::table('tanks')->insert(['id' => $id, 'facility_id' => $this->facility, 'content_kind' => $kind, $kind.'_id' => $content, 'code' => $code, 'name_ar' => 'خزان '.$code, 'capacity' => $capacity, 'unit_code' => 't']);

        return $id;
    }

    /** @return array<string, mixed> */
    private function report(string $date): array
    {
        return $this->actingAs($this->planner)->getJson("/api/v1/daily-report?facility_id=$this->facility&date=$date")->assertOk()->json('data');
    }

    /** @param array<string, string|array{0: ?string, 1: string}> $values */
    private function save(string $date, array $values, int $version = 0, array $extra = []): TestResponse
    {
        $rows = [];
        foreach ($values as $metric => $value) {
            $rows[] = ['metric' => $metric, 'quantity' => is_array($value) ? $value[0] : $value, 'flag' => is_array($value) ? $value[1] : null];
        }

        return $this->actingAs($this->planner)->putJson('/api/v1/daily-report', $extra + ['facility_id' => $this->facility, 'date' => $date, 'lock_version' => $version, 'source_reference' => 'تقرير تجريبي', 'values' => $rows]);
    }

    public function test_an_empty_day_is_unknown_and_not_zero(): void
    {
        $data = $this->report('2026-04-19');
        $this->assertNull($data['sheet']);
        $this->assertSame([null, null, null], [$data['crude']['processed'], $data['crude']['received'], $data['crude']['stock']]);
        $this->assertSame(['insufficient_data', 109], [$data['year']['processed']['status'], $data['year']['processed']['missing_days']]);
        $this->assertCount(9, $data['products']);
        $this->assertSame([null, 'missing_actual', null, 'no_tanks'], [$data['products'][0]['produced'], $data['products'][0]['produced_status'], $data['products'][0]['stock'], $data['products'][0]['stock_status']]);
    }

    public function test_only_approved_records_of_the_day_are_counted(): void
    {
        $this->feed('SHARARA', '2026-04-19', '9100');
        $this->feed('HAMADA', '2026-04-19', '900');
        $this->feed('SHARARA', '2026-04-18', '5000');
        $this->record('production-records', ['product_id' => $this->products['DIESEL'], 'business_date' => '2026-04-19', 'quantity' => '2600']);
        $this->record('production-records', ['product_id' => $this->products['LPG'], 'business_date' => '2026-04-19', 'quantity' => '80'], false);
        $this->record('production-records', ['product_id' => $this->products['GASOLINE'], 'business_date' => '2026-04-19', 'quantity' => '700']);
        $this->record('energy-records', ['carrier_code' => 'HEAVY_FUEL_OIL', 'business_date' => '2026-04-19', 'quantity' => '120']);

        $data = $this->report('2026-04-19');
        $this->assertSame('10000.000000', $data['crude']['processed']);
        $this->assertEqualsCanonicalizing(['91.00', '9.00'], array_column($data['crude']['mix'], 'share_pct'));
        $products = array_column($data['products'], 'produced', 'code');
        $this->assertSame(['2600.000000', null, '700.000000'], [$products['DIESEL'], $products['LPG'], $products['GASOLINE']]);
        $this->assertSame(['120.000000', null], array_column($data['fuel'], 'quantity'));
        $this->assertSame(1, $data['pending_count']);
    }

    public function test_stock_is_taken_at_the_end_of_the_day_and_needs_every_tank(): void
    {
        $first = $this->tank('A', 'product', $this->products['DIESEL'], '1000');
        $second = $this->tank('B', 'product', $this->products['DIESEL'], '500');
        $this->record('tank-measurements', ['tank_id' => $first, 'occurred_at' => '2026-04-18T10:00:00Z', 'quantity' => '400']);
        $diesel = fn (string $date): array => collect($this->report($date)['products'])->firstWhere('code', 'DIESEL');
        $this->assertSame([null, 'balance_unknown', ['خزان B']], [$diesel('2026-04-18')['stock'], $diesel('2026-04-18')['stock_status'], $diesel('2026-04-18')['unknown_tanks']]);

        $this->record('tank-measurements', ['tank_id' => $second, 'occurred_at' => '2026-04-18T10:00:00Z', 'quantity' => '100']);
        // 22:30 UTC on the 18th is already the 19th in Libya.
        $this->record('tank-measurements', ['tank_id' => $second, 'occurred_at' => '2026-04-18T22:30:00Z', 'quantity' => '150']);
        $this->assertSame(['500.000000', '1000.000000'], [$diesel('2026-04-18')['stock'], $diesel('2026-04-18')['free_space']]);
        $this->assertSame('550.000000', $diesel('2026-04-19')['stock']);
    }

    public function test_year_total_continues_from_a_typed_figure(): void
    {
        $this->save('2026-04-16', ['year.processed_t' => '1000000', 'year_barrels.processed' => '7768000'])->assertCreated();
        $this->feed('SHARARA', '2026-04-17', '10000');
        $this->feed('SHARARA', '2026-04-19', '12000');
        $year = $this->report('2026-04-19')['year']['processed'];
        $this->assertSame([null, 1, '2026-04-16'], [$year['quantity'], $year['missing_days'], $year['base_date']]);

        $this->feed('SHARARA', '2026-04-18', '11000');
        $this->save('2026-04-17', ['barrels.processed' => '77680'])->assertCreated();
        $this->save('2026-04-18', ['barrels.processed' => '85448'])->assertCreated();
        $year = $this->report('2026-04-19')['year']['processed'];
        $this->assertSame(['1033000.000000', null], [$year['quantity'], $year['barrels']]);
        $this->save('2026-04-19', ['barrels.processed' => '93216'])->assertCreated();
        $this->assertSame('8024344.000000', $this->report('2026-04-19')['year']['processed']['barrels']);

        $saved = $this->save('2026-04-19', ['barrels.processed' => '93216', 'year.processed_t' => '1033500'], 1)->assertOk()->json('data');
        $this->assertSame(['1033500.000000', '1033000.000000', '500.000000'], [$saved['year']['processed']['quantity'], $saved['year']['processed']['computed'], $saved['year']['processed']['difference']]);
        $this->assertStringContainsString('500 طن', $saved['warnings'][0]);
    }

    public function test_year_total_uses_monthly_records_for_finished_months(): void
    {
        foreach (['2026-01' => '300000', '2026-02' => '280000', '2026-03' => '310000'] as $month => $quantity) {
            $this->record('crude-feed-records', ['crude_id' => $this->crudes['SHARARA'], 'period_month' => $month, 'unit_code' => 't', 'available_at' => '2026-04-10T08:00:00Z', 'quantity' => $quantity]);
        }
        $this->feed('SHARARA', '2026-04-01', '10000');
        $this->assertSame('900000.000000', $this->report('2026-04-01')['year']['processed']['quantity']);
        $this->assertSame([null, 1], [$this->report('2026-04-02')['year']['processed']['quantity'], $this->report('2026-04-02')['year']['processed']['missing_days']]);
        // The monthly record says nothing about part of its month.
        $this->assertNull($this->report('2026-03-15')['year']['processed']['quantity']);
    }

    public function test_receipts_are_added_only_to_a_typed_total(): void
    {
        $tank = $this->tank('C', 'crude', $this->crudes['SHARARA'], '100000');
        $receipt = ['tank_id' => $tank, 'crude_id' => $this->crudes['SHARARA'], 'source_name' => 'حقل', 'transport_mode' => 'pipeline', 'carrier_name' => 'خط'];
        $this->record('crude-receipts', $receipt + ['occurred_at' => '2026-04-19T08:00:00Z', 'quantity' => '20000']);
        $data = $this->report('2026-04-19');
        $this->assertSame(['20000.000000', null], [$data['crude']['received'], $data['year']['received']['quantity']]);
        $this->save('2026-04-17', ['year.received_t' => '500000'])->assertCreated();
        $this->assertSame('520000.000000', $this->report('2026-04-19')['year']['received']['quantity']);
    }

    public function test_sheet_keeps_printed_marks_and_refuses_misplaced_ones(): void
    {
        $data = $this->save('2026-04-19', ['capacity.CDU_1' => '100', 'capacity.ASPHALT_BENGHAZI' => [null, 'shutdown'], 'ullage.VACUUM_GAS_OIL' => ['30', 'at_least'], 'cans.1L' => '0', 'benghazi.feed' => '0'],
            0, ['weather_code' => 'good', 'port_code' => 'open', 'remarks' => 'ملاحظة'])->assertCreated()->json('data.sheet');
        $this->assertSame(['quantity' => null, 'flag' => 'shutdown'], $data['values']['capacity.ASPHALT_BENGHAZI']);
        $this->assertSame(['quantity' => '30.000000', 'flag' => 'at_least'], $data['values']['ullage.VACUUM_GAS_OIL']);
        $this->assertSame('0.000000', $data['values']['cans.1L']['quantity']);
        foreach ([['capacity.CDU_1' => '151'], ['capacity.CDU_1' => ['100', 'shutdown']], ['ullage.LPG' => [null, 'shutdown']], ['cans.1L' => '1.5'], ['unknown.metric' => '1'], ['barrels.stock' => '-1']] as $values) {
            $this->save('2026-04-18', $values)->assertUnprocessable();
        }
        $this->save('2026-04-21', [])->assertUnprocessable();
        $this->assertSame(1, DB::table('daily_sheets')->count());
    }

    public function test_barrels_far_from_the_tonnes_are_flagged(): void
    {
        $this->feed('SHARARA', '2026-04-19', '10000');
        $this->assertSame([], $this->save('2026-04-19', ['barrels.processed' => '77680'])->json('data.warnings'));
        $this->assertCount(1, $this->save('2026-04-19', ['barrels.processed' => '10000'], 1)->assertOk()->json('data.warnings'));
    }

    public function test_a_stale_save_is_refused_and_changes_are_audited(): void
    {
        $this->save('2026-04-19', ['capacity.CDU_1' => '90'])->assertCreated();
        $this->save('2026-04-19', ['capacity.CDU_1' => '80'])->assertConflict();
        $this->save('2026-04-19', ['capacity.CDU_1' => '95'], 1)->assertOk();
        $audit = DB::table('audit_logs')->where('resource_type', 'daily-sheets')->where('action', 'update')->first();
        $this->assertSame(['90.000000', '95.000000'], [json_decode($audit->before_json, true)['values']['capacity.CDU_1']['quantity'], json_decode($audit->after_json, true)['values']['capacity.CDU_1']['quantity']]);
    }

    public function test_access_follows_planning_permissions_and_facility(): void
    {
        $url = "/api/v1/daily-report?facility_id=$this->facility&date=2026-04-19";
        $this->actingAs($this->operator)->getJson($url)->assertForbidden();
        $other = (string) Str::uuid();
        DB::table('facilities')->insert(['id' => $other, 'code' => 'OTHER', 'name_ar' => 'مرفق آخر', 'timezone_name' => 'Africa/Tripoli']);
        $this->actingAs($this->actor(['planning.read'], $other))->getJson($url)->assertForbidden();
        $this->planner = $this->actor(['planning.read']);
        $this->report('2026-04-19');
        $this->save('2026-04-19', [])->assertForbidden();
    }

    public function test_port_list_shows_the_state_at_the_end_of_the_day(): void
    {
        $call = $this->actingAs($this->operator)->postJson('/api/v1/vessel-calls', ['facility_id' => $this->facility, 'vessel_name' => 'سفينة تجريبية', 'purpose' => 'load_product', 'expected_at' => '2026-04-17T06:00:00Z', 'source_reference' => 'جدول', 'cargo_name' => 'ديزل', 'planned_quantity' => '30000'])->assertCreated()->json('data');
        $berth = DB::table('berths')->value('id');
        $step = fn (string $action, int $version, string $at) => $this->actingAs($this->operator)->postJson("/api/v1/vessel-calls/{$call['id']}/$action", ['lock_version' => $version, 'at' => $at] + ($action === 'berth' ? ['berth_id' => $berth] : []))->assertOk();
        $step('arrive', 1, '2026-04-17T06:00:00Z');
        $this->postJson("/api/v1/vessel-calls/{$call['id']}/details", ['lock_version' => 1, 'voyage_no' => 'قديم'])->assertConflict();
        $this->postJson("/api/v1/vessel-calls/{$call['id']}/details", ['lock_version' => 2, 'voyage_no' => '44/2026', 'cargo_name' => 'ديزل', 'planned_quantity' => '32000'])->assertOk();
        $step('berth', 3, '2026-04-18T06:00:00Z');
        $step('start', 4, '2026-04-18T08:00:00Z');
        $step('depart', 5, '2026-04-19T06:00:00Z');

        $states = array_map(fn (string $date) => $this->report($date)['port'][0]['port_status'] ?? null, ['2026-04-16', '2026-04-17', '2026-04-18', '2026-04-19', '2026-04-20']);
        $this->assertSame([null, 'arrived', 'operating', 'departed', null], $states);
        $row = $this->report('2026-04-18')['port'][0];
        $this->assertSame(['44/2026', '32000.000000', null], [$row['number'], $row['planned_quantity'], $row['quantity']]);
    }
}
