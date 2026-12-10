<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Auth\StaffHierarchy;
use App\Model\BusinessTime;
use App\Model\Table\GuestEventsTable;
use App\Model\Table\ReservationsTable;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Response;

/**
 * Guests — registry plus the local/foreign monitoring counts.
 */
class GuestsController extends AppController
{
    /**
     * GET /api/guests[?guest_type=local|foreign][?page=&limit=]
     * POST /api/guests/search {q} (same filters as query params)
     *
     * Paginated (the registry only grows). `total`/`page`/`limit` are always
     * returned, but `limit` only enforces the 5-100 window a caller opts into
     * by passing it explicitly — callers that don't (the Food & Orders
     * charge-to-room picker, the Front Desk booking combobox, both of which
     * want a wide unpaginated list to search over client-side) get the same
     * wide window the endpoint always returned before pagination existed.
     */
    public function index(): void
    {
        $this->authorize(Permissions::GUESTS_GUEST_VIEW);
        // Search text travels in the body (G5, P6), so a guest's name never
        // sits in a URL or the access log (G8 removed GET ?q=).
        if (trim((string)$this->request->getQuery('q')) !== '') {
            throw new BadRequestException('Send search text in the body: POST /api/guests/search.');
        }
        $guests = $this->fetchTable('Guests');
        // A merged guest leaves every working list (A7, M8); opening one by id still works.
        $query = $this->scopeToProperty(
            $guests->find()->where(['Guests.merged_into_id IS' => null])->orderBy(['Guests.created' => 'DESC']),
        );

        $type = $this->request->getQuery('guest_type');
        if ($type !== null) {
            $query->where(['Guests.guest_type' => $type]);
        }

        $search = trim((string)$this->request->getData('q'));
        if ($search !== '') {
            $query->where(['Guests.full_name LIKE' => '%' . $search . '%']);
        }

        $total = $query->count();
        $requestedLimit = $this->request->getQuery('limit');
        $limit = $requestedLimit !== null ? min(100, max(5, (int)$requestedLimit)) : 500;
        $page = max(1, (int)($this->request->getQuery('page') ?? 1));
        $query->limit($limit)->offset(($page - 1) * $limit);

        $this->set([
            'guests' => $query->all(),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ]);
        $this->viewBuilder()->setOption('serialize', ['guests', 'total', 'page', 'limit']);
    }

    /**
     * GET /api/guests/export?from=YYYY-MM-DD&to=YYYY-MM-DD → CSV
     *
     * Guests registered in the range (step 10c, Manager), with their stays.
     * Contact details are included; government ID numbers never are (X3;
     * guests carry none, and the Senior/PWD ID numbers on discounts stay out).
     * Recorded as `data_exported`.
     */
    public function export(): Response
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::GUESTS_GUEST_EXPORT, 'Only Managers can export guests.');
        $range = $this->exportRange();
        $guests = $this->scopeToProperty($this->fetchTable('Guests')->find())
            ->select(['id', 'full_name', 'guest_type', 'nationality', 'contact_number', 'email', 'created'])
            ->where([
                'Guests.merged_into_id IS' => null,
                'Guests.created >=' => BusinessTime::startOf($range[0]),
                'Guests.created <' => BusinessTime::endOf($range[1]),
            ])
            ->orderBy(['Guests.created' => 'ASC', 'Guests.id' => 'ASC'])
            ->limit(self::EXPORT_MAX_ROWS + 1)
            ->all()->toList();

        // Stays per guest (cancellations and no-shows aren't stays): one grouped query,
        // selecting only the group column and aggregates (ONLY_FULL_GROUP_BY).
        // The survivor carries the stays of the guests merged into it (A7, M2/M8).
        $ids = array_map(fn($g) => (int)$g->id, $guests);
        $mergedInto = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $merged = $this->fetchTable('Guests')->find()->select(['id', 'merged_into_id'])
                ->where(['merged_into_id IN' => $chunk])->disableHydration()->all();
            foreach ($merged as $row) {
                $mergedInto[(int)$row['id']] = (int)$row['merged_into_id'];
            }
        }
        $stays = [];
        foreach (array_chunk([...$ids, ...array_keys($mergedInto)], 1000) as $chunk) {
            $query = $this->fetchTable('Reservations')->find();
            $found = $query
                ->select([
                    'guest_id',
                    'stays' => $query->func()->count('*'),
                    'first' => $query->func()->min('check_in')->setReturnType('string'),
                    'last' => $query->func()->max('check_in')->setReturnType('string'),
                ])
                ->where(['guest_id IN' => $chunk, 'status NOT IN' => ReservationsTable::NEVER_STAYED])
                ->groupBy(['guest_id'])
                ->disableHydration()
                ->all();
            foreach ($found as $row) {
                $owner = $mergedInto[(int)$row['guest_id']] ?? (int)$row['guest_id'];
                $first = substr((string)$row['first'], 0, 10);
                $last = substr((string)$row['last'], 0, 10);
                $have = $stays[$owner] ?? null;
                $stays[$owner] = $have === null
                    ? ['stays' => (int)$row['stays'], 'first' => $first, 'last' => $last]
                    : [
                        'stays' => (int)$have['stays'] + (int)$row['stays'],
                        'first' => strcmp($have['first'], $first) <= 0 ? $have['first'] : $first,
                        'last' => strcmp($have['last'], $last) >= 0 ? $have['last'] : $last,
                    ];
            }
        }

        $cells = array_map(function ($g) use ($stays): array {
            $s = $stays[(int)$g->id] ?? null;

            return [
                $g->full_name,
                $g->guest_type,
                $g->nationality,
                $g->contact_number,
                $g->email,
                $g->created?->setTimezone(BusinessTime::timezone())->format('Y-m-d'),
                (int)($s['stays'] ?? 0),
                $s !== null ? substr((string)$s['first'], 0, 10) : null,
                $s !== null ? substr((string)$s['last'], 0, 10) : null,
            ];
        }, $guests);

        return $this->respondWithCsv('guests', $range, [
            'Name', 'Type', 'Nationality', 'Phone', 'Email', 'Registered', 'Stays', 'First stay', 'Last stay',
        ], $cells);
    }

    /**
     * GET /api/guests/stats — counts for the guests dashboard.
     * { total, local, foreign, in_house }
     *
     * total/local/foreign are *today's* registrations (they reset to 0 each
     * day for a fresh-start view); in_house is whoever is checked in right now.
     */
    public function stats(): void
    {
        $this->authorize(Permissions::GUESTS_GUEST_VIEW);
        $guests = $this->fetchTable('Guests');
        // The hotel's midnight, not UTC's (see BusinessTime).
        $startOfToday = BusinessTime::startOf(BusinessTime::todayString());
        $base = fn() => $this->scopeToProperty($guests->find())
            ->where(['Guests.created >=' => $startOfToday, 'Guests.merged_into_id IS' => null]);

        $total = $base()->count();
        $local = $base()->where(['Guests.guest_type' => 'local'])->count();
        $foreign = $base()->where(['Guests.guest_type' => 'foreign'])->count();

        // Guests currently staying = distinct guests with a checked-in reservation.
        $reservations = $this->fetchTable('Reservations');
        $inHouse = $this->countDistinct(
            $this->scopeToProperty(
                $reservations->find()->where([
                    'Reservations.status' => 'checked_in',
                    'Reservations.guest_id IS NOT' => null,
                ]),
            ),
            'Reservations.guest_id',
        );

        $this->set('stats', compact('total', 'local', 'foreign', 'inHouse'));
        $this->viewBuilder()->setOption('serialize', ['stats']);
    }

    /**
     * POST /api/guests/match {full_name, email?, contact_number?}
     *
     * Returns existing guests that look like the same person (see
     * GuestsTable::findDuplicates). The Front Desk / Guests forms call this to
     * warn the receptionist before creating a possible duplicate. The details
     * travel in the body, never the URL (G5, P6; G8 removed the GET form).
     */
    public function match(): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::GUESTS_GUEST_VIEW);
        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }

        $guests = $this->fetchTable('Guests');
        $duplicates = $guests->findDuplicates(
            $propertyId,
            (string)$this->request->getData('full_name'),
            $this->request->getData('email'),
            $this->request->getData('contact_number'),
        );

        $this->set('duplicates', $duplicates);
        $this->viewBuilder()->setOption('serialize', ['duplicates']);
    }

    /**
     * GET /api/guests/{id} — guest with reservation history.
     */
    public function view(int $id): void
    {
        $this->authorize(Permissions::GUESTS_GUEST_VIEW);
        $guests = $this->fetchTable('Guests');
        $guest = $this->scopeToProperty($guests->find()->where(['Guests.id' => $id]))
            ->contain(['Reservations' => ['Rooms']])
            ->firstOrFail();

        // A7: the survivor's screen shows its family's stays; a merged guest says where it went.
        $mergedFrom = $guests->find()->select(['id', 'full_name'])->where(['Guests.merged_into_id' => $id])
            ->orderBy(['Guests.id' => 'ASC'])->disableHydration()->all()->toList();
        if ($mergedFrom !== []) {
            $others = $this->fetchTable('Reservations')->find()->contain(['Rooms'])
                ->where(['Reservations.guest_id IN' => array_column($mergedFrom, 'id')])
                ->orderBy(['Reservations.id' => 'ASC'])->all()->toList();
            $guest->set('reservations', [...($guest->get('reservations') ?? []), ...$others]);
        }
        $guest->set('merged_into', $guest->get('merged_into_id') !== null ? [
            'id' => (int)$guest->get('merged_into_id'),
            'name' => $guests->nameOf((int)$guest->get('merged_into_id')),
        ] : null);
        $guest->set('merged_from', array_map(
            fn($g) => ['id' => (int)$g['id'], 'name' => $g['full_name']],
            $mergedFrom,
        ));

        $this->set('guest', $guest);
        $this->viewBuilder()->setOption('serialize', ['guest']);
    }

    /**
     * POST /api/guests
     */
    public function add(): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::GUESTS_GUEST_MANAGE);

        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }

        $guests = $this->fetchTable('Guests');

        // De-dup guard: surface look-alike guests so they can reuse one
        // instead. Creating anyway (`force`) records which ones it overrode,
        // and needs a reason (G3, GU3).
        $duplicates = $guests->findDuplicates(
            $propertyId,
            (string)$this->request->getData('full_name'),
            $this->request->getData('email'),
            $this->request->getData('contact_number'),
        );
        if (!$this->request->getData('force')) {
            if ($duplicates) {
                $this->response = $this->response->withStatus(409);
                $this->set('duplicates', $duplicates);
                $this->viewBuilder()->setOption('serialize', ['duplicates']);

                return;
            }
        }

        $guest = $guests->newEntity([
            'property_id' => $propertyId,
            'full_name' => $this->request->getData('full_name'),
            'nationality' => $this->request->getData('nationality'),
            'address' => $this->request->getData('address'),
            'contact_number' => $this->request->getData('contact_number'),
            'email' => $this->request->getData('email'),
            'guest_type' => $this->request->getData('guest_type') ?? 'local',
        ]);

        $saved = $guests->getConnection()->transactional(function () use ($guests, $guest, $duplicates): bool {
            if (!$guests->save($guest, ['atomic' => false])) {
                return false;
            }
            $this->recordGuestRegistration($this->eventContext(), $guest, GuestEventsTable::VIA_GUESTS, $duplicates);

            return true;
        });
        if (!$saved) {
            $this->validationFailed($guest->getErrors());

            return;
        }

        $this->response = $this->response->withStatus(201);
        $this->set('guest', $guest);
        $this->viewBuilder()->setOption('serialize', ['guest']);
    }

    /**
     * PATCH/PUT /api/guests/{id} — change a guest's details (final review G3).
     *
     * Lock, then check, then change, then record: each changed field is
     * recorded with before and after. A new name is `renamed` and needs a
     * reason (GU2: past invoices show the guest's current name); the other
     * fields are `details_updated`. An edit that changes nothing is refused
     * (400) and records nothing.
     */
    public function edit(int $id): void
    {
        $this->request->allowMethod(['patch', 'put', 'post']);
        $this->authorize(Permissions::GUESTS_GUEST_MANAGE);
        $guests = $this->fetchTable('Guests');
        $this->scopeToProperty($guests->find()->where(['Guests.id' => $id]))->firstOrFail();

        $data = [];
        foreach (GuestEventsTable::FIELDS as $field) {
            if ($this->request->getData($field) !== null) {
                $data[$field] = $this->request->getData($field);
            }
        }

        $guest = $guests->getConnection()->transactional(function () use ($guests, $id, $data) {
            $guest = $guests->find()->where(['Guests.id' => $id])->epilog('FOR UPDATE')->firstOrFail();
            // A merged guest is read-only (A7, M11 f).
            $guests->assertActive((int)$guest->id);
            $before = GuestEventsTable::detailsOf($guest);
            $guests->patchEntity($guest, $data, ['accessibleFields' => ['property_id' => false]]);
            $changes = GuestEventsTable::diff($before, GuestEventsTable::detailsOf($guest));
            if ($changes === []) {
                throw new BadRequestException('Nothing to change: the guest already reads like this.');
            }
            if (!$guests->save($guest, ['atomic' => false])) {
                return $guest;
            }
            /** @var \App\Model\Table\GuestEventsTable $events */
            $events = $this->fetchTable('GuestEvents');
            if (isset($changes['full_name'])) {
                $events->record($this->eventContext(), GuestEventsTable::RENAMED, $guest, [
                    'changes' => ['full_name' => $changes['full_name']],
                ]);
                unset($changes['full_name']);
            }
            if ($changes !== []) {
                $events->record($this->eventContext(), GuestEventsTable::DETAILS_UPDATED, $guest, [
                    'changes' => $changes,
                ]);
            }

            return $guest;
        });
        if ($guest->getErrors()) {
            $this->validationFailed($guest->getErrors());

            return;
        }

        $this->set('guest', $guest);
        $this->viewBuilder()->setOption('serialize', ['guest']);
    }

    /**
     * GET /api/guests/{id}/history[?page=] → { events, page, has_more }
     *
     * A guest's history, newest first (final review G3, Managers only, GU1):
     * where they were registered from, each change with before and after,
     * who made it and why. Imported registrations have no actor (`recorded`
     * false). Front Desk Staff see current details only.
     */
    public function history(int $id): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::GUESTS_GUEST_VIEW_HISTORY, 'Only Managers can see who changed a guest.');
        $guest = $this->scopeToProperty($this->fetchTable('Guests')->find()->where(['Guests.id' => $id]))
            ->firstOrFail();

        $perPage = 25;
        $page = min(200, max(1, (int)($this->request->getQuery('page') ?? 1)));
        // The survivor's history includes the guests merged into it (A7, M2).
        $rows = $this->fetchTable('GuestEvents')->find()
            ->where(['guest_id IN' => $this->fetchTable('Guests')->familyIds((int)$guest->id)])
            ->orderBy(['occurred_at' => 'DESC', 'id' => 'DESC'])
            ->limit($perPage + 1)->offset(($page - 1) * $perPage)
            ->all()->toList();
        $hasMore = count($rows) > $perPage;
        $rows = array_slice($rows, 0, $perPage);
        $actorIds = array_values(array_unique(array_filter(array_map(fn($r) => $r->actor_id, $rows))));
        $names = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();

        // Role names from the roles themselves (3c-2): custom roles included.
        $roleNames = StaffHierarchy::namesOf(array_map(fn($r) => $r->actor_role, $rows));
        $events = array_map(fn($r) => [
            'id' => (int)$r->id,
            'guest_id' => (int)$r->guest_id,
            'at' => $r->occurred_at,
            'event' => $r->event_type,
            'actor' => $r->actor_id !== null ? ($names[$r->actor_id] ?? null) : null,
            'actor_role' => $r->actor_role,
            'actor_role_name' => $roleNames[$r->actor_role] ?? null,
            'recorded' => $r->source !== 'import',
            'reason' => $r->reason,
            'changes' => $r->changes,
            'snapshot' => $r->snapshot,
            // When the retention routine cleared contact values (G5), else null.
            'redacted_at' => $r->redacted_at,
        ], $rows);

        $this->set(['events' => $events, 'page' => $page, 'has_more' => $hasMore]);
        $this->viewBuilder()->setOption('serialize', ['events', 'page', 'has_more']);
    }

    /**
     * POST /api/guests/{id}/merge {into_id, fields?, reason} → {guest} (the survivor)
     *
     * Merge guest {id} into the survivor (A7). It moves no record: the retired
     * guest gets `merged_into_id`, empty fields on the survivor are filled
     * from it, and a conflicting field needs the Manager's choice in
     * `fields` ({field: "survivor"|"retired"}). Lock both guests in
     * ascending id, re-check, change, record (M5); a repeat is refused and
     * records nothing.
     */
    public function merge(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::GUESTS_GUEST_MERGE, 'Only a Manager can merge guests.');
        $intoId = $this->mergeTarget($id);
        $choices = $this->request->getData('fields');
        $choices = is_array($choices) ? $choices : [];
        $guests = $this->fetchTable('Guests');
        $propertyId = $this->requiredPropertyId();

        $survivor = $guests->getConnection()->transactional(
            function () use ($guests, $id, $intoId, $choices, $propertyId): EntityInterface {
                [$retired, $survivor] = $this->lockPair($propertyId, $id, $intoId);
                $this->assertMergeable($retired, $survivor);
                $plan = $this->mergePlan($survivor, $retired);

                $unresolved = [];
                $write = $plan['fill'];
                $kept = array_fill_keys(array_keys($plan['fill']), 'filled');
                foreach ($plan['conflicts'] as $field => $values) {
                    $choice = $choices[$field] ?? null;
                    if ($choice === 'retired') {
                        $write[$field] = $values['retired'];
                        $kept[$field] = 'retired';
                    } elseif ($choice === 'survivor') {
                        $kept[$field] = 'survivor';
                    } else {
                        $unresolved[] = $field;
                    }
                }
                if ($unresolved !== []) {
                    throw new BadRequestException(
                        'Choose which value to keep (survivor or retired) for: ' . implode(', ', $unresolved) . '.',
                    );
                }

                $before = GuestEventsTable::detailsOf($survivor);
                foreach ($write as $field => $value) {
                    $survivor->set($field, $value);
                }
                $written = GuestEventsTable::diff($before, GuestEventsTable::detailsOf($survivor));
                if ($written !== []) {
                    $guests->saveOrFail($survivor, ['atomic' => false]);
                }
                $retired->set('merged_into_id', (int)$survivor->id);
                $guests->saveOrFail($retired, ['atomic' => false]);

                /** @var \App\Model\Table\GuestEventsTable $events */
                $events = $this->fetchTable('GuestEvents');
                $context = $this->eventContext();
                $events->record($context, GuestEventsTable::MERGED_AWAY, $retired, [
                    'changes' => [
                        'into' => ['id' => (int)$survivor->id, 'name' => $survivor->get('full_name')],
                        'kept' => $kept,
                    ],
                ]);
                $events->record($context, GuestEventsTable::MERGE_RECEIVED, $survivor, [
                    'changes' => [
                        'from' => ['id' => (int)$retired->id, 'name' => $retired->get('full_name')],
                    ] + $written,
                ]);
                if (isset($written['full_name'])) {
                    // A name taken from the retired guest is a rename of the survivor (M3), with the merge's reason.
                    $events->record($context, GuestEventsTable::RENAMED, $survivor, [
                        'changes' => ['full_name' => $written['full_name']],
                    ]);
                }

                return $survivor;
            },
        );

        $this->respondWithGuest($survivor);
    }

    /**
     * POST /api/guests/{id}/merge-preview {into_id} → {preview}
     *
     * What the merge would fill and which fields conflict. No change, no event.
     */
    public function mergePreview(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::GUESTS_GUEST_MERGE, 'Only a Manager can merge guests.');
        $intoId = $this->mergeTarget($id);
        $guests = $this->fetchTable('Guests');
        $propertyId = $this->requiredPropertyId();
        $retired = $guests->find()->where(['Guests.id' => $id, 'Guests.property_id' => $propertyId])->firstOrFail();
        $survivor = $guests->find()
            ->where(['Guests.id' => $intoId, 'Guests.property_id' => $propertyId])->firstOrFail();
        $this->assertMergeable($retired, $survivor, false);
        $plan = $this->mergePlan($survivor, $retired);

        $this->set('preview', [
            'into' => ['id' => (int)$survivor->id, 'name' => $survivor->get('full_name')],
            'fill' => (object)$plan['fill'],
            'conflicts' => (object)$plan['conflicts'],
        ]);
        $this->viewBuilder()->setOption('serialize', ['preview']);
    }

    /**
     * POST /api/guests/{id}/unmerge {reason} → {guest}
     *
     * Undo a merge (A7, M7): clear the pointer and restore each survivor
     * field the merge wrote, but only where it still holds what the merge
     * wrote; the rest are left and named in the event.
     */
    public function unmerge(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::GUESTS_GUEST_UNMERGE, 'Only a Manager can undo a guest merge.');
        $guests = $this->fetchTable('Guests');
        $propertyId = $this->requiredPropertyId();
        $known = $guests->find()->where(['Guests.id' => $id, 'Guests.property_id' => $propertyId])->firstOrFail();
        if ($known->get('merged_into_id') === null) {
            throw new BadRequestException('This guest is not merged into another guest.');
        }
        $survivorId = (int)$known->get('merged_into_id');

        $retired = $guests->getConnection()->transactional(
            function () use ($guests, $id, $survivorId, $propertyId): EntityInterface {
                [$retired, $survivor] = $this->lockPair($propertyId, $id, $survivorId);
                if ((int)$retired->get('merged_into_id') !== $survivorId) {
                    throw new BadRequestException('This guest is not merged into another guest.');
                }

                $received = null;
                $rows = $this->fetchTable('GuestEvents')->find()
                    ->where(['guest_id' => $survivorId, 'event_type' => GuestEventsTable::MERGE_RECEIVED])
                    ->orderBy(['id' => 'DESC'])->all();
                foreach ($rows as $row) {
                    if ((int)($row->changes['from']['id'] ?? 0) === $id) {
                        $received = $row;
                        break;
                    }
                }

                $before = GuestEventsTable::detailsOf($survivor);
                $restored = [];
                $leftAsIs = [];
                foreach (GuestEventsTable::FIELDS as $field) {
                    $wrote = $received?->changes[$field] ?? null;
                    if (!is_array($wrote)) {
                        continue;
                    }
                    $current = $before[$field] ?? null;
                    // History cleared by the retention routine: the value can't be restored.
                    if ($received->redacted_at !== null && ($wrote['after'] ?? null) === null && $current !== null) {
                        $leftAsIs[] = $field;
                    } elseif ((string)$current === (string)($wrote['after'] ?? null)) {
                        $survivor->set($field, $wrote['before'] ?? null);
                        $restored[] = $field;
                    } else {
                        $leftAsIs[] = $field;
                    }
                }
                $changes = GuestEventsTable::diff($before, GuestEventsTable::detailsOf($survivor));
                if ($changes !== []) {
                    $guests->saveOrFail($survivor, ['atomic' => false]);
                }
                $retired->set('merged_into_id', null);
                $guests->saveOrFail($retired, ['atomic' => false]);

                /** @var \App\Model\Table\GuestEventsTable $events */
                $events = $this->fetchTable('GuestEvents');
                $context = $this->eventContext();
                $events->record($context, GuestEventsTable::UNMERGED, $retired, [
                    'changes' => [
                        'from' => ['id' => $survivorId, 'name' => $survivor->get('full_name')],
                        'restored' => $restored,
                        'left_as_is' => $leftAsIs,
                    ],
                ]);
                // What came back onto the survivor is its own change, so its history says so.
                if (isset($changes['full_name'])) {
                    $events->record($context, GuestEventsTable::RENAMED, $survivor, [
                        'changes' => ['full_name' => $changes['full_name']],
                    ]);
                    unset($changes['full_name']);
                }
                if ($changes !== []) {
                    $events->record($context, GuestEventsTable::DETAILS_UPDATED, $survivor, ['changes' => $changes]);
                }

                return $retired;
            },
        );

        $this->respondWithGuest($retired);
    }

    /**
     * POST /api/guests/duplicates → {pairs, capped}
     *
     * Existing look-alike pairs to merge (same name, and the same email or
     * phone, as at creation: GuestsTable::findDuplicates), up to 50. A body
     * request, never a URL (P6).
     */
    public function duplicates(): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::GUESTS_GUEST_MERGE, 'Only a Manager can merge guests.');
        $propertyId = $this->requiredPropertyId();
        $limit = 50;
        $rows = $this->fetchTable('Guests')->getConnection()->execute(
            'SELECT a.id AS a_id, a.full_name AS a_name, a.email AS a_email,'
            . ' a.contact_number AS a_phone, a.created AS a_created,'
            . ' b.id AS b_id, b.full_name AS b_name, b.email AS b_email,'
            . ' b.contact_number AS b_phone, b.created AS b_created'
            . ' FROM guests a JOIN guests b ON b.property_id = a.property_id'
            . ' AND b.id > a.id AND b.full_name = a.full_name'
            . " AND ((a.email <> '' AND b.email = a.email)"
            . " OR (a.contact_number <> '' AND b.contact_number = a.contact_number))"
            . ' WHERE a.property_id = ? AND a.merged_into_id IS NULL AND b.merged_into_id IS NULL'
            . ' ORDER BY a.id, b.id LIMIT ' . ($limit + 1),
            [$propertyId],
        )->fetchAll('assoc');
        $capped = count($rows) > $limit;
        $pairs = array_map(fn($r) => [
            'a' => ['id' => (int)$r['a_id'], 'full_name' => $r['a_name'], 'email' => $r['a_email'],
                'contact_number' => $r['a_phone'], 'created' => $r['a_created']],
            'b' => ['id' => (int)$r['b_id'], 'full_name' => $r['b_name'], 'email' => $r['b_email'],
                'contact_number' => $r['b_phone'], 'created' => $r['b_created']],
        ], array_slice($rows, 0, $limit));

        $this->set(['pairs' => $pairs, 'capped' => $capped]);
        $this->viewBuilder()->setOption('serialize', ['pairs', 'capped']);
    }

    /**
     * The survivor id of a merge request: an integer, and never the guest itself.
     */
    private function mergeTarget(int $id): int
    {
        $into = $this->request->getData('into_id');
        if (!is_numeric($into) || (int)$into <= 0) {
            throw new BadRequestException('Say which guest to merge into (into_id).');
        }
        if ((int)$into === $id) {
            throw new BadRequestException('A guest cannot be merged into themselves.');
        }

        return (int)$into;
    }

    /**
     * Lock two guests of the property, in ascending id so two merges cannot
     * deadlock; 404 when either is not this property's (M4, M5).
     *
     * @return array{0: \Cake\Datasource\EntityInterface, 1: \Cake\Datasource\EntityInterface} Retired, survivor.
     */
    private function lockPair(int $propertyId, int $retiredId, int $survivorId): array
    {
        $rows = $this->fetchTable('Guests')->find()
            ->where(['Guests.id IN' => [$retiredId, $survivorId], 'Guests.property_id' => $propertyId])
            ->orderBy(['Guests.id' => 'ASC'])->epilog('FOR UPDATE')->all()->indexBy('id')->toArray();
        if (!isset($rows[$retiredId], $rows[$survivorId])) {
            throw new NotFoundException('Guest not found.');
        }

        return [$rows[$retiredId], $rows[$survivorId]];
    }

    /**
     * The rules a merge must hold on the locked rows (M4): neither guest is
     * merged already, and the guest going away has no one merged into it.
     *
     * @param bool $lock Whether the check of merged-in guests locks (inside the merge's transaction).
     */
    private function assertMergeable(EntityInterface $retired, EntityInterface $survivor, bool $lock = true): void
    {
        $guests = $this->fetchTable('Guests');
        if ($retired->get('merged_into_id') !== null) {
            throw new BadRequestException(sprintf(
                'This guest was already merged into %s.',
                $guests->nameOf((int)$retired->get('merged_into_id')),
            ));
        }
        if ($survivor->get('merged_into_id') !== null) {
            throw new BadRequestException(sprintf(
                '%s was merged into %s: merge into that guest instead.',
                $survivor->get('full_name'),
                $guests->nameOf((int)$survivor->get('merged_into_id')),
            ));
        }
        $query = $guests->find()->select(['Guests.id'])->where(['Guests.merged_into_id' => $retired->get('id')]);
        if ($lock) {
            $query->epilog('FOR UPDATE');
        }
        if ($query->first() !== null) {
            throw new BadRequestException(
                'Other guests were merged into this guest. Unmerge those first, or merge the other way round.',
            );
        }
    }

    /**
     * Field by field: what the survivor gets filled in (empty there, set on the
     * retired guest) and what conflicts (both set and different), M3.
     *
     * @return array{fill: array<string, mixed>, conflicts: array<string, array{survivor: mixed, retired: mixed}>}
     */
    private function mergePlan(EntityInterface $survivor, EntityInterface $retired): array
    {
        $mine = GuestEventsTable::detailsOf($survivor);
        $theirs = GuestEventsTable::detailsOf($retired);
        $fill = [];
        $conflicts = [];
        foreach (GuestEventsTable::FIELDS as $field) {
            $a = $mine[$field] ?? null;
            $b = $theirs[$field] ?? null;
            if ($b === null || (string)$a === (string)$b) {
                continue;
            }
            if ($a === null) {
                $fill[$field] = $b;
            } else {
                $conflicts[$field] = ['survivor' => $a, 'retired' => $b];
            }
        }

        return ['fill' => $fill, 'conflicts' => $conflicts];
    }

    /**
     * The request's property, or 400.
     */
    private function requiredPropertyId(): int
    {
        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }

        return $propertyId;
    }

    /**
     * Answer `{guest}`.
     */
    private function respondWithGuest(EntityInterface $guest): void
    {
        $this->set('guest', $guest);
        $this->viewBuilder()->setOption('serialize', ['guest']);
    }

    /**
     * @param array<string, mixed> $errors Validation errors.
     * @return void
     */
    private function validationFailed(array $errors): void
    {
        $this->response = $this->response->withStatus(422);
        $this->set('errors', $errors);
        $this->viewBuilder()->setOption('serialize', ['errors']);
    }
}
