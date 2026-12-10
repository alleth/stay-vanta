<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Event\EventContext;
use App\Model\Table\UsersTable;
use App\Platform\Enforcement;
use Cake\I18n\DateTime;

/**
 * Shared scaffolding for HTTP-level API tests.
 *
 * No fixtures, as in the existing API suites: each test builds the
 * properties, users and rows it needs, and tearDown() removes everything
 * created under those properties (plus any platform owner). Use it from a
 * TestCase that also uses IntegrationTestTrait and LocatorAwareTrait, and
 * call cleanupScenario() from tearDown().
 */
trait ApiScenarioTrait
{
    /**
     * @var list<int> Properties created by this test, removed in cleanupScenario().
     */
    private array $scenarioPropertyIds = [];

    /**
     * @var list<int> Users without a property (platform owners), removed in cleanupScenario().
     */
    private array $scenarioOwnerIds = [];

    /**
     * @var list<int> Every user makeUser() created, removed in cleanupScenario()
     *   (Phase 3d-2: users.property_id is no longer written, so accounts are
     *   found by this list and by their memberships, never by that column).
     */
    private array $scenarioUserIds = [];

    /**
     * @var string|false|null The enforcement phase row before usePhase(): false = untouched, null = absent.
     */
    private string|false|null $phaseBefore = false;

    /**
     * Put the platform in enforcement phase `$mode` for this test (G6). Written
     * through the connection, as only tests may (the app changes it only with
     * an event); restored in cleanupScenario().
     */
    protected function usePhase(string $mode): void
    {
        $connection = $this->getTableLocator()->get('Properties')->getConnection();
        $row = $connection->execute(
            'SELECT value FROM platform_settings WHERE setting_key = ?',
            [Enforcement::KEY],
        )->fetch('assoc');
        if ($this->phaseBefore === false) {
            $this->phaseBefore = $row === false ? null : $row['value'];
        }
        if ($row === false) {
            $connection->insert('platform_settings', ['setting_key' => Enforcement::KEY, 'value' => $mode]);
        } else {
            $connection->update('platform_settings', ['value' => $mode], ['setting_key' => Enforcement::KEY]);
        }
    }

    /**
     * Every table holding rows for one property, children before parents
     * (there are no foreign keys, so order is for readability only).
     */
    private const PROPERTY_TABLES = [
        'ReservationDiscounts' => 'reservation_id',
        'ReservationExtraCharges' => 'reservation_id',
        'FoodOrderDiscounts' => 'food_order_id',
        'FoodOrderItems' => 'food_order_id',
        'InvoiceLines' => 'invoice_id',
    ];

    private const PROPERTY_SCOPED_TABLES = [
        'FoodOrders', 'Invoices', 'Reservations', 'Guests', 'FoodMenuItems',
        'InventoryItems', 'InventoryCategories', 'ReceiptSeries', 'ExtraCharges', 'PromoRates',
        'BookingSources', 'RoomRates', 'Rooms', 'PropertyMemberships', 'SupportSessions', 'Deposits',
        'DepositDateRules', 'ReservationRules', 'TimeSettings', 'PayPeriodSchedules', 'TimeBreaks', 'TimeEntries', 'Timesheets',
        'HousekeepingTasks', 'HousekeepingSettings', 'WorkOrders', 'StockCounts', 'StockCountLines', 'StockCountSettings',
        'OvertimeSettings', 'OvertimeRequests', 'Suppliers', 'PurchaseOrders', 'PurchaseOrderLines', 'PurchaseOrderCounters', 'PurchasingSettings', 'InvoiceVoidRequests',
    ];

    /**
     * Append-only ledgers: their tables refuse deletes, so cleanup removes
     * test rows through the connection, the one place that may.
     */
    private const LEDGER_TABLES = [
        'activity_index', 'food_order_events', 'stock_movements', 'invoice_events', 'reservation_events', 'config_changes',
        'access_events', 'guest_events', 'room_events', 'deposit_events', 'time_entry_events', 'timesheet_events',
        'housekeeping_events', 'work_order_events', 'stock_count_events', 'purchase_order_events', 'purchase_order_receipts',
        'overtime_events', 'timesheet_overtime_snapshots',
    ];

    protected function createProperty(string $name): int
    {
        $properties = $this->getTableLocator()->get('Properties');
        $property = $properties->saveOrFail($properties->newEntity([
            'name' => $name,
            'subscription_status' => 'active',
        ]), ['eventContext' => EventContext::system(null, 'test-fixture')]);
        $this->scenarioPropertyIds[] = (int)$property->id;

        return (int)$property->id;
    }

    /**
     * Create an active user and return their plaintext bearer token.
     * A `null` property makes a platform owner.
     */
    protected function makeUser(?int $propertyId, string $role, string $email, bool $active = true): string
    {
        $users = $this->getTableLocator()->get('Users');
        [$token, $digest] = UsersTable::issueToken();
        // No users.role / users.property_id (Phase 3d-2): the membership or
        // the platform flag below is where the role and property live.
        $user = $users->saveOrFail($users->newEntity([
            'name' => ucfirst($role) . ' ' . $email,
            'email' => $email,
            'password' => 'secret123',
            'is_active' => true,
        ]));
        $this->scenarioUserIds[] = (int)$user->id;
        // Set after creation: these fields aren't mass-assignable.
        $user->set('api_token', $digest);
        $user->set('token_expires', new DateTime('+30 days'));
        $user->set('is_active', $active);
        $users->saveOrFail($user);
        if ($propertyId === null) {
            $this->scenarioOwnerIds[] = (int)$user->id;
        }
        // Where their access comes from (step 10b): the platform flag, or a
        // membership with their role at the property.
        if ($propertyId === null && $role === 'owner') {
            $users->updateAll(['is_platform' => true], ['id' => $user->id]);
        } elseif ($propertyId !== null) {
            $roleId = $this->getTableLocator()->get('Roles')->idFor($role);
            if ($roleId !== null) {
                $this->insertRow('PropertyMemberships', [
                    'user_id' => (int)$user->id,
                    'property_id' => $propertyId,
                    'role_id' => $roleId,
                    'started_at' => new DateTime(),
                ]);
            }
        }

        return $token;
    }

    /**
     * The id of the user a token belongs to.
     */
    protected function userIdFor(string $token): int
    {
        return (int)$this->getTableLocator()->get('Users')->find()
            ->where(['api_token' => UsersTable::hashToken($token)])
            ->firstOrFail()->id;
    }

    /**
     * Sign the next request. Needed before every request: request config
     * doesn't survive one, so a second call would otherwise come back 401.
     */
    protected function authedAs(?string $token): void
    {
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $this->configRequest(['headers' => $headers]);
    }

    /**
     * Send a signed request. `$body` is JSON-encoded for writes.
     */
    protected function callAs(?string $token, string $method, string $url, array $body = []): void
    {
        $this->authedAs($token);
        $method = strtolower($method);
        if ($method === 'get') {
            $this->get($url);
        } elseif ($method === 'delete') {
            if ($body === []) {
                $this->delete($url);
            } else {
                // Elevated deletes carry their reason in the body (step 8).
                $this->_sendRequest($url, 'DELETE', json_encode($body));
            }
        } else {
            $this->{$method}($url, json_encode($body));
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function responseJson(): array
    {
        return (array)json_decode((string)$this->_response->getBody(), true);
    }

    /**
     * Insert a row directly (no API, no validation) for arranging a scenario.
     *
     * @param array<string, mixed> $data
     */
    protected function insertRow(string $table, array $data): int
    {
        $repo = $this->getTableLocator()->get($table);
        $entity = $repo->newEntity($data, ['validate' => false, 'accessibleFields' => ['*' => true]]);
        // Configuration rows are audited (step 9): fixtures are made by the system.
        $repo->saveOrFail($entity, [
            'checkRules' => false,
            'eventContext' => EventContext::system($data['property_id'] ?? null, 'test-fixture'),
        ]);

        return (int)$entity->id;
    }

    /**
     * Give a reservation the automatic 50% downpayment bookings took before
     * Reservation Types phase 3, which must keep cancelling correctly.
     */
    protected function legacyDownpayment(int $reservationId, float $amount = 1000.0): int
    {
        $reservations = $this->getTableLocator()->get('Reservations');
        $reservation = $reservations->get($reservationId);
        $reservations->updateAll(['downpayment' => $amount], ['id' => $reservationId]);

        return (int)$this->getTableLocator()->get('Invoices')->settledInvoiceWith(
            EventContext::system((int)$reservation->property_id, 'test-fixture'),
            (int)$reservation->property_id,
            (int)$reservation->guest_id,
            $reservationId,
            'Downpayment (50%)',
            $amount,
            'downpayment',
            $reservationId,
        )->id;
    }

    protected function cleanupScenario(): void
    {
        $locator = $this->getTableLocator();
        // The accounts to remove (Phase 3d-2): every one makeUser() made, and
        // anyone with a membership at these properties (accounts the API or
        // create_user made), found before the memberships go.
        $userIds = $this->scenarioUserIds;
        if ($this->scenarioPropertyIds) {
            $userIds = array_merge($userIds, $locator->get('PropertyMemberships')->find()
                ->select(['user_id'])->where(['property_id IN' => $this->scenarioPropertyIds])
                ->disableHydration()->all()->extract('user_id')->map(fn($id) => (int)$id)->toList());
        }
        $userIds = array_values(array_unique($userIds));
        foreach ($this->scenarioPropertyIds as $propertyId) {
            // Soft-deleted ones too (step 8): their discounts and extras still exist.
            $reservationIds = $locator->get('Reservations')->find('all', withDeleted: true)
                ->where(['property_id' => $propertyId])->all()->extract('id')->toList();
            $orderIds = $locator->get('FoodOrders')->find()
                ->where(['property_id' => $propertyId])->all()->extract('id')->toList();
            $invoiceIds = $locator->get('Invoices')->find()
                ->where(['property_id' => $propertyId])->all()->extract('id')->toList();
            $parents = ['reservation_id' => $reservationIds, 'food_order_id' => $orderIds, 'invoice_id' => $invoiceIds];
            foreach (self::PROPERTY_TABLES as $table => $key) {
                if ($parents[$key]) {
                    $locator->get($table)->deleteAll([$key . ' IN' => $parents[$key]]);
                }
            }
            $connection = $locator->get('Properties')->getConnection();
            foreach (self::LEDGER_TABLES as $table) {
                $connection->delete($table, ['property_id' => $propertyId]);
            }
            foreach (self::PROPERTY_SCOPED_TABLES as $table) {
                $locator->get($table)->deleteAll(['property_id' => $propertyId]);
            }
            $locator->get('Properties')->deleteAll(['id' => $propertyId]);
        }
        $userIds = array_values(array_unique(array_merge($userIds, $this->scenarioOwnerIds)));
        if ($userIds) {
            // Platform events (step 10) have no property: cleared by person.
            $locator->get('Users')->getConnection()
                ->delete('access_events', ['subject_user_id IN' => $userIds]);
            $locator->get('PropertyMemberships')->deleteAll(['user_id IN' => $userIds]);
            $locator->get('Users')->deleteAll(['id IN' => $userIds]);
        }
        $this->scenarioPropertyIds = [];
        $this->scenarioOwnerIds = [];
        $this->scenarioUserIds = [];
        if ($this->phaseBefore !== false) {
            $connection = $locator->get('Properties')->getConnection();
            if ($this->phaseBefore === null) {
                $connection->delete('platform_settings', ['setting_key' => Enforcement::KEY]);
            } else {
                $connection->update('platform_settings', ['value' => $this->phaseBefore], ['setting_key' => Enforcement::KEY]);
            }
            $this->phaseBefore = false;
        }
    }
}
