<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Request keys on POS sales and manual stock movements (UI-016): the same key
 * is taken once per property, and a repeat records nothing.
 */
class RequestKeysApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private string $token;
    private int $itemId;
    private int $menuId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->propertyId = $this->createProperty('Once Only Inn');
        $this->token = $this->makeUser($this->propertyId, 'admin', 'once-' . uniqid() . '@example.test');
        [$this->itemId, $this->menuId] = $this->stocked($this->propertyId);
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    /**
     * A stock item with 10 on the shelf and a menu item that uses one.
     *
     * @return array{0: int, 1: int}
     */
    private function stocked(int $propertyId): array
    {
        $category = $this->insertRow('InventoryCategories', [
            'property_id' => $propertyId, 'name' => 'Drinks', 'kind' => 'food_stock',
        ]);
        $item = $this->insertRow('InventoryItems', [
            'property_id' => $propertyId, 'inventory_category_id' => $category, 'name' => 'Cola',
            'unit' => 'can', 'quantity' => 10, 'total_quantity' => 10, 'tracking_type' => 'consumable',
        ]);
        $menu = $this->insertRow('FoodMenuItems', [
            'property_id' => $propertyId, 'name' => 'Cola', 'price' => 50, 'type' => 'food',
            'inventory_item_id' => $item, 'is_available' => true,
        ]);

        return [$item, $menu];
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function order(array $extra = [], ?int $menuId = null, ?string $token = null): void
    {
        $this->callAs($token ?? $this->token, 'POST', '/api/food-orders', $extra + [
            'items' => [['food_menu_item_id' => $menuId ?? $this->menuId, 'quantity' => 2]],
            'payment_status' => 'paid', 'payment_method' => 'cash',
        ]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function move(array $extra = []): void
    {
        $this->callAs($this->token, 'POST', '/api/stock-movements', $extra + [
            'inventory_item_id' => $this->itemId, 'direction' => 'out', 'quantity' => 3,
        ]);
    }

    private function rows(string $table): int
    {
        return $this->getTableLocator()->get($table)->find()->where(['property_id' => $this->propertyId])->count();
    }

    private function onShelf(): float
    {
        return (float)$this->getTableLocator()->get('InventoryItems')->get($this->itemId)->quantity;
    }

    public function testARepeatedOrderRecordsNothing(): void
    {
        $this->order(['request_key' => 'sale-1']);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $this->assertArrayNotHasKey('request_key', $this->responseJson()['order'] ?? []);
        $before = [$this->rows('FoodOrders'), $this->rows('FoodOrderEvents'), $this->rows('StockMovements'), $this->onShelf()];

        $this->order(['request_key' => 'sale-1']);
        $this->assertResponseCode(409);
        $this->assertSame(
            $before,
            [$this->rows('FoodOrders'), $this->rows('FoodOrderEvents'), $this->rows('StockMovements'), $this->onShelf()],
        );

        // A new key is a new order; no key at all still works, twice.
        $this->order(['request_key' => 'sale-2']);
        $this->assertResponseCode(201);
        $this->order();
        $this->order();
        $this->assertResponseCode(201);
        $this->assertSame(4, $this->rows('FoodOrders'));
        foreach (['', str_repeat('k', 65), 12] as $bad) {
            $this->order(['request_key' => $bad]);
            $this->assertResponseCode(400);
        }
        $this->assertSame(4, $this->rows('FoodOrders'));
    }

    public function testARefusedOrderKeepsNoKeyAndAnotherPropertyHasItsOwn(): void
    {
        $this->order(['request_key' => 'k', 'items' => [['food_menu_item_id' => $this->menuId, 'quantity' => 99]]]);
        $this->assertResponseCode(400, 'not enough stock');
        $this->order(['request_key' => 'k']);
        $this->assertResponseCode(201, 'the corrected retry goes through');

        $other = $this->createProperty('Other Once Inn');
        $otherToken = $this->makeUser($other, 'admin', 'once-other-' . uniqid() . '@example.test');
        [, $otherMenu] = $this->stocked($other);
        $this->order(['request_key' => 'k'], $otherMenu, $otherToken);
        $this->assertResponseCode(201);
    }

    public function testARetryIsARepeatEvenWhenItWouldNowBeRefused(): void
    {
        $this->move(['request_key' => 'last', 'quantity' => 10]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $this->move(['request_key' => 'last', 'quantity' => 10]);
        $this->assertResponseCode(409, 'the first copy took the last units');
        $this->assertSame(0.0, $this->onShelf());

        $guest = $this->insertRow('Guests', ['property_id' => $this->propertyId, 'full_name' => 'Gone Home']);
        $stay = $this->insertRow('Reservations', [
            'property_id' => $this->propertyId, 'guest_id' => $guest, 'status' => 'checked_in',
            'check_in' => '2026-01-01', 'check_out' => '2026-01-02', 'source' => 'walk_in',
        ]);
        $order = [
            'request_key' => 'room-1', 'payment_status' => 'charge_to_room', 'guest_id' => $guest,
            'items' => [['description' => 'Late snack', 'price' => 100, 'quantity' => 1]],
        ];
        $this->order($order);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $this->getTableLocator()->get('Reservations')->updateAll(['status' => 'checked_out'], ['id' => $stay]);
        $this->order($order);
        $this->assertResponseCode(409, 'the guest has checked out since');
        $this->assertSame(1, $this->rows('FoodOrders'));
    }

    public function testARepeatedNewItemAddsNoSecondItemOrStock(): void
    {
        $category = (int)$this->getTableLocator()->get('InventoryItems')->get($this->itemId)->inventory_category_id;
        $create = function (array $extra) use ($category): void {
            $this->callAs($this->token, 'POST', '/api/inventory-items', $extra + [
                'inventory_category_id' => $category, 'name' => 'Water', 'unit' => 'bottle', 'quantity' => 24,
            ]);
        };
        $counts = fn(): array => [
            $this->rows('InventoryItems'), $this->rows('StockMovements'),
            $this->rows('ConfigChanges'), $this->rows('ActivityIndex'),
        ];

        $create(['request_key' => 'item-1', 'name' => '']);
        $this->assertResponseCode(422, 'a refused create keeps no key');
        $create(['request_key' => 'item-1']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertArrayNotHasKey('request_key', $this->responseJson()['item']);
        $before = $counts();

        $create(['request_key' => 'item-1']);
        $this->assertResponseCode(409);
        $this->assertSame($before, $counts(), 'a repeat records nothing');

        $create(['request_key' => 'item-2']);
        $this->assertResponseOk();
        $create([]);
        $create([]);
        $this->assertResponseOk();
        $this->assertSame($before[0] + 3, $this->rows('InventoryItems'));
        $create(['request_key' => str_repeat('k', 65)]);
        $this->assertResponseCode(400);
    }

    public function testARepeatedStockMovementMovesNothing(): void
    {
        $this->move(['request_key' => 'move-1']);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $this->assertSame(7.0, $this->onShelf());
        $rows = $this->rows('StockMovements');

        $this->move(['request_key' => 'move-1']);
        $this->assertResponseCode(409);
        $this->move(['request_key' => 'move-1', 'direction' => 'in', 'quantity' => 1]);
        $this->assertResponseCode(409, 'the key, not the content, is what repeats');
        $this->assertSame(7.0, $this->onShelf());
        $this->assertSame($rows, $this->rows('StockMovements'));

        $this->move(['request_key' => 'move-2']);
        $this->assertResponseCode(201);
        $this->assertSame(4.0, $this->onShelf());
    }
}
