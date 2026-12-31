<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const ROLE_NAMES = [
        'SYSTEM_ADMIN' => 'مدير النظام',
        'PRODUCTION_ENGINEER' => 'مهندس إنتاج',
        'PROCESS_ENGINEER' => 'مهندس عمليات',
        'PLANNING_ENGINEER' => 'مهندس تخطيط',
        'OPERATIONS_MANAGER' => 'مدير التشغيل',
        'ML_OPERATOR' => 'مشغل الذكاء الاصطناعي',
        'DATA_STEWARD' => 'مسؤول البيانات',
        'LAB_ENGINEER' => 'مهندس مختبر',
        'AUDITOR' => 'مدقق',
        'MANAGEMENT_VIEWER' => 'اطلاع الإدارة',
    ];

    private function id(Blueprint $table, string $name = 'id'): ColumnDefinition
    {
        return $table->uuid($name)->charset('ascii')->collation('ascii_bin');
    }

    public function up(): void
    {
        Schema::create('departments', function (Blueprint $t) {
            $this->id($t);
            $t->primary('id');
            $t->string('name_ar')->unique();
            $this->id($t, 'parent_id')->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
        });
        Schema::table('departments', function (Blueprint $t) {
            $t->foreign('parent_id')->references('id')->on('departments');
        });
        Schema::table('users', function (Blueprint $t) {
            $this->id($t, 'department_id')->nullable();
            $t->foreign('department_id')->references('id')->on('departments');
        });
        Schema::table('roles', function (Blueprint $t) {
            $this->id($t, 'department_id')->nullable();
            $t->foreign('department_id')->references('id')->on('departments');
            $t->string('description', 1000)->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedInteger('version')->default(1);
        });
        Schema::create('role_versions', function (Blueprint $t) {
            $this->id($t);
            $t->primary('id');
            $this->id($t, 'role_id');
            $t->foreign('role_id')->references('id')->on('roles');
            $t->unsignedInteger('version');
            $t->json('snapshot');
            $t->text('reason');
            $this->id($t, 'actor_id')->nullable();
            $t->foreign('actor_id')->references('id')->on('users');
            $t->dateTime('created_at', 6);
            $t->unique(['role_id', 'version']);
        });

        foreach (self::ROLE_NAMES as $code => $name) {
            DB::table('roles')->where('code', $code)->whereColumn('name_ar', 'code')->update(['name_ar' => $name]);
        }
        foreach (DB::table('roles')->get() as $role) {
            $permissions = DB::table('role_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->where('rp.role_id', $role->id)->pluck('p.code')->all();
            sort($permissions);
            DB::table('role_versions')->insert(['id' => (string) Str::uuid(), 'role_id' => $role->id, 'version' => 1, 'snapshot' => json_encode(['name_ar' => $role->name_ar, 'description' => null, 'department_id' => null, 'active' => true, 'permissions' => $permissions], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'reason' => 'النسخة الأصلية قبل تفعيل إدارة الأدوار', 'created_at' => now('UTC')]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('role_versions');
        Schema::table('roles', function (Blueprint $t) {
            $t->dropForeign(['department_id']);
            $t->dropColumn(['department_id', 'description', 'active', 'version']);
        });
        Schema::table('users', function (Blueprint $t) {
            $t->dropForeign(['department_id']);
            $t->dropColumn('department_id');
        });
        Schema::dropIfExists('departments');
    }
};
