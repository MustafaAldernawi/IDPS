<?php

namespace Database\Seeders;

use App\Services\AccessControl;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $matrix = [
            'SYSTEM_ADMIN' => ['users.manage', 'catalogs.manage', 'catalogs.read', 'audit.read'],
            'PRODUCTION_ENGINEER' => ['catalogs.read', 'production.write', 'production.read', 'events.write', 'engineering.read'],
            'PROCESS_ENGINEER' => ['catalogs.read', 'production.read', 'production.approve', 'imports.read', 'imports.approve', 'engineering.read', 'quality.read', 'quality.approve', 'events.approve', 'ai.read', 'ai.promote', 'reports.export'],
            'PLANNING_ENGINEER' => ['catalogs.read', 'planning.write', 'planning.read', 'events.write', 'engineering.read', 'ai.read'],
            'OPERATIONS_MANAGER' => ['catalogs.read', 'production.read', 'planning.read', 'planning.approve', 'events.read', 'engineering.read', 'quality.read', 'ai.read', 'ai.promote', 'reports.export', 'audit.read'],
            'ML_OPERATOR' => ['catalogs.read', 'ai.read', 'ai.train', 'dataset.write', 'dataset.read', 'production.read'],
            'DATA_STEWARD' => ['catalogs.read', 'imports.write', 'imports.read', 'dataset.write', 'dataset.read'],
            'LAB_ENGINEER' => ['catalogs.read', 'quality.write', 'quality.read'],
            'DAILY_SUPERVISOR' => ['catalogs.read', 'planning.read', 'planning.write', 'daily_supervisor.approve'],
            'DAILY_COORDINATOR' => ['catalogs.read', 'planning.read', 'daily_coordinator.approve'],
            'DAILY_MANAGER' => ['catalogs.read', 'planning.read', 'daily_manager.approve'],
            'AUDITOR' => ['catalogs.read', 'audit.read', 'engineering.read'],
            'MANAGEMENT_VIEWER' => ['catalogs.read', 'production.read', 'planning.read', 'events.read', 'engineering.read', 'quality.read', 'ai.read'],
        ];
        $names = ['DAILY_SUPERVISOR' => 'مشرف مجموعة وردية تخطيط الإنتاج', 'DAILY_COORDINATOR' => 'منسق التخطيط ومتابعة الإنتاج', 'DAILY_MANAGER' => 'مدير إدارة المنتجات والخام', 'SYSTEM_ADMIN' => 'مدير النظام', 'PRODUCTION_ENGINEER' => 'مهندس إنتاج', 'PROCESS_ENGINEER' => 'مهندس عمليات', 'PLANNING_ENGINEER' => 'مهندس تخطيط', 'OPERATIONS_MANAGER' => 'مدير التشغيل', 'ML_OPERATOR' => 'مشغل الذكاء الاصطناعي', 'DATA_STEWARD' => 'مسؤول البيانات', 'LAB_ENGINEER' => 'مهندس مختبر', 'AUDITOR' => 'مدقق', 'MANAGEMENT_VIEWER' => 'اطلاع الإدارة'];
        foreach ($matrix as $code => $permissions) {
            // Existing roles are edited from the application; reseeding must never undo those edits.
            if (DB::table('roles')->where('code', $code)->exists()) {
                continue;
            }
            $role = (string) Str::uuid();
            DB::table('roles')->insert(['id' => $role, 'code' => $code, 'name_ar' => $names[$code]]);
            AccessControl::saveVersion($role, 1, ['name_ar' => $names[$code], 'description' => null, 'department_id' => null, 'active' => true, 'permissions' => $permissions], 'النسخة الأصلية', null);
        }
        DB::table('facilities')->insertOrIgnore(['id' => (string) Str::uuid(), 'code' => 'ZAWIYA', 'name_ar' => 'مصفاة الزاوية', 'timezone_name' => 'Africa/Tripoli']);
        foreach ([['t', 'mass', 'طن'], ['kg', 'mass', 'كجم'], ['kWh', 'energy', 'kWh'], ['GJ', 'energy', 'GJ'], ['h', 'time', 'ساعة'], ['percent', 'ratio', '%'], ['L', 'volume', 'لتر']] as [$code,$dimension,$symbol]) {
            DB::table('measurement_units')->insertOrIgnore(['code' => $code, 'dimension' => $dimension, 'display_symbol' => $symbol]);
        }
        foreach (['LPG' => 'غاز النفط المسال', 'UNPROCESSED_NAPHTHA' => 'نافثا غير معالجة', 'GASOLINE' => 'جازولين', 'KEROSENE' => 'كيروسين', 'DIESEL' => 'ديزل', 'HEAVY_FUEL_OIL' => 'زيت وقود ثقيل'] as $code => $name) {
            DB::table('product_catalog')->insertOrIgnore(['id' => (string) Str::uuid(), 'code' => $code, 'name_ar' => $name, 'stage' => 'pending_review']);
        }
        foreach (['TOPPED_CRUDE' => 'خام مقطوف', 'ASPHALT' => 'أسفلت', 'VACUUM_GAS_OIL' => 'ديزل خوائي', 'HEAVY_NAPHTHA' => 'نافثا ثقيلة'] as $code => $name) {
            DB::table('product_catalog')->insertOrIgnore(['id' => (string) Str::uuid(), 'code' => $code, 'name_ar' => $name, 'stage' => 'other']);
        }
        DB::table('refinery_units')->insertOrIgnore(['id' => (string) Str::uuid(), 'facility_id' => DB::table('facilities')->where('code', 'ZAWIYA')->value('id'), 'code' => 'ASPHALT_ZAWIYA', 'name_ar' => 'وحدة أسفلت الزاوية']);
        foreach ([1, 2, 3] as $number) {
            DB::table('berths')->insertOrIgnore(['id' => (string) Str::uuid(), 'facility_id' => DB::table('facilities')->where('code', 'ZAWIYA')->value('id'), 'code' => 'BERTH_'.$number, 'name_ar' => 'المرسى رقم '.$number]);
        }
        foreach (['SHARARA' => 'الشرارة', 'HAMADA' => 'الحمادة'] as $code => $name) {
            DB::table('crude_catalog')->insertOrIgnore(['id' => (string) Str::uuid(), 'code' => $code, 'name_ar' => $name]);
        }
    }
}
