<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\BusinessTime;
use App\Model\Subscription;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Purchasing (Inventory A3, contract specs/purchasing-contract.md draft 2,
 * approved by Alleth with HAG-14 item 7b): suppliers, purchase orders,
 * approval and receiving. Quantities only. A receipt never writes a quantity:
 * it posts one movement per line through StockMovementsTable::record(). The
 * person who prepared an order never approves it, unless the Property Owner's
 * audited switch is off. Every step is a ledger row.
 *
 * The people are real presets: the Storekeeper orders and receives, the
 * Manager (admin) approves, the Property Owner holds the switch, the Front
 * Desk Staff holds no purchasing permission.
 */
class PurchasingApiTest extends TestCase
{
    use ApiScenarioTrait;
    use HoldsALockTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private int $otherPropertyId;
    private string $storeToken;
    private string $adminToken;
    private string $admin2Token;
    private string $ownerToken;
    private string $deskToken;
    private string $otherToken;
    private int $storeId;
    private int $adminId;
    private int $category;
    private int $rice;
    private int $soda;
    private int $hanger;
    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Buying Inn');
        $this->otherPropertyId = $this->createProperty('Other Buying Inn');
        $this->storeToken = $this->makeUser($this->propertyId, 'storekeeper', "pu-store-$tag@example.test");
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "pu-admin-$tag@example.test");
        $this->admin2Token = $this->makeUser($this->propertyId, 'admin', "pu-admin2-$tag@example.test");
        $this->ownerToken = $this->makeUser($this->propertyId, 'property_owner', "pu-owner-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "pu-desk-$tag@example.test");
        $this->otherToken = $this->makeUser($this->otherPropertyId, 'admin', "pu-other-$tag@example.test");
        $this->storeId = $this->userIdFor($this->storeToken);
        $this->adminId = $this->userIdFor($this->adminToken);
        $this->category = $this->insertRow('InventoryCategories', [
            'property_id' => $this->propertyId, 'name' => 'Stores', 'kind' => 'other',
        ]);
        $this->rice = $this->item('Rice', 10);
        $this->soda = $this->item('Soda', 20);
        $this->hanger = $this->item('Hanger', 4, ['tracking_type' => 'reusable', 'total_quantity' => 6]);
        $this->supplier = $this->insertRow('Suppliers', [
            'property_id' => $this->propertyId, 'name' => 'Metro Wholesale', 'active' => true, 'version' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function item(string $name, float $quantity, array $extra = []): int
    {
        return $this->insertRow('InventoryItems', $extra + [
            'property_id' => $this->propertyId, 'inventory_category_id' => $this->category,
            'name' => $name, 'unit' => 'pc', 'quantity' => $quantity, 'tracking_type' => 'consumable',
        ]);
    }

    private function quantity(int $itemId): float
    {
        return (float)$this->getTableLocator()->get('InventoryItems')->get($itemId)->quantity;
    }

    private function version(int $orderId): int
    {
        return (int)$this->getTableLocator()->get('PurchaseOrders')->get($orderId)->version;
    }

    private function orderStatus(int $orderId): string
    {
        return (string)$this->getTableLocator()->get('PurchaseOrders')->get($orderId)->status;
    }

    private function body(): string
    {
        return (string)$this->_response->getBody();
    }

    /**
     * A draft by `$token` (the Storekeeper by default): rice 5, soda 2.
     *
     * @param array<int, float> $lines Item id => quantity.
     */
    private function draft(?string $token = null, ?array $lines = null): int
    {
        $lines ??= [$this->rice => 5, $this->soda => 2];
        $this->callAs($token ?? $this->storeToken, 'POST', '/api/purchase-orders', [
            'supplier_id' => $this->supplier,
            'expected_on' => '2026-12-20',
            'lines' => array_map(fn($id, $q) => ['item_id' => $id, 'quantity' => $q], array_keys($lines), $lines),
        ]);
        $this->assertResponseCode(201, $this->body());

        return (int)$this->responseJson()['purchase_order']['id'];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function act(string $token, int $orderId, string $action, array $body = []): void
    {
        $this->callAs($token, 'POST', "/api/purchase-orders/$orderId/$action", $body + ['version' => $this->version($orderId)]);
    }

    /**
     * An approved order: the Storekeeper prepared and submitted it, the Manager approved it.
     *
     * @param array<int, float>|null $lines Item id => quantity.
     */
    private function approvedOrder(?array $lines = null): int
    {
        $id = $this->draft(null, $lines);
        $this->act($this->storeToken, $id, 'submit');
        $this->assertResponseOk($this->body());
        $this->act($this->adminToken, $id, 'approve');
        $this->assertResponseOk($this->body());

        return $id;
    }

    /**
     * @return array<int, int> Item id => line id.
     */
    private function lineIds(int $orderId): array
    {
        return $this->getTableLocator()->get('PurchaseOrderLines')->find()->where(['purchase_order_id' => $orderId])
            ->all()->combine('inventory_item_id', 'id')->toArray();
    }

    /**
     * @param array<int, float> $quantities Item id => quantity now.
     * @param array<string, mixed> $extra
     */
    private function receive(int $orderId, array $quantities, ?string $key = null, array $extra = [], ?string $token = null): void
    {
        $lineIds = $this->lineIds($orderId);
        $lines = [];
        foreach ($quantities as $itemId => $quantity) {
            $lines[] = ['line_id' => $lineIds[$itemId], 'quantity' => $quantity];
        }
        $this->act($token ?? $this->storeToken, $orderId, 'receive', $extra + [
            'key' => $key ?? uniqid('receipt-', true),
            'delivery_note' => 'DR-1001',
            'lines' => $lines,
        ]);
    }

    private function movementsFor(int $itemId): array
    {
        return $this->getTableLocator()->get('StockMovements')->find()
            ->where(['inventory_item_id' => $itemId, 'reference_type' => 'purchase_order_line'])->all()->toList();
    }

    /**
     * @return list<string>
     */
    private function eventTypes(int $orderId): array
    {
        return $this->getTableLocator()->get('PurchaseOrderEvents')->find()->where(['purchase_order_id' => $orderId])
            ->orderBy(['id' => 'ASC'])->all()->extract('event_type')->toList();
    }

    public function testTheStorekeeperOrdersTheManagerApprovesAndTheReceiptsPutStockIn(): void
    {
        $id = $this->draft();
        $order = $this->responseJson()['purchase_order'];
        $this->assertSame('draft', $order['status']);
        $this->assertSame('Purchase order 000001', $order['label']);
        $this->assertSame(['id' => $this->supplier, 'name' => 'Metro Wholesale'], $order['supplier']);
        $this->assertSame(2, $order['lines_total']);
        $this->assertArrayNotHasKey('price', $this->responseJson()['lines'][0], 'quantities only');

        $this->act($this->storeToken, $id, 'submit');
        $this->assertResponseOk($this->body());
        $this->act($this->adminToken, $id, 'approve', ['reason' => 'Weekly restock']);
        $this->assertResponseOk($this->body());
        $this->assertSame('approved', $this->responseJson()['purchase_order']['status']);
        $this->assertFalse($this->responseJson()['purchase_order']['self_approved']);
        $this->assertSame(10.0, $this->quantity($this->rice), 'approving moves no stock');

        $this->receive($id, [$this->rice => 3, $this->soda => 0]);
        $this->assertResponseOk($this->body());
        $this->assertSame('approved', $this->responseJson()['purchase_order']['status'], 'part-received');
        $this->assertSame(13.0, $this->quantity($this->rice));
        $this->assertSame(20.0, $this->quantity($this->soda));
        $movements = $this->movementsFor($this->rice);
        $this->assertCount(1, $movements);
        $this->assertSame('in', $movements[0]->direction);
        $this->assertSame(3.0, (float)$movements[0]->quantity);
        $this->assertSame($this->lineIds($id)[$this->rice], (int)$movements[0]->reference_id);
        $this->assertSame($this->storeId, (int)$movements[0]->receptionist_id, 'the receiver is on the movement');
        $this->assertSame('Purchase order 000001, delivery DR-1001', $movements[0]->reason);

        $this->receive($id, [$this->rice => 2, $this->soda => 2]);
        $this->assertResponseOk($this->body());
        $json = $this->responseJson();
        $this->assertSame('received', $json['purchase_order']['status']);
        $this->assertSame(2, $json['purchase_order']['lines_received']);
        $this->assertCount(2, $json['receipts']);
        $this->assertSame(15.0, $this->quantity($this->rice));
        $this->assertSame(22.0, $this->quantity($this->soda));
        $this->assertSame(
            ['created', 'submitted', 'approved', 'received', 'received'],
            $this->eventTypes($id),
        );
        $receipts = $this->getTableLocator()->get('PurchaseOrderReceipts')->find()
            ->where(['purchase_order_id' => $id])->all()->toList();
        $this->assertCount(3, $receipts, 'one receipt row per line with a quantity');
        $this->assertEquals(5.0, array_sum(array_map(
            fn($r) => (int)$r->line_id === $this->lineIds($id)[$this->rice] ? (float)$r->quantity : 0.0,
            $receipts,
        )));
    }

    public function testNumbersCountUpPerPropertyUnderTheCounter(): void
    {
        $first = $this->draft();
        $second = $this->draft();
        $orders = $this->getTableLocator()->get('PurchaseOrders');
        $this->assertSame(1, (int)$orders->get($first)->number);
        $this->assertSame(2, (int)$orders->get($second)->number);
        $otherSupplier = $this->insertRow('Suppliers', [
            'property_id' => $this->otherPropertyId, 'name' => 'Far Away', 'active' => true, 'version' => 1,
        ]);
        $otherItem = $this->insertRow('InventoryItems', [
            'property_id' => $this->otherPropertyId, 'inventory_category_id' => $this->category,
            'name' => 'Salt', 'unit' => 'kg', 'quantity' => 1,
            'tracking_type' => 'consumable',
        ]);
        $this->callAs($this->otherToken, 'POST', '/api/purchase-orders', [
            'supplier_id' => $otherSupplier, 'lines' => [['item_id' => $otherItem, 'quantity' => 1]],
        ]);
        $this->assertResponseCode(201, $this->body());
        $this->assertSame(1, $this->responseJson()['purchase_order']['number']);
    }

    public function testThePreparerNeverApprovesTheirOwnOrder(): void
    {
        // The Manager who created it.
        $id = $this->draft($this->adminToken);
        $this->act($this->adminToken, $id, 'submit');
        $this->act($this->adminToken, $id, 'approve');
        $this->assertResponseCode(403);
        $this->assertStringContainsString('You prepared this order, so someone else must approve it.', $this->body());
        $this->callAs($this->adminToken, 'GET', "/api/purchase-orders/$id");
        $this->assertFalse($this->responseJson()['purchase_order']['can_approve']);
        $this->assertSame(
            'You prepared this order, so someone else must approve it.',
            $this->responseJson()['purchase_order']['blocked_reason'],
        );
        $this->act($this->admin2Token, $id, 'approve');
        $this->assertResponseOk($this->body());
        $this->assertSame(['created', 'submitted', 'approved'], $this->eventTypes($id));
    }

    public function testAnyoneWhoEditedTheOrderIsAPreparerNotOnlyTheLastEditor(): void
    {
        // Contract P5: A edits, B edits, A tries to approve: refused.
        $id = $this->draft();
        foreach ([[$this->adminToken, 'A note'], [$this->admin2Token, 'Another note']] as [$token, $note]) {
            $this->callAs($token, 'PUT', "/api/purchase-orders/$id", ['version' => $this->version($id), 'note' => $note]);
            $this->assertResponseOk($this->body());
        }
        $this->act($this->storeToken, $id, 'submit');
        $this->assertResponseOk($this->body());
        $this->act($this->adminToken, $id, 'approve');
        $this->assertResponseCode(403);
        $this->act($this->admin2Token, $id, 'approve');
        $this->assertResponseCode(403);
        $this->act($this->ownerToken, $id, 'approve');
        $this->assertResponseOk($this->body());
    }

    public function testOnlyThePropertyOwnerTurnsTheSwitchAndThenTheSelfApprovalIsFlagged(): void
    {
        $this->callAs($this->adminToken, 'GET', '/api/purchasing-settings');
        $this->assertSame(['approval_required' => true, 'version' => null], $this->responseJson()['purchasing_settings']);
        $this->callAs($this->adminToken, 'PUT', '/api/purchasing-settings', ['approval_required' => false, 'reason' => 'x']);
        $this->assertResponseCode(403, 'the Manager does not hold the switch');
        $this->callAs($this->ownerToken, 'PUT', '/api/purchasing-settings', ['approval_required' => false]);
        $this->assertResponseCode(400, 'a reason is required');
        $this->callAs($this->ownerToken, 'PUT', '/api/purchasing-settings', [
            'approval_required' => false, 'reason' => 'One manager on duty',
        ]);
        $this->assertResponseOk($this->body());
        $change = $this->getTableLocator()->get('ConfigChanges')->find()
            ->where(['property_id' => $this->propertyId, 'entity_type' => 'purchasing_settings'])->firstOrFail();
        $this->assertSame('One manager on duty', $change->reason);

        $id = $this->draft($this->adminToken);
        $this->act($this->adminToken, $id, 'submit');
        $this->act($this->adminToken, $id, 'approve');
        $this->assertResponseOk($this->body());
        $this->assertTrue($this->responseJson()['purchase_order']['self_approved']);
        $approved = $this->getTableLocator()->get('PurchaseOrderEvents')->find()
            ->where(['purchase_order_id' => $id, 'event_type' => 'approved'])->firstOrFail();
        $this->assertTrue($approved->changes['self_approved']);
        $this->assertFalse($approved->changes['approval_required']);
    }

    public function testOverReceiptAndEmptyReceiptsAreRefusedAndRecordNothing(): void
    {
        $id = $this->approvedOrder();
        $this->receive($id, [$this->rice => 6]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('than is still due (5)', $this->body());
        $this->receive($id, [$this->rice => 0, $this->soda => 0]);
        $this->assertResponseCode(400);
        $this->receive($id, [$this->rice => 4]);
        $this->assertResponseOk($this->body());
        $this->receive($id, [$this->rice => 1.5]);
        $this->assertResponseCode(400, 'only 1 is still due');
        $this->assertSame(14.0, $this->quantity($this->rice));
        $this->assertCount(1, $this->movementsFor($this->rice));
        $this->assertSame(['created', 'submitted', 'approved', 'received'], $this->eventTypes($id));
    }

    public function testARepeatedReceiptKeyStocksOnceAndAnswersTheOrder(): void
    {
        $id = $this->approvedOrder();
        $this->receive($id, [$this->rice => 2], 'tap-1');
        $this->assertResponseOk($this->body());
        $this->assertFalse($this->responseJson()['repeat']);
        // The same tap again, with the version the client saw before (now stale).
        $this->callAs($this->storeToken, 'POST', "/api/purchase-orders/$id/receive", [
            'version' => $this->version($id) - 1,
            'key' => 'tap-1',
            'lines' => [['line_id' => $this->lineIds($id)[$this->rice], 'quantity' => 2]],
        ]);
        $this->assertResponseOk($this->body());
        $this->assertTrue($this->responseJson()['repeat']);
        $this->assertSame(12.0, $this->quantity($this->rice));
        $this->assertCount(1, $this->movementsFor($this->rice));
        $this->receive($id, [$this->rice => 2], null, ['key' => '']);
        $this->assertResponseCode(400, 'a key is required');
    }

    public function testAReusableReceiptRaisesWhatIsOwnedAndWhatIsOnTheShelf(): void
    {
        $id = $this->approvedOrder([$this->hanger => 3]);
        $this->receive($id, [$this->hanger => 3]);
        $this->assertResponseOk($this->body());
        $hanger = $this->getTableLocator()->get('InventoryItems')->get($this->hanger);
        $this->assertSame(7.0, (float)$hanger->quantity);
        $this->assertSame(9.0, (float)$hanger->total_quantity);
    }

    public function testCancelIsOnlyBeforeAnyReceiptAndCloseEndsAnOrderShortWithAReason(): void
    {
        $cancelled = $this->approvedOrder();
        $this->act($this->adminToken, $cancelled, 'cancel');
        $this->assertResponseCode(400, 'a reason is required');
        $this->act($this->adminToken, $cancelled, 'cancel', ['reason' => 'Supplier out of stock']);
        $this->assertResponseOk($this->body());
        $this->assertSame('cancelled', $this->orderStatus($cancelled));

        $id = $this->approvedOrder();
        $this->act($this->adminToken, $id, 'close', ['reason' => 'Nothing came']);
        $this->assertResponseCode(400, 'nothing received: cancel instead');
        $this->receive($id, [$this->rice => 5]);
        $this->act($this->adminToken, $id, 'cancel', ['reason' => 'Too late']);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('close it short instead', $this->body());
        $this->act($this->storeToken, $id, 'close', ['reason' => 'Soda discontinued']);
        $this->assertResponseCode(403, 'the Storekeeper cannot close');
        $this->act($this->adminToken, $id, 'close', ['reason' => 'Soda discontinued']);
        $this->assertResponseOk($this->body());
        $this->assertSame('closed', $this->orderStatus($id));
        $closed = $this->getTableLocator()->get('PurchaseOrderEvents')->find()
            ->where(['purchase_order_id' => $id, 'event_type' => 'closed_short'])->firstOrFail();
        $this->assertSame('Soda discontinued', $closed->reason);
        $this->assertSame(2.0, (float)$closed->changes['short'][0]['short']);
        $this->receive($id, [$this->soda => 1]);
        $this->assertResponseCode(400, 'a closed order takes nothing more');
    }

    public function testALineWhoseItemWasDeletedIsMarkedUnavailableAndTheRestIsReceived(): void
    {
        $id = $this->approvedOrder();
        $this->getTableLocator()->get('InventoryItems')->updateAll(['deleted_at' => new DateTime()], ['id' => $this->soda]);
        $this->receive($id, [$this->rice => 5, $this->soda => 2]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('mark its line unavailable', $this->body());
        $this->assertSame(10.0, $this->quantity($this->rice), 'the whole receipt rolled back');

        $lines = $this->lineIds($id);
        $this->act($this->storeToken, $id, 'receive', [
            'key' => 'with-mark',
            'lines' => [
                ['line_id' => $lines[$this->rice], 'quantity' => 5],
                ['line_id' => $lines[$this->soda], 'quantity' => 0, 'unavailable_reason' => 'Item retired'],
            ],
        ]);
        $this->assertResponseOk($this->body());
        $this->assertSame(15.0, $this->quantity($this->rice));
        $this->assertSame('approved', $this->orderStatus($id), 'a short order is closed by a person');
        $this->assertSame('Item retired', $this->getTableLocator()->get('PurchaseOrderLines')->get($lines[$this->soda])->unavailable_reason);
        $this->act($this->adminToken, $id, 'close', ['reason' => 'Soda retired']);
        $this->assertResponseOk($this->body());
    }

    public function testALiveLineCannotBeMarkedUnavailable(): void
    {
        $id = $this->approvedOrder();
        $this->act($this->storeToken, $id, 'receive', [
            'key' => 'mark-live',
            'lines' => [['line_id' => $this->lineIds($id)[$this->rice], 'quantity' => 0, 'unavailable_reason' => 'x']],
        ]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('can still be stocked', $this->body());
    }

    public function testRecallRejectAndCopy(): void
    {
        $id = $this->draft();
        $this->act($this->storeToken, $id, 'submit');
        $this->act($this->adminToken, $id, 'recall');
        $this->assertResponseCode(403, 'only the submitter recalls');
        $this->act($this->storeToken, $id, 'recall');
        $this->assertResponseOk($this->body());
        $this->assertSame('draft', $this->orderStatus($id));
        $this->callAs($this->storeToken, 'PUT', "/api/purchase-orders/$id", [
            'version' => $this->version($id),
            'lines' => [['item_id' => $this->rice, 'quantity' => 8]],
        ]);
        $this->assertResponseOk($this->body());
        $this->assertCount(1, $this->responseJson()['lines']);
        $this->act($this->storeToken, $id, 'submit');
        $this->callAs($this->storeToken, 'PUT', "/api/purchase-orders/$id", ['version' => $this->version($id), 'note' => 'x']);
        $this->assertResponseCode(400, 'a submitted order is not edited');

        $this->act($this->adminToken, $id, 'reject');
        $this->assertResponseCode(400, 'a reason is required');
        $this->act($this->adminToken, $id, 'reject', ['reason' => 'Too much rice']);
        $this->assertResponseOk($this->body());
        $this->assertSame('rejected', $this->orderStatus($id));
        $this->act($this->adminToken, $id, 'submit');
        $this->assertResponseCode(400, 'a rejected order is never reopened');

        $this->callAs($this->storeToken, 'POST', "/api/purchase-orders/$id/copy");
        $this->assertResponseCode(201, $this->body());
        $copy = $this->responseJson();
        $this->assertSame('draft', $copy['purchase_order']['status']);
        $this->assertSame($id, $copy['purchase_order']['copied_from_id']);
        $this->assertEquals(8, $copy['lines'][0]['quantity_ordered']);
        $created = $this->getTableLocator()->get('PurchaseOrderEvents')->find()
            ->where(['purchase_order_id' => $copy['purchase_order']['id'], 'event_type' => 'created'])->firstOrFail();
        $this->assertSame($id, $created->changes['copied_from']['id']);
        $this->assertSame(
            ['created', 'submitted', 'recalled', 'edited', 'submitted', 'rejected'],
            $this->eventTypes($id),
        );
    }

    public function testAStaleOrRepeatedStepIsRefusedAndRecordsNothing(): void
    {
        $id = $this->draft();
        $this->act($this->storeToken, $id, 'submit');
        $stale = $this->version($id);
        $this->act($this->adminToken, $id, 'approve');
        $this->assertResponseOk($this->body());
        $this->callAs($this->admin2Token, 'POST', "/api/purchase-orders/$id/approve", ['version' => $stale]);
        $this->assertResponseCode(409);
        $this->act($this->admin2Token, $id, 'approve');
        $this->assertResponseCode(400, 'already approved');
        $this->assertSame(['created', 'submitted', 'approved'], $this->eventTypes($id));
    }

    public function testReceivingTakesTheOrderLockAndWaitsForAnotherRequestHoldingIt(): void
    {
        $id = $this->approvedOrder();
        $this->whileAnotherHolds(
            [['SELECT id FROM purchase_orders WHERE id = ? FOR UPDATE', [$id]]],
            function () use ($id): void {
                $this->receive($id, [$this->rice => 1]);
            },
        );
        $this->assertResponseOk($this->body());
        $this->assertSame(11.0, $this->quantity($this->rice));
    }

    public function testOrdersTakeOnlyLiveItemsAndActiveSuppliersOfTheProperty(): void
    {
        $otherItem = $this->insertRow('InventoryItems', [
            'property_id' => $this->otherPropertyId, 'inventory_category_id' => $this->category,
            'name' => 'Salt', 'unit' => 'kg', 'quantity' => 1,
            'tracking_type' => 'consumable',
        ]);
        $cases = [
            [['supplier_id' => $this->supplier, 'lines' => [['item_id' => $otherItem, 'quantity' => 1]]], 'not an item of this property'],
            [['supplier_id' => $this->supplier, 'lines' => [['item_id' => $this->rice, 'quantity' => 0]]], 'above 0'],
            [['supplier_id' => $this->supplier, 'lines' => [['item_id' => $this->rice, 'quantity' => 1], ['item_id' => $this->rice, 'quantity' => 2]]], 'twice'],
            [['supplier_id' => 999999999, 'lines' => []], 'not a supplier of this property'],
        ];
        foreach ($cases as [$body, $message]) {
            $this->callAs($this->storeToken, 'POST', '/api/purchase-orders', $body);
            $this->assertResponseCode(400, $message);
            $this->assertStringContainsString($message, $this->body());
        }
        $this->getTableLocator()->get('Suppliers')->updateAll(['active' => false], ['id' => $this->supplier]);
        $this->callAs($this->storeToken, 'POST', '/api/purchase-orders', [
            'supplier_id' => $this->supplier, 'lines' => [['item_id' => $this->rice, 'quantity' => 1]],
        ]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('inactive', $this->body());
    }

    public function testSuppliersAreAuditedConfigurationAndKeptOnceOrdered(): void
    {
        $this->callAs($this->storeToken, 'POST', '/api/suppliers', ['name' => 'Fresh Farms']);
        $this->assertResponseCode(403, 'the Storekeeper does not manage suppliers');
        $this->callAs($this->adminToken, 'POST', '/api/suppliers', [
            'name' => 'Fresh Farms', 'contact_person' => 'Ana Cruz', 'phone' => '0917 000 0000', 'email' => 'ana@farms.test',
        ]);
        $this->assertResponseCode(201, $this->body());
        $fresh = (int)$this->responseJson()['supplier']['id'];
        $this->callAs($this->adminToken, 'POST', '/api/suppliers', ['name' => 'Fresh Farms']);
        $this->assertResponseCode(400, 'one name per property');
        $this->callAs($this->adminToken, 'POST', '/api/suppliers', ['name' => 'Bad', 'email' => 'not-an-email']);
        $this->assertResponseCode(422);

        $this->callAs($this->adminToken, 'PUT', "/api/suppliers/$fresh", ['version' => 1, 'phone' => '0918 111 1111']);
        $this->assertResponseOk($this->body());
        $this->assertSame(2, $this->responseJson()['supplier']['version']);
        $this->callAs($this->adminToken, 'PUT', "/api/suppliers/$fresh", ['version' => 1, 'phone' => '0919']);
        $this->assertResponseCode(409);
        $changes = $this->getTableLocator()->get('ConfigChanges')->find()
            ->where(['entity_type' => 'supplier', 'entity_id' => $fresh])->all()->extract('event_type')->toList();
        $this->assertCount(2, $changes, 'created and updated, each a config change');

        // Ordered once: it stays on record, deactivated with its contact details (Q8).
        $this->draft();
        $this->callAs($this->adminToken, 'DELETE', "/api/suppliers/{$this->supplier}", []);
        $this->assertResponseCode(400, 'a reason is required');
        $this->callAs($this->adminToken, 'DELETE', "/api/suppliers/{$this->supplier}", ['reason' => 'Closed down']);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('deactivate it instead', $this->body());
        $this->callAs($this->adminToken, 'PUT', "/api/suppliers/{$this->supplier}", ['version' => 1, 'active' => false]);
        $this->assertResponseOk($this->body());
        $this->callAs($this->storeToken, 'GET', '/api/suppliers');
        $listed = array_column($this->responseJson()['suppliers'], null, 'id');
        $this->assertFalse($listed[$this->supplier]['active']);
        $this->assertSame(1, $listed[$this->supplier]['order_count']);
        $this->callAs($this->storeToken, 'GET', '/api/suppliers?active=1');
        $this->assertSame([$fresh], array_column($this->responseJson()['suppliers'], 'id'));

        // Never ordered: soft-deleted, with the reason.
        $this->callAs($this->adminToken, 'DELETE', "/api/suppliers/$fresh", ['reason' => 'Duplicate']);
        $this->assertResponseOk($this->body());
        $this->assertNotNull($this->getTableLocator()->get('Suppliers')->find('all', withDeleted: true)->where(['id' => $fresh])->firstOrFail()->deleted_at);
    }

    public function testNobodyReachesAnotherHotelsOrdersOrSuppliers(): void
    {
        $id = $this->approvedOrder();
        foreach (
            [
                ['GET', "/api/purchase-orders/$id", []],
                ['GET', "/api/purchase-orders/$id/history", []],
                ['PUT', "/api/purchase-orders/$id", ['version' => 1, 'note' => 'x']],
                ['POST', "/api/purchase-orders/$id/submit", ['version' => 1]],
                ['POST', "/api/purchase-orders/$id/recall", ['version' => 1]],
                ['POST', "/api/purchase-orders/$id/approve", ['version' => 1]],
                ['POST', "/api/purchase-orders/$id/reject", ['version' => 1, 'reason' => 'x']],
                ['POST', "/api/purchase-orders/$id/cancel", ['version' => 1, 'reason' => 'x']],
                ['POST', "/api/purchase-orders/$id/close", ['version' => 1, 'reason' => 'x']],
                ['POST', "/api/purchase-orders/$id/copy", []],
                ['POST', "/api/purchase-orders/$id/receive", ['version' => 1, 'key' => 'k', 'lines' => [['line_id' => 1, 'quantity' => 1]]]],
                ['PUT', "/api/suppliers/{$this->supplier}", ['version' => 1, 'name' => 'Mine now']],
                ['DELETE', "/api/suppliers/{$this->supplier}", ['reason' => 'x']],
            ] as [$method, $url, $body]
        ) {
            $this->callAs($this->otherToken, $method, $url, $body);
            $this->assertResponseCode(404, "$method $url");
        }
        $this->callAs($this->otherToken, 'GET', '/api/purchase-orders');
        $this->assertSame([], $this->responseJson()['purchase_orders']);
        $this->callAs($this->otherToken, 'GET', '/api/suppliers');
        $this->assertSame([], $this->responseJson()['suppliers']);
        $this->assertSame(10.0, $this->quantity($this->rice));
    }

    public function testWhoMayDoWhat(): void
    {
        $id = $this->draft();
        foreach ([['GET', '/api/purchase-orders'], ['GET', "/api/purchase-orders/$id"], ['GET', '/api/suppliers']] as [$method, $url]) {
            $this->callAs($this->deskToken, $method, $url);
            $this->assertResponseCode(403, "Front Desk: $method $url");
        }
        $this->act($this->storeToken, $id, 'submit');
        $this->act($this->storeToken, $id, 'reject', ['reason' => 'x']);
        $this->assertResponseCode(403, 'the Storekeeper does not approve');
        $this->callAs($this->storeToken, 'GET', "/api/purchase-orders/$id/history");
        $this->assertResponseCode(403, 'the history is for Managers');
        $this->act($this->storeToken, $id, 'cancel', ['reason' => 'x']);
        $this->assertResponseCode(403);
    }

    public function testAHotelPastItsSubscriptionCanLookButNotReceive(): void
    {
        $id = $this->approvedOrder();
        $this->usePhase(Subscription::MODE_READ_ONLY);
        $this->getTableLocator()->get('Properties')->updateAll(
            ['subscription_expires_at' => BusinessTime::today()->subDays(10)->format('Y-m-d')],
            ['id' => $this->propertyId],
        );
        $this->callAs($this->adminToken, 'GET', "/api/purchase-orders/$id");
        $this->assertResponseOk();
        $this->receive($id, [$this->rice => 1], null, [], $this->adminToken);
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'POST', '/api/purchase-orders', ['supplier_id' => $this->supplier, 'lines' => []]);
        $this->assertResponseCode(403);
        $this->assertSame([], $this->movementsFor($this->rice));
    }

    public function testOperationsShowsTheCountsAndTheFeedShowsDecisionsAndReceipts(): void
    {
        $waiting = $this->draft();
        $this->act($this->storeToken, $waiting, 'submit');
        $id = $this->approvedOrder();
        $this->callAs($this->adminToken, 'GET', '/api/operations/today');
        $attention = $this->responseJson()['operations']['attention'];
        $this->assertSame(1, $attention['orders_to_approve']);
        $this->assertSame(['count' => 1, 'oldest_expected_on' => '2026-12-20'], $attention['orders_awaiting_delivery']);
        $this->callAs($this->deskToken, 'GET', '/api/operations/today');
        $attention = $this->responseJson()['operations']['attention'];
        $this->assertNull($attention['orders_to_approve']);
        $this->assertNull($attention['orders_awaiting_delivery']);

        $this->receive($id, [$this->rice => 5]);
        $this->callAs($this->adminToken, 'GET', '/api/operations/activity');
        $this->assertResponseOk($this->body());
        $lines = array_values(array_filter(
            $this->responseJson()['activity'],
            fn($e) => $e['type'] === 'purchase_order',
        ));
        $this->assertSame(['received', 'approved'], array_column($lines, 'event'), 'created and submitted stay out');
        $this->assertSame('Purchase order 000002', $lines[0]['label']);
        $this->assertSame('Metro Wholesale', $lines[0]['supplier']);
        $this->assertSame(2, $lines[0]['lines_total']);
        $this->assertSame(1, $lines[0]['lines_received']);
    }

    public function testTheHistoryNamesWhoDidEachStepAndWhy(): void
    {
        $id = $this->draft();
        $this->act($this->storeToken, $id, 'submit');
        $this->act($this->adminToken, $id, 'reject', ['reason' => 'Wrong supplier']);
        $this->callAs($this->adminToken, 'GET', "/api/purchase-orders/$id/history");
        $this->assertResponseOk($this->body());
        $history = $this->responseJson()['history'];
        $this->assertSame(['rejected', 'submitted', 'created'], array_column($history, 'event'));
        $this->assertSame('Wrong supplier', $history[0]['reason']);
        $this->assertSame($this->adminId, $history[0]['actor_id']);
        $this->assertSame('Manager', $history[0]['actor_role_name']);
        $this->assertNotEmpty($history[0]['request_id']);
    }

    public function testNoPurchasingCodeWritesAQuantity(): void
    {
        // P10: stock changes only through StockMovementsTable::record().
        $files = [
            ROOT . '/src/Controller/Api/PurchaseOrdersController.php',
            ROOT . '/src/Controller/Api/SuppliersController.php',
            ROOT . '/src/Controller/Api/PurchasingSettingsController.php',
            ROOT . '/src/Model/Table/PurchaseOrdersTable.php',
            ROOT . '/src/Model/Table/PurchaseOrderLinesTable.php',
            ROOT . '/src/Model/Table/PurchaseOrderReceiptsTable.php',
        ];
        foreach ($files as $file) {
            $code = (string)file_get_contents($file);
            // No write to an item: neither a save nor an update of inventory_items, nor a quantity set on one.
            $this->assertDoesNotMatchRegularExpression(
                "/InventoryItems'\)->(save|saveOrFail|updateAll|updateQuery|patchEntity)\b/",
                $code,
                basename($file),
            );
            $this->assertDoesNotMatchRegularExpression("/\\\$item->(set|patch)\(/", $code, basename($file));
            $this->assertStringNotContainsString('UPDATE inventory_items', $code, basename($file));
            $this->assertStringNotContainsString("->set('quantity'", $code, basename($file));
        }
    }
}
