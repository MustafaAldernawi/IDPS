<?php

namespace App\Services;

use Carbon\CarbonImmutable;

/**
 * One total for one measurement scope and month.
 *
 * Monthly, daily and shift records describe the same production at different detail, so the
 * coarsest approved record is the total and finer ones are never added on top of it.
 */
class PeriodTotal
{
    /**
     * @param  iterable<object>  $rows  approved rows of one scope with period_month, business_date, shift_code and quantity
     * @return array{quantity: ?string, conflict: bool}
     */
    public static function resolve(iterable $rows): array
    {
        $rows = collect($rows)->whereNotNull('quantity');
        if ($rows->isEmpty()) {
            return ['quantity' => null, 'conflict' => false];
        }
        $monthly = self::level($rows->whereNull('business_date')->all());
        $days = $rows->whereNotNull('business_date')->groupBy('business_date')->map(fn ($day) => self::level($day->all()));
        if ($monthly['conflict'] || $days->contains('conflict', true)) {
            return ['quantity' => null, 'conflict' => true];
        }
        $daily = $days->reduce(fn (?string $sum, array $day) => bcadd($sum ?? '0', $day['quantity'], 6));
        if ($monthly['quantity'] === null) {
            return ['quantity' => $daily, 'conflict' => false];
        }
        if ($daily !== null) {
            $difference = bccomp($daily, $monthly['quantity'], 6);
            $complete = $days->count() === CarbonImmutable::parse($rows->first()->period_month.'-01')->daysInMonth;
            if ($difference > 0 || ($complete && $difference !== 0)) {
                return ['quantity' => null, 'conflict' => true];
            }
        }

        return $monthly;
    }

    /**
     * @param  array<object>  $rows
     * @return array{quantity: ?string, conflict: bool}
     */
    private static function level(array $rows): array
    {
        $whole = null;
        $shifts = [];
        foreach ($rows as $row) {
            if ($row->shift_code === null ? $whole !== null : isset($shifts[$row->shift_code])) {
                return ['quantity' => null, 'conflict' => true];
            }
            if ($row->shift_code === null) {
                $whole = (string) $row->quantity;
            } else {
                $shifts[$row->shift_code] = (string) $row->quantity;
            }
        }
        $sum = $shifts === [] ? null : array_reduce($shifts, fn (string $total, string $quantity) => bcadd($total, $quantity, 6), '0');
        if ($whole !== null && $sum !== null && bccomp($sum, $whole, 6) > 0) {
            return ['quantity' => null, 'conflict' => true];
        }

        return ['quantity' => $whole ?? $sum, 'conflict' => false];
    }
}
