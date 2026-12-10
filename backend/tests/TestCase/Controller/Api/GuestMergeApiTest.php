<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Auth\Permissions;
use App\Auth\RoleDefinitions;
use App\Event\EventContext;
use App\Model\BusinessTime;
use App\Model\Subscription;
use App\Model\Table\GuestEventsTable;
use App\Privacy\RetentionRoutine;
use Cake\Database\Connection;
use Cake\Http\Exception\BadRequestException;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Guest duplicate merge (A7, contract specs/guest-merge-contract.md draft 3):
 * a merge marks the retired guest and moves no record; reads follow the
 * family; new records on a merged guest are refused while everything on an
 * existing stay carries on. No built-in role holds the two permissions yet,
 * so the people who merge here hold a test-made custom role.
 */
class GuestMergeApiTest extends TestCase
{
    use ApiScenarioTrait;
    use HoldsALockTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private Connection $connection;
    private int $propertyId;
    private int $otherPropertyId;
    private string $ownerToken;
    private string $adminToken;
    private string $deskToken;
    private string $mergerToken;
    private string $otherMergerToken;
    private int $roomId;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        /** @var \Cake\Database\Connection $connection */
        $connection = $this->getTableLocator()->get('Roles')->getConnection();
        $this->connection = $connection;
        $this->propertyId = $this->createProperty('Merging Inn');
        $this->otherPropertyId = $this->createProperty('Other Merging Inn');
        $this->ownerToken = $this->makeUser(null, 'owner', "gm-owner-$tag@example.test");
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "gm-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "gm-desk-$tag@example.test");
        $perms = [
            Permissions::GUESTS_GUEST_VIEW, Permissions::GUESTS_GUEST_VIEW_HISTORY,
            Permissions::GUESTS_GUEST_MERGE, Permissions::GUESTS_GUEST_UNMERGE,
        ];
        $this->mergerToken = $this->holder($this->propertyId, 'merger', $perms, $tag);
        $this->otherMergerToken = $this->holder($this->otherPropertyId, 'other', $perms, $tag);
        $this->roomId = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'M-1', 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->insertRow('RoomRates', ['property_id' => $this->propertyId, 'room_id' => null, 'base_rate' => 1000]);
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        $custom = $this->connection->execute("SELECT id FROM roles WHERE kind = 'custom'")->fetchAll('assoc');
        foreach (array_column($custom, 'id') as $id) {
            $this->connection->delete('role_events', ['role_id' => $id]);
            $this->connection->delete('role_permissions', ['role_id' => $id]);
            $this->connection->delete('roles', ['id' => $id]);
        }
        parent::tearDown();
    }

    /**
     * @param list<string> $permissions
     */
    private function holder(int $propertyId, string $who, array $permissions, string $tag): string
    {
        $context = new EventContext(
            $this->userIdFor($this->ownerToken),
            'owner',
            null,
            'test-' . uniqid(),
            reason: 'Test role',
        );
        $role = (new RoleDefinitions($this->connection))->createCustom(
            $context,
            "GM $who $tag",
            'For tests',
            null,
            $permissions,
        );
        $token = $this->makeUser($propertyId, 'receptionist', "gm-$who-$tag@example.test");
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['role_id' => (int)$role->id],
            ['user_id' => $this->userIdFor($token)],
        );

        return $token;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function guest(string $name, array $extra = [], ?int $propertyId = null): int
    {
        return $this->insertRow('Guests', $extra + [
            'property_id' => $propertyId ?? $this->propertyId, 'full_name' => $name, 'guest_type' => 'local',
        ]);
    }

    private function merge(int $retired, int $into, array $extra = [], ?string $token = null): void
    {
        $this->callAs($token ?? $this->mergerToken, 'POST', "/api/guests/$retired/merge", [
            'into_id' => $into, 'reason' => 'Same person, entered twice',
        ] + $extra);
    }

    private function mergedInto(int $guestId): ?int
    {
        $value = $this->getTableLocator()->get('Guests')->get($guestId)->get('merged_into_id');

        return $value === null ? null : (int)$value;
    }

    /**
     * @return list<\Cake\Datasource\EntityInterface>
     */
    private function events(int $guestId, ?string $type = null): array
    {
        $query = $this->getTableLocator()->get('GuestEvents')->find()->where(['guest_id' => $guestId])->orderBy(['id' => 'ASC']);
        if ($type !== null) {
            $query->where(['event_type' => $type]);
        }

        return $query->all()->toList();
    }

    private function booking(int $guestId, int $offset, string $status = 'booked'): int
    {
        return $this->insertRow('Reservations', [
            'property_id' => $this->propertyId, 'room_id' => $this->roomId, 'guest_id' => $guestId,
            'receptionist_id' => $this->userIdFor($this->adminToken), 'status' => $status, 'source' => 'direct',
            'payment_status' => 'unpaid', 'total_guests' => 1,
            'check_in' => $this->day($offset), 'check_out' => $this->day($offset + 1),
        ]);
    }

    private function day(int $offset): string
    {
        return BusinessTime::today()->addDays($offset)->format('Y-m-d');
    }

    /**
     * A walk-in stay for a new guest (checked in at once).
     */
    private function walkIn(string $name): array
    {
        $this->callAs($this->deskToken, 'POST', '/api/reservations', [
            'room_id' => $this->roomId, 'source' => 'walk_in', 'guest_name' => $name, 'total_guests' => 1,
            'check_in' => $this->day(0), 'check_out' => $this->day(2),
        ]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());

        return $this->responseJson()['reservation'];
    }

    public function testOnlyTheManagerAndPropertyOwnerHoldTheMergePermissions(): void
    {
        $a = $this->guest('Ana Cruz');
        $b = $this->guest('Ana Cruz');
        foreach ([$this->deskToken] as $token) {
            $this->callAs($token, 'POST', "/api/guests/$a/merge", ['into_id' => $b, 'reason' => 'Same person']);
            $this->assertResponseCode(403);
            $this->callAs($token, 'POST', "/api/guests/$a/unmerge", ['reason' => 'Mistake']);
            $this->assertResponseCode(403);
            $this->callAs($token, 'POST', '/api/guests/duplicates');
            $this->assertResponseCode(403);
        }
        $this->assertNull($this->mergedInto($a));
        // The Manager holds them (a reason is still required: elevated).
        $this->callAs($this->adminToken, 'POST', "/api/guests/$a/merge", ['into_id' => $b]);
        $this->assertResponseCode(400);
        $this->callAs($this->adminToken, 'POST', "/api/guests/$a/merge", ['into_id' => $b, 'reason' => 'Same person']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertSame($b, $this->mergedInto($a));
    }

    public function testAMergeMarksTheGuestFillsEmptyFieldsAndMovesNoRecord(): void
    {
        $retired = $this->guest('Ana Cruz', ['email' => 'ana@example.test', 'contact_number' => '0917', 'address' => 'Cebu']);
        $survivor = $this->guest('Ana Cruz', ['email' => 'ana@example.test']);
        $reservation = $this->booking($retired, 5, 'booked');
        $invoice = $this->insertRow('Invoices', [
            'property_id' => $this->propertyId, 'guest_id' => $retired, 'status' => 'settled', 'total' => 500,
            'settled_at' => new DateTime(), 'invoice_number' => 'SI-0001',
        ]);
        $invoiceBefore = $this->getTableLocator()->get('Invoices')->get($invoice)->toArray();
        $invoiceEvents = $this->connection->execute('SELECT COUNT(*) FROM invoice_events WHERE property_id = ?', [$this->propertyId])->fetchColumn(0);

        $this->merge($retired, $survivor);
        $this->assertResponseOk((string)$this->_response->getBody());

        $this->assertSame($survivor, $this->mergedInto($retired));
        $filled = $this->getTableLocator()->get('Guests')->get($survivor);
        $this->assertSame('0917', $filled->contact_number);
        $this->assertSame('Cebu', $filled->address);
        $this->assertSame($survivor, $this->responseJson()['guest']['id']);
        // No business record moved (M1).
        $this->assertSame($retired, (int)$this->getTableLocator()->get('Reservations')->get($reservation)->guest_id);
        $this->assertEquals($invoiceBefore, $this->getTableLocator()->get('Invoices')->get($invoice)->toArray());
        $this->assertEquals($invoiceEvents, $this->connection->execute('SELECT COUNT(*) FROM invoice_events WHERE property_id = ?', [$this->propertyId])->fetchColumn(0));
        // Both sides are in the history, with the reason.
        $away = $this->events($retired, GuestEventsTable::MERGED_AWAY)[0];
        $this->assertSame('Same person, entered twice', $away->reason);
        $this->assertSame($survivor, $away->changes['into']['id']);
        $this->assertSame('filled', $away->changes['kept']['contact_number']);
        $received = $this->events($survivor, GuestEventsTable::MERGE_RECEIVED)[0];
        $this->assertSame($retired, $received->changes['from']['id']);
        $this->assertSame('0917', $received->changes['contact_number']['after']);
        // Retention reaches the contact values the merge wrote, like any details event.
        $this->assertTrue(RetentionRoutine::holdsContactValue($received->changes));
    }

    public function testAMergeNeedsAReasonAndAnUnresolvedConflictIsRefused(): void
    {
        $retired = $this->guest('Ana Cruz', ['email' => 'old@example.test']);
        $survivor = $this->guest('Ana M. Cruz', ['email' => 'new@example.test']);

        $this->callAs($this->mergerToken, 'POST', "/api/guests/$retired/merge", ['into_id' => $survivor]);
        $this->assertResponseCode(400);
        $this->assertNull($this->mergedInto($retired));

        $this->merge($retired, $survivor);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('full_name', (string)$this->_response->getBody());
        $this->assertStringContainsString('email', (string)$this->_response->getBody());
        $this->assertNull($this->mergedInto($retired));
        $this->assertSame([], $this->events($retired, GuestEventsTable::MERGED_AWAY));

        // Keeping the retired name is a rename of the survivor, with the merge's reason.
        $this->merge($retired, $survivor, ['fields' => ['full_name' => 'retired', 'email' => 'survivor']]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $survivorRow = $this->getTableLocator()->get('Guests')->get($survivor);
        $this->assertSame('Ana Cruz', $survivorRow->full_name);
        $this->assertSame('new@example.test', $survivorRow->email);
        $renamed = $this->events($survivor, GuestEventsTable::RENAMED)[0];
        $this->assertSame('Same person, entered twice', $renamed->reason);
        $this->assertSame('retired', $this->events($retired, GuestEventsTable::MERGED_AWAY)[0]->changes['kept']['full_name']);
    }

    public function testTheRulesOfWhoMayBeMerged(): void
    {
        $a = $this->guest('Pat Lim');
        $b = $this->guest('Pat Lim');
        $c = $this->guest('Pat Lim');
        $foreign = $this->guest('Pat Lim', [], $this->otherPropertyId);

        $this->merge($a, $a);
        $this->assertResponseCode(400);
        // Another property's guest: 404, either side.
        $this->merge($a, $foreign);
        $this->assertResponseCode(404);
        $this->merge($foreign, $a);
        $this->assertResponseCode(404);
        $this->callAs($this->otherMergerToken, 'POST', "/api/guests/$a/merge", ['into_id' => $foreign, 'reason' => 'x']);
        $this->assertResponseCode(404);

        $this->merge($a, $b);
        $this->assertResponseOk((string)$this->_response->getBody());
        $count = count($this->events($a)) + count($this->events($b));

        // The same request again is refused and records nothing.
        $this->merge($a, $b);
        $this->assertResponseCode(400);
        $this->assertSame($count, count($this->events($a)) + count($this->events($b)));
        // Into a guest that was itself merged.
        $this->merge($c, $a);
        $this->assertResponseCode(400);
        // A guest that has others merged into it cannot be merged away: no chains, no re-pointing (M4).
        $this->merge($b, $c);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('Unmerge those first', (string)$this->_response->getBody());
        $this->assertSame($b, $this->mergedInto($a));
        $this->assertNull($this->mergedInto($b));
    }

    public function testThePreviewShowsFillAndConflictsAndChangesNothing(): void
    {
        $retired = $this->guest('Ana Cruz', ['email' => 'old@example.test', 'address' => 'Cebu']);
        $survivor = $this->guest('Ana Cruz', ['email' => 'new@example.test']);
        $events = count($this->events($retired)) + count($this->events($survivor));

        $this->callAs($this->mergerToken, 'POST', "/api/guests/$retired/merge-preview", ['into_id' => $survivor]);
        $this->assertResponseOk((string)$this->_response->getBody());
        $preview = $this->responseJson()['preview'];
        $this->assertSame('Cebu', $preview['fill']['address']);
        $this->assertSame('old@example.test', $preview['conflicts']['email']['retired']);
        $this->assertArrayNotHasKey('full_name', $preview['conflicts']);
        $this->assertNull($this->mergedInto($retired));
        $this->assertSame($events, count($this->events($retired)) + count($this->events($survivor)));
    }

    public function testReadsFollowTheFamilyAndAMergedGuestLeavesTheWorkingLists(): void
    {
        $retired = $this->guest('Ana Cruz', ['email' => 'ana@example.test']);
        $survivor = $this->guest('Ana Cruz Santos', ['email' => 'ana@example.test']);
        $this->booking($retired, -9, 'checked_out');
        $this->booking($survivor, -3, 'checked_out');
        $this->merge($retired, $survivor, ['fields' => ['full_name' => 'survivor']]);
        $this->assertResponseOk((string)$this->_response->getBody());

        // Lists, search, stats and the look-alike match never show the merged guest.
        $this->callAs($this->mergerToken, 'GET', '/api/guests');
        $ids = array_column($this->responseJson()['guests'], 'id');
        $this->assertContains($survivor, $ids);
        $this->assertNotContains($retired, $ids);
        $this->callAs($this->mergerToken, 'POST', '/api/guests/search', ['q' => 'Ana Cruz']);
        $this->assertNotContains($retired, array_column($this->responseJson()['guests'], 'id'));
        $this->callAs($this->mergerToken, 'POST', '/api/guests/match', ['full_name' => 'Ana Cruz', 'email' => 'ana@example.test']);
        $this->assertSame([], $this->responseJson()['duplicates']);
        $this->callAs($this->mergerToken, 'GET', '/api/guests/stats');
        $this->assertSame(1, $this->responseJson()['stats']['total'], 'only the survivor counts');

        // The survivor's screen carries the stays of both; the merged guest says where it went.
        $this->callAs($this->mergerToken, 'GET', "/api/guests/$survivor");
        $guest = $this->responseJson()['guest'];
        $this->assertSame([['id' => $retired, 'name' => 'Ana Cruz']], $guest['merged_from']);
        $this->assertNull($guest['merged_into']);
        $this->assertCount(2, $guest['reservations']);
        $this->callAs($this->mergerToken, 'GET', "/api/guests/$retired");
        $this->assertResponseOk();
        $this->assertSame(['id' => $survivor, 'name' => 'Ana Cruz Santos'], $this->responseJson()['guest']['merged_into']);

        // The survivor's history includes the merged guest's events.
        $this->callAs($this->mergerToken, 'GET', "/api/guests/$survivor/history");
        $this->assertResponseOk();
        $types = array_column($this->responseJson()['events'], 'event');
        $this->assertContains(GuestEventsTable::MERGE_RECEIVED, $types);
        $this->assertContains(GuestEventsTable::MERGED_AWAY, $types);

        // The merged guest is read-only.
        $this->callAs($this->adminToken, 'PATCH', "/api/guests/$retired", ['address' => 'Manila']);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('merged into Ana Cruz Santos', (string)$this->_response->getBody());
    }

    public function testTheExportSkipsAMergedGuestAndTheSurvivorCarriesItsStays(): void
    {
        $retired = $this->guest('Ana Cruz');
        $survivor = $this->guest('Ana Santos');
        foreach ([[$retired, -9], [$survivor, -3]] as [$guest, $offset]) {
            $this->booking($guest, $offset, 'checked_out');
        }
        $this->merge($retired, $survivor, ['fields' => ['full_name' => 'survivor']]);
        $this->assertResponseOk((string)$this->_response->getBody());

        $this->callAs($this->adminToken, 'GET', '/api/guests/export?from=' . $this->day(-1) . '&to=' . $this->day(1));
        $this->assertResponseOk();
        $csv = (string)$this->_response->getBody();
        $this->assertStringContainsString('Ana Santos', $csv);
        $this->assertStringNotContainsString('Ana Cruz', $csv);
        $row = str_getcsv(explode("\n", trim($csv))[1] ?? '');
        $this->assertSame('2', $row[6], 'the survivor carries both stays');
        $this->assertSame($this->day(-9), $row[7], $csv);
        $this->assertSame($this->day(-3), $row[8], $csv);
    }

    public function testNewRecordsOnAMergedGuestAreRefusedAtEveryEntryPoint(): void
    {
        $retired = $this->guest('Ana Cruz', ['email' => 'ana@example.test']);
        $survivor = $this->guest('Ana Santos');
        $booked = $this->booking($retired, 5, 'booked');
        $this->merge($retired, $survivor, ['fields' => ['full_name' => 'survivor']]);
        $this->assertResponseOk((string)$this->_response->getBody());

        // (a) and (g): a new reservation naming the guest, and completing the guest's details.
        $this->callAs($this->adminToken, 'POST', '/api/reservations', [
            'room_id' => $this->roomId, 'source' => 'walk_in', 'guest_id' => $retired, 'total_guests' => 1,
            'check_in' => $this->day(0), 'check_out' => $this->day(1), 'contact_number' => '0999',
        ]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('merged into Ana Santos', (string)$this->_response->getBody());
        $this->assertNull($this->getTableLocator()->get('Guests')->get($retired)->contact_number);
        // (a) a rebook is a new reservation naming the guest.
        $this->callAs($this->adminToken, 'POST', "/api/reservations/$booked/rebook", [
            'source' => 'direct', 'check_in' => $this->day(7), 'check_out' => $this->day(8), 'reason' => 'Moved',
        ]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('merged into', (string)$this->_response->getBody());
        // (c) a new sale naming the guest outside a stay.
        $this->callAs($this->adminToken, 'POST', '/api/food-orders', [
            'items' => [['description' => 'Water', 'price' => 50, 'quantity' => 1]],
            'payment_status' => 'paid', 'payment_method' => 'cash', 'guest_id' => $retired,
        ]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('merged into', (string)$this->_response->getBody());
        // (d) a new deposit for the guest.
        $context = new EventContext($this->userIdFor($this->adminToken), 'admin', $this->propertyId, 'test-' . uniqid());
        try {
            $this->getTableLocator()->get('Deposits')->receive(
                $context,
                $this->propertyId,
                $booked,
                $retired,
                100.0,
                'cash',
            );
            $this->fail('A deposit for a merged guest must be refused.');
        } catch (BadRequestException $e) {
            $this->assertStringContainsString('merged into Ana Santos', $e->getMessage());
        }
        // (e) a new invoice outside an existing stay; a reservation's own charge still opens one.
        $invoices = $this->getTableLocator()->get('Invoices');
        try {
            $invoices->openInvoiceFor($context, $this->propertyId, $retired);
            $this->fail('A new invoice for a merged guest must be refused.');
        } catch (BadRequestException $e) {
            $this->assertStringContainsString('merged into Ana Santos', $e->getMessage());
        }
        $this->assertSame($retired, (int)$invoices->openInvoiceFor($context, $this->propertyId, $retired, $booked)->guest_id);
        // (f) PATCH on the merged guest is covered in the family test; the survivor still edits.
        $this->callAs($this->adminToken, 'PATCH', "/api/guests/$survivor", ['address' => 'Davao']);
        $this->assertResponseOk((string)$this->_response->getBody());
    }

    public function testAMidStayMergeDoesNotBlockTheStay(): void
    {
        $stay = $this->walkIn('Ben Reyes');
        $retired = (int)$stay['guest_id'];
        $survivor = $this->guest('Benjamin Reyes');
        $this->merge($retired, $survivor, ['fields' => ['full_name' => 'survivor']]);
        $this->assertResponseOk((string)$this->_response->getBody());

        // A charge to the room of the stay on the merged id still posts (M12).
        $this->callAs($this->deskToken, 'POST', '/api/food-orders', [
            'items' => [['description' => 'Breakfast', 'price' => 150, 'quantity' => 1]],
            'payment_status' => 'charge_to_room', 'guest_id' => $retired,
        ]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        // A paid sale for the guest of a stay that is in house still goes through too (same exception as the invoice).
        $this->callAs($this->deskToken, 'POST', '/api/food-orders', [
            'items' => [['description' => 'Water', 'price' => 50, 'quantity' => 1]],
            'payment_status' => 'paid', 'payment_method' => 'cash', 'guest_id' => $retired,
        ]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        // Post room charge, check-out and settle carry on.
        $this->callAs($this->deskToken, 'POST', '/api/reservations/' . $stay['id'] . '/post-room-charge');
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->callAs($this->deskToken, 'POST', '/api/reservations/' . $stay['id'] . '/check-out');
        $this->assertResponseOk((string)$this->_response->getBody());
        $invoice = $this->getTableLocator()->get('Invoices')->find()->where(['guest_id' => $retired])->firstOrFail();
        $this->assertSame('open', $invoice->status);
        $this->assertGreaterThan(0.0, (float)$invoice->total);
    }

    public function testUnmergeRestoresWhatTheMergeWroteAndLeavesWhatChangedSince(): void
    {
        $retired = $this->guest('Ana Cruz', ['contact_number' => '0917', 'address' => 'Cebu']);
        $survivor = $this->guest('Ana Cruz');
        $this->merge($retired, $survivor);
        $this->assertResponseOk((string)$this->_response->getBody());
        // A Manager changes the address afterwards; the phone stays as the merge wrote it.
        $this->callAs($this->adminToken, 'PATCH', "/api/guests/$survivor", ['address' => 'Manila']);
        $this->assertResponseOk((string)$this->_response->getBody());

        $this->callAs($this->mergerToken, 'POST', "/api/guests/$retired/unmerge", []);
        $this->assertResponseCode(400);
        $this->assertSame($survivor, $this->mergedInto($retired));

        $this->callAs($this->mergerToken, 'POST', "/api/guests/$retired/unmerge", ['reason' => 'They are two people']);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertNull($this->mergedInto($retired));
        $back = $this->getTableLocator()->get('Guests')->get($survivor);
        $this->assertNull($back->contact_number, 'restored: untouched since the merge');
        $this->assertSame('Manila', $back->address, 'left as it is: changed since');
        $unmerged = $this->events($retired, GuestEventsTable::UNMERGED)[0];
        $this->assertSame('They are two people', $unmerged->reason);
        $this->assertSame(['contact_number'], $unmerged->changes['restored']);
        $this->assertSame(['address'], $unmerged->changes['left_as_is']);
        // What came back onto the survivor is its own history line.
        $details = $this->events($survivor, GuestEventsTable::DETAILS_UPDATED);
        $this->assertNotSame([], $details);
        // The guest is an ordinary guest again, and the second unmerge is refused.
        $this->callAs($this->mergerToken, 'GET', '/api/guests');
        $this->assertContains($retired, array_column($this->responseJson()['guests'], 'id'));
        $this->callAs($this->mergerToken, 'POST', "/api/guests/$retired/unmerge", ['reason' => 'Again']);
        $this->assertResponseCode(400);
    }

    public function testAMergeAcrossAPairOfDifferentIdsOnlyOneWins(): void
    {
        // A into B, then B into C: the second sees the merged-in guest after its locks and is refused (M5).
        $a = $this->guest('Pat Lim');
        $b = $this->guest('Pat Lim');
        $c = $this->guest('Pat Lim');
        $this->merge($a, $b);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->merge($b, $c);
        $this->assertResponseCode(400);
        $this->assertNull($this->mergedInto($b));
        // The other order: B into C first, then A into B is refused (B was merged into C).
        $a2 = $this->guest('Pat Lim');
        $b2 = $this->guest('Pat Lim');
        $c2 = $this->guest('Pat Lim');
        $this->merge($b2, $c2);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->merge($a2, $b2);
        $this->assertResponseCode(400);
        $this->assertNull($this->mergedInto($a2));
    }

    public function testCollectionFiguresAreTheSameBeforeAndAfterAMerge(): void
    {
        $retired = $this->guest('Cy Dela Cruz');
        $survivor = $this->guest('Cy Dela Cruz');
        $now = DateTime::now();
        $this->insertRow('Invoices', [
            'property_id' => $this->propertyId, 'guest_id' => $retired, 'total' => 1000, 'status' => 'settled', 'settled_at' => $now,
        ]);
        $this->insertRow('Invoices', [
            'property_id' => $this->propertyId, 'guest_id' => $survivor, 'total' => 300, 'status' => 'open',
        ]);
        $read = function (): array {
            $this->callAs($this->adminToken, 'GET', '/api/finance/collections');
            $this->assertResponseOk((string)$this->_response->getBody());

            return $this->responseJson()['collection'];
        };
        $before = $read();
        $this->assertEquals(1000, $before['total']);
        $this->assertEquals(300, $before['outstanding']['total']);
        $this->merge($retired, $survivor);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->assertEquals($before, $read(), 'a merge changes no money figure');
        $this->callAs($this->mergerToken, 'POST', "/api/guests/$retired/unmerge", [
            'reason' => 'Two different people after all',
        ]);
        $this->assertEquals($before, $read(), 'nor does an unmerge');
    }

    public function testAMergeWaitsForTheOtherMergeHoldingTheSameGuest(): void
    {
        // Another request is moving B into C (uncommitted) while we try A into B: ours waits for B,
        // re-reads it after its locks (M5) and is refused because B is no longer a survivor-able guest.
        $a = $this->guest('Dee Tan');
        $b = $this->guest('Dee Tan');
        $c = $this->guest('Dee Tan');
        $this->whileAnotherHolds(
            [['UPDATE guests SET merged_into_id = ? WHERE id = ?', [$c, $b]]],
            function () use ($a, $b): void {
                $this->merge($a, $b);
            },
        );
        $this->assertResponseCode(400);
        $this->assertNull($this->mergedInto($a), 'the second merge changed nothing');
        $this->assertSame($this->mergedInto($b), $c);
        $this->assertSame([], $this->events($a));
    }

    public function testMergeUnmergeAndTheFinderAreRefusedInReadOnlyAndInASupportSession(): void
    {
        $a = $this->guest('Eli Sy');
        $b = $this->guest('Eli Sy');
        $this->merge($a, $b);
        $this->assertResponseOk((string)$this->_response->getBody());
        $c = $this->guest('Fay Go');
        $d = $this->guest('Fay Go');

        // A support session is read-only: the platform owner holds none of the three.
        $this->callAs($this->ownerToken, 'POST', '/api/platform/support-sessions', [
            'property_id' => $this->propertyId, 'reason' => 'Checking a merge question',
        ]);
        $this->assertResponseCode(201);
        $this->merge($c, $d, [], $this->ownerToken);
        $this->assertResponseCode(403);
        $this->callAs($this->ownerToken, 'POST', "/api/guests/$a/unmerge", ['reason' => 'Checking a merge question']);
        $this->assertResponseCode(403);
        $this->callAs($this->ownerToken, 'POST', '/api/guests/duplicates', []);
        $this->assertResponseCode(403);

        // A hotel in its read-only period keeps its views but loses all three.
        $this->usePhase(Subscription::MODE_READ_ONLY);
        $this->getTableLocator()->get('Properties')->updateAll(
            ['subscription_expires_at' => BusinessTime::today()->subDays(10)->format('Y-m-d')],
            ['id' => $this->propertyId],
        );
        $this->merge($c, $d);
        $this->assertResponseCode(403);
        $this->callAs($this->mergerToken, 'POST', "/api/guests/$a/unmerge", ['reason' => 'Checking a merge question']);
        $this->assertResponseCode(403);
        $this->callAs($this->mergerToken, 'POST', '/api/guests/duplicates', []);
        $this->assertResponseCode(403);
        $this->assertNull($this->mergedInto($c));
        $this->assertSame($this->mergedInto($a), $b);
    }

    public function testTheCandidateFinderListsLookAlikePairsAndNeverAMergedGuest(): void
    {
        $a = $this->guest('Ana Cruz', ['email' => 'ana@example.test']);
        $b = $this->guest('Ana Cruz', ['email' => 'ana@example.test']);
        $c = $this->guest('Ana Cruz', ['contact_number' => '0917']);
        $d = $this->guest('Ana Cruz', ['contact_number' => '0917']);
        $this->guest('Ana Cruz');
        $this->callAs($this->mergerToken, 'POST', '/api/guests/duplicates');
        $this->assertResponseOk((string)$this->_response->getBody());
        $pairs = array_map(fn($p) => [$p['a']['id'], $p['b']['id']], $this->responseJson()['pairs']);
        $this->assertContains([$a, $b], $pairs);
        $this->assertContains([$c, $d], $pairs);
        $this->assertCount(2, $pairs);
        $this->assertFalse($this->responseJson()['capped']);

        $this->merge($b, $a);
        $this->assertResponseOk((string)$this->_response->getBody());
        $this->callAs($this->mergerToken, 'POST', '/api/guests/duplicates');
        $pairs = array_map(fn($p) => [$p['a']['id'], $p['b']['id']], $this->responseJson()['pairs']);
        $this->assertSame([[$c, $d]], $pairs);
    }
}
