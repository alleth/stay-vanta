<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Model\BusinessTime;
use App\Model\Table\TimeEntriesTable;
use App\Model\Table\TimeEntryEventsTable;
use App\Time\Timekeeping;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\I18n\DateTime;

/**
 * Clock in and out, and breaks (Time keeping T1, slice 2; contract:
 * specs/timekeeping-t1-contract.md). Staff own it; each person clocks only
 * themself, and **every time comes from the server**: a body that carries
 * one is refused (422) and nothing is recorded (2a). Each action takes a lock
 * on the person's `users` row first, then reads the entry (the one lock order
 * every time-keeping write uses), changes it and records its event in the
 * same transaction. One open entry per person across all properties.
 */
class TimeController extends AppController
{
    /** Body fields that would set a time; clocking takes none. */
    private const TIME_FIELDS = [
        'clocked_in_at', 'clocked_out_at', 'started_at', 'ended_at', 'business_date', 'time', 'at', 'occurred_at',
    ];

    /**
     * GET /api/time/status (staff.time.view) → {status}
     *
     * Where the signed-in person stands now at this property: their open
     * entry (or null), whether they are on a break, the break settings and the
     * hotel's timezone name for showing times.
     */
    public function status(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::STAFF_TIME_VIEW);
        $propertyId = $this->requiredPropertyId();
        $me = (int)$this->currentUser->id;
        $now = DateTime::now();

        $entry = $this->fetchTable('TimeEntries')->find()
            ->contain(['Breaks'])
            ->where(['TimeEntries.user_id' => $me, 'TimeEntries.property_id' => $propertyId,
                'TimeEntries.status' => TimeEntriesTable::OPEN])
            ->first();
        $settings = $this->settings($propertyId);

        $this->set('status', [
            'entry' => $entry === null ? null : TimeEntriesTable::present(
                $entry,
                $this->currentUser->name,
                $now,
                Timekeeping::statusesOf([$entry])[(int)$entry->id],
            ),
            'on_break' => $entry !== null && $this->openBreakOf($entry) !== null,
            'breaks_enabled' => $settings['breaks_enabled'],
            'breaks_paid' => $settings['breaks_paid'],
            'timezone' => BusinessTime::timezone(),
            'now' => TimeEntriesTable::iso($now),
        ]);
        $this->viewBuilder()->setOption('serialize', ['status']);
    }

    /**
     * POST /api/time/clock-in (staff.time.clock) → 201 {entry}
     *
     * Starts the person's entry at the server's time, on the hotel day of that
     * moment (K6). Refused: already clocked in, here or at another property
     * (400); read-only subscription (403); any time in the body (422).
     */
    public function clockIn(): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::STAFF_TIME_CLOCK);
        if ($this->refuseTimeInBody()) {
            return;
        }
        $propertyId = $this->requiredPropertyId();
        $me = (int)$this->currentUser->id;
        $context = $this->eventContext();
        /** @var \App\Model\Table\TimeEntriesTable $entries */
        $entries = $this->fetchTable('TimeEntries');

        $id = $entries->getConnection()->transactional(function () use ($entries, $propertyId, $me, $context) {
            $this->lockPerson($me);
            // Anywhere: one person cannot work two places at once. The other
            // property is not named.
            $open = $entries->find()->select(['id'])
                ->where(['TimeEntries.user_id' => $me, 'TimeEntries.status' => TimeEntriesTable::OPEN])
                ->epilog('FOR UPDATE')->first();
            if ($open !== null) {
                throw new BadRequestException('You are already clocked in.');
            }
            $entry = $entries->newEmptyEntity();
            $entry->patch([
                'property_id' => $propertyId,
                'user_id' => $me,
                'business_date' => TimeEntriesTable::businessDateOf($context->now),
                'clocked_in_at' => $context->now,
                'status' => TimeEntriesTable::OPEN,
                'origin' => TimeEntriesTable::ORIGIN_CLOCK,
                'version' => 1,
            ], ['guard' => false]);
            $entries->saveOrFail($entry, ['atomic' => false]);
            $this->record(TimeEntryEventsTable::CLOCKED_IN, $entry, [
                'clocked_in_at' => [null, TimeEntriesTable::iso($context->now)],
            ]);

            return (int)$entry->id;
        });

        $this->response = $this->response->withStatus(201);
        $this->respondWithEntry($id);
    }

    /**
     * POST /api/time/clock-out (staff.time.clock, wind-down allowed) → {entry}
     *
     * Closes the person's open entry here at the server's time. Allowed until
     * the entry has been open 24 hours (after that only a Manager can close it,
     * K5). Refused while on a break ("End your break first"), except when the
     * subscription is read-only, where the break ends with the same time (the
     * start of a break is not allowed there, so it must not strand the person).
     */
    public function clockOut(): void
    {
        $this->request->allowMethod('post');
        $this->authorizeWindDown(Permissions::STAFF_TIME_CLOCK);
        if ($this->refuseTimeInBody()) {
            return;
        }
        $propertyId = $this->requiredPropertyId();
        $me = (int)$this->currentUser->id;
        $context = $this->eventContext();
        $readOnly = $this->access()->subscription?->isReadOnly() === true;
        /** @var \App\Model\Table\TimeEntriesTable $entries */
        $entries = $this->fetchTable('TimeEntries');

        $id = $entries->getConnection()->transactional(
            function () use ($entries, $propertyId, $me, $context, $readOnly) {
                $this->lockPerson($me);
                $entry = $this->lockedOpenEntry($me, $propertyId);
                $in = TimeEntriesTable::moment($entry->get('clocked_in_at'));
                if (TimeEntriesTable::minutesBetween($in, $context->now) > TimeEntriesTable::SELF_CLOSE_MINUTES) {
                    throw new BadRequestException(
                        'This entry has been open over 24 hours. Ask a Manager to close it.',
                    );
                }
                $break = $this->lockedOpenBreak((int)$entry->id);
                if ($break !== null) {
                    if (!$readOnly) {
                        throw new BadRequestException('End your break first.');
                    }
                    $this->endBreak($entry, $break, ['closed_by_clock_out' => true]);
                }
                // The server's time, never before the start (a clock moved back).
                $out = $context->now < $in ? $in : $context->now;
                $entry->patch([
                    'clocked_out_at' => $out,
                    'status' => TimeEntriesTable::CLOSED,
                    'version' => (int)$entry->get('version') + 1,
                ], ['guard' => false]);
                $entries->saveOrFail($entry, ['atomic' => false]);
                $this->record(TimeEntryEventsTable::CLOCKED_OUT, $entry, [
                    'clocked_out_at' => [null, TimeEntriesTable::iso($out)],
                ]);

                return (int)$entry->id;
            },
        );

        $this->respondWithEntry($id);
    }

    /**
     * POST /api/time/break-start (staff.time.clock) → {entry}
     *
     * Starts a break in the open entry, paid or unpaid as the property's
     * setting is now (kept on the break, K4). Refused: breaks off here, not
     * clocked in, already on a break.
     */
    public function breakStart(): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::STAFF_TIME_CLOCK);
        if ($this->refuseTimeInBody()) {
            return;
        }
        $propertyId = $this->requiredPropertyId();
        $me = (int)$this->currentUser->id;
        $context = $this->eventContext();
        /** @var \App\Model\Table\TimeEntriesTable $entries */
        $entries = $this->fetchTable('TimeEntries');

        $id = $entries->getConnection()->transactional(
            function () use ($entries, $propertyId, $me, $context) {
                $this->lockPerson($me);
                $settings = $this->settings($propertyId);
                if (!$settings['breaks_enabled']) {
                    throw new BadRequestException("Breaks aren't turned on at this property.");
                }
                $entry = $this->lockedOpenEntry($me, $propertyId);
                if ($this->lockedOpenBreak((int)$entry->id) !== null) {
                    throw new BadRequestException('You are already on a break.');
                }
                $breaks = $this->fetchTable('TimeBreaks');
                $break = $breaks->newEmptyEntity();
                $break->patch([
                    'property_id' => $propertyId,
                    'time_entry_id' => (int)$entry->id,
                    'started_at' => $context->now,
                    'paid' => $settings['breaks_paid'],
                ], ['guard' => false]);
                $breaks->saveOrFail($break, ['atomic' => false]);
                $this->record(TimeEntryEventsTable::BREAK_STARTED, $entry, [
                    'break_id' => (int)$break->id,
                    'paid' => $settings['breaks_paid'],
                    'started_at' => [null, TimeEntriesTable::iso($context->now)],
                ]);

                return (int)$entry->id;
            },
        );

        $this->respondWithEntry($id);
    }

    /**
     * POST /api/time/break-end (staff.time.clock, wind-down allowed) → {entry}
     *
     * Ends the open break at the server's time. Refused: not clocked in, not
     * on a break.
     */
    public function breakEnd(): void
    {
        $this->request->allowMethod('post');
        $this->authorizeWindDown(Permissions::STAFF_TIME_CLOCK);
        if ($this->refuseTimeInBody()) {
            return;
        }
        $propertyId = $this->requiredPropertyId();
        $me = (int)$this->currentUser->id;
        /** @var \App\Model\Table\TimeEntriesTable $entries */
        $entries = $this->fetchTable('TimeEntries');

        $id = $entries->getConnection()->transactional(function () use ($entries, $propertyId, $me) {
            $this->lockPerson($me);
            $entry = $this->lockedOpenEntry($me, $propertyId);
            $break = $this->lockedOpenBreak((int)$entry->id);
            if ($break === null) {
                throw new BadRequestException('You are not on a break.');
            }
            $this->endBreak($entry, $break);

            return (int)$entry->id;
        });

        $this->respondWithEntry($id);
    }

    /**
     * Ends `$break` at the request's moment and records `break_ended`.
     *
     * @param \Cake\Datasource\EntityInterface $entry The entry, locked.
     * @param \Cake\Datasource\EntityInterface $break Its open break, locked.
     * @param array<string, mixed> $extra More facts for the event's changes.
     */
    private function endBreak(EntityInterface $entry, EntityInterface $break, array $extra = []): void
    {
        $now = $this->eventContext()->now;
        $started = TimeEntriesTable::moment($break->get('started_at'));
        $ended = $now < $started ? $started : $now;
        $break->set('ended_at', $ended);
        $this->fetchTable('TimeBreaks')->saveOrFail($break, ['atomic' => false]);
        $this->record(TimeEntryEventsTable::BREAK_ENDED, $entry, [
            'break_id' => (int)$break->id,
            'ended_at' => [null, TimeEntriesTable::iso($ended)],
        ] + $extra);
    }

    /**
     * Take the lock every time-keeping write takes first: the person's own
     * `users` row (lock order, contract 2a).
     */
    private function lockPerson(int $userId): void
    {
        $this->fetchTable('Users')->find()->select(['Users.id'])
            ->where(['Users.id' => $userId])->epilog('FOR UPDATE')->firstOrFail();
    }

    /**
     * The person's open entry at this property, locked; 400 when there is none.
     */
    private function lockedOpenEntry(int $userId, int $propertyId): EntityInterface
    {
        $entry = $this->fetchTable('TimeEntries')->find()
            ->where(['TimeEntries.user_id' => $userId, 'TimeEntries.property_id' => $propertyId,
                'TimeEntries.status' => TimeEntriesTable::OPEN])
            ->epilog('FOR UPDATE')->first();
        if ($entry === null) {
            throw new BadRequestException('You are not clocked in.');
        }

        return $entry;
    }

    /**
     * The entry's open, unvoided break, locked, or null.
     */
    private function lockedOpenBreak(int $entryId): ?EntityInterface
    {
        return $this->fetchTable('TimeBreaks')->find()
            ->where(['TimeBreaks.time_entry_id' => $entryId, 'TimeBreaks.ended_at IS' => null,
                'TimeBreaks.voided_at IS' => null])
            ->epilog('FOR UPDATE')->first();
    }

    /**
     * The open, unvoided break of an entry loaded with its breaks, if any.
     */
    private function openBreakOf(EntityInterface $entry): ?EntityInterface
    {
        foreach ((array)$entry->get('breaks') as $break) {
            if ($break->get('ended_at') === null && $break->get('voided_at') === null) {
                return $break;
            }
        }

        return null;
    }

    /**
     * The property's break settings; breaks are off until a Manager saves some.
     *
     * @return array{breaks_enabled: bool, breaks_paid: bool}
     */
    private function settings(int $propertyId): array
    {
        $row = $this->fetchTable('TimeSettings')->find()->where(['property_id' => $propertyId])->first();

        return [
            'breaks_enabled' => (bool)($row?->get('breaks_enabled') ?? false),
            'breaks_paid' => (bool)($row?->get('breaks_paid') ?? false),
        ];
    }

    /**
     * Record one event for `$entry` by the signed-in person. Needs the
     * transaction of the change it describes.
     *
     * @param string $type A TimeEntryEventsTable type.
     * @param \Cake\Datasource\EntityInterface $entry The entry.
     * @param array<string, mixed> $changes What changed (before/after, break id).
     */
    private function record(string $type, EntityInterface $entry, array $changes): void
    {
        /** @var \App\Model\Table\TimeEntryEventsTable $events */
        $events = $this->fetchTable('TimeEntryEvents');
        $events->record($this->eventContext(), $type, $entry, [
            'columns' => ['staff_id' => (int)$entry->get('user_id')],
            'changes' => $changes,
            'snapshot' => ['user_name' => $this->currentUser->name],
        ]);
    }

    /**
     * Refuse (422, records nothing) a body that carries a time: the server
     * takes every clocking time itself (contract 2a).
     */
    private function refuseTimeInBody(): bool
    {
        $errors = [];
        $data = (array)$this->request->getData();
        foreach (self::TIME_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $errors[$field] = ["The time is taken from the server; don't send {$field}."];
            }
        }
        if ($errors === []) {
            return false;
        }
        $this->response = $this->response->withStatus(422);
        $this->set('errors', $errors);
        $this->viewBuilder()->setOption('serialize', ['errors']);

        return true;
    }

    /**
     * Answer {entry} for the entry as it stands now.
     */
    private function respondWithEntry(int $id): void
    {
        $entry = $this->fetchTable('TimeEntries')->find()->contain(['Breaks'])
            ->where(['TimeEntries.id' => $id])->firstOrFail();
        $this->set('entry', TimeEntriesTable::present(
            $entry,
            $this->currentUser->name,
            DateTime::now(),
            Timekeeping::statusesOf([$entry])[(int)$entry->id],
        ));
        $this->viewBuilder()->setOption('serialize', ['entry']);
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
