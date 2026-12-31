<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Editable departments and roles.
 *
 * role_versions holds each role definition; role_permissions holds only what is in effect now,
 * so an inactive role keeps its definition but grants nothing to any existing permission query.
 */
class AccessControl
{
    /** Codes are tied to checks in the application, so new ones are added here with the feature that uses them. */
    public const PERMISSIONS = [
        'الإدارة' => ['users.manage' => 'إدارة المستخدمين والأقسام والأدوار', 'catalogs.manage' => 'تعديل المرجعيات', 'catalogs.read' => 'عرض المرجعيات', 'audit.read' => 'عرض سجل التدقيق'],
        'الإنتاج' => ['production.read' => 'عرض الإنتاج', 'production.write' => 'إدخال الإنتاج والخام والطاقة والمرافق والفواقد والكيماويات', 'production.approve' => 'اعتماد الإنتاج والخام والطاقة والمرافق والفواقد والكيماويات'],
        'الخزانات والحركة' => ['movement.read' => 'عرض الخزانات والاستلام والأرصدة', 'movement.write' => 'إدخال استلام الخام والمنتجات والصرف وقياس الخزانات', 'movement.approve' => 'اعتماد استلام الخام والمنتجات والصرف وقياس الخزانات'],
        'التوزيع والعمليات البحرية' => ['distribution.read' => 'عرض الشحنات وملخص التوزيع', 'distribution.write' => 'إدخال الإفراج للتصدير وشحنات التوزيع والتصدير', 'distribution.approve' => 'اعتماد الإفراج للتصدير وشحنات التوزيع والتصدير', 'marine.read' => 'عرض رحلات السفن', 'marine.write' => 'تسجيل رحلات السفن وتحديثها'],
        'التخطيط' => ['planning.read' => 'عرض الخطط', 'planning.write' => 'إعداد الخطط والمستهدفات', 'planning.approve' => 'اعتماد الخطط وتعريفات المؤشرات'],
        'اعتماد التقرير اليومي' => ['daily_supervisor.approve' => 'الاعتماد الأول: مشرف مجموعة وردية تخطيط الإنتاج', 'daily_coordinator.approve' => 'الاعتماد الثاني: منسق التخطيط ومتابعة الإنتاج', 'daily_manager.approve' => 'الاعتماد الأخير: مدير إدارة المنتجات والخام'],
        'الأحداث والتوقفات' => ['events.read' => 'عرض الأحداث', 'events.write' => 'تسجيل الأحداث وتحديثها', 'events.approve' => 'اعتماد الأحداث وإلغاؤها'],
        'المختبر والجودة' => ['quality.read' => 'عرض الجودة والخلط', 'quality.write' => 'إدخال العينات ودفعات الخلط وطلب اعتماد الجودة', 'quality.approve' => 'اعتماد العينات ودفعات الخلط واعتماد الجودة للكميات'],
        'هندسة العمليات والتقارير' => ['engineering.read' => 'عرض المؤشرات والتحليلات', 'reports.export' => 'تصدير التقارير'],
        'استيراد البيانات' => ['imports.read' => 'عرض الاستيراد', 'imports.write' => 'رفع الملفات واقتراح الربط', 'imports.approve' => 'اعتماد البيانات المستوردة أو رفضها'],
        'الذكاء الاصطناعي' => ['dataset.read' => 'عرض مجموعات البيانات', 'dataset.write' => 'إنشاء مجموعات البيانات', 'ai.read' => 'عرض النماذج وطلب التوقعات', 'ai.train' => 'تدريب النماذج وتقييمها', 'ai.promote' => 'تفعيل النماذج والتراجع عنها'],
    ];

    /** @return list<string> */
    public static function permissionCodes(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::PERMISSIONS)));
    }

    /**
     * Serialize access changes and recheck the actor under the lock, so two administrators
     * cannot remove each other concurrently and leave the system without one.
     */
    public static function change(Request $request, Closure $change): mixed
    {
        Governance::authorize($request, 'users.manage');

        return DB::transaction(function () use ($request, $change) {
            DB::table('permissions')->where('code', 'users.manage')->lockForUpdate()->first();
            abort_unless(User::where('id', $request->user()->id)->where('active', true)->exists(), 403);
            Governance::authorize($request, 'users.manage');

            return $change();
        }, 3);
    }

    public static function denySelf(Request $request, string $userId): void
    {
        abort_if($request->user()->id === $userId, 403, 'لا يمكنك تعديل صلاحياتك أو قسمك بنفسك.');
    }

    public static function activeDepartment(?string $id): void
    {
        abort_if($id !== null && ! DB::table('departments')->where('id', $id)->where('active', true)->exists(), 422, 'القسم غير موجود أو معطّل.');
    }

    /** @param array<string, mixed> $scope */
    public static function assign(string $userId, string $roleId, array $scope): string
    {
        abort_unless(DB::table('roles')->where('id', $roleId)->where('active', true)->exists(), 422, 'الدور غير موجود أو معطّل.');
        $facility = $scope['facility_id'] ?? null;
        $unit = $scope['unit_id'] ?? null;
        abort_if($unit && DB::table('refinery_units')->where('id', $unit)->value('facility_id') !== $facility, 422, 'Unit must belong to assigned facility');
        $id = (string) Str::uuid();
        DB::table('user_roles')->insertOrIgnore(['id' => $id, 'user_id' => $userId, 'role_id' => $roleId, 'facility_id' => $facility, 'unit_id' => $unit]);

        return $id;
    }

    /** @return array<string, mixed> */
    public static function definition(object $role): array
    {
        $row = DB::table('role_versions')->where('role_id', $role->id)->where('version', $role->version)->first();
        abort_unless($row, 409, 'Role history is incomplete.');

        return json_decode($row->snapshot, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $definition */
    public static function saveVersion(string $roleId, int $version, array $definition, string $reason, ?string $actorId): void
    {
        $definition['permissions'] = array_values(array_unique($definition['permissions']));
        sort($definition['permissions']);
        DB::table('role_versions')->insert(['id' => (string) Str::uuid(), 'role_id' => $roleId, 'version' => $version, 'snapshot' => json_encode($definition, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'reason' => $reason, 'actor_id' => $actorId, 'created_at' => now('UTC')]);
        DB::table('role_permissions')->where('role_id', $roleId)->delete();
        if (! $definition['active']) {
            return;
        }
        foreach ($definition['permissions'] as $code) {
            DB::table('permissions')->insertOrIgnore(['id' => (string) Str::uuid(), 'code' => $code]);
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => DB::table('permissions')->where('code', $code)->value('id')]);
        }
    }
}
