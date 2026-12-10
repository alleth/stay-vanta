<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Auth\StaffHierarchy;
use App\Event\EventContext;
use App\Event\ReasonRequiredException;
use App\Model\DuplicateRequestException;
use App\Model\Table\StockCountEventsTable as Events;
use App\Model\Table\StockCountsTable as Counts;
use App\Model\Table\TimeEntriesTable;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\DateTime;
use RuntimeException;
use Throwable;

/**
 * Stock counts (Inventory, contract specs/stock-counts-contract.md draft 4):
 * checking what is on the shelf against what the system says. A count never
 * writes a quantity (C1): approving it posts one stock movement per variance
 * through StockMovementsTable::record(). Every change locks the count row,
 * then the items it touches in ascending id (C10), and records a
 * `stock_count_events` row in the same transaction.
 *
 * Blind counting (C3) is a deterrent, not a control: while a count is open
 * the expected quantity and every difference are left out (not null: absent)
 * for anyone who cannot approve. The real control is C4: the person who
 * counted never approves, unless the audited switch is off.
 */
class StockCountsController extends AppController
{
    private const PAGE_SIZE = 50;
    private const MOVEMENT_REASON_MAX = 100;

    /**
     * GET /api/stock-counts[?status=&page=] (inventory.count.view) →
     * {counts, counts_by_status, total, page}. `differences` is left out for
     * anyone who cannot approve until the count is approved (C3).
     */
    public function index(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::INVENTORY_COUNT_VIEW);
        $propertyId = $this->requiredPropertyId();

        $query = $this->fetchTable('StockCounts')->find()->where(['StockCounts.property_id' => $propertyId]);
        $status = $this->request->getQuery('status');
        if ($status !== null && $status !== '' && $status !== 'all') {
            if (!in_array($status, Counts::STATUSES, true)) {
                throw new BadRequestException('status must be all, ' . implode(', ', Counts::STATUSES) . '.');
            }
            $query->where(['StockCounts.status' => $status]);
        }
        $page = (int)($this->request->getQuery('page') ?? 1);
        if ($page < 1 || $page > 1000) {
            throw new BadRequestException('page must be 1-1000.');
        }
        $total = (clone $query)->count();
        $rows = $query->orderBy(['StockCounts.id' => 'DESC'])
            ->limit(self::PAGE_SIZE)->offset(($page - 1) * self::PAGE_SIZE)->all()->toList();

        $ids = array_map(fn($c) => (int)$c->id, $rows);
        $lineStats = $this->lineStats($ids);
        $rejections = $this->latestRejections($rows);
        $selfApprovals = $this->selfApprovals($rows);
        $names = $this->namesOf($this->peopleOf($rows));
        $categories = $this->categoryNames($rows);
        $required = $this->fetchTable('StockCountSettings')->approvalRequired($propertyId);

        $list = [];
        foreach ($rows as $count) {
            $list[] = $this->shapeCount(
                $count,
                $lineStats[(int)$count->id] ?? ['total' => 0, 'counted' => 0, 'differences' => 0],
                $names,
                $categories,
                $required,
                $rejections[(int)$count->id] ?? null,
                $selfApprovals[(int)$count->id] ?? null,
            );
        }

        $byStatus = array_fill_keys(Counts::STATUSES, 0);
        $grouped = $this->fetchTable('StockCounts')->find()
            ->select(['status', 'n' => $this->fetchTable('StockCounts')->find()->func()->count('*')])
            ->where(['property_id' => $propertyId])->groupBy(['status'])->disableHydration()->all();
        foreach ($grouped as $row) {
            $byStatus[$row['status']] = (int)$row['n'];
        }

        $this->set('counts', $list);
        $this->set('counts_by_status', $byStatus);
        $this->set('total', $total);
        $this->set('page', $page);
        $this->viewBuilder()->setOption('serialize', ['counts', 'counts_by_status', 'total', 'page']);
    }

    /**
     * GET /api/stock-counts/{id} (inventory.count.view) → {count, lines}. All
     * lines come in one response. Expected, difference and the approver's
     * reasons are left out for anyone who cannot approve while the count is
     * not yet approved (C3).
     */
    public function view(int $id): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::INVENTORY_COUNT_VIEW);
        $this->countIn($this->requiredPropertyId(), $id);
        $this->respondWithCount($id);
    }

    /**
     * POST /api/stock-counts {scope_category_id?, note?} (inventory.count.start)
     * → 201 {count, lines}. Makes a line for every live item in scope: leaf
     * items only (C6). 409 when a count is already open or waiting (C5).
     */
    public function add(): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_COUNT_START);
        $propertyId = $this->requiredPropertyId();
        $data = (array)$this->request->getData();
        $scope = $data['scope_category_id'] ?? null;
        if ($scope !== null && $scope !== '' && !(is_int($scope) || (is_string($scope) && ctype_digit($scope)))) {
            throw new BadRequestException('scope_category_id must be a category id.');
        }
        $scope = $scope === null || $scope === '' ? null : (int)$scope;
        $note = $this->noteFrom($data, 'note');
        $context = $this->eventContext();
        $me = (int)$this->currentUser->id;

        /** @var \App\Model\Table\StockCountsTable $counts */
        $counts = $this->fetchTable('StockCounts');
        try {
            $count = $counts->getConnection()->transactional(
                function () use ($counts, $propertyId, $scope, $note, $context, $me): EntityInterface {
                    // The property is the lock: two people starting at once must not both pass the check.
                    $this->fetchTable('Properties')->find()->where(['Properties.id' => $propertyId])
                        ->epilog('FOR UPDATE')->firstOrFail();
                    $open = $counts->find()->select(['id', 'status', 'started_at'])
                        ->where(['property_id' => $propertyId, 'status IN' => Counts::IN_PROGRESS])->first();
                    if ($open !== null) {
                        throw new ConflictException(
                            'A stock count is already in progress (started '
                            . $open->started_at->format('Y-m-d') . '). Finish or void it first.',
                        );
                    }
                    $categoryIds = $scope === null ? null : $this->categoryScope($propertyId, $scope);
                    $items = $this->countableItems($propertyId, $categoryIds);
                    if ($items === []) {
                        throw new BadRequestException('There are no items to count in this scope.');
                    }
                    $now = new DateTime();
                    $count = $counts->newEmptyEntity();
                    $count->patch([
                        'property_id' => $propertyId,
                        'scope_category_id' => $scope,
                        'status' => Counts::OPEN,
                        'open_property_id' => $propertyId,
                        'started_by' => $me,
                        'started_at' => $now,
                        'note' => $note,
                        'version' => 1,
                    ], ['guard' => false]);
                    $counts->saveOrFail($count, ['atomic' => false]);

                    $insert = $this->fetchTable('StockCountLines')->insertQuery()
                        ->insert(['count_id', 'property_id', 'inventory_item_id', 'version']);
                    foreach ($items as $itemId) {
                        $insert->values([
                            'count_id' => (int)$count->id,
                            'property_id' => $propertyId,
                            'inventory_item_id' => $itemId,
                            'version' => 1,
                        ]);
                    }
                    $insert->execute();

                    /** @var \App\Model\Table\StockCountEventsTable $events */
                    $events = $this->fetchTable('StockCountEvents');
                    $events->record($context, Events::STARTED, $count, [
                        'changes' => ['lines' => count($items), 'scope_category_id' => $scope],
                    ]);

                    return $count;
                },
            );
        } catch (Throwable $e) {
            // Two starts at the same instant: the unique index refuses the second.
            if (DuplicateRequestException::isKeyClash($e)) {
                throw new ConflictException('A stock count is already in progress. Finish or void it first.');
            }
            throw $e;
        }

        $this->response = $this->response->withStatus(201);
        $this->respondWithCount((int)$count->id);
    }

    /**
     * PUT /api/stock-counts/{id}/lines/{itemId} {counted_quantity, note?, version}
     * (inventory.count.start) → {line, counted_lines, total_lines}. Enters or
     * changes a line while the count is open. The server reads the item's
     * quantity under its lock and keeps it as the expected quantity (C2).
     * There are no reason fields: reasons come only with the approval (C8).
     */
    public function line(int $id, int $itemId): void
    {
        $this->request->allowMethod('put');
        $this->authorize(Permissions::INVENTORY_COUNT_START);
        $propertyId = $this->requiredPropertyId();
        $data = (array)$this->request->getData();
        $quantity = $this->quantityFrom($data['counted_quantity'] ?? null);
        $note = array_key_exists('note', $data) ? $this->noteFrom($data, 'note') : false;
        $version = $data['version'] ?? null;
        if (!is_numeric($version)) {
            throw new BadRequestException('version is required: send the line\'s current version.');
        }
        $this->countIn($propertyId, $id);
        $context = $this->eventContext();
        $me = (int)$this->currentUser->id;

        /** @var \App\Model\Table\StockCountsTable $counts */
        $counts = $this->fetchTable('StockCounts');
        $counts->getConnection()->transactional(
            function () use ($counts, $propertyId, $id, $itemId, $quantity, $note, $version, $context, $me): void {
                $count = $this->lockCount($propertyId, $id);
                if ($count->get('status') !== Counts::OPEN) {
                    throw new BadRequestException('This count is not open for counting.');
                }
                $lines = $this->fetchTable('StockCountLines');
                $line = $lines->find()->where(['count_id' => $id, 'inventory_item_id' => $itemId])->first();
                if ($line === null) {
                    throw new NotFoundException('That item is not part of this count.');
                }
                if ((int)$version !== (int)$line->version) {
                    throw new ConflictException('This line was changed meanwhile: reload it and try again.');
                }
                $item = $this->fetchTable('InventoryItems')->find()
                    ->where(['InventoryItems.id' => $itemId, 'InventoryItems.property_id' => $propertyId])
                    ->epilog('FOR UPDATE')->first();
                if ($item === null || $item->deleted_at !== null) {
                    throw new BadRequestException('This item was deleted and can no longer be counted.');
                }
                // C9: a reusable's count is the shelf, never above what is owned.
                if ($item->tracking_type === 'reusable' && $quantity > (float)$item->total_quantity) {
                    throw new BadRequestException(
                        'The shelf count cannot be more than the ' . $this->plain((float)$item->total_quantity)
                        . ' owned.',
                    );
                }
                $before = $line->counted_quantity !== null ? (float)$line->counted_quantity : null;
                $expected = (float)$item->quantity;
                $line->patch([
                    'expected_quantity' => $expected,
                    'counted_quantity' => $quantity,
                    'counted_by' => $me,
                    'counted_at' => new DateTime(),
                    'version' => (int)$line->version + 1,
                ], ['guard' => false]);
                if ($note !== false) {
                    $line->set('note', $note, ['guard' => false]);
                }
                $lines->saveOrFail($line, ['atomic' => false]);
                /** @var \App\Model\Table\StockCountEventsTable $events */
                $events = $this->fetchTable('StockCountEvents');
                $events->record($context, Events::LINE_COUNTED, $count, [
                    'columns' => ['inventory_item_id' => $itemId],
                    'changes' => ['counted' => [$before, $quantity], 'expected' => $expected],
                ]);
            },
        );

        $count = $this->countIn($propertyId, $id);
        $row = $this->fetchTable('StockCountLines')->find()
            ->where(['count_id' => $id, 'inventory_item_id' => $itemId])->firstOrFail();
        $stats = $this->lineStats([$id])[$id] ?? ['total' => 0, 'counted' => 0, 'differences' => 0];
        $this->set('line', $this->shapeLines($count, [$row])[0]);
        $this->set('counted_lines', $stats['counted']);
        $this->set('total_lines', $stats['total']);
        $this->viewBuilder()->setOption('serialize', ['line', 'counted_lines', 'total_lines']);
    }

    /**
     * POST /api/stock-counts/{id}/submit {version} (inventory.count.submit) →
     * {count, lines}. Every line must be counted: an item that is not there is
     * counted as 0 on purpose, never skipped.
     */
    public function submit(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_COUNT_SUBMIT);
        $this->transition($id, function (EntityInterface $count) use ($id): array {
            if ($count->get('status') !== Counts::OPEN) {
                throw new BadRequestException('Only a count that is open can be submitted.');
            }
            $stats = $this->lineStats([$id])[$id] ?? ['total' => 0, 'counted' => 0];
            $missing = $stats['total'] - $stats['counted'];
            if ($missing > 0) {
                throw new BadRequestException(
                    $missing . ($missing === 1 ? ' item is' : ' items are')
                    . ' not counted yet. Count an item that is not there as 0.',
                );
            }
            $count->patch([
                'status' => Counts::SUBMITTED,
                'submitted_by' => (int)$this->currentUser->id,
                'submitted_at' => new DateTime(),
            ], ['guard' => false]);

            return [Events::SUBMITTED, ['status' => [Counts::OPEN, Counts::SUBMITTED], 'lines' => $stats['total']]];
        });
    }

    /**
     * POST /api/stock-counts/{id}/reject {reason, version}
     * (inventory.count.approve, with a reason) → {count, lines}. Sends a
     * submitted count back to be recounted; the lines keep their entries.
     */
    public function reject(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_COUNT_APPROVE);
        $this->requireReason();
        $this->transition($id, function (EntityInterface $count): array {
            if ($count->get('status') !== Counts::SUBMITTED) {
                throw new BadRequestException('Only a submitted count can be sent back.');
            }
            $count->patch([
                'status' => Counts::OPEN,
                'submitted_by' => null,
                'submitted_at' => null,
            ], ['guard' => false]);

            return [Events::REJECTED, ['status' => [Counts::SUBMITTED, Counts::OPEN]]];
        });
    }

    /**
     * POST /api/stock-counts/{id}/void {reason, version}
     * (inventory.count.approve, with a reason) → {count, lines}. A count that
     * no longer applies, before approval. It frees the property's one slot.
     */
    public function void(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_COUNT_APPROVE);
        $this->requireReason();
        $this->transition($id, function (EntityInterface $count): array {
            $from = (string)$count->get('status');
            if (!in_array($from, Counts::IN_PROGRESS, true)) {
                throw new BadRequestException('Only a count still in progress can be voided.');
            }
            $count->patch([
                'status' => Counts::VOID,
                'open_property_id' => null,
                'decided_by' => (int)$this->currentUser->id,
                'decided_at' => new DateTime(),
            ], ['guard' => false]);

            return [Events::VOIDED, ['status' => [$from, Counts::VOID]]];
        });
    }

    /**
     * POST /api/stock-counts/{id}/approve {version, reasons: [{item_id, category, text?}]}
     * (inventory.count.approve) → {count, lines}. Posts one stock movement per
     * variance (C1), each with its reason (C8), all in one transaction: every
     * variance is posted and the count is approved, or nothing is. 403 for
     * anyone who counted, started or submitted it (C4) unless the property's
     * switch is off; 400 naming the items that need a reason or would go
     * below zero (C12); 409 when stale or when a sale deadlocks with it (C10).
     */
    public function approve(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_COUNT_APPROVE);
        $propertyId = $this->requiredPropertyId();
        $version = $this->request->getData('version');
        if (!is_numeric($version)) {
            throw new BadRequestException('version is required: send the count\'s current version.');
        }
        $reasons = $this->reasonsFrom($this->request->getData('reasons'));
        $this->countIn($propertyId, $id);
        $context = $this->eventContext();
        $me = (int)$this->currentUser->id;
        $required = $this->fetchTable('StockCountSettings')->approvalRequired($propertyId);

        /** @var \App\Model\Table\StockCountsTable $counts */
        $counts = $this->fetchTable('StockCounts');
        try {
            $counts->getConnection()->transactional(
                function () use ($counts, $propertyId, $id, $version, $reasons, $context, $me, $required): void {
                    $count = $this->lockCount($propertyId, $id);
                    if ((int)$version !== (int)$count->get('version')) {
                        throw new ConflictException('This count was changed meanwhile: reload it and try again.');
                    }
                    if ($count->get('status') !== Counts::SUBMITTED) {
                        throw new BadRequestException('Only a submitted count can be approved.');
                    }
                    $selfApproved = $this->countedBy($count, $me);
                    if ($selfApproved && $required) {
                        throw new ForbiddenException(
                            'Another person has to approve this count: you counted, started or submitted it.',
                        );
                    }
                    $this->post($count, $reasons, $context, $selfApproved, $required, $me);
                },
            );
        } catch (Throwable $e) {
            if ($this->isDeadlock($e)) {
                // A sale and this approval wanted the same items in opposite order; nothing was posted.
                throw new ConflictException('Stock changed while approving. Try again.', null, $e);
            }
            throw $e;
        }
        $this->respondWithCount($id);
    }

    /**
     * GET /api/stock-counts/{id}/history (inventory.count.view_history) →
     * {history}: newest first, with who, when, why and the request id. The
     * expected quantity of a line is left out for anyone who cannot approve
     * while the count is not yet approved (C3).
     */
    public function history(int $id): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::INVENTORY_COUNT_VIEW_HISTORY);
        $propertyId = $this->requiredPropertyId();
        $count = $this->countIn($propertyId, $id);
        $blind = !$this->seesExpected($count);

        $rows = $this->fetchTable('StockCountEvents')->find()
            ->where(['property_id' => $propertyId, 'count_id' => $id])
            ->orderBy(['occurred_at' => 'DESC', 'id' => 'DESC'])->all()->toList();
        $names = $this->namesOf(array_values(array_unique(array_filter(array_map(fn($r) => $r->actor_id, $rows)))));
        $items = $this->itemNames(array_values(array_unique(array_filter(array_map(
            fn($r) => $r->inventory_item_id,
            $rows,
        )))));
        $roleNames = StaffHierarchy::namesOf(array_map(fn($r) => $r->actor_role, $rows));
        $this->set('history', array_map(function ($r) use ($names, $items, $roleNames, $blind): array {
            $changes = $r->changes;
            if ($blind && $r->event_type === Events::LINE_COUNTED && is_array($changes)) {
                unset($changes['expected']);
            }

            return [
                'id' => (int)$r->id,
                'event' => $r->event_type,
                'at' => TimeEntriesTable::iso($r->occurred_at),
                'actor_id' => $r->actor_id !== null ? (int)$r->actor_id : null,
                'actor' => $r->actor_id !== null ? ($names[$r->actor_id] ?? null) : null,
                'actor_role' => $r->actor_role,
                'actor_role_name' => $roleNames[$r->actor_role] ?? null,
                'item_id' => $r->inventory_item_id !== null ? (int)$r->inventory_item_id : null,
                'item' => $r->inventory_item_id !== null ? ($items[(int)$r->inventory_item_id] ?? null) : null,
                'reason' => $r->reason,
                'changes' => $changes,
                'request_id' => $r->correlation_id,
            ];
        }, $rows));
        $this->viewBuilder()->setOption('serialize', ['history']);
    }

    /**
     * Post the variances and approve the count. Runs inside the approve
     * transaction with the count row already locked (C10): the items with a
     * variance are locked in ascending id, then each movement goes through
     * record(), which re-locks the item it already holds.
     *
     * @param \Cake\Datasource\EntityInterface $count The locked, submitted count.
     * @param array<int, array{category: string, text: ?string}> $reasons By item id.
     * @param \App\Event\EventContext $context The request's context.
     */
    private function post(
        EntityInterface $count,
        array $reasons,
        EventContext $context,
        bool $selfApproved,
        bool $required,
        int $me,
    ): void {
        $lines = $this->fetchTable('StockCountLines');
        $all = $lines->find()->where(['count_id' => (int)$count->id])->orderBy(['inventory_item_id' => 'ASC'])
            ->all()->toList();
        $variance = [];
        foreach ($all as $line) {
            if ($line->counted_quantity === null || $line->expected_quantity === null) {
                throw new BadRequestException('Every line has to be counted first.');
            }
            if (abs((float)$line->counted_quantity - (float)$line->expected_quantity) >= 0.005) {
                $variance[(int)$line->inventory_item_id] = $line;
            }
        }

        // Lock only the items with a variance, lowest id first, so two approvals cannot deadlock.
        $items = $variance === [] ? [] : $this->fetchTable('InventoryItems')->find()
            ->where([
                'InventoryItems.id IN' => array_keys($variance),
                'InventoryItems.property_id' => $count->get('property_id'),
            ])
            ->orderBy(['InventoryItems.id' => 'ASC'])->epilog('FOR UPDATE')->all()->indexBy('id')->toArray();
        $skipped = [];
        $needing = [];
        foreach ($variance as $itemId => $line) {
            $item = $items[$itemId] ?? null;
            if ($item === null || $item->deleted_at !== null) {
                $skipped[] = $itemId;
                unset($variance[$itemId]);
                continue;
            }
            if (!isset($reasons[$itemId])) {
                $needing[] = $item->name;
            }
        }
        if ($needing !== []) {
            throw new BadRequestException('A reason is needed for: ' . implode(', ', $needing) . '.');
        }
        foreach (array_keys($reasons) as $itemId) {
            $known = false;
            foreach ($all as $line) {
                $known = $known || (int)$line->inventory_item_id === $itemId;
            }
            if (!$known) {
                throw new BadRequestException('Item ' . $itemId . ' is not part of this count.');
            }
            if (!isset($variance[$itemId]) && !in_array($itemId, $skipped, true)) {
                throw new BadRequestException('Item ' . $itemId . ' has no difference, so it takes no reason.');
            }
        }

        /** @var \App\Model\Table\StockMovementsTable $movements */
        $movements = $this->fetchTable('StockMovements');
        $posted = [];
        foreach ($variance as $itemId => $line) {
            $item = $items[$itemId];
            $delta = round((float)$line->counted_quantity - (float)$line->expected_quantity, 2);
            $reason = $reasons[$itemId];
            $label = 'Stock count: ' . $reason['category'] . ($reason['text'] !== null ? ': ' . $reason['text'] : '');
            try {
                $movement = $movements->record(
                    $context,
                    $item,
                    $delta > 0 ? 'in' : 'out',
                    abs($delta),
                    [
                        'reason' => mb_substr($label, 0, self::MOVEMENT_REASON_MAX),
                        'reference_type' => Counts::REFERENCE_TYPE,
                        'reference_id' => (int)$line->id,
                    ],
                );
            } catch (RuntimeException $e) {
                // Only record()'s own refusals are a count that no longer fits (C12);
                // a database error, a deadlock included, goes on as it is.
                if (get_class($e) !== RuntimeException::class) {
                    throw $e;
                }
                // C12: stock moved since the count so the difference no longer fits.
                throw new BadRequestException(
                    'Cannot approve: ' . $item->name . ' cannot take the difference now (' . $e->getMessage()
                    . '). Send the count back to be recounted.',
                );
            }
            $line->patch([
                'reason_category' => $reason['category'],
                'reason_text' => $reason['text'],
                'movement_id' => (int)$movement->id,
                'version' => (int)$line->version + 1,
            ], ['guard' => false]);
            $lines->saveOrFail($line, ['atomic' => false]);
            $posted[] = [
                'item_id' => $itemId,
                'item' => $item->name,
                'expected' => (float)$line->expected_quantity,
                'counted' => (float)$line->counted_quantity,
                'variance' => $delta,
                'category' => $reason['category'],
                'text' => $reason['text'],
                'movement_id' => (int)$movement->id,
            ];
        }

        $count->patch([
            'status' => Counts::APPROVED,
            'open_property_id' => null,
            'decided_by' => $me,
            'decided_at' => new DateTime(),
            'version' => (int)$count->get('version') + 1,
        ], ['guard' => false]);
        $this->fetchTable('StockCounts')->saveOrFail($count, ['atomic' => false]);
        /** @var \App\Model\Table\StockCountEventsTable $events */
        $events = $this->fetchTable('StockCountEvents');
        $events->record($context, Events::APPROVED, $count, [
            'changes' => [
                'status' => [Counts::SUBMITTED, Counts::APPROVED],
                'lines_total' => count($all),
                'variance_lines' => count($posted),
                'items' => $posted,
                'skipped_deleted_items' => $skipped,
                'approval_required' => $required,
                'self_approved' => $selfApproved,
            ],
        ]);
    }

    /**
     * Lock, check, change, record, in one transaction. `$apply` receives the
     * locked count, changes it and returns [event type, changes]; the version
     * is checked first (409), so a repeat is refused and records nothing.
     *
     * @param callable(\Cake\Datasource\EntityInterface): array{0: string, 1: array<string, mixed>} $apply
     */
    private function transition(int $id, callable $apply): void
    {
        $propertyId = $this->requiredPropertyId();
        $version = $this->request->getData('version');
        if (!is_numeric($version)) {
            throw new BadRequestException('version is required: send the count\'s current version.');
        }
        $this->countIn($propertyId, $id);
        $context = $this->eventContext();
        /** @var \App\Model\Table\StockCountsTable $counts */
        $counts = $this->fetchTable('StockCounts');
        $counts->getConnection()->transactional(
            function () use ($counts, $propertyId, $id, $version, $apply, $context): void {
                $count = $this->lockCount($propertyId, $id);
                if ((int)$version !== (int)$count->get('version')) {
                    throw new ConflictException('This count was changed meanwhile: reload it and try again.');
                }
                [$type, $changes] = $apply($count);
                $count->set('version', (int)$count->get('version') + 1, ['guard' => false]);
                $counts->saveOrFail($count, ['atomic' => false]);
                /** @var \App\Model\Table\StockCountEventsTable $events */
                $events = $this->fetchTable('StockCountEvents');
                $events->record($context, $type, $count, ['changes' => $changes]);
            },
        );
        $this->respondWithCount($id);
    }

    /**
     * The count row, locked, of this property; 404 otherwise.
     */
    private function lockCount(int $propertyId, int $id): EntityInterface
    {
        $count = $this->fetchTable('StockCounts')->find()
            ->where(['id' => $id, 'property_id' => $propertyId])->epilog('FOR UPDATE')->first();
        if ($count === null) {
            throw new NotFoundException('Count not found.');
        }

        return $count;
    }

    /**
     * A count of this property, or 404 (another hotel's is never revealed).
     */
    private function countIn(int $propertyId, int $id): EntityInterface
    {
        $count = $this->fetchTable('StockCounts')->find()
            ->where(['id' => $id, 'property_id' => $propertyId])->first();
        if ($count === null) {
            throw new NotFoundException('Count not found.');
        }

        return $count;
    }

    /**
     * Whether this person counted, started or submitted the count (C4): the
     * start, the lines they entered (even one later changed) and the submit.
     */
    private function countedBy(EntityInterface $count, int $personId): bool
    {
        if ((int)$count->get('started_by') === $personId || (int)$count->get('submitted_by') === $personId) {
            return true;
        }

        return $this->fetchTable('StockCountEvents')->exists([
            'count_id' => (int)$count->get('id'),
            'actor_id' => $personId,
            'event_type IN' => [Events::STARTED, Events::LINE_COUNTED, Events::SUBMITTED],
        ]);
    }

    /**
     * Whether the caller sees the expected quantity and the differences: an
     * approver always, anyone once the count is approved (C3).
     */
    private function seesExpected(EntityInterface $count): bool
    {
        return $count->get('status') === Counts::APPROVED || $this->can(Permissions::INVENTORY_COUNT_APPROVE);
    }

    /**
     * The category and every category beneath it; 400 for one that is not this property's.
     *
     * @return list<int>
     */
    private function categoryScope(int $propertyId, int $categoryId): array
    {
        $categories = $this->fetchTable('InventoryCategories');
        $all = $categories->find()->select(['id', 'parent_id'])->where(['property_id' => $propertyId])
            ->disableHydration()->all()->toList();
        $known = array_column($all, 'id');
        if (!in_array($categoryId, array_map('intval', $known), true)) {
            throw new BadRequestException('scope_category_id is not a category of this property.');
        }
        $children = [];
        foreach ($all as $row) {
            if ($row['parent_id'] !== null) {
                $children[(int)$row['parent_id']][] = (int)$row['id'];
            }
        }
        $ids = [];
        $queue = [$categoryId];
        while ($queue !== []) {
            $next = array_shift($queue);
            if (in_array($next, $ids, true)) {
                continue;
            }
            $ids[] = $next;
            array_push($queue, ...($children[$next] ?? []));
        }

        return $ids;
    }

    /**
     * The live items to count (C6, draft 5): those with no live sub-items, plus a parent that
     * still holds stock of its own (its sub-items are counted on their own lines), in scope.
     *
     * @param list<int>|null $categoryIds Categories in scope; null = the whole property.
     * @return list<int>
     */
    private function countableItems(int $propertyId, ?array $categoryIds): array
    {
        $query = $this->fetchTable('InventoryItems')->find()->select(['InventoryItems.id'])
            ->where([
                'InventoryItems.property_id' => $propertyId,
                'InventoryItems.deleted_at IS' => null,
                '(InventoryItems.quantity <> 0 OR NOT EXISTS (SELECT 1 FROM inventory_items ci'
                . ' WHERE ci.parent_id = InventoryItems.id AND ci.deleted_at IS NULL))',
            ])->orderBy(['InventoryItems.id' => 'ASC']);
        if ($categoryIds !== null) {
            $query->where(['InventoryItems.inventory_category_id IN' => $categoryIds]);
        }

        return array_map(fn($row) => (int)$row->id, $query->all()->toList());
    }

    /**
     * Answer {count, lines} as the caller may see them.
     */
    private function respondWithCount(int $id): void
    {
        $propertyId = $this->requiredPropertyId();
        $count = $this->countIn($propertyId, $id);
        $rows = $this->fetchTable('StockCountLines')->find()->where(['count_id' => $id])->all()->toList();
        $stats = $this->lineStats([$id])[$id] ?? ['total' => 0, 'counted' => 0, 'differences' => 0];
        $names = $this->namesOf($this->peopleOf([$count]));
        $rejection = $this->latestRejections([$count])[$id] ?? null;
        $this->set('count', $this->shapeCount(
            $count,
            $stats,
            $names,
            $this->categoryNames([$count]),
            $this->fetchTable('StockCountSettings')->approvalRequired($propertyId),
            $rejection,
            $this->selfApprovals([$count])[$id] ?? null,
        ));
        $this->set('lines', $this->shapeLines($count, $rows));
        $this->viewBuilder()->setOption('serialize', ['count', 'lines']);
    }

    /**
     * A count as the API shows it. `differences` is left out (not null) for
     * anyone who may not see it.
     *
     * @param array{total: int, counted: int, differences: int} $stats Line figures.
     * @param array<int, string> $names Person id => name.
     * @param array<int, string> $categories Category id => name.
     * @return array<string, mixed>
     */
    private function shapeCount(
        EntityInterface $count,
        array $stats,
        array $names,
        array $categories,
        bool $approvalRequired,
        ?string $rejectionReason,
        ?bool $selfApproved = null,
    ): array {
        $person = fn(mixed $id): ?array => $id === null ? null : ['id' => (int)$id, 'name' => $names[(int)$id] ?? null];
        $out = [
            'id' => (int)$count->get('id'),
            'status' => $count->get('status'),
            'scope_category_id' => $count->get('scope_category_id') !== null
                ? (int)$count->get('scope_category_id') : null,
            'scope_category' => $count->get('scope_category_id') !== null
                ? ($categories[(int)$count->get('scope_category_id')] ?? null) : null,
            'note' => $count->get('note'),
            'started_by' => $person($count->get('started_by')),
            'started_at' => TimeEntriesTable::iso($count->get('started_at')),
            'submitted_by' => $person($count->get('submitted_by')),
            'submitted_at' => TimeEntriesTable::iso($count->get('submitted_at')),
            'decided_by' => $person($count->get('decided_by')),
            'decided_at' => TimeEntriesTable::iso($count->get('decided_at')),
            'lines_total' => $stats['total'],
            'lines_counted' => $stats['counted'],
            'approval_required' => $approvalRequired,
            'rejection_reason' => $count->get('status') === Counts::OPEN ? $rejectionReason : null,
            'self_approved' => $count->get('status') === Counts::APPROVED ? ($selfApproved ?? false) : null,
            'version' => (int)$count->get('version'),
            'created' => TimeEntriesTable::iso($count->get('created')),
            'modified' => TimeEntriesTable::iso($count->get('modified')),
        ];
        if ($this->seesExpected($count)) {
            $out['differences'] = $stats['differences'];
        }

        return $out;
    }

    /**
     * Lines as the caller may see them (Q-SC3, Q-SC7): expected, difference,
     * what moved since and the reasons are absent for a counter while the
     * count is not approved.
     *
     * @param list<\Cake\Datasource\EntityInterface> $rows Line rows.
     * @return list<array<string, mixed>>
     */
    private function shapeLines(EntityInterface $count, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $itemIds = array_map(fn($l) => (int)$l->inventory_item_id, $rows);
        $items = $this->fetchTable('InventoryItems')->find()
            ->contain(['InventoryCategories' => ['fields' => ['id', 'name']]])
            ->where(['InventoryItems.id IN' => $itemIds])->all()->indexBy('id')->toArray();
        $names = $this->namesOf(array_values(array_unique(array_filter(array_map(fn($l) => $l->counted_by, $rows)))));
        $sees = $this->seesExpected($count);
        $moved = $sees ? $this->movedSince($rows) : [];

        $out = [];
        foreach ($rows as $line) {
            $item = $items[(int)$line->inventory_item_id] ?? null;
            $row = [
                'item_id' => (int)$line->inventory_item_id,
                'item_name' => $item?->name,
                'item_deleted' => $item === null || $item->deleted_at !== null,
                'unit' => $item?->unit,
                'category' => $item?->inventory_category?->name,
                'tracking_type' => $item?->tracking_type,
                'counted_quantity' => $line->counted_quantity !== null ? (float)$line->counted_quantity : null,
                'counted_by' => $line->counted_by !== null
                    ? ['id' => (int)$line->counted_by, 'name' => $names[(int)$line->counted_by] ?? null] : null,
                'counted_at' => TimeEntriesTable::iso($line->counted_at),
                'note' => $line->note,
                'version' => (int)$line->version,
            ];
            if ($sees) {
                $expected = $line->expected_quantity !== null ? (float)$line->expected_quantity : null;
                $counted = $row['counted_quantity'];
                $row['expected_quantity'] = $expected;
                $row['difference'] = $expected !== null && $counted !== null ? round($counted - $expected, 2) : null;
                $row['reason_category'] = $line->reason_category;
                $row['reason_text'] = $line->reason_text;
                $row['moved_since'] = $moved[(int)$line->inventory_item_id] ?? null;
            }
            $out[] = $row;
        }
        usort($out, fn($a, $b) => [$a['category'], $a['item_name']] <=> [$b['category'], $b['item_name']]);

        return $out;
    }

    /**
     * Stock that moved on each counted item after it was counted, other than
     * by a count: sales and restocks the expected quantity could not know of (C2).
     *
     * @param list<\Cake\Datasource\EntityInterface> $rows Line rows.
     * @return array<int, float> Item id => net change.
     */
    private function movedSince(array $rows): array
    {
        $counted = [];
        foreach ($rows as $line) {
            if ($line->counted_at !== null) {
                $counted[(int)$line->inventory_item_id] = $line->counted_at;
            }
        }
        if ($counted === []) {
            return [];
        }
        $movements = $this->fetchTable('StockMovements')->find()
            ->select(['inventory_item_id', 'direction', 'quantity', 'created', 'reference_type'])
            ->where([
                'property_id' => $rows[0]->property_id,
                'inventory_item_id IN' => array_keys($counted),
                'created >=' => min($counted),
            ])->all();
        $out = array_fill_keys(array_keys($counted), 0.0);
        foreach ($movements as $m) {
            $at = $counted[(int)$m->inventory_item_id] ?? null;
            if ($at === null || $m->created <= $at || $m->reference_type === Counts::REFERENCE_TYPE) {
                continue;
            }
            $out[(int)$m->inventory_item_id] += $m->direction === 'in' ? (float)$m->quantity : -(float)$m->quantity;
        }

        return array_map(fn($v) => round($v, 2), $out);
    }

    /**
     * Lines, lines counted and lines with a difference, per count.
     *
     * @param list<int> $countIds Count ids.
     * @return array<int, array{total: int, counted: int, differences: int}>
     */
    private function lineStats(array $countIds): array
    {
        if ($countIds === []) {
            return [];
        }
        $lines = $this->fetchTable('StockCountLines');
        $query = $lines->find();
        $rows = $query->select([
            'count_id',
            'total' => $query->func()->count('*'),
            'counted' => $query->func()->count('counted_quantity'),
            'differences' => $query->expr('SUM(counted_quantity <> expected_quantity)'),
        ])->where(['count_id IN' => $countIds])->groupBy(['count_id'])->disableHydration()->all();
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['count_id']] = [
                'total' => (int)$r['total'],
                'counted' => (int)$r['counted'],
                'differences' => (int)$r['differences'],
            ];
        }

        return $out;
    }

    /**
     * The reason of the latest rejection of each count that is open again.
     *
     * @param list<\Cake\Datasource\EntityInterface> $counts Counts.
     * @return array<int, string> Count id => reason.
     */
    private function latestRejections(array $counts): array
    {
        $open = [];
        foreach ($counts as $c) {
            if ($c->get('status') === Counts::OPEN) {
                $open[] = (int)$c->get('id');
            }
        }
        if ($open === []) {
            return [];
        }
        $rows = $this->fetchTable('StockCountEvents')->find()->select(['count_id', 'reason'])
            ->where(['count_id IN' => $open, 'event_type' => Events::REJECTED])
            ->orderBy(['id' => 'DESC'])->all();
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r->count_id] ??= (string)$r->reason;
        }

        return $out;
    }

    /**
     * Whether each approved count was approved by someone who counted it (the
     * switch was off), read from the `approved` event: no stored column.
     *
     * @param list<\Cake\Datasource\EntityInterface> $counts Counts.
     * @return array<int, bool> Count id => self approved.
     */
    private function selfApprovals(array $counts): array
    {
        $ids = [];
        foreach ($counts as $c) {
            if ($c->get('status') === Counts::APPROVED) {
                $ids[] = (int)$c->get('id');
            }
        }
        if ($ids === []) {
            return [];
        }
        $rows = $this->fetchTable('StockCountEvents')->find()->select(['count_id', 'changes'])
            ->where(['count_id IN' => $ids, 'event_type' => Events::APPROVED])
            ->orderBy(['id' => 'DESC'])->all();
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r->count_id] ??= (bool)(((array)$r->changes)['self_approved'] ?? false);
        }

        return $out;
    }

    /**
     * @param list<\Cake\Datasource\EntityInterface> $counts Counts.
     * @return list<int>
     */
    private function peopleOf(array $counts): array
    {
        $ids = [];
        foreach ($counts as $c) {
            foreach (['started_by', 'submitted_by', 'decided_by'] as $field) {
                if ($c->get($field) !== null) {
                    $ids[] = (int)$c->get($field);
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param list<int> $ids Person ids.
     * @return array<int, string> Person id => name.
     */
    private function namesOf(array $ids): array
    {
        return $ids === [] ? [] : $this->fetchTable('Users')->find()->select(['id', 'name'])
            ->where(['id IN' => $ids])->all()->combine('id', 'name')->toArray();
    }

    /**
     * @param list<int> $ids Item ids.
     * @return array<int, string> Item id => name.
     */
    private function itemNames(array $ids): array
    {
        return $ids === [] ? [] : $this->fetchTable('InventoryItems')->find()->select(['id', 'name'])
            ->where(['id IN' => $ids])->all()->combine('id', 'name')->toArray();
    }

    /**
     * @param list<\Cake\Datasource\EntityInterface> $counts Counts.
     * @return array<int, string> Category id => name.
     */
    private function categoryNames(array $counts): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn($c) => $c->get('scope_category_id'), $counts))));

        return $ids === [] ? [] : $this->fetchTable('InventoryCategories')->find()->select(['id', 'name'])
            ->where(['id IN' => $ids])->all()->combine('id', 'name')->toArray();
    }

    /**
     * The reasons of an approval: a list of {item_id, category, text?}, by item id.
     *
     * @return array<int, array{category: string, text: ?string}>
     */
    private function reasonsFrom(mixed $given): array
    {
        if ($given === null || $given === []) {
            return [];
        }
        if (!is_array($given) || !array_is_list($given)) {
            throw new BadRequestException('reasons must be a list of {item_id, category, text?}.');
        }
        $out = [];
        foreach ($given as $entry) {
            if (!is_array($entry)) {
                throw new BadRequestException('reasons must be a list of {item_id, category, text?}.');
            }
            $itemId = $entry['item_id'] ?? null;
            if (!(is_int($itemId) || (is_string($itemId) && ctype_digit($itemId)))) {
                throw new BadRequestException('Each reason needs an item_id.');
            }
            $itemId = (int)$itemId;
            if (isset($out[$itemId])) {
                throw new BadRequestException('Item ' . $itemId . ' has more than one reason.');
            }
            $category = $entry['category'] ?? null;
            if (!is_string($category) || !in_array($category, Counts::REASON_CATEGORIES, true)) {
                throw new BadRequestException(
                    'category must be one of ' . implode(', ', Counts::REASON_CATEGORIES) . '.',
                );
            }
            $text = $entry['text'] ?? null;
            if ($text !== null && (!is_string($text) || mb_strlen(trim($text)) > 500)) {
                throw new BadRequestException('text must be words of up to 500 characters.');
            }
            $text = $text === null || trim($text) === '' ? null : trim($text);
            if ($category === Counts::OTHER && $text === null) {
                throw new BadRequestException('Item ' . $itemId . ': "other" needs a few words.');
            }
            $out[$itemId] = ['category' => $category, 'text' => $text];
        }

        return $out;
    }

    /**
     * 400 when the request carries no reason (reject, void).
     */
    private function requireReason(): void
    {
        if ($this->eventContext()->reason === null) {
            throw new ReasonRequiredException();
        }
    }

    /**
     * A counted quantity: a number from 0 up, at most two decimals.
     */
    private function quantityFrom(mixed $value): float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new BadRequestException('counted_quantity must be a number.');
        }
        $number = (float)$value;
        if ($number < 0 || $number > 9999999999.99) {
            throw new BadRequestException('counted_quantity cannot be negative.');
        }

        return round($number, 2);
    }

    /**
     * An optional note of up to 500 characters; null when empty.
     *
     * @param array<string, mixed> $data Request data.
     */
    private function noteFrom(array $data, string $key): ?string
    {
        $note = $data[$key] ?? null;
        if ($note === null) {
            return null;
        }
        if (!is_string($note) || mb_strlen($note) > 500) {
            throw new BadRequestException($key . ' must be text of up to 500 characters.');
        }

        return trim($note) === '' ? null : trim($note);
    }

    /**
     * Whether an exception, or one it wraps, is a database deadlock or lock timeout.
     */
    private function isDeadlock(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            $message = $cause->getMessage();
            if (
                str_contains($message, 'Deadlock')
                || str_contains($message, '40001')
                || str_contains($message, 'Lock wait timeout')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * 12.50 → "12.5", 3.00 → "3".
     */
    private function plain(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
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
