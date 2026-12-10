<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Auth\Permissions;
use App\Auth\RoleDefinitions;
use App\Event\EventContext;
use App\Model\BusinessTime;
use App\Model\Finance\Collections;
use App\Model\Subscription;
use Cake\Database\Connection;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Void & Reissue, slice VR1 (contract specs/void-reissue-contract.md draft 3): a settled room-charge invoice is
 * asked to be voided, approved by the right person (HIGHER, PEER, SELF), and replaced by an open invoice that
 * carries its lines, its deposits and one credit line for the cash it took. No built-in role holds the three
 * permissions yet, so the people here hold test-made custom roles:
 * the requester (void_request, void_view, void_approve), a higher person (those plus invoice view),
 * a peer (the requester's set again) and a lower person (approve only).
 */
class InvoiceVoidsApiTest extends TestCase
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
    private string $requesterToken;
    private string $higherToken;
    private string $peerToken;
    private string $lowerToken;
    private string $otherToken;
    private int $roomId;
    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tag = uniqid();
        /** @var \Cake\Database\Connection $connection */
        $connection = $this->getTableLocator()->get('Roles')->getConnection();
        $this->connection = $connection;
        $this->propertyId = $this->createProperty('Voiding Inn');
        $this->otherPropertyId = $this->createProperty('Other Voiding Inn');
        $this->ownerToken = $this->makeUser(null, 'owner', "vr-owner-{$this->tag}@example.test");
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "vr-admin-{$this->tag}@example.test");
        // The Manager preset now holds the void permissions (VR5), so the test people are built from it:
        // the requester and the peer hold the Manager's set, the higher person the Property Owner's (a strict
        // superset), the lower person a subset. The built-in Manager (adminToken) is a peer of the requester.
        $manager = Permissions::ROLE_GRANTS['admin'];
        $owner = Permissions::ROLE_GRANTS['property_owner'];
        $this->requesterToken = $this->holder($this->propertyId, 'requester', $manager);
        $this->higherToken = $this->holder($this->propertyId, 'higher', $owner);
        $this->peerToken = $this->holder($this->propertyId, 'peer', $manager);
        $this->lowerToken = $this->holder($this->propertyId, 'lower', [Permissions::FINANCE_INVOICE_VOID_APPROVE]);
        $this->otherToken = $this->holder($this->otherPropertyId, 'other', $manager);
        $this->roomId = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'V-1', 'room_type' => 'Deluxe', 'status' => 'available',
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
    private function holder(int $propertyId, string $who, array $permissions): string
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
            "VR $who {$this->tag}",
            'For tests',
            null,
            $permissions,
        );
        $token = $this->makeUser($propertyId, 'receptionist', "vr-$who-{$this->tag}@example.test");
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['role_id' => (int)$role->id],
            ['user_id' => $this->userIdFor($token)],
        );

        return $token;
    }

    private function day(int $offset): string
    {
        return BusinessTime::today()->addDays($offset)->format('Y-m-d');
    }

    /**
     * A settled room-charge invoice: a two-night walk-in stay at 1,000 a night, its room charge posted and
     * settled. With `$deposit`, a deposit of that amount is applied to it first (so the balance paid is less).
     *
     * @return array{invoice: int, reservation: int, guest: int}
     */
    private function settledInvoice(string $name = 'Vera Cruz', float $deposit = 0.0): array
    {
        $roomId = $this->insertRow('Rooms', [
            'property_id' => $this->propertyId, 'room_number' => 'V-' . uniqid(), 'room_type' => 'Deluxe', 'status' => 'available',
        ]);
        $this->callAs($this->adminToken, 'POST', '/api/reservations', [
            'room_id' => $roomId, 'source' => 'walk_in', 'guest_name' => $name, 'total_guests' => 1,
            'check_in' => $this->day(0), 'check_out' => $this->day(2),
        ]);
        $this->assertResponseCode(201, (string)$this->_response->getBody());
        $stay = $this->responseJson()['reservation'];
        $this->callAs($this->adminToken, 'POST', '/api/reservations/' . $stay['id'] . '/post-room-charge');
        $this->assertResponseOk((string)$this->_response->getBody());
        $invoice = $this->getTableLocator()->get('Invoices')->find()
            ->where(['property_id' => $this->propertyId, 'reservation_id' => $stay['id']])->firstOrFail();
        if ($deposit > 0) {
            $this->insertRow('Deposits', [
                'property_id' => $this->propertyId, 'reservation_id' => $stay['id'], 'guest_id' => $stay['guest_id'],
                'amount' => $deposit, 'method' => 'cash', 'received_at' => DateTime::now(), 'state' => 'applied',
                'applied_invoice_id' => $invoice->id,
            ]);
        }
        $this->callAs($this->adminToken, 'POST', '/api/invoices/' . $invoice->id . '/settle', []);
        $this->assertResponseOk((string)$this->_response->getBody());

        return ['invoice' => (int)$invoice->id, 'reservation' => (int)$stay['id'], 'guest' => (int)$stay['guest_id']];
    }

    private function requestVoid(int $invoiceId, ?string $token = null, array $extra = []): void
    {
        $this->callAs($token ?? $this->requesterToken, 'POST', "/api/invoices/$invoiceId/void-request", $extra + [
            'reason' => 'The referral discount was entered wrongly',
            'intended_total' => 1800, 'intended_difference' => -200,
        ]);
    }

    private function approve(int $requestId, string $token, array $extra = []): void
    {
        $this->callAs($token, 'POST', "/api/invoice-voids/$requestId/approve", $extra + ['reason' => 'Checked against the folio']);
    }

    private function requested(int $invoiceId): int
    {
        $this->requestVoid($invoiceId);
        $this->assertResponseCode(201, (string)$this->_response->getBody());

        return (int)$this->responseJson()['void_request']['id'];
    }

    private function body(): string
    {
        return (string)$this->_response->getBody();
    }

    private function eventTypes(int $invoiceId): array
    {
        return $this->getTableLocator()->get('InvoiceEvents')->find()->where(['invoice_id' => $invoiceId])
            ->orderBy(['id' => 'ASC'])->all()->extract('event_type')->toList();
    }

    public function testManagerAndAccountantHoldTheVoidPermissionsAndFrontDeskDoesNot(): void
    {
        $invoice = $this->settledInvoice();
        $desk = $this->makeUser($this->propertyId, 'receptionist', "vr-desk-{$this->tag}@example.test");
        $this->callAs($desk, 'POST', "/api/invoices/{$invoice['invoice']}/void-request", [
            'reason' => 'A long enough reason here', 'intended_total' => 1,
        ]);
        $this->assertResponseCode(403);
        $this->callAs($desk, 'GET', '/api/invoice-voids');
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'GET', '/api/invoice-voids');
        $this->assertResponseOk();
        $accountant = Permissions::ROLE_GRANTS['accountant'];
        $this->assertContains(Permissions::FINANCE_INVOICE_VOID_REQUEST, $accountant);
        $this->assertContains(Permissions::FINANCE_INVOICE_VOID_VIEW, $accountant);
        $this->assertNotContains(Permissions::FINANCE_INVOICE_VOID_APPROVE, $accountant);
    }

    public function testARequestNeedsAReasonAndASettledRoomChargeInvoice(): void
    {
        $invoice = $this->settledInvoice();
        $id = $invoice['invoice'];
        $this->requestVoid($id, null, ['reason' => 'too short']);
        $this->assertResponseCode(400);
        $this->requestVoid($id, null, ['reason' => '              short   ']);
        $this->assertResponseCode(400);
        $this->requestVoid($id, null, ['intended_total' => 'abc']);
        $this->assertResponseCode(400);

        // An open invoice, and one that holds no room charge, are refused.
        $openGuest = $this->insertRow('Guests', ['property_id' => $this->propertyId, 'full_name' => 'Open Guest', 'guest_type' => 'local']);
        $open = $this->insertRow('Invoices', ['property_id' => $this->propertyId, 'guest_id' => $openGuest, 'total' => 100, 'status' => 'open']);
        $this->requestVoid($open);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('settled', $this->body());
        $pos = $this->insertRow('Invoices', [
            'property_id' => $this->propertyId, 'guest_id' => $openGuest, 'total' => 100, 'status' => 'settled', 'settled_at' => DateTime::now(),
        ]);
        $this->requestVoid($pos);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('room charge', $this->body());

        // Nothing was recorded by the refusals; the request then goes through once.
        $this->assertSame([], $this->getTableLocator()->get('InvoiceVoidRequests')->find()->all()->toList());
        $this->requestVoid($id);
        $this->assertResponseCode(201, $this->body());
        $request = $this->responseJson()['void_request'];
        $this->assertSame('pending', $request['status']);
        $this->assertEquals(-200, $request['intended_difference']);
        $this->requestVoid($id);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('already requested', $this->body());
        $events = $this->eventTypes($id);
        $this->assertSame('void_requested', end($events));
        $this->assertSame(1, count(array_keys($this->eventTypes($id), 'void_requested', true)));
    }

    public function testOnlyTheRequesterWithdrawsAndANewRequestMayFollow(): void
    {
        $id = $this->settledInvoice()['invoice'];
        $request = $this->requested($id);
        $this->callAs($this->peerToken, 'POST', "/api/invoices/$id/void-withdraw", ['reason' => 'I did not ask for this']);
        $this->assertResponseCode(400, $this->body());
        $this->assertStringContainsString('person who asked', $this->body());
        $this->callAs($this->requesterToken, 'POST', "/api/invoices/$id/void-withdraw", ['reason' => 'ok']);
        $this->assertResponseCode(400);
        $this->callAs($this->requesterToken, 'POST', "/api/invoices/$id/void-withdraw", ['reason' => 'Asked by mistake']);
        $this->assertResponseOk($this->body());
        $this->assertSame('withdrawn', $this->responseJson()['void_request']['status']);
        $this->callAs($this->requesterToken, 'POST', "/api/invoices/$id/void-withdraw", ['reason' => 'Asked by mistake']);
        $this->assertResponseCode(400, 'a second withdrawal finds nothing pending');
        $this->assertContains('void_withdrawn', $this->eventTypes($id));
        $second = $this->requested($id);
        $this->assertGreaterThan($request, $second);
    }

    public function testTheApprovalOrderHigherThenPeerThenSelf(): void
    {
        $id = $this->settledInvoice()['invoice'];
        $request = $this->requested($id);

        // A higher approver exists: the requester, a peer and a lower person are all refused.
        $this->approve($request, $this->requesterToken);
        $this->assertResponseCode(403);
        $this->approve($request, $this->peerToken);
        $this->assertResponseCode(403);
        $this->approve($request, $this->lowerToken);
        $this->assertResponseCode(403);
        $this->callAs($this->requesterToken, 'GET', '/api/invoice-voids');
        $row = $this->responseJson()['void_requests'][0];
        $this->assertSame('none', $row['my_basis']);
        $this->assertSame('HIGHER', $row['waits_for']);
        $this->callAs($this->higherToken, 'GET', '/api/invoice-voids');
        $this->assertSame('HIGHER', $this->responseJson()['void_requests'][0]['my_basis']);
        // Platform Owner never approves a hotel's void.
        $this->approve($request, $this->ownerToken);
        $this->assertResponseCode(403);
        $this->assertNull($this->getTableLocator()->get('Invoices')->get($id)->voided_at);

        // Waited three days: the peer may decide, flagged.
        $this->getTableLocator()->get('InvoiceVoidRequests')->updateAll(
            ['requested_at' => DateTime::now()->subDays(4)],
            ['id' => $request],
        );
        $this->approve($request, $this->peerToken);
        $this->assertResponseOk($this->body());
        $this->assertSame('PEER_AFTER_WAIT', $this->responseJson()['void_request']['approval_basis']);
    }

    public function testAHigherApproverDecidesAndAPeerDecidesWhenThereIsNoHigher(): void
    {
        $id = $this->settledInvoice()['invoice'];
        $request = $this->requested($id);
        $this->approve($request, $this->higherToken, ['reason' => 'abc']);
        $this->assertResponseCode(400, 'a reason of at least 5 characters');
        $this->approve($request, $this->higherToken);
        $this->assertResponseOk($this->body());
        $this->assertSame('HIGHER', $this->responseJson()['void_request']['approval_basis']);
        $this->assertSame('HIGHER', $this->getTableLocator()->get('InvoiceVoidRequests')->get($request)->approval_basis);

        // Without the higher person, in a new stay: a peer decides, the requester still may not.
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['ended_at' => DateTime::now()],
            ['user_id' => $this->userIdFor($this->higherToken)],
        );
        $second = $this->settledInvoice('Wen Diaz')['invoice'];
        $request2 = $this->requested($second);
        $this->approve($request2, $this->requesterToken);
        $this->assertResponseCode(403);
        $this->approve($request2, $this->peerToken);
        $this->assertResponseOk($this->body());
        $this->assertSame('PEER', $this->responseJson()['void_request']['approval_basis']);
    }

    public function testSelfApprovalIsTheLastResortAndFlagged(): void
    {
        $id = $this->settledInvoice()['invoice'];
        $this->endMemberships([$this->higherToken, $this->peerToken, $this->lowerToken, $this->adminToken]);
        $request = $this->requested($id);
        $this->approve($request, $this->requesterToken);
        $this->assertResponseCode(400, 'confirmation is required');
        $this->assertStringContainsString('confirm', $this->body());
        $this->approve($request, $this->requesterToken, ['confirm_self_approval' => true, 'reason' => 'Short reason']);
        $this->assertResponseCode(400);
        $this->approve($request, $this->requesterToken, [
            'confirm_self_approval' => true, 'reason' => 'Nobody else can approve this correction today',
        ]);
        $this->assertResponseOk($this->body());
        $this->assertSame('SELF_APPROVED_NO_HIGHER_APPROVER', $this->responseJson()['void_request']['approval_basis']);
        $event = $this->getTableLocator()->get('InvoiceEvents')->find()
            ->where(['invoice_id' => $id, 'event_type' => 'void_approved'])->firstOrFail();
        $this->assertSame('SELF_APPROVED_NO_HIGHER_APPROVER', $event->approval_basis);
    }

    public function testApprovingVoidsTheOriginalAndOpensTheReplacementWithItsLinesAndTheCashCredit(): void
    {
        $invoice = $this->settledInvoice();
        $id = $invoice['invoice'];
        $lines = $this->getTableLocator()->get('InvoiceLines');
        $before = $lines->find()->where(['invoice_id' => $id])->orderBy(['id' => 'ASC'])->disableHydration()->all()->toList();
        $original = $this->getTableLocator()->get('Invoices')->get($id);
        $this->assertSame('settled', $original->status);
        $request = $this->requested($id);
        $this->approve($request, $this->higherToken);
        $this->assertResponseOk($this->body());
        $replacementId = (int)$this->responseJson()['replacement']['id'];

        // #A: only the void columns changed; lines, status and settlement are untouched.
        $voided = $this->getTableLocator()->get('Invoices')->get($id);
        $this->assertSame('settled', $voided->status);
        $this->assertNotNull($voided->voided_at);
        $this->assertSame($replacementId, (int)$voided->replaced_by_invoice_id);
        $this->assertEquals($original->total, $voided->total);
        $this->assertEquals($original->settled_at, $voided->settled_at);
        $this->assertEquals($before, $lines->find()->where(['invoice_id' => $id])->orderBy(['id' => 'ASC'])->disableHydration()->all()->toList());

        // #B: open, same guest and reservation, the lines copied with their source links, one cash credit.
        $replacement = $this->getTableLocator()->get('Invoices')->get($replacementId);
        $this->assertSame('open', $replacement->status);
        $this->assertSame($id, (int)$replacement->replaces_invoice_id);
        $this->assertSame($invoice['guest'], (int)$replacement->guest_id);
        $this->assertSame($invoice['reservation'], (int)$replacement->reservation_id);
        $copied = $lines->find()->where(['invoice_id' => $replacementId, 'source_type !=' => 'void_credit'])->all();
        $this->assertCount(count($before), $copied);
        $credit = $lines->find()->where(['invoice_id' => $replacementId, 'source_type' => 'void_credit'])->firstOrFail();
        $this->assertSame($id, (int)$credit->source_id);
        $this->assertEquals(-2000, $credit->amount, 'the cash #A collected');
        $this->assertEquals(0, $replacement->total, 'what is owed before any correction: nothing');

        // The ledger: request, approval and void on #A, the reissue on #B; one request row closed.
        $this->assertSame(
            ['void_requested', 'void_approved', 'voided'],
            array_slice($this->eventTypes($id), -3),
        );
        $this->assertContains('reissued_from', $this->eventTypes($replacementId));
        $row = $this->getTableLocator()->get('InvoiceVoidRequests')->get($request);
        $this->assertSame('approved', $row->status);
        $this->assertNull($row->open_flag);
        $this->assertSame($replacementId, (int)$row->replacement_invoice_id);
        $this->assertEquals(-200, $this->getTableLocator()->get('InvoiceEvents')->find()
            ->where(['invoice_id' => $id, 'event_type' => 'voided'])->firstOrFail()->difference);

        // A second approve is refused and records nothing.
        $events = count($this->eventTypes($id));
        $this->approve($request, $this->higherToken);
        $this->assertResponseCode(400);
        $this->assertCount($events, $this->eventTypes($id));
        $this->assertSame(
            1,
            $this->getTableLocator()->get('Invoices')->find()->where(['replaces_invoice_id' => $id])->count(),
        );
    }

    public function testADepositAppliedToTheOriginalMovesToTheReplacement(): void
    {
        $invoice = $this->settledInvoice('Dina Ramos', 500.0);
        $id = $invoice['invoice'];
        $request = $this->requested($id);
        $this->approve($request, $this->higherToken);
        $this->assertResponseOk($this->body());
        $replacementId = (int)$this->responseJson()['replacement']['id'];
        $deposit = $this->getTableLocator()->get('Deposits')->find()->where(['reservation_id' => $invoice['reservation']])->firstOrFail();
        $this->assertSame('applied', $deposit->state);
        $this->assertSame($replacementId, (int)$deposit->applied_invoice_id);
        $this->assertSame(1, $this->getTableLocator()->get('DepositEvents')->find()
            ->where(['deposit_id' => $deposit->id, 'event_type' => 'reapplied'])->count());
        $replacement = $this->getTableLocator()->get('Invoices')->get($replacementId);
        $credit = $this->getTableLocator()->get('InvoiceLines')->find()
            ->where(['invoice_id' => $replacementId, 'source_type' => 'void_credit'])->firstOrFail();
        $this->assertEquals(-1500, $credit->amount, 'the balance paid, not the deposit');
        $this->assertEquals(500, $replacement->total, 'the deposit still covers what is left');
    }

    public function testAfterTheVoidTheReplacementIsTheCurrentInvoiceAndTheOriginalGivesNothingBack(): void
    {
        $invoice = $this->settledInvoice();
        $id = $invoice['invoice'];
        $request = $this->requested($id);
        $this->approve($request, $this->higherToken);
        $this->assertResponseOk($this->body());
        $replacementId = (int)$this->responseJson()['replacement']['id'];

        // The room charge answers "posted" on the replacement, so it cannot post twice (VN11).
        $this->assertSame(
            $replacementId,
            (int)$this->getTableLocator()->get('Invoices')->invoiceForLine('reservation', $invoice['reservation'])->id,
        );
        $this->callAs($this->adminToken, 'POST', '/api/reservations/' . $invoice['reservation'] . '/post-room-charge');
        $this->assertSame(
            1,
            $this->getTableLocator()->get('InvoiceLines')->find('active')
                ->where(['source_type' => 'reservation', 'source_id' => $invoice['reservation']])->count(),
        );
        $this->callAs($this->adminToken, 'GET', '/api/reservations/' . $invoice['reservation']);
        $this->assertSame('billed', $this->responseJson()['reservation']['billing_state']);

        // No refund against the voided invoice.
        $this->callAs($this->adminToken, 'POST', "/api/invoices/$id/refund", [
            'reason' => 'Guest was overcharged', 'amount' => 100, 'method' => 'cash', 'refund_key' => 'rk-' . uniqid(),
        ]);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('voided and replaced', $this->body());

        // The screens read the void block and state.
        $this->callAs($this->higherToken, 'GET', "/api/invoices/$id");
        $this->assertResponseOk($this->body());
        $void = $this->responseJson()['invoice']['void'];
        $this->assertSame('voided', $void['state']);
        $this->assertSame($replacementId, $void['replaced_by']['id']);
        $this->callAs($this->higherToken, 'GET', "/api/invoices/$replacementId");
        $this->assertSame('replacement', $this->responseJson()['invoice']['void']['state']);
    }

    public function testNoMoneyFigureMovesWhenAnInvoiceIsVoided(): void
    {
        $invoice = $this->settledInvoice();
        $read = function (): array {
            $this->callAs($this->adminToken, 'GET', '/api/finance/collections');
            $this->assertResponseOk($this->body());

            return $this->responseJson()['collection'];
        };
        $before = $read();
        $this->assertEquals(2000, $before['total']);
        $request = $this->requested($invoice['invoice']);
        $this->approve($request, $this->higherToken);
        $this->assertResponseOk($this->body());
        $after = $read();
        $this->assertEquals($before['total'], $after['total'], 'the original stays collected on its day');
        $this->assertEquals($before['outstanding']['total'], $after['outstanding']['total'], 'the replacement owes nothing yet');
    }

    public function testAGuestWithAnotherOpenInvoiceBlocksTheApproval(): void
    {
        $invoice = $this->settledInvoice();
        $this->insertRow('Invoices', ['property_id' => $this->propertyId, 'guest_id' => $invoice['guest'], 'total' => 50, 'status' => 'open']);
        $request = $this->requested($invoice['invoice']);
        $this->approve($request, $this->higherToken);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('another open invoice', $this->body());
        $this->assertNull($this->getTableLocator()->get('Invoices')->get($invoice['invoice'])->voided_at);
        $this->assertSame('pending', $this->getTableLocator()->get('InvoiceVoidRequests')->get($request)->status);
    }

    public function testRejectingNeedsAnApproverAndAReason(): void
    {
        $id = $this->settledInvoice()['invoice'];
        $request = $this->requested($id);
        $this->callAs($this->higherToken, 'POST', "/api/invoice-voids/$request/reject", ['reason' => 'no']);
        $this->assertResponseCode(400);
        $this->callAs($this->requesterToken, 'POST', "/api/invoice-voids/$request/reject", ['reason' => 'Rejecting my own']);
        $this->assertResponseCode(400);
        $this->callAs($this->peerToken, 'POST', "/api/invoice-voids/$request/reject", ['reason' => 'Not a peer decision']);
        $this->assertResponseCode(403);
        $this->callAs($this->higherToken, 'POST', "/api/invoice-voids/$request/reject", ['reason' => 'The folio is right']);
        $this->assertResponseOk($this->body());
        $this->assertSame('rejected', $this->responseJson()['void_request']['status']);
        $this->assertContains('void_rejected', $this->eventTypes($id));
        $this->assertNull($this->getTableLocator()->get('Invoices')->get($id)->voided_at);
        // A rejected request leaves room for a new one.
        $this->requested($id);
    }

    public function testVoidingTheReplacementBuildsAChain(): void
    {
        $invoice = $this->settledInvoice();
        $a = $invoice['invoice'];
        $this->approve($this->requested($a), $this->higherToken);
        $b = (int)$this->responseJson()['replacement']['id'];
        // #B is open: settle it as it stands (nothing to collect), then void it too.
        $this->callAs($this->adminToken, 'POST', "/api/invoices/$b/settle", []);
        $this->assertResponseOk($this->body());
        $this->approve($this->requested($b), $this->higherToken);
        $this->assertResponseOk($this->body());
        $c = (int)$this->responseJson()['replacement']['id'];
        $lines = $this->getTableLocator()->get('InvoiceLines');
        // #C carries the room charge once, #A's credit as an ordinary line, and no extra credit for a zero settlement.
        $this->assertSame(1, $lines->find()->where(['invoice_id' => $c, 'source_type' => 'reservation'])->count());
        $this->assertSame(1, $lines->find()->where(['invoice_id' => $c, 'source_type' => 'void_credit'])->count());
        $this->assertEquals(0, $this->getTableLocator()->get('Invoices')->get($c)->total);
        $this->assertNotNull($this->getTableLocator()->get('Invoices')->get($b)->voided_at);
        // A voided invoice is never voided again.
        $this->requestVoid($a);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('already voided', $this->body());
    }

    public function testApprovalWaitsForAnotherRequestHoldingTheReservation(): void
    {
        $invoice = $this->settledInvoice();
        $request = $this->requested($invoice['invoice']);
        $this->whileAnotherHolds(
            [['SELECT id FROM reservations WHERE id = ? FOR UPDATE', [$invoice['reservation']]]],
            function () use ($request): void {
                $this->approve($request, $this->higherToken);
            },
        );
        $this->assertResponseOk($this->body());
    }

    public function testNobodyReachesAnotherHotelsInvoicesOrRequests(): void
    {
        $invoice = $this->settledInvoice();
        $request = $this->requested($invoice['invoice']);
        $this->requestVoid($invoice['invoice'], $this->otherToken);
        $this->assertResponseCode(400);
        $this->approve($request, $this->otherToken);
        $this->assertResponseCode(404);
        $this->callAs($this->otherToken, 'POST', "/api/invoice-voids/$request/reject", ['reason' => 'Not my hotel']);
        $this->assertResponseCode(404);
        $this->callAs($this->otherToken, 'POST', '/api/invoices/' . $invoice['invoice'] . '/void-withdraw', ['reason' => 'Not my hotel']);
        $this->assertResponseCode(400);
        $this->callAs($this->otherToken, 'GET', '/api/invoice-voids?status=all');
        $this->assertSame([], $this->responseJson()['void_requests']);
    }

    public function testASubscriptionInItsReadOnlyPeriodRefusesRequestsAndApprovals(): void
    {
        $invoice = $this->settledInvoice();
        $request = $this->requested($invoice['invoice']);
        $this->usePhase(Subscription::MODE_READ_ONLY);
        $this->getTableLocator()->get('Properties')->updateAll(
            ['subscription_expires_at' => BusinessTime::today()->subDays(10)->format('Y-m-d')],
            ['id' => $this->propertyId],
        );
        $this->approve($request, $this->higherToken);
        $this->assertResponseCode(403);
        $this->requestVoid($invoice['invoice']);
        $this->assertResponseCode(403);
        $this->callAs($this->higherToken, 'GET', '/api/invoice-voids');
        $this->assertResponseOk($this->body());
    }

    /**
     * Void the settled invoice and return the replacement (#B), approved by the higher person.
     */
    private function voidedReplacement(string $name = 'Vera Cruz', float $deposit = 0.0): array
    {
        $invoice = $this->settledInvoice($name, $deposit);
        $this->approve($this->requested($invoice['invoice']), $this->higherToken);
        $this->assertResponseOk($this->body());

        return $invoice + ['replacement' => (int)$this->responseJson()['replacement']['id']];
    }

    private function addToReplacement(int $invoiceId, float $amount): void
    {
        $invoices = $this->getTableLocator()->get('Invoices');
        $invoices->addLine(
            EventContext::system($this->propertyId, 'test', 'Test correction'),
            $invoices->get($invoiceId),
            'Correction',
            $amount,
            'manual',
            0,
        );
    }

    private function figures(): array
    {
        return (new Collections($this->propertyId))->figuresOn(BusinessTime::today()->format('Y-m-d'));
    }

    private function settleReplacement(int $invoiceId, ?string $token = null, array $data = []): void
    {
        $this->callAs($token ?? $this->adminToken, 'POST', "/api/invoices/$invoiceId/settle", $data);
    }

    public function testTheRequestDifferenceIsWorkedOutHereNotTakenFromTheClient(): void
    {
        $id = $this->settledInvoice()['invoice'];
        $this->requestVoid($id, null, ['intended_total' => 1500, 'intended_difference' => 999]);
        $this->assertResponseCode(201, $this->body());
        $this->assertEquals(-500, $this->responseJson()['void_request']['intended_difference']);
        $event = $this->getTableLocator()->get('InvoiceEvents')->find()
            ->where(['invoice_id' => $id, 'event_type' => 'void_requested'])->firstOrFail();
        $this->assertEquals(-500, $event->difference);
    }

    public function testSettlingTheReplacementCollectsOnlyTheDifference(): void
    {
        $invoice = $this->voidedReplacement();
        $b = $invoice['replacement'];
        $this->addToReplacement($b, 300);
        $this->settleReplacement($b);
        $this->assertResponseOk($this->body());
        $this->assertSame('settled', $this->responseJson()['invoice']['status']);
        $event = $this->getTableLocator()->get('InvoiceEvents')->find()
            ->where(['invoice_id' => $b, 'event_type' => 'settled'])->firstOrFail();
        $this->assertEquals(300, $event->amount);
        $this->assertEquals(300, $event->difference);
        $changes = is_array($event->changes) ? $event->changes : json_decode((string)$event->changes, true);
        $this->assertTrue($changes['difference_differs_from_intended'], 'the approver saw -200');
        $this->assertEquals(2300, $this->figures()['collected']['total'], 'the original 2000 on its day, the 300 now');
        $this->assertEquals(0, $this->figures()['refunded']['total']);
    }

    public function testAZeroSettlementCollectsNothingAndRefundsNothing(): void
    {
        $b = $this->voidedReplacement()['replacement'];
        $this->settleReplacement($b);
        $this->assertResponseOk($this->body());
        $replacement = $this->getTableLocator()->get('Invoices')->get($b);
        $this->assertSame('settled', $replacement->status);
        $this->assertEquals(0, $replacement->credit_overhang ?? 0);
        $this->assertEquals(2000, $this->figures()['collected']['total']);
        $this->assertSame(0, $this->getTableLocator()->get('InvoiceEvents')->find()
            ->where(['invoice_id' => $b, 'event_type' => 'refunded'])->count());
        $this->settleReplacement($b);
        $this->assertResponseCode(400, 'a second settle is refused');
    }

    public function testAnOverpaidReplacementSettlesAtZeroAndReturnsTheDifference(): void
    {
        $settler = $this->holder($this->propertyId, 'settler', [Permissions::FINANCE_INVOICE_SETTLE]);
        $b = $this->voidedReplacement()['replacement'];
        $this->addToReplacement($b, -300);
        $this->assertEquals(-300, $this->getTableLocator()->get('Invoices')->get($b)->total);
        $this->callAs($this->adminToken, 'GET', '/api/finance/collections');
        $this->assertResponseOk($this->body());

        // A settler who may not refund is refused and the invoice stays open.
        $this->settleReplacement($b, $settler, ['method' => 'cash', 'reason' => 'Correction of the folio']);
        $this->assertResponseCode(403, $this->body());
        $this->assertStringContainsString('Ask a Manager', $this->body());
        $this->assertSame('open', $this->getTableLocator()->get('Invoices')->get($b)->status);

        // The Manager must say how and why.
        $this->settleReplacement($b);
        $this->assertResponseCode(400);
        $this->settleReplacement($b, null, ['method' => 'cash']);
        $this->assertResponseCode(400, 'a reason is needed');
        $this->settleReplacement($b, null, ['method' => 'cash', 'reason' => 'Correction of the folio', 'refund_key' => 'rk-' . uniqid()]);
        $this->assertResponseOk($this->body());
        $replacement = $this->getTableLocator()->get('Invoices')->get($b);
        $this->assertSame('settled', $replacement->status);
        $this->assertEquals(300, $replacement->credit_overhang);
        $refund = $this->getTableLocator()->get('InvoiceEvents')->find()
            ->where(['invoice_id' => $b, 'event_type' => 'refunded'])->firstOrFail();
        $this->assertEquals(-300, $refund->amount);
        $figures = $this->figures();
        $this->assertEquals(2000, $figures['collected']['total'], 'nothing negative is collected');
        $this->assertEquals(300, $figures['refunded']['total']);
        $this->assertEquals(0, $this->getTableLocator()->get('Invoices')->refundable($replacement));
    }

    public function testAChainKeepsTheCashAccountAfterAnOverpayment(): void
    {
        $b = $this->voidedReplacement()['replacement'];
        $this->addToReplacement($b, -300);
        $this->settleReplacement($b, null, ['method' => 'cash', 'reason' => 'Correction of the folio']);
        $this->assertResponseOk($this->body());
        $this->approve($this->requested($b), $this->higherToken);
        $this->assertResponseOk($this->body());
        $c = (int)$this->responseJson()['replacement']['id'];
        $invoices = $this->getTableLocator()->get('Invoices');
        $replacement = $invoices->get($c);
        $this->assertEquals(0, $replacement->total, 'the refund of 300 is credited back in the new credit line');
        $credits = $this->getTableLocator()->get('InvoiceLines')->find()
            ->where(['invoice_id' => $c, 'source_type' => 'void_credit'])->all()->extract('amount')->toList();
        $this->assertEqualsCanonicalizing([-2000.0, 300.0], array_map('floatval', $credits));
        $figures = $this->figures();
        $this->assertEquals($invoices->grossOf($replacement), $figures['collected']['total'] - $figures['refunded']['total']);
        $this->assertEquals(1700, $invoices->grossOf($replacement));
    }

    public function testAVoidCreditCannotBeReversedByHand(): void
    {
        $b = $this->voidedReplacement()['replacement'];
        $credit = $this->getTableLocator()->get('InvoiceLines')->find()
            ->where(['invoice_id' => $b, 'source_type' => 'void_credit'])->firstOrFail();
        $this->callAs($this->adminToken, 'POST', "/api/invoices/$b/lines/{$credit->id}/reverse", ['reason' => 'Trying to undo it']);
        $this->assertResponseCode(400);
        $this->assertStringContainsString('credit', $this->body());
    }

    public function testAnOpenReplacementWithMoreCreditThanLinesOwesNothing(): void
    {
        $b = $this->voidedReplacement()['replacement'];
        $this->addToReplacement($b, -300);
        $this->callAs($this->adminToken, 'GET', "/api/invoices/$b");
        $invoice = $this->responseJson()['invoice'];
        $this->assertEquals(0, $invoice['balance_due']);
        $this->assertEquals(300, $invoice['refund_due']);
        $this->assertEquals(0, (new Collections($this->propertyId))->outstanding()['total']);
    }

    public function testTheCancelledReceiptStaysInTheExports(): void
    {
        $id = $this->settledInvoice()['invoice'];
        $this->getTableLocator()->get('Invoices')->updateAll(['invoice_number' => 'SI-100', 'or_number' => 'OR-100'], ['id' => $id]);
        $this->approve($this->requested($id), $this->higherToken);
        $this->assertResponseOk($this->body());
        $range = 'from=' . $this->day(0) . '&to=' . $this->day(0);
        $this->callAs($this->adminToken, 'GET', "/api/invoices/export?$range");
        $this->assertResponseOk();
        $csv = $this->body();
        $this->assertStringContainsString('OR cancelled', $csv);
        $this->assertStringContainsString('OR-100', $csv);
        $this->assertStringContainsString('Voided', $csv);
        $this->assertStringContainsString('Replacement', $csv);
        $this->callAs($this->adminToken, 'GET', "/api/finance/collections/export?$range");
        $this->assertResponseOk();
        $this->assertStringContainsString('Official receipts cancelled', $this->body());
        $this->assertMatchesRegularExpression('/' . $this->day(0) . ',.*,1,1\s*$/m', $this->body());
    }

    public function testAPendingVoidShowsOnTheReplacement(): void
    {
        $b = $this->voidedReplacement()['replacement'];
        $this->settleReplacement($b);
        $this->assertResponseOk($this->body());
        $this->requested($b);
        $this->callAs($this->higherToken, 'GET', "/api/invoices/$b");
        $void = $this->responseJson()['invoice']['void'];
        $this->assertSame('replacement', $void['state']);
        $this->assertTrue($void['pending']);
        $this->callAs($this->higherToken, 'GET', '/api/invoices');
        $row = array_values(array_filter($this->responseJson()['invoices'], fn($i) => (int)$i['id'] === $b))[0];
        $this->assertTrue($row['void_pending']);
    }

    public function testApprovalWaitsForAnotherHolderOfTheDeposit(): void
    {
        $invoice = $this->settledInvoice('Dina Ramos', 500.0);
        $request = $this->requested($invoice['invoice']);
        $this->whileAnotherHolds(
            [['SELECT id FROM deposits WHERE reservation_id = ? FOR UPDATE', [$invoice['reservation']]]],
            function () use ($request): void {
                $this->approve($request, $this->higherToken);
            },
        );
        $this->assertResponseOk($this->body());
        $deposit = $this->getTableLocator()->get('Deposits')->find()->where(['reservation_id' => $invoice['reservation']])->firstOrFail();
        $this->assertSame((int)$this->responseJson()['replacement']['id'], (int)$deposit->applied_invoice_id);
    }

    public function testAReplacementWithADepositAndAnOverpaymentKeepsTheDepositRefundable(): void
    {
        $b = $this->voidedReplacement('Dina Ramos', 500.0)['replacement'];
        $this->addToReplacement($b, -200);
        $replacement = $this->getTableLocator()->get('Invoices')->get($b);
        // total = 2000 - 200 - 1500 = 300; the 500 deposit covers it and 200 goes back.
        $this->assertEquals(300, $replacement->total);
        $this->settleReplacement($b, null, ['method' => 'cash', 'reason' => 'Correction of the folio']);
        $this->assertResponseOk($this->body());
        $settled = $this->getTableLocator()->get('Invoices')->get($b);
        $this->assertEquals(200, $settled->credit_overhang);
        $this->assertEquals(500, $this->getTableLocator()->get('Invoices')->refundable($settled) + 0, 'the deposit stays refundable');
    }

    /**
     * A person above the requester (void permissions plus view) who may also settle and see Operations.
     */
    private function approverWhoSettles(): string
    {
        return $this->holder($this->propertyId, 'approver', Permissions::ROLE_GRANTS['property_owner']);
    }

    /**
     * @param list<string> $tokens
     */
    private function endMemberships(array $tokens): void
    {
        foreach ($tokens as $token) {
            $this->getTableLocator()->get('PropertyMemberships')->updateAll(
                ['ended_at' => DateTime::now()],
                ['user_id' => $this->userIdFor($token)],
            );
        }
    }

    private function review(string $token): array
    {
        $this->callAs($token, 'GET', '/api/invoice-voids/review');
        $this->assertResponseOk($this->body());

        return $this->responseJson()['review'];
    }

    public function testTheApproverSettlingNeedsADeclarationWhenOthersCanSettle(): void
    {
        $approver = $this->approverWhoSettles();
        $b = $this->approvedBy($approver);
        $this->settleReplacement($b, $approver);
        $this->assertResponseCode(400, $this->body());
        $this->assertStringContainsString('someone else should settle', $this->body());
        $this->settleReplacement($b, $approver, ['unavailable_category' => 'OFF_DUTY', 'unavailable_text' => 'short']);
        $this->assertResponseCode(400);
        $this->settleReplacement($b, $approver, ['unavailable_category' => 'OTHER', 'unavailable_text' => 'Not forty characters long.']);
        $this->assertResponseCode(400);
        $this->assertSame('open', $this->getTableLocator()->get('Invoices')->get($b)->status);
        $this->settleReplacement($b, $approver, [
            'unavailable_category' => 'OFF_DUTY', 'unavailable_text' => 'The Manager is off duty until tomorrow',
        ]);
        $this->assertResponseOk($this->body());
        $request = $this->getTableLocator()->get('InvoiceVoidRequests')->find()->where(['replacement_invoice_id' => $b])->firstOrFail();
        $this->assertSame('DECLARED_UNAVAILABLE', $request->settlement_flag);
        $this->assertSame('OFF_DUTY', $request->unavailable_category);
        $this->assertSame($this->userIdFor($approver), (int)$request->settled_by);
        $review = $this->review($approver);
        $this->assertSame(1, $review['counts']['SAME_USER_APPROVED_AND_SETTLED_DECLARED_UNAVAILABLE']);
        $this->assertSame(0, $review['counts']['UNAVAILABLE_OTHER']);
        $this->assertSame(0, $review['counts']['SAME_USER_APPROVED_AND_SETTLED_NO_OTHER_SETTLER']);
    }

    public function testAnOtherDeclarationShowsOnItsOwnAndAnotherPersonSettlesWithoutAFlag(): void
    {
        $approver = $this->approverWhoSettles();
        $b = $this->approvedBy($approver);
        $this->settleReplacement($b, $approver, [
            'unavailable_category' => 'OTHER',
            'unavailable_text' => 'The Manager is at the bank for the day; the guest is waiting at the desk',
        ]);
        $this->assertResponseOk($this->body());
        $review = $this->review($approver);
        $this->assertSame(1, $review['counts']['UNAVAILABLE_OTHER']);
        $this->assertSame(1, $review['counts']['SAME_USER_APPROVED_AND_SETTLED_DECLARED_UNAVAILABLE']);

        $second = $this->approvedBy($approver, 'Wen Diaz');
        $this->settleReplacement($second);
        $this->assertResponseOk($this->body());
        $this->assertSame(1, $this->review($approver)['counts']['SAME_USER_APPROVED_AND_SETTLED_DECLARED_UNAVAILABLE']);
    }

    public function testNoOtherSettlerIsItsOwnKind(): void
    {
        $approver = $this->approverWhoSettles();
        $b = $this->approvedBy($approver);
        $this->endMemberships([$this->adminToken, $this->requesterToken, $this->higherToken, $this->peerToken]);
        $this->settleReplacement($b, $approver);
        $this->assertResponseOk($this->body());
        $review = $this->review($approver);
        $this->assertSame(1, $review['counts']['SAME_USER_APPROVED_AND_SETTLED_NO_OTHER_SETTLER']);
        $this->assertSame(0, $review['counts']['SAME_USER_APPROVED_AND_SETTLED_DECLARED_UNAVAILABLE']);
    }

    public function testSelfApprovalsAndAnUnexpectedDifferenceAreListed(): void
    {
        $id = $this->settledInvoice()['invoice'];
        $this->endMemberships([$this->higherToken, $this->peerToken, $this->lowerToken, $this->adminToken]);
        $request = $this->requested($id);
        $this->approve($request, $this->requesterToken, [
            'confirm_self_approval' => true, 'reason' => 'Nobody else can approve this correction today',
        ]);
        $this->assertResponseOk($this->body());
        $b = (int)$this->responseJson()['replacement']['id'];
        $this->addToReplacement($b, 300);
        $this->settleReplacement($b, $this->requesterToken);
        $this->assertResponseOk($this->body());
        $review = $this->review($this->requesterToken);
        $this->assertSame(1, $review['counts']['SELF_APPROVED']);
        $this->assertSame(1, $review['counts']['DIFFERENCE_DIFFERS_FROM_INTENDED']);
        $row = array_values(array_filter($review['items'], fn($i) => $i['kind'] === 'DIFFERENCE_DIFFERS_FROM_INTENDED'))[0];
        $this->assertEquals(-200, $row['intended_difference']);
        $this->assertEquals(300, $row['actual_difference']);
        // Only those who can approve see the list; another hotel sees nothing of it.
        $this->callAs($this->lowerToken, 'GET', '/api/invoice-voids/review');
        $this->assertResponseCode(403);
        $this->assertSame(0, array_sum($this->review($this->otherToken)['counts']));
    }

    public function testAPendingRequestOlderThanThreeDaysIsListedAndOperationsCountsIt(): void
    {
        $approver = $this->approverWhoSettles();
        $id = $this->settledInvoice()['invoice'];
        $request = $this->requested($id);
        $this->callAs($approver, 'GET', '/api/operations/today');
        $this->assertResponseOk($this->body());
        $attention = $this->responseJson()['operations']['attention'];
        $this->assertSame(1, $attention['voids_to_approve']);
        $this->assertSame(0, $attention['voids_to_review']);
        $this->assertSame(0, $attention['open_replacements']);
        $this->getTableLocator()->get('InvoiceVoidRequests')->updateAll(
            ['requested_at' => DateTime::now()->subDays(4)],
            ['id' => $request],
        );
        $this->assertSame(1, $this->review($approver)['counts']['PENDING_LONG']);
        $this->callAs($approver, 'GET', '/api/operations/today');
        $this->assertSame(1, $this->responseJson()['operations']['attention']['voids_to_review']);
        // The counts are for those who hold the permissions.
        $desk = $this->makeUser($this->propertyId, 'receptionist', "vr-desk2-{$this->tag}@example.test");
        $this->callAs($desk, 'GET', '/api/operations/today');
        $this->assertNull($this->responseJson()['operations']['attention']['voids_to_approve']);
    }

    public function testTheFeedShowsTheRequestAndTheVoid(): void
    {
        $approver = $this->approverWhoSettles();
        $this->approvedBy($approver);
        $this->callAs($this->adminToken, 'GET', '/api/operations/today');
        $this->assertResponseOk($this->body());
        $events = array_column(array_filter(
            $this->responseJson()['operations']['activity'] ?? [],
            fn($line) => ($line['type'] ?? '') === 'invoice',
        ), 'event');
        $this->assertContains('voided', $events);
        $this->assertContains('void_requested', $events);
    }

    /**
     * A settled invoice, requested and approved by this person; returns the replacement's id.
     */
    private function approvedBy(string $approver, string $name = 'Vera Cruz'): int
    {
        $invoice = $this->settledInvoice($name);
        $this->approve($this->requested($invoice['invoice']), $approver);
        $this->assertResponseOk($this->body());

        return (int)$this->responseJson()['replacement']['id'];
    }

    public function testTheVoidBlockShowsReasonsOnlyToThoseWhoMaySeeVoidsAndWithdrawOnlyToTheRequester(): void
    {
        $viewer = $this->holder($this->propertyId, 'viewer', [Permissions::FINANCE_INVOICE_VIEW]);
        $invoice = $this->settledInvoice();
        $id = $invoice['invoice'];
        $asker = $this->holder($this->propertyId, 'asker', [
            Permissions::FINANCE_INVOICE_VOID_REQUEST, Permissions::FINANCE_INVOICE_VIEW,
        ]);
        $this->requestVoid($id, $asker);
        $this->assertResponseCode(201, $this->body());
        $this->callAs($viewer, 'GET', "/api/invoices/$id");
        $this->assertResponseOk($this->body());
        $request = $this->responseJson()['invoice']['void']['request'];
        $this->assertSame(['id', 'status'], array_keys($request), 'no reason, basis or amount for a plain viewer');
        $this->assertFalse($this->responseJson()['invoice']['void']['can_withdraw']);

        $this->callAs($asker, 'GET', "/api/invoices/$id");
        $void = $this->responseJson()['invoice']['void'];
        $this->assertTrue($void['can_withdraw']);
        $this->assertTrue($void['request']['requested_by_me']);
        $this->assertArrayHasKey('reason', $void['request']);

        $this->callAs($this->higherToken, 'GET', "/api/invoices/$id");
        $void = $this->responseJson()['invoice']['void'];
        $this->assertFalse($void['can_withdraw'], 'an approver may not withdraw another person\'s request');
        $this->assertFalse($void['request']['requested_by_me']);
        $this->assertArrayHasKey('reason', $void['request']);
    }
}
