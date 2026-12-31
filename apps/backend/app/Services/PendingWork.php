<?php

namespace App\Services;

use App\Http\Controllers\OperationsController;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** What waits for this user: records they may approve, and their own records sent back for correction. */
class PendingWork
{
    /** Reviews with their own endpoints: table, approval permission, waiting status, whether rows name a unit. */
    private const REVIEWS = [
        'unit-status-intervals' => ['unit_status_intervals', 'production.approve', 'pending', true],
        'quality-specifications' => ['quality_specifications', 'quality.approve', 'pending', false],
        'imports' => ['import_batches', 'imports.approve', 'staged', false],
        'transcriptions' => ['report_transcriptions', 'imports.approve', 'pending', false],
        'annotations' => ['engineering_annotations', 'production.approve', 'pending', true],
        'definitions' => ['kpi_definitions', 'planning.approve', 'pending', true],
        'chemical-targets' => ['chemical_targets', 'planning.approve', 'pending', true],
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $request->user()->id;
        $reviews = self::REVIEWS;
        foreach (OperationsController::RESOURCES as $resource => [$table, , $approve]) {
            $reviews[$resource] = [$table, $approve, $resource === 'events' ? 'reported' : 'submitted', true];
        }
        $approvals = [];
        foreach ($reviews as $resource => [$table, $permission, $status, $hasUnit]) {
            if (! Governance::holdsAny($user, [$permission])) {
                continue;
            }
            $row = OperationsController::scoped(DB::table($table), $request, $permission, $hasUnit)
                ->where($table.'.status', $status)->where($table.'.created_by', '!=', $user)
                ->selectRaw("COUNT(*) AS total, MIN($table.created_at) AS oldest_at")->first();
            if ($row->total > 0) {
                $approvals[] = ['id' => $resource, 'resource' => $resource, 'count' => (int) $row->total, 'oldest_at' => $row->oldest_at];
            }
        }
        foreach (DailyApprovals::waiting($request) as $query) {
            $row = $query->selectRaw('COUNT(*) AS total, MIN(v.created_at) AS oldest_at')->first();
            if ($row->total > 0) {
                $daily = ['id' => 'daily-reports', 'resource' => 'daily-reports', 'count' => (int) $row->total + ($daily['count'] ?? 0), 'oldest_at' => min($row->oldest_at, $daily['oldest_at'] ?? $row->oldest_at)];
            }
        }
        if (isset($daily)) {
            $approvals[] = $daily;
        }
        usort($approvals, fn (array $a, array $b) => $a['oldest_at'] <=> $b['oldest_at']);

        $returned = [];
        foreach (OperationsController::RESOURCES as $resource => [$table]) {
            if ($resource === 'events') {
                continue;
            }
            $count = DB::table($table.' as r')->where('r.created_by', $user)->where('r.status', 'rejected')
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from($table.' as n')->whereColumn('n.replaces_id', 'r.id'))->count();
            if ($count > 0) {
                $returned[] = ['id' => $resource, 'resource' => $resource, 'count' => $count];
            }
        }

        return response()->json(['data' => ['approvals' => $approvals, 'returned' => $returned, 'total' => array_sum(array_column($approvals, 'count'))]]);
    }
}
