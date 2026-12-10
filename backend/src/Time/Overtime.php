<?php
declare(strict_types=1);

namespace App\Time;

use App\Model\Table\OvertimeSettingsTable;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * Overtime arithmetic shared by the filing endpoints (Staff, OT2): the
 * property's settings with their defaults, a day's worked hours and how many
 * of them are over the threshold. Hours only; nothing here is money.
 */
final class Overtime
{
    /**
     * The property's overtime settings, defaults when it has none yet.
     *
     * @return array{filing_days: int, threshold_hours: float|null, requires_approval: bool, version: int|null}
     */
    public static function settings(int $propertyId): array
    {
        $row = TableRegistry::getTableLocator()->get('OvertimeSettings')->find()
            ->where(['property_id' => $propertyId])->first();

        return [
            'filing_days' => $row === null ? OvertimeSettingsTable::DEFAULT_FILING_DAYS : (int)$row->filing_days,
            'threshold_hours' => $row === null || $row->threshold_hours === null ? null : (float)$row->threshold_hours,
            'requires_approval' => $row === null ? true : (bool)$row->requires_approval,
            'version' => $row === null ? null : (int)$row->version,
        ];
    }

    /**
     * The hours a person worked on a hotel day at the property: closed entries
     * plus an open one counted to now, minus unpaid breaks, voided entries out.
     *
     * @param list<int> $userIds People.
     * @param list<string> $days Hotel days, `YYYY-MM-DD`.
     * @return array<string, float> `"<user>|<day>"` => hours (days without time are absent).
     */
    public static function workedHours(int $propertyId, array $userIds, array $days, DateTime $now): array
    {
        if ($userIds === [] || $days === []) {
            return [];
        }
        $entries = TableRegistry::getTableLocator()->get('TimeEntries')->find()->contain(['Breaks'])
            ->where([
                'TimeEntries.property_id' => $propertyId,
                'TimeEntries.user_id IN' => array_values(array_unique($userIds)),
                'TimeEntries.business_date IN' => array_values(array_unique($days)),
            ])->all();
        $groups = [];
        foreach ($entries as $entry) {
            $key = (int)$entry->user_id . '|' . $entry->business_date->format('Y-m-d');
            $groups[$key][] = $entry;
        }
        $hours = [];
        foreach ($groups as $key => $group) {
            $minutes = Timekeeping::totals($group, $now)['worked'];
            $hours[$key] = round($minutes / 60, 2);
        }

        return $hours;
    }

    /**
     * Worked hours above the threshold; null when no threshold is set.
     */
    public static function overThreshold(float $worked, ?float $threshold): ?float
    {
        return $threshold === null ? null : round(max(0.0, $worked - $threshold), 2);
    }

    /**
     * The most a `worked` request may ask for on a day: what was worked above
     * the threshold, or all of the day's worked time when no threshold is set.
     */
    public static function cap(float $worked, ?float $threshold): float
    {
        return $threshold === null ? $worked : (float)self::overThreshold($worked, $threshold);
    }

    /**
     * The earliest hotel day a `worked` request may still be filed for.
     */
    public static function earliestDate(string $today, int $filingDays): string
    {
        return date('Y-m-d', strtotime($today . ' -' . $filingDays . ' days') ?: 0);
    }

    /**
     * The hours as shown: a float with at most two decimals.
     */
    public static function hours(mixed $value): float
    {
        return round((float)$value, 2);
    }
}
