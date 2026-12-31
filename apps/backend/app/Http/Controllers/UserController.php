<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccessControl;
use App\Services\Governance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class UserController extends Controller
{
    public function index(Request $request)
    {
        Governance::authorize($request, 'users.manage');

        $usersQuery = User::select('id', 'name', 'email', 'active', 'department_id')->selectSub(DB::table('departments')->select('name_ar')->whereColumn('departments.id', 'users.department_id'), 'department_name');
        if ($request->filled('q')) {
            $q = $request->input('q');
            $usersQuery->where(function ($sub) use ($q) {
                $sub->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%");
            });
        }

        $assignments = DB::table('user_roles as ur')
            ->join('users as u', 'u.id', '=', 'ur.user_id')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->leftJoin('facilities as f', 'f.id', '=', 'ur.facility_id')
            ->leftJoin('refinery_units as ru', 'ru.id', '=', 'ur.unit_id')
            ->select([
                'ur.id',
                'ur.user_id',
                'ur.role_id',
                'ur.facility_id',
                'ur.unit_id',
                'u.name as user_name',
                'u.email as user_email',
                'r.code as role_code',
                'r.name_ar as role_name_ar',
                'f.code as facility_code',
                'f.name_ar as facility_name_ar',
                'ru.code as unit_code',
                'ru.name_ar as unit_name_ar',
            ])
            ->orderBy('u.name')
            ->get();

        return response()->json([
            'data' => [
                'users' => $usersQuery->paginate(50),
                'roles' => DB::table('roles')->get(),
                'permissions' => DB::table('permissions')->get(),
                'assignments' => $assignments,
            ],
        ]);
    }

    public function store(Request $request)
    {
        Governance::authorize($request, 'users.manage');
        $data = $request->validate(['name' => 'required|string|max:255', 'email' => 'required|email|unique:users,email', 'password' => 'required|string|min:12|max:128']);
        $user = AccessControl::change($request, function () use ($data, $request) {
            $user = User::create($data);
            Governance::audit($request, 'created', 'users', $user->id, null, ['name' => $user->name, 'email' => $user->email]);

            return $user;
        });

        return response()->json(['data' => $user], 201);
    }

    /** Shown once and never stored or audited. The employee must replace it before doing anything else. */
    public function temporaryPassword(Request $request, string $id): JsonResponse
    {
        Governance::authorize($request, 'users.manage');
        AccessControl::denySelf($request, $id);
        $reason = $request->validate(['reason' => 'required|string|min:10|max:2000'])['reason'];
        $password = Str::password(16, symbols: false);
        $expires = now()->addDay();
        AccessControl::change($request, function () use ($request, $id, $reason, $password, $expires) {
            $user = User::lockForUpdate()->findOrFail($id);
            abort_unless($user->active, 422, 'الحساب معطّل. فعّله أولًا.');
            $user->password = $password;
            $user->must_change_password = true;
            $user->password_expires_at = $expires;
            $user->save();
            DB::table('api_tokens')->where('user_id', $id)->delete();
            Governance::audit($request, 'temporary_password_issued', 'users', $id, null, ['password_expires_at' => $expires->toIso8601String()], $reason);
        });

        return response()->json(['data' => ['temporary_password' => $password, 'expires_at' => $expires->toIso8601String()]]);
    }

    public function toggleStatus(Request $request, string $id)
    {
        Governance::authorize($request, 'users.manage');
        AccessControl::denySelf($request, $id);
        $data = $request->validate([
            'active' => 'required|boolean',
            'reason' => 'required|string|min:10|max:2000',
        ]);
        $user = AccessControl::change($request, function () use ($request, $id, $data) {
            $user = User::lockForUpdate()->findOrFail($id);
            $oldActive = $user->active;
            $user->active = (bool) $data['active'];
            $user->save();
            Governance::audit(
                $request,
                $user->active ? 'user_activated' : 'user_deactivated',
                'users',
                $user->id,
                ['active' => $oldActive],
                ['active' => $user->active],
                $data['reason']
            );

            return $user;
        });

        return response()->json(['data' => $user]);
    }

    public function assignRole(Request $request, string $id)
    {
        Governance::authorize($request, 'users.manage');
        AccessControl::denySelf($request, $id);
        abort_unless(User::find($id), 404);
        $data = $request->validate(['role_id' => 'required|uuid|exists:roles,id', 'facility_id' => 'nullable|uuid|exists:facilities,id', 'unit_id' => 'nullable|uuid|exists:refinery_units,id', 'reason' => 'required|string|min:10|max:2000']);
        AccessControl::change($request, function () use ($request, $data, $id) {
            AccessControl::assign($id, $data['role_id'], $data);
            Governance::audit($request, 'role_assigned', 'users', $id, null, collect($data)->except('reason')->all(), $data['reason']);
        });

        return response()->json(['data' => ['assigned' => true]]);
    }

    /** Move an employee: set the department and replace every current role assignment in one step. */
    public function transfer(Request $request, string $id)
    {
        Governance::authorize($request, 'users.manage');
        AccessControl::denySelf($request, $id);
        $data = $request->validate(['department_id' => 'nullable|uuid', 'role_ids' => 'present|array|max:20', 'role_ids.*' => 'uuid|distinct', 'facility_id' => 'nullable|uuid|exists:facilities,id', 'unit_id' => 'nullable|uuid|exists:refinery_units,id', 'reason' => 'required|string|min:10|max:2000']);

        return AccessControl::change($request, function () use ($request, $id, $data) {
            $user = User::lockForUpdate()->findOrFail($id);
            if (($data['department_id'] ?? null) !== $user->department_id) {
                AccessControl::activeDepartment($data['department_id'] ?? null);
            }
            $columns = ['role_id', 'facility_id', 'unit_id'];
            $before = ['department_id' => $user->department_id, 'assignments' => DB::table('user_roles')->where('user_id', $id)->get($columns)->all()];
            $user->department_id = $data['department_id'] ?? null;
            $user->save();
            DB::table('user_roles')->where('user_id', $id)->delete();
            foreach ($data['role_ids'] as $roleId) {
                AccessControl::assign($id, $roleId, $data);
            }
            $after = ['department_id' => $user->department_id, 'assignments' => DB::table('user_roles')->where('user_id', $id)->get($columns)->all()];
            Governance::audit($request, 'user_transferred', 'users', $id, $before, $after, $data['reason']);

            return response()->json(['data' => $after]);
        });
    }

    public function revokeRole(Request $request, string $userId, string $assignmentId)
    {
        Governance::authorize($request, 'users.manage');
        AccessControl::denySelf($request, $userId);
        $assignment = DB::table('user_roles')->where('id', $assignmentId)->where('user_id', $userId)->first();
        abort_unless($assignment, 404, 'Role assignment not found.');
        $data = $request->validate([
            'reason' => 'required|string|min:10|max:2000',
        ]);
        AccessControl::change($request, function () use ($request, $userId, $assignmentId, $assignment, $data) {
            DB::table('user_roles')->where('id', $assignmentId)->delete();
            Governance::audit(
                $request,
                'role_revoked',
                'users',
                $userId,
                (array) $assignment,
                null,
                $data['reason']
            );
        });

        return response()->json(['data' => ['revoked' => true]]);
    }
}
