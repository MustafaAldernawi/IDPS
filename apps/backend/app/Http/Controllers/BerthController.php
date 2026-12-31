<?php

namespace App\Http\Controllers;

use App\Services\EngineeringService;
use App\Services\Governance;
use App\Services\TankMovement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Berth occupancy from berthing and departure times, and the recorded reasons a berth was closed. */
class BerthController extends Controller
{
    private const REASONS = ['weather', 'emergency_maintenance', 'planned_maintenance'];

    private const READERS = ['marine.read', 'marine.write'];

    public function occupancy(Request $request): JsonResponse
    {
        $data = $request->validate(['period_from' => 'required|date_format:Y-m', 'period_to' => 'required|date_format:Y-m|after_or_equal:period_from']);
        abort_unless(Governance::holdsAny($request->user()->id, self::READERS), 403);
        $start = CarbonImmutable::parse($data['period_from'].'-01', TankMovement::TIMEZONE);
        abort_if($start->addMonths(12)->format('Y-m') <= $data['period_to'], 422, 'اختر مدة لا تزيد على 12 شهرًا.');
        $from = $start->utc();
        $until = CarbonImmutable::parse($data['period_to'].'-01', TankMovement::TIMEZONE)->addMonth()->utc()->min(CarbonImmutable::now('UTC'));
        abort_unless($until->gt($from), 422, 'الفترة لم تبدأ بعد.');
        [$lower, $upper] = [$from->format('Y-m-d H:i:s.u'), $until->format('Y-m-d H:i:s.u')];

        $berths = VesselCallController::visible(DB::table('berths'), $request, self::READERS)->orderBy('code')->get();
        $calls = DB::table('vessel_calls')->whereIn('berth_id', $berths->pluck('id'))->whereNotNull('berthed_at')->where('berthed_at', '<', $upper)
            ->where(fn (Builder $q) => $q->whereNull('departed_at')->orWhere('departed_at', '>', $lower))
            ->get(['berth_id', 'purpose', 'berthed_at', 'berthed_at as started_at', 'departed_at as actual_end_at'])->groupBy('berth_id');
        $closures = DB::table('berth_closures')->whereIn('berth_id', $berths->pluck('id'))->where('status', 'recorded')->where('started_at', '<', $upper)
            ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $lower))
            ->get(['berth_id', 'reason_code', 'started_at', 'ended_at as actual_end_at'])->groupBy('berth_id');
        // Calls that reached a berth before berths were recorded cannot be placed on one.
        $unplaced = VesselCallController::visible(DB::table('vessel_calls'), $request, self::READERS)->whereNull('berthed_at')->whereNotNull('operation_started_at')->where('operation_started_at', '<', $upper)
            ->where(fn (Builder $q) => $q->whereNull('departed_at')->orWhere('departed_at', '>', $lower))->count();

        return response()->json(['data' => [
            'period_from' => $data['period_from'], 'period_to' => $data['period_to'], 'as_of' => $upper, 'unplaced_calls' => $unplaced,
            'berths' => $berths->map(fn (object $berth) => $this->berth($berth, $calls->get($berth->id, collect()), $closures->get($berth->id, collect()), $lower, $upper))->all(),
        ]]);
    }

    /**
     * Closures count only outside occupied time, as reasons a berth was not in use. What is left was simply free.
     *
     * @return array<string, mixed>
     */
    private function berth(object $berth, Collection $calls, Collection $closures, string $lower, string $upper): array
    {
        $seconds = fn (Collection $rows): int => EngineeringService::downtimeSeconds($rows->map(fn (object $row) => (array) $row)->all(), $lower.'Z', $upper.'Z');
        $total = CarbonImmutable::parse($upper, 'UTC')->getTimestamp() - CarbonImmutable::parse($lower, 'UTC')->getTimestamp();
        // Nothing recorded does not prove the berth stood empty.
        $known = $calls->isNotEmpty() || $closures->isNotEmpty();
        $share = fn (int $part): ?string => $known ? bcadd(bcdiv((string) ($part * 100), (string) $total, 6), '0.005', 2) : null;
        $occupied = $seconds($calls);
        $row = ['id' => $berth->id, 'berth_name' => $berth->name_ar, 'occupancy_pct' => $share($occupied)];
        foreach (self::REASONS as $reason) {
            $row[$reason.'_pct'] = $share($seconds($calls->concat($closures->where('reason_code', $reason))) - $occupied);
        }
        $berthed = $calls->filter(fn (object $call) => $call->berthed_at >= $lower);
        $loading = $berthed->filter(fn (object $call) => str_starts_with($call->purpose, 'load_'))->count();

        return $row + [
            'free_pct' => $share($total - $seconds($calls->concat($closures))),
            'vessel_count' => $berthed->count(), 'loading_count' => $loading, 'discharge_count' => $berthed->count() - $loading,
            'occupancy_status' => $known ? 'valid' : 'no_records',
        ];
    }

    public function closures(Request $request): JsonResponse
    {
        abort_unless(Governance::holdsAny($request->user()->id, self::READERS), 403);
        $rows = VesselCallController::visible(DB::table('berth_closures'), $request, self::READERS)->join('berths as b', 'b.id', '=', 'berth_closures.berth_id')
            ->orderByDesc('berth_closures.started_at')->orderByDesc('berth_closures.id')->paginate(25, ['berth_closures.*', 'b.name_ar as berth_name']);

        return response()->json(['data' => $rows->items(), 'meta' => ['total' => $rows->total(), 'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage()]]);
    }

    public function storeClosure(Request $request): JsonResponse
    {
        $data = $request->validate([
            'berth_id' => 'required|uuid|exists:berths,id', 'reason_code' => 'required|in:'.implode(',', self::REASONS),
            'started_at' => 'required|date|before_or_equal:now', 'ended_at' => 'nullable|date|after:started_at|before_or_equal:now',
            'source_reference' => 'required|string|max:500', 'notes' => 'nullable|string|max:2000',
        ]);
        $data['started_at'] = VesselCallController::utc($data['started_at']);
        $data['ended_at'] = empty($data['ended_at']) ? null : VesselCallController::utc($data['ended_at']);

        return DB::transaction(function () use ($request, $data): JsonResponse {
            $berth = DB::table('berths')->where('id', $data['berth_id'])->lockForUpdate()->first();
            VesselCallController::authorizeFacility($request, $berth->facility_id);
            $overlap = DB::table('berth_closures')->where('berth_id', $berth->id)->where('status', 'recorded')
                ->when($data['ended_at'], fn (Builder $q, string $end) => $q->where('started_at', '<', $end))
                ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $data['started_at']))->lockForUpdate()->first(['id']);
            abort_if($overlap !== null, 409, 'يوجد إغلاق مسجل لنفس المرسى في هذا الوقت.');
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            $row = $data + ['id' => (string) Str::uuid(), 'facility_id' => $berth->facility_id, 'status' => 'recorded', 'lock_version' => 1, 'created_by' => $request->user()->id, 'created_at' => $now, 'updated_at' => $now];
            DB::table('berth_closures')->insert($row);
            Governance::audit($request, 'create', 'berth-closures', $row['id'], null, $row);

            return response()->json(['data' => $row], 201);
        });
    }

    public function transitionClosure(Request $request, string $id, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['end', 'cancel'], true), 404);

        return DB::transaction(function () use ($request, $id, $action): JsonResponse {
            $row = DB::table('berth_closures')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            VesselCallController::authorizeFacility($request, $row->facility_id);
            $data = $request->validate([
                'lock_version' => 'required|integer', 'at' => $action === 'end' ? 'required|date|before_or_equal:now' : 'prohibited',
                'reason' => $action === 'cancel' ? 'required|string|min:10|max:2000' : 'nullable|string|max:2000',
            ]);
            abort_unless((int) $data['lock_version'] === $row->lock_version && $row->status === 'recorded', 409, 'تغيّر السجل. حدّث الصفحة ثم أعد المحاولة.');
            abort_if($action === 'end' && $row->ended_at !== null, 409, 'الإغلاق منتهٍ بالفعل.');
            $changes = ['lock_version' => $row->lock_version + 1, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')]
                + ($action === 'cancel' ? ['status' => 'cancelled'] : ['ended_at' => VesselCallController::utc($data['at'])]);
            abort_if($action === 'end' && $changes['ended_at'] <= $row->started_at, 422, 'وقت الانتهاء أسبق من وقت البداية.');
            DB::table('berth_closures')->where('id', $id)->update($changes);
            $after = array_merge((array) $row, $changes);
            Governance::audit($request, $action, 'berth-closures', $id, (array) $row, $after, $data['reason'] ?? null);

            return response()->json(['data' => $after]);
        });
    }
}
