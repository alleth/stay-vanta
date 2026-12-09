<?php
declare(strict_types=1);

namespace App\Test\TestCase\Time;

use App\Time\PayPeriods;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * How a pay-period schedule cuts the calendar (Time keeping T1, K2/K3): pure
 * date arithmetic, no database.
 */
class PayPeriodsTest extends TestCase
{
    /**
     * @param array<string, mixed> $fields Schedule fields.
     * @return array<string, mixed>
     */
    private function row(int $id, string $type, array $fields = [], ?string $from = null): array
    {
        return $fields + [
            'id' => $id, 'period_type' => $type, 'cutoff_1' => null, 'cutoff_2' => null, 'week_start' => null,
            'anchor_date' => null, 'effective_from' => $from,
        ];
    }

    /**
     * @return array<string, array{0: list<array<string, mixed>>, 1: string, 2: string, 3: string}>
     */
    public static function cuts(): array
    {
        $semi = ['cutoff_1' => 15, 'cutoff_2' => 30];

        return [
            'semi-monthly, the period after a 31-day month starts on the 31st' => [
                [['semi_monthly', $semi]], '2027-01-10', '2026-12-31', '2027-01-15',
            ],
            'semi-monthly, a month after a 30-day month starts on the 1st' => [
                [['semi_monthly', $semi]], '2027-12-10', '2027-12-01', '2027-12-15',
            ],
            'semi-monthly, second half' => [[['semi_monthly', $semi]], '2027-01-16', '2027-01-16', '2027-01-30'],
            'semi-monthly, the 31st starts the next period' => [
                [['semi_monthly', $semi]], '2027-01-31', '2027-01-31', '2027-02-15',
            ],
            'semi-monthly, the 31st is in the 16-day period' => [
                [['semi_monthly', $semi]], '2027-02-10', '2027-01-31', '2027-02-15',
            ],
            'semi-monthly, February ends on its last day' => [
                [['semi_monthly', $semi]], '2027-02-20', '2027-02-16', '2027-02-28',
            ],
            'semi-monthly, leap February' => [[['semi_monthly', $semi]], '2028-02-29', '2028-02-16', '2028-02-29'],
            'semi-monthly 15 and 31 ends every month' => [
                [['semi_monthly', ['cutoff_1' => 15, 'cutoff_2' => 31]]], '2027-04-20', '2027-04-16', '2027-04-30',
            ],
            'monthly on the last day is the calendar month' => [
                [['monthly', ['cutoff_1' => 31]]], '2027-02-14', '2027-02-01', '2027-02-28',
            ],
            'monthly ending on the 10th' => [
                [['monthly', ['cutoff_1' => 10]]], '2027-03-05', '2027-02-11', '2027-03-10',
            ],
            'weekly from Monday' => [[['weekly', ['week_start' => 1]]], '2026-12-09', '2026-12-07', '2026-12-13'],
            'weekly from Sunday' => [[['weekly', ['week_start' => 0]]], '2026-12-13', '2026-12-13', '2026-12-19'],
            'every two weeks from the anchor' => [
                [['biweekly', ['anchor_date' => '2026-12-07']]], '2026-12-25', '2026-12-21', '2027-01-03',
            ],
            'every two weeks, before the anchor' => [
                [['biweekly', ['anchor_date' => '2026-12-07']]], '2026-12-06', '2026-11-23', '2026-12-06',
            ],
        ];
    }

    /**
     * @param list<array{0: string, 1: array<string, mixed>}> $schedules Type and fields.
     */
    #[DataProvider('cuts')]
    public function testADayFallsInItsPeriod(array $schedules, string $day, string $start, string $end): void
    {
        $rows = [];
        foreach ($schedules as $i => [$type, $fields]) {
            $rows[] = $this->row($i + 1, $type, $fields);
        }
        $period = (new PayPeriods($rows))->periodContaining($day);

        $this->assertSame([$start, $end], [$period['start'], $period['end']]);
    }

    public function testNothingIsCutBeforeAScheduleIsSet(): void
    {
        $none = new PayPeriods([]);

        $this->assertFalse($none->configured());
        $this->assertNull($none->periodContaining('2027-01-10'));
        $this->assertNull($none->nextStart('2027-01-10'));
        $this->assertSame([], $none->between('2027-01-01', '2027-03-01'));
    }

    public function testAChangeStartsWithTheNextPeriodAndEarlierPeriodsKeepTheOldCut(): void
    {
        $semi = $this->row(1, 'semi_monthly', ['cutoff_1' => 15, 'cutoff_2' => 30]);
        $only = new PayPeriods([$semi]);
        // Saved on 2027-01-10: the period holding it ends the 15th, so the new schedule starts on the 16th.
        $this->assertSame('2027-01-16', $only->nextStart('2027-01-10'));

        $monthly = $this->row(2, 'monthly', ['cutoff_1' => 31], '2027-01-16');
        $both = new PayPeriods([$semi, $monthly]);

        $this->assertSame('2027-01-15', $both->periodContaining('2027-01-10')['end'], 'earlier day, old cut');
        $this->assertSame(
            ['start' => '2027-01-16', 'end' => '2027-01-31', 'schedule_effective_from' => '2027-01-16'],
            $both->periodContaining('2027-01-20'),
            'the first period of the new schedule starts where the old one ended',
        );
        $this->assertSame('2027-02-01', $both->periodContaining('2027-02-10')['start']);
        $this->assertSame('2027-01-16', $both->pending('2027-01-10')['effective_from']);
        $this->assertNull($both->pending('2027-01-16'));
    }

    public function testASecondChangeBeforeTheFirstTakesEffectWins(): void
    {
        $rows = [
            $this->row(1, 'semi_monthly', ['cutoff_1' => 15, 'cutoff_2' => 30]),
            $this->row(2, 'monthly', ['cutoff_1' => 31], '2027-01-16'),
            $this->row(3, 'weekly', ['week_start' => 1], '2027-01-16'),
        ];
        $periods = new PayPeriods($rows);

        $this->assertSame(3, $periods->pending('2027-01-10')['id']);
        $this->assertSame(3, $periods->inForce('2027-01-20')['id']);
        $this->assertSame('weekly', $periods->inForce('2027-01-20')['period_type']);
        $this->assertSame('2027-01-16', $periods->nextStart('2027-01-10'), 'the same start as the replaced one');
    }

    public function testASaveIsTheSameWhenOnlyTheFieldsOfItsTypeMatch(): void
    {
        $a = $this->row(1, 'monthly', ['cutoff_1' => 31, 'week_start' => 3]);
        $b = $this->row(2, 'monthly', ['cutoff_1' => 31]);

        $this->assertTrue(PayPeriods::same($a, $b));
        $this->assertFalse(PayPeriods::same($a, $this->row(3, 'monthly', ['cutoff_1' => 30])));
    }

    public function testRangesListEveryPeriodTheyTouch(): void
    {
        $periods = new PayPeriods([$this->row(1, 'semi_monthly', ['cutoff_1' => 15, 'cutoff_2' => 30])]);
        $list = $periods->between('2027-01-14', '2027-02-02');

        $this->assertSame(
            [['2026-12-31', '2027-01-15'], ['2027-01-16', '2027-01-30'], ['2027-01-31', '2027-02-15']],
            array_map(fn($p) => [$p['start'], $p['end']], $list),
        );
    }
}
