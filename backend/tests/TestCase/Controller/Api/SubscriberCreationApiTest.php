<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Adding a subscriber together with its Manager (POST /api/properties with
 * `manager`): both are saved, with their records, or neither is.
 */
class SubscriberCreationApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private string $ownerToken;
    private string $adminToken;
    private string $adminEmail;
    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tag = uniqid();
        $this->ownerToken = $this->makeUser(null, 'owner', "sub-owner-{$this->tag}@example.test");
        $propertyId = $this->createProperty('Existing Inn');
        $this->adminEmail = "sub-admin-{$this->tag}@example.test";
        $this->adminToken = $this->makeUser($propertyId, 'admin', $this->adminEmail);
    }

    protected function tearDown(): void
    {
        // Properties these tests made through the API.
        foreach ($this->made()->all() as $property) {
            $this->scenarioPropertyIds[] = (int)$property->id;
        }
        $this->cleanupScenario();
        parent::tearDown();
    }

    private function made(): SelectQuery
    {
        return $this->getTableLocator()->get('Properties')->find()->where(['name' => "New Inn {$this->tag}"]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(string $email): array
    {
        return [
            'name' => "New Inn {$this->tag}",
            'manager' => ['name' => 'Mina Santos', 'email' => $email, 'password' => 'secret123'],
        ];
    }

    public function testThePropertyAndItsManagerAreCreatedTogether(): void
    {
        $email = "sub-new-{$this->tag}@example.test";
        $this->callAs($this->ownerToken, 'POST', '/api/properties', $this->body($email));
        $this->assertResponseOk((string)$this->_response->getBody());
        $requestId = $this->_response->getHeaderLine('X-Request-Id');
        $json = $this->responseJson();
        $propertyId = (int)$json['property']['id'];
        $this->assertSame('admin', $json['manager']['role']);
        $this->assertSame($propertyId, $json['manager']['property_id']);
        $this->assertArrayNotHasKey('password', $json['manager']);

        $events = $this->getTableLocator()->get('AccessEvents')->find()
            ->where(['property_id' => $propertyId])->orderBy(['id' => 'ASC'])->all()->toList();
        $this->assertSame(
            ['account_created', 'membership_granted'],
            array_map(fn($e) => $e->event_type, $events),
        );
        $this->assertSame([$requestId, $requestId], array_map(fn($e) => $e->correlation_id, $events));
        $this->assertSame(1, $this->getTableLocator()->get('ConfigChanges')->find()
            ->where(['property_id' => $propertyId, 'correlation_id' => $requestId])->count());

        $this->callAs(null, 'POST', '/api/auth/login', ['email' => $email, 'password' => 'secret123']);
        $this->assertResponseOk('the Manager can sign in');
    }

    public function testARefusedManagerCreatesNothingSoARetryMakesOneProperty(): void
    {
        $this->callAs($this->ownerToken, 'POST', '/api/properties', $this->body($this->adminEmail));
        $this->assertResponseCode(422, (string)$this->_response->getBody());
        $this->assertArrayHasKey('manager.email', $this->responseJson()['errors']);
        $this->assertSame(0, $this->made()->count());

        $this->callAs($this->ownerToken, 'POST', '/api/properties', $this->body("sub-retry-{$this->tag}@example.test"));
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame(1, $this->made()->count());
    }

    public function testOnlyThePlatformOwnerCanAndAManagerMustBeAnObject(): void
    {
        $this->callAs($this->adminToken, 'POST', '/api/properties', $this->body("sub-no-{$this->tag}@example.test"));
        $this->assertResponseCode(403);
        $this->callAs($this->ownerToken, 'POST', '/api/properties', ['manager' => 'Mina', 'name' => "New Inn {$this->tag}"]);
        $this->assertResponseCode(400, 'not an object');
        $this->assertSame(0, $this->made()->count());
    }
}
