<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Test\TestSuite\PermissionCatalog;
use Cake\I18n\DateTime;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Routing\Router;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The access matrix: every API route, the permission it requires, and each
 * role's answer, all derived from the approved catalog (docs/PERMISSIONS.md).
 *
 * For every probe and every role: a role the catalog doesn't grant the
 * permission must get exactly 403; a role it does grant must get through
 * cleanly: not 401/403, and not a server error (a 500 hides whether the gate
 * works at all). Missing ids (404) and validation errors (400) are fine, so
 * the probes don't depend on data. A new route without a probe fails
 * testEveryApiRouteHasAProbe, so nothing ships unmapped.
 *
 * Data-dependent rules (cancelling a paid order, renaming a room, backdating,
 * correcting a stay) are scenario tests below or in their own suites.
 */
class PermissionMatrixApiTest extends TestCase
{
    use ApiScenarioTrait;
    use IntegrationTestTrait;
    use LocatorAwareTrait;

    private const ROLES = [
        'owner', 'admin', 'receptionist',
        'property_owner', 'housekeeping', 'maintenance', 'cashier', 'storekeeper', 'accountant',
    ];

    /**
     * Routes that need no permission: signing in, and what a signed-in user
     * always needs (who am I, sign out, their own sign-ins).
     */
    private const PUBLIC_ROUTES = [
        'POST /api/auth/login', 'GET /api/auth/me', 'POST /api/auth/logout', 'GET /api/auth/sign-ins',
    ];

    /**
     * [method, route template, permission, query string, body].
     * `{id}` becomes an id that doesn't exist, `{transition}` a real
     * transition, and `{property}` in a body the test property's id.
     */
    private const PROBES = [
        // Platform
        ['GET', '/api/platform/dashboard', 'platform.dashboard.view'],
        ['GET', '/api/platform/enforcement', 'platform.dashboard.view'],
        // Same phase: an allowed role is refused with 400 and nothing changes.
        [
            'POST', '/api/platform/enforcement', 'platform.enforcement.manage', '',
            ['phase' => 'report', 'reason' => 'Matrix probe'],
        ],
        ['POST', '/api/properties', 'platform.property.manage'],
        ['PATCH', '/api/properties/{id}', 'platform.property.manage'],
        ['PUT', '/api/properties/{id}', 'platform.property.manage'],
        ['GET', '/api/properties', 'settings.property.view'],
        // Operations
        ['GET', '/api/operations/today', 'operations.today.view'],
        ['GET', '/api/operations/activity', 'operations.staff.view'],
        // Finance
        ['GET', '/api/finance/collections', 'finance.collections.view'],
        ['GET', '/api/finance/collections', 'finance.collections.view_range', 'month=1&year=2026'],
        ['GET', '/api/finance/collections', 'finance.collections.view_range', 'from=2026-01-01&to=2026-01-31'],
        ['GET', '/api/finance/summary', 'finance.analytics.view'],
        ['GET', '/api/finance/seasonality', 'finance.analytics.view'],
        ['GET', '/api/invoices', 'finance.invoice.view'],
        ['GET', '/api/invoices/{id}', 'finance.invoice.view'],
        ['GET', '/api/receipt-series', 'finance.invoice.view'],
        ['POST', '/api/invoices/{id}/settle', 'finance.invoice.settle'],
        ['POST', '/api/invoices/{id}/refund', 'finance.invoice.refund', '', ['reason' => 'Matrix probe', 'amount' => 1, 'method' => 'cash']],
        ['POST', '/api/invoices/{id}/lines/{lineId}/reverse', 'finance.invoice.reverse', '', ['reason' => 'Matrix probe']],
        ['POST', '/api/invoices/{id}/void-request', 'finance.invoice.void_request', '', ['reason' => 'Matrix probe, a long enough reason', 'intended_total' => 1, 'intended_difference' => 0]],
        ['POST', '/api/invoices/{id}/void-withdraw', 'finance.invoice.void_request', '', ['reason' => 'Matrix probe']],
        ['GET', '/api/invoice-voids', 'finance.invoice.void_view'],
        ['GET', '/api/invoice-voids/review', 'finance.invoice.void_approve'],
        ['POST', '/api/invoice-voids/{id}/approve', 'finance.invoice.void_approve', '', ['reason' => 'Matrix probe']],
        ['POST', '/api/invoice-voids/{id}/reject', 'finance.invoice.void_approve', '', ['reason' => 'Matrix probe']],
        ['POST', '/api/receipt-series', 'finance.receipt_series.manage'],
        ['PATCH', '/api/receipt-series/{id}', 'finance.receipt_series.manage'],
        ['PUT', '/api/receipt-series/{id}', 'finance.receipt_series.manage'],
        ['DELETE', '/api/receipt-series/{id}', 'finance.receipt_series.manage'],
        // Front Desk
        ['GET', '/api/reservations', 'front_desk.reservation.view'],
        ['GET', '/api/reservations/stats', 'front_desk.reservation.view'],
        ['GET', '/api/reservations/{id}', 'front_desk.reservation.view'],
        ['POST', '/api/reservations', 'front_desk.reservation.manage'],
        ['GET', '/api/reservations/{id}/history', 'front_desk.reservation.view'],
        ['GET', '/api/reservations/{id}/price', 'front_desk.reservation.view'],
        ['GET', '/api/config-changes', 'settings.change_log.view'],
        ['GET', '/api/platform/property-changes', 'platform.property.manage'],
        ['PATCH', '/api/reservations/{id}', 'front_desk.reservation.manage'],
        ['PUT', '/api/reservations/{id}', 'front_desk.reservation.manage'],
        ['POST', '/api/reservations/{id}/{transition}', 'front_desk.reservation.manage'],
        ['POST', '/api/reservations/{id}/post-room-charge', 'front_desk.reservation.manage'],
        ['POST', '/api/reservations/{id}/booking-reference', 'front_desk.reservation.manage'],
        ['POST', '/api/reservations/{id}/reverse-room-charge', 'finance.invoice.reverse', '', ['reason' => 'Matrix probe']],
        ['DELETE', '/api/reservations/{id}', 'front_desk.reservation.delete'],
        ['POST', '/api/reservations/{id}/deposits', 'finance.deposit.record'],
        ['POST', '/api/deposits/{id}/refund', 'finance.deposit.refund', '', ['reason' => 'Matrix probe']],
        ['POST', '/api/deposits/{id}/void', 'finance.deposit.void', '', ['reason' => 'Matrix probe']],
        ['GET', '/api/deposit-date-rules', 'settings.configuration.view'],
        ['PATCH', '/api/deposit-date-rules', 'settings.deposit_rule.manage', '', ['reason' => 'Matrix probe']],
        ['GET', '/api/deposit-date-check', 'finance.deposit.record'],
        ['GET', '/api/reservation-rules', 'front_desk.reservation.view'],
        ['GET', '/api/housekeeping/board', 'rooms.housekeeping.view'],
        ['GET', '/api/housekeeping/tasks', 'rooms.housekeeping.view'],
        ['GET', '/api/housekeeping/tasks/{id}', 'rooms.housekeeping.view'],
        ['GET', '/api/housekeeping/tasks/{id}/history', 'rooms.housekeeping.view_history'],
        // The endpoint answers anyone who may assign or clean; the probe names the wider one.
        ['GET', '/api/housekeeping/assignees', 'rooms.housekeeping.clean'],
        ['POST', '/api/housekeeping/tasks/{id}/assign', 'rooms.housekeeping.assign', '', ['assigned_to' => 1]],
        ['POST', '/api/housekeeping/tasks/{id}/start', 'rooms.housekeeping.clean', '', ['version' => 1]],
        ['POST', '/api/housekeeping/tasks/{id}/clean', 'rooms.housekeeping.clean', '', ['version' => 1]],
        ['POST', '/api/housekeeping/tasks/{id}/inspect', 'rooms.housekeeping.inspect', '', ['version' => 1]],
        ['POST', '/api/housekeeping/tasks/{id}/send-back', 'rooms.housekeeping.send_back', '', ['reason' => 'Matrix probe', 'version' => 1]],
        ['POST', '/api/housekeeping/tasks/{id}/void', 'rooms.housekeeping.void', '', ['reason' => 'Matrix probe', 'version' => 1]],
        ['GET', '/api/housekeeping-settings', 'rooms.housekeeping.view'],
        ['GET', '/api/work-orders', 'rooms.workorder.view'],
        ['POST', '/api/work-orders', 'rooms.workorder.report', '', ['title' => 'Matrix probe', 'location' => 'Lobby']],
        ['GET', '/api/work-orders/assignees', 'rooms.workorder.update'],
        ['GET', '/api/work-orders/{id}', 'rooms.workorder.view'],
        ['PATCH', '/api/work-orders/{id}', 'rooms.workorder.update', '', ['title' => 'Matrix probe', 'version' => 1]],
        ['GET', '/api/work-orders/{id}/history', 'rooms.workorder.view_history'],
        ['POST', '/api/work-orders/{id}/assign', 'rooms.workorder.update', '', ['assigned_to' => 1, 'version' => 1]],
        ['POST', '/api/work-orders/{id}/start', 'rooms.workorder.update', '', ['version' => 1]],
        ['POST', '/api/work-orders/{id}/complete', 'rooms.workorder.update', '', ['version' => 1]],
        ['POST', '/api/work-orders/{id}/void', 'rooms.workorder.void', '', ['reason' => 'Matrix probe', 'version' => 1]],
        ['POST', '/api/work-orders/{id}/reopen', 'rooms.workorder.void', '', ['reason' => 'Matrix probe', 'version' => 1]],
        ['POST', '/api/work-orders/{id}/link-service', 'rooms.workorder.update', '', ['service_status' => 'maintenance', 'reason' => 'Matrix probe', 'version' => 1]],
        ['PUT', '/api/housekeeping-settings', 'settings.housekeeping.manage', '', ['reason' => 'Matrix probe', 'inspection_required' => false]],
        // Stock counts (Inventory)
        ['GET', '/api/stock-counts', 'inventory.count.view'],
        ['POST', '/api/stock-counts', 'inventory.count.start'],
        ['GET', '/api/stock-counts/{id}', 'inventory.count.view'],
        ['GET', '/api/stock-counts/{id}/history', 'inventory.count.view_history'],
        ['PUT', '/api/stock-counts/{id}/lines/{itemId}', 'inventory.count.start', '', ['counted_quantity' => 1, 'version' => 1]],
        ['POST', '/api/stock-counts/{id}/submit', 'inventory.count.submit', '', ['version' => 1]],
        ['POST', '/api/stock-counts/{id}/approve', 'inventory.count.approve', '', ['version' => 1]],
        ['POST', '/api/stock-counts/{id}/reject', 'inventory.count.approve', '', ['reason' => 'Matrix probe', 'version' => 1]],
        ['POST', '/api/stock-counts/{id}/void', 'inventory.count.approve', '', ['reason' => 'Matrix probe', 'version' => 1]],
        ['GET', '/api/stock-count-settings', 'inventory.count.view'],
        ['PUT', '/api/stock-count-settings', 'inventory.count.configure', '', ['reason' => 'Matrix probe', 'approval_required' => false]],
        // Purchasing (A3): quantities only; an unknown id is 404 for whoever may act.
        ['GET', '/api/suppliers', 'inventory.purchasing.view'],
        ['POST', '/api/suppliers', 'inventory.supplier.manage', '', ['name' => '']],
        ['PUT', '/api/suppliers/{id}', 'inventory.supplier.manage', '', ['version' => 1, 'name' => 'Matrix probe']],
        ['DELETE', '/api/suppliers/{id}', 'inventory.supplier.manage', '', ['reason' => 'Matrix probe']],
        ['GET', '/api/purchase-orders', 'inventory.purchasing.view'],
        ['POST', '/api/purchase-orders', 'inventory.purchasing.order', '', ['supplier_id' => self::MISSING_ID, 'lines' => []]],
        ['GET', '/api/purchase-orders/{id}', 'inventory.purchasing.view'],
        ['PUT', '/api/purchase-orders/{id}', 'inventory.purchasing.order', '', ['version' => 1, 'note' => 'Matrix probe']],
        ['GET', '/api/purchase-orders/{id}/history', 'inventory.purchasing.view_history'],
        ['POST', '/api/purchase-orders/{id}/submit', 'inventory.purchasing.order', '', ['version' => 1]],
        ['POST', '/api/purchase-orders/{id}/recall', 'inventory.purchasing.order', '', ['version' => 1]],
        ['POST', '/api/purchase-orders/{id}/copy', 'inventory.purchasing.order'],
        ['POST', '/api/purchase-orders/{id}/approve', 'inventory.purchasing.approve', '', ['version' => 1]],
        ['POST', '/api/purchase-orders/{id}/reject', 'inventory.purchasing.approve', '', ['reason' => 'Matrix probe', 'version' => 1]],
        ['POST', '/api/purchase-orders/{id}/receive', 'inventory.purchasing.receive', '', ['version' => 1, 'key' => 'matrix-probe', 'lines' => [['line_id' => 1, 'quantity' => 1]]]],
        ['POST', '/api/purchase-orders/{id}/cancel', 'inventory.purchasing.cancel', '', ['reason' => 'Matrix probe', 'version' => 1]],
        ['POST', '/api/purchase-orders/{id}/close', 'inventory.purchasing.cancel', '', ['reason' => 'Matrix probe', 'version' => 1]],
        ['GET', '/api/purchasing-settings', 'inventory.purchasing.view'],
        ['PUT', '/api/purchasing-settings', 'inventory.purchasing.configure', '', ['reason' => 'Matrix probe', 'approval_required' => false]],
        ['GET', '/api/time-settings', 'settings.payroll.view'],
        ['PUT', '/api/time-settings', 'settings.payroll.edit', '', ['reason' => 'Matrix probe', 'breaks_enabled' => true]],
        ['PUT', '/api/time-settings/overtime-approval', 'settings.overtime.edit', '', ['reason' => 'Matrix probe', 'requires_approval' => false]],
        ['GET', '/api/pay-periods', 'staff.time.view'],
        ['GET', '/api/overtime', 'staff.overtime.view'],
        ['GET', '/api/overtime/day', 'staff.overtime.file', 'date=2026-12-01'],
        ['POST', '/api/overtime', 'staff.overtime.file', '', ['work_date' => '2026-12-01', 'hours' => 1]],
        ['POST', '/api/overtime/file-on-behalf', 'staff.overtime.file_on_behalf', '', ['staff_id' => 1, 'work_date' => '2026-12-01', 'hours' => 1, 'reason' => 'Matrix probe']],
        ['GET', '/api/overtime/{id}/history', 'staff.overtime.view'],
        ['POST', '/api/overtime/{id}/withdraw', 'staff.overtime.file', '', ['version' => 1]],
        ['POST', '/api/overtime/{id}/approve', 'staff.overtime.approve', '', ['version' => 1]],
        ['POST', '/api/overtime/{id}/decline', 'staff.overtime.approve', '', ['reason' => 'Matrix probe', 'version' => 1]],
        ['POST', '/api/overtime/{id}/revoke', 'staff.overtime.approve', '', ['reason' => 'Matrix probe', 'version' => 1]],
        ['GET', '/api/time/status', 'staff.time.view'],
        ['POST', '/api/time/clock-in', 'staff.time.clock'],
        ['POST', '/api/time/clock-out', 'staff.time.clock'],
        ['POST', '/api/time/break-start', 'staff.time.clock'],
        ['POST', '/api/time/break-end', 'staff.time.clock'],
        ['GET', '/api/time-entries', 'staff.time.view'],
        ['GET', '/api/time-entries/{id}', 'staff.time.view'],
        ['GET', '/api/time-entries/{id}/history', 'staff.time.view'],
        ['POST', '/api/time-entries', 'staff.time.correct', '', ['reason' => 'Matrix probe']],
        ['PATCH', '/api/time-entries/{id}', 'staff.time.correct', '', ['reason' => 'Matrix probe']],
        ['POST', '/api/time-entries/{id}/void', 'staff.time.correct', '', ['reason' => 'Matrix probe']],
        ['GET', '/api/timesheets', 'staff.time.view'],
        ['GET', '/api/timesheets/{user_id}/{period_start}', 'staff.time.view'],
        ['GET', '/api/timesheets/{user_id}/{period_start}/history', 'staff.time.view'],
        // Someone else's timesheet (the probe's user id is nobody's), so approving rights decide.
        ['POST', '/api/timesheets/{user_id}/{period_start}/submit', 'staff.timesheet.approve'],
        ['POST', '/api/timesheets/{user_id}/{period_start}/approve', 'staff.timesheet.approve'],
        ['POST', '/api/timesheets/{user_id}/{period_start}/reopen', 'staff.timesheet.approve', '', ['reason' => 'Matrix probe']],
        ['PATCH', '/api/reservation-rules', 'settings.reservation_rule.manage', '', ['reason' => 'Matrix probe']],
        ['GET', '/api/reservations/{id}/no-show', 'front_desk.reservation.manage'],
        ['POST', '/api/reservations/{id}/no-show', 'front_desk.reservation.manage'],
        ['POST', '/api/reservations/{id}/rebook', 'front_desk.reservation.manage', '', ['reason' => 'Matrix probe']],
        // Guests
        ['GET', '/api/guests', 'guests.guest.view'],
        ['GET', '/api/guests/stats', 'guests.guest.view'],
        ['GET', '/api/guests/{id}', 'guests.guest.view'],
        ['POST', '/api/guests', 'guests.guest.manage'],
        ['PATCH', '/api/guests/{id}', 'guests.guest.manage'],
        ['PUT', '/api/guests/{id}', 'guests.guest.manage'],
        // POS
        ['GET', '/api/food-orders', 'pos.sale.view'],
        ['GET', '/api/food-orders/{id}', 'pos.sale.view'],
        ['GET', '/api/food-menu-items', 'pos.sale.view'],
        ['POST', '/api/food-orders', 'pos.sale.manage'],
        ['POST', '/api/food-orders/{id}/serve', 'pos.sale.manage'],
        ['POST', '/api/food-orders/{id}/cancel', 'pos.sale.manage'],
        ['POST', '/api/food-orders/{id}/refund', 'pos.sale.cancel_paid', '', ['reason' => 'Matrix probe', 'method' => 'cash']],
        ['POST', '/api/food-menu-items', 'pos.menu.manage'],
        ['PATCH', '/api/food-menu-items/{id}', 'pos.menu.manage'],
        ['PUT', '/api/food-menu-items/{id}', 'pos.menu.manage'],
        ['DELETE', '/api/food-menu-items/{id}', 'pos.menu.manage'],
        // Rooms
        ['GET', '/api/rooms', 'rooms.room.view'],
        ['PATCH', '/api/rooms/{id}', 'rooms.room.update_status', '', ['status' => 'maintenance']],
        ['PUT', '/api/rooms/{id}', 'rooms.room.update_status', '', ['status' => 'maintenance']],
        // Inventory
        ['GET', '/api/inventory-items', 'inventory.item.view'],
        ['GET', '/api/inventory-items/{id}', 'inventory.item.view'],
        ['GET', '/api/inventory-categories', 'inventory.item.view'],
        ['GET', '/api/stock-movements', 'inventory.item.view'],
        ['POST', '/api/inventory-items', 'inventory.item.manage'],
        ['PATCH', '/api/inventory-items/{id}', 'inventory.item.manage'],
        ['PUT', '/api/inventory-items/{id}', 'inventory.item.manage'],
        ['DELETE', '/api/inventory-items/{id}', 'inventory.item.manage'],
        ['POST', '/api/inventory-categories', 'inventory.category.manage'],
        ['DELETE', '/api/inventory-categories/{id}', 'inventory.category.manage'],
        ['POST', '/api/stock-movements', 'inventory.stock.adjust'],
        // Settings
        ['GET', '/api/room-rates', 'settings.configuration.view'],
        ['GET', '/api/promo-rates', 'settings.configuration.view'],
        ['GET', '/api/booking-sources', 'settings.configuration.view'],
        ['GET', '/api/extra-charges', 'settings.configuration.view'],
        ['POST', '/api/rooms', 'settings.room.manage'],
        ['DELETE', '/api/rooms/{id}', 'settings.room.manage'],
        ['POST', '/api/room-rates', 'settings.room_rate.manage'],
        ['PATCH', '/api/room-rates/{id}', 'settings.room_rate.manage'],
        ['PUT', '/api/room-rates/{id}', 'settings.room_rate.manage'],
        ['POST', '/api/promo-rates', 'settings.promo_rate.manage'],
        ['PATCH', '/api/promo-rates/{id}', 'settings.promo_rate.manage'],
        ['PUT', '/api/promo-rates/{id}', 'settings.promo_rate.manage'],
        ['DELETE', '/api/promo-rates/{id}', 'settings.promo_rate.manage'],
        ['POST', '/api/extra-charges', 'settings.extra_charge.manage'],
        ['PATCH', '/api/extra-charges/{id}', 'settings.extra_charge.manage'],
        ['PUT', '/api/extra-charges/{id}', 'settings.extra_charge.manage'],
        ['DELETE', '/api/extra-charges/{id}', 'settings.extra_charge.manage'],
        // Staff
        ['GET', '/api/users', 'staff.account.view'],
        ['POST', '/api/users', 'staff.account.manage', '', ['role' => 'receptionist', 'property_id' => '{property}']],
        ['PATCH', '/api/users/{id}', 'staff.account.manage'],
        ['PUT', '/api/users/{id}', 'staff.account.manage'],
        ['POST', '/api/users/{id}/reset-password', 'staff.account.manage'],
        ['GET', '/api/users/{id}/access-history', 'staff.access_history.view'],
        // Support access (step 10b): no reason in the probe, so a holder gets 400 and no session opens.
        ['POST', '/api/platform/support-sessions', 'platform.support_access.start', '', ['property_id' => '{property}']],
        ['POST', '/api/platform/support-sessions/{id}/end', 'platform.support_access.start'],
        ['GET', '/api/support-sessions', 'staff.access_history.view'],
        ['GET', '/api/support-sessions/{id}', 'staff.access_history.view'],
        ['POST', '/api/support-sessions/{id}/end', 'staff.account.manage'],
        ['GET', '/api/roles', 'settings.role.view'],
        ['GET', '/api/roles/history', 'settings.role.view'],
        ['GET', '/api/platform/role-history', 'platform.dashboard.view'],
        // The role catalog (Phase 3b). Probes carry no name or reason: an allowed
        // role is refused with 400 or 404 and nothing is created.
        ['GET', '/api/platform/roles', 'platform.dashboard.view'],
        ['POST', '/api/platform/roles', 'platform.role.manage'],
        ['GET', '/api/platform/roles/{id}', 'platform.dashboard.view'],
        ['PATCH', '/api/platform/roles/{id}', 'platform.role.manage'],
        ['POST', '/api/platform/roles/{id}/preview', 'platform.role.manage'],
        ['POST', '/api/platform/roles/{id}/review', 'platform.role.manage'],
        ['POST', '/api/platform/roles/{id}/archive', 'platform.role.manage'],
        ['POST', '/api/platform/roles/{id}/restore', 'platform.role.manage'],
        // Data exports (step 10c): no range in the probe, so a holder gets 400 and nothing is recorded.
        ['GET', '/api/reservations/export', 'front_desk.reservation.export'],
        ['GET', '/api/guests/export', 'guests.guest.export'],
        ['GET', '/api/guests/{id}/history', 'guests.guest.view_history'],
        // Guest search and matching by POST body (G5, P6).
        ['POST', '/api/guests/match', 'guests.guest.view'],
        ['POST', '/api/guests/search', 'guests.guest.view'],
        // Guest merge (A7): held by no role yet.
        ['POST', '/api/guests/{id}/merge', 'guests.guest.merge', '', ['into_id' => 1, 'reason' => 'Matrix probe']],
        ['POST', '/api/guests/{id}/merge-preview', 'guests.guest.merge', '', ['into_id' => 1]],
        ['POST', '/api/guests/duplicates', 'guests.guest.merge'],
        ['POST', '/api/guests/{id}/unmerge', 'guests.guest.unmerge', '', ['reason' => 'Matrix probe']],
        // Room service (G4).
        ['POST', '/api/rooms/{id}/service', 'rooms.room.update_status', '', ['service_status' => 'maintenance', 'reason' => 'probe']],
        ['GET', '/api/rooms/{id}/history', 'rooms.room.view_history'],
        ['GET', '/api/invoices/export', 'finance.invoice.export'],
        ['GET', '/api/finance/collections/export', 'finance.collections.export'],
    ];

    private const MISSING_ID = '999999999';

    private int $propertyId;

    /**
     * @var array<string, string> Bearer token per role.
     */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $tag = uniqid();
        $this->propertyId = $this->createProperty('Permission Matrix Resort');
        foreach (self::ROLES as $role) {
            $propertyId = $role === 'owner' ? null : $this->propertyId;
            $this->tokens[$role] = $this->makeUser($propertyId, $role, "matrix-$role-$tag@example.test");
        }
    }

    protected function tearDown(): void
    {
        $this->cleanupScenario();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: array<string, mixed>}>
     */
    public static function probeProvider(): array
    {
        $cases = [];
        foreach (self::PROBES as $probe) {
            [$method, $template, $permission] = $probe;
            $query = $probe[3] ?? '';
            $label = "$method $template" . ($query !== '' ? "?$query" : '');
            $cases[$label] = [$method, $template, $permission, $query, $probe[4] ?? []];
        }

        return $cases;
    }

    /**
     * Build the URL for a probe. The Platform Owner isn't bound to a property,
     * so every probe names the test property; staff ignore the parameter.
     */
    private function urlFor(string $template, string $query): string
    {
        $path = strtr($template, ['{id}' => self::MISSING_ID, '{lineId}' => self::MISSING_ID, '{itemId}' => self::MISSING_ID, '{transition}' => 'check-in',
            '{user_id}' => self::MISSING_ID, '{period_start}' => '2026-01-01']);
        $params = 'property_id=' . $this->propertyId . ($query !== '' ? '&' . $query : '');

        return "$path?$params";
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function bodyFor(array $body): array
    {
        return array_map(fn($v) => $v === '{property}' ? $this->propertyId : $v, $body);
    }

    /**
     * The last response let an authorized caller through: no 401/403, and no
     * server error.
     */
    private function assertAllowed(string $context): void
    {
        $status = $this->_response->getStatusCode();
        $this->assertTrue(
            !in_array($status, [401, 403], true) && $status < 500,
            sprintf('%s: expected to get through, got %d: %s', $context, $status, $this->_response->getBody()),
        );
    }

    #[DataProvider('probeProvider')]
    public function testEachRoleGetsWhatTheCatalogGrants(
        string $method,
        string $template,
        string $permission,
        string $query,
        array $body,
    ): void {
        $url = $this->urlFor($template, $query);
        foreach (self::ROLES as $role) {
            $this->callAs($this->tokens[$role], $method, $url, $this->bodyFor($body));
            $status = $this->_response->getStatusCode();
            if (PermissionCatalog::grants($role, $permission)) {
                $this->assertAllowed(sprintf('%s %s: %s holds %s', $method, $url, $role, $permission));
            } else {
                $this->assertSame(403, $status, sprintf(
                    '%s %s: %s lacks %s and must get 403, got %d: %s',
                    $method,
                    $url,
                    $role,
                    $permission,
                    $status,
                    $this->_response->getBody(),
                ));
            }
        }
    }

    public function testEveryApiRouteHasAProbe(): void
    {
        // Any request loads the application's routes into the Router.
        $this->callAs($this->tokens['admin'], 'GET', '/api/auth/me');
        $this->assertResponseOk();

        $probed = [];
        foreach (self::PROBES as [$method, $template]) {
            $probed["$method $template"] = true;
        }
        $missing = [];
        $seen = 0;
        foreach (Router::getRouteCollection()->routes() as $route) {
            if (!str_starts_with($route->template, '/api/') || str_contains($route->template, '{controller}')) {
                continue;
            }
            foreach ((array)($route->defaults['_method'] ?? []) as $method) {
                $seen++;
                $key = strtoupper($method) . ' ' . $route->template;
                if (!isset($probed[$key]) && !in_array($key, self::PUBLIC_ROUTES, true)) {
                    $missing[] = $key;
                }
            }
        }

        $this->assertGreaterThan(count(self::PUBLIC_ROUTES), $seen, 'No API routes were loaded.');
        $this->assertSame([], $missing, 'Add these routes to PROBES (and their permission to docs/PERMISSIONS.md).');
    }

    public function testEveryProbeNamesACatalogPermission(): void
    {
        $catalog = PermissionCatalog::rows();
        $unknown = [];
        foreach (self::PROBES as [$method, $template, $permission]) {
            if (!isset($catalog[$permission])) {
                $unknown[] = "$method $template → $permission";
            }
        }
        $this->assertSame([], $unknown);
    }

    /**
     * Deny by default: a signed-in user whose role grants nothing (a role
     * with no grants, standing in for any future role before it's given
     * any) is refused by every route except the always-allowed ones.
     */
    public function testAUserWithNoPermissionsIsRefusedEverywhere(): void
    {
        $token = $this->makeUser($this->propertyId, 'receptionist', 'matrix-none-' . uniqid() . '@example.test');
        // Through the connection: the app changes roles only through
        // RoleDefinitions (G7), and this stand-in role is test scaffolding.
        $connection = $this->getTableLocator()->get('Roles')->getConnection();
        $connection->insert('roles', ['code' => 'test-none-' . uniqid(), 'name' => 'No grants', 'scope' => 'property']);
        $emptyId = (int)$connection->getDriver()->lastInsertId('roles');
        $this->getTableLocator()->get('PropertyMemberships')
            ->updateAll(['role_id' => $emptyId], ['user_id' => $this->userIdFor($token)]);
        try {
            $this->assertRefusedEverywhere($token);
        } finally {
            $connection->delete('roles', ['id' => $emptyId]);
        }
    }

    /**
     * An account whose membership has ended holds nothing at all, whatever
     * its role column still says (step 10b).
     */
    public function testAUserWhoseMembershipEndedIsRefusedEverywhere(): void
    {
        $token = $this->makeUser($this->propertyId, 'admin', 'matrix-ended-' . uniqid() . '@example.test');
        $this->getTableLocator()->get('PropertyMemberships')
            ->updateAll(['ended_at' => new DateTime()], ['user_id' => $this->userIdFor($token)]);

        $this->assertRefusedEverywhere($token);
    }

    private function assertRefusedEverywhere(string $token): void
    {
        $this->callAs($token, 'GET', '/api/auth/me');
        $this->assertResponseOk();
        $this->assertSame([], $this->responseJson()['user']['permissions']);

        $allowed = [];
        foreach (self::probeProvider() as $label => [$method, $template, , $query, $body]) {
            $this->callAs($token, $method, $this->urlFor($template, $query), $this->bodyFor($body));
            if ($this->_response->getStatusCode() !== 403) {
                $allowed[] = sprintf('%s → %d', $label, $this->_response->getStatusCode());
            }
        }
        $this->assertSame([], $allowed, 'A user without permissions must get 403 here.');
    }

    public function testAuthMeListsWhatEachRoleHolds(): void
    {
        foreach (self::ROLES as $role) {
            $this->callAs($this->tokens[$role], 'GET', '/api/auth/me');
            $this->assertResponseOk();
            $expected = array_keys(array_filter(
                PermissionCatalog::rows(),
                fn($row) => in_array($role, $row['roles'], true),
            ));
            sort($expected);
            $this->assertSame($expected, $this->responseJson()['user']['permissions'], "permissions for $role");
        }
    }

    // ------------------------------------------- rules that depend on the data

    public function testOnlyCancelPaidHoldersCancelAServedPaidOrder(): void
    {
        foreach (self::ROLES as $role) {
            $orderId = $this->insertRow('FoodOrders', [
                'property_id' => $this->propertyId,
                'receptionist_id' => $this->userIdFor($this->tokens['admin']),
                'status' => 'served', 'payment_status' => 'paid', 'payment_method' => 'cash',
                'total' => 0, 'total_diners' => 1,
            ]);
            $this->callAs(
                $this->tokens[$role],
                'POST',
                "/api/food-orders/$orderId/cancel?property_id={$this->propertyId}",
            );
            $status = $this->_response->getStatusCode();
            if (PermissionCatalog::grants($role, 'pos.sale.cancel_paid')) {
                $this->assertAllowed("$role cancelling a paid, served order");
            } else {
                $this->assertSame(403, $status, "$role cancelling a paid, served order");
            }
        }
    }

    public function testOnlyRoomManagersRenameARoomButAnyoneHoldingStatusMayChangeIt(): void
    {
        foreach (self::ROLES as $i => $role) {
            $roomId = $this->insertRow('Rooms', [
                'property_id' => $this->propertyId, 'room_number' => "MX-$i", 'room_type' => 'Deluxe',
                'status' => 'available',
            ]);
            $url = "/api/rooms/$roomId?property_id={$this->propertyId}";

            // Service status (G4): POST /rooms/{id}/service; occupancy can't be set by hand.
            $this->callAs($this->tokens[$role], 'POST', "/api/rooms/$roomId/service?property_id={$this->propertyId}", [
                'service_status' => 'maintenance', 'reason' => 'Leaking tap',
            ]);
            if (!PermissionCatalog::grants($role, 'rooms.room.update_status')) {
                // The Platform Owner since step 10b: no hotel permissions at all.
                $this->assertResponseCode(403, "$role changing a room's service status");
                continue;
            }
            $this->assertResponseOk("$role putting a room under maintenance");

            $this->callAs($this->tokens[$role], 'PATCH', $url, ['room_number' => "MX-$i-renamed"]);
            if (PermissionCatalog::grants($role, 'settings.room.manage')) {
                $this->assertAllowed("$role renaming a room");
            } else {
                $this->assertResponseCode(403, "$role renaming a room");
            }
        }
    }
}
