<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * The stock-movement arithmetic (`StockMovementsTable::record()`, reached
 * through `POST /api/stock-movements`): consumables go in and out and never
 * below zero; a reusable item's `quantity` is what is on the shelf and
 * `total_quantity` what is owned, so issuing and returning move only the
 * shelf (a return may not exceed the owned total), while acquiring and
 * retiring (`affects_total`) move both; a refused movement changes nothing
 * and records nothing; the ledger line carries the quantity after.
 * Closes the "stock-movement arithmetic" gap named in CLAUDE.md.
 */
class StockMovementArithmeticApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private int $otherPropertyId;
    private int $categoryId;
    private string $adminToken;
    private string $deskToken;
    private string $otherAdminToken;
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Stock Arithmetic Inn');
        $this->otherPropertyId = $this->createProperty('Other Stock Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "sm-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "sm-desk-$tag@example.test");
        $this->otherAdminToken = $this->makeUser($this->otherPropertyId, 'admin', "sm-other-$tag@example.test");
        $this->adminId = $this->userIdFor($this->adminToken);
        $this->categoryId = $this->insertRow('InventoryCategories', [
            'property_id' => $this->propertyId, 'name' => 'Pantry', 'kind' => 'food_stock',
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
    private function item(string $type, float $quantity, ?float $total = null, array $extra = []): int
    {
        return $this->insertRow('InventoryItems', [
            'property_id' => $this->propertyId, 'inventory_category_id' => $this->categoryId,
            'name' => "Item $type " . uniqid(), 'unit' => 'pc', 'quantity' => $quantity,
            'total_quantity' => $total ?? $quantity, 'tracking_type' => $type,
        ] + $extra);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function move(int $itemId, string $direction, float $quantity, array $extra = [], ?string $token = null): void
    {
        $this->callAs($token ?? $this->adminToken, 'POST', '/api/stock-movements', [
            'inventory_item_id' => $itemId, 'direction' => $direction, 'quantity' => $quantity,
        ] + $extra);
    }

    /**
     * @return array{quantity: float, total: float}
     */
    private function stock(int $itemId): array
    {
        $item = $this->getTableLocator()->get('InventoryItems')->get($itemId);

        return ['quantity' => (float)$item->quantity, 'total' => (float)$item->total_quantity];
    }

    private function movementCount(int $itemId): int
    {
        return $this->getTableLocator()->get('StockMovements')->find()
            ->where(['inventory_item_id' => $itemId])->count();
    }

    public function testAConsumableGoesInAndOutAndTheAnswerShowsTheNewQuantity(): void
    {
        $id = $this->item('consumable', 10);

        $this->move($id, 'out', 3.5, ['reason' => 'Breakfast']);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $json = $this->responseJson();
        $this->assertSame(6.5, (float)$json['item']['quantity']);
        $this->assertSame('out', $json['movement']['direction']);
        $this->assertSame(6.5, $this->stock($id)['quantity']);

        $this->move($id, 'in', 4);
        $this->assertResponseCode(201);
        $this->assertSame(10.5, $this->stock($id)['quantity']);
        $this->assertSame($this->adminId, (int)$this->getTableLocator()->get('InventoryItems')->get($id)->last_receptionist_id);
        $this->assertSame(2, $this->movementCount($id));
    }

    public function testAConsumableCanBeEmptiedExactlyButNeverBelowZero(): void
    {
        $id = $this->item('consumable', 5);

        $this->move($id, 'out', 5);
        $this->assertResponseCode(201);
        $this->assertSame(0.0, $this->stock($id)['quantity']);

        $before = $this->movementCount($id);
        $this->move($id, 'out', 0.01);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('Insufficient stock', (string)$this->_response->getBody());
        $this->assertSame(0.0, $this->stock($id)['quantity']);
        $this->assertSame($before, $this->movementCount($id), 'a refused movement records nothing');
    }

    public function testTheMovementLedgerLineCarriesTheQuantityAfter(): void
    {
        $id = $this->item('consumable', 8);
        $this->move($id, 'out', 3, ['reason' => 'Event']);
        $this->assertResponseCode(201);

        $movement = $this->getTableLocator()->get('StockMovements')->find()
            ->where(['inventory_item_id' => $id])->firstOrFail();
        $event = $this->getTableLocator()->get('ActivityIndex')->find()
            ->where(['property_id' => $this->propertyId, 'event_table' => 'stock_movements', 'event_id' => $movement->id])
            ->firstOrFail();
        $this->assertSame('moved_out', $event->event_type);
        $this->assertSame(5.0, (float)$movement->snapshot['quantity_after']);
        $this->assertSame('Event', $movement->reason);
    }

    public function testAReusableItemIssuedAndReturnedMovesOnlyTheShelf(): void
    {
        // Ten owned, all on the shelf.
        $id = $this->item('reusable', 10, 10);

        $this->move($id, 'out', 4);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $this->assertSame(['quantity' => 6.0, 'total' => 10.0], $this->stock($id), 'issuing leaves what is owned');

        $this->move($id, 'in', 3);
        $this->assertResponseCode(201);
        $this->assertSame(['quantity' => 9.0, 'total' => 10.0], $this->stock($id));

        $this->move($id, 'in', 1);
        $this->assertResponseCode(201);
        $this->assertSame(['quantity' => 10.0, 'total' => 10.0], $this->stock($id), 'everything back is allowed');
    }

    public function testAReusableItemCannotComeBackInGreaterNumbersThanOwned(): void
    {
        $id = $this->item('reusable', 7, 10);
        $before = $this->movementCount($id);

        $this->move($id, 'in', 4);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('more than the total owned', (string)$this->_response->getBody());
        $this->assertSame(['quantity' => 7.0, 'total' => 10.0], $this->stock($id));
        $this->assertSame($before, $this->movementCount($id));

        $this->move($id, 'in', 3);
        $this->assertResponseCode(201, 'up to the owned total is fine');
        $this->assertSame(['quantity' => 10.0, 'total' => 10.0], $this->stock($id));
    }

    public function testAcquiringAndRetiringReusableUnitsMoveBothTheShelfAndWhatIsOwned(): void
    {
        $id = $this->item('reusable', 6, 10);

        $this->move($id, 'in', 5, ['affects_total' => true, 'reason' => 'New towels']);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $this->assertSame(['quantity' => 11.0, 'total' => 15.0], $this->stock($id), 'acquiring raises both');

        $this->move($id, 'out', 2, ['affects_total' => true, 'reason' => 'Worn out']);
        $this->assertResponseCode(201);
        $this->assertSame(['quantity' => 9.0, 'total' => 13.0], $this->stock($id), 'retiring lowers both');
        $this->assertSame(2, $this->movementCount($id));
    }

    public function testRetiringMoreThanIsOnTheShelfOrOwnedIsRefusedAndChangesNothing(): void
    {
        // Three on the shelf, ten owned: seven are out with guests.
        $id = $this->item('reusable', 3, 10);

        $this->move($id, 'out', 4, ['affects_total' => true]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('Insufficient stock', (string)$this->_response->getBody());
        $this->assertSame(['quantity' => 3.0, 'total' => 10.0], $this->stock($id), 'cannot retire what is not on the shelf');

        $this->move($id, 'out', 4);
        $this->assertResponseCode(400, 'nor issue more than the shelf holds');
        $this->assertSame(0, $this->movementCount($id));
    }

    public function testAConsumableIgnoresTheOwnedTotalFlag(): void
    {
        $id = $this->item('consumable', 10, 10);
        $this->move($id, 'out', 2, ['affects_total' => true]);
        $this->assertResponseCode(201);
        $this->assertSame(8.0, $this->stock($id)['quantity']);
        $this->assertSame(10.0, $this->stock($id)['total'], 'only reusable items track what is owned');
    }

    public function testBadInputIsRefusedBeforeAnythingMoves(): void
    {
        $id = $this->item('consumable', 10);

        $cases = [
            ['inventory_item_id' => 0, 'direction' => 'out', 'quantity' => 1],
            ['inventory_item_id' => $id, 'direction' => 'out', 'quantity' => 0],
            ['inventory_item_id' => $id, 'direction' => 'out', 'quantity' => -2],
            ['inventory_item_id' => $id, 'direction' => 'sideways', 'quantity' => 1],
            ['inventory_item_id' => $id, 'direction' => '', 'quantity' => 1],
        ];
        foreach ($cases as $i => $body) {
            $this->callAs($this->adminToken, 'POST', '/api/stock-movements', $body);
            $this->assertResponseCode(400, "case $i: " . (string)$this->_response->getBody());
        }
        $this->assertSame(10.0, $this->stock($id)['quantity']);
        $this->assertSame(0, $this->movementCount($id));
    }

    public function testOnlyAManagerMovesStockByHandAndOnlyAtTheirOwnProperty(): void
    {
        $id = $this->item('consumable', 10);

        $this->move($id, 'out', 1, [], $this->deskToken);
        $this->assertResponseCode(403, 'Front Desk does not move stock by hand');
        $this->move($id, 'out', 1, [], $this->otherAdminToken);
        $this->assertResponseCode(404, 'another hotel never sees the item');
        $this->assertSame(10.0, $this->stock($id)['quantity']);
        $this->assertSame(0, $this->movementCount($id));
    }

    public function testARepeatedRequestKeyIsRefusedAndMovesStockOnce(): void
    {
        $id = $this->item('consumable', 10);

        $this->move($id, 'out', 4, ['request_key' => 'same-click-1']);
        $this->assertResponseCode(201);
        $this->move($id, 'out', 4, ['request_key' => 'same-click-1']);
        $this->assertResponseCode(409);
        $this->assertSame(6.0, $this->stock($id)['quantity'], 'the second copy took nothing');
        $this->assertSame(1, $this->movementCount($id));
    }
}
