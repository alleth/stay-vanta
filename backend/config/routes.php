<?php
/**
 * Routes configuration.
 *
 * In this file, you set up routes to your controllers and their actions.
 * Routes are very important mechanism that allows you to freely connect
 * different URLs to chosen controllers and their actions (functions).
 *
 * It's loaded within the context of `Application::routes()` method which
 * receives a `RouteBuilder` instance `$routes` as method argument.
 *
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright     Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 * @link          https://cakephp.org CakePHP(tm) Project
 * @license       https://opensource.org/licenses/mit-license.php MIT License
 */

use Cake\Routing\Route\DashedRoute;
use Cake\Routing\RouteBuilder;

/*
 * This file is loaded in the context of the `Application` class.
 * So you can use `$this` to reference the application class instance
 * if required.
 */
return function (RouteBuilder $routes): void {
    /*
     * The default class to use for all routes
     *
     * The following route classes are supplied with CakePHP and are appropriate
     * to set as the default:
     *
     * - Route
     * - InflectedRoute
     * - DashedRoute
     *
     * If no call is made to `Router::defaultRouteClass()`, the class used is
     * `Route` (`Cake\Routing\Route\Route`)
     *
     * Note that `Route` does not do any inflections on URLs which will result in
     * inconsistently cased URLs when used with `{plugin}`, `{controller}` and
     * `{action}` markers.
     */
    $routes->setRouteClass(DashedRoute::class);

    /*
     * StayVanta JSON API. Token-based, stateless, no CSRF (see Application).
     * Controllers live in src/Controller/Api and extend Api\AppController.
     */
    $routes->prefix('Api', ['path' => '/api'], function (RouteBuilder $builder): void {
        $builder->setExtensions(['json']);

        $builder->post('/auth/login', ['controller' => 'Auth', 'action' => 'login']);
        $builder->post('/auth/logout', ['controller' => 'Auth', 'action' => 'logout']);
        $builder->get('/auth/me', ['controller' => 'Auth', 'action' => 'me']);
        $builder->get('/auth/sign-ins', ['controller' => 'Auth', 'action' => 'signIns']);

        // Properties (hotels & resorts).
        $builder->get('/properties', ['controller' => 'Properties', 'action' => 'index']);
        $builder->post('/properties', ['controller' => 'Properties', 'action' => 'add']);
        $builder->patch('/properties/{id}', ['controller' => 'Properties', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/properties/{id}', ['controller' => 'Properties', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        // Operations (display only), Finance (money), Platform (owner).
        $builder->get('/operations/today', ['controller' => 'Operations', 'action' => 'today']);
        $builder->get('/operations/activity', ['controller' => 'Operations', 'action' => 'activity']);
        $builder->get('/finance/collections', ['controller' => 'Finance', 'action' => 'collections']);
        $builder->get('/finance/collections/export', ['controller' => 'Finance', 'action' => 'exportCollections']);
        $builder->get('/finance/summary', ['controller' => 'Finance', 'action' => 'summary']);
        $builder->get('/finance/seasonality', ['controller' => 'Finance', 'action' => 'seasonality']);
        $builder->get('/platform/dashboard', ['controller' => 'Platform', 'action' => 'dashboard']);
        // Subscription enforcement (G6): the phase, its preview and history; changed with a reason.
        $builder->get('/platform/enforcement', ['controller' => 'Platform', 'action' => 'enforcement']);
        $builder->post('/platform/enforcement', ['controller' => 'Platform', 'action' => 'changeEnforcement']);
        // The configuration change log (step 9).
        $builder->get('/platform/property-changes', ['controller' => 'ConfigChanges', 'action' => 'propertyChanges']);
        $builder->get('/config-changes', ['controller' => 'ConfigChanges', 'action' => 'index']);

        // Support access (step 10b, A6): the Platform Owner starts and ends
        // their session; the property's Manager sees and may end it.
        $builder->post('/platform/support-sessions', ['controller' => 'SupportSessions', 'action' => 'start']);
        $builder->post('/platform/support-sessions/{id}/end', ['controller' => 'SupportSessions', 'action' => 'endOwn'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/support-sessions', ['controller' => 'SupportSessions', 'action' => 'index']);
        $builder->get('/support-sessions/{id}', ['controller' => 'SupportSessions', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/support-sessions/{id}/end', ['controller' => 'SupportSessions', 'action' => 'endAtProperty'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        // Role definitions, read-only (step 10b).
        $builder->get('/roles', ['controller' => 'Roles', 'action' => 'index']);
        // Role-definition history (G7): Managers here, the Platform Owner below.
        $builder->get('/roles/history', ['controller' => 'Roles', 'action' => 'history']);
        $builder->get('/platform/role-history', ['controller' => 'Roles', 'action' => 'platformHistory']);
        // The role catalog (Phase 3b): the Platform Owner creates, copies, edits,
        // reviews, archives and restores custom roles; built-ins stay locked.
        $builder->get('/platform/roles', ['controller' => 'PlatformRoles', 'action' => 'index']);
        $builder->post('/platform/roles', ['controller' => 'PlatformRoles', 'action' => 'add']);
        $builder->get('/platform/roles/{id}', ['controller' => 'PlatformRoles', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->patch('/platform/roles/{id}', ['controller' => 'PlatformRoles', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/platform/roles/{id}/preview', ['controller' => 'PlatformRoles', 'action' => 'preview'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/platform/roles/{id}/review', ['controller' => 'PlatformRoles', 'action' => 'review'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/platform/roles/{id}/archive', ['controller' => 'PlatformRoles', 'action' => 'archive'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/platform/roles/{id}/restore', ['controller' => 'PlatformRoles', 'action' => 'restore'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        // Staff (users).
        $builder->get('/users', ['controller' => 'Users', 'action' => 'index']);
        $builder->post('/users', ['controller' => 'Users', 'action' => 'add']);
        $builder->patch('/users/{id}', ['controller' => 'Users', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/users/{id}', ['controller' => 'Users', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/users/{id}/reset-password', ['controller' => 'Users', 'action' => 'resetPassword'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/users/{id}/access-history', ['controller' => 'Users', 'action' => 'accessHistory'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        // Inventory module.
        $builder->get('/inventory-categories', ['controller' => 'InventoryCategories', 'action' => 'index']);
        $builder->post('/inventory-categories', ['controller' => 'InventoryCategories', 'action' => 'add']);
        $builder->delete('/inventory-categories/{id}', ['controller' => 'InventoryCategories', 'action' => 'delete'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        $builder->get('/inventory-items', ['controller' => 'InventoryItems', 'action' => 'index']);
        $builder->post('/inventory-items', ['controller' => 'InventoryItems', 'action' => 'add']);
        $builder->get('/inventory-items/{id}', ['controller' => 'InventoryItems', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/inventory-items/{id}', ['controller' => 'InventoryItems', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->patch('/inventory-items/{id}', ['controller' => 'InventoryItems', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->delete('/inventory-items/{id}', ['controller' => 'InventoryItems', 'action' => 'delete'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        $builder->get('/stock-movements', ['controller' => 'StockMovements', 'action' => 'index']);
        $builder->post('/stock-movements', ['controller' => 'StockMovements', 'action' => 'add']);

        // Receipt booklet series (physical sales invoice & official receipt numbers).
        $builder->get('/receipt-series', ['controller' => 'ReceiptSeries', 'action' => 'index']);
        $builder->post('/receipt-series', ['controller' => 'ReceiptSeries', 'action' => 'add']);
        $builder->patch('/receipt-series/{id}', ['controller' => 'ReceiptSeries', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/receipt-series/{id}', ['controller' => 'ReceiptSeries', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->delete('/receipt-series/{id}', ['controller' => 'ReceiptSeries', 'action' => 'delete'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        // Front Desk module: rooms, rates, reservations.
        $builder->get('/rooms', ['controller' => 'Rooms', 'action' => 'index']);
        $builder->post('/rooms', ['controller' => 'Rooms', 'action' => 'add']);
        // Room service availability and its history (G4).
        $builder->post('/rooms/{id}/service', ['controller' => 'Rooms', 'action' => 'service'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/rooms/{id}/history', ['controller' => 'Rooms', 'action' => 'history'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->patch('/rooms/{id}', ['controller' => 'Rooms', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/rooms/{id}', ['controller' => 'Rooms', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->delete('/rooms/{id}', ['controller' => 'Rooms', 'action' => 'delete'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        $builder->get('/room-rates', ['controller' => 'RoomRates', 'action' => 'index']);
        $builder->post('/room-rates', ['controller' => 'RoomRates', 'action' => 'add']);
        $builder->patch('/room-rates/{id}', ['controller' => 'RoomRates', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/room-rates/{id}', ['controller' => 'RoomRates', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        // Booking sources (read-only; created implicitly via Add promo rate).
        $builder->get('/booking-sources', ['controller' => 'BookingSources', 'action' => 'index']);

        // Promo rates (admin-configured OTA nightly prices per booking source).
        $builder->get('/promo-rates', ['controller' => 'PromoRates', 'action' => 'index']);
        $builder->post('/promo-rates', ['controller' => 'PromoRates', 'action' => 'add']);
        $builder->patch('/promo-rates/{id}', ['controller' => 'PromoRates', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/promo-rates/{id}', ['controller' => 'PromoRates', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->delete('/promo-rates/{id}', ['controller' => 'PromoRates', 'action' => 'delete'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        // Extra charges (admin-configurable surcharges, e.g. early check-in).
        $builder->get('/extra-charges', ['controller' => 'ExtraCharges', 'action' => 'index']);
        $builder->post('/extra-charges', ['controller' => 'ExtraCharges', 'action' => 'add']);
        $builder->patch('/extra-charges/{id}', ['controller' => 'ExtraCharges', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/extra-charges/{id}', ['controller' => 'ExtraCharges', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->delete('/extra-charges/{id}', ['controller' => 'ExtraCharges', 'action' => 'delete'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        $builder->get('/reservations', ['controller' => 'Reservations', 'action' => 'index']);
        $builder->get('/reservations/{id}', ['controller' => 'Reservations', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/reservations/stats', ['controller' => 'Reservations', 'action' => 'stats']);
        // Data exports (step 10c, Managers): CSV, recorded as data_exported.
        $builder->get('/reservations/export', ['controller' => 'Reservations', 'action' => 'export']);
        $builder->get('/reservations/{id}/history', ['controller' => 'Reservations', 'action' => 'history'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/reservations/{id}/price', ['controller' => 'Reservations', 'action' => 'price'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/reservations', ['controller' => 'Reservations', 'action' => 'add']);
        $builder->patch('/reservations/{id}', ['controller' => 'Reservations', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/reservations/{id}', ['controller' => 'Reservations', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->delete('/reservations/{id}', ['controller' => 'Reservations', 'action' => 'delete'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/reservations/{id}/{transition}', ['controller' => 'Reservations', 'action' => 'transition'])
            ->setPatterns(['id' => '\d+', 'transition' => 'check-in|check-out|cancel'])
            ->setPass(['id', 'transition']);
        $builder->post(
            '/reservations/{id}/post-room-charge',
            ['controller' => 'Reservations', 'action' => 'postCharge'],
        )->setPatterns(['id' => '\d+'])->setPass(['id']);
        // Reservation Types phase 3: take a deposit; a Manager gives one back.
        $builder->post(
            '/reservations/{id}/deposits',
            ['controller' => 'Reservations', 'action' => 'addDeposit'],
        )->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/deposits/{id}/refund', ['controller' => 'Deposits', 'action' => 'refund'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/deposits/{id}/void', ['controller' => 'Deposits', 'action' => 'void'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/deposit-date-rules', ['controller' => 'Deposits', 'action' => 'dateRules']);
        $builder->patch('/deposit-date-rules', ['controller' => 'Deposits', 'action' => 'updateDateRules']);
        $builder->get('/deposit-date-check', ['controller' => 'Deposits', 'action' => 'dateCheck']);
        // Time keeping T1 (slice 1): break settings and the pay period.
        $builder->get('/time-settings', ['controller' => 'TimeSettings', 'action' => 'view']);
        $builder->put('/time-settings', ['controller' => 'TimeSettings', 'action' => 'edit']);
        $builder->put('/time-settings/overtime-approval', ['controller' => 'TimeSettings', 'action' => 'overtimeApproval']);
        $builder->get('/pay-periods', ['controller' => 'TimeSettings', 'action' => 'periods']);
        // Overtime filing (OT2): hours only; approvals never your own.
        $builder->get('/overtime', ['controller' => 'Overtime', 'action' => 'index']);
        $builder->get('/overtime/day', ['controller' => 'Overtime', 'action' => 'day']);
        $builder->post('/overtime', ['controller' => 'Overtime', 'action' => 'add']);
        $builder->post('/overtime/file-on-behalf', ['controller' => 'Overtime', 'action' => 'fileOnBehalf']);
        $builder->get('/overtime/{id}/history', ['controller' => 'Overtime', 'action' => 'history'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        foreach (['withdraw', 'approve', 'decline', 'revoke'] as $action) {
            $builder->post('/overtime/{id}/' . $action, ['controller' => 'Overtime', 'action' => $action])
                ->setPatterns(['id' => '\d+'])->setPass(['id']);
        }
        // Time keeping T1 (slice 2): clock in and out, breaks, and the entries they make.
        $builder->get('/time/status', ['controller' => 'Time', 'action' => 'status']);
        $builder->post('/time/clock-in', ['controller' => 'Time', 'action' => 'clockIn']);
        $builder->post('/time/clock-out', ['controller' => 'Time', 'action' => 'clockOut']);
        $builder->post('/time/break-start', ['controller' => 'Time', 'action' => 'breakStart']);
        $builder->post('/time/break-end', ['controller' => 'Time', 'action' => 'breakEnd']);
        $builder->get('/time-entries', ['controller' => 'TimeEntries', 'action' => 'index']);
        $builder->get('/time-entries/{id}', ['controller' => 'TimeEntries', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/time-entries/{id}/history', ['controller' => 'TimeEntries', 'action' => 'history'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        // Time keeping T1 (slice 3): a Manager's additions and corrections, and timesheets.
        $builder->post('/time-entries', ['controller' => 'TimeCorrections', 'action' => 'add']);
        $builder->patch('/time-entries/{id}', ['controller' => 'TimeCorrections', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/time-entries/{id}/void', ['controller' => 'TimeCorrections', 'action' => 'void'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/timesheets', ['controller' => 'Timesheets', 'action' => 'index']);
        $sheetPatterns = ['user_id' => '\d+', 'period_start' => '\d{4}-\d{2}-\d{2}'];
        $builder->get('/timesheets/{user_id}/{period_start}', ['controller' => 'Timesheets', 'action' => 'view'])
            ->setPatterns($sheetPatterns)->setPass(['user_id', 'period_start']);
        $builder->get(
            '/timesheets/{user_id}/{period_start}/history',
            ['controller' => 'Timesheets', 'action' => 'history'],
        )->setPatterns($sheetPatterns)->setPass(['user_id', 'period_start']);
        foreach (['submit', 'approve', 'reopen'] as $sheetAction) {
            $builder->post(
                '/timesheets/{user_id}/{period_start}/' . $sheetAction,
                ['controller' => 'Timesheets', 'action' => $sheetAction],
            )->setPatterns($sheetPatterns)->setPass(['user_id', 'period_start']);
        }
        // Rooms R1: housekeeping tasks (cleaning after a check-out) and their one setting.
        $builder->get('/housekeeping/board', ['controller' => 'Housekeeping', 'action' => 'board']);
        $builder->get('/housekeeping/assignees', ['controller' => 'Housekeeping', 'action' => 'assignees']);
        $builder->get('/housekeeping/tasks', ['controller' => 'Housekeeping', 'action' => 'index']);
        $builder->get('/housekeeping/tasks/{id}', ['controller' => 'Housekeeping', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/housekeeping/tasks/{id}/history', ['controller' => 'Housekeeping', 'action' => 'history'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $taskActions = [
            'assign' => 'assign', 'start' => 'start', 'clean' => 'clean',
            'inspect' => 'inspect', 'send-back' => 'sendBack', 'void' => 'void',
        ];
        foreach ($taskActions as $path => $action) {
            $builder->post(
                '/housekeeping/tasks/{id}/' . $path,
                ['controller' => 'Housekeeping', 'action' => $action],
            )->setPatterns(['id' => '\d+'])->setPass(['id']);
        }
        $builder->get('/housekeeping-settings', ['controller' => 'HousekeepingSettings', 'action' => 'view']);
        $builder->put('/housekeeping-settings', ['controller' => 'HousekeepingSettings', 'action' => 'edit']);
        // Inventory: stock counts (check the shelf against the system; an approval posts the variances).
        $builder->get('/stock-counts', ['controller' => 'StockCounts', 'action' => 'index']);
        $builder->post('/stock-counts', ['controller' => 'StockCounts', 'action' => 'add']);
        $builder->get('/stock-counts/{id}', ['controller' => 'StockCounts', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/stock-counts/{id}/history', ['controller' => 'StockCounts', 'action' => 'history'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/stock-counts/{id}/lines/{itemId}', ['controller' => 'StockCounts', 'action' => 'line'])
            ->setPatterns(['id' => '\d+', 'itemId' => '\d+'])->setPass(['id', 'itemId']);
        foreach (['submit', 'approve', 'reject', 'void'] as $countAction) {
            $builder->post(
                '/stock-counts/{id}/' . $countAction,
                ['controller' => 'StockCounts', 'action' => $countAction],
            )->setPatterns(['id' => '\d+'])->setPass(['id']);
        }
        $builder->get('/stock-count-settings', ['controller' => 'StockCountSettings', 'action' => 'view']);
        $builder->put('/stock-count-settings', ['controller' => 'StockCountSettings', 'action' => 'edit']);
        // Inventory: purchasing (A3). Suppliers, purchase orders (quantities only), receiving into stock.
        $builder->get('/suppliers', ['controller' => 'Suppliers', 'action' => 'index']);
        $builder->post('/suppliers', ['controller' => 'Suppliers', 'action' => 'add']);
        $builder->put('/suppliers/{id}', ['controller' => 'Suppliers', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->delete('/suppliers/{id}', ['controller' => 'Suppliers', 'action' => 'delete'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/purchase-orders', ['controller' => 'PurchaseOrders', 'action' => 'index']);
        $builder->post('/purchase-orders', ['controller' => 'PurchaseOrders', 'action' => 'add']);
        $builder->get('/purchase-orders/{id}', ['controller' => 'PurchaseOrders', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/purchase-orders/{id}', ['controller' => 'PurchaseOrders', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/purchase-orders/{id}/history', ['controller' => 'PurchaseOrders', 'action' => 'history'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        foreach (['submit', 'recall', 'approve', 'reject', 'cancel', 'close', 'copy', 'receive'] as $orderAction) {
            $builder->post(
                '/purchase-orders/{id}/' . $orderAction,
                ['controller' => 'PurchaseOrders', 'action' => $orderAction],
            )->setPatterns(['id' => '\d+'])->setPass(['id']);
        }
        $builder->get('/purchasing-settings', ['controller' => 'PurchasingSettings', 'action' => 'view']);
        $builder->put('/purchasing-settings', ['controller' => 'PurchasingSettings', 'action' => 'edit']);
        // Rooms R2: work orders (a repair or problem to fix, for a room or a common area).
        $builder->get('/work-orders/assignees', ['controller' => 'WorkOrders', 'action' => 'assignees']);
        $builder->get('/work-orders', ['controller' => 'WorkOrders', 'action' => 'index']);
        $builder->post('/work-orders', ['controller' => 'WorkOrders', 'action' => 'add']);
        $builder->get('/work-orders/{id}', ['controller' => 'WorkOrders', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->patch('/work-orders/{id}', ['controller' => 'WorkOrders', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/work-orders/{id}/history', ['controller' => 'WorkOrders', 'action' => 'history'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $orderActions = [
            'assign' => 'assign', 'start' => 'start', 'complete' => 'complete', 'void' => 'void',
            'reopen' => 'reopen', 'link-service' => 'linkService',
        ];
        foreach ($orderActions as $path => $action) {
            $builder->post(
                '/work-orders/{id}/' . $path,
                ['controller' => 'WorkOrders', 'action' => $action],
            )->setPatterns(['id' => '\d+'])->setPass(['id']);
        }
        // Reservation Types phase 4: holds and no-shows.
        $builder->get('/reservation-rules', ['controller' => 'ReservationRules', 'action' => 'view']);
        $builder->patch('/reservation-rules', ['controller' => 'ReservationRules', 'action' => 'edit']);
        $builder->get('/reservations/{id}/no-show', ['controller' => 'Reservations', 'action' => 'previewNoShow'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/reservations/{id}/no-show', ['controller' => 'Reservations', 'action' => 'markNoShow'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        // Reservation Types phase 5: close a booking holding a deposit and book anew.
        $builder->post('/reservations/{id}/rebook', ['controller' => 'Reservations', 'action' => 'rebook'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        // Reservation Types phase 1: fill in a missing online Booking ID later.
        $builder->post(
            '/reservations/{id}/booking-reference',
            ['controller' => 'Reservations', 'action' => 'addBookingReference'],
        )->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post(
            '/reservations/{id}/reverse-room-charge',
            ['controller' => 'Reservations', 'action' => 'reverseRoomCharge'],
        )->setPatterns(['id' => '\d+'])->setPass(['id']);

        // Guests module.
        $builder->get('/guests/stats', ['controller' => 'Guests', 'action' => 'stats']);
        // Guest details in the body, never the URL (G5, P6).
        $builder->post('/guests/match', ['controller' => 'Guests', 'action' => 'match']);
        $builder->post('/guests/search', ['controller' => 'Guests', 'action' => 'index']);
        $builder->get('/guests/export', ['controller' => 'Guests', 'action' => 'export']);
        // A guest's history (G3, Managers).
        $builder->get('/guests/{id}/history', ['controller' => 'Guests', 'action' => 'history'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        // Guest duplicate merge (A7): the finder and every request travel in the body (P6).
        $builder->post('/guests/duplicates', ['controller' => 'Guests', 'action' => 'duplicates']);
        $builder->post('/guests/{id}/merge', ['controller' => 'Guests', 'action' => 'merge'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/guests/{id}/merge-preview', ['controller' => 'Guests', 'action' => 'mergePreview'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/guests/{id}/unmerge', ['controller' => 'Guests', 'action' => 'unmerge'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/guests', ['controller' => 'Guests', 'action' => 'index']);
        $builder->post('/guests', ['controller' => 'Guests', 'action' => 'add']);
        $builder->get('/guests/{id}', ['controller' => 'Guests', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->patch('/guests/{id}', ['controller' => 'Guests', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/guests/{id}', ['controller' => 'Guests', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        // Food module: menu, orders, invoices.
        $builder->get('/food-menu-items', ['controller' => 'FoodMenuItems', 'action' => 'index']);
        $builder->post('/food-menu-items', ['controller' => 'FoodMenuItems', 'action' => 'add']);
        $builder->patch('/food-menu-items/{id}', ['controller' => 'FoodMenuItems', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->put('/food-menu-items/{id}', ['controller' => 'FoodMenuItems', 'action' => 'edit'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->delete('/food-menu-items/{id}', ['controller' => 'FoodMenuItems', 'action' => 'delete'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        $builder->get('/food-orders', ['controller' => 'FoodOrders', 'action' => 'index']);
        $builder->post('/food-orders', ['controller' => 'FoodOrders', 'action' => 'add']);
        $builder->get('/food-orders/{id}', ['controller' => 'FoodOrders', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/food-orders/{id}/serve', ['controller' => 'FoodOrders', 'action' => 'serve'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/food-orders/{id}/cancel', ['controller' => 'FoodOrders', 'action' => 'cancel'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/food-orders/{id}/refund', ['controller' => 'FoodOrders', 'action' => 'refund'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        $builder->get('/invoices', ['controller' => 'Invoices', 'action' => 'index']);
        $builder->get('/invoices/export', ['controller' => 'Invoices', 'action' => 'export']);
        $builder->get('/invoices/{id}', ['controller' => 'Invoices', 'action' => 'view'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/invoices/{id}/settle', ['controller' => 'Invoices', 'action' => 'settle'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/invoices/{id}/refund', ['controller' => 'Invoices', 'action' => 'refund'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/invoices/{id}/lines/{lineId}/reverse', ['controller' => 'Invoices', 'action' => 'reverseLine'])
            ->setPatterns(['id' => '\d+', 'lineId' => '\d+'])->setPass(['id', 'lineId']);
        // Void & Reissue (VR1): a settled room-charge invoice is voided and replaced, never reopened.
        $builder->post('/invoices/{id}/void-request', ['controller' => 'InvoiceVoids', 'action' => 'requestVoid'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/invoices/{id}/void-withdraw', ['controller' => 'InvoiceVoids', 'action' => 'withdraw'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->get('/invoice-voids', ['controller' => 'InvoiceVoids', 'action' => 'index']);
        $builder->get('/invoice-voids/review', ['controller' => 'InvoiceVoids', 'action' => 'review']);
        $builder->post('/invoice-voids/{id}/approve', ['controller' => 'InvoiceVoids', 'action' => 'approve'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);
        $builder->post('/invoice-voids/{id}/reject', ['controller' => 'InvoiceVoids', 'action' => 'reject'])
            ->setPatterns(['id' => '\d+'])->setPass(['id']);

        // No catch-all routes in this scope (G8): every API action is reached
        // only through a named route above, each with an access-matrix probe.
    });

    $routes->scope('/', function (RouteBuilder $builder): void {
        /*
         * Here, we are connecting '/' (base path) to a controller called 'Pages',
         * its action called 'display', and we pass a param to select the view file
         * to use (in this case, templates/Pages/home.php)...
         */
        $builder->connect('/', ['controller' => 'Pages', 'action' => 'display', 'home']);

        /*
         * ...and connect the rest of 'Pages' controller's URLs.
         */
        $builder->connect('/pages/*', 'Pages::display');

        /*
         * Connect catchall routes for all controllers.
         *
         * The `fallbacks` method is a shortcut for
         *
         * ```
         * $builder->connect('/{controller}', ['action' => 'index']);
         * $builder->connect('/{controller}/{action}/*', []);
         * ```
         *
         * It is NOT recommended to use fallback routes after your initial prototyping phase!
         * See https://book.cakephp.org/5/en/development/routing.html#fallbacks-method for more information
         */
        $builder->fallbacks();
    });

    /*
     * If you need a different set of middleware or none at all,
     * open new scope and define routes there.
     *
     * ```
     * $routes->scope('/api', function (RouteBuilder $builder): void {
     *     // No $builder->applyMiddleware() here.
     *
     *     // Parse specified extensions from URLs
     *     // $builder->setExtensions(['json', 'xml']);
     *
     *     // Connect API actions here.
     * });
     * ```
     */
};
