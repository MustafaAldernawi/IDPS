<?php

namespace App\Services;

use App\Http\Controllers\OperationsController;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Service factor = operating days / calendar days. Productivity factor = feed / target feed.
 * Both follow the refinery's own technical reports. A total is given only when every month of
 * the range has approved data: a missing month is reported as missing, never counted as zero.
 */
class UnitPerformance
{
    /** @param array<string, mixed> $data */
    public static function check(string $resource, array $data): void
    {
        abort_unless($data['unit_code'] === 't', 422, 'سجّل تغذية الوحدة بالطن المتري.');
        if ($resource !== 'unit-operations') {
            return;
        }
        abort_unless($data['period_month'] < now('Africa/Tripoli')->format('Y-m'), 422, 'يُسجّل تشغيل الوحدة بعد انتهاء الشهر.');
        $days = self::days($data['period_month']);
        abort_if(bccomp($data['operating_days'], (string) $days, 3) > 0, 422, 'أيام التشغيل أكثر من أيام الشهر.');
        abort_if(bccomp($data['operating_days'], (string) $days, 3) < 0 && empty($data['stop_reason']), 422, 'اكتب سبب التوقف.');
        abort_if(bccomp($data['operating_days'], '0', 3) === 0 && $data['quantity'] !== null && bccomp($data['quantity'], '0', 6) > 0, 422, 'لا يمكن تسجيل تغذية لوحدة لم تعمل طوال الشهر.');
    }

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['unit_id' => 'required|uuid|exists:refinery_units,id', 'period_from' => 'required|date_format:Y-m', 'period_to' => 'required|date_format:Y-m|after_or_equal:period_from']);
        abort_unless(Governance::holdsAny($request->user()->id, ['engineering.read']), 403);
        $months = [];
        for ($month = CarbonImmutable::parse($data['period_from'].'-01'); $month->format('Y-m') <= $data['period_to']; $month = $month->addMonth()) {
            $months[] = $month->format('Y-m');
            abort_if(count($months) > 12, 422, 'اختر مدة لا تزيد على 12 شهرًا.');
        }
        $facts = fn (string $table): Collection => OperationsController::scoped(DB::table($table), $request, 'engineering.read')
            ->where('unit_id', $data['unit_id'])->whereIn('period_month', $months)->where('status', 'approved')->get();
        $operations = $facts('unit_operations')->groupBy('period_month');
        $targets = $facts('unit_feed_targets')->groupBy('period_month');
        $crude = $facts('crude_feed_records')->where('unit_code', 't')->groupBy('period_month');
        $rows = array_map(fn (string $month) => $this->month($month, $operations->get($month), $targets->get($month), $crude->get($month)), $months);

        $feed = $this->total($rows, 'feed');
        $target = $this->total($rows, 'target');
        $operating = $this->total($rows, 'operating_days');
        $calendar = (string) array_sum(array_column($rows, 'calendar_days'));

        return response()->json(['data' => [
            'unit_id' => $data['unit_id'], 'period_from' => $months[0], 'period_to' => end($months), 'months' => $rows,
            'totals' => [
                'calendar_days' => (int) $calendar, 'operating_days' => $operating,
                'stopped_days' => $operating === null ? null : bcsub($calendar, $operating, 3),
                'feed' => $feed, 'target' => $target,
                'service_factor' => $this->factor($operating, $calendar), 'productivity_factor' => $this->factor($feed, $target),
                'unit_status' => $this->status($rows),
            ],
            'products' => $this->products($request, $data['unit_id'], $rows, $feed),
        ]]);
    }

    /** @return array<string, mixed> */
    private function month(string $month, ?Collection $operations, ?Collection $targets, ?Collection $crude): array
    {
        $operation = $operations?->first();
        $feed = $operation?->quantity;
        $conflict = ($operations?->count() ?? 0) > 1 || ($targets?->count() ?? 0) > 1;
        // A named stream is not crude, so crude feed records describe something else.
        if ($crude !== null && $operation?->product_id === null) {
            $totals = $crude->groupBy('crude_id')->map(fn (Collection $rows) => PeriodTotal::resolve($rows));
            $sum = $totals->whereNotNull('quantity')->reduce(fn (?string $sum, array $total) => bcadd($sum ?? '0', $total['quantity'], 6));
            $conflict = $conflict || $totals->contains('conflict', true) || ($feed !== null && $sum !== null && bccomp($feed, $sum, 6) !== 0);
            $feed ??= $sum;
        }
        $feed = $conflict ? null : $feed;
        $target = $conflict ? null : $targets?->first()?->quantity;
        $days = self::days($month);
        $operating = $conflict ? null : $operation?->operating_days;

        return [
            'id' => $month, 'period_month' => $month, 'calendar_days' => $days, 'operating_days' => $operating,
            'stopped_days' => $operating === null ? null : bcsub((string) $days, $operating, 3), 'stop_reason' => $operation?->stop_reason,
            'feed' => $feed, 'target' => $target,
            'service_factor' => $this->factor($operating, (string) $days), 'productivity_factor' => $this->factor($feed, $target),
            'unit_status' => $conflict ? 'source_conflict' : ($operating === null || $feed === null ? 'missing_actual' : ($target === null ? 'missing_target' : 'valid')),
        ];
    }

    /**
     * Yields use the same months as the feed. Nothing can be produced in a month without feed,
     * so product records are required only for the months that had some.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{rows: list<array<string, mixed>>, difference: ?string, difference_pct: ?string}
     */
    private function products(Request $request, string $unit, array $rows, ?string $feed): array
    {
        $running = array_column(array_filter($rows, fn (array $row) => $row['feed'] === null || bccomp($row['feed'], '0', 6) > 0), 'period_month');
        $records = OperationsController::scoped(DB::table('production_records'), $request, 'engineering.read')
            ->where('unit_id', $unit)->whereIn('period_month', array_column($rows, 'period_month'))->where('status', 'approved')->where('unit_code', 't')->get()->groupBy('product_id');
        $names = DB::table('product_catalog')->whereIn('id', $records->keys())->pluck('name_ar', 'id');
        $result = [];
        $output = '0';
        foreach ($records as $product => $items) {
            $months = $items->groupBy('period_month')->map(fn (Collection $month) => PeriodTotal::resolve($month));
            $conflict = $months->contains('conflict', true);
            $complete = ! $conflict && collect($running)->every(fn (string $month) => ($months[$month]['quantity'] ?? null) !== null);
            $quantity = $complete ? $months->whereNotNull('quantity')->reduce(fn (string $sum, array $total) => bcadd($sum, $total['quantity'], 6), '0') : null;
            $output = $quantity === null || $output === null ? null : bcadd($output, $quantity, 6);
            $result[] = ['id' => $product, 'product_name' => $names[$product], 'quantity' => $quantity, 'yield_pct' => $this->factor($quantity, $feed), 'total_status' => $conflict ? 'source_conflict' : ($complete ? 'valid' : 'insufficient_data')];
        }
        $difference = $result === [] || $feed === null || $output === null ? null : bcsub($feed, $output, 6);

        return ['rows' => $result, 'difference' => $difference, 'difference_pct' => $this->factor($difference, $feed)];
    }

    /** @param list<array<string, mixed>> $rows */
    private function total(array $rows, string $field): ?string
    {
        $values = array_column($rows, $field);

        return in_array(null, $values, true) ? null : array_reduce($values, fn (string $sum, string $value) => bcadd($sum, $value, 6), '0');
    }

    /** @param list<array<string, mixed>> $rows */
    private function status(array $rows): string
    {
        $statuses = array_column($rows, 'unit_status');
        foreach (['source_conflict', 'missing_actual', 'missing_target'] as $status) {
            if (in_array($status, $statuses, true)) {
                return $status;
            }
        }

        return 'valid';
    }

    private function factor(?string $value, ?string $base): ?string
    {
        $percentage = EngineeringService::percentage($value, $base);

        return $percentage === null ? null : (string) round((float) $percentage, 2);
    }

    private static function days(string $month): int
    {
        return CarbonImmutable::parse($month.'-01')->daysInMonth;
    }
}
