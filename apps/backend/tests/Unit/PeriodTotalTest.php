<?php

namespace Tests\Unit;

use App\Services\PeriodTotal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PeriodTotalTest extends TestCase
{
    /** @param list<array{0: ?string, 1: ?string, 2: ?string}> $rows */
    #[DataProvider('scopes')]
    public function test_one_total_is_used_per_month(array $rows, ?string $quantity, bool $conflict): void
    {
        $rows = array_map(fn (array $row) => (object) ['period_month' => '2026-02', 'business_date' => $row[0], 'shift_code' => $row[1], 'quantity' => $row[2]], $rows);
        $this->assertSame(['quantity' => $quantity, 'conflict' => $conflict], PeriodTotal::resolve($rows));
    }

    /** @return array<string, array{0: list<array{0: ?string, 1: ?string, 2: ?string}>, 1: ?string, 2: bool}> */
    public static function scopes(): array
    {
        $fullMonth = array_map(fn (int $day) => [sprintf('2026-02-%02d', $day), null, '1.000000'], range(1, 28));

        return [
            'missing is not zero' => [[[null, null, null]], null, false],
            'zero stays zero' => [[[null, null, '0.000000']], '0.000000', false],
            'monthly is not added to daily' => [[[null, null, '100.000000'], ['2026-02-01', null, '40.000000']], '100.000000', false],
            'daily only is summed' => [[['2026-02-01', null, '40.000000'], ['2026-02-02', null, '2.500000']], '42.500000', false],
            'shifts are not added to their day' => [[['2026-02-01', null, '40.000000'], ['2026-02-01', 'A', '15.000000']], '40.000000', false],
            'shifts only are summed' => [[['2026-02-01', 'A', '15.000000'], ['2026-02-01', 'B', '5.000000']], '20.000000', false],
            'repeated month conflicts' => [[[null, null, '100.000000'], [null, null, '100.000000']], null, true],
            'repeated day conflicts' => [[['2026-02-01', null, '1.000000'], ['2026-02-01', null, '1.000000']], null, true],
            'daily above monthly conflicts' => [[[null, null, '10.000000'], ['2026-02-01', null, '11.000000']], null, true],
            'complete month that disagrees conflicts' => [[[null, null, '30.000000'], ...$fullMonth], null, true],
            'complete month that agrees' => [[[null, null, '28.000000'], ...$fullMonth], '28.000000', false],
        ];
    }
}
