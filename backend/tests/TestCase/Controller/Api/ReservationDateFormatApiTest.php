<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\BusinessTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Stay dates are written YYYY-MM-DD: any other spelling is refused with 422
 * on add and edit, and nothing is saved.
 */
class ReservationDateFormatApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private int $roomId;
    private string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Date Format Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "datefmt-$tag@example.test");
        $this->roomId = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'F-1', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->insertRow('RoomRates', ['property_id' => $this->propertyId, 'room_id' => null, 'base_rate' => 1000]);
        $this->insertRow('BookingSources', ['property_id' => $this->propertyId, 'name' => 'Agoda', 'code' => 'agoda']);
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    private function year(): int
    {
        return (int)BusinessTime::today()->format('Y') + 1;
    }

    /**
     * @param array<string, mixed> $dates
     * @return array<string, mixed>
     */
    private function stay(array $dates): array
    {
        return $dates + [
            'room_id' => $this->roomId, 'source' => 'agoda', 'booking_reference' => 'AG-' . uniqid(),
            'total_guests' => 1,
        ];
    }

    private function stayCount(): int
    {
        return $this->getTableLocator()->get('Reservations')->find('all', withDeleted: true)
            ->where(['property_id' => $this->propertyId])->count();
    }

    public function testAStayDateIsOnlyTakenAsYearMonthDay(): void
    {
        $year = $this->year();

        $this->callAs($this->adminToken, 'POST', '/api/reservations', $this->stay([
            'check_in' => "$year-03-05", 'check_out' => "$year-03-07",
        ]));
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $id = (int)$this->responseJson()['reservation']['id'];

        foreach (['check_in', 'check_out'] as $field) {
            $this->callAs($this->adminToken, 'POST', '/api/reservations', $this->stay([
                'check_in' => $field === 'check_in' ? "$year-4-5" : "$year-04-05",
                'check_out' => $field === 'check_out' ? "$year-4-7" : "$year-04-07",
            ]));
            $this->assertResponseCode(422, (string)$this->_response->getBody());
        }
        $this->assertSame(1, $this->stayCount(), 'a refused spelling saves nothing');

        $this->callAs($this->adminToken, 'PATCH', "/api/reservations/$id", ['check_out' => "$year-3-8"]);
        $this->assertResponseCode(422, (string)$this->_response->getBody());
        $this->callAs($this->adminToken, 'PATCH', "/api/reservations/$id", ['check_in' => "$year-3-4"]);
        $this->assertResponseCode(422, (string)$this->_response->getBody());

        $row = $this->getTableLocator()->get('Reservations')->get($id);
        $this->assertSame("$year-03-05", $row->check_in->format('Y-m-d'));
        $this->assertSame("$year-03-07", $row->check_out->format('Y-m-d'));

        $this->callAs($this->adminToken, 'PATCH', "/api/reservations/$id", ['check_out' => "$year-03-08"]);
        $this->assertResponseOk((string)$this->_response->getBody());
    }
}
