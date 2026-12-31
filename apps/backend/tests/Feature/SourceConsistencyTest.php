<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SourceConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private User $producer;

    private User $engineer;

    private string $facility;

    private string $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->producer = $this->actor('PRODUCTION_ENGINEER');
        $this->engineer = $this->actor('PROCESS_ENGINEER');
        $this->facility = DB::table('facilities')->value('id');
        $this->product = DB::table('product_catalog')->where('code', 'DIESEL')->value('id');
    }

    private function actor(string $role): User
    {
        $user = User::factory()->create();
        DB::table('user_roles')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'role_id' => DB::table('roles')->where('code', $role)->value('id')]);

        return $user;
    }

    /** @param array<string, mixed> $fields */
    private function submit(array $fields = []): string
    {
        $id = $this->actingAs($this->producer)->postJson('/api/v1/production-records', $fields + ['facility_id' => $this->facility, 'unit_id' => null, 'product_id' => $this->product, 'period_month' => '2026-01', 'quantity' => '100', 'unit_code' => 't', 'source_reference' => 'synthetic:record', 'available_at' => '2026-02-01T00:00:00Z'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/production-records/$id/submit")->assertOk();

        return $id;
    }

    private function approve(string $id): TestResponse
    {
        return $this->actingAs($this->engineer)->postJson("/api/v1/production-records/$id/approve", ['reason' => 'Synthetic independent review']);
    }

    private function import(string $csv): TestResponse
    {
        $id = $this->actingAs($this->actor('DATA_STEWARD'))->postJson('/api/v1/imports', ['facility_id' => $this->facility, 'file' => UploadedFile::fake()->createWithContent('synthetic.csv', $csv)])->assertCreated()->json('data.id');
        $this->assertSame(0, DB::table('monthly_observations')->whereIn('status', ['staged', 'flagged'])->whereNotNull('available_at')->count());

        return $this->actingAs($this->engineer)->postJson("/api/v1/imports/$id/approve", ['reason' => 'Synthetic independent review', 'lock_version' => 1]);
    }

    private function comparison(): TestResponse
    {
        return $this->actingAs($this->engineer)->getJson("/api/v1/comparisons/actual-target?facility_id={$this->facility}&period_month=2026-01")->assertOk();
    }

    public function test_daily_detail_and_repeated_records_do_not_inflate_the_month(): void
    {
        $monthly = $this->submit();
        $this->approve($monthly)->assertOk();
        $this->approve($this->submit(['business_date' => '2026-01-05', 'quantity' => '40']))->assertOk();
        $this->comparison()->assertJsonPath('data.0.actual', '100.000000');
        $this->approve($this->submit())->assertConflict();
        $this->comparison()->assertJsonPath('data.0.actual', '100.000000');

        $legacy = (array) DB::table('production_records')->where('id', $monthly)->first();
        DB::table('production_records')->insert(['id' => (string) Str::uuid()] + $legacy);
        $this->comparison()->assertJsonPath('data.0.actual', null)->assertJsonPath('data.0.status', 'source_conflict');
    }

    public function test_approved_form_production_enters_the_monthly_series_and_follows_revisions(): void
    {
        $first = $this->submit();
        $this->assertDatabaseCount('monthly_observations', 0);
        $this->approve($first)->assertOk();
        $this->approve($this->submit(['business_date' => '2026-01-05', 'quantity' => '4']))->assertOk();
        $this->assertDatabaseCount('monthly_observations', 1);
        $observation = DB::table('monthly_observations')->first();
        $this->assertSame([$first, '100.000000', 'approved', 'DIESEL'], [$observation->production_record_id, $observation->quantity, $observation->status, $observation->item_code]);
        $this->actingAs($this->actor('DATA_STEWARD'))->postJson("/api/v1/monthly-observations/{$observation->id}/revise", ['quantity' => '5', 'reason' => 'Must use production record'])->assertConflict();

        $this->approve($this->submit(['quantity' => '110', 'replaces_id' => $first, 'notes' => 'Corrected source']))->assertOk();
        $this->assertDatabaseHas('monthly_observations', ['id' => $observation->id, 'status' => 'superseded']);
        $this->assertDatabaseHas('monthly_observations', ['supersedes_id' => $observation->id, 'status' => 'approved', 'quantity' => '110.000000', 'revision_no' => 2]);
        $this->comparison()->assertJsonPath('data.0.actual', '110.000000')->assertJsonPath('data.0.status', 'missing_target');
        $this->actingAs($this->actor('ML_OPERATOR'))->postJson('/api/v1/ai/datasets', ['name' => 'Entered', 'product_code' => 'DIESEL', 'mode' => 'approved'])->assertCreated();
    }

    public function test_import_replaces_the_published_copy_and_a_difference_blocks_training_data(): void
    {
        $this->approve($this->submit())->assertOk();
        $this->import("month,period_granularity,product_diesel_actual_t\n2026-01,month,90\n")->assertOk();
        $this->assertSame(['90.000000'], DB::table('monthly_observations')->where('status', 'approved')->pluck('quantity')->all());
        $this->comparison()->assertJsonPath('data.0.status', 'source_conflict');
        $this->actingAs($this->actor('ML_OPERATOR'))->postJson('/api/v1/ai/datasets', ['name' => 'Conflicting', 'product_code' => 'DIESEL', 'mode' => 'approved'])->assertUnprocessable();
    }

    public function test_approved_imports_feed_a_forecast_after_approval_but_not_before(): void
    {
        $this->travelTo('2026-04-10 08:00:00');
        $this->import("month,period_granularity,product_diesel_actual_t\n2026-01,month,90\n2026-02,month,100\n2026-03,month,110\n")->assertOk();
        $this->travelTo('2026-04-12 08:00:00');
        $payload = ['product_code' => 'DIESEL', 'facility_id' => $this->facility];
        $this->actingAs($this->actor('ML_OPERATOR'))->postJson('/api/v1/ai/forecasts', $payload + ['period_month' => '2026-04', 'as_of' => '2026-03-31T00:00:00Z'])->assertSuccessful();
        $this->assertDatabaseHas('forecast_runs', ['period_month' => '2026-04', 'status' => 'unavailable', 'prediction' => null]);
        $this->travelTo('2026-04-30 08:00:00');
        $this->postJson('/api/v1/ai/forecasts', $payload + ['period_month' => '2026-05', 'as_of' => '2026-04-30T00:00:00Z'])->assertSuccessful();
        $run = DB::table('forecast_runs')->where('period_month', '2026-05')->first();
        $rows = json_decode($run->input_json, true)['rows'];
        $this->assertCount(3, $rows);
        $this->assertStringStartsWith('2026-04-10', $rows[0]['available_at']);
    }

    public function test_blend_batch_code_and_catalog_names_are_returned(): void
    {
        $author = $this->actor('LAB_ENGINEER');
        $batch = ['facility_id' => $this->facility, 'product_id' => $this->product, 'period_month' => '2026-01', 'quantity' => '10', 'unit_code' => 't', 'source_reference' => 'synthetic:blend', 'available_at' => '2026-02-01T00:00:00Z', 'components' => [['product_id' => $this->product, 'quantity' => '10', 'unit_code' => 't']]];
        $this->actingAs($author)->postJson('/api/v1/blend-batches', $batch)->assertJsonValidationErrors('batch_code');
        $id = $this->postJson('/api/v1/blend-batches', $batch + ['batch_code' => 'B-17'])->assertCreated()->assertJsonPath('data.batch_code', 'B-17')->json('data.id');
        $this->assertDatabaseHas('blend_batches', ['id' => $id, 'batch_code' => 'B-17']);
        $this->submit();
        $this->getJson('/api/v1/production-records')->assertOk()->assertJsonPath('data.0.product_code', 'DIESEL')->assertJsonPath('data.0.product_name', 'ديزل');
    }
}
