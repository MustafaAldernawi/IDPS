<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccessControl;
use App\Services\Governance;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'Approved organizational change';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = $this->actor('SYSTEM_ADMIN');
    }

    private function role(string $code): string
    {
        return DB::table('roles')->where('code', $code)->value('id');
    }

    private function actor(string $code): User
    {
        $user = User::factory()->create();
        DB::table('user_roles')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'role_id' => $this->role($code)]);

        return $user;
    }

    /** @param list<string> $permissions */
    private function rolePayload(string $name, array $permissions, array $extra = []): array
    {
        return $extra + ['name_ar' => $name, 'description' => null, 'department_id' => null, 'permissions' => $permissions, 'reason' => self::REASON];
    }

    public function test_permission_catalog_covers_every_seeded_permission(): void
    {
        $this->assertSame([], DB::table('permissions')->whereNotIn('code', AccessControl::permissionCodes())->pluck('code')->all());
    }

    public function test_only_user_managers_can_read_or_change_access(): void
    {
        $this->actingAs($this->actor('OPERATIONS_MANAGER'));
        foreach (['departments', 'roles', 'permissions'] as $path) {
            $this->getJson('/api/v1/'.$path)->assertForbidden();
        }
        $this->postJson('/api/v1/roles', $this->rolePayload('دور', ['users.manage']))->assertForbidden();
        $this->postJson('/api/v1/departments', ['name_ar' => 'قسم', 'reason' => self::REASON])->assertForbidden();
    }

    public function test_role_edit_applies_immediately_and_can_be_restored(): void
    {
        $employee = User::factory()->create();
        $this->actingAs($this->admin);
        $id = $this->postJson('/api/v1/roles', $this->rolePayload('مراقب حركة الزيت', ['production.read']))->assertCreated()->json('data.id');
        $this->postJson("/api/v1/users/{$employee->id}/roles", ['role_id' => $id, 'reason' => self::REASON])->assertOk();
        $this->actingAs($employee)->getJson('/api/v1/monthly-observations')->assertOk();

        $this->actingAs($this->admin)->putJson("/api/v1/roles/{$id}", $this->rolePayload('مراقب الزيت', ['catalogs.read'], ['active' => true, 'version' => 1]))->assertOk()->assertJsonPath('data.version', 2);
        $this->actingAs($employee)->getJson('/api/v1/monthly-observations')->assertForbidden();
        $this->getJson('/api/v1/catalogs/products')->assertOk();

        $this->actingAs($this->admin)->putJson("/api/v1/roles/{$id}", $this->rolePayload('مراقب', [], ['active' => true, 'version' => 1]))->assertConflict();
        $this->postJson("/api/v1/roles/{$id}/restore", ['restore_version' => 1, 'version' => 2, 'reason' => self::REASON])->assertOk()->assertJsonPath('data.name_ar', 'مراقب حركة الزيت');
        $this->getJson("/api/v1/roles/{$id}/versions")->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.version', 3)->assertJsonPath('data.0.actor_name', $this->admin->name);
        $this->actingAs($employee)->getJson('/api/v1/monthly-observations')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['resource_type' => 'roles', 'resource_id' => $id, 'action' => 'restored', 'reason' => self::REASON]);
    }

    public function test_disabled_role_grants_nothing_and_keeps_its_definition(): void
    {
        $employee = $this->actor('LAB_ENGINEER');
        $id = $this->role('LAB_ENGINEER');
        $permissions = ['catalogs.read', 'quality.read', 'quality.write'];
        $this->actingAs($this->admin)->putJson("/api/v1/roles/{$id}", $this->rolePayload('مهندس مختبر', $permissions, ['active' => false, 'version' => 1]))->assertOk();
        $this->assertFalse(Governance::hasPermission($employee->id, 'quality.write'));
        $this->assertSame([], Governance::identity($employee)['role_names']);
        $listed = collect($this->getJson('/api/v1/roles')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame($permissions, $listed['permissions']);
        $this->postJson('/api/v1/users/'.User::factory()->create()->id.'/roles', ['role_id' => $id, 'reason' => self::REASON])->assertUnprocessable();
        $this->putJson("/api/v1/roles/{$id}", $this->rolePayload('مهندس مختبر', $permissions, ['active' => true, 'version' => 2]))->assertOk();
        $this->assertTrue(Governance::hasPermission($employee->id, 'quality.write'));
    }

    public function test_administrator_cannot_change_own_access(): void
    {
        $this->actingAs($this->admin);
        $adminRole = $this->role('SYSTEM_ADMIN');
        $assignment = DB::table('user_roles')->where('user_id', $this->admin->id)->value('id');
        $this->postJson("/api/v1/users/{$this->admin->id}/roles", ['role_id' => $this->role('PROCESS_ENGINEER'), 'reason' => self::REASON])->assertForbidden();
        $this->deleteJson("/api/v1/users/{$this->admin->id}/roles/{$assignment}", ['reason' => self::REASON])->assertForbidden();
        $this->postJson("/api/v1/users/{$this->admin->id}/transfer", ['department_id' => null, 'role_ids' => [], 'reason' => self::REASON])->assertForbidden();
        $current = ['users.manage', 'catalogs.manage', 'catalogs.read', 'audit.read'];
        $this->putJson("/api/v1/roles/{$adminRole}", $this->rolePayload('مدير النظام', [...$current, 'production.approve'], ['active' => true, 'version' => 1]))->assertForbidden();
        $this->putJson("/api/v1/roles/{$adminRole}", $this->rolePayload('مدير النظام', $current, ['active' => false, 'version' => 1]))->assertForbidden();
        $this->putJson("/api/v1/roles/{$adminRole}", $this->rolePayload('مدير المنظومة', $current, ['active' => true, 'version' => 1]))->assertOk();
        $this->assertTrue(Governance::hasPermission($this->admin->id, 'users.manage'));
        $this->assertFalse(Governance::hasPermission($this->admin->id, 'production.approve'));
    }

    public function test_reseeding_preserves_edited_roles(): void
    {
        $id = $this->role('AUDITOR');
        $this->actingAs($this->admin)->putJson("/api/v1/roles/{$id}", $this->rolePayload('مدقق داخلي', ['audit.read'], ['active' => true, 'version' => 1]))->assertOk();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(1, DB::table('role_permissions')->where('role_id', $id)->count());
        $this->assertDatabaseHas('roles', ['id' => $id, 'name_ar' => 'مدقق داخلي', 'version' => 2]);
    }

    public function test_departments_are_renamed_nested_and_disabled_safely(): void
    {
        $this->actingAs($this->admin);
        $parent = $this->postJson('/api/v1/departments', ['name_ar' => 'إدارة المنتجات والخام', 'reason' => self::REASON])->assertCreated()->json('data.id');
        $child = $this->postJson('/api/v1/departments', ['name_ar' => 'مراقبة حركة الزيت', 'parent_id' => $parent, 'reason' => self::REASON])->assertCreated()->json('data.id');
        $base = ['name_ar' => 'إدارة المنتجات', 'active' => true, 'version' => 1, 'reason' => self::REASON];
        $this->putJson("/api/v1/departments/{$parent}", $base + ['parent_id' => $child])->assertUnprocessable();
        $this->putJson("/api/v1/departments/{$parent}", ['active' => false, 'parent_id' => null] + $base)->assertConflict();
        $this->putJson("/api/v1/departments/{$parent}", $base + ['parent_id' => null])->assertOk()->assertJsonPath('data.version', 2);
        $this->putJson("/api/v1/departments/{$parent}", $base + ['parent_id' => null])->assertConflict();
        $this->putJson("/api/v1/departments/{$child}", ['name_ar' => 'مراقبة حركة الزيت', 'active' => false, 'parent_id' => $parent, 'version' => 1, 'reason' => self::REASON])->assertOk();
        $employee = User::factory()->create();
        $this->postJson("/api/v1/users/{$employee->id}/transfer", ['department_id' => $child, 'role_ids' => [], 'reason' => self::REASON])->assertUnprocessable();
        $this->assertDatabaseHas('audit_logs', ['resource_type' => 'departments', 'resource_id' => $parent, 'action' => 'updated']);
    }

    public function test_transfer_replaces_assignments_atomically(): void
    {
        $employee = $this->actor('PRODUCTION_ENGINEER');
        $facility = DB::table('facilities')->value('id');
        $this->actingAs($this->admin);
        $department = $this->postJson('/api/v1/departments', ['name_ar' => 'التخطيط', 'reason' => self::REASON])->json('data.id');
        $payload = ['department_id' => $department, 'facility_id' => $facility, 'reason' => self::REASON];
        $this->postJson("/api/v1/users/{$employee->id}/transfer", $payload + ['role_ids' => [$this->role('PLANNING_ENGINEER'), (string) Str::uuid()]])->assertUnprocessable();
        $this->assertTrue(Governance::hasPermission($employee->id, 'production.write'));
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'department_id' => null]);

        $this->postJson("/api/v1/users/{$employee->id}/transfer", $payload + ['role_ids' => [$this->role('PLANNING_ENGINEER')]])->assertOk();
        $this->assertFalse(Governance::hasPermission($employee->id, 'production.write'));
        $this->assertDatabaseHas('user_roles', ['user_id' => $employee->id, 'role_id' => $this->role('PLANNING_ENGINEER'), 'facility_id' => $facility]);
        $this->actingAs($employee->fresh())->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.department_name', 'التخطيط')->assertJsonPath('user.role_names', ['مهندس تخطيط']);
        $this->assertDatabaseHas('audit_logs', ['resource_id' => $employee->id, 'action' => 'user_transferred']);
    }
}
