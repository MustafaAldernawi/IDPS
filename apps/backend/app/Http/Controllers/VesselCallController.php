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
    private const STEPS = ['arrive' => ['scheduled', 'arrived', 'arrived_at'], 'berth' => ['arrived', 'berthed', 'berthed_at'], 'start' => ['berthed', 'operating', 'operation_started_at'], 'depart' => ['operating', 'departed', 'departed_at']];

    /** As announced before loading. What was really moved comes from the approved shipments and receipts. */
    private const CARGO = ['voyage_no' => 'nullable|string|max:64', 'cargo_name' => 'nullable|string|max:255', 'planned_quantity' => ['nullable', 'regex:/^\d{1,14}(\.\d{1,6})?$/', 'numeric', 'gt:0']];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => 'nullable|in:scheduled,arrived,berthed,operating,departed,cancelled', 'purpose' => 'nullable|in:discharge_crude,load_crude,discharge_material,load_product', 'per_page' => 'nullable|integer|between:1,100']);
        $readers = ['marine.read', 'marine.write', 'movement.write', 'distribution.write'];
        abort_unless(Governance::holdsAny($request->user()->id, $readers), 403);
        $rows = self::visible(DB::table('vessel_calls'), $request, $readers)->leftJoin('berths as b', 'b.id', '=', 'vessel_calls.berth_id')->select('vessel_calls.*', 'b.name_ar as berth_name');
        foreach (['status', 'purpose'] as $filter) {
            $rows->when($data[$filter] ?? null, fn (Builder $q, string $value) => $q->where('vessel_calls.'.$filter, $value));
        }
        $result = $rows->orderByDesc('vessel_calls.expected_at')->orderByDesc('vessel_calls.id')->paginate((int) ($data['per_page'] ?? 25));

        return response()->json(['data' => array_map(fn (object $row) => ['berth_name' => $row->berth_name ?? $row->berth] + (array) $row + ['label' => $row->vessel_name.' · '.substr($row->expected_at, 0, 10)], $result->items()), 'meta' => ['total' => $result->total(), 'current_page' => $result->currentPage(), 'last_page' => $result->lastPage()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'facility_id' => 'required|uuid|exists:facilities,id', 'vessel_name' => 'required|string|max:255', 'purpose' => 'required|in:discharge_crude,load_crude,discharge_material,load_product',
            'berth_id' => 'nullable|uuid|exists:berths,id', 'expected_at' => 'required|date', 'source_reference' => 'required|string|max:500', 'notes' => 'nullable|string|max:2000',
        ] + self::CARGO);
        self::authorizeFacility($request, $data['facility_id']);
        self::berth($data['berth_id'] ?? null, $data['facility_id']);
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $row = ['id' => (string) Str::uuid(), 'expected_at' => self::utc($data['expected_at']), 'status' => 'scheduled', 'lock_version' => 1, 'created_by' => $request->user()->id, 'created_at' => $now, 'updated_at' => $now] + $data;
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
            self::authorizeFacility($request, $row->facility_id);
            $data = $request->validate([
                'lock_version' => 'required|integer',
                'at' => $action === 'cancel' ? 'prohibited' : ($action === 'reschedule' ? 'required|date' : 'required|date|before_or_equal:now'),
                'berth_id' => $action === 'berth' ? 'required|uuid|exists:berths,id' : 'prohibited',
                'reason' => in_array($action, ['reschedule', 'cancel'], true) ? 'required|string|min:10|max:2000' : 'nullable|string|max:2000',
            ]);
            abort_unless((int) $data['lock_version'] === $row->lock_version, 409, 'تغيّرت الرحلة. حدّث الصفحة ثم أعد المحاولة.');
            [$needed, $status, $column] = self::STEPS[$action] ?? ['scheduled', $action === 'cancel' ? 'cancelled' : 'scheduled', $action === 'cancel' ? null : 'expected_at'];
            abort_unless($row->status === $needed, 409, 'الإجراء لا يناسب حالة الرحلة الحالية.');
            $changes = ['status' => $status, 'lock_version' => $row->lock_version + 1, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')];
            if ($column !== null) {
                $changes[$column] = self::utc($data['at']);
                $previous = ['berth' => $row->arrived_at, 'start' => $row->berthed_at, 'depart' => $row->operation_started_at][$action] ?? null;
                abort_if($previous !== null && $changes[$column] < $previous, 422, 'الوقت أسبق من الخطوة السابقة.');
            }
            if ($action === 'berth') {
                $changes['berth_id'] = $data['berth_id'];
                self::berth($data['berth_id'], $row->facility_id);
                self::ensureBerthFree($data['berth_id'], $id, $changes['berthed_at'], $changes['berthed_at']);
            } elseif ($action === 'depart' && $row->berthed_at !== null) {
                self::berth($row->berth_id, $row->facility_id, false);
                self::ensureBerthFree($row->berth_id, $id, $row->berthed_at, $changes['departed_at']);
            }
            DB::table('vessel_calls')->where('id', $id)->update($changes);
            $after = array_merge((array) $row, $changes);
            Governance::audit($request, $action, 'vessel-calls', $id, (array) $row, $after, $data['reason'] ?? null);

            return response()->json(['data' => $after]);
        });
    }

    /** The announced cargo can change until the call ends, whatever step the vessel has reached. */
    public function details(Request $request, string $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $row = DB::table('vessel_calls')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            self::authorizeFacility($request, $row->facility_id);
            $data = $request->validate(['lock_version' => 'required|integer'] + self::CARGO);
            abort_unless((int) $data['lock_version'] === $row->lock_version, 409, 'تغيّرت الرحلة. حدّث الصفحة ثم أعد المحاولة.');
            abort_if($row->status === 'cancelled', 409, 'الرحلة ملغاة.');
            $changes = ['lock_version' => $row->lock_version + 1, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')];
            foreach (array_keys(self::CARGO) as $field) {
                $changes[$field] = $data[$field] ?? null;
            }
            DB::table('vessel_calls')->where('id', $id)->update($changes);
            $after = array_merge((array) $row, $changes);
            Governance::audit($request, 'details', 'vessel-calls', $id, (array) $row, $after);

            return response()->json(['data' => $after]);
        });
    }

    /** Replaces wrongly entered times or the berth of steps already taken. The audit log keeps the old values and the reason. */
    public function correct(Request $request, string $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $row = DB::table('vessel_calls')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            self::authorizeFacility($request, $row->facility_id);
            $taken = array_search($row->status, array_column(self::STEPS, 1), true);
            abort_if($taken === false, 409, 'لا توجد خطوات مسجّلة لتصحيحها.');
            $columns = array_column(self::STEPS, 2);
            $rules = ['lock_version' => 'required|integer', 'reason' => 'required|string|min:10|max:2000', 'berth_id' => $taken >= 1 ? 'sometimes|required|uuid|exists:berths,id' : 'prohibited'];
            foreach ($columns as $position => $column) {
                $rules[$column] = $position <= $taken ? 'sometimes|required|date|before_or_equal:now' : 'prohibited';
            }
            $data = $request->validate($rules);
            abort_unless((int) $data['lock_version'] === $row->lock_version, 409, 'تغيّرت الرحلة. حدّث الصفحة ثم أعد المحاولة.');
            $values = array_map(self::utc(...), array_intersect_key($data, array_flip($columns))) + array_intersect_key($data, ['berth_id' => true]);
            $changes = array_filter($values, fn (string $value, string $column) => $value !== $row->{$column}, ARRAY_FILTER_USE_BOTH);
            abort_if($changes === [], 422, 'لم يتغيّر أي وقت أو مرسى.');
            $after = array_merge((array) $row, $changes);
            $times = array_values(array_filter(array_map(fn (string $column) => $after[$column], $columns)));
            $ordered = $times;
            sort($ordered);
            abort_unless($times === $ordered, 422, 'ترتيب الأوقات غير صحيح: الوصول ثم الرسو ثم بدء العملية ثم المغادرة.');
            if (isset($changes['berth_id']) || isset($changes['berthed_at']) || ($after['berthed_at'] !== null && isset($changes['departed_at']))) {
                abort_if($after['berth_id'] === null || $after['berthed_at'] === null, 422, 'أدخل المرسى ووقت الرسو معًا.');
                self::berth($after['berth_id'], $row->facility_id, isset($changes['berth_id']));
                self::ensureBerthFree($after['berth_id'], $id, $after['berthed_at'], $after['departed_at'] ?? $after['berthed_at']);
            }
            $changes += ['lock_version' => $row->lock_version + 1, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')];
            DB::table('vessel_calls')->where('id', $id)->update($changes);
            $after = array_merge($after, $changes);
            Governance::audit($request, 'correct', 'vessel-calls', $id, (array) $row, $after, $data['reason']);

            return response()->json(['data' => $after]);
        });
    }

    /** The berth row stays locked, so two vessels cannot take the same berth at once. */
    private static function berth(?string $id, string $facilityId, bool $needsActive = true): void
    {
        if ($id === null) {
            return;
        }
        $berth = DB::table('berths')->where('id', $id)->lockForUpdate()->first();
        abort_unless($berth->facility_id === $facilityId && ($berth->active || ! $needsActive), 422, 'المرسى لا يتبع المرفق المختار أو معطّل.');
    }

    private static function ensureBerthFree(string $berthId, string $callId, string $from, string $until): void
    {
        $other = DB::table('vessel_calls')->where('berth_id', $berthId)->where('id', '!=', $callId)->whereNotNull('berthed_at')
            ->where('berthed_at', $from === $until ? '<=' : '<', $until)->where(fn (Builder $q) => $q->whereNull('departed_at')->orWhere('departed_at', '>', $from))->lockForUpdate()->first(['vessel_name']);
        abort_if($other !== null, 409, 'المرسى مشغول في هذا الوقت بسفينة أخرى: '.$other?->vessel_name);
    }

    /**
     * Rows of the facilities where the user holds one of the permissions.
     *
     * @param  list<string>  $permissions
     */
    public static function visible(Builder $rows, Request $request, array $permissions): Builder
    {
        $table = $rows->from;

        return $rows->where(function (Builder $query) use ($request, $permissions, $table): void {
            foreach ($permissions as $permission) {
                $query->orWhereExists(fn (Builder $scope) => self::scope($scope, $request, $permission)->where(fn (Builder $q) => $q->whereNull('ur.facility_id')->orWhereColumn('ur.facility_id', $table.'.facility_id')));
            }
        });
    }

    private static function scope(Builder $query, Request $request, string $permission): Builder
    {
        return $query->selectRaw('1')->from('user_roles as ur')->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('ur.user_id', $request->user()->id)->where('p.code', $permission)->whereNull('ur.unit_id');
    }

    public static function authorizeFacility(Request $request, string $facilityId): void
    {
        abort_unless(self::scope(DB::query(), $request, 'marine.write')->where(fn (Builder $q) => $q->whereNull('ur.facility_id')->orWhere('ur.facility_id', $facilityId))->exists(), 403, 'لا تملك صلاحية العمليات البحرية لهذا المرفق.');
    }

    public static function utc(string $value): string
    {
        return CarbonImmutable::parse($value)->utc()->format('Y-m-d H:i:s.u');
    }
}
