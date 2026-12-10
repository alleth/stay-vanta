<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Auth\Permissions;
use App\Auth\RoleDefinitions;
use App\Event\EventContext;
use Cake\Database\Connection;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use LogicException;

/**
 * Overtime filing OT1 (contract specs/overtime-filing-design-review.md sections
 * 13 and 14): the property's overtime settings. A Manager sets the filing window
 * and the daily threshold with `PUT /time-settings` (`settings.payroll.edit`);
 * only the holder of `settings.overtime.edit` (the Property Owner once granted)
 * switches approval off. Every change is a config_changes row
 * (`overtime_setting`), the block has its own version, and nobody reads or
 * changes another property's.
 */
class OvertimeSettingsApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private Connection $connection;
    private int $propertyId;
    private int $otherPropertyId;
    private string $ownerToken;
    private string $adminToken;
    private string $deskToken;
    private string $switchToken;
    private string $otherToken;
    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tag = uniqid();
        /** @var \Cake\Database\Connection $connection */
        $connection = $this->getTableLocator()->get('Roles')->getConnection();
        $this->connection = $connection;
        $this->propertyId = $this->createProperty('Overtime Inn');
        $this->otherPropertyId = $this->createProperty('Other Overtime Inn');
        $this->ownerToken = $this->makeUser(null, 'owner', "ot-platform-{$this->tag}@example.test");
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "ot-admin-{$this->tag}@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "ot-desk-{$this->tag}@example.test");
        $this->otherToken = $this->makeUser($this->otherPropertyId, 'admin', "ot-other-{$this->tag}@example.test");
        // Nobody holds settings.overtime.edit yet (the grant is OT4): a custom role stands in for the Property Owner.
        $this->switchToken = $this->holder(
            $this->propertyId,
            [Permissions::SETTINGS_PAYROLL_VIEW, Permissions::SETTINGS_OVERTIME_EDIT],
        );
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
    private function holder(int $propertyId, array $permissions): string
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
            "OT switch {$this->tag}",
            'For tests',
            null,
            $permissions,
        );
        $token = $this->makeUser($propertyId, 'receptionist', "ot-switch-{$this->tag}@example.test");
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['role_id' => (int)$role->id],
            ['user_id' => $this->userIdFor($token)],
        );

        return $token;
    }

    private function body(): string
    {
        return (string)$this->_response->getBody();
    }

    /**
     * @param array<string, mixed> $overtime
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    private function saveOvertime(string $token, array $overtime, array $more = ['reason' => 'Test']): array
    {
        $this->callAs($token, 'PUT', '/api/time-settings', ['overtime' => $overtime] + $more);

        return json_decode($this->body(), true) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private function block(?string $token = null): array
    {
        $this->callAs($token ?? $this->adminToken, 'GET', '/api/time-settings');
        $this->assertResponseOk($this->body());

        return $this->responseJson()['time_settings']['overtime'];
    }

    /**
     * @return list<object>
     */
    private function changes(int $propertyId): array
    {
        return $this->getTableLocator()->get('ConfigChanges')->find()
            ->where(['property_id' => $propertyId, 'entity_type' => 'overtime_setting'])
            ->orderBy(['id' => 'ASC'])->all()->toList();
    }

    public function testTheDefaultsApplyUntilARowExists(): void
    {
        $this->assertSame(
            ['filing_days' => 3, 'threshold_hours' => null, 'requires_approval' => true, 'version' => null],
            $this->block(),
        );
    }

    public function testAManagerSetsTheWindowAndThresholdWithAReasonAndTheOvertimeVersion(): void
    {
        $this->saveOvertime($this->adminToken, ['filing_days' => 5], []);
        $this->assertResponseCode(400, 'a reason is required');

        $first = $this->saveOvertime($this->adminToken, ['filing_days' => 5, 'threshold_hours' => 8], ['reason' => 'Payroll cut-off']);
        $this->assertResponseOk($this->body());
        $this->assertEquals(
            ['filing_days' => 5, 'threshold_hours' => 8.0, 'requires_approval' => true, 'version' => 1],
            $first['time_settings']['overtime'],
        );

        // The breaks' own version is not the overtime version: no version is needed for the breaks here.
        $this->saveOvertime($this->adminToken, ['filing_days' => 4]);
        $this->assertResponseCode(409, 'the overtime version is required once a row exists');
        $second = $this->saveOvertime($this->adminToken, ['threshold_hours' => null, 'version' => 1], ['reason' => 'No threshold']);
        $this->assertResponseOk($this->body());
        $this->assertSame([5, null, 2], [
            $second['time_settings']['overtime']['filing_days'],
            $second['time_settings']['overtime']['threshold_hours'],
            $second['time_settings']['overtime']['version'],
        ]);
        $this->saveOvertime($this->adminToken, ['threshold_hours' => null, 'version' => 2]);
        $this->assertResponseCode(400, 'unchanged');
        $this->saveOvertime($this->adminToken, ['filing_days' => 6, 'version' => 1]);
        $this->assertResponseCode(409, 'stale');

        $rows = $this->changes($this->propertyId);
        $this->assertSame(['Payroll cut-off', 'No threshold'], array_map(fn($r) => $r->reason, $rows));
    }

    public function testInvalidValuesAreRefused(): void
    {
        foreach (
            [
                ['filing_days' => 0],
                ['filing_days' => 15],
                ['filing_days' => 'three'],
                ['filing_days' => 2.5],
                ['threshold_hours' => 0.1],
                ['threshold_hours' => 8.3],
                ['threshold_hours' => 25],
                ['threshold_hours' => 'x'],
                [],
            ] as $overtime
        ) {
            $this->saveOvertime($this->adminToken, $overtime);
            $this->assertResponseCode(422, json_encode($overtime));
        }
        $this->assertNull($this->block()['version'], 'nothing was saved');
        $this->assertSame([], $this->changes($this->propertyId));
    }

    public function testOvertimeAndBreaksSaveTogetherUnderTheirOwnVersions(): void
    {
        $this->callAs($this->adminToken, 'PUT', '/api/time-settings', ['breaks_enabled' => true, 'reason' => 'Breaks']);
        $this->assertResponseOk($this->body());
        // Breaks are at version 1 now; the overtime block has none. A save of both takes each as it stands.
        $both = $this->saveOvertime(
            $this->adminToken,
            ['filing_days' => 7],
            ['breaks_paid' => true, 'version' => 1, 'reason' => 'Both'],
        );
        $this->assertResponseOk($this->body());
        $this->assertSame([2, 7, 1], [
            $both['time_settings']['version'],
            $both['time_settings']['overtime']['filing_days'],
            $both['time_settings']['overtime']['version'],
        ]);
        // An overtime-only save does not need the breaks' version.
        $this->saveOvertime($this->adminToken, ['filing_days' => 8, 'version' => 1]);
        $this->assertResponseOk($this->body());
        $this->assertSame(2, $this->responseJson()['time_settings']['version']);
    }

    public function testOnlyTheHolderOfTheOvertimePermissionSwitchesApproval(): void
    {
        foreach ([$this->adminToken, $this->deskToken, $this->otherToken] as $token) {
            $this->callAs($token, 'PUT', '/api/time-settings/overtime-approval', ['requires_approval' => false, 'reason' => 'No']);
            $this->assertResponseCode(403);
        }
        $this->assertTrue($this->block()['requires_approval']);

        $this->callAs($this->switchToken, 'PUT', '/api/time-settings/overtime-approval', ['requires_approval' => false]);
        $this->assertResponseCode(400, 'a reason is required');
        $this->callAs($this->switchToken, 'PUT', '/api/time-settings/overtime-approval', ['requires_approval' => 'maybe', 'reason' => 'Bad']);
        $this->assertResponseCode(422);
        $this->callAs($this->switchToken, 'PUT', '/api/time-settings/overtime-approval', ['reason' => 'Nothing']);
        $this->assertResponseCode(400);
        $this->callAs($this->switchToken, 'PUT', '/api/time-settings/overtime-approval', ['requires_approval' => true, 'reason' => 'Already']);
        $this->assertResponseCode(400, 'it already reads so');

        $this->callAs($this->switchToken, 'PUT', '/api/time-settings/overtime-approval', ['requires_approval' => false, 'reason' => 'One-person hotel']);
        $this->assertResponseOk($this->body());
        $this->assertSame(
            ['filing_days' => 3, 'threshold_hours' => null, 'requires_approval' => false, 'version' => 1],
            $this->responseJson()['time_settings']['overtime'],
        );
        $this->callAs($this->switchToken, 'PUT', '/api/time-settings/overtime-approval', ['requires_approval' => true, 'reason' => 'Stale', 'version' => 0]);
        $this->assertResponseCode(409);
        $this->callAs($this->switchToken, 'PUT', '/api/time-settings/overtime-approval', ['requires_approval' => true, 'reason' => 'Hired a Manager', 'version' => 1]);
        $this->assertResponseOk($this->body());

        // A Manager's later save of the window follows the same version.
        $this->saveOvertime($this->adminToken, ['filing_days' => 2, 'version' => 2]);
        $this->assertResponseOk($this->body());
        $this->assertTrue($this->responseJson()['time_settings']['overtime']['requires_approval'], 'the switch is not touched');

        $rows = $this->changes($this->propertyId);
        $this->assertSame(['One-person hotel', 'Hired a Manager', 'Test'], array_map(fn($r) => $r->reason, $rows));
    }

    public function testAnotherPropertyKeepsItsOwnSettings(): void
    {
        $this->saveOvertime($this->adminToken, ['filing_days' => 9], ['reason' => 'Mine']);
        $this->assertResponseOk($this->body());
        $this->assertSame(
            ['filing_days' => 3, 'threshold_hours' => null, 'requires_approval' => true, 'version' => null],
            $this->block($this->otherToken),
        );
        $this->assertSame([], $this->changes($this->otherPropertyId));
    }

    public function testSnapshotsAndEventsAreAppendOnly(): void
    {
        $snapshots = $this->getTableLocator()->get('TimesheetOvertimeSnapshots');
        $this->expectException(LogicException::class);
        $snapshots->updateAll(['hours' => 1], ['property_id' => $this->propertyId]);
    }
}
