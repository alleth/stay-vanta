<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\BusinessTime;
use App\Model\Subscription;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Stock counts (Inventory, contract specs/stock-counts-contract.md draft 4):
 * a count never writes a quantity; an approval posts one movement per variance
 * with a reason; the counter is blind; the person who counted never approves
 * (unless the audited switch is off); one open count per property; and every
 * step is a ledger row.
 *
 * The people are real presets: the Storekeeper counts and submits, the
 * Manager (admin) approves, the Front Desk Staff holds no count permission.
 */
class StockCountsApiTest extends TestCase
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
    private string $deskToken;
    private string $otherToken;
    private int $storeId;
    private int $adminId;
    private int $foodCategory;
    private int $drinksCategory;
    private int $linenCategory;
    private int $rice;
    private int $soda;
    private int $towel;
    private int $hanger;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Counting Inn');
        $this->otherPropertyId = $this->createProperty('Other Counting Inn');
        $this->storeToken = $this->makeUser($this->propertyId, 'storekeeper', "sc-store-$tag@example.test");
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "sc-admin-$tag@example.test");
        $this->admin2Token = $this->makeUser($this->propertyId, 'admin', "sc-admin2-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "sc-desk-$tag@example.test");
        $this->otherToken = $this->makeUser($this->otherPropertyId, 'admin', "sc-other-$tag@example.test");
        $this->storeId = $this->userIdFor($this->storeToken);
        $this->adminId = $this->userIdFor($this->adminToken);

        $this->foodCategory = $this->category('Food');
        $this->drinksCategory = $this->category('Drinks', $this->foodCategory);
        $this->linenCategory = $this->category('Linens');
        $this->rice = $this->item('Rice', $this->foodCategory, 10);
        $this->soda = $this->item('Soda', $this->drinksCategory, 20);
        $this->towel = $this->item('Towel', $this->linenCategory, 5);
        $this->hanger = $this->item('Hanger', $this->linenCategory, 4, ['tracking_type' => 'reusable', 'total_quantity' => 6]);
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    private function category(string $name, ?int $parent = null): int
    {
        return $this->insertRow('InventoryCategories', [
            'property_id' => $this->propertyId, 'name' => $name, 'kind' => 'other', 'parent_id' => $parent,
        ]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function item(string $name, int $categoryId, float $quantity, array $extra = [], ?int $propertyId = null): int
    {
        return $this->insertRow('InventoryItems', $extra + [
            'property_id' => $propertyId ?? $this->propertyId, 'inventory_category_id' => $categoryId,
            'name' => $name, 'unit' => 'pc', 'quantity' => $quantity, 'tracking_type' => 'consumable',
        ]);
    }

    private function quantity(int $itemId): float
    {
        return (float)$this->getTableLocator()->get('InventoryItems')->get($itemId)->quantity;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed> The answer's json.
     */
    private function start(?string $token = null, array $body = []): array
    {
        $this->callAs($token ?? $this->storeToken, 'POST', '/api/stock-counts', $body);

        return $this->responseJson();
    }

    private function countVersion(int $id): int
    {
        return (int)$this->getTableLocator()->get('StockCounts')->get($id)->version;
    }

    private function lineVersion(int $countId, int $itemId): int
    {
        return (int)$this->getTableLocator()->get('StockCountLines')->find()
            ->where(['count_id' => $countId, 'inventory_item_id' => $itemId])->firstOrFail()->version;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function putLine(?string $token, int $countId, int $itemId, float|string $quantity, array $extra = []): void
    {
        $this->callAs(
            $token ?? $this->storeToken,
            'PUT',
            "/api/stock-counts/$countId/lines/$itemId",
            ['counted_quantity' => $quantity, 'version' => $this->lineVersion($countId, $itemId)] + $extra,
        );
    }

    /**
     * Count every line of the count: `$quantities` by item id, the rest as they are expected.
     *
     * @param array<int, float> $quantities
     */
    private function countAll(int $countId, array $quantities, ?string $token = null): void
    {
        $lines = $this->getTableLocator()->get('StockCountLines')->find()->where(['count_id' => $countId])->all();
        foreach ($lines as $line) {
            $item = (int)$line->inventory_item_id;
            $this->putLine($token, $countId, $item, $quantities[$item] ?? $this->quantity($item));
            $this->assertResponseOk((string)$this->_response->getBody());
        }
    }

    private function submit(int $countId, ?string $token = null): void
    {
        $this->callAs(
            $token ?? $this->storeToken,
            'POST',
            "/api/stock-counts/$countId/submit",
            ['version' => $this->countVersion($countId)],
        );
    }

    /**
     * @param list<array<string, mixed>> $reasons
     */
    private function approve(int $countId, array $reasons = [], ?string $token = null): void
    {
        $this->callAs(
            $token ?? $this->adminToken,
            'POST',
            "/api/stock-counts/$countId/approve",
            ['version' => $this->countVersion($countId), 'reasons' => $reasons],
        );
    }

    /**
     * A submitted count: rice counted 8 (expected 10), soda as expected.
     */
    private function submittedCount(): int
    {
        $count = $this->start(null, ['scope_category_id' => $this->foodCategory]);
        $this->assertResponseCode(201, json_encode($count) ?: '');
        $id = (int)$count['count']['id'];
        $this->countAll($id, [$this->rice => 8]);
        $this->submit($id);
        $this->assertResponseOk((string)$this->_response->getBody());

        return $id;
    }

    private function movementsFor(int $itemId): array
    {
        return $this->getTableLocator()->get('StockMovements')->find()
            ->where(['inventory_item_id' => $itemId, 'reference_type' => 'stock_count'])->all()->toList();
    }

    private function events(int $countId, ?string $type = null): array
    {
        $query = $this->getTableLocator()->get('StockCountEvents')->find()->where(['count_id' => $countId])
            ->orderBy(['id' => 'ASC']);
        if ($type !== null) {
            $query->where(['event_type' => $type]);
        }

        return $query->all()->toList();
    }

    public function testTheStorekeeperCountsAndTheManagerApprovesAndTheVarianceIsPosted(): void
    {
        $id = $this->submittedCount();
        $this->assertSame(10.0, $this->quantity($this->rice), 'a count never writes a quantity by itself');

        $this->approve($id, [['item_id' => $this->rice, 'category' => 'spoiled', 'text' => 'Wet bag']]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame('approved', $this->responseJson()['count']['status']);
        $this->assertSame(8.0, $this->quantity($this->rice));
        $this->assertSame(20.0, $this->quantity($this->soda), 'no variance, no movement');

        $movements = $this->movementsFor($this->rice);
        $this->assertCount(1, $movements);
        $line = $this->getTableLocator()->get('StockCountLines')->find()
            ->where(['count_id' => $id, 'inventory_item_id' => $this->rice])->firstOrFail();
        $this->assertSame('out', $movements[0]->direction);
        $this->assertSame(2.0, (float)$movements[0]->quantity);
        $this->assertSame((int)$line->id, (int)$movements[0]->reference_id);
        $this->assertSame($this->adminId, (int)$movements[0]->receptionist_id, 'the approver is on the movement');
        $this->assertSame('Stock count: spoiled: Wet bag', $movements[0]->reason);
        $this->assertSame('spoiled', $line->reason_category);
        $this->assertSame((int)$movements[0]->id, (int)$line->movement_id);
        $this->assertSame([], $this->movementsFor($this->soda));
        $this->assertSame(
            ['started', 'line_counted', 'line_counted', 'submitted', 'approved'],
            array_map(fn($e) => $e->event_type, $this->events($id)),
        );
        $this->assertSame($this->storeId, (int)$this->responseJson()['count']['started_by']['id']);
    }

    public function testTheExpectedQuantityIsFixedWhenTheLineIsCountedSoALaterSaleIsNotAVariance(): void
    {
        // Contract C2: expected 10, counted 8, a sale takes 2 after the count, approval posts -2, the shelf reads 6.
        $id = $this->submittedCount();
        // A sale takes 2 after the count; the clock has whole seconds (and tests may freeze it), so the line is
        // dated a minute before the sale rather than trusting the two to differ.
        $this->callAs($this->adminToken, 'POST', '/api/stock-movements', [
            'inventory_item_id' => $this->rice, 'direction' => 'out', 'quantity' => 2, 'reason' => 'sale',
        ]);
        $this->assertResponseCode(201);
        $sale = $this->getTableLocator()->get('StockMovements')->find()
            ->where(['inventory_item_id' => $this->rice, 'reason' => 'sale'])->firstOrFail();
        $this->getTableLocator()->get('StockCountLines')->updateAll(
            ['counted_at' => $sale->created->modify('-60 seconds')->format('Y-m-d H:i:s')],
            ['count_id' => $id],
        );

        $this->callAs($this->adminToken, 'GET', "/api/stock-counts/$id");
        $line = $this->lineFor($this->responseJson()['lines'], $this->rice);
        $this->assertEquals(10.0, $line['expected_quantity']);
        $this->assertEquals(-2.0, $line['difference']);
        $this->assertEquals(-2.0, $line['moved_since'], 'the approver sees what moved after the count');

        $this->approve($id, [['item_id' => $this->rice, 'category' => 'lost']]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame(6.0, $this->quantity($this->rice));
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    private function lineFor(array $lines, int $itemId): array
    {
        foreach ($lines as $line) {
            if ($line['item_id'] === $itemId) {
                return $line;
            }
        }
        $this->fail("No line for item $itemId.");
    }

    public function testTheCounterNeverSeesWhatTheSystemExpectsWhileTheCountIsOpen(): void
    {
        $count = $this->start(null, ['scope_category_id' => $this->foodCategory]);
        $id = (int)$count['count']['id'];
        $blindLine = ['expected_quantity', 'difference', 'moved_since', 'reason_category', 'reason_text'];
        $this->assertArrayNotHasKey('differences', $count['count'], 'start');
        foreach ($count['lines'] as $line) {
            foreach ($blindLine as $key) {
                $this->assertArrayNotHasKey($key, $line, "start: $key is absent, not null");
            }
        }

        $this->putLine(null, $id, $this->rice, 8);
        $this->assertResponseOk();
        $answer = $this->responseJson();
        foreach ($blindLine as $key) {
            $this->assertArrayNotHasKey($key, $answer['line'], "line PUT: $key");
        }
        $this->assertSame(1, $answer['counted_lines']);
        $this->assertSame(2, $answer['total_lines']);

        $this->callAs($this->storeToken, 'GET', "/api/stock-counts/$id");
        $this->assertArrayNotHasKey('differences', $this->responseJson()['count']);
        foreach ($this->responseJson()['lines'] as $line) {
            foreach ($blindLine as $key) {
                $this->assertArrayNotHasKey($key, $line, "get: $key");
            }
        }
        $this->callAs($this->storeToken, 'GET', '/api/stock-counts');
        $this->assertArrayNotHasKey('differences', $this->responseJson()['counts'][0]);

        // The approver sees all of it.
        $this->callAs($this->adminToken, 'GET', "/api/stock-counts/$id");
        $this->assertArrayHasKey('differences', $this->responseJson()['count']);
        $this->assertEquals(10.0, $this->lineFor($this->responseJson()['lines'], $this->rice)['expected_quantity']);

        // A rejected count goes back to the counter without the difference in it.
        $this->countAll($id, [$this->rice => 8]);
        $this->submit($id);
        $this->callAs($this->adminToken, 'POST', "/api/stock-counts/$id/reject", [
            'version' => $this->countVersion($id), 'reason' => 'Recount the rice',
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->callAs($this->storeToken, 'GET', "/api/stock-counts/$id");
        $back = $this->responseJson();
        $this->assertSame('Recount the rice', $back['count']['rejection_reason']);
        $this->assertArrayNotHasKey('differences', $back['count']);
        $this->assertArrayNotHasKey('expected_quantity', $back['lines'][0]);

        // The history of a count in progress keeps the expected quantity from a counter too.
        $this->callAs($this->adminToken, 'GET', "/api/stock-counts/$id/history");
        $this->assertResponseOk();
        $withExpected = array_filter(
            $this->responseJson()['history'],
            fn($h) => $h['event'] === 'line_counted' && is_array($h['changes']) && array_key_exists('expected', $h['changes']),
        );
        $this->assertNotEmpty($withExpected, 'an approver sees it in the history');

        // Once approved, everybody who may see the count sees the difference.
        $this->submit($id);
        $this->approve($id, [['item_id' => $this->rice, 'category' => 'lost']]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->callAs($this->storeToken, 'GET', "/api/stock-counts/$id");
        $this->assertEquals(-2.0, $this->lineFor($this->responseJson()['lines'], $this->rice)['difference']);
    }

    public function testAnApproverWhoCountedCannotApproveButAnotherManagerCan(): void
    {
        $this->callAs($this->adminToken, 'POST', '/api/stock-counts', ['scope_category_id' => $this->foodCategory]);
        $id = (int)$this->responseJson()['count']['id'];
        // The Manager started it; the Storekeeper counted and submitted it.
        $this->countAll($id, [$this->rice => 8], $this->storeToken);
        $this->submit($id);
        $this->approve($id, [['item_id' => $this->rice, 'category' => 'lost']], $this->adminToken);
        $this->assertResponseCode(403);
        $this->assertSame('submitted', $this->getTableLocator()->get('StockCounts')->get($id)->status);
        $this->assertSame([], $this->movementsFor($this->rice));

        $this->approve($id, [['item_id' => $this->rice, 'category' => 'lost']], $this->admin2Token);
        $this->assertResponseOk((string)$this->_response->getBody());
        $approved = $this->events($id, 'approved')[0];
        $this->assertFalse($approved->changes['self_approved']);
        $this->callAs($this->admin2Token, 'GET', "/api/stock-counts/$id");
        $this->assertFalse($this->responseJson()['count']['self_approved']);
    }

    public function testAnApproverWhoOnlyEditedALineIsAlsoRefused(): void
    {
        $id = (int)$this->start(null, ['scope_category_id' => $this->foodCategory])['count']['id'];
        $this->countAll($id, [$this->rice => 8]);
        // A second Manager corrects one line (they hold the start permission too), then the Storekeeper submits.
        $this->putLine($this->admin2Token, $id, $this->soda, 19);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->submit($id);
        $this->approve($id, [
            ['item_id' => $this->rice, 'category' => 'lost'], ['item_id' => $this->soda, 'category' => 'lost'],
        ], $this->admin2Token);
        $this->assertResponseCode(403);
    }

    public function testWithTheSwitchOffAnApproverMayApproveTheirOwnCountAndItShowsEverywhere(): void
    {
        // Turning it off needs a reason and a Manager.
        $this->callAs($this->adminToken, 'PUT', '/api/stock-count-settings', ['approval_required' => false]);
        $this->assertResponseCode(400);
        $this->callAs($this->storeToken, 'PUT', '/api/stock-count-settings', [
            'approval_required' => false, 'reason' => 'One person here',
        ]);
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'GET', '/api/stock-count-settings');
        $this->assertTrue($this->responseJson()['stock_count_settings']['approval_required']);
        $this->assertNull($this->responseJson()['stock_count_settings']['version']);

        $this->callAs($this->adminToken, 'PUT', '/api/stock-count-settings', [
            'approval_required' => false, 'reason' => 'One person here',
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertFalse($this->responseJson()['stock_count_settings']['approval_required']);
        $this->assertSame(1, $this->responseJson()['stock_count_settings']['version']);
        $change = $this->getTableLocator()->get('ConfigChanges')->find()
            ->where(['property_id' => $this->propertyId, 'entity_type' => 'stock_count_settings'])->firstOrFail();
        $this->assertSame('One person here', $change->reason);
        $this->assertSame($this->adminId, (int)$change->actor_id);

        $this->callAs($this->adminToken, 'PUT', '/api/stock-count-settings', [
            'approval_required' => false, 'reason' => 'Again', 'version' => 1,
        ]);
        $this->assertResponseCode(400);
        $this->callAs($this->adminToken, 'PUT', '/api/stock-count-settings', [
            'approval_required' => true, 'reason' => 'Stale', 'version' => 7,
        ]);
        $this->assertResponseCode(409);

        // The Manager counts and approves their own count; the event says so.
        $this->callAs($this->adminToken, 'POST', '/api/stock-counts', ['scope_category_id' => $this->foodCategory]);
        $id = (int)$this->responseJson()['count']['id'];
        $this->assertFalse($this->responseJson()['count']['approval_required']);
        $this->countAll($id, [$this->rice => 9], $this->adminToken);
        $this->submit($id, $this->adminToken);
        $this->approve($id, [['item_id' => $this->rice, 'category' => 'miscount']], $this->adminToken);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertTrue($this->events($id, 'approved')[0]->changes['self_approved']);
        $this->callAs($this->adminToken, 'GET', "/api/stock-counts/$id");
        $this->assertTrue($this->responseJson()['count']['self_approved']);
        $this->callAs($this->adminToken, 'GET', '/api/stock-counts?status=all');
        $this->assertTrue($this->responseJson()['counts'][0]['self_approved']);

        $this->callAs($this->adminToken, 'GET', '/api/operations/activity');
        $line = $this->feedLines();
        $this->assertCount(1, $line);
        $this->assertTrue($line[0]['self_approved']);
        $this->assertSame('approved', $line[0]['event']);
        $this->assertSame(1, $line[0]['variance_lines']);
    }

    public function testEveryDifferenceNeedsAReasonFromTheApprover(): void
    {
        $id = $this->submittedCount();
        $this->approve($id);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('Rice', (string)$this->_response->getBody());

        $this->approve($id, [['item_id' => $this->rice, 'category' => 'other']]);
        $this->assertResponseCode(400, '"other" needs words');
        $this->approve($id, [['item_id' => $this->rice, 'category' => 'stolen']]);
        $this->assertResponseCode(400);
        $this->approve($id, [
            ['item_id' => $this->rice, 'category' => 'lost'], ['item_id' => $this->soda, 'category' => 'lost'],
        ]);
        $this->assertResponseCode(400, 'a reason for an item that matched');
        $this->approve($id, [
            ['item_id' => $this->rice, 'category' => 'lost'], ['item_id' => $this->rice, 'category' => 'lost'],
        ]);
        $this->assertResponseCode(400, 'two reasons for one item');

        $this->assertSame('submitted', $this->getTableLocator()->get('StockCounts')->get($id)->status);
        $this->assertSame([], $this->movementsFor($this->rice));
        $this->assertSame(10.0, $this->quantity($this->rice));
        $this->assertSame([], $this->events($id, 'approved'));
    }

    public function testACountWithNoDifferenceNeedsNoReasonAndPostsNothing(): void
    {
        $id = (int)$this->start(null, ['scope_category_id' => $this->linenCategory])['count']['id'];
        $this->countAll($id, []);
        $this->submit($id);
        $this->approve($id);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame([], $this->movementsFor($this->towel));
        $this->assertSame(0, $this->events($id, 'approved')[0]->changes['variance_lines']);
    }

    public function testOnlyOneCountIsOpenPerPropertyAndAVoidFreesIt(): void
    {
        $first = $this->start();
        $this->assertResponseCode(201);
        $id = (int)$first['count']['id'];
        $this->start();
        $this->assertResponseCode(409);
        // Another hotel is not held up by it.
        $this->callAs($this->otherToken, 'POST', '/api/stock-counts', ['scope_category_id' => $this->foodCategory]);
        $this->assertResponseCode(400, 'not its category');

        $this->callAs($this->storeToken, 'POST', "/api/stock-counts/$id/void", ['version' => 1, 'reason' => 'Nope']);
        $this->assertResponseCode(403, 'the counter cannot void');
        $this->callAs($this->adminToken, 'POST', "/api/stock-counts/$id/void", ['version' => 1]);
        $this->assertResponseCode(400, 'a reason is required');
        $this->callAs($this->adminToken, 'POST', "/api/stock-counts/$id/void", ['version' => 1, 'reason' => 'Wrong day']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame('void', $this->responseJson()['count']['status']);
        $this->assertNull($this->getTableLocator()->get('StockCounts')->get($id)->open_property_id);

        $this->callAs($this->adminToken, 'POST', "/api/stock-counts/$id/void", ['version' => 2, 'reason' => 'Again']);
        $this->assertResponseCode(400, 'void is final');
        $this->start();
        $this->assertResponseCode(201);
    }

    public function testAnApprovedCountCannotBeVoidedOrApprovedAgain(): void
    {
        $id = $this->submittedCount();
        $reasons = [['item_id' => $this->rice, 'category' => 'lost']];
        $this->approve($id, $reasons);
        $this->assertResponseOk((string)$this->_response->getBody());
        $events = count($this->events($id));
        $movements = count($this->movementsFor($this->rice));

        // The second of two identical requests: stale version, and nothing recorded.
        $this->callAs($this->adminToken, 'POST', "/api/stock-counts/$id/approve", ['version' => 2, 'reasons' => $reasons]);
        $this->assertResponseCode(409);
        $this->approve($id, $reasons, $this->admin2Token);
        $this->assertResponseCode(400, 'current version, wrong state');
        $this->callAs($this->adminToken, 'POST', "/api/stock-counts/$id/void", [
            'version' => $this->countVersion($id), 'reason' => 'Too late',
        ]);
        $this->assertResponseCode(400);
        $this->assertCount($events, $this->events($id));
        $this->assertCount($movements, $this->movementsFor($this->rice));
        $this->assertSame(8.0, $this->quantity($this->rice));
    }

    public function testASentBackCountKeepsItsLinesAndCanBeCountedAgain(): void
    {
        $id = $this->submittedCount();
        $this->callAs($this->adminToken, 'POST', "/api/stock-counts/$id/reject", ['version' => $this->countVersion($id)]);
        $this->assertResponseCode(400, 'reject needs a reason');
        $this->callAs($this->adminToken, 'POST', "/api/stock-counts/$id/reject", [
            'version' => $this->countVersion($id), 'reason' => 'Recount',
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame('open', $this->responseJson()['count']['status']);
        $this->assertSame(2, $this->responseJson()['count']['lines_counted'], 'the lines keep their entries');
        $this->putLine(null, $id, $this->rice, 9);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->submit($id);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->start();
        $this->assertResponseCode(409, 'the slot is still held');
    }

    public function testACountIsSubmittedOnlyWhenEveryLineIsCounted(): void
    {
        $id = (int)$this->start(null, ['scope_category_id' => $this->foodCategory])['count']['id'];
        $this->putLine(null, $id, $this->rice, 10);
        $this->submit($id);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('1 item is not counted', (string)$this->_response->getBody());
        $this->assertSame('open', $this->getTableLocator()->get('StockCounts')->get($id)->status);
    }

    public function testLinesNeedAValidQuantityAndTheCurrentVersion(): void
    {
        $id = (int)$this->start(null, ['scope_category_id' => $this->foodCategory])['count']['id'];
        $this->putLine(null, $id, $this->rice, -1);
        $this->assertResponseCode(400);
        $this->putLine(null, $id, $this->rice, 'many');
        $this->assertResponseCode(400);
        $this->putLine(null, $id, $this->rice, 8, ['note' => str_repeat('x', 501)]);
        $this->assertResponseCode(400);
        $this->callAs($this->storeToken, 'PUT', "/api/stock-counts/$id/lines/{$this->rice}", ['counted_quantity' => 8]);
        $this->assertResponseCode(400, 'version is required');
        $this->callAs($this->storeToken, 'PUT', "/api/stock-counts/$id/lines/{$this->rice}", [
            'counted_quantity' => 8, 'version' => 99,
        ]);
        $this->assertResponseCode(409);
        $this->callAs($this->storeToken, 'PUT', "/api/stock-counts/$id/lines/{$this->towel}", [
            'counted_quantity' => 5, 'version' => 1,
        ]);
        $this->assertResponseCode(404, 'an item outside the count');
        $this->putLine(null, $id, $this->rice, 8, ['note' => 'Two bags torn']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame('Two bags torn', $this->responseJson()['line']['note']);
        $this->assertSame(2, $this->responseJson()['line']['version']);
        $this->assertSame($this->storeId, $this->responseJson()['line']['counted_by']['id']);
        // The same counter may change it, and the first entry stays in the history.
        $this->putLine(null, $id, $this->rice, 9);
        $this->assertEquals(9.0, $this->responseJson()['line']['counted_quantity']);
        $changes = array_map(fn($e) => $e->changes['counted'], $this->events($id, 'line_counted'));
        $this->assertEquals([[null, 8.0], [8.0, 9.0]], $changes);
    }

    public function testOnlyTheItemsInScopeGetALineAndOnlyLeafItems(): void
    {
        // The Food category holds its Drinks sub-category: rice and soda.
        $food = $this->start(null, ['scope_category_id' => $this->foodCategory]);
        $this->assertSame(
            [$this->rice, $this->soda],
            array_values(array_map(fn($l) => $l['item_id'], $this->sorted($food['lines']))),
        );
        $this->callAs($this->adminToken, 'POST', '/api/stock-counts/' . $food['count']['id'] . '/void', [
            'version' => 1, 'reason' => 'Scope check',
        ]);
        // A parent with live sub-items gets no line of its own; its sub-items are counted one by one.
        $parent = $this->item('Cooking oil', $this->foodCategory, 0);
        $child = $this->item('Oil 1L', $this->foodCategory, 6, ['parent_id' => $parent]);
        $whole = $this->start();
        $items = array_map(fn($l) => $l['item_id'], $whole['lines']);
        $this->assertNotContains($parent, $items);
        $this->assertContains($child, $items);
        $this->assertCount(5, $items, 'rice, soda, towel, hanger and the sub-item');
        // A deleted item is never in a count.
        $this->callAs($this->adminToken, 'POST', '/api/stock-counts/' . $whole['count']['id'] . '/void', [
            'version' => 1, 'reason' => 'Scope check',
        ]);
        $this->getTableLocator()->get('InventoryItems')->updateAll(['deleted_at' => gmdate('Y-m-d H:i:s')], ['id' => $this->towel]);
        $this->assertNotContains($this->towel, array_map(fn($l) => $l['item_id'], $this->start()['lines']));
    }

    /**
     * Contract C6 draft 5: nothing in the inventory code stops an item holding stock from being given
     * sub-items, so a parent with stock of its own is counted too, beside its sub-items. An approved
     * variance moves only that item, so nothing is counted twice.
     */
    public function testAParentThatStillHoldsStockIsCountedAlongsideItsSubItems(): void
    {
        $this->callAs($this->adminToken, 'POST', '/api/inventory-items', [
            'inventory_category_id' => $this->foodCategory, 'name' => 'Flour', 'unit' => 'kg', 'quantity' => 12,
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $parent = (int)$this->responseJson()['item']['id'];
        $this->callAs($this->adminToken, 'POST', '/api/inventory-items', [
            'inventory_category_id' => $this->foodCategory, 'name' => 'Flour 1kg', 'unit' => 'kg', 'parent_id' => $parent,
        ]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $child = (int)$this->responseJson()['item']['id'];
        $this->assertSame(12.0, $this->quantity($parent), 'the parent kept its own stock under a sub-item');
        $started = $this->start(null, ['scope_category_id' => $this->foodCategory]);
        $this->putLine(null, (int)$started['count']['id'], $parent, 12);
        $this->putLine(null, (int)$started['count']['id'], $child, 0);
        $this->callAs($this->adminToken, 'GET', '/api/stock-counts/' . $started['count']['id']);
        $lines = $this->responseJson()['lines'];
        $byItem = [];
        foreach ($lines as $l) {
            $byItem[$l['item_id']] = $l;
        }
        $this->assertArrayHasKey($parent, $byItem, 'a parent holding stock gets a line');
        $this->assertArrayHasKey($child, $byItem);
        $this->assertEquals(12, $byItem[$parent]['expected_quantity']);
        $this->assertEquals(0, $byItem[$child]['expected_quantity']);
    }

    /**
     * Option A: approving a variance on a parent that holds stock moves only the parent. Its sub-item,
     * counted as expected on its own line, is untouched, so nothing is counted twice.
     */
    public function testApprovingAVarianceOnAParentLeavesItsSubItemUntouched(): void
    {
        $parent = $this->item('Cooking oil', $this->foodCategory, 12);
        $child = $this->item('Oil 1L', $this->foodCategory, 5, ['parent_id' => $parent]);
        $started = $this->start(null, ['scope_category_id' => $this->foodCategory]);
        $id = (int)$started['count']['id'];
        $this->countAll($id, [$parent => 10, $child => 5]);
        $this->submit($id);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->approve($id, [['item_id' => $parent, 'category' => 'spoiled']]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame(10.0, $this->quantity($parent));
        $this->assertSame(5.0, $this->quantity($child), 'the sub-item kept its own stock');
        $this->assertCount(1, $this->movementsFor($parent));
        $this->assertSame([], $this->movementsFor($child));
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private function sorted(array $lines): array
    {
        usort($lines, fn($a, $b) => $a['item_id'] <=> $b['item_id']);

        return $lines;
    }

    public function testAReusableCountMovesTheShelfNeverTheOwnedTotal(): void
    {
        $id = (int)$this->start(null, ['scope_category_id' => $this->linenCategory])['count']['id'];
        $this->putLine(null, $id, $this->hanger, 7);
        $this->assertResponseCode(400, 'more on the shelf than owned');
        $this->countAll($id, [$this->hanger => 3]);
        $this->submit($id);
        $this->approve($id, [['item_id' => $this->hanger, 'category' => 'lost']]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $hanger = $this->getTableLocator()->get('InventoryItems')->get($this->hanger);
        $this->assertSame(3.0, (float)$hanger->quantity);
        $this->assertSame(6.0, (float)$hanger->total_quantity);
    }

    public function testAnApprovalThatWouldGoBelowZeroFailsWholeAndPostsNothing(): void
    {
        $id = (int)$this->start(null, ['scope_category_id' => $this->foodCategory])['count']['id'];
        // Rice 10 → 8 (-2) is fine; soda 20 → 15 (-5) is posted after it.
        $this->countAll($id, [$this->rice => 8, $this->soda => 15]);
        $this->submit($id);
        // Stock leaves after the count, so the -5 can no longer be taken from 2.
        $this->callAs($this->adminToken, 'POST', '/api/stock-movements', [
            'inventory_item_id' => $this->soda, 'direction' => 'out', 'quantity' => 18,
        ]);
        $this->assertResponseCode(201);
        $this->approve($id, [
            ['item_id' => $this->rice, 'category' => 'lost'], ['item_id' => $this->soda, 'category' => 'lost'],
        ]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('Soda', (string)$this->_response->getBody());
        $this->assertSame('submitted', $this->getTableLocator()->get('StockCounts')->get($id)->status);
        $this->assertSame(2.0, $this->quantity($this->soda));
        $this->assertSame(10.0, $this->quantity($this->rice), 'the rice posted before it was rolled back too');
        $this->assertSame([], $this->movementsFor($this->rice));
        $this->assertSame([], $this->events($id, 'approved'));
    }

    public function testAnItemDeletedAfterTheStartIsSkippedAndListed(): void
    {
        $id = $this->submittedCount();
        $this->getTableLocator()->get('InventoryItems')->updateAll(['deleted_at' => gmdate('Y-m-d H:i:s')], ['id' => $this->rice]);
        $this->approve($id);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame('approved', $this->responseJson()['count']['status']);
        $this->assertSame([$this->rice], $this->events($id, 'approved')[0]->changes['skipped_deleted_items']);
        $this->assertSame([], $this->movementsFor($this->rice));
    }

    public function testALockedItemMeansAnApprovalIsAnswered409AndPostsNothing(): void
    {
        // A sale holding an item the approval needs, in the opposite order, ends the same way: the database
        // aborts one of the two (a deadlock or a lock timeout) and the approval answers 409, never a 500.
        $id = (int)$this->start(null, ['scope_category_id' => $this->foodCategory])['count']['id'];
        $this->countAll($id, [$this->rice => 8, $this->soda => 18]);
        $this->submit($id);
        $reasons = [
            ['item_id' => $this->rice, 'category' => 'lost'], ['item_id' => $this->soda, 'category' => 'lost'],
        ];
        $connection = ConnectionManager::get('default');
        $connection->execute('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $this->whileAnotherHolds(
                [['SELECT id FROM inventory_items WHERE id = ? FOR UPDATE', [$this->soda]]],
                function () use ($id, $reasons): void {
                    $this->approve($id, $reasons);
                },
            );
        } finally {
            $connection->execute('SET SESSION innodb_lock_wait_timeout = 50');
        }
        $this->assertResponseCode(409);
        $this->assertStringContainsString('Stock changed while approving. Try again.', (string)$this->_response->getBody());
        $this->assertSame(10.0, $this->quantity($this->rice), 'the first movement was rolled back');
        $this->assertSame([], $this->movementsFor($this->rice));
        $this->assertSame('submitted', $this->getTableLocator()->get('StockCounts')->get($id)->status);
        $this->assertSame([], $this->events($id, 'approved'));
    }

    public function testApprovalTakesTheCountLockAndWaitsForAnotherRequestHoldingIt(): void
    {
        $id = $this->submittedCount();
        $reasons = [['item_id' => $this->rice, 'category' => 'lost']];
        $this->whileAnotherHolds(
            [['SELECT id FROM stock_counts WHERE id = ? FOR UPDATE', [$id]]],
            function () use ($id, $reasons): void {
                $this->approve($id, $reasons);
            },
        );
        $this->assertResponseOk((string)$this->_response->getBody());
    }

    public function testNobodyReachesAnotherHotelsCount(): void
    {
        $id = $this->submittedCount();
        foreach (
            [
                ['GET', "/api/stock-counts/$id", []],
                ['GET', "/api/stock-counts/$id/history", []],
                ['PUT', "/api/stock-counts/$id/lines/{$this->rice}", ['counted_quantity' => 1, 'version' => 1]],
                ['POST', "/api/stock-counts/$id/submit", ['version' => 1]],
                ['POST', "/api/stock-counts/$id/approve", ['version' => 1]],
                ['POST', "/api/stock-counts/$id/reject", ['version' => 1, 'reason' => 'x']],
                ['POST', "/api/stock-counts/$id/void", ['version' => 1, 'reason' => 'x']],
            ] as [$method, $url, $body]
        ) {
            $this->callAs($this->otherToken, $method, $url, $body);
            $this->assertResponseCode(404, "$method $url");
        }
        $this->callAs($this->otherToken, 'GET', '/api/stock-counts');
        $this->assertSame([], $this->responseJson()['counts']);
    }

    public function testNoCountPermissionNoCount(): void
    {
        $id = $this->submittedCount();
        foreach (
            [
                ['GET', '/api/stock-counts', []],
                ['POST', '/api/stock-counts', []],
                ['GET', "/api/stock-counts/$id", []],
                ['GET', '/api/stock-count-settings', []],
            ] as [$method, $url, $body]
        ) {
            $this->callAs($this->deskToken, $method, $url, $body);
            $this->assertResponseCode(403, "$method $url");
        }
        // The Storekeeper counts but cannot approve, see the history or change the switch.
        foreach (
            [
                ['POST', "/api/stock-counts/$id/approve", ['version' => 3]],
                ['GET', "/api/stock-counts/$id/history", []],
                ['PUT', '/api/stock-count-settings', ['approval_required' => false, 'reason' => 'x']],
            ] as [$method, $url, $body]
        ) {
            $this->callAs($this->storeToken, $method, $url, $body);
            $this->assertResponseCode(403, "$method $url");
        }
    }

    public function testAHotelPastItsSubscriptionCanLookButNotCount(): void
    {
        $id = $this->submittedCount();
        $this->usePhase(Subscription::MODE_READ_ONLY);
        $this->getTableLocator()->get('Properties')->updateAll(
            ['subscription_expires_at' => BusinessTime::today()->subDays(10)->format('Y-m-d')],
            ['id' => $this->propertyId],
        );
        $this->callAs($this->adminToken, 'GET', "/api/stock-counts/$id");
        $this->assertResponseOk();
        $this->approve($id, [['item_id' => $this->rice, 'category' => 'lost']]);
        $this->assertResponseCode(403);
        $this->putLine(null, $id, $this->rice, 9);
        $this->assertResponseCode(403);
        $this->assertSame([], $this->movementsFor($this->rice));
    }

    public function testOnlyTheExceptionsReachTheActivityFeedAndOnlyApproversSeeTheCountCards(): void
    {
        $id = $this->submittedCount();
        $this->callAs($this->adminToken, 'GET', '/api/operations/today');
        $this->assertSame(1, $this->responseJson()['operations']['attention']['counts_to_approve']);
        $this->assertNotNull($this->responseJson()['operations']['attention']['open_count_since']);
        $this->callAs($this->deskToken, 'GET', '/api/operations/today');
        $this->assertNull($this->responseJson()['operations']['attention']['counts_to_approve']);

        $this->callAs($this->adminToken, 'GET', '/api/operations/activity');
        $this->assertSame([], $this->feedLines(), 'started, counted and submitted stay in the history');

        $this->callAs($this->adminToken, 'POST', "/api/stock-counts/$id/reject", [
            'version' => $this->countVersion($id), 'reason' => 'Recount',
        ]);
        $this->submit($id);
        $this->approve($id, [['item_id' => $this->rice, 'category' => 'lost']]);
        $this->callAs($this->adminToken, 'GET', '/api/operations/activity');
        $lines = $this->feedLines();
        $this->assertSame(['approved', 'rejected'], array_map(fn($l) => $l['event'], $lines));
        $this->assertSame('Recount', $lines[1]['reason']);
        $this->assertSame($this->storeId, $lines[0]['counter']['id']);
        $this->assertSame(2, $lines[0]['lines_total']);
        $this->assertSame(1, $lines[0]['variance_lines']);
        $this->assertFalse($lines[0]['self_approved']);
    }

    /**
     * @return list<array<string, mixed>> The stock count lines of the last activity answer, newest first.
     */
    private function feedLines(): array
    {
        return array_values(array_filter(
            $this->responseJson()['activity'],
            fn($e) => ($e['type'] ?? null) === 'stock_count',
        ));
    }

    public function testTheHistoryNamesWhoDidEachStepAndWhy(): void
    {
        $id = $this->submittedCount();
        $this->callAs($this->adminToken, 'POST', "/api/stock-counts/$id/reject", [
            'version' => $this->countVersion($id), 'reason' => 'Recount',
        ]);
        $this->callAs($this->adminToken, 'GET', "/api/stock-counts/$id/history");
        $this->assertResponseOk();
        $history = $this->responseJson()['history'];
        $this->assertSame('rejected', $history[0]['event']);
        $this->assertSame('Recount', $history[0]['reason']);
        $this->assertSame($this->adminId, $history[0]['actor_id']);
        $this->assertNotEmpty($history[0]['request_id']);
        $this->assertSame('started', end($history)['event']);
        $this->assertSame($this->storeId, end($history)['actor_id']);
    }

    public function testTheStarterRolesHoldWhatTheContractGrants(): void
    {
        $count = [
            'inventory.count.view', 'inventory.count.start', 'inventory.count.submit',
            'inventory.count.approve', 'inventory.count.view_history', 'inventory.count.configure',
        ];
        $this->callAs($this->adminToken, 'GET', '/api/auth/me');
        $this->assertSame([], array_values(array_diff($count, $this->responseJson()['user']['permissions'])));
        $this->callAs($this->storeToken, 'GET', '/api/auth/me');
        $held = array_values(array_intersect($count, $this->responseJson()['user']['permissions']));
        $this->assertSame(['inventory.count.view', 'inventory.count.start', 'inventory.count.submit'], $held);
        $this->callAs($this->deskToken, 'GET', '/api/auth/me');
        $this->assertSame([], array_values(array_intersect($count, $this->responseJson()['user']['permissions'])));
    }
}
