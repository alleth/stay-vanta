<?php
declare(strict_types=1);

namespace App\Model;

use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * How long a booking may be held (Reservation Types phase 4): the latest
 * hold-until falls `holdLatestDaysBefore` days before the check-in date, at
 * `holdLatestTime` hotel time. Each property's own (Settings), with the
 * defaults (the end of the check-in date) while unset.
 */
final class ReservationRules
{
    public const DEFAULT_HOLD_LATEST_DAYS_BEFORE = 0;
    public const DEFAULT_HOLD_LATEST_TIME = '23:59';

    /** The earliest a property may put the limit. */
    public const LIMIT_HOLD_LATEST_DAYS_BEFORE = 30;

    /**
     * @param int $holdLatestDaysBefore Days before the check-in date.
     * @param string $holdLatestTime Hotel time, HH:MM.
     */
    public function __construct(
        public readonly int $holdLatestDaysBefore = self::DEFAULT_HOLD_LATEST_DAYS_BEFORE,
        public readonly string $holdLatestTime = self::DEFAULT_HOLD_LATEST_TIME,
    ) {
    }

    /**
     * The property's rules: its row, or the defaults.
     */
    public static function of(int $propertyId): self
    {
        $row = TableRegistry::getTableLocator()->get('ReservationRules')->find()
            ->where(['property_id' => $propertyId])->first();

        return $row === null
            ? new self()
            : new self((int)$row->get('hold_latest_days_before'), (string)$row->get('hold_latest_time'));
    }

    /**
     * The latest moment a booking arriving on `$checkIn` may be held until.
     */
    public function latestHold(Date $checkIn): DateTime
    {
        $day = $checkIn->subDays($this->holdLatestDaysBefore)->format('Y-m-d');

        return DateTime::parse("$day {$this->holdLatestTime}:00", BusinessTime::timezone())
            ->setTimezone(date_default_timezone_get());
    }

    /**
     * @return array{hold_latest_days_before: int, hold_latest_time: string, defaults: array<string, int|string>}
     */
    public function toArray(): array
    {
        return [
            'hold_latest_days_before' => $this->holdLatestDaysBefore,
            'hold_latest_time' => $this->holdLatestTime,
            'defaults' => [
                'hold_latest_days_before' => self::DEFAULT_HOLD_LATEST_DAYS_BEFORE,
                'hold_latest_time' => self::DEFAULT_HOLD_LATEST_TIME,
            ],
        ];
    }
}
