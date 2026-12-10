<?php
declare(strict_types=1);

namespace App\Time;

use App\Event\EventContext;
use App\Model\BusinessTime;
use App\Model\Table\OvertimeEventsTable;
use App\Model\Table\OvertimeRequestsTable;
use Cake\Datasource\EntityInterface;
use Cake\ORM\TableRegistry;

/**
 * Ends pending overtime requests nobody decided in time (Staff, OT3; design
 * review section 4): a request still `pending` once the property's filing
 * window has passed, counted in hotel days from the later of the day it was
 * filed and the day it is for, becomes `expired`, recorded as an `expired`
 * event by the system. Nothing else expires a request. Idempotent: an
 * expired request is no longer pending, so a second run finds nothing; each
 * request is its own transaction under the usual lock order (person, then
 * request).
 */
final class OvertimeExpiry
{
    /**
     * @param int|null $propertyId Only this property, or all.
     * @param bool $dryRun Count only; change nothing.
     * @return array{expired: int, checked: int}
     */
    public static function run(?int $propertyId = null, bool $dryRun = false): array
    {
        $requests = TableRegistry::getTableLocator()->get('OvertimeRequests');
        $events = TableRegistry::getTableLocator()->get('OvertimeEvents');
        $today = BusinessTime::todayString();
        $query = $requests->find()->where(['status' => OvertimeRequestsTable::PENDING])->orderBy(['id' => 'ASC']);
        if ($propertyId !== null) {
            $query->where(['property_id' => $propertyId]);
        }
        $filingDays = [];
        $checked = 0;
        $expired = 0;
        foreach ($query->all() as $candidate) {
            $checked++;
            $pid = (int)$candidate->property_id;
            $filingDays[$pid] ??= Overtime::settings($pid)['filing_days'];
            if (
                !self::isDue($candidate, $filingDays[$pid], $today)
                || self::frozen($candidate)
            ) {
                continue;
            }
            if ($dryRun) {
                $expired++;
                continue;
            }
            $done = $requests->getConnection()->transactional(
                function () use ($requests, $events, $candidate, $filingDays, $today, $pid): bool {
                    Timekeeping::lockPerson((int)$candidate->staff_id);
                    $row = $requests->find()->where(['id' => $candidate->id])->epilog('FOR UPDATE')->first();
                    if (
                        $row === null
                        || $row->status !== OvertimeRequestsTable::PENDING
                        || !self::isDue($row, $filingDays[$pid], $today)
                        || self::frozen($row, true)
                    ) {
                        return false;
                    }
                    $name = TableRegistry::getTableLocator()->get('Users')->find()->select(['name'])
                        ->where(['id' => $row->staff_id])->first()?->get('name');
                    $row->patch(['status' => OvertimeRequestsTable::EXPIRED, 'version' => (int)$row->version + 1], [
                        'guard' => false,
                    ]);
                    $requests->saveOrFail($row, ['atomic' => false]);
                    $events->record(EventContext::system($pid, 'overtime-expiry'), OvertimeEventsTable::EXPIRED, $row, [
                        'columns' => [
                            'staff_id' => (int)$row->staff_id,
                            'work_date' => $row->work_date->format('Y-m-d'),
                            'hours' => Overtime::hours($row->hours),
                        ],
                        'changes' => [
                            'status' => [OvertimeRequestsTable::PENDING, OvertimeRequestsTable::EXPIRED],
                            'filing_days' => $filingDays[$pid],
                        ],
                        'snapshot' => ['staff_name' => $name],
                    ]);

                    return true;
                },
            );
            $expired += $done ? 1 : 0;
        }

        return ['expired' => $expired, 'checked' => $checked];
    }

    /**
     * Whether the request's day is inside a submitted or approved period: nothing in it changes
     * until a Manager reopens the timesheet.
     *
     * @param \Cake\Datasource\EntityInterface $row The request.
     */
    private static function frozen(EntityInterface $row, bool $lock = false): bool
    {
        return Timekeeping::frozenBy(
            (int)$row->get('property_id'),
            (int)$row->get('staff_id'),
            $row->get('work_date')->format('Y-m-d'),
            $lock,
        ) !== null;
    }

    /**
     * Whether the filing window has passed for a pending request.
     *
     * @param \Cake\Datasource\EntityInterface $row The request.
     */
    private static function isDue(EntityInterface $row, int $filingDays, string $today): bool
    {
        $filed = $row->created->setTimezone(BusinessTime::timezone())->format('Y-m-d');
        $start = max($filed, $row->work_date->format('Y-m-d'));

        return Overtime::earliestDate($today, $filingDays) > $start;
    }
}
