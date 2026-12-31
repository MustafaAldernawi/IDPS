<?php

namespace App\Http\Controllers;

use App\Services\AccessControl;
use App\Services\Governance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    public function permissions(Request $request): JsonResponse
    {
        Governance::authorize($request, 'users.manage');
        $groups = [];
        foreach (AccessControl::PERMISSIONS as $title => $permissions) {
            $groups[] = ['title' => $title, 'permissions' => array_map(fn (string $code, string $label) => ['code' => $code, 'label' => $label], array_keys($permissions), $permissions)];
        }

        return response()->json(['data' => $groups]);
    }

    public function index(Request $request): JsonResponse
    {
        Governance::authorize($request, 'users.manage');
        $rows = DB::table('roles as r')->join('role_versions as v', fn ($join) => $join->on('v.role_id', '=', 'r.id')->on('v.version', '=', 'r.version'))
            ->select('r.*', 'v.snapshot')
            ->selectSub(DB::table('user_roles')->selectRaw('COUNT(DISTINCT user_id)')->whereColumn('role_id', 'r.id'), 'users_count')
            ->selectSub(DB::table('user_roles')->selectRaw('COUNT(*)')->whereColumn('role_id', 'r.id')->where('user_id', $request->user()->id), 'held_by_me')
            ->orderBy('r.name_ar')->get()->map(function (object $row): array {
                $data = (array) $row;
                $data['permissions'] = json_decode($row->snapshot, true, 512, JSON_THROW_ON_ERROR)['permissions'];
                $data['active'] = (bool) $row->active;
                $data['held_by_me'] = (bool) $row->held_by_me;
                unset($data['snapshot']);

                return $data;
            });

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        return AccessControl::change($request, function () use ($request): JsonResponse {
            $data = $request->validate($this->rules());
            AccessControl::activeDepartment($data['department_id'] ?? null);
            $id = (string) Str::uuid();
            $definition = $this->definition($data, true);
            DB::table('roles')->insert(['id' => $id, 'code' => 'ROLE_'.strtoupper(Str::random(12)), 'version' => 1] + collect($definition)->except('permissions')->all());
            AccessControl::saveVersion($id, 1, $definition, $data['reason'], $request->user()->id);
            Governance::audit($request, 'created', 'roles', $id, null, $definition, $data['reason']);

            return response()->json(['data' => ['id' => $id, 'version' => 1] + $definition], 201);
        });
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return AccessControl::change($request, function () use ($request, $id): JsonResponse {
            $data = $request->validate($this->rules($id) + ['active' => 'required|boolean', 'version' => 'required|integer|min:1']);

            return $this->apply($request, $id, (int) $data['version'], $this->definition($data, (bool) $data['active']), $data['reason'], 'updated');
        });
    }

    public function versions(Request $request, string $id): JsonResponse
    {
        Governance::authorize($request, 'users.manage');
        abort_unless(DB::table('roles')->where('id', $id)->exists(), 404);
        $rows = DB::table('role_versions as v')->leftJoin('users as u', 'u.id', '=', 'v.actor_id')->where('v.role_id', $id)->orderByDesc('v.version')
            ->get(['v.version', 'v.snapshot', 'v.reason', 'v.created_at', 'u.name as actor_name'])
            ->map(fn (object $row) => ['snapshot' => json_decode($row->snapshot, true, 512, JSON_THROW_ON_ERROR)] + (array) $row);

        return response()->json(['data' => $rows]);
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        return AccessControl::change($request, function () use ($request, $id): JsonResponse {
            $data = $request->validate(['restore_version' => 'required|integer|min:1', 'version' => 'required|integer|min:1', 'reason' => 'required|string|min:10|max:2000']);
            $row = DB::table('role_versions')->where('role_id', $id)->where('version', $data['restore_version'])->first();
            abort_unless($row, 404);
            $definition = json_decode($row->snapshot, true, 512, JSON_THROW_ON_ERROR);
            abort_if(DB::table('roles')->where('name_ar', $definition['name_ar'])->where('id', '!=', $id)->exists(), 409, 'اسم النسخة السابقة مستخدم الآن لدور آخر.');

            return $this->apply($request, $id, (int) $data['version'], $definition, $data['reason'], 'restored');
        });
    }

    /** @param array<string, mixed> $definition */
    private function apply(Request $request, string $id, int $version, array $definition, string $reason, string $action): JsonResponse
    {
        $role = DB::table('roles')->where('id', $id)->lockForUpdate()->first();
        abort_unless($role, 404);
        abort_unless($role->version === $version, 409, 'تغيّر الدور. حدّث الصفحة ثم أعد المحاولة.');
        $before = AccessControl::definition($role);
        $permissions = $definition['permissions'];
        sort($permissions);
        $accessChanged = $permissions !== $before['permissions'] || $definition['active'] !== $before['active'];
        abort_if($accessChanged && DB::table('user_roles')->where('role_id', $id)->where('user_id', $request->user()->id)->exists(), 403, 'لا يمكنك تغيير صلاحيات دور مسند إليك. يلزم مدير آخر.');
        if ($definition['department_id'] !== $before['department_id']) {
            AccessControl::activeDepartment($definition['department_id']);
        }
        DB::table('roles')->where('id', $id)->update(['version' => $version + 1] + collect($definition)->except('permissions')->all());
        AccessControl::saveVersion($id, $version + 1, $definition, $reason, $request->user()->id);
        Governance::audit($request, $action, 'roles', $id, $before, $definition, $reason);

        return response()->json(['data' => ['id' => $id, 'version' => $version + 1] + $definition]);
    }

    /** @return array<string, mixed> */
    private function rules(?string $id = null): array
    {
        return ['name_ar' => ['required', 'string', 'max:255', Rule::unique('roles', 'name_ar')->ignore($id)], 'description' => 'nullable|string|max:1000', 'department_id' => 'nullable|uuid', 'permissions' => 'present|array', 'permissions.*' => ['string', 'distinct', Rule::in(AccessControl::permissionCodes())], 'reason' => 'required|string|min:10|max:2000'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name_ar: string, description: ?string, department_id: ?string, active: bool, permissions: list<string>}
     */
    private function definition(array $data, bool $active): array
    {
        return ['name_ar' => $data['name_ar'], 'description' => $data['description'] ?? null, 'department_id' => $data['department_id'] ?? null, 'active' => $active, 'permissions' => array_values($data['permissions'])];
    }
}
