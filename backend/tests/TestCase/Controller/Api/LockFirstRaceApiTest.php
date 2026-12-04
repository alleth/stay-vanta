<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\BusinessTime;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Two requests at the same instant, over two real connections: the other one
 * (tests/support/lock_holder.php) holds its lock and has written but not yet
 * committed when ours starts. Ours must wait, then see what was written: it
 * takes its lock before it reads anything (under repeatable read an earlier
 * plain read would freeze what the transaction sees).
 */
class LockFirstRaceApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private const HOLD_SECONDS = 2;

    private int $propertyId;
    private string $adminToken;
    private string $deskToken;
    private int $guestId;
    private int $reservationId;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Race Resort');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "race-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "race-desk-$tag@example.test");
        $roomId = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'X-1', 'room_type' => 'Deluxe', 'status' => 'occupied',
        ]);
        $this->insertRow('RoomRates', ['property_id' => $this->propertyId, 'room_id' => $roomId, 'base_rate' => 1000]);
        $this->guestId = $this->insertRow('Guests', [
            'property_id' => $this->propertyId, 'full_name' => 'Rae Cruz', 'guest_type' => 'local',
        ]);
        $this->reservationId = $this->insertRow('Reservations', [
            'property_id' => $this->propertyId, 'room_id' => $roomId, 'guest_id' => $this->guestId,
            'status' => 'checked_in', 'source' => 'walk_in', 'payment_status' => 'unpaid', 'total_guests' => 1,
            'check_in' => BusinessTime::today()->format('Y-m-d'),
            'check_out' => BusinessTime::today()->addDays(2)->format('Y-m-d'),
        ]);
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    public function testASimultaneousRoomChargeIsPostedOnce(): void
    {
        // The other request: Post room charge, holding the reservation.
        $other = [
            ['SELECT id FROM reservations WHERE id = ? FOR UPDATE', [$this->reservationId]],
            [
                'INSERT INTO invoices (property_id, guest_id, reservation_id, total, status, created, modified)'
                    . " VALUES (?, ?, ?, 2000, 'open', UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                [$this->propertyId, $this->guestId, $this->reservationId],
            ],
            [
                'INSERT INTO invoice_lines (invoice_id, description, amount, source_type, source_id, created)'
                    . " VALUES (LAST_INSERT_ID(), 'Room', 2000, 'reservation', ?, UTC_TIMESTAMP())",
                [$this->reservationId],
            ],
        ];

        $this->whileAnotherHolds($other, function (): void {
            $this->callAs($this->deskToken, 'POST', "/api/reservations/{$this->reservationId}/post-room-charge");
        });

        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame(1, $this->getTableLocator()->get('InvoiceLines')->find()
            ->where(['source_type' => 'reservation', 'source_id' => $this->reservationId])->count());
        $this->assertSame(1, $this->getTableLocator()->get('Invoices')->find()
            ->where(['guest_id' => $this->guestId])->count());
    }

    public function testASimultaneousLineReversalIsRefused(): void
    {
        $this->callAs($this->deskToken, 'POST', "/api/reservations/{$this->reservationId}/post-room-charge");
        $this->assertResponseOk((string)$this->_response->getBody());
        $lines = $this->getTableLocator()->get('InvoiceLines');
        $line = $lines->find()
            ->where(['source_type' => 'reservation', 'source_id' => $this->reservationId])->firstOrFail();

        // The other request: a manual reversal of the same line, holding the invoice.
        $other = [
            ['SELECT id FROM invoices WHERE id = ? FOR UPDATE', [$line->invoice_id]],
            [
                'INSERT INTO invoice_lines'
                    . ' (invoice_id, description, amount, source_type, source_id, reverses_line_id, created)'
                    . " VALUES (?, 'Reversed: Room', ?, 'reversal', ?, ?, UTC_TIMESTAMP())",
                [$line->invoice_id, -(float)$line->amount, $line->id, $line->id],
            ],
            ['UPDATE invoices SET total = 0 WHERE id = ?', [$line->invoice_id]],
        ];

        $this->whileAnotherHolds($other, function () use ($line): void {
            $this->callAs(
                $this->adminToken,
                'POST',
                "/api/invoices/{$line->invoice_id}/lines/{$line->id}/reverse",
                ['reason' => 'Billed twice'],
            );
        });

        $this->assertResponseCode(400, (string)$this->_response->getBody());
        $this->assertResponseContains('already been reversed');
        $this->assertSame(1, $lines->find()->where(['reverses_line_id' => $line->id])->count());
        $this->assertSame(0.0, (float)$this->getTableLocator()->get('Invoices')->get($line->invoice_id)->total);
    }

    /**
     * Run `$ours` while a second process holds its uncommitted `$statements`.
     *
     * @param list<array{0: string, 1: list<mixed>}> $statements
     */
    private function whileAnotherHolds(array $statements, callable $ours): void
    {
        $config = ConnectionManager::get('test')->config();
        $process = proc_open(
            [PHP_BINARY, ROOT . DS . 'tests' . DS . 'support' . DS . 'lock_holder.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        fwrite($pipes[0], (string)json_encode([
            'dsn' => sprintf(
                'mysql:host=%s;port=%d;dbname=%s',
                $config['host'] ?? '127.0.0.1',
                $config['port'] ?? 3306,
                $config['database'],
            ),
            'user' => $config['username'] ?? 'root',
            'password' => $config['password'] ?? '',
            'hold' => self::HOLD_SECONDS,
            'statements' => $statements,
        ]));
        fclose($pipes[0]);

        $ready = fgets($pipes[1]);
        if ($ready !== "locked\n") {
            $this->fail('The other connection failed: ' . $ready . stream_get_contents($pipes[2]));
        }

        $started = microtime(true);
        try {
            $ours();
        } finally {
            $waited = microtime(true) - $started;
            $done = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
        }

        $this->assertSame(0, $exit, (string)$errors);
        $this->assertSame("committed\n", $done);
        $this->assertGreaterThan(self::HOLD_SECONDS / 2, $waited, 'our request waited for the other one');
    }
}
