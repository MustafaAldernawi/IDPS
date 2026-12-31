<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccessControl;
use App\Services\DailyReport;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductDistributionTest extends TestCase
{
    use RefreshDatabase;

    private const WRITE = ['catalogs.read', 'movement.read', 'movement.write', 'quality.read', 'quality.write', 'distribution.read', 'distribution.write', 'marine.write', 'production.read', 'production.write'];

    private User $operator;

    private User $reviewer;

    private string $facility;

    private string $unit;

    /** @var array<string, string> */
    private array $products;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-03-20 12:00:00');
        $this->operator = $this->actor(self::WRITE);
        $this->reviewer = $this->actor(['movement.read', 'movement.approve', 'quality.read', 'quality.approve', 'distribution.read', 'distribution.approve', 'production.read', 'production.approve']);
        $this->facility = DB::table('facilities')->value('id');
        $this->unit = (string) Str::uuid();
        DB::table('refinery_units')->insert(['id' => $this->unit, 'facility_id' => $this->facility, 'code' => 'CDU', 'name_ar' => 'وحدة تجريبية']);
        foreach (['BASE' => 'intermediate_stream', 'ADDITIVE' => 'blend_additive', 'BLEND' => 'final_product'] as $code => $stage) {
            $this->products[$code] = (string) Str::uuid();
            DB::table('product_catalog')->insert(['id' => $this->products[$code], 'code' => 'T_'.$code, 'name_ar' => 'منتج '.$code, 'stage' => $stage]);
        }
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

    private function tank(string $product, ?string $opening = '0'): string
    {
        $id = (string) Str::uuid();
        DB::table('tanks')->insert(['id' => $id, 'facility_id' => $this->facility, 'content_kind' => 'product', 'product_id' => $this->products[$product], 'code' => 'T'.Str::random(6), 'name_ar' => 'خزان '.$product, 'capacity' => '1000', 'unit_code' => 't']);
        if ($opening !== null) {
            $this->approved('tank-measurements', ['tank_id' => $id, 'quantity' => $opening, 'occurred_at' => '2026-03-01T06:00:00Z']);
        }

        return $id;
    }

    /** @param array<string, mixed> $fields */
    private function create(string $resource, array $fields): TestResponse
    {
        return $this->actingAs($this->operator)->postJson("/api/v1/$resource", $fields + ['facility_id' => $this->facility, 'source_reference' => 'synthetic:'.Str::random(6)]);
    }

    private function decide(string $resource, string $id, string $action = 'approve'): TestResponse
    {
        return $this->actingAs($this->reviewer)->postJson("/api/v1/$resource/$id/$action", ['reason' => 'قرار مراجعة تجريبي']);
    }

    /** @param array<string, mixed> $fields */
    private function submitted(string $resource, array $fields): string
    {
        $id = $this->create($resource, $fields)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/$resource/$id/submit")->assertOk();

        return $id;
    }

    /** @param array<string, mixed> $fields */
    private function approved(string $resource, array $fields): string
    {
        $id = $this->submitted($resource, $fields);
        $this->decide($resource, $id)->assertOk();

        return $id;
    }

    private function balance(string $tank): ?string
    {
        return collect($this->actingAs($this->operator)->getJson('/api/v1/tank-balances')->assertOk()->json('data.tanks'))->firstWhere('id', $tank)['balance'];
    }

    private function specification(string $parameter, string $min, string $max, string $product = 'BLEND'): void
    {
        DB::table('quality_specifications')->insert(['id' => (string) Str::uuid(), 'facility_id' => $this->facility, 'product_id' => $this->products[$product], 'parameter_code' => $parameter, 'name_ar' => $parameter, 'unit_code' => 't', 'spec_min' => $min, 'spec_max' => $max, 'effective_from' => '2026-01-01', 'source_reference' => 'synthetic', 'version' => 1, 'status' => 'approved', 'created_by' => $this->operator->id, 'approved_by' => $this->reviewer->id, 'created_at' => now()]);
    }

    /** @param array<string, mixed> $fields */
    private function sample(string $parameter, string $value, string $date, array $fields): string
    {
        return $this->approved('quality-samples', $fields + ['product_id' => $this->products['BLEND'], 'parameter_code' => $parameter, 'quantity' => $value, 'unit_code' => 't', 'period_month' => '2026-03', 'business_date' => $date, 'available_at' => '2026-03-15T00:00:00Z']);
    }

    /** @return array{tank: string, base: string, additive: string, fields: array<string, mixed>} */
    private function blend(): array
    {
        [$base, $additive, $tank] = [$this->tank('BASE', '500'), $this->tank('ADDITIVE'), $this->tank('BLEND')];
        $this->approved('product-receipts', ['tank_id' => $additive, 'product_id' => $this->products['ADDITIVE'], 'quantity' => '100', 'occurred_at' => '2026-03-02T06:00:00Z', 'source_kind' => 'import', 'supplier_name' => 'مورّد تجريبي', 'transport_mode' => 'sea']);

        return ['tank' => $tank, 'base' => $base, 'additive' => $additive, 'fields' => ['batch_code' => 'B-1', 'product_id' => $this->products['BLEND'], 'tank_id' => $tank, 'occurred_at' => '2026-03-10T06:00:00Z', 'period_month' => '2026-03', 'quantity' => '99', 'unit_code' => 't', 'available_at' => '2026-03-10T07:00:00Z', 'components' => [
            ['product_id' => $this->products['BASE'], 'quantity' => '90', 'unit_code' => 't', 'tank_id' => $base],
            ['product_id' => $this->products['ADDITIVE'], 'quantity' => '10', 'unit_code' => 't', 'tank_id' => $additive],
        ]]];
    }

    /** @param array<string, mixed> $fields */
    private function shipment(string $tank, string $release, string $quantity, array $fields = []): array
    {
        return $fields + ['tank_id' => $tank, 'release_id' => $release, 'quantity' => $quantity, 'occurred_at' => '2026-03-13T06:00:00Z', 'destination_kind' => 'local', 'region' => 'western_region', 'destination_name' => 'مستودع تجريبي', 'transport_mode' => 'road'];
    }

    public function test_an_approved_blend_moves_its_components_into_the_output_tank(): void
    {
        ['tank' => $tank, 'base' => $base, 'additive' => $additive, 'fields' => $fields] = $this->blend();
        $id = $this->submitted('blend-batches', $fields);
        $this->assertSame(['0.000000', '500.000000', '100.000000'], [$this->balance($tank), $this->balance($base), $this->balance($additive)]);
        $this->decide('blend-batches', $id)->assertOk();
        $this->assertSame(['99.000000', '410.000000', '90.000000'], [$this->balance($tank), $this->balance($base), $this->balance($additive)]);

        // A blend that names no tank stays a document and moves nothing.
        $components = array_map(fn (array $item) => array_diff_key($item, ['tank_id' => 1]), $fields['components']);
        $this->approved('blend-batches', ['batch_code' => 'B-2', 'tank_id' => null, 'occurred_at' => null, 'components' => $components] + $fields);
        $this->assertSame('410.000000', $this->balance($base));
        $this->create('blend-batches', ['batch_code' => 'B-3', 'components' => $components] + $fields)->assertUnprocessable();
        $this->create('blend-batches', ['batch_code' => 'B-4', 'quantity' => '101'] + $fields)->assertUnprocessable();
    }

    public function test_a_batch_is_released_only_when_every_specification_has_a_conforming_sample(): void
    {
        ['tank' => $tank, 'fields' => $fields] = $this->blend();
        $batch = $this->approved('blend-batches', $fields);
        $release = $this->create('quality-releases', ['tank_id' => $tank, 'blend_batch_id' => $batch, 'quantity' => '99', 'occurred_at' => '2026-03-12T06:00:00Z'])->assertCreated()->json('data.id');
        $submit = fn (): TestResponse => $this->actingAs($this->operator)->postJson("/api/v1/quality-releases/$release/submit");
        $submit()->assertConflict();
        $this->specification('OCTANE', '90', '100');
        $this->specification('SULFUR', '0', '10');
        $this->sample('OCTANE', '95', '2026-03-11', ['blend_batch_id' => $batch]);
        $this->assertStringContainsString('SULFUR', $submit()->assertConflict()->content());
        $this->sample('SULFUR', '12', '2026-03-11', ['blend_batch_id' => $batch]);
        $submit()->assertConflict();
        $this->sample('SULFUR', '5', '2026-03-12', ['blend_batch_id' => $batch]);
        $submit()->assertOk();
        $this->actingAs($this->operator)->postJson("/api/v1/quality-releases/$release/approve", ['reason' => 'x'])->assertForbidden();
        $this->decide('quality-releases', $release)->assertOk()->assertJsonPath('data.remaining_quantity', '99.000000');

        $again = $this->submitted('quality-releases', ['tank_id' => $tank, 'blend_batch_id' => $batch, 'quantity' => '1', 'occurred_at' => '2026-03-12T07:00:00Z']);
        $this->decide('quality-releases', $again)->assertConflict();
        $correction = $this->submitted('blend-batches', ['quantity' => '98', 'replaces_id' => $batch, 'notes' => 'تصحيح تجريبي للكمية'] + $fields);
        $this->decide('blend-batches', $correction)->assertConflict();
    }

    /** @return array{0: string, 1: string} tank and approved release */
    private function released(string $quantity = '60'): array
    {
        $tank = $this->tank('BLEND', '100');
        $this->specification('OCTANE', '90', '100');
        $this->sample('OCTANE', '95', '2026-03-11', ['tank_id' => $tank]);

        return [$tank, $this->approved('quality-releases', ['tank_id' => $tank, 'quantity' => $quantity, 'occurred_at' => '2026-03-12T06:00:00Z'])];
    }

    /** @param array<string, mixed> $fields */
    private function allocation(string $tank, string $release, string $quantity, array $fields = []): array
    {
        return $fields + ['tank_id' => $tank, 'release_id' => $release, 'quantity' => $quantity, 'occurred_at' => '2026-03-12T10:00:00Z', 'buyer_name' => 'مشترٍ تجريبي'];
    }

    /** @param array<string, mixed> $fields */
    private function allocated(string $tank, string $release, string $quantity, array $fields = []): string
    {
        return $this->approved('export-allocations', $this->allocation($tank, $release, $quantity, $fields));
    }

    /** @param array<string, mixed> $fields */
    private function export(string $tank, string $allocation, string $quantity, array $fields = []): array
    {
        return $fields + ['tank_id' => $tank, 'allocation_id' => $allocation, 'quantity' => $quantity, 'occurred_at' => '2026-03-13T06:00:00Z', 'destination_kind' => 'export', 'destination_name' => 'ميناء تجريبي', 'transport_mode' => 'sea'];
    }

    /** @return array{0: ?string, 1: ?string} ready and allocated on the daily report */
    private function states(string $date = '2026-03-14'): array
    {
        $report = app(DailyReport::class)->report($this->facility, $date);
        $row = collect($report['products'])->firstWhere('code', 'T_BLEND');

        return [$row['ready'], $row['allocated']];
    }

    public function test_a_tonne_moves_from_ready_to_allocated_to_shipped(): void
    {
        [$tank, $release] = $this->released('100');
        $this->assertSame(['100.000000', '0'], $this->states());
        $allocation = $this->allocated($tank, $release, '60');
        $this->assertSame(['40.000000', '60.000000'], $this->states());
        $first = $this->approved('product-shipments', $this->export($tank, $allocation, '40'));
        $this->assertSame($release, DB::table('product_shipments')->where('id', $first)->value('release_id'));
        $this->assertSame([['40.000000', '20.000000'], '60.000000'], [$this->states(), $this->balance($tank)]);
        // The day of the agreement still shows the state at its end.
        $this->assertSame(['40.000000', '60.000000'], $this->states('2026-03-12'));

        $this->decide('product-shipments', $this->submitted('product-shipments', $this->export($tank, $allocation, '21', ['occurred_at' => '2026-03-13T08:00:00Z'])))->assertConflict();
        $this->decide('product-shipments', $this->submitted('product-shipments', $this->shipment($tank, $release, '41')))->assertConflict();
        $this->decide('export-allocations', $this->submitted('export-allocations', $this->allocation($tank, $release, '41', ['occurred_at' => '2026-03-12T11:00:00Z'])))->assertConflict();

        $this->decide('export-allocations', $allocation, 'cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(['60.000000', '0'], $this->states());
        $correct = fn (string $quantity) => $this->submitted('product-shipments', $this->export($tank, $allocation, $quantity, ['replaces_id' => $first, 'notes' => 'تصحيح تجريبي']));
        $more = $correct('41');
        $this->decide('product-shipments', $more)->assertConflict();
        $this->decide('product-shipments', $more, 'reject')->assertOk();
        $this->decide('product-shipments', $correct('38'))->assertOk();
        $this->assertSame(['62.000000', '0'], $this->states());
    }

    public function test_an_export_needs_an_approved_release_of_the_same_tank(): void
    {
        [$tank, $release] = $this->released();
        $this->create('product-shipments', $this->shipment($tank, $release, '1', ['destination_kind' => 'export', 'region' => null, 'transport_mode' => 'sea']))->assertUnprocessable();
        $draft = $this->submitted('export-allocations', $this->allocation($tank, $release, '10'));
        $this->create('product-shipments', $this->export($tank, $draft, '1'))->assertUnprocessable();
        $this->actingAs($this->operator)->postJson("/api/v1/export-allocations/$draft/approve", ['reason' => 'x'])->assertForbidden();
        $this->decide('export-allocations', $draft)->assertOk()->assertJsonPath('data.remaining_quantity', '10.000000');
        $this->create('product-shipments', $this->export($this->tank('BLEND', '50'), $draft, '1'))->assertUnprocessable();
        $this->create('product-shipments', $this->shipment($tank, $release, '1', ['allocation_id' => $draft]))->assertUnprocessable();
        $this->decide('product-shipments', $this->submitted('product-shipments', $this->export($tank, $draft, '1', ['occurred_at' => '2026-03-12T09:00:00Z'])))->assertConflict();

        $this->approved('product-receipts', ['tank_id' => $tank, 'product_id' => $this->products['BLEND'], 'quantity' => '10', 'occurred_at' => '2026-03-12T18:00:00Z', 'source_kind' => 'production', 'source_unit_id' => $this->unit]);
        $late = $this->submitted('export-allocations', $this->allocation($tank, $release, '5', ['occurred_at' => '2026-03-13T06:00:00Z']));
        $this->decide('export-allocations', $late)->assertConflict();
    }

    public function test_an_export_recorded_before_allocations_can_still_be_corrected(): void
    {
        [$tank, $release] = $this->released();
        $old = $this->approved('product-shipments', $this->shipment($tank, $release, '60'));
        DB::table('product_shipments')->where('id', $old)->update(['destination_kind' => 'export', 'region' => null, 'transport_mode' => 'sea']);
        $fixed = $this->submitted('product-shipments', ['replaces_id' => $old, 'notes' => 'تصحيح تجريبي', 'allocation_id' => null] + $this->export($tank, '', '55'));
        $this->decide('product-shipments', $fixed)->assertOk();
        $this->assertSame(['5.000000', '0'], $this->states());
    }

    public function test_nothing_ships_beyond_the_released_quantity(): void
    {
        [$tank, $release] = $this->released();
        $this->approved('product-shipments', $this->shipment($tank, $release, '40'));
        $this->assertSame('60.000000', $this->balance($tank));
        $over = $this->submitted('product-shipments', $this->shipment($tank, $release, '21', ['occurred_at' => '2026-03-14T06:00:00Z']));
        $this->decide('product-shipments', $over)->assertConflict();
        $early = $this->submitted('product-shipments', $this->shipment($tank, $release, '1', ['occurred_at' => '2026-03-11T06:00:00Z']));
        $this->decide('product-shipments', $early)->assertConflict();
        $allocation = $this->allocated($tank, $release, '1');
        $this->create('product-shipments', $this->export($tank, $allocation, '1', ['transport_mode' => 'road']))->assertUnprocessable();
        $waiting = $this->submitted('product-shipments', $this->shipment($tank, $release, '5', ['occurred_at' => '2026-03-14T08:00:00Z']));

        $this->decide('quality-releases', $release, 'cancel')->assertConflict();
        $this->decide('export-allocations', $allocation, 'cancel')->assertOk();
        $this->decide('quality-releases', $release, 'cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->decide('product-shipments', $waiting)->assertConflict();
        $this->create('product-shipments', $this->shipment($tank, $release, '1'))->assertUnprocessable();
    }

    public function test_new_material_in_the_tank_requires_a_new_release(): void
    {
        [$tank, $release] = $this->released();
        $this->approved('product-receipts', ['tank_id' => $tank, 'product_id' => $this->products['BLEND'], 'quantity' => '10', 'occurred_at' => '2026-03-12T18:00:00Z', 'source_kind' => 'production', 'source_unit_id' => $this->unit]);
        $shipment = $this->submitted('product-shipments', $this->shipment($tank, $release, '5'));
        $this->decide('product-shipments', $shipment)->assertConflict();
        $later = $this->create('quality-releases', ['tank_id' => $tank, 'quantity' => '5', 'occurred_at' => '2026-03-14T06:00:00Z'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/quality-releases/$later/submit")->assertConflict();
    }

    public function test_a_release_cannot_exceed_a_known_tank_balance(): void
    {
        [$tank] = $this->released();
        $second = $this->submitted('quality-releases', ['tank_id' => $tank, 'quantity' => '41', 'occurred_at' => '2026-03-12T08:00:00Z']);
        $this->decide('quality-releases', $second)->assertConflict();
        $unknown = $this->tank('BLEND', null);
        $this->sample('OCTANE', '95', '2026-03-12', ['tank_id' => $unknown]);
        $release = $this->submitted('quality-releases', ['tank_id' => $unknown, 'quantity' => '1', 'occurred_at' => '2026-03-12T08:00:00Z']);
        $this->decide('quality-releases', $release)->assertConflict();
    }

    public function test_vessel_calls_follow_their_steps_and_match_the_operation(): void
    {
        $call = $this->create('vessel-calls', ['vessel_name' => 'سفينة تجريبية', 'purpose' => 'load_product', 'expected_at' => '2026-03-13T00:00:00Z'])->assertCreated()->json('data.id');
        [$tank, $release] = $this->released();
        $export = $this->export($tank, $this->allocated($tank, $release, '10', ['vessel_call_id' => $call]), '10', ['vessel_call_id' => $call]);
        $this->create('product-shipments', $export)->assertUnprocessable();
        $step = fn (string $action, int $version, ?string $at): TestResponse => $this->actingAs($this->operator)->postJson("/api/v1/vessel-calls/$call/$action", array_filter(['lock_version' => $version, 'at' => $at, 'reason' => 'سبب تجريبي كافٍ', 'berth_id' => $action === 'berth' ? DB::table('berths')->value('id') : null]));
        $step('depart', 1, '2026-03-13T02:00:00Z')->assertConflict();
        $step('arrive', 1, '2026-03-13T02:00:00Z')->assertOk()->assertJsonPath('data.status', 'arrived');
        $step('start', 1, '2026-03-13T03:00:00Z')->assertConflict();
        $step('start', 2, '2026-03-13T03:00:00Z')->assertConflict();
        $step('berth', 2, '2026-03-13T01:00:00Z')->assertUnprocessable();
        $step('berth', 2, '2026-03-13T02:30:00Z')->assertOk();
        $step('start', 3, '2026-03-13T03:00:00Z')->assertOk();
        $this->approved('product-shipments', $export);
        $step('cancel', 4, null)->assertConflict();
        $this->create('product-receipts', ['tank_id' => $tank, 'product_id' => $this->products['BLEND'], 'quantity' => '1', 'occurred_at' => '2026-03-13T04:00:00Z', 'source_kind' => 'import', 'supplier_name' => 'x', 'transport_mode' => 'sea', 'vessel_call_id' => $call])->assertUnprocessable();
        $this->actingAs($this->actor(['marine.write'], $this->otherFacility()))->postJson("/api/v1/vessel-calls/$call/depart", ['lock_version' => 4, 'at' => '2026-03-13T05:00:00Z'])->assertForbidden();
        $this->actingAs($this->actor(['marine.read'], $this->otherFacility()))->getJson('/api/v1/vessel-calls')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->actor(['catalogs.read']))->getJson('/api/v1/vessel-calls')->assertForbidden();
    }

    private function otherFacility(): string
    {
        $id = (string) Str::uuid();
        DB::table('facilities')->insert(['id' => $id, 'code' => 'F'.Str::random(5), 'name_ar' => 'مرفق آخر']);

        return $id;
    }

    public function test_summary_separates_destinations_units_and_access(): void
    {
        [$tank, $release] = $this->released();
        $this->approved('product-shipments', $this->shipment($tank, $release, '10'));
        $this->approved('product-shipments', $this->export($tank, $this->allocated($tank, $release, '20'), '15', ['occurred_at' => '2026-03-14T06:00:00Z']));
        $crude = (string) Str::uuid();
        DB::table('tanks')->insert(['id' => $crude, 'facility_id' => $this->facility, 'crude_id' => DB::table('crude_catalog')->value('id'), 'code' => 'CR', 'name_ar' => 'خزان خام', 'capacity' => '1000', 'unit_code' => 't']);
        $this->approved('tank-transfers', ['tank_id' => $crude, 'quantity' => '75', 'occurred_at' => '2026-03-05T06:00:00Z', 'destination_kind' => 'unit', 'destination_unit_id' => $this->unit]);
        $this->approved('tank-transfers', ['tank_id' => $crude, 'quantity' => '25', 'occurred_at' => '2026-03-06T06:00:00Z', 'destination_kind' => 'utility', 'utility_name' => 'الغلايات']);
        $steam = ['period_month' => '2026-02', 'quantity' => '400', 'unit_code' => 't', 'available_at' => '2026-03-01T00:00:00Z', 'utility_code' => 'steam'];
        $this->approved('utility-outputs', ['period_month' => '2026-03'] + $steam);
        $repeat = $this->submitted('utility-outputs', ['period_month' => '2026-03'] + $steam);
        $this->decide('utility-outputs', $repeat)->assertConflict();
        $this->create('utility-outputs', ['utility_code' => 'unknown'] + $steam)->assertUnprocessable();

        $data = $this->actingAs($this->operator)->getJson('/api/v1/movement-summary?period_month=2026-03')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([['local', '10.000000'], ['export', '15.000000']], array_map(fn (array $row) => [$row['destination_kind'], $row['quantity']], $data['shipments']));
        $this->assertSame(['30.000000', '5.000000'], [$data['releases'][0]['remaining_quantity'], $data['allocations'][0]['remaining_quantity']]);
        $this->assertEqualsCanonicalizing([['unit', '75.00'], ['utility', '25.00']], array_map(fn (array $row) => [$row['destination_kind'], $row['share_pct']], $data['crude_use']));
        $this->assertSame(['steam', '400.000000'], [$data['utilities'][0]['utility_code'], $data['utilities'][0]['quantity']]);
        $limited = $this->actingAs($this->actor(['distribution.read']))->getJson('/api/v1/movement-summary')->assertOk()->json('data');
        $this->assertNull($limited['crude_use']);
        $this->assertNull($limited['utilities']);
        $this->actingAs($this->actor(['catalogs.read']))->getJson('/api/v1/movement-summary')->assertForbidden();
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('invalidTanks')]
    public function test_a_tank_holds_exactly_one_kind_of_content(array $fields): void
    {
        $ids = ['crude' => DB::table('crude_catalog')->value('id'), 'product' => $this->products['BASE']];
        $row = array_map(fn ($value) => $ids[$value] ?? $value, array_diff_key($fields, ['content_kind' => 1])) + $fields;
        $base = ['facility_id' => $this->facility, 'code' => 'X1', 'name_ar' => 'خزان', 'capacity' => '10', 'unit_code' => 't'];
        $this->actingAs($this->actor(['catalogs.manage']))->postJson('/api/v1/catalogs/tanks', $row + $base + ['active' => true])->assertUnprocessable();
        $this->expectException(QueryException::class);
        DB::table('tanks')->insert($row + $base + ['id' => (string) Str::uuid()]);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function invalidTanks(): array
    {
        return [
            'both' => [['content_kind' => 'product', 'crude_id' => 'crude', 'product_id' => 'product']],
            'neither' => [['content_kind' => 'product']],
            'kind mismatch' => [['content_kind' => 'crude', 'product_id' => 'product']],
        ];
    }

    public function test_a_temporary_password_only_allows_choosing_a_new_one(): void
    {
        $admin = $this->actor(['users.manage']);
        $employee = $this->actor(['catalogs.read']);
        $login = fn (string $password): TestResponse => $this->postJson('/api/v1/auth/login', ['email' => $employee->email, 'password' => $password]);
        $old = $login('password')->assertOk()->json('token');
        $issue = fn (User $user): TestResponse => $this->actingAs($admin)->postJson("/api/v1/users/{$user->id}/temporary-password", ['reason' => 'نسي الموظف كلمة المرور']);
        $issue($admin)->assertStatus(403);
        $temporary = $issue($employee)->assertOk()->json('data.temporary_password');
        $this->assertStringNotContainsString($temporary, json_encode(DB::table('audit_logs')->get(), JSON_THROW_ON_ERROR));
        $this->app['auth']->forgetGuards();
        $as = fn (string $token) => $this->withHeaders(['Authorization' => 'Bearer '.$token]);
        $as($old)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->flushHeaders();
        $login('password')->assertUnauthorized();
        $token = $login($temporary)->assertOk()->json('token');
        $as($token)->getJson('/api/v1/catalogs/units')->assertForbidden();
        $as($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.must_change_password', true)->assertJsonPath('user.password_reset.issued_by', $admin->name);
        $as($token)->postJson('/api/v1/auth/password', ['current_password' => $temporary, 'password' => 'Chosen-By-Employee-1', 'password_confirmation' => 'Chosen-By-Employee-1'])->assertSuccessful();
        $as($token)->getJson('/api/v1/catalogs/units')->assertOk();

        $this->flushHeaders();
        $second = $issue($employee)->assertOk()->json('data.temporary_password');
        $this->app['auth']->forgetGuards();
        $this->travel(25)->hours();
        $login($second)->assertUnauthorized();
    }
}
