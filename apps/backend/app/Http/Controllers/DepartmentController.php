<?php

namespace App\Http\Controllers;

use App\Services\AccessControl;
use App\Services\Governance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DepartmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Governance::authorize($request, 'users.manage');
        $rows = DB::table('departments as d')->select('d.*')
            ->selectSub(DB::table('users')->selectRaw('COUNT(*)')->whereColumn('department_id', 'd.id'), 'users_count')
            ->selectSub(DB::table('roles')->selectRaw('COUNT(*)')->whereColumn('department_id', 'd.id'), 'roles_count')
            ->orderBy('d.name_ar')->get();

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        return AccessControl::change($request, function () use ($request): JsonResponse {
            $data = $request->validate(['name_ar' => 'required|string|max:255|unique:departments,name_ar', 'parent_id' => 'nullable|uuid', 'reason' => 'required|string|min:10|max:2000']);
            AccessControl::activeDepartment($data['parent_id'] ?? null);
            $row = ['id' => (string) Str::uuid(), 'name_ar' => $data['name_ar'], 'parent_id' => $data['parent_id'] ?? null, 'active' => true, 'version' => 1, 'created_at' => now('UTC'), 'updated_at' => now('UTC')];
            DB::table('departments')->insert($row);
            Governance::audit($request, 'created', 'departments', $row['id'], null, $row, $data['reason']);

            return response()->json(['data' => $row], 201);
        });
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return AccessControl::change($request, function () use ($request, $id): JsonResponse {
            $old = DB::table('departments')->where('id', $id)->lockForUpdate()->first();
            abort_unless($old, 404);
            $data = $request->validate(['name_ar' => ['required', 'string', 'max:255', Rule::unique('departments', 'name_ar')->ignore($id)], 'parent_id' => 'present|nullable|uuid', 'active' => 'required|boolean', 'version' => 'required|integer|min:1', 'reason' => 'required|string|min:10|max:2000']);
            abort_unless($old->version === (int) $data['version'], 409, 'تغيّر القسم. حدّث الصفحة ثم أعد المحاولة.');
            if ($data['parent_id'] !== $old->parent_id || ($data['active'] && ! $old->active)) {
                AccessControl::activeDepartment($data['parent_id']);
            }
            for ($parent = $data['parent_id']; $parent !== null; $parent = DB::table('departments')->where('id', $parent)->value('parent_id')) {
                abort_if($parent === $id, 422, 'لا يمكن وضع القسم تحت نفسه أو تحت قسم تابع له.');
            }
            abort_if(! $data['active'] && DB::table('departments')->where('parent_id', $id)->where('active', true)->exists(), 409, 'عطّل الأقسام التابعة أو انقلها أولًا.');
            $changes = ['name_ar' => $data['name_ar'], 'parent_id' => $data['parent_id'], 'active' => (bool) $data['active'], 'version' => $old->version + 1, 'updated_at' => now('UTC')];
            DB::table('departments')->where('id', $id)->update($changes);
            Governance::audit($request, 'updated', 'departments', $id, (array) $old, array_merge((array) $old, $changes), $data['reason']);

            return response()->json(['data' => array_merge((array) $old, $changes)]);
        });
    }
}
