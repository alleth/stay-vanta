<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * UI-009: the stock alerts on Operations are clickable, so the item list can
 * be filtered the way Operations counts them (`stock=out|low`) and Operations
 * says each item's tracking type. Another property's items never show.
 */
class StockFilterApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private int $otherPropertyId;
    private string $adminToken;
    private string $otherToken;
    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Stock Inn');
        $this->otherPropertyId = $this->createProperty('Other Stock Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "stock-admin-$tag@example.test");
        $this->otherToken = $this->makeUser($this->otherPropertyId, 'admin', "stock-other-$tag@example.test");
        $this->categoryId = $this->insertRow('InventoryCategories', [
            'property_id' => $this->propertyId, 'name' => 'Stock', 'kind' => 'linen',
        ]);
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    private function item(string $name, float $qty, float $reorder, string $type = 'consumable', ?int $parent = null, ?int $property = null): int
    {
        return $this->insertRow('InventoryItems', [
            'property_id' => $property ?? $this->propertyId, 'inventory_category_id' => $this->categoryId,
            'name' => $name, 'unit' => 'pc', 'quantity' => $qty, 'reorder_level' => $reorder,
            'tracking_type' => $type, 'parent_id' => $parent,
        ]);
    }

    /**
     * @return list<string>
     */
    private function names(string $query, ?string $token = null): array
    {
        $this->callAs($token ?? $this->adminToken, 'GET', '/api/inventory-items' . $query);
        $this->assertResponseOk((string)$this->_response->getBody());
        $body = json_decode((string)$this->_response->getBody(), true);
        $names = array_column($body['items'], 'name');
        sort($names);

        return $names;
    }

    public function testStockFiltersMatchWhatOperationsCounts(): void
    {
        $this->item('Plenty', 50, 10);
        $this->item('Low', 5, 10);
        $this->item('Edge', 10, 10);
        $this->item('Gone', 0, 10, 'reusable');
        $parent = $this->item('Container', 0, 10);
        $this->item('Child', 0, 5, 'consumable', $parent);
        $this->item('Theirs', 0, 10, 'consumable', null, $this->otherPropertyId);

        $this->assertSame(['Child', 'Gone'], $this->names('?stock=out'));
        $this->assertSame(['Edge', 'Low'], $this->names('?stock=low'));
        $this->assertSame(['Gone'], $this->names('?stock=out&tracking_type=reusable'));

        $this->callAs($this->adminToken, 'GET', '/api/operations/today');
        $inventory = json_decode((string)$this->_response->getBody(), true)['operations']['inventory'];
        $this->assertSame(2, $inventory['out_of_stock_count']);
        $this->assertSame(2, $inventory['low_stock_count']);
        $byName = array_column($inventory['out_of_stock'], 'tracking_type', 'name');
        $this->assertSame('reusable', $byName['Gone']);
        $this->assertSame('consumable', $byName['Child']);
        $this->assertSame('consumable', $inventory['low_stock'][0]['tracking_type']);

        $this->assertSame(['Theirs'], $this->names('?stock=out', $this->otherToken));
        $this->assertSame([], $this->names('?stock=low', $this->otherToken));
    }

    public function testAnUnknownStockValueIsRefused(): void
    {
        $this->callAs($this->adminToken, 'GET', '/api/inventory-items?stock=plenty');
        $this->assertResponseCode(400);
    }
}
