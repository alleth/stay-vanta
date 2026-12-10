<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Auth\StaffHierarchy;
use App\Event\EventContext;
use App\Model\DuplicateRequestException;
use App\Model\Table\PurchaseOrderEventsTable as Events;
use App\Model\Table\PurchaseOrdersTable as Orders;
use App\Model\Table\TimeEntriesTable;
use Cake\Datasource\EntityInterface;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use RuntimeException;
use Throwable;

/**
 * Purchase orders (Inventory, Purchasing A3, contract
 * specs/purchasing-contract.md draft 2, approved by Alleth with HAG-14 item
 * 7b): deciding to buy, getting that approved, and receiving the goods.
 * Quantities only: no price, no total, nothing that reaches Finance (Q1).
 *
 * Every change locks the order row, checks it, changes it and records a
 * `purchase_order_events` row in the same transaction; a repeated request is
 * refused (409 on a stale version) and records nothing. A receipt never
 * writes a quantity (P10): it posts one stock movement per line through
 * StockMovementsTable::record(), after locking the order, then its lines in
 * ascending id, then their items in ascending id (P7).
 *
 * Nobody approves an order they created, edited or submitted (P5, read from
 * the ledger), unless the Property Owner has switched `approval_required`
 * off (P15): the approval is then flagged `self_approved`.
 */
class PurchaseOrdersController extends AppController
{
    private const PAGE_SIZE = 50;
    private const MAX_LINES = 200;
    private const MOVEMENT_REASON_MAX = 100;
    private const PREPARER_REFUSAL = 'You prepared this order, so someone else must approve it.';

    /**
     * GET /api/purchase-orders[?status=&supplier_id=&open=1&page=] (inventory.purchasing.view)
     * → {purchase_orders, counts_by_status, total, page}.
     */
    public function index(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::INVENTORY_PURCHASING_VIEW);
        $propertyId = $this->requiredPropertyId();

        $orders = $this->fetchTable('PurchaseOrders');
        $query = $orders->find()->where(['PurchaseOrders.property_id' => $propertyId]);
        $status = $this->request->getQuery('status');
        if ($status !== null && $status !== '' && $status !== 'all') {
            if (!in_array($status, Orders::STATUSES, true)) {
                throw new BadRequestException('status must be all, ' . implode(', ', Orders::STATUSES) . '.');
            }
            $query->where(['PurchaseOrders.status' => $status]);
        }
        if (in_array($this->request->getQuery('open'), ['1', 'true'], true)) {
            $query->where(['PurchaseOrders.status IN' => Orders::OPEN]);
        }
        $supplier = $this->request->getQuery('supplier_id');
        if ($supplier !== null && $supplier !== '') {
            if (!is_string($supplier) || !ctype_digit($supplier)) {
                throw new BadRequestException('supplier_id must be a supplier id.');
            }
            $query->where(['PurchaseOrders.supplier_id' => (int)$supplier]);
        }
        $page = (int)($this->request->getQuery('page') ?? 1);
        if ($page < 1 || $page > 1000) {
            throw new BadRequestException('page must be 1-1000.');
        }
        $total = (clone $query)->count();
        $rows = $query->orderBy(['PurchaseOrders.id' => 'DESC'])
            ->limit(self::PAGE_SIZE)->offset(($page - 1) * self::PAGE_SIZE)->all()->toList();

        $byStatus = array_fill_keys(Orders::STATUSES, 0);
        $grouped = $orders->find()
            ->select(['status', 'n' => $orders->find()->func()->count('*')])
            ->where(['property_id' => $propertyId])->groupBy(['status'])->disableHydration()->all();
        foreach ($grouped as $row) {
            $byStatus[$row['status']] = (int)$row['n'];
        }

        $this->set('purchase_orders', $this->shapeOrders($rows));
        $this->set('counts_by_status', $byStatus);
        $this->set('total', $total);
        $this->set('page', $page);
        $this->viewBuilder()->setOption('serialize', ['purchase_orders', 'counts_by_status', 'total', 'page']);
    }

    /**
     * GET /api/purchase-orders/{id} (inventory.purchasing.view) → {purchase_order, lines, receipts}.
     */
    public function view(int $id): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::INVENTORY_PURCHASING_VIEW);
        $this->orderIn($this->requiredPropertyId(), $id);
        $this->respondWithOrder($id);
    }

    /**
     * POST /api/purchase-orders {supplier_id, expected_on?, note?, lines: [{item_id, quantity, note?}]}
     * (inventory.purchasing.order) → 201 {purchase_order, lines, receipts}. A draft, numbered under
     * the property's counter lock (P2).
     */
    public function add(): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_PURCHASING_ORDER);
        $propertyId = $this->requiredPropertyId();
        $data = (array)$this->request->getData();
        $supplierId = $this->idFrom($data['supplier_id'] ?? null, 'supplier_id');
        $expected = $this->dateFrom($data['expected_on'] ?? null);
        $note = $this->noteFrom($data, 'note');
        $lines = $this->linesFrom($data['lines'] ?? null);
        $context = $this->eventContext();
        $me = (int)$this->currentUser->id;

        $orders = $this->fetchTable('PurchaseOrders');
        $order = $orders->getConnection()->transactional(
            function () use ($propertyId, $supplierId, $expected, $note, $lines, $context, $me): EntityInterface {
                $this->lockProperty($propertyId);
                $this->activeSupplier($propertyId, $supplierId);
                $this->orderableItems($propertyId, array_keys($lines));

                return $this->createDraft($propertyId, $supplierId, $expected, $note, $lines, $context, $me, null);
            },
        );

        $this->response = $this->response->withStatus(201);
        $this->respondWithOrder((int)$order->id);
    }

    /**
     * PUT /api/purchase-orders/{id} {version, supplier_id?, expected_on?, note?, lines?}
     * (inventory.purchasing.order) → {purchase_order, lines, receipts}. A draft only; `lines`
     * replaces the whole list. Every edit is an `edited` event: its author becomes a preparer (P5).
     */
    public function edit(int $id): void
    {
        $this->request->allowMethod('put');
        $this->authorize(Permissions::INVENTORY_PURCHASING_ORDER);
        $propertyId = $this->requiredPropertyId();
        $data = (array)$this->request->getData();
        $version = $this->versionFrom($data);
        $supplierId = array_key_exists('supplier_id', $data)
            ? $this->idFrom($data['supplier_id'], 'supplier_id') : null;
        $expected = array_key_exists('expected_on', $data) ? [$this->dateFrom($data['expected_on'])] : null;
        $note = array_key_exists('note', $data) ? [$this->noteFrom($data, 'note')] : null;
        $lines = array_key_exists('lines', $data) ? $this->linesFrom($data['lines']) : null;
        if ($supplierId === null && $expected === null && $note === null && $lines === null) {
            throw new BadRequestException('Nothing to change: send supplier_id, expected_on, note or lines.');
        }
        $this->orderIn($propertyId, $id);
        $context = $this->eventContext();
        $me = (int)$this->currentUser->id;

        $orders = $this->fetchTable('PurchaseOrders');
        $orders->getConnection()->transactional(
            function () use (
                $orders,
                $propertyId,
                $id,
                $version,
                $supplierId,
                $expected,
                $note,
                $lines,
                $context,
                $me,
            ): void {
                $order = $this->lockOrder($propertyId, $id);
                $this->checkVersion($order, $version);
                if ($order->get('status') !== Orders::DRAFT) {
                    throw new BadRequestException('Only a draft can be edited. Recall it to draft first.');
                }
                $changes = [];
                if ($supplierId !== null && $supplierId !== (int)$order->get('supplier_id')) {
                    $this->activeSupplier($propertyId, $supplierId);
                    $changes['supplier_id'] = [(int)$order->get('supplier_id'), $supplierId];
                    $order->set('supplier_id', $supplierId, ['guard' => false]);
                }
                if ($expected !== null) {
                    $before = $this->dateString($order->get('expected_on'));
                    $after = $this->dateString($expected[0]);
                    if ($before !== $after) {
                        $changes['expected_on'] = [$before, $after];
                        $order->set('expected_on', $expected[0], ['guard' => false]);
                    }
                }
                if ($note !== null && $note[0] !== $order->get('note')) {
                    $changes['note'] = [$order->get('note'), $note[0]];
                    $order->set('note', $note[0], ['guard' => false]);
                }
                if ($lines !== null) {
                    $this->orderableItems($propertyId, array_keys($lines));
                    $lineChanges = $this->replaceLines($order, $lines);
                    if ($lineChanges !== null) {
                        $changes['lines'] = $lineChanges;
                    }
                }
                if ($changes === []) {
                    throw new BadRequestException('Nothing to change: it already reads like this.');
                }
                $order->patch([
                    'last_edited_by' => $me,
                    'version' => (int)$order->get('version') + 1,
                ], ['guard' => false]);
                $orders->saveOrFail($order, ['atomic' => false]);
                /** @var \App\Model\Table\PurchaseOrderEventsTable $events */
                $events = $this->fetchTable('PurchaseOrderEvents');
                $events->record($context, Events::EDITED, $order, ['changes' => $changes]);
            },
        );
        $this->respondWithOrder($id);
    }

    /**
     * POST /api/purchase-orders/{id}/submit {version} (inventory.purchasing.order). A draft with
     * at least one line, an active supplier and only orderable items goes for approval.
     */
    public function submit(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_PURCHASING_ORDER);
        $this->transition($id, function (EntityInterface $order): array {
            if ($order->get('status') !== Orders::DRAFT) {
                throw new BadRequestException('Only a draft can be submitted.');
            }
            $propertyId = (int)$order->get('property_id');
            $itemIds = $this->fetchTable('PurchaseOrderLines')->find()
                ->where(['purchase_order_id' => (int)$order->get('id')])
                ->all()->extract('inventory_item_id')->toList();
            if ($itemIds === []) {
                throw new BadRequestException('Add at least one item before submitting.');
            }
            $this->activeSupplier($propertyId, (int)$order->get('supplier_id'));
            $this->orderableItems($propertyId, array_map('intval', $itemIds));
            $order->patch([
                'status' => Orders::SUBMITTED,
                'submitted_by' => (int)$this->currentUser->id,
                'submitted_at' => new DateTime(),
            ], ['guard' => false]);

            return [Events::SUBMITTED, ['status' => [Orders::DRAFT, Orders::SUBMITTED], 'lines' => count($itemIds)]];
        });
    }

    /**
     * POST /api/purchase-orders/{id}/recall {version, reason?} (inventory.purchasing.order). The
     * submitter takes a submitted order back to draft, before a decision (P6).
     */
    public function recall(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_PURCHASING_ORDER);
        $this->transition($id, function (EntityInterface $order): array {
            if ($order->get('status') !== Orders::SUBMITTED) {
                throw new BadRequestException('Only a submitted order can be recalled.');
            }
            if ((int)$order->get('submitted_by') !== (int)$this->currentUser->id) {
                throw new ForbiddenException('Only the person who submitted this order can recall it.');
            }
            $order->patch(
                ['status' => Orders::DRAFT, 'submitted_by' => null, 'submitted_at' => null],
                ['guard' => false],
            );

            return [Events::RECALLED, ['status' => [Orders::SUBMITTED, Orders::DRAFT]]];
        });
    }

    /**
     * POST /api/purchase-orders/{id}/approve {version, reason?} (inventory.purchasing.approve):
     * the order may now be received and its lines are frozen. `reason` is an optional note.
     * 403 for anyone who created, edited or submitted it (P5) unless `approval_required` is off.
     */
    public function approve(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_PURCHASING_APPROVE);
        $this->requiredPropertyId();
        $this->transition($id, function (EntityInterface $order): array {
            // Read under the order lock, so a switch change saved meanwhile is what applies (P15).
            $required = $this->fetchTable('PurchasingSettings')->approvalRequired((int)$order->get('property_id'));
            if ($order->get('status') !== Orders::SUBMITTED) {
                throw new BadRequestException('Only a submitted order can be approved.');
            }
            $selfApproved = $this->preparedBy($order, (int)$this->currentUser->id);
            if ($selfApproved && $required) {
                throw new ForbiddenException(self::PREPARER_REFUSAL);
            }
            $note = $this->eventContext()->reason;
            $order->patch([
                'status' => Orders::APPROVED,
                'decided_by' => (int)$this->currentUser->id,
                'decided_at' => new DateTime(),
                'decision_note' => $note === null ? null : mb_substr($note, 0, 500),
            ], ['guard' => false]);

            return [Events::APPROVED, [
                'status' => [Orders::SUBMITTED, Orders::APPROVED],
                'approval_required' => $required,
                'self_approved' => $selfApproved,
            ]];
        });
    }

    /**
     * POST /api/purchase-orders/{id}/reject {version, reason} (inventory.purchasing.approve, with
     * a reason). A rejected order is never reopened: copy it into a new draft (P6).
     */
    public function reject(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::INVENTORY_PURCHASING_APPROVE);
        $this->transition($id, function (EntityInterface $order): array {
            if ($order->get('status') !== Orders::SUBMITTED) {
                throw new BadRequestException('Only a submitted order can be rejected.');
            }
            $order->patch([
                'status' => Orders::REJECTED,
                'decided_by' => (int)$this->currentUser->id,
                'decided_at' => new DateTime(),
                'decision_note' => mb_substr((string)$this->eventContext()->reason, 0, 500),
            ], ['guard' => false]);

            return [Events::REJECTED, ['status' => [Orders::SUBMITTED, Orders::REJECTED]]];
        });
    }

    /**
     * POST /api/purchase-orders/{id}/cancel {version, reason} (inventory.purchasing.cancel, with a
     * reason). A draft, submitted or approved order with nothing received yet (P11).
     */
    public function cancel(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::INVENTORY_PURCHASING_CANCEL);
        $this->transition($id, function (EntityInterface $order): array {
            $from = (string)$order->get('status');
            if (!in_array($from, Orders::OPEN, true)) {
                throw new BadRequestException('Only a draft, submitted or approved order can be cancelled.');
            }
            if ($this->receivedAnything((int)$order->get('id'))) {
                throw new BadRequestException('Goods were already received on this order: close it short instead.');
            }
            $order->patch([
                'status' => Orders::CANCELLED,
                'closed_by' => (int)$this->currentUser->id,
                'closed_at' => new DateTime(),
            ], ['guard' => false]);

            return [Events::CANCELLED, ['status' => [$from, Orders::CANCELLED]]];
        });
    }

    /**
     * POST /api/purchase-orders/{id}/close {version, reason} (inventory.purchasing.cancel, with a
     * reason). Ends an approved order whose remaining goods will not come (P8).
     */
    public function close(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::INVENTORY_PURCHASING_CANCEL);
        $this->transition($id, function (EntityInterface $order): array {
            if ($order->get('status') !== Orders::APPROVED) {
                throw new BadRequestException('Only an approved order can be closed short.');
            }
            $lines = $this->fetchTable('PurchaseOrderLines')->find()
                ->where(['purchase_order_id' => (int)$order->get('id')])->all()->toList();
            $short = [];
            $touched = false;
            foreach ($lines as $line) {
                $touched = $touched || (float)$line->quantity_received > 0 || $line->unavailable_reason !== null;
                $missing = round((float)$line->quantity_ordered - (float)$line->quantity_received, 2);
                if ($missing > 0) {
                    $short[] = [
                        'line_id' => (int)$line->id,
                        'item_id' => (int)$line->inventory_item_id,
                        'short' => $missing,
                    ];
                }
            }
            if (!$touched) {
                throw new BadRequestException('Nothing was received on this order: cancel it instead.');
            }
            $order->patch([
                'status' => Orders::CLOSED,
                'closed_by' => (int)$this->currentUser->id,
                'closed_at' => new DateTime(),
            ], ['guard' => false]);

            return [Events::CLOSED_SHORT, ['status' => [Orders::APPROVED, Orders::CLOSED], 'short' => $short]];
        });
    }

    /**
     * POST /api/purchase-orders/{id}/copy (inventory.purchasing.order) → 201 {purchase_order, lines,
     * receipts}: a rejected order copied into a new draft (P6). Lines whose item was deleted are
     * left out. The new order's `created` event records `copied_from`.
     */
    public function copy(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_PURCHASING_ORDER);
        $propertyId = $this->requiredPropertyId();
        $this->orderIn($propertyId, $id);
        $context = $this->eventContext();
        $me = (int)$this->currentUser->id;

        $orders = $this->fetchTable('PurchaseOrders');
        $copy = $orders->getConnection()->transactional(
            function () use ($propertyId, $id, $context, $me): EntityInterface {
                $this->lockProperty($propertyId);
                $source = $this->lockOrder($propertyId, $id);
                if ($source->get('status') !== Orders::REJECTED) {
                    throw new BadRequestException('Only a rejected order can be copied into a new draft.');
                }
                $sourceLines = $this->fetchTable('PurchaseOrderLines')->find()
                    ->where(['purchase_order_id' => $id])->orderBy(['id' => 'ASC'])->all()->toList();
                $live = $this->liveItemIds($propertyId, array_map(fn($l) => (int)$l->inventory_item_id, $sourceLines));
                $lines = [];
                $left = [];
                foreach ($sourceLines as $line) {
                    $itemId = (int)$line->inventory_item_id;
                    if (!in_array($itemId, $live, true)) {
                        $left[] = $itemId;
                        continue;
                    }
                    $lines[$itemId] = ['quantity' => (float)$line->quantity_ordered, 'note' => $line->note];
                }

                return $this->createDraft(
                    $propertyId,
                    (int)$source->get('supplier_id'),
                    $source->get('expected_on'),
                    $source->get('note'),
                    $lines,
                    $context,
                    $me,
                    $source,
                    $left,
                );
            },
        );

        $this->response = $this->response->withStatus(201);
        $this->respondWithOrder((int)$copy->id);
    }

    /**
     * POST /api/purchase-orders/{id}/receive {version, key, delivery_note?, note?,
     * lines: [{line_id, quantity, unavailable_reason?}]} (inventory.purchasing.receive) →
     * {purchase_order, lines, receipts, repeat}. One record() per line with a quantity, all or
     * nothing (P7). A repeat of the same key answers the current order with `repeat: true` and
     * records nothing (P14).
     */
    public function receive(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorize(Permissions::INVENTORY_PURCHASING_RECEIVE);
        $propertyId = $this->requiredPropertyId();
        $data = (array)$this->request->getData();
        $key = $data['key'] ?? null;
        if (!is_string($key) || trim($key) === '' || strlen($key) > 64) {
            throw new BadRequestException('key is required: a string of up to 64 characters, new for each receipt.');
        }
        $version = $this->versionFrom($data);
        $deliveryNote = $this->noteFrom($data, 'delivery_note', 100);
        $note = $this->noteFrom($data, 'note');
        $given = $this->receiptLinesFrom($data['lines'] ?? null);
        $this->orderIn($propertyId, $id);
        $context = $this->eventContext();
        $me = (int)$this->currentUser->id;

        $orders = $this->fetchTable('PurchaseOrders');
        try {
            // Returns true once it posted: a callback that returns false would roll the receipt back.
            $posted = $orders->getConnection()->transactional(
                function () use ($propertyId, $id, $key, $version, $deliveryNote, $note, $given, $context, $me): bool {
                    $order = $this->lockOrder($propertyId, $id);
                    $seen = $this->fetchTable('PurchaseOrderEvents')
                        ->exists(['purchase_order_id' => $id, 'request_key' => $key]);
                    if ($seen) {
                        return false;
                    }
                    $this->checkVersion($order, $version);
                    if ($order->get('status') !== Orders::APPROVED) {
                        throw new BadRequestException('Goods can be received only on an approved order.');
                    }
                    $this->postReceipt($order, $key, $deliveryNote, $note, $given, $context, $me);

                    return true;
                },
            );
            $repeat = !$posted;
        } catch (Throwable $e) {
            if (DuplicateRequestException::isKeyClash($e)) {
                // The same key at the same instant: the first one stocked, this one records nothing.
                $repeat = true;
            } elseif ($this->isDeadlock($e)) {
                throw new ConflictException('Stock changed while receiving. Try again.', null, $e);
            } else {
                throw $e;
            }
        }
        $this->respondWithOrder($id, ['repeat' => $repeat]);
    }

    /**
     * GET /api/purchase-orders/{id}/history (inventory.purchasing.view_history) → {history}: newest
     * first, with who, when, why and the request id.
     */
    public function history(int $id): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::INVENTORY_PURCHASING_VIEW_HISTORY);
        $propertyId = $this->requiredPropertyId();
        $this->orderIn($propertyId, $id);

        $rows = $this->fetchTable('PurchaseOrderEvents')->find()
            ->where(['property_id' => $propertyId, 'purchase_order_id' => $id])
            ->orderBy(['occurred_at' => 'DESC', 'id' => 'DESC'])->all()->toList();
        $names = $this->namesOf(array_values(array_unique(array_filter(array_map(fn($r) => $r->actor_id, $rows)))));
        $roleNames = StaffHierarchy::namesOf(array_map(fn($r) => $r->actor_role, $rows));
        $this->set('history', array_map(fn($r): array => [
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
     * Post a receipt inside the receive transaction, with the order row already locked: lock the
     * lines in ascending id, check them, lock the items in ascending id, post one movement per
     * line through record() (which re-locks the item it already holds), then update the lines,
     * the order, the ledger and the receipt rows.
     *
     * @param array<int, array{quantity: float, unavailable_reason: ?string}> $given By line id.
     */
    private function postReceipt(
        EntityInterface $order,
        string $key,
        ?string $deliveryNote,
        ?string $note,
        array $given,
        EventContext $context,
        int $me,
    ): void {
        $orderId = (int)$order->get('id');
        $propertyId = (int)$order->get('property_id');
        $linesTable = $this->fetchTable('PurchaseOrderLines');
        $lines = $linesTable->find()->where(['purchase_order_id' => $orderId])
            ->orderBy(['id' => 'ASC'])->epilog('FOR UPDATE')->all()->indexBy('id')->toArray();
        foreach (array_keys($given) as $lineId) {
            if (!isset($lines[$lineId])) {
                throw new BadRequestException('Line ' . $lineId . ' is not part of this order.');
            }
        }
        $itemIds = [];
        foreach ($given as $lineId => $entry) {
            if ($entry['quantity'] > 0 || $entry['unavailable_reason'] !== null) {
                $itemIds[] = (int)$lines[$lineId]->inventory_item_id;
            }
        }
        sort($itemIds);
        $items = $itemIds === [] ? [] : $this->fetchTable('InventoryItems')->find()
            ->where(['InventoryItems.id IN' => $itemIds, 'InventoryItems.property_id' => $propertyId])
            ->orderBy(['InventoryItems.id' => 'ASC'])->epilog('FOR UPDATE')->all()->indexBy('id')->toArray();

        $receiving = [];
        $marking = [];
        foreach ($given as $lineId => $entry) {
            $line = $lines[$lineId];
            $item = $items[(int)$line->inventory_item_id] ?? null;
            $gone = $item === null || $item->deleted_at !== null;
            $name = $item?->name ?? 'Item ' . (int)$line->inventory_item_id;
            if ($entry['unavailable_reason'] !== null) {
                if ($line->unavailable_reason !== null) {
                    throw new BadRequestException($name . ' is already marked unavailable.');
                }
                if (!$gone) {
                    throw new BadRequestException(
                        $name . ' can still be stocked: only a line whose item was deleted can be marked unavailable.',
                    );
                }
                if ($entry['quantity'] > 0) {
                    throw new BadRequestException($name . ' is marked unavailable, so it takes no quantity.');
                }
                $marking[$lineId] = $entry['unavailable_reason'];
                continue;
            }
            if ($entry['quantity'] <= 0) {
                continue;
            }
            if ($line->unavailable_reason !== null) {
                throw new BadRequestException($name . ' was marked unavailable on this order.');
            }
            if ($gone) {
                throw new BadRequestException(
                    $name . ' was deleted: mark its line unavailable, with a reason, to receive the rest.',
                );
            }
            $outstanding = round((float)$line->quantity_ordered - (float)$line->quantity_received, 2);
            if ($entry['quantity'] > $outstanding + 0.001) {
                throw new BadRequestException(
                    'More ' . $name . ' than is still due (' . $this->plain($outstanding) . '). Receive what was '
                    . 'ordered; record any extra as a separate stock adjustment, with its reason.',
                );
            }
            $receiving[$lineId] = $entry['quantity'];
        }
        if ($receiving === [] && $marking === []) {
            throw new BadRequestException('Enter the quantity that arrived on at least one line.');
        }

        /** @var \App\Model\Table\StockMovementsTable $movements */
        $movements = $this->fetchTable('StockMovements');
        $label = Orders::label((int)$order->get('number'))
            . ($deliveryNote !== null ? ', delivery ' . $deliveryNote : '');
        $posted = [];
        foreach ($receiving as $lineId => $quantity) {
            $line = $lines[$lineId];
            $item = $items[(int)$line->inventory_item_id];
            try {
                $movement = $movements->record(
                    $context,
                    $item,
                    'in',
                    $quantity,
                    [
                        'reason' => mb_substr($label, 0, self::MOVEMENT_REASON_MAX),
                        'reference_type' => Orders::REFERENCE_TYPE,
                        'reference_id' => (int)$lineId,
                    ],
                    // A reusable received is acquired: it raises what is owned and what is on the shelf.
                    $item->tracking_type === 'reusable',
                );
            } catch (RuntimeException $e) {
                if (get_class($e) !== RuntimeException::class) {
                    throw $e;
                }
                throw new BadRequestException('Cannot receive ' . $item->name . ': ' . $e->getMessage());
            }
            $line->patch([
                'quantity_received' => round((float)$line->quantity_received + $quantity, 2),
                'version' => (int)$line->version + 1,
            ], ['guard' => false]);
            $linesTable->saveOrFail($line, ['atomic' => false]);
            $posted[] = [
                'line_id' => (int)$lineId,
                'item_id' => (int)$item->id,
                'item' => $item->name,
                'quantity' => $quantity,
                'movement_id' => (int)$movement->id,
            ];
        }
        $marked = [];
        foreach ($marking as $lineId => $reason) {
            $line = $lines[$lineId];
            $line->patch(['unavailable_reason' => $reason, 'version' => (int)$line->version + 1], ['guard' => false]);
            $linesTable->saveOrFail($line, ['atomic' => false]);
            $marked[] = ['line_id' => (int)$lineId, 'item_id' => (int)$line->inventory_item_id, 'reason' => $reason];
        }

        $complete = true;
        foreach ($lines as $line) {
            $complete = $complete && (float)$line->quantity_received + 0.001 >= (float)$line->quantity_ordered;
        }
        $changes = [
            'lines' => $posted,
            'unavailable' => $marked,
            'delivery_note' => $deliveryNote,
            'note' => $note,
            'received_by_preparer' => $this->preparedBy($order, $me),
        ];
        if ($complete) {
            $order->set('status', Orders::RECEIVED, ['guard' => false]);
            $changes['status'] = [Orders::APPROVED, Orders::RECEIVED];
        }
        $order->set('version', (int)$order->get('version') + 1, ['guard' => false]);
        $this->fetchTable('PurchaseOrders')->saveOrFail($order, ['atomic' => false]);

        /** @var \App\Model\Table\PurchaseOrderEventsTable $events */
        $events = $this->fetchTable('PurchaseOrderEvents');
        $event = $events->record($context, Events::RECEIVED, $order, [
            'changes' => $changes,
            'columns' => ['request_key' => $key],
        ]);

        $receipts = $this->fetchTable('PurchaseOrderReceipts');
        $now = new DateTime();
        foreach ($posted as $row) {
            $receipt = $receipts->newEmptyEntity();
            $receipt->patch([
                'property_id' => $propertyId,
                'purchase_order_id' => $orderId,
                'line_id' => $row['line_id'],
                'event_id' => (int)$event->id,
                'quantity' => $row['quantity'],
                'movement_id' => $row['movement_id'],
                'delivery_note' => $deliveryNote,
                'received_by' => $me,
                'received_at' => $now,
            ], ['guard' => false]);
            $receipts->saveOrFail($receipt, ['atomic' => false]);
        }
    }

    /**
     * Create a draft with its lines and its `created` event. Runs inside a transaction holding
     * the property's lock.
     *
     * @param array<int, array{quantity: float, note: ?string}> $lines By item id.
     * @param list<int> $leftOut Items of the copied order that were deleted.
     */
    private function createDraft(
        int $propertyId,
        int $supplierId,
        ?Date $expected,
        ?string $note,
        array $lines,
        EventContext $context,
        int $me,
        ?EntityInterface $copiedFrom,
        array $leftOut = [],
    ): EntityInterface {
        $orders = $this->fetchTable('PurchaseOrders');
        /** @var \App\Model\Table\PurchaseOrderCountersTable $counters */
        $counters = $this->fetchTable('PurchaseOrderCounters');
        $order = $orders->newEmptyEntity();
        $order->patch([
            'property_id' => $propertyId,
            'number' => $counters->assignNext($propertyId),
            'supplier_id' => $supplierId,
            'status' => Orders::DRAFT,
            'expected_on' => $expected,
            'note' => $note,
            'created_by' => $me,
            'copied_from_id' => $copiedFrom !== null ? (int)$copiedFrom->get('id') : null,
            'version' => 1,
        ], ['guard' => false]);
        $orders->saveOrFail($order, ['atomic' => false]);
        $this->insertLines($order, $lines);

        $changes = [
            'number' => (int)$order->get('number'),
            'supplier_id' => $supplierId,
            'lines' => $this->lineSummary($lines),
        ];
        if ($copiedFrom !== null) {
            $changes['copied_from'] = [
                'id' => (int)$copiedFrom->get('id'),
                'number' => (int)$copiedFrom->get('number'),
            ];
            $changes['left_out_deleted_items'] = $leftOut;
        }
        /** @var \App\Model\Table\PurchaseOrderEventsTable $events */
        $events = $this->fetchTable('PurchaseOrderEvents');
        $events->record($context, Events::CREATED, $order, ['changes' => $changes]);

        return $order;
    }

    /**
     * @param array<int, array{quantity: float, note: ?string}> $lines By item id.
     */
    private function insertLines(EntityInterface $order, array $lines): void
    {
        if ($lines === []) {
            return;
        }
        $insert = $this->fetchTable('PurchaseOrderLines')->insertQuery()
            ->insert(['property_id', 'purchase_order_id', 'inventory_item_id', 'quantity_ordered', 'note', 'version']);
        foreach ($lines as $itemId => $line) {
            $insert->values([
                'property_id' => (int)$order->get('property_id'),
                'purchase_order_id' => (int)$order->get('id'),
                'inventory_item_id' => $itemId,
                'quantity_ordered' => $line['quantity'],
                'note' => $line['note'],
                'version' => 1,
            ]);
        }
        $insert->execute();
    }

    /**
     * Replace a draft's lines with `$lines`; null when nothing differs. A draft's line is changed
     * in place, and a line taken off the draft is removed: the `edited` event keeps the before
     * and after of every line. Lines never change once the order is submitted.
     *
     * @param array<int, array{quantity: float, note: ?string}> $lines By item id.
     * @return array{before: list<array<string, mixed>>, after: list<array<string, mixed>>}|null
     */
    private function replaceLines(EntityInterface $order, array $lines): ?array
    {
        $table = $this->fetchTable('PurchaseOrderLines');
        $existing = $table->find()->where(['purchase_order_id' => (int)$order->get('id')])
            ->orderBy(['id' => 'ASC'])->all()->indexBy('inventory_item_id')->toArray();
        $before = [];
        foreach ($existing as $itemId => $line) {
            $before[(int)$itemId] = ['quantity' => (float)$line->quantity_ordered, 'note' => $line->note];
        }
        ksort($before);
        $after = $lines;
        ksort($after);
        if ($this->lineSummary($before) === $this->lineSummary($after)) {
            return null;
        }
        $gone = array_diff(array_keys($before), array_keys($lines));
        if ($gone !== []) {
            $table->deleteAll(['purchase_order_id' => (int)$order->get('id'), 'inventory_item_id IN' => $gone]);
        }
        $new = [];
        foreach ($lines as $itemId => $line) {
            $row = $existing[$itemId] ?? null;
            if ($row === null) {
                $new[$itemId] = $line;
                continue;
            }
            if ((float)$row->quantity_ordered !== $line['quantity'] || $row->note !== $line['note']) {
                $row->patch([
                    'quantity_ordered' => $line['quantity'],
                    'note' => $line['note'],
                    'version' => (int)$row->version + 1,
                ], ['guard' => false]);
                $table->saveOrFail($row, ['atomic' => false]);
            }
        }
        $this->insertLines($order, $new);

        return ['before' => $this->lineSummary($before), 'after' => $this->lineSummary($after)];
    }

    /**
     * @param array<int, array{quantity: float, note: ?string}> $lines By item id.
     * @return list<array{item_id: int, quantity: float, note: ?string}>
     */
    private function lineSummary(array $lines): array
    {
        $out = [];
        foreach ($lines as $itemId => $line) {
            $out[] = [
                'item_id' => (int)$itemId,
                'quantity' => round((float)$line['quantity'], 2),
                'note' => $line['note'],
            ];
        }
        usort($out, fn($a, $b) => $a['item_id'] <=> $b['item_id']);

        return $out;
    }

    /**
     * Lock, check, change, record, in one transaction. `$apply` receives the locked order,
     * changes it and returns [event type, changes]; the version is checked first (409), so a
     * repeat is refused and records nothing.
     *
     * @param callable(\Cake\Datasource\EntityInterface): array{0: string, 1: array<string, mixed>} $apply
     */
    private function transition(int $id, callable $apply): void
    {
        $propertyId = $this->requiredPropertyId();
        $version = $this->versionFrom((array)$this->request->getData());
        $this->orderIn($propertyId, $id);
        $context = $this->eventContext();
        $orders = $this->fetchTable('PurchaseOrders');
        $orders->getConnection()->transactional(
            function () use ($orders, $propertyId, $id, $version, $apply, $context): void {
                $order = $this->lockOrder($propertyId, $id);
                $this->checkVersion($order, $version);
                [$type, $changes] = $apply($order);
                $order->set('version', (int)$order->get('version') + 1, ['guard' => false]);
                $orders->saveOrFail($order, ['atomic' => false]);
                /** @var \App\Model\Table\PurchaseOrderEventsTable $events */
                $events = $this->fetchTable('PurchaseOrderEvents');
                $events->record($context, $type, $order, ['changes' => $changes]);
            },
        );
        $this->respondWithOrder($id);
    }

    /**
     * Whether this person created, edited or submitted the order (P5): read from the ledger,
     * so every editor counts, not only the last.
     */
    private function preparedBy(EntityInterface $order, int $personId): bool
    {
        if ((int)$order->get('created_by') === $personId || (int)$order->get('submitted_by') === $personId) {
            return true;
        }

        return $this->fetchTable('PurchaseOrderEvents')->exists([
            'purchase_order_id' => (int)$order->get('id'),
            'actor_id' => $personId,
            'event_type IN' => Events::PREPARED,
        ]);
    }

    /**
     * Whether any goods were received on the order.
     */
    private function receivedAnything(int $orderId): bool
    {
        return $this->fetchTable('PurchaseOrderLines')->exists([
            'purchase_order_id' => $orderId,
            'quantity_received >' => 0,
        ]);
    }

    /**
     * The order row, locked, of this property; 404 otherwise.
     */
    private function lockOrder(int $propertyId, int $id): EntityInterface
    {
        $order = $this->fetchTable('PurchaseOrders')->find()
            ->where(['id' => $id, 'property_id' => $propertyId])->epilog('FOR UPDATE')->first();
        if ($order === null) {
            throw new NotFoundException('Purchase order not found.');
        }

        return $order;
    }

    /**
     * An order of this property, or 404 (another hotel's is never revealed).
     */
    private function orderIn(int $propertyId, int $id): EntityInterface
    {
        $order = $this->fetchTable('PurchaseOrders')->find()
            ->where(['id' => $id, 'property_id' => $propertyId])->first();
        if ($order === null) {
            throw new NotFoundException('Purchase order not found.');
        }

        return $order;
    }

    /**
     * The property row, locked: the counter row may not exist yet.
     */
    private function lockProperty(int $propertyId): void
    {
        $this->fetchTable('Properties')->find()->where(['Properties.id' => $propertyId])
            ->epilog('FOR UPDATE')->firstOrFail();
    }

    /**
     * 409 when the order's version is not the one the caller saw.
     */
    private function checkVersion(EntityInterface $order, int $version): void
    {
        if ($version !== (int)$order->get('version')) {
            throw new ConflictException('This purchase order was changed meanwhile: reload it and try again.');
        }
    }

    /**
     * A live, active supplier of this property; 400 otherwise (another hotel's is not revealed).
     */
    private function activeSupplier(int $propertyId, int $supplierId): void
    {
        $supplier = $this->fetchTable('Suppliers')->find()
            ->where(['id' => $supplierId, 'property_id' => $propertyId, 'deleted_at IS' => null])->first();
        if ($supplier === null) {
            throw new BadRequestException('supplier_id is not a supplier of this property.');
        }
        if (!$supplier->active) {
            throw new BadRequestException($supplier->name . ' is inactive: choose an active supplier.');
        }
    }

    /**
     * 400 unless every item is a live item of this property that can be stocked: a group whose
     * stock is held by its sub-items is ordered through them (P3).
     *
     * @param list<int> $itemIds Item ids.
     */
    private function orderableItems(int $propertyId, array $itemIds): void
    {
        if ($itemIds === []) {
            return;
        }
        $items = $this->fetchTable('InventoryItems')->find()
            ->select(['id', 'name', 'quantity', 'deleted_at'])
            ->where(['InventoryItems.id IN' => $itemIds, 'InventoryItems.property_id' => $propertyId])
            ->all()->indexBy('id')->toArray();
        $parents = $this->fetchTable('InventoryItems')->find()->select(['parent_id'])
            ->where(['parent_id IN' => $itemIds, 'deleted_at IS' => null])
            ->disableHydration()->all()->extract('parent_id')->toList();
        foreach ($itemIds as $itemId) {
            $item = $items[$itemId] ?? null;
            if ($item === null) {
                throw new BadRequestException('Item ' . $itemId . ' is not an item of this property.');
            }
            if ($item->deleted_at !== null) {
                throw new BadRequestException($item->name . ' was deleted and can no longer be ordered.');
            }
            if (in_array($itemId, array_map('intval', $parents), true) && (float)$item->quantity == 0.0) {
                throw new BadRequestException($item->name . ' is held as sub-items: order the sub-items.');
            }
        }
    }

    /**
     * @param list<int> $itemIds Item ids.
     * @return list<int> Those still live at this property.
     */
    private function liveItemIds(int $propertyId, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return array_map('intval', $this->fetchTable('InventoryItems')->find()->select(['id'])
            ->where(['id IN' => $itemIds, 'property_id' => $propertyId, 'deleted_at IS' => null])
            ->disableHydration()->all()->extract('id')->toList());
    }

    /**
     * Answer {purchase_order, lines, receipts} (plus `$extra`).
     *
     * @param array<string, mixed> $extra More top-level keys.
     */
    private function respondWithOrder(int $id, array $extra = []): void
    {
        $propertyId = $this->requiredPropertyId();
        $order = $this->orderIn($propertyId, $id);
        $lineRows = $this->fetchTable('PurchaseOrderLines')->find()->where(['purchase_order_id' => $id])
            ->orderBy(['id' => 'ASC'])->all()->toList();
        $shaped = $this->shapeOrders([$order])[0];
        $shaped += $this->actionsFor($order, $lineRows);

        $this->set('purchase_order', $shaped);
        $this->set('lines', $this->shapeLines($lineRows));
        $this->set('receipts', $this->shapeReceipts($id));
        foreach ($extra as $key => $value) {
            $this->set($key, $value);
        }
        $this->viewBuilder()->setOption('serialize', ['purchase_order', 'lines', 'receipts', ...array_keys($extra)]);
    }

    /**
     * What the caller may do with the order now, and why not when the preparer cannot approve.
     *
     * @param list<\Cake\Datasource\EntityInterface> $lines The order's lines.
     * @return array<string, mixed>
     */
    private function actionsFor(EntityInterface $order, array $lines): array
    {
        $status = (string)$order->get('status');
        $me = (int)$this->currentUser->id;
        $received = false;
        $touched = false;
        foreach ($lines as $line) {
            $received = $received || (float)$line->quantity_received > 0;
            $touched = $touched || (float)$line->quantity_received > 0 || $line->unavailable_reason !== null;
        }
        $blocked = null;
        $canApprove = false;
        if ($status === Orders::SUBMITTED && $this->can(Permissions::INVENTORY_PURCHASING_APPROVE)) {
            $required = $this->fetchTable('PurchasingSettings')->approvalRequired((int)$order->get('property_id'));
            $canApprove = !($required && $this->preparedBy($order, $me));
            $blocked = $canApprove ? null : self::PREPARER_REFUSAL;
        }
        $canCancel = $this->can(Permissions::INVENTORY_PURCHASING_CANCEL);

        return [
            'can_edit' => $status === Orders::DRAFT && $this->can(Permissions::INVENTORY_PURCHASING_ORDER),
            'can_approve' => $canApprove,
            'blocked_reason' => $blocked,
            'can_recall' => $status === Orders::SUBMITTED && (int)$order->get('submitted_by') === $me
                && $this->can(Permissions::INVENTORY_PURCHASING_ORDER),
            'can_receive' => $status === Orders::APPROVED && $this->can(Permissions::INVENTORY_PURCHASING_RECEIVE),
            'can_cancel' => in_array($status, Orders::OPEN, true) && !$received && $canCancel,
            'can_close' => $status === Orders::APPROVED && $touched && $canCancel,
            'can_copy' => $status === Orders::REJECTED && $this->can(Permissions::INVENTORY_PURCHASING_ORDER),
        ];
    }

    /**
     * Orders as the API shows them (contract section 10).
     *
     * @param list<\Cake\Datasource\EntityInterface> $orders Orders.
     * @return list<array<string, mixed>>
     */
    private function shapeOrders(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $ids = array_map(fn($o) => (int)$o->get('id'), $orders);
        $stats = $this->lineStats($ids);
        $selfApprovals = $this->selfApprovals($orders);
        $people = [];
        foreach ($orders as $o) {
            foreach (['created_by', 'last_edited_by', 'submitted_by', 'decided_by', 'closed_by'] as $field) {
                if ($o->get($field) !== null) {
                    $people[] = (int)$o->get($field);
                }
            }
        }
        $names = $this->namesOf(array_values(array_unique($people)));
        $supplierIds = array_values(array_unique(array_map(fn($o) => (int)$o->get('supplier_id'), $orders)));
        $suppliers = $this->fetchTable('Suppliers')->find()->select(['id', 'name'])
            ->where(['id IN' => $supplierIds])->all()->combine('id', 'name')->toArray();
        $person = fn(mixed $id): ?array => $id === null ? null : ['id' => (int)$id, 'name' => $names[(int)$id] ?? null];

        $out = [];
        foreach ($orders as $o) {
            $id = (int)$o->get('id');
            $out[] = [
                'id' => $id,
                'number' => (int)$o->get('number'),
                'label' => Orders::label((int)$o->get('number')),
                'supplier' => [
                    'id' => (int)$o->get('supplier_id'),
                    'name' => $suppliers[(int)$o->get('supplier_id')] ?? null,
                ],
                'status' => $o->get('status'),
                'expected_on' => $this->dateString($o->get('expected_on')),
                'note' => $o->get('note'),
                'lines_total' => $stats[$id]['total'] ?? 0,
                'lines_received' => $stats[$id]['received'] ?? 0,
                'created_by' => $person($o->get('created_by')),
                'created_at' => TimeEntriesTable::iso($o->get('created')),
                'last_edited_by' => $person($o->get('last_edited_by')),
                'submitted_by' => $person($o->get('submitted_by')),
                'submitted_at' => TimeEntriesTable::iso($o->get('submitted_at')),
                'decided_by' => $person($o->get('decided_by')),
                'decided_at' => TimeEntriesTable::iso($o->get('decided_at')),
                'decision_note' => $o->get('decision_note'),
                'closed_by' => $person($o->get('closed_by')),
                'closed_at' => TimeEntriesTable::iso($o->get('closed_at')),
                'copied_from_id' => $o->get('copied_from_id') !== null ? (int)$o->get('copied_from_id') : null,
                'self_approved' => $selfApprovals[$id] ?? null,
                'version' => (int)$o->get('version'),
            ];
        }

        return $out;
    }

    /**
     * Lines as the API shows them.
     *
     * @param list<\Cake\Datasource\EntityInterface> $rows Line rows.
     * @return list<array<string, mixed>>
     */
    private function shapeLines(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $items = $this->fetchTable('InventoryItems')->find()
            ->select(['id', 'name', 'unit', 'tracking_type', 'deleted_at'])
            ->where(['id IN' => array_map(fn($l) => (int)$l->inventory_item_id, $rows)])
            ->all()->indexBy('id')->toArray();

        return array_map(function ($line) use ($items): array {
            $item = $items[(int)$line->inventory_item_id] ?? null;

            return [
                'id' => (int)$line->id,
                'item_id' => (int)$line->inventory_item_id,
                'item_name' => $item?->name,
                'item_deleted' => $item === null || $item->deleted_at !== null,
                'unit' => $item?->unit,
                'tracking_type' => $item?->tracking_type,
                'quantity_ordered' => (float)$line->quantity_ordered,
                'quantity_received' => (float)$line->quantity_received,
                'unavailable_reason' => $line->unavailable_reason,
                'note' => $line->note,
                'version' => (int)$line->version,
            ];
        }, $rows);
    }

    /**
     * The order's receipts, newest first, each with its lines.
     *
     * @return list<array<string, mixed>>
     */
    private function shapeReceipts(int $orderId): array
    {
        $rows = $this->fetchTable('PurchaseOrderReceipts')->find()->where(['purchase_order_id' => $orderId])
            ->orderBy(['event_id' => 'DESC', 'id' => 'ASC'])->all()->toList();
        if ($rows === []) {
            return [];
        }
        $names = $this->namesOf(array_values(array_unique(array_map(fn($r) => (int)$r->received_by, $rows))));
        $byEvent = [];
        foreach ($rows as $r) {
            $eventId = (int)$r->event_id;
            $byEvent[$eventId] ??= [
                'id' => $eventId,
                'received_by' => ['id' => (int)$r->received_by, 'name' => $names[(int)$r->received_by] ?? null],
                'received_at' => TimeEntriesTable::iso($r->received_at),
                'delivery_note' => $r->delivery_note,
                'lines' => [],
            ];
            $byEvent[$eventId]['lines'][] = [
                'line_id' => (int)$r->line_id,
                'quantity' => (float)$r->quantity,
                'movement_id' => (int)$r->movement_id,
            ];
        }

        return array_values($byEvent);
    }

    /**
     * Lines and lines fully received, per order.
     *
     * @param list<int> $orderIds Order ids.
     * @return array<int, array{total: int, received: int}>
     */
    private function lineStats(array $orderIds): array
    {
        $query = $this->fetchTable('PurchaseOrderLines')->find();
        $rows = $query->select([
            'purchase_order_id',
            'total' => $query->func()->count('*'),
            'received' => $query->expr('SUM(CASE WHEN quantity_received >= quantity_ordered THEN 1 ELSE 0 END)'),
        ])->where(['purchase_order_id IN' => $orderIds])->groupBy(['purchase_order_id'])->disableHydration()->all();
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['purchase_order_id']] = ['total' => (int)$r['total'], 'received' => (int)$r['received']];
        }

        return $out;
    }

    /**
     * Whether each approved order was approved by its preparer (the switch was off), read from
     * the `approved` event: no stored column. Null until approved.
     *
     * @param list<\Cake\Datasource\EntityInterface> $orders Orders.
     * @return array<int, bool> Order id => self approved.
     */
    private function selfApprovals(array $orders): array
    {
        $ids = [];
        foreach ($orders as $o) {
            if ($o->get('decided_by') !== null && $o->get('status') !== Orders::REJECTED) {
                $ids[] = (int)$o->get('id');
            }
        }
        if ($ids === []) {
            return [];
        }
        $rows = $this->fetchTable('PurchaseOrderEvents')->find()->select(['purchase_order_id', 'changes'])
            ->where(['purchase_order_id IN' => $ids, 'event_type' => Events::APPROVED])
            ->orderBy(['id' => 'DESC'])->all();
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r->purchase_order_id] ??= (bool)(((array)$r->changes)['self_approved'] ?? false);
        }

        return $out;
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
     * Order lines from the request: a list of {item_id, quantity, note?}, by item id.
     *
     * @return array<int, array{quantity: float, note: ?string}>
     */
    private function linesFrom(mixed $given): array
    {
        if (!is_array($given) || !array_is_list($given)) {
            throw new BadRequestException('lines must be a list of {item_id, quantity, note?}.');
        }
        if (count($given) > self::MAX_LINES) {
            throw new BadRequestException('An order holds at most ' . self::MAX_LINES . ' lines.');
        }
        $out = [];
        foreach ($given as $entry) {
            if (!is_array($entry)) {
                throw new BadRequestException('lines must be a list of {item_id, quantity, note?}.');
            }
            $itemId = $this->idFrom($entry['item_id'] ?? null, 'item_id');
            if (isset($out[$itemId])) {
                throw new BadRequestException('Item ' . $itemId . ' is on the order twice: one line per item.');
            }
            $quantity = $this->quantityFrom($entry['quantity'] ?? null);
            if ($quantity <= 0) {
                throw new BadRequestException('Each line needs a quantity above 0.');
            }
            $out[$itemId] = ['quantity' => $quantity, 'note' => $this->noteFrom($entry, 'note')];
        }

        return $out;
    }

    /**
     * Receipt lines from the request: a list of {line_id, quantity, unavailable_reason?}, by line id.
     *
     * @return array<int, array{quantity: float, unavailable_reason: ?string}>
     */
    private function receiptLinesFrom(mixed $given): array
    {
        if (!is_array($given) || !array_is_list($given) || $given === []) {
            throw new BadRequestException('lines must be a list of {line_id, quantity, unavailable_reason?}.');
        }
        $out = [];
        foreach ($given as $entry) {
            if (!is_array($entry)) {
                throw new BadRequestException('lines must be a list of {line_id, quantity, unavailable_reason?}.');
            }
            $lineId = $this->idFrom($entry['line_id'] ?? null, 'line_id');
            if (isset($out[$lineId])) {
                throw new BadRequestException('Line ' . $lineId . ' is listed twice.');
            }
            $out[$lineId] = [
                'quantity' => $this->quantityFrom($entry['quantity'] ?? 0),
                'unavailable_reason' => $this->noteFrom($entry, 'unavailable_reason'),
            ];
        }

        return $out;
    }

    /**
     * A positive whole id.
     */
    private function idFrom(mixed $value, string $field): int
    {
        if (!(is_int($value) && $value > 0) && !(is_string($value) && ctype_digit($value) && (int)$value > 0)) {
            throw new BadRequestException($field . ' must be an id.');
        }

        return (int)$value;
    }

    /**
     * A quantity: a number from 0 up, rounded to two decimals.
     */
    private function quantityFrom(mixed $value): float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new BadRequestException('quantity must be a number.');
        }
        $number = (float)$value;
        if ($number < 0 || $number > 9999999999.99) {
            throw new BadRequestException('quantity cannot be negative.');
        }

        return round($number, 2);
    }

    /**
     * An optional YYYY-MM-DD date; null when empty.
     */
    private function dateFrom(mixed $value): ?Date
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (
            !is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)
            || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])
        ) {
            throw new BadRequestException('expected_on must be a date (YYYY-MM-DD).');
        }

        return new Date($value);
    }

    /**
     * A date column as YYYY-MM-DD, or null.
     */
    private function dateString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : $value->format('Y-m-d');
    }

    /**
     * The `version` the caller saw; 400 without one.
     *
     * @param array<string, mixed> $data Request data.
     */
    private function versionFrom(array $data): int
    {
        $version = $data['version'] ?? null;
        if (!is_numeric($version)) {
            throw new BadRequestException('version is required: send the order\'s current version.');
        }

        return (int)$version;
    }

    /**
     * An optional note of up to `$max` characters; null when empty.
     *
     * @param array<string, mixed> $data Request data.
     */
    private function noteFrom(array $data, string $key, int $max = 500): ?string
    {
        $note = $data[$key] ?? null;
        if ($note === null) {
            return null;
        }
        if (!is_string($note) || mb_strlen(trim($note)) > $max) {
            throw new BadRequestException($key . ' must be text of up to ' . $max . ' characters.');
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
