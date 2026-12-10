<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Auth\Permissions;
use App\Model\BusinessTime;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Overtime grants (OT4, approved by Alleth with HAG-14 item 8a): everyone who clocks files and
 * views their own; the Manager decides and files on behalf but cannot switch approval off; only
 * the Property Owner holds `settings.overtime.edit`. The grants are role data, so the built-in
 * roles here are the ones the migration seeded.
 */
class OvertimeGrantsApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private int $propertyId;
    private string $adminToken;
    private string $deskToken;

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Overtime Grants Inn');
        $this->adminToken = $this->makeUser($this->propertyId, 'admin', "otg-admin-$tag@example.test");
        $this->deskToken = $this->makeUser($this->propertyId, 'receptionist', "otg-desk-$tag@example.test");
        $this->getTableLocator()->get('PropertyMemberships')->updateAll(
            ['started_at' => DateTime::now()->subDays(60)->format('Y-m-d H:i:s')],
            ['property_id' => $this->propertyId],
        );
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    public function testTheRoleDefinitionsGiveTheApprovedSets(): void
    {
        $grants = Permissions::ROLE_GRANTS;
        foreach (['admin', 'receptionist', 'housekeeping', 'maintenance', 'cashier', 'storekeeper', 'accountant'] as $code) {
            $this->assertContains(Permissions::STAFF_OVERTIME_FILE, $grants[$code], $code);
            $this->assertContains(Permissions::STAFF_OVERTIME_VIEW, $grants[$code], $code);
        }
        foreach (['admin', 'property_owner'] as $code) {
            foreach (
                [
                Permissions::STAFF_OVERTIME_VIEW_ALL,
                Permissions::STAFF_OVERTIME_APPROVE,
                Permissions::STAFF_OVERTIME_FILE_ON_BEHALF,
                ] as $permission
            ) {
                $this->assertContains($permission, $grants[$code], $code);
            }
        }
        foreach (['receptionist', 'housekeeping', 'maintenance', 'cashier', 'storekeeper', 'accountant'] as $code) {
            $this->assertNotContains(Permissions::STAFF_OVERTIME_APPROVE, $grants[$code], $code);
            $this->assertNotContains(Permissions::STAFF_OVERTIME_VIEW_ALL, $grants[$code], $code);
        }
        // The approval switch is the Property Owner's alone.
        $this->assertContains(Permissions::SETTINGS_OVERTIME_EDIT, $grants['property_owner']);
        foreach ($grants as $code => $list) {
            if ($code !== 'property_owner') {
                $this->assertNotContains(Permissions::SETTINGS_OVERTIME_EDIT, $list, $code);
            }
        }
    }

    public function testFrontDeskSeesOnlyOwnOvertimeAndTheManagerSeesAll(): void
    {
        $deskId = $this->userIdFor($this->deskToken);
        $this->insertRow('OvertimeRequests', [
            'property_id' => $this->propertyId, 'staff_id' => $deskId,
            'work_date' => BusinessTime::today()->subDays(1)->format('Y-m-d'), 'hours' => 1, 'kind' => 'worked', 'status' => 'pending',
            'filed_by' => $deskId, 'auto_approved' => false, 'version' => 1,
        ]);

        $this->callAs($this->deskToken, 'GET', '/api/overtime');
        $this->assertResponseOk();
        $this->assertCount(1, json_decode((string)$this->_response->getBody(), true)['overtime']);
        $this->callAs($this->deskToken, 'GET', '/api/overtime?staff_id=' . $this->userIdFor($this->adminToken));
        $this->assertResponseCode(403);
        $this->callAs($this->deskToken, 'GET', '/api/overtime/file-on-behalf');
        $this->assertResponseCode(405);

        $this->callAs($this->adminToken, 'GET', '/api/overtime');
        $this->assertResponseOk();
        $this->assertCount(1, json_decode((string)$this->_response->getBody(), true)['overtime']);
        $row = $this->getTableLocator()->get('OvertimeRequests')->find()
            ->where(['property_id' => $this->propertyId])->firstOrFail();
        // Front Desk cannot decide; the Manager can.
        $this->callAs($this->deskToken, 'POST', "/api/overtime/{$row->id}/approve", ['version' => 1]);
        $this->assertResponseCode(403);
        $this->callAs($this->adminToken, 'POST', "/api/overtime/{$row->id}/approve", ['version' => 1]);
        $this->assertResponseOk((string)$this->_response->getBody());
    }

    public function testTheManagerCannotSwitchApprovalOff(): void
    {
        $this->callAs($this->adminToken, 'PUT', '/api/time-settings/overtime-approval', [
            'requires_approval' => false, 'reason' => 'Trying', 'version' => 1,
        ]);
        $this->assertResponseCode(403);
        $this->callAs($this->deskToken, 'PUT', '/api/time-settings/overtime-approval', [
            'requires_approval' => false, 'reason' => 'Trying', 'version' => 1,
        ]);
        $this->assertResponseCode(403);
    }
}
