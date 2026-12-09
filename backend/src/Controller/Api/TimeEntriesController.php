<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Auth\StaffHierarchy;
use App\Model\BusinessTime;
use App\Model\Table\TimeEntriesTable;
use App\Time\Timekeeping;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\DateTime;

/**
 * Reading time entries (Time keeping T1, slice 2; contract:
 * specs/timekeeping-t1-contract.md). Everyone with `staff.time.view` reads
 * their own; `staff.time.view_all` reads anyone's at the property. Another
 * property's entries and people are 404. Writing is the clock (TimeController)
 * and, in slice 3, a Manager's corrections.
 */
class TimeEntriesController extends AppController
{
    private const STATUSES = ['open', 'closed', 'voided', 'all'];
    private const DEFAULT_DAYS = 14;
    private const PAGE_SIZE = 25;
    private const MAX_PAGE_SIZE = 100;

    /**
     * GET /api/time-entries?user_id=&from=&to=&status=&page=&limit= → {time_entries, total, page, limit}
     *
     * No `user_id`: your own, or everyone at the property with `view_all`.
     * Another person's `user_id` needs `view_all` (403), and must belong to
     * this property (404). `from`/`to` are hotel days; with neither (and not
     * `status=open`) the last 14 days. A voided entry shows only with
     * `status=voided` or `all`. Newest first.
     */
    public function index(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::STAFF_TIME_VIEW);
        $propertyId = $this->requiredPropertyId();
        $me = (int)$this->currentUser->id;
        $all = $this->can(Permissions::STAFF_TIME_VIEW_ALL);

        $userId = $all ? null : $me;
        $asked = $this->request->getQuery('user_id');
        if ($asked !== null && $asked !== '') {
            if (!ctype_digit((string)$asked)) {
                throw new BadRequestException('user_id must be a person\'s id.');
            }
            $asked = (int)$asked;
            if ($asked !== $me) {
                if (!$all) {
                    throw new ForbiddenException('You can only see your own time.');
                }
                $this->requireMember($asked, $propertyId);
            }
            $userId = $asked;
        }

        $status = (string)($this->request->getQuery('status') ?? '');
        if ($status !== '' && !in_array($status, self::STATUSES, true)) {
            throw new BadRequestException('status is one of open, closed, voided or all.');
        }
        $from = $this->dayParam('from');
        $to = $this->dayParam('to');
        if ($from !== null && $to !== null && $from > $to) {
            throw new BadRequestException('from must not be after to.');
        }
        if ($from === null && $to === null && $status !== 'open') {
            $from = BusinessTime::today()->subDays(self::DEFAULT_DAYS - 1)->format('Y-m-d');
        }

        $query = $this->fetchTable('TimeEntries')->find()
            ->contain(['Breaks'])
            ->where(['TimeEntries.property_id' => $propertyId]);
        if ($userId !== null) {
            $query->where(['TimeEntries.user_id' => $userId]);
        }
        if ($status === 'all') {
            // every status
        } elseif ($status === '') {
            $query->where(['TimeEntries.status IN' => [TimeEntriesTable::OPEN, TimeEntriesTable::CLOSED]]);
        } else {
            $query->where(['TimeEntries.status' => $status]);
        }
        if ($from !== null) {
            $query->where(['TimeEntries.business_date >=' => $from]);
        }
        if ($to !== null) {
            $query->where(['TimeEntries.business_date <=' => $to]);
        }

        $total = (clone $query)->contain([], true)->count();
        $page = max(1, (int)($this->request->getQuery('page') ?? 1));
        $limit = (int)($this->request->getQuery('limit') ?? self::PAGE_SIZE);
        $limit = min(self::MAX_PAGE_SIZE, max(1, $limit));
        $rows = $query->orderBy(['TimeEntries.clocked_in_at' => 'DESC', 'TimeEntries.id' => 'DESC'])
            ->limit($limit)->offset(($page - 1) * $limit)->all()->toList();

        $names = $this->namesOf(array_map(fn($r) => (int)$r->user_id, $rows));
        $statuses = Timekeeping::statusesOf($rows);
        $now = DateTime::now();
        $this->set([
            'time_entries' => array_map(
                fn($r) => TimeEntriesTable::present($r, $names[$r->user_id] ?? null, $now, $statuses[(int)$r->id]),
                $rows,
            ),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ]);
        $this->viewBuilder()->setOption('serialize', ['time_entries', 'total', 'page', 'limit']);
    }

    /**
     * GET /api/time-entries/{id} → {time_entry}
     */
    public function view(int $id): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::STAFF_TIME_VIEW);
        $entry = $this->visibleEntry($id, true);
        $names = $this->namesOf([(int)$entry->user_id]);

        $this->set('time_entry', TimeEntriesTable::present(
            $entry,
            $names[$entry->user_id] ?? null,
            DateTime::now(),
            Timekeeping::statusesOf([$entry])[(int)$entry->id],
        ));
        $this->viewBuilder()->setOption('serialize', ['time_entry']);
    }

    /**
     * GET /api/time-entries/{id}/history → {history}
     *
     * An entry's events, newest first, with who did each, their role, why and
     * the request id. Same visibility as the entry. A person sees who changed
     * their own entry and why.
     */
    public function history(int $id): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::STAFF_TIME_VIEW);
        $entry = $this->visibleEntry($id, false);

        $rows = $this->fetchTable('TimeEntryEvents')->find()
            ->where(['time_entry_id' => $entry->id, 'property_id' => $entry->property_id])
            ->orderBy(['occurred_at' => 'DESC', 'id' => 'DESC'])
            ->all()->toList();
        $names = $this->namesOf(array_values(array_filter(array_map(fn($r) => $r->actor_id, $rows))));
        $roleNames = StaffHierarchy::namesOf(array_map(fn($r) => $r->actor_role, $rows));

        $this->set('history', array_map(fn($r) => [
            'id' => (int)$r->id,
            'event' => $r->event_type,
            'at' => TimeEntriesTable::iso($r->occurred_at),
            'actor_id' => $r->actor_id !== null ? (int)$r->actor_id : null,
            'actor' => $r->actor_id !== null ? ($names[$r->actor_id] ?? null) : null,
            'actor_role' => $r->actor_role,
            'actor_role_name' => $roleNames[$r->actor_role] ?? null,
            'reason' => $r->reason,
            'changes' => $r->changes,
            'request_id' => $r->correlation_id,
        ], $rows));
        $this->viewBuilder()->setOption('serialize', ['history']);
    }

    /**
     * The entry, if it is this property's (404 otherwise) and the caller may
     * see it: their own, or anyone's with `view_all` (403 otherwise).
     */
    private function visibleEntry(int $id, bool $withBreaks): EntityInterface
    {
        $query = $this->fetchTable('TimeEntries')->find()->where([
            'TimeEntries.id' => $id,
            'TimeEntries.property_id' => $this->requiredPropertyId(),
        ]);
        if ($withBreaks) {
            $query->contain(['Breaks']);
        }
        $entry = $query->first();
        if ($entry === null) {
            throw new NotFoundException('Time entry not found.');
        }
        if ((int)$entry->user_id !== (int)$this->currentUser->id && !$this->can(Permissions::STAFF_TIME_VIEW_ALL)) {
            throw new ForbiddenException('You can only see your own time.');
        }

        return $entry;
    }

    /**
     * 404 unless the person has (or had) a membership at this property: another
     * property's people are never hinted at.
     */
    private function requireMember(int $userId, int $propertyId): void
    {
        $member = $this->fetchTable('PropertyMemberships')->find()
            ->where(['user_id' => $userId, 'property_id' => $propertyId])->first();
        if ($member === null) {
            throw new NotFoundException('Person not found.');
        }
    }

    /**
     * A `Y-m-d` day from the query (400 when it isn't a real date), or null.
     */
    private function dayParam(string $name): ?string
    {
        $value = $this->request->getQuery($name);
        if ($value === null || $value === '') {
            return null;
        }
        $value = (string)$value;
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new BadRequestException("$name must be a date like 2026-12-31.");
        }

        return $value;
    }

    /**
     * @param list<int> $ids User ids.
     * @return array<int, string>
     */
    private function namesOf(array $ids): array
    {
        $ids = array_values(array_unique($ids));

        return $ids === [] ? [] : $this->fetchTable('Users')->find()->select(['id', 'name'])
            ->where(['id IN' => $ids])->all()->combine('id', 'name')->toArray();
    }

    /**
     * The property this request acts in; 400 without one.
     */
    private function requiredPropertyId(): int
    {
        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }

        return $propertyId;
    }
}
