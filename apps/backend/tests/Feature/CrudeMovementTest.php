<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccessControl;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CrudeMovementTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private User $reviewer;

    private string $facility;

    private string $crude;

    private string $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-03-20 12:00:00');
        $this->operator = $this->actor(['catalogs.read', 'movement.read', 'movement.write']);
        $this->reviewer = $this->actor(['catalogs.read', 'movement.read', 'movement.approve']);
        $this->facility = DB::table('facilities')->value('id');
        $this->crude = DB::table('crude_catalog')->where('code', 'SHARARA')->value('id');
        $this->unit = (string) Str::uuid();
        DB::table('refinery_units')->insert(['id' => $this->unit, 'facility_id' => $this->facility, 'code' => 'CDU', 'name_ar' => 'وحدة تجريبية']);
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

    /** @param array<string, mixed> $fields */
    private function tank(string $code, array $fields = []): string
    {
        $id = (string) Str::uuid();
        DB::table('tanks')->insert($fields + ['id' => $id, 'facility_id' => $this->facility, 'crude_id' => $this->crude, 'code' => $code, 'name_ar' => 'خزان '.$code, 'capacity' => '1000', 'unit_code' => 't']);

        return $id;
    }

    /** @param array<string, mixed> $fields */
    private function create(string $resource, string $tank, string $quantity, string $time, array $fields = []): TestResponse
    {
        $defaults = match ($resource) {
            'crude-receipts' => ['crude_id' => $this->crude, 'source_name' => 'مصدر تجريبي', 'transport_mode' => 'sea', 'carrier_name' => 'ناقلة تجريبية'],
            'tank-transfers' => ['destination_kind' => 'unit', 'destination_unit_id' => $this->unit],
            default => [],
        };

        return $this->actingAs($this->operator)->postJson("/api/v1/$resource", $fields + $defaults + ['facility_id' => $this->facility, 'tank_id' => $tank, 'quantity' => $quantity, 'occurred_at' => $time, 'source_reference' => 'synthetic:'.$time]);
    }

    private function approve(string $resource, string $id): TestResponse
    {
        $this->actingAs($this->operator)->postJson("/api/v1/$resource/$id/submit")->assertOk();

        return $this->actingAs($this->reviewer)->postJson("/api/v1/$resource/$id/approve", ['reason' => 'Synthetic independent review']);
    }

    /** @param array<string, mixed> $fields */
    private function record(string $resource, string $tank, string $quantity, string $time, array $fields = []): string
    {
        $id = $this->create($resource, $tank, $quantity, $time, $fields)->assertCreated()->json('data.id');
        $this->approve($resource, $id)->assertOk();

        return $id;
    }

    /** @return array<string, mixed> */
    private function balance(string $tank): array
    {
        return collect($this->actingAs($this->reviewer)->getJson('/api/v1/tank-balances')->assertOk()->json('data.tanks'))->firstWhere('id', $tank);
    }

    public function test_balance_starts_from_the_last_approved_measurement(): void
    {
        $a = $this->tank('A');
        $b = $this->tank('B');
        $this->record('crude-receipts', $a, '50', '2026-03-01T08:00:00Z');
        $this->assertSame([null, 'balance_unknown'], [$this->balance($a)['balance'], $this->balance($a)['balance_status']]);

        $this->record('tank-measurements', $a, '100', '2026-03-02T08:00:00Z');
        $this->record('tank-measurements', $b, '0', '2026-03-02T08:00:00Z');
        $this->record('crude-receipts', $a, '300.5', '2026-03-03T08:00:00Z', ['carrier_quantity' => '305']);
        $this->record('tank-transfers', $a, '120.25', '2026-03-04T08:00:00Z');
        $this->record('tank-transfers', $a, '80', '2026-03-05T08:00:00Z', ['destination_kind' => 'tank', 'destination_unit_id' => null, 'to_tank_id' => $b]);
        $this->create('crude-receipts', $a, '500', '2026-03-06T08:00:00Z')->assertCreated();
        $balance = $this->balance($a);
        $this->assertSame(['200.250000', '20.02', 'balance_ok', 1], [$balance['balance'], $balance['fill_pct'], $balance['balance_status'], $balance['pending_count']]);
        $this->assertSame('80.000000', $this->balance($b)['balance']);

        $this->record('tank-measurements', $a, '195', '2026-03-07T08:00:00Z');
        $balance = $this->balance($a);
        $this->assertSame(['195.000000', '-5.250000'], [$balance['balance'], $balance['measurement_difference']]);

        // A late movement before the last measurement changes only the explained difference.
        $this->record('tank-transfers', $a, '5', '2026-03-06T09:00:00Z');
        $balance = $this->balance($a);
        $this->assertSame(['195.000000', '-0.250000'], [$balance['balance'], $balance['measurement_difference']]);
    }

    public function test_impossible_balances_are_reported_not_corrected(): void
    {
        $a = $this->tank('A');
        $this->record('tank-measurements', $a, '10', '2026-03-02T08:00:00Z');
        $this->record('tank-transfers', $a, '30', '2026-03-03T08:00:00Z');
        $this->assertSame(['-20.000000', 'negative_balance'], [$this->balance($a)['balance'], $this->balance($a)['balance_status']]);
        $this->record('crude-receipts', $a, '2000', '2026-03-04T08:00:00Z');
        $this->assertSame('over_capacity', $this->balance($a)['balance_status']);
    }

    public function test_corrections_replace_the_movement_and_repeats_are_refused(): void
    {
        $a = $this->tank('A');
        $b = $this->tank('B');
        $this->record('tank-measurements', $a, '100', '2026-03-02T08:00:00Z');
        $this->record('tank-measurements', $b, '100', '2026-03-02T08:00:00Z');
        $first = $this->record('crude-receipts', $a, '50', '2026-03-03T08:00:00Z');
        $repeat = $this->create('crude-receipts', $a, '50', '2026-03-03T08:00:00Z')->assertCreated()->json('data.id');
        $this->approve('crude-receipts', $repeat)->assertConflict();
        $this->assertSame('150.000000', $this->balance($a)['balance']);

        $this->create('crude-receipts', $b, '45', '2026-03-03T08:00:00Z', ['replaces_id' => $first])->assertUnprocessable();
        $revision = $this->create('crude-receipts', $b, '45', '2026-03-03T08:00:00Z', ['replaces_id' => $first, 'notes' => 'الخزان الصحيح هو الثاني'])->assertCreated()->assertJsonPath('data.revision_no', 2)->json('data.id');
        $this->assertSame('150.000000', $this->balance($a)['balance']);
        $this->approve('crude-receipts', $revision)->assertOk();
        $this->assertSame(['100.000000', '145.000000'], [$this->balance($a)['balance'], $this->balance($b)['balance']]);
        $this->getJson("/api/v1/crude-receipts/$revision/history")->assertOk()->assertJsonCount(2, 'data.versions');
        $this->assertSame(['quantity' => '50.000000', 'status' => 'superseded'], (array) DB::table('crude_receipts')->where('id', $first)->first(['quantity', 'status']));

        // A revision may not land on another approved movement either.
        $other = $this->record('crude-receipts', $a, '7', '2026-03-05T08:00:00Z');
        $clash = $this->create('crude-receipts', $b, '7', '2026-03-03T08:00:00Z', ['replaces_id' => $other, 'notes' => 'تصحيح'])->assertCreated()->json('data.id');
        $this->approve('crude-receipts', $clash)->assertConflict();
    }

    public function test_scope_and_shape_are_validated(): void
    {
        $a = $this->tank('A');
        $hamada = $this->tank('H', ['crude_id' => DB::table('crude_catalog')->where('code', 'HAMADA')->value('id')]);
        $litres = $this->tank('L', ['unit_code' => 'L']);
        $closed = $this->tank('C', ['active' => false]);
        $time = '2026-03-02T08:00:00Z';
        foreach ([$hamada, $litres, $closed, $a] as $to) {
            $this->create('tank-transfers', $a, '1', $time, ['destination_kind' => 'tank', 'destination_unit_id' => null, 'to_tank_id' => $to])->assertUnprocessable();
        }
        $this->create('tank-transfers', $a, '1', $time, ['utility_name' => 'مرافق'])->assertJsonValidationErrors('utility_name');
        $this->create('tank-transfers', $a, '1', $time, ['destination_unit_id' => null])->assertJsonValidationErrors('destination_unit_id');
        $this->create('crude-receipts', $hamada, '1', $time)->assertUnprocessable();
        $this->create('crude-receipts', $a, '0', $time)->assertJsonValidationErrors('quantity');
        $this->create('crude-receipts', $a, '1', '2026-03-21T08:00:00Z')->assertJsonValidationErrors('occurred_at');
        $this->create('tank-measurements', $closed, '1', $time)->assertUnprocessable();
        $this->create('tank-measurements', $a, '1', '2026-02-28T22:30:00Z')->assertCreated()->assertJsonPath('data.period_month', '2026-03')->assertJsonPath('data.unit_code', 't');
        $this->create('tank-measurements', $a, '1', '2026-03-01T01:00:00+02:00')->assertCreated()->assertJsonPath('data.occurred_at', '2026-02-28 23:00:00.000000');

        $row = (array) DB::table('tank_measurements')->first();
        $this->expectException(QueryException::class);
        DB::table('tank_measurements')->insert(['id' => (string) Str::uuid(), 'quantity' => '-1'] + $row);
    }

    public function test_permissions_are_independent_and_limited_to_the_facility(): void
    {
        $a = $this->tank('A');
        $id = $this->create('tank-measurements', $a, '10', '2026-03-02T08:00:00Z')->assertCreated()->json('data.id');
        $this->postJson("/api/v1/tank-measurements/$id/submit")->assertOk();
        $this->postJson("/api/v1/tank-measurements/$id/approve", ['reason' => 'self'])->assertForbidden();
        $both = $this->actor(['movement.read', 'movement.write', 'movement.approve']);
        DB::table('tank_measurements')->where('id', $id)->update(['created_by' => $both->id]);
        $this->actingAs($both)->postJson("/api/v1/tank-measurements/$id/approve", ['reason' => 'self'])->assertForbidden();

        $outsider = $this->actor(['production.read', 'production.write', 'production.approve', 'engineering.read']);
        $this->actingAs($outsider)->getJson('/api/v1/tank-balances')->assertForbidden();
        $this->getJson('/api/v1/tank-measurements')->assertForbidden();

        $other = (string) Str::uuid();
        DB::table('facilities')->insert(['id' => $other, 'code' => 'OTHER', 'name_ar' => 'مرفق آخر']);
        $scoped = $this->actor(['catalogs.read', 'movement.read', 'movement.write'], $other);
        $this->actingAs($scoped)->getJson('/api/v1/tank-balances')->assertOk()->assertJsonCount(0, 'data.tanks');
        $this->getJson('/api/v1/catalogs/tanks')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/tank-measurements')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/tank-measurements', ['facility_id' => $this->facility, 'tank_id' => $a, 'quantity' => '1', 'occurred_at' => '2026-03-02T08:00:00Z', 'source_reference' => 'x'])->assertForbidden();
    }

    public function test_tank_identity_is_fixed_once_it_has_records(): void
    {
        $manager = $this->actor(['catalogs.read', 'catalogs.manage']);
        $payload = ['code' => 'TK-1', 'name_ar' => 'خزان ١', 'facility_id' => $this->facility, 'crude_id' => $this->crude, 'capacity' => '500', 'unit_code' => 't', 'active' => '1'];
        $this->actingAs($manager)->postJson('/api/v1/catalogs/tanks', ['unit_code' => 'GJ'] + $payload)->assertUnprocessable();
        $this->postJson('/api/v1/catalogs/tanks', ['capacity' => '0'] + $payload)->assertJsonValidationErrors('capacity');
        $id = $this->postJson('/api/v1/catalogs/tanks', $payload)->assertCreated()->json('data.id');
        $this->putJson("/api/v1/catalogs/tanks/$id", ['unit_code' => 'L'])->assertOk();
        $this->putJson("/api/v1/catalogs/tanks/$id", ['unit_code' => 'GJ'])->assertUnprocessable();
        $this->putJson("/api/v1/catalogs/tanks/$id", ['code' => 'TK-2'])->assertJsonValidationErrors('code');
        $this->create('tank-measurements', $id, '10', '2026-03-02T08:00:00Z')->assertCreated();
        $this->actingAs($manager)->putJson("/api/v1/catalogs/tanks/$id", ['unit_code' => 't'])->assertConflict();
        $this->putJson("/api/v1/catalogs/tanks/$id", ['capacity' => '600', 'active' => '0'])->assertOk();
        $this->actingAs($this->operator)->postJson('/api/v1/catalogs/tanks', ['code' => 'TK-3'] + $payload)->assertForbidden();
    }

    public function test_crude_sent_to_units_is_compared_with_processed_crude_without_adding(): void
    {
        $a = $this->tank('A');
        $this->record('tank-transfers', $a, '60', '2026-03-03T08:00:00Z');
        $this->record('tank-transfers', $a, '9', '2026-03-04T08:00:00Z', ['destination_kind' => 'utility', 'destination_unit_id' => null, 'utility_name' => 'مرافق']);
        $url = '/api/v1/tank-balances?period_month=2026-03';
        $this->getJson($url)->assertJsonPath('data.feed_comparison.0.comparison_status', 'missing_processed')->assertJsonPath('data.feed_comparison.0.difference', null);
        $feed = ['facility_id' => $this->facility, 'crude_id' => $this->crude, 'period_month' => '2026-03', 'unit_code' => 't', 'source_reference' => 'synthetic', 'status' => 'approved', 'created_by' => $this->operator->id, 'available_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('crude_feed_records')->insert(['id' => (string) Str::uuid(), 'unit_id' => $this->unit, 'quantity' => '40'] + $feed);
        $this->getJson($url)->assertJsonPath('data.feed_comparison.0.processed_quantity', '40.000000');
        DB::table('crude_feed_records')->insert(['id' => (string) Str::uuid(), 'unit_id' => null, 'quantity' => '58'] + $feed);
        $this->getJson($url)->assertJsonPath('data.feed_comparison.0.sent_quantity', '60.000000')->assertJsonPath('data.feed_comparison.0.processed_quantity', '58.000000')->assertJsonPath('data.feed_comparison.0.difference', '2.000000');
        $this->assertDatabaseCount('monthly_observations', 0);
    }
}
