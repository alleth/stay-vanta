<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Event\ReasonRequiredException;
use App\Model\Table\TimeEntriesTable;
use App\Model\Table\TimeEntryEventsTable;
use App\Time\Timekeeping;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\DateTime;

/**
 * A Manager adds, corrects and voids time entries (Time keeping T1, slice 3;
 * contract: specs/timekeeping-t1-contract.md). Every change needs a reason
 * and is an event; nothing is edited away (a void keeps the entry, out of
 * totals); **never your own entry** (K1); a submitted or approved period is
 * frozen until it is reopened. Lock order: the person's `users` row, then the
 * entry, then the timesheet.
 */
class TimeCorrectionsController extends AppController
{
    /**
     * POST /api/time-entries {user_id, clocked_in_at, clocked_out_at, breaks?, reason}
     * (staff.time.correct, elevated) → 201 {time_entry}
     *
     * Adds a missed entry for someone at the property (origin `manager`).
     */
    public function add(): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::STAFF_TIME_CORRECT, 'Only a Manager can add time.');
        $propertyId = $this->requiredPropertyId();
        $data = (array)$this->request->getData();

        $errors = [];
        $userId = $data['user_id'] ?? null;
        if (!is_int($userId) && !(is_string($userId) && ctype_digit($userId))) {
            $errors['user_id'] = ['Choose the person.'];
        }
        $in = Timekeeping::parseMoment($data['clocked_in_at'] ?? null);
        $out = Timekeeping::parseMoment($data['clocked_out_at'] ?? null);
        foreach (['clocked_in_at' => $in, 'clocked_out_at' => $out] as $field => $value) {
            if ($value === null) {
                $errors[$field] = ['Send a time like 2026-12-09T08:00:00Z.'];
            }
        }
        $ops = $this->breakOps($data['breaks'] ?? [], $errors, false);
        if ($errors !== []) {
            $this->validationFailed($errors);

            return;
        }
        $userId = (int)$userId;
        if ($userId === (int)$this->currentUser->id) {
            throw new ForbiddenException("You can't add time for yourself.");
        }
        $this->requireMember($userId, $propertyId);
        $context = $this->eventContext();
        /** @var \App\Model\Table\TimeEntriesTable $entries */
        $entries = $this->fetchTable('TimeEntries');

        $id = $entries->getConnection()->transactional(
            function () use ($entries, $propertyId, $userId, $in, $out, $ops, $context) {
                Timekeeping::lockPerson($userId);
                $day = TimeEntriesTable::businessDateOf($in);
                $breaks = array_map(fn($op) => ['start' => $op['started_at'], 'end' => $op['ended_at']], $ops);
                $this->checkTimes($userId, $propertyId, $in, $out, $breaks, null, $context->now);

                $entry = $entries->newEmptyEntity();
                $entry->patch([
                    'property_id' => $propertyId,
                    'user_id' => $userId,
                    'business_date' => $day,
                    'clocked_in_at' => $in,
                    'clocked_out_at' => $out,
                    'status' => TimeEntriesTable::CLOSED,
                    'origin' => TimeEntriesTable::ORIGIN_MANAGER,
                    'version' => 1,
                ], ['guard' => false]);
                $entries->saveOrFail($entry, ['atomic' => false]);
                $paid = $this->breaksPaid($propertyId);
                $added = [];
                foreach ($ops as $op) {
                    $added[] = $this->saveBreak($entry, $op['started_at'], $op['ended_at'], $paid);
                }
                $this->record(TimeEntryEventsTable::ENTRY_ADDED_BY_MANAGER, $entry, [
                    'clocked_in_at' => [null, TimeEntriesTable::iso($in)],
                    'clocked_out_at' => [null, TimeEntriesTable::iso($out)],
                    'breaks' => $added,
                ]);

                return (int)$entry->id;
            },
        );

        $this->response = $this->response->withStatus(201);
        $this->respondWithEntry($id);
    }

    /**
     * PATCH /api/time-entries/{id} {clocked_in_at?, clocked_out_at?, breaks?, reason, version}
     * (staff.time.correct, elevated) → {time_entry}
     *
     * Changes an entry's times or breaks (`breaks` entries with an `id` change
     * it, without one add, `void: true` removes). Closing an open entry is the
     * same call (K5); a body of only `clocked_out_at` (plus `reason`, `version`)
     * on an open entry is the one change a read-only subscription still allows
     * (K7), and it ends an open break at the same moment. Never your own entry;
     * 409 on a stale version; 400 when nothing changes, the entry is voided,
     * its period is frozen, or the result is in the future, over 24 hours or
     * overlaps another entry.
     */
    public function edit(int $id): void
    {
        $this->request->allowMethod('patch');
        $data = (array)$this->request->getData();
        $onlyClose = isset($data['clocked_out_at'])
            && array_diff(array_keys($data), ['clocked_out_at', 'reason', 'version', 'property_id']) === [];
        if ($onlyClose) {
            $this->authorizeWindDown(Permissions::STAFF_TIME_CORRECT);
            if ($this->eventContext()->reason === null) {
                throw new ReasonRequiredException();
            }
        } else {
            $this->authorizeElevated(Permissions::STAFF_TIME_CORRECT, 'Only a Manager can change time.');
        }
        $propertyId = $this->requiredPropertyId();
        $existing = $this->entryOf($id, $propertyId);
        if ($onlyClose && $existing->status !== TimeEntriesTable::OPEN) {
            // Wind-down covers only closing a forgotten open entry.
            $this->authorize(Permissions::STAFF_TIME_CORRECT);
        }
        $this->refuseOwn($existing);

        $errors = [];
        $in = array_key_exists('clocked_in_at', $data) ? Timekeeping::parseMoment($data['clocked_in_at']) : null;
        $out = array_key_exists('clocked_out_at', $data) ? Timekeeping::parseMoment($data['clocked_out_at']) : null;
        foreach (['clocked_in_at' => $in, 'clocked_out_at' => $out] as $field => $value) {
            if (array_key_exists($field, $data) && $value === null) {
                $errors[$field] = ['Send a time like 2026-12-09T08:00:00Z.'];
            }
        }
        $ops = $this->breakOps($data['breaks'] ?? [], $errors, true);
        if ($errors !== []) {
            $this->validationFailed($errors);

            return;
        }
        $version = $data['version'] ?? null;
        $userId = (int)$existing->user_id;
        $context = $this->eventContext();
        /** @var \App\Model\Table\TimeEntriesTable $entries */
        $entries = $this->fetchTable('TimeEntries');

        $entries->getConnection()->transactional(
            function () use ($entries, $id, $propertyId, $userId, $in, $out, $ops, $version, $context): void {
                Timekeeping::lockPerson($userId);
                $entry = $entries->find()->contain(['Breaks'])
                    ->where(['TimeEntries.id' => $id, 'TimeEntries.property_id' => $propertyId])
                    ->epilog('FOR UPDATE')->firstOrFail();
                $this->refuseStale($entry, $version);
                if ($entry->status === TimeEntriesTable::VOIDED) {
                    throw new BadRequestException("A voided entry can't be changed.");
                }
                $oldDay = $entry->business_date->format('Y-m-d');
                if (Timekeeping::frozenBy($propertyId, $userId, $oldDay, true) !== null) {
                    throw new BadRequestException('That period is submitted: reopen it first.');
                }

                $oldIn = TimeEntriesTable::moment($entry->clocked_in_at);
                $oldOut = TimeEntriesTable::moment($entry->clocked_out_at);
                $newIn = $in ?? $oldIn;
                $newOut = $out ?? $oldOut;
                $closing = $entry->status === TimeEntriesTable::OPEN && $out !== null;
                $changes = [];
                if ($in !== null && $in != $oldIn) {
                    $changes['clocked_in_at'] = [TimeEntriesTable::iso($oldIn), TimeEntriesTable::iso($in)];
                }
                if ($out !== null && $out != $oldOut) {
                    $changes['clocked_out_at'] = [TimeEntriesTable::iso($oldOut), TimeEntriesTable::iso($out)];
                }

                // Breaks first, so the result can be checked as a whole.
                $paid = $this->breaksPaid($propertyId);
                $broken = [];
                $byId = [];
                foreach ($entry->breaks as $break) {
                    $byId[(int)$break->id] = $break;
                }
                foreach ($ops as $op) {
                    if ($op['id'] === null) {
                        $broken[] = ['added' => $this->saveBreak($entry, $op['started_at'], $op['ended_at'], $paid)];
                        continue;
                    }
                    $break = $byId[$op['id']] ?? null;
                    if ($break === null || $break->voided_at !== null) {
                        throw new BadRequestException('That break is not in this entry.');
                    }
                    $before = [
                        'started_at' => TimeEntriesTable::iso(TimeEntriesTable::moment($break->started_at)),
                        'ended_at' => TimeEntriesTable::iso(TimeEntriesTable::moment($break->ended_at)),
                    ];
                    if ($op['void']) {
                        $break->set('voided_at', $context->now);
                        $broken[] = ['id' => (int)$break->id, 'voided' => true, 'before' => $before];
                    } else {
                        $break->set('started_at', $op['started_at'] ?? $break->started_at);
                        $break->set('ended_at', $op['ended_at'] ?? $break->ended_at);
                        $broken[] = ['id' => (int)$break->id, 'before' => $before, 'after' => [
                            'started_at' => TimeEntriesTable::iso(TimeEntriesTable::moment($break->started_at)),
                            'ended_at' => TimeEntriesTable::iso(TimeEntriesTable::moment($break->ended_at)),
                        ]];
                    }
                    $this->fetchTable('TimeBreaks')->saveOrFail($break, ['atomic' => false]);
                }

                // A break still open when the entry closes ends with it (same moment).
                $autoEnded = null;
                if ($closing) {
                    foreach ($entry->breaks as $break) {
                        if ($break->ended_at === null && $break->voided_at === null) {
                            $break->set('ended_at', $newOut);
                            $this->fetchTable('TimeBreaks')->saveOrFail($break, ['atomic' => false]);
                            $autoEnded = $break;
                        }
                    }
                }
                if ($changes === [] && $broken === []) {
                    throw new BadRequestException('Nothing to change: it already reads like this.');
                }

                $live = $this->fetchTable('TimeBreaks')->find()
                    ->where(['time_entry_id' => $id, 'voided_at IS' => null])->all()->toList();
                $this->checkTimes(
                    $userId,
                    $propertyId,
                    $newIn,
                    $newOut,
                    array_map(fn($b) => [
                        'start' => TimeEntriesTable::moment($b->started_at),
                        'end' => TimeEntriesTable::moment($b->ended_at),
                    ], $live),
                    $id,
                    $context->now,
                );

                $entry->patch([
                    'clocked_in_at' => $newIn,
                    'clocked_out_at' => $newOut,
                    'business_date' => TimeEntriesTable::businessDateOf($newIn),
                    'status' => $newOut !== null ? TimeEntriesTable::CLOSED : TimeEntriesTable::OPEN,
                    'version' => (int)$entry->version + 1,
                ], ['guard' => false]);
                $entries->saveOrFail($entry, ['atomic' => false]);
                if ($broken !== []) {
                    $changes['breaks'] = $broken;
                }
                if ($closing) {
                    $changes['status'] = [TimeEntriesTable::OPEN, TimeEntriesTable::CLOSED];
                }
                if ($autoEnded !== null) {
                    $this->record(TimeEntryEventsTable::BREAK_ENDED, $entry, [
                        'break_id' => (int)$autoEnded->id,
                        'ended_at' => [null, TimeEntriesTable::iso($newOut)],
                        'closed_by_correction' => true,
                    ]);
                }
                $this->record(TimeEntryEventsTable::ENTRY_CORRECTED, $entry, $changes);
            },
        );

        $this->respondWithEntry($id);
    }

    /**
     * POST /api/time-entries/{id}/void {reason, version} (staff.time.correct, elevated) → {time_entry}
     *
     * The entry stays and is kept out of totals. Never your own; 409 on a
     * stale version; 400 when already voided or its period is frozen.
     */
    public function void(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::STAFF_TIME_CORRECT, 'Only a Manager can void time.');
        $propertyId = $this->requiredPropertyId();
        $existing = $this->entryOf($id, $propertyId);
        $this->refuseOwn($existing);
        $version = $this->request->getData('version');
        /** @var \App\Model\Table\TimeEntriesTable $entries */
        $entries = $this->fetchTable('TimeEntries');

        $entries->getConnection()->transactional(
            function () use ($entries, $id, $propertyId, $existing, $version): void {
                Timekeeping::lockPerson((int)$existing->user_id);
                $entry = $entries->find()->where(['TimeEntries.id' => $id, 'TimeEntries.property_id' => $propertyId])
                    ->epilog('FOR UPDATE')->firstOrFail();
                $this->refuseStale($entry, $version);
                if ($entry->status === TimeEntriesTable::VOIDED) {
                    throw new BadRequestException('This entry is already voided.');
                }
                $day = $entry->business_date->format('Y-m-d');
                if (Timekeeping::frozenBy($propertyId, (int)$entry->user_id, $day, true) !== null) {
                    throw new BadRequestException('That period is submitted: reopen it first.');
                }
                $before = (string)$entry->status;
                $entry->patch([
                    'status' => TimeEntriesTable::VOIDED,
                    'version' => (int)$entry->version + 1,
                ], ['guard' => false]);
                $entries->saveOrFail($entry, ['atomic' => false]);
                $this->record(TimeEntryEventsTable::ENTRY_VOIDED, $entry, [
                    'status' => [$before, TimeEntriesTable::VOIDED],
                ]);
            },
        );

        $this->respondWithEntry($id);
    }

    /**
     * The times (and breaks) an entry would have, checked as the rules say
     * (Q5, section 2a): in order, not in the future, at most 24 hours, the
     * person at this property that day, the period not frozen, no overlap, and
     * every break inside the entry and apart from the others. `$out` null is an
     * entry still open.
     *
     * @param list<array{start: \Cake\I18n\DateTime, end: \Cake\I18n\DateTime|null}> $breaks Its live breaks.
     */
    private function checkTimes(
        int $userId,
        int $propertyId,
        DateTime $in,
        ?DateTime $out,
        array $breaks,
        ?int $exceptId,
        DateTime $now,
    ): void {
        if ($in > $now || ($out !== null && $out > $now)) {
            throw new BadRequestException("Time can't be in the future.");
        }
        if ($out !== null) {
            if ($out <= $in) {
                throw new BadRequestException('The end must be after the start.');
            }
            if (TimeEntriesTable::minutesBetween($in, $out) > Timekeeping::MAX_ENTRY_MINUTES) {
                throw new BadRequestException('An entry can be at most 24 hours: split it into two.');
            }
        }
        $day = TimeEntriesTable::businessDateOf($in);
        if (!Timekeeping::memberOn($propertyId, $userId, $day)) {
            throw new BadRequestException("That person wasn't at this property on that day.");
        }
        if (Timekeeping::frozenBy($propertyId, $userId, $day, true) !== null) {
            throw new BadRequestException('That period is submitted: reopen it first.');
        }
        if (Timekeeping::overlaps($userId, $in, $out, $exceptId)) {
            throw new BadRequestException('That overlaps another entry of theirs.');
        }
        $end = $out ?? $now;
        usort($breaks, fn($a, $b) => $a['start'] <=> $b['start']);
        $previousEnd = null;
        foreach ($breaks as $break) {
            $breakEnd = $break['end'] ?? $end;
            if ($break['start'] < $in || $breakEnd > $end || $breakEnd < $break['start']) {
                throw new BadRequestException('Each break must sit inside the entry.');
            }
            if ($previousEnd !== null && $break['start'] < $previousEnd) {
                throw new BadRequestException("Breaks can't overlap each other.");
            }
            $previousEnd = $breakEnd;
        }
    }

    /**
     * Read the `breaks` of a request into operations; shape problems go to
     * `$errors` (422).
     *
     * @param mixed $input The `breaks` value.
     * @param array<string, list<string>> $errors Collects field messages.
     * @param bool $editing Whether `id` and `void` are allowed (a correction).
     * @return list<array{id: int|null, void: bool, started_at: \Cake\I18n\DateTime|null, ended_at: \Cake\I18n\DateTime|null}>
     */
    private function breakOps(mixed $input, array &$errors, bool $editing): array
    {
        if (!is_array($input)) {
            $errors['breaks'] = ['Send a list of breaks.'];

            return [];
        }
        $ops = [];
        foreach (array_values($input) as $i => $b) {
            $field = "breaks.$i";
            if (!is_array($b)) {
                $errors[$field] = ['Each break is {started_at, ended_at}.'];
                continue;
            }
            $id = $editing && isset($b['id']) ? (is_numeric($b['id']) ? (int)$b['id'] : -1) : null;
            $void = $editing && !empty($b['void']);
            $start = array_key_exists('started_at', $b) ? Timekeeping::parseMoment($b['started_at']) : null;
            $end = array_key_exists('ended_at', $b) ? Timekeeping::parseMoment($b['ended_at']) : null;
            if ($id === -1) {
                $errors[$field] = ['The break id is not valid.'];
            } elseif (
                (array_key_exists('started_at', $b) && $start === null)
                || (array_key_exists('ended_at', $b) && $end === null)
            ) {
                $errors[$field] = ['Send times like 2026-12-09T12:00:00Z.'];
            } elseif ($id === null && !$void && ($start === null || $end === null)) {
                $errors[$field] = ['A new break needs started_at and ended_at.'];
            }
            $ops[] = ['id' => $id, 'void' => $void, 'started_at' => $start, 'ended_at' => $end];
        }

        return $ops;
    }

    /**
     * Store a break on an entry and describe it for the event.
     *
     * @return array<string, mixed>
     */
    private function saveBreak(EntityInterface $entry, ?DateTime $start, ?DateTime $end, bool $paid): array
    {
        $breaks = $this->fetchTable('TimeBreaks');
        $break = $breaks->newEmptyEntity();
        $break->patch([
            'property_id' => $entry->get('property_id'),
            'time_entry_id' => (int)$entry->get('id'),
            'started_at' => $start,
            'ended_at' => $end,
            'paid' => $paid,
        ], ['guard' => false]);
        $breaks->saveOrFail($break, ['atomic' => false]);

        return [
            'id' => (int)$break->id,
            'started_at' => TimeEntriesTable::iso($start),
            'ended_at' => TimeEntriesTable::iso($end),
            'paid' => $paid,
        ];
    }

    /**
     * Whether breaks are paid at the property now (a new break keeps it).
     */
    private function breaksPaid(int $propertyId): bool
    {
        $row = $this->fetchTable('TimeSettings')->find()->where(['property_id' => $propertyId])->first();

        return (bool)($row?->get('breaks_paid') ?? false);
    }

    /**
     * The entry, if it is this property's (404 otherwise).
     */
    private function entryOf(int $id, int $propertyId): EntityInterface
    {
        $entry = $this->fetchTable('TimeEntries')->find()
            ->where(['TimeEntries.id' => $id, 'TimeEntries.property_id' => $propertyId])->first();
        if ($entry === null) {
            throw new NotFoundException('Time entry not found.');
        }

        return $entry;
    }

    /**
     * Never your own entry (K1), whatever the role.
     */
    private function refuseOwn(EntityInterface $entry): void
    {
        if ((int)$entry->get('user_id') === (int)$this->currentUser->id) {
            throw new ForbiddenException("You can't change your own time. Ask another Manager.");
        }
    }

    /**
     * 409 unless the request carries the entry's current version.
     */
    private function refuseStale(EntityInterface $entry, mixed $version): void
    {
        if (!is_numeric($version) || (int)$version !== (int)$entry->get('version')) {
            throw new ConflictException('This entry was changed meanwhile: reload it and try again.');
        }
    }

    /**
     * 404 unless the person has (or had) a membership at this property.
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
     * Record one event for `$entry` by the signed-in Manager, for the person
     * the entry is about. Needs the transaction of the change.
     *
     * @param array<string, mixed> $changes What changed (before/after).
     */
    private function record(string $type, EntityInterface $entry, array $changes): void
    {
        $name = $this->fetchTable('Users')->find()->select(['name'])
            ->where(['id' => $entry->get('user_id')])->first()?->get('name');
        /** @var \App\Model\Table\TimeEntryEventsTable $events */
        $events = $this->fetchTable('TimeEntryEvents');
        $events->record($this->eventContext(), $type, $entry, [
            'columns' => ['staff_id' => (int)$entry->get('user_id')],
            'changes' => $changes,
            'snapshot' => ['user_name' => $name],
        ]);
    }

    /**
     * Answer {time_entry} for the entry as it stands now.
     */
    private function respondWithEntry(int $id): void
    {
        $entry = $this->fetchTable('TimeEntries')->find()->contain(['Breaks'])
            ->where(['TimeEntries.id' => $id])->firstOrFail();
        $name = $this->fetchTable('Users')->find()->select(['name'])
            ->where(['id' => $entry->user_id])->first()?->get('name');
        $this->set('time_entry', TimeEntriesTable::present(
            $entry,
            $name,
            DateTime::now(),
            Timekeeping::statusesOf([$entry])[(int)$entry->id],
        ));
        $this->viewBuilder()->setOption('serialize', ['time_entry']);
    }

    /**
     * Answer 422 with what is wrong.
     *
     * @param array<string, mixed> $errors Field => messages.
     */
    private function validationFailed(array $errors): void
    {
        $this->response = $this->response->withStatus(422);
        $this->set('errors', $errors);
        $this->viewBuilder()->setOption('serialize', ['errors']);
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
