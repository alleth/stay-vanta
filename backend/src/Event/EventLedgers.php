<?php
declare(strict_types=1);

namespace App\Event;

/**
 * Every table that records events through EventLedgerBehavior, by table
 * alias, with the subject type it writes to activity_index. docs/EVENTS.md
 * documents each one; EventsCatalogTest keeps the two in step.
 */
final class EventLedgers
{
    public const TABLES = [
        'FoodOrderEvents' => 'food_order',
        'StockMovements' => 'inventory_item',
        'InvoiceEvents' => 'invoice',
        'ReservationEvents' => 'reservation',
        // One ledger for every configuration table; each index row names its entity type.
        'ConfigChanges' => 'configuration',
        // Accounts and sign-ins (step 10); the subject is the person whose access it is.
        'AccessEvents' => 'user',
        // Guest records (final review G3).
        'GuestEvents' => 'guest',
        // Room service availability (final review G4).
        'RoomEvents' => 'room',
        // Platform-wide settings: the subscription-enforcement phase (final review G6).
        'PlatformSettingEvents' => 'platform_setting',
        // Role definitions: presets and their permissions (final review G7).
        'RoleEvents' => 'role',
        // Deposits taken against reservations (Reservation Types phase 2).
        'DepositEvents' => 'deposit',
        // Time keeping: clock-ins, breaks and clock-outs (T1, slice 2).
        'TimeEntryEvents' => 'time_entry',
        // Timesheets: submit, approve, reopen (T1, slice 3).
        'TimesheetEvents' => 'timesheet',
        // Rooms: cleaning tasks (R1).
        'HousekeepingEvents' => 'housekeeping_task',
        // Rooms: work orders (R2).
        'WorkOrderEvents' => 'work_order',
        // Inventory: stock counts (checking the shelf against the system).
        'StockCountEvents' => 'stock_count',
        // Inventory: purchase orders (A3; quantities only).
        'PurchaseOrderEvents' => 'purchase_order',
        // Staff: overtime requests (OT1; hours only).
        'OvertimeEvents' => 'overtime_request',
    ];
}
