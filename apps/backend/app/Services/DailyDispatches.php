<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Who received an approved daily report and when. The application records the sending; it does not send. */
class DailyDispatches
{
    public function __construct(private DailyApprovals $approvals) {}

    public static function allowed(Request $request, string $facility): bool
    {
        foreach (['planning.write', ...DailyApprovals::permissions()] as $permission) {
            $facilities = TankLedger::facilities($request, $permission);
            if ($facilities === null || in_array($facility, $facilities, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<object> every dispatch of the day, newest first */
    public static function of(string $facility, string $date): array
    {
        return self::query()->where('v.facility_id', $facility)->where('v.business_date', $date)->orderByDesc('d.sent_at')->orderByDesc('d.id')
            ->get(['d.id', 'd.version_id', 'v.revision_no', 'd.form', 'd.recipient', 'd.channel', 'd.sent_at', 'd.note', 'u.name as created_by_name', 'd.cancelled_at', 'd.cancel_reason'])->all();
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version_id' => 'required|uuid', 'form' => 'required|in:detailed,summary,both', 'recipient' => 'required|string|max:255',
            'channel' => 'required|in:email,paper,other', 'sent_at' => 'required|date_format:Y-m-d\TH:i', 'note' => 'nullable|string|max:2000',
        ]);

        return DB::transaction(function () use ($request, $data): JsonResponse {
            $version = $this->version($request, $data['version_id']);
            abort_unless($version->status === 'approved', 409, 'يُسجل إرسال النسخة المعتمدة السارية فقط. حدّث الصفحة.');
            $sent = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $data['sent_at'], TankMovement::TIMEZONE)->startOfMinute()->utc();
            $approved = CarbonImmutable::parse(DB::table('daily_report_approvals')->where('version_id', $version->id)->max('approved_at'), 'UTC')->startOfMinute();
            abort_if($sent->isFuture(), 422, 'وقت الإرسال في المستقبل.');
            abort_if($sent->lt($approved), 422, 'وقت الإرسال قبل الاعتماد النهائي للتقرير.');
            $row = ['form' => $data['form'], 'recipient' => trim($data['recipient']), 'channel' => $data['channel'], 'sent_at' => $sent->format('Y-m-d H:i:s.u')];
            abort_if(DB::table('daily_report_dispatches')->where('version_id', $version->id)->where($row)->whereNull('cancelled_at')->exists(), 409, 'هذا الإرسال مسجل من قبل.');
            $row = ['id' => (string) Str::uuid(), 'version_id' => $version->id] + $row + ['note' => $data['note'] ?? null, 'created_by' => $request->user()->id, 'created_at' => now('UTC')->format('Y-m-d H:i:s.u')];
            DB::table('daily_report_dispatches')->insert($row);
            Governance::audit($request, 'create', 'daily-report-dispatches', $row['id'], null, $row);

            return $this->respond($request, $version, 201);
        });
    }

    /** A wrong entry is cancelled with a reason and stays in the log. */
    public function cancel(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:10|max:2000']);

        return DB::transaction(function () use ($request, $id, $data): JsonResponse {
            $versionId = DB::table('daily_report_dispatches')->where('id', $id)->value('version_id');
            abort_unless($versionId, 404);
            $version = $this->version($request, $versionId);
            $row = DB::table('daily_report_dispatches')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row->cancelled_at === null, 409, 'أُلغي هذا السجل من قبل.');
            $changes = ['cancelled_by' => $request->user()->id, 'cancelled_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'cancel_reason' => $data['reason']];
            DB::table('daily_report_dispatches')->where('id', $id)->update($changes);
            Governance::audit($request, 'cancel', 'daily-report-dispatches', $id, (array) $row, $changes, $data['reason']);

            return $this->respond($request, $version, 200);
        });
    }

    private static function query(): Builder
    {
        return DB::table('daily_report_dispatches as d')->join('daily_report_versions as v', 'v.id', '=', 'd.version_id')->join('users as u', 'u.id', '=', 'd.created_by');
    }

    /** The facility lock keeps the version from being replaced while its sending is recorded. */
    private function version(Request $request, string $id): object
    {
        $facility = DB::table('daily_report_versions')->where('id', $id)->value('facility_id');
        abort_unless($facility, 404);
        abort_unless(self::allowed($request, $facility), 403, 'لا تملك صلاحية تسجيل إرسال التقرير.');
        DailyApprovals::lock($facility);

        return DB::table('daily_report_versions')->where('id', $id)->lockForUpdate()->first(['id', 'facility_id', 'business_date', 'status']);
    }

    private function respond(Request $request, object $version, int $status): JsonResponse
    {
        return response()->json(['data' => $this->approvals->present($request, $version->facility_id, $version->business_date)], $status);
    }
}
