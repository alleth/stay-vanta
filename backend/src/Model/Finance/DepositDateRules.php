<?php
declare(strict_types=1);

namespace App\Model\Finance;

use App\Model\BusinessTime;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * Which earlier days a deposit may be entered for, or voided on (G1-G5,
 * approved 2026-12-03). All dates are hotel days. A day is open when it is not
 * in the future, at most `maxDaysBack` days before today, and, if it falls in
 * the previous month, today is no later than day `previousMonthUntilDay` of
 * this one; months before that are closed. The two limits are each property's
 * own (Settings), with the defaults while unset.
 */
final class DepositDateRules
{
    public const DEFAULT_MAX_DAYS_BACK = 7;
    public const DEFAULT_PREVIOUS_MONTH_UNTIL_DAY = 3;

    /** The widest a property may set them. */
    public const LIMIT_MAX_DAYS_BACK = 31;
    public const LIMIT_PREVIOUS_MONTH_UNTIL_DAY = 28;

    /**
     * @param int $maxDaysBack How many days back a deposit may be dated.
     * @param int $previousMonthUntilDay The day of this month until which last month stays open.
     */
    public function __construct(
        public readonly int $maxDaysBack = self::DEFAULT_MAX_DAYS_BACK,
        public readonly int $previousMonthUntilDay = self::DEFAULT_PREVIOUS_MONTH_UNTIL_DAY,
    ) {
    }

    /**
     * The property's rules: its row, or the defaults.
     */
    public static function of(int $propertyId): self
    {
        $row = TableRegistry::getTableLocator()->get('DepositDateRules')->find()
            ->where(['property_id' => $propertyId])->first();

        return $row === null
            ? new self()
            : new self((int)$row->get('max_days_back'), (int)$row->get('previous_month_until_day'));
    }

    /**
     * The hotel day a stored moment falls on.
     */
    public static function dayOf(DateTime $moment): Date
    {
        return new Date($moment->setTimezone(BusinessTime::timezone())->format('Y-m-d'));
    }

    /**
     * Why `$day` is closed to entries made on `$today`, or null when it's open.
     */
    public function refusal(Date $day, Date $today): ?string
    {
        if ($day > $today) {
            return 'A deposit can\'t be dated in the future.';
        }
        if ($day < $today->subDays($this->maxDaysBack)) {
            return $this->maxDaysBack === 0
                ? 'This property takes deposits for today only.'
                : sprintf('A deposit can be dated at most %d days back.', $this->maxDaysBack);
        }
        $thisMonth = $today->firstOfMonth();
        if ($day >= $thisMonth) {
            return null;
        }
        if ($day < $thisMonth->subMonths(1) || $today->day > $this->previousMonthUntilDay) {
            return 'That month is closed to deposits.';
        }

        return null;
    }

    /**
     * The earliest day open to entries made on `$today`.
     */
    public function earliest(Date $today): Date
    {
        $day = $today->subDays($this->maxDaysBack);
        while ($day < $today && $this->refusal($day, $today) !== null) {
            $day = $day->addDays(1);
        }

        return $day;
    }

    /**
     * @return array{max_days_back: int, previous_month_until_day: int, defaults: array<string, int>, today: string, earliest_date: string}
     */
    public function toArray(Date $today): array
    {
        return [
            'max_days_back' => $this->maxDaysBack,
            'previous_month_until_day' => $this->previousMonthUntilDay,
            'defaults' => [
                'max_days_back' => self::DEFAULT_MAX_DAYS_BACK,
                'previous_month_until_day' => self::DEFAULT_PREVIOUS_MONTH_UNTIL_DAY,
            ],
            'today' => $today->format('Y-m-d'),
            'earliest_date' => $this->earliest($today)->format('Y-m-d'),
        ];
    }
}
