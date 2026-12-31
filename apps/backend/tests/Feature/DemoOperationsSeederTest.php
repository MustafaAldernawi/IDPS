<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TankLedger;
use Database\Seeders\DemoOperationsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class DemoOperationsSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_data_is_consistent_labelled_and_written_once(): void
    {
        $this->travelTo('2026-12-31 13:00:00');
        $seeder = new DemoOperationsSeeder;
        $seeder->months = 3;
        $seeder->detailedMonths = 1;
        $seeder->run();
        $this->travelTo('2026-12-31 13:00:00');

        foreach (DB::table('tanks')->get() as $tank) {
            $this->assertSame('balance_ok', TankLedger::balance($tank, now('UTC')->format('Y-m-d H:i:s.u'))['balance_status'], $tank->code);
        }
        $sent = DB::table('tank_transfers as m')->join('tanks as t', 't.id', '=', 'm.tank_id')->where('m.status', 'approved')->where('m.period_month', '2026-11')->whereNotNull('t.crude_id')->sum('m.quantity');
        $processed = DB::table('crude_feed_records')->where('status', 'approved')->where('period_month', '2026-11')->sum('quantity');
        $this->assertEqualsWithDelta((float) $processed, (float) $sent, 2);
        $this->assertSame(6, DB::table('forecast_runs')->where('period_month', '2026-12')->where('engine_type', 'statistical_baseline')->count());
        $this->assertSame(1, DB::table('tank_measurements')->where('status', 'submitted')->count());
        foreach (['production_records', 'crude_receipts', 'product_shipments', 'crude_shipments', 'vessel_calls', 'quality_specifications'] as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), $table);
            $this->assertSame(0, DB::table($table)->where('source_reference', 'not like', '%تجريبية%')->count(), $table);
        }
        foreach (['production_records', 'crude_receipts', 'product_shipments', 'crude_shipments'] as $table) {
            $this->assertSame(0, DB::table($table)->whereColumn('approved_by', 'created_by')->count(), $table);
        }
        $this->assertSame(0, DB::table('api_tokens')->count());

        $this->expectException(RuntimeException::class);
        (new DemoOperationsSeeder)->run();
    }

    public function test_demo_data_is_refused_outside_its_own_database(): void
    {
        $this->app['env'] = 'local';
        try {
            (new DemoOperationsSeeder)->run();
            $this->fail('The working database must never receive demonstration data.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('idps_demo', $error->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_a_sample_may_have_only_an_upper_limit(): void
    {
        $this->seed();
        $user = $this->labUser();
        $body = ['facility_id' => DB::table('facilities')->value('id'), 'period_month' => '2026-10', 'unit_code' => 'percent', 'quantity' => '1', 'parameter_code' => 'SULFUR', 'source_reference' => 'اختبار', 'available_at' => '2026-10-01T00:00:00Z'];
        $this->actingAs($user)->postJson('/api/v1/quality-samples', $body + ['spec_max' => '2'])->assertCreated();
        $this->actingAs($user)->postJson('/api/v1/quality-samples', $body + ['spec_min' => '3', 'spec_max' => '2'])->assertUnprocessable();
    }

    private function labUser(): User
    {
        $user = User::create(['name' => 'مختبر', 'email' => 'lab@example.test', 'password' => 'long-test-password']);
        DB::table('user_roles')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'role_id' => DB::table('roles')->where('code', 'LAB_ENGINEER')->value('id')]);

        return $user;
    }
}
