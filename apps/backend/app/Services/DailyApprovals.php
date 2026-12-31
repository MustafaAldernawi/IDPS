<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The three approvals of the printed daily report, in its order.
 *
 * The first approval freezes the report, so all three people approve the same figures even if a source
 * record changes later. The last one locks the day; a correction is a new version approved again by
 * all three, and the approved version stays in force until then.
 */
class DailyApprovals
{
    /** step => permission and title as printed */
    public const STEPS = [
        'supervisor' => ['daily_supervisor.approve', 'مشرف مجموعة وردية تخطيط الإنتاج'],
        'coordinator' => ['daily_coordinator.approve', 'منسق التخطيط ومتابعة الإنتاج'],
        'manager' => ['daily_manager.approve', 'مدير إدارة المنتجات والخام'],
    ];

    public function __construct(private DailyReport $reports) {}

    /** @return list<string> */
    public static function permissions(): array
    {
        return array_column(self::STEPS, 0);
    }

    /** Figures and typed values only: the reading time and records still waiting do not change what is approved. */
    public static function fingerprint(array $report): string
    {
        unset($report['as_of'], $report['pending_count']);

        return hash('sha256', json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * What this day shows now: the frozen version while it is being approved or in force, live figures otherwise.
     *
     * @return array<string, mixed>
     */
    public function present(Request $request, string $facility, string $date): array
    {
        $live = $this->reports->report($facility, $date);
        $versions = $this->versions($facility, $date);
        $sheet = DB::table('daily_sheets')->where('facility_id', $facility)->where('business_date', $date)->first(['correction_reason']);
        $pending = $versions->firstWhere('status', 'in_review');
        $approved = $versions->firstWhere('status', 'approved');
        $state = match (true) {
            $pending !== null => 'in_review',
            $approved === null => 'draft',
            $sheet?->correction_reason !== null => 'correcting',
            default => 'approved',
        };
        $shown = $pending ?? ($state === 'approved' ? $approved : null);
        $fingerprint = self::fingerprint($live);
        $latest = $versions->first();
        $step = $pending->next_step ?? ($state === 'approved' ? null : 'supervisor');
        $user = $request->user()->id;
        $blockers = $step === 'supervisor' ? $this->blockers($facility, $date, $sheet !== null) : [];
        $approvals = $shown === null ? collect() : $this->approvals([$shown->id])->get($shown->id, collect());

        return ($shown === null ? $live : $this->frozen($shown)) + ['approval' => [
            'state' => $state,
            'fingerprint' => $shown->content_sha256 ?? $fingerprint,
            'version_id' => $shown?->id, 'revision_no' => $shown->revision_no ?? $versions->whereIn('status', ['approved', 'superseded'])->count() + 1,
            'steps' => $this->steps($approvals),
            'next_step' => $step,
            'may_approve' => $step !== null && $this->allowed($request, self::STEPS[$step][0], $facility) && ! $approvals->contains('user_id', $user),
            'may_return' => $pending !== null && $this->mayReturn($request, $pending, $approvals),
            'may_correct' => $state === 'approved' && $this->allowed($request, 'planning.write', $facility),
            'blockers' => $blockers,
            'day_finished' => $date < now(TankMovement::TIMEZONE)->format('Y-m-d'),
            'sources_changed' => $shown !== null && $shown->content_sha256 !== $fingerprint,
            'correction_reason' => $sheet?->correction_reason,
            'returned' => $latest?->status === 'returned' ? ['by' => $latest->returned_by_name, 'at' => $latest->returned_at, 'reason' => $latest->return_reason] : null,
            'versions' => $versions->map(fn (object $row) => ['id' => $row->id, 'attempt_no' => $row->attempt_no, 'revision_no' => $row->revision_no, 'status' => $row->status, 'created_at' => $row->created_at, 'reason' => $row->return_reason ?? $row->correction_reason])->values()->all(),
            'approved_version_id' => $approved?->id,
            'may_dispatch' => $approved !== null && DailyDispatches::allowed($request, $facility),
            'dispatches' => DailyDispatches::of($facility, $date),
            'waiting_dates' => $this->waitingDates($request, $facility),
        ]];
    }

    /** An earlier version exactly as it was approved. */
    public function version(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->versionData($request, $id)]);
    }

    /** @return array<string, mixed> */
    public function versionData(Request $request, string $id): array
    {
        $row = DB::table('daily_report_versions')->where('id', $id)->first();
        abort_unless($row, 404);
        $this->reports->authorizeReading($request, $row->facility_id);

        return $this->frozen($row) + ['version' => ['id' => $row->id, 'attempt_no' => $row->attempt_no, 'revision_no' => $row->revision_no, 'status' => $row->status, 'sha256' => $row->sha256, 'steps' => $this->steps($this->approvals([$id])->get($id, collect()))]];
    }

    public function approve(Request $request): JsonResponse
    {
        $data = $request->validate($this->reports->scope() + ['step' => 'required|in:'.implode(',', array_keys(self::STEPS)), 'fingerprint' => 'required|string|size:64']);
        [$facility, $date, $step] = [$data['facility_id'], $data['date'], $data['step']];
        abort_unless($this->allowed($request, self::STEPS[$step][0], $facility), 403, 'لا تملك صلاحية هذا الاعتماد.');

        return DB::transaction(function () use ($request, $facility, $date, $step, $data): JsonResponse {
            self::lock($facility);
            $row = $this->versions($facility, $date)->firstWhere('status', 'in_review');
            abort_unless(($row->next_step ?? 'supervisor') === $step, 409, 'تغيّرت مرحلة الاعتماد. حدّث الصفحة.');
            $row = $step === 'supervisor' ? $this->freeze($request, $facility, $date, $data['fingerprint']) : $row;
            abort_unless(hash_equals($row->content_sha256, $data['fingerprint']), 409, 'النسخة المعروضة ليست نسخة الاعتماد. حدّث الصفحة وراجع الأرقام.');
            $this->frozen($row);
            $user = $request->user();
            abort_if(DB::table('daily_report_approvals')->where('version_id', $row->id)->where('user_id', $user->id)->exists(), 403, 'اعتمدت هذه النسخة من قبل. الاعتماد التالي لشخص آخر.');
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            $approval = ['id' => (string) Str::uuid(), 'version_id' => $row->id, 'step' => $step, 'user_id' => $user->id, 'approver_name' => $user->name, 'sha256' => $row->sha256, 'approved_at' => $now];
            DB::table('daily_report_approvals')->insert($approval);
            $names = array_keys(self::STEPS);
            $next = $names[array_search($step, $names, true) + 1] ?? null;
            if ($next === null) {
                foreach (DB::table('daily_report_versions')->where('facility_id', $facility)->where('business_date', $date)->where('status', 'approved')->lockForUpdate()->get(['id', 'status']) as $old) {
                    DB::table('daily_report_versions')->where('id', $old->id)->update(['status' => 'superseded']);
                    Governance::audit($request, 'supersede', 'daily-reports', $old->id, (array) $old, ['status' => 'superseded'], $row->correction_reason);
                }
                DB::table('daily_sheets')->where('facility_id', $facility)->where('business_date', $date)->update(['correction_reason' => null]);
            }
            DB::table('daily_report_versions')->where('id', $row->id)->update(['next_step' => $next, 'status' => $next === null ? 'approved' : 'in_review']);
            Governance::audit($request, 'approve', 'daily-reports', $row->id, null, $approval);

            return $this->respond($request, $facility, $date);
        });
    }

    /** The next approver may send it back; whoever approved first may also withdraw it before the last approval. */
    public function returnVersion(Request $request): JsonResponse
    {
        $data = $request->validate(['version_id' => 'required|uuid', 'reason' => 'required|string|min:10|max:2000']);

        return DB::transaction(function () use ($request, $data): JsonResponse {
            $facility = DB::table('daily_report_versions')->where('id', $data['version_id'])->value('facility_id');
            abort_unless($facility, 404);
            self::lock($facility);
            $row = DB::table('daily_report_versions')->where('id', $data['version_id'])->lockForUpdate()->first();
            abort_unless($row->status === 'in_review', 409, 'هذه النسخة ليست قيد الاعتماد. حدّث الصفحة.');
            abort_unless($this->mayReturn($request, $row, $this->approvals([$row->id])->get($row->id, collect())), 403, 'لا تملك صلاحية إرجاع هذا التقرير.');
            $changes = ['status' => 'returned', 'next_step' => null, 'returned_by' => $request->user()->id, 'returned_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'return_reason' => $data['reason']];
            DB::table('daily_report_versions')->where('id', $row->id)->update($changes);
            Governance::audit($request, 'return', 'daily-reports', $row->id, ['status' => $row->status, 'next_step' => $row->next_step], $changes, $data['reason']);

            return $this->respond($request, $facility, $row->business_date);
        });
    }

    /** Opens an approved day for editing. The approved version stays in force until the new one is approved. */
    public function correct(Request $request): JsonResponse
    {
        $data = $request->validate($this->reports->scope() + ['reason' => 'required|string|min:10|max:2000']);
        abort_unless($this->allowed($request, 'planning.write', $data['facility_id']), 403, 'لا تملك صلاحية تصحيح التقرير اليومي.');

        return DB::transaction(function () use ($request, $data): JsonResponse {
            self::lock($data['facility_id']);
            $sheet = DB::table('daily_sheets')->where('facility_id', $data['facility_id'])->where('business_date', $data['date'])->lockForUpdate()->first();
            abort_unless($sheet !== null && self::locked($data['facility_id'], $data['date']) === 'approved', 409, 'التصحيح متاح للتقرير المعتمد فقط. حدّث الصفحة.');
            DB::table('daily_sheets')->where('id', $sheet->id)->update(['correction_reason' => $data['reason']]);
            Governance::audit($request, 'correct', 'daily-sheets', $sheet->id, ['correction_reason' => null], ['correction_reason' => $data['reason']], $data['reason']);

            return $this->respond($request, $data['facility_id'], $data['date']);
        });
    }

    /** Orders saving, approving and returning of one facility. */
    public static function lock(string $facility): void
    {
        DB::table('facilities')->where('id', $facility)->lockForUpdate()->first(['id']);
    }

    /** The state that stops editing the typed values, or null when they may change. Call it under lock(). */
    public static function locked(string $facility, string $date): ?string
    {
        $statuses = DB::table('daily_report_versions')->where('facility_id', $facility)->where('business_date', $date)->whereIn('status', ['in_review', 'approved'])->lockForUpdate()->pluck('status');
        if ($statuses->contains('in_review')) {
            return 'in_review';
        }

        return $statuses->isNotEmpty() && DB::table('daily_sheets')->where('facility_id', $facility)->where('business_date', $date)->whereNull('correction_reason')->exists() ? 'approved' : null;
    }

    /**
     * Versions waiting for a approval this user can still give.
     *
     * @return list<Builder>
     */
    public static function waiting(Request $request): array
    {
        $queries = [];
        foreach (self::STEPS as $step => [$permission]) {
            $facilities = TankLedger::facilities($request, $permission);
            if ($step === 'supervisor' || $facilities === []) {
                continue;
            }
            $queries[] = DB::table('daily_report_versions as v')->where('v.status', 'in_review')->where('v.next_step', $step)
                ->when($facilities !== null, fn (Builder $q) => $q->whereIn('v.facility_id', $facilities))
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('daily_report_approvals as s')->whereColumn('s.version_id', 'v.id')->where('s.user_id', $request->user()->id));
        }

        return $queries;
    }

    /** @return list<string> */
    private function waitingDates(Request $request, string $facility): array
    {
        return collect(self::waiting($request))->flatMap(fn (Builder $query) => $query->where('v.facility_id', $facility)->pluck('v.business_date'))->unique()->sort()->values()->all();
    }

    private function respond(Request $request, string $facility, string $date): JsonResponse
    {
        return response()->json(['data' => $this->present($request, $facility, $date)]);
    }

    private function freeze(Request $request, string $facility, string $date, string $fingerprint): object
    {
        abort_if(self::locked($facility, $date) !== null, 409, 'التقرير معتمد. افتح تصحيحًا قبل اعتماد نسخة جديدة.');
        $sheet = DB::table('daily_sheets')->where('facility_id', $facility)->where('business_date', $date)->first(['correction_reason']);
        $blockers = $this->blockers($facility, $date, $sheet !== null);
        abort_if($blockers !== [], 409, implode(' ', $blockers));
        $report = $this->reports->report($facility, $date);
        $content = self::fingerprint($report);
        abort_unless(hash_equals($content, $fingerprint), 409, 'تغيّرت أرقام اليوم بعد فتح الصفحة. حدّث الصفحة وراجعها قبل الاعتماد.');
        $versions = $this->versions($facility, $date);
        $snapshot = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $row = [
            'id' => (string) Str::uuid(), 'facility_id' => $facility, 'business_date' => $date, 'attempt_no' => ($versions->max('attempt_no') ?? 0) + 1,
            'revision_no' => $versions->whereIn('status', ['approved', 'superseded'])->count() + 1, 'status' => 'in_review', 'next_step' => 'supervisor',
            'snapshot' => $snapshot, 'sha256' => hash('sha256', $snapshot), 'content_sha256' => $content, 'correction_reason' => $sheet->correction_reason,
            'created_by' => $request->user()->id, 'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ];
        DB::table('daily_report_versions')->insert($row);

        return (object) $row;
    }

    /**
     * Quality decisions come before the report, as the refinery described; other waiting records are only counted.
     *
     * @return list<string>
     */
    private function blockers(string $facility, string $date, bool $saved): array
    {
        $quality = 0;
        foreach (['laboratory_samples', 'quality_releases'] as $table) {
            $quality += DB::table($table)->where('facility_id', $facility)->where('business_date', $date)->where('status', 'submitted')->count();
        }

        return array_values(array_filter([
            $saved ? null : 'احفظ بيانات اليوم قبل الاعتماد.',
            $quality > 0 ? "ينتظر $quality من سجلات الجودة لهذا اليوم قرار هندسة العمليات." : null,
        ]));
    }

    /** @return array<string, mixed> */
    private function frozen(object $row): array
    {
        abort_unless(hash_equals($row->sha256, hash('sha256', $row->snapshot)), 500, 'النسخة المحفوظة لا تطابق بصمتها. أبلغ مدير النظام.');

        // Decoded as objects so that empty value lists stay objects for the client.
        return (array) json_decode($row->snapshot, false, 512, JSON_THROW_ON_ERROR);
    }

    /** @return Collection<int, object> newest first */
    private function versions(string $facility, string $date): Collection
    {
        return DB::table('daily_report_versions as v')->leftJoin('users as u', 'u.id', '=', 'v.returned_by')->where('v.facility_id', $facility)->where('v.business_date', $date)->orderByDesc('v.attempt_no')->get(['v.*', 'u.name as returned_by_name']);
    }

    /** @param list<string> $versions */
    private function approvals(array $versions): Collection
    {
        return DB::table('daily_report_approvals')->whereIn('version_id', $versions)->get()->groupBy('version_id');
    }

    /** @return list<array{step: string, title: string, approver_name: ?string, approved_at: ?string}> */
    private function steps(Collection $approvals): array
    {
        return array_map(function (string $step) use ($approvals): array {
            $approval = $approvals->firstWhere('step', $step);

            return ['step' => $step, 'title' => self::STEPS[$step][1], 'approver_name' => $approval?->approver_name, 'approved_at' => $approval?->approved_at];
        }, array_keys(self::STEPS));
    }

    private function mayReturn(Request $request, object $version, Collection $approvals): bool
    {
        $user = $request->user()->id;
        $approved = $approvals->firstWhere('user_id', $user);

        return $approved !== null ? $approved->step === 'supervisor' : $this->allowed($request, self::STEPS[$version->next_step][0], $version->facility_id);
    }

    private function allowed(Request $request, string $permission, string $facility): bool
    {
        $facilities = TankLedger::facilities($request, $permission);

        return $facilities === null || in_array($facility, $facilities, true);
    }
}
