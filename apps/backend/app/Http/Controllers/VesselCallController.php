<?php

namespace App\Http\Controllers;

use App\Services\Governance;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Marine schedule: what was expected and what was reported. It records ship calls and commands nothing. */
class VesselCallController extends Controller
{
    /** Each step, the status it needs and the time it records. */
    private const STEPS = ['arrive' => ['scheduled', 'arrived', 'arrived_at'], 'start' => ['arrived', 'operating', 'operation_started_at'], 'depart' => ['operating', 'departed', 'departed_at']];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => 'nullable|in:scheduled,arrived,operating,departed,cancelled', 'purpose' => 'nullable|in:discharge_crude,load_crude,discharge_material,load_product', 'per_page' => 'nullable|integer|between:1,100']);
        $rows = DB::table('vessel_calls')->where(function (Builder $query) use ($request): void {
            foreach (['marine.read', 'marine.write', 'movement.write', 'distribution.write'] as $permission) {
                $query->orWhereExists(fn (Builder $scope) => $this->scope($scope, $request, $permission)->where(fn (Builder $q) => $q->whereNull('ur.facility_id')->orWhereColumn('ur.facility_id', 'vessel_calls.facility_id')));
            }
        });
        abort_unless(Governance::holdsAny($request->user()->id, ['marine.read', 'marine.write', 'movement.write', 'distribution.write']), 403);
        foreach (['status', 'purpose'] as $filter) {
            $rows->when($data[$filter] ?? null, fn (Builder $q, string $value) => $q->where($filter, $value));
        }
        $result = $rows->orderByDesc('expected_at')->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 25));

        return response()->json(['data' => array_map(fn (object $row) => (array) $row + ['label' => $row->vessel_name.' · '.substr($row->expected_at, 0, 10)], $result->items()), 'meta' => ['total' => $result->total(), 'current_page' => $result->currentPage(), 'last_page' => $result->lastPage()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'facility_id' => 'required|uuid|exists:facilities,id', 'vessel_name' => 'required|string|max:255', 'purpose' => 'required|in:discharge_crude,load_crude,discharge_material,load_product',
            'berth' => 'nullable|string|max:64', 'expected_at' => 'required|date', 'source_reference' => 'required|string|max:500', 'notes' => 'nullable|string|max:2000',
        ]);
        $this->authorizeFacility($request, $data['facility_id']);
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $row = ['id' => (string) Str::uuid(), 'expected_at' => $this->utc($data['expected_at']), 'status' => 'scheduled', 'lock_version' => 1, 'created_by' => $request->user()->id, 'created_at' => $now, 'updated_at' => $now] + $data;
        DB::transaction(function () use ($request, $row): void {
            DB::table('vessel_calls')->insert($row);
            Governance::audit($request, 'create', 'vessel-calls', $row['id'], null, $row);
        });

        return response()->json(['data' => $row], 201);
    }

    public function transition(Request $request, string $id, string $action): JsonResponse
    {
        abort_unless(isset(self::STEPS[$action]) || in_array($action, ['reschedule', 'cancel'], true), 404);

        return DB::transaction(function () use ($request, $id, $action): JsonResponse {
            $row = DB::table('vessel_calls')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            $this->authorizeFacility($request, $row->facility_id);
            $data = $request->validate([
                'lock_version' => 'required|integer',
                'at' => $action === 'cancel' ? 'prohibited' : ($action === 'reschedule' ? 'required|date' : 'required|date|before_or_equal:now'),
                'reason' => in_array($action, ['reschedule', 'cancel'], true) ? 'required|string|min:10|max:2000' : 'nullable|string|max:2000',
            ]);
            abort_unless((int) $data['lock_version'] === $row->lock_version, 409, 'تغيّرت الرحلة. حدّث الصفحة ثم أعد المحاولة.');
            [$needed, $status, $column] = self::STEPS[$action] ?? ['scheduled', $action === 'cancel' ? 'cancelled' : 'scheduled', $action === 'cancel' ? null : 'expected_at'];
            abort_unless($row->status === $needed, 409, 'الإجراء لا يناسب حالة الرحلة الحالية.');
            $changes = ['status' => $status, 'lock_version' => $row->lock_version + 1, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')];
            if ($column !== null) {
                $changes[$column] = $this->utc($data['at']);
                $previous = ['start' => $row->arrived_at, 'depart' => $row->operation_started_at][$action] ?? null;
                abort_if($previous !== null && $changes[$column] < $previous, 422, 'الوقت أسبق من الخطوة السابقة.');
            }
            DB::table('vessel_calls')->where('id', $id)->update($changes);
            $after = array_merge((array) $row, $changes);
            Governance::audit($request, $action, 'vessel-calls', $id, (array) $row, $after, $data['reason'] ?? null);

            return response()->json(['data' => $after]);
        });
    }

    private function scope(Builder $query, Request $request, string $permission): Builder
    {
        return $query->selectRaw('1')->from('user_roles as ur')->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('ur.user_id', $request->user()->id)->where('p.code', $permission)->whereNull('ur.unit_id');
    }

    private function authorizeFacility(Request $request, string $facilityId): void
    {
        abort_unless($this->scope(DB::query(), $request, 'marine.write')->where(fn (Builder $q) => $q->whereNull('ur.facility_id')->orWhere('ur.facility_id', $facilityId))->exists(), 403, 'لا تملك صلاحية العمليات البحرية لهذا المرفق.');
    }

    private function utc(string $value): string
    {
        return CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s.u');
    }
}
