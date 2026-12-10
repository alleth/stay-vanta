<?php
declare(strict_types=1);

namespace App\Auth;

/**
 * Every permission the platform knows, and (Phase 1) which role holds which.
 *
 * Names are `module.resource.action`, named after the process's owning module
 * (CLAUDE.md, "Process ownership") rather than the screen it sits on today, so
 * they stay valid when screens move and when Phase 2 stores grants as rows.
 * The approved catalog, with the reasoning and the endpoint map, is
 * docs/PERMISSIONS.md; PermissionsTest keeps the two identical.
 *
 * Since Phase 2 (build step 10b) a person's grants are read from data: their
 * membership's role in `role_permissions` (App\Auth\AccessResolver). ROLE_GRANTS
 * stays as the presets' definition: the seed (MembershipImport::seedRoles())
 * and the platform flag's grants (`owner`) come from it, and a test fails if
 * the data drifts. A role that isn't in the map holds nothing (deny by
 * default). The definitions stay here, because the code is what enforces them.
 */
final class Permissions
{
    // Platform (the Platform Owner, not a property)
    public const PLATFORM_DASHBOARD_VIEW = 'platform.dashboard.view';
    public const PLATFORM_PROPERTY_MANAGE = 'platform.property.manage';
    public const PLATFORM_SUPPORT_ACCESS_START = 'platform.support_access.start';
    public const PLATFORM_ENFORCEMENT_MANAGE = 'platform.enforcement.manage';
    public const PLATFORM_ROLE_MANAGE = 'platform.role.manage';

    // Operations
    public const OPERATIONS_TODAY_VIEW = 'operations.today.view';
    public const OPERATIONS_STAFF_VIEW = 'operations.staff.view';

    // Finance
    public const FINANCE_COLLECTIONS_VIEW = 'finance.collections.view';
    public const FINANCE_COLLECTIONS_VIEW_RANGE = 'finance.collections.view_range';
    public const FINANCE_ANALYTICS_VIEW = 'finance.analytics.view';
    public const FINANCE_INVOICE_VIEW = 'finance.invoice.view';
    public const FINANCE_INVOICE_SETTLE = 'finance.invoice.settle';
    public const FINANCE_INVOICE_REVERSE = 'finance.invoice.reverse';
    public const FINANCE_INVOICE_REFUND = 'finance.invoice.refund';
    public const FINANCE_INVOICE_VOID_REQUEST = 'finance.invoice.void_request';
    public const FINANCE_INVOICE_VOID_APPROVE = 'finance.invoice.void_approve';
    public const FINANCE_INVOICE_VOID_VIEW = 'finance.invoice.void_view';
    public const FINANCE_RECEIPT_SERIES_MANAGE = 'finance.receipt_series.manage';
    public const FINANCE_COLLECTIONS_EXPORT = 'finance.collections.export';
    public const FINANCE_INVOICE_EXPORT = 'finance.invoice.export';
    public const FINANCE_DEPOSIT_RECORD = 'finance.deposit.record';
    public const FINANCE_DEPOSIT_REFUND = 'finance.deposit.refund';
    public const FINANCE_DEPOSIT_BACKDATE = 'finance.deposit.backdate';
    public const FINANCE_DEPOSIT_VOID = 'finance.deposit.void';

    // Front Desk
    public const FRONT_DESK_RESERVATION_VIEW = 'front_desk.reservation.view';
    public const FRONT_DESK_RESERVATION_MANAGE = 'front_desk.reservation.manage';
    public const FRONT_DESK_RESERVATION_BACKDATE = 'front_desk.reservation.backdate';
    public const FRONT_DESK_RESERVATION_CORRECT = 'front_desk.reservation.correct';
    public const FRONT_DESK_RESERVATION_DELETE = 'front_desk.reservation.delete';
    public const FRONT_DESK_RESERVATION_EXPORT = 'front_desk.reservation.export';

    // Guests
    public const GUESTS_GUEST_VIEW = 'guests.guest.view';
    public const GUESTS_GUEST_MANAGE = 'guests.guest.manage';
    public const GUESTS_GUEST_EXPORT = 'guests.guest.export';
    public const GUESTS_GUEST_VIEW_HISTORY = 'guests.guest.view_history';
    public const GUESTS_GUEST_MERGE = 'guests.guest.merge';
    public const GUESTS_GUEST_UNMERGE = 'guests.guest.unmerge';

    // POS
    public const POS_SALE_VIEW = 'pos.sale.view';
    public const POS_SALE_MANAGE = 'pos.sale.manage';
    public const POS_SALE_CANCEL_PAID = 'pos.sale.cancel_paid';
    public const POS_MENU_MANAGE = 'pos.menu.manage';

    // Rooms
    public const ROOMS_ROOM_VIEW = 'rooms.room.view';
    public const ROOMS_ROOM_UPDATE_STATUS = 'rooms.room.update_status';
    public const ROOMS_ROOM_REMOVE_FROM_SERVICE = 'rooms.room.remove_from_service';
    public const ROOMS_ROOM_VIEW_HISTORY = 'rooms.room.view_history';
    public const ROOMS_HOUSEKEEPING_VIEW = 'rooms.housekeeping.view';
    public const ROOMS_HOUSEKEEPING_CLEAN = 'rooms.housekeeping.clean';
    public const ROOMS_HOUSEKEEPING_ASSIGN = 'rooms.housekeeping.assign';
    public const ROOMS_HOUSEKEEPING_INSPECT = 'rooms.housekeeping.inspect';
    public const ROOMS_HOUSEKEEPING_SEND_BACK = 'rooms.housekeeping.send_back';
    public const ROOMS_HOUSEKEEPING_VOID = 'rooms.housekeeping.void';
    public const ROOMS_HOUSEKEEPING_VIEW_HISTORY = 'rooms.housekeeping.view_history';
    public const ROOMS_WORKORDER_VIEW = 'rooms.workorder.view';
    public const ROOMS_WORKORDER_REPORT = 'rooms.workorder.report';
    public const ROOMS_WORKORDER_UPDATE = 'rooms.workorder.update';
    public const ROOMS_WORKORDER_VOID = 'rooms.workorder.void';
    public const ROOMS_WORKORDER_VIEW_HISTORY = 'rooms.workorder.view_history';

    // Inventory
    public const INVENTORY_ITEM_VIEW = 'inventory.item.view';
    public const INVENTORY_ITEM_MANAGE = 'inventory.item.manage';
    public const INVENTORY_CATEGORY_MANAGE = 'inventory.category.manage';
    public const INVENTORY_STOCK_ADJUST = 'inventory.stock.adjust';
    public const INVENTORY_COUNT_VIEW = 'inventory.count.view';
    public const INVENTORY_COUNT_START = 'inventory.count.start';
    public const INVENTORY_COUNT_SUBMIT = 'inventory.count.submit';
    public const INVENTORY_COUNT_APPROVE = 'inventory.count.approve';
    public const INVENTORY_COUNT_VIEW_HISTORY = 'inventory.count.view_history';
    public const INVENTORY_COUNT_CONFIGURE = 'inventory.count.configure';
    public const INVENTORY_PURCHASING_VIEW = 'inventory.purchasing.view';
    public const INVENTORY_PURCHASING_ORDER = 'inventory.purchasing.order';
    public const INVENTORY_PURCHASING_APPROVE = 'inventory.purchasing.approve';
    public const INVENTORY_PURCHASING_RECEIVE = 'inventory.purchasing.receive';
    public const INVENTORY_PURCHASING_CANCEL = 'inventory.purchasing.cancel';
    public const INVENTORY_PURCHASING_VIEW_HISTORY = 'inventory.purchasing.view_history';
    public const INVENTORY_PURCHASING_CONFIGURE = 'inventory.purchasing.configure';
    public const INVENTORY_SUPPLIER_MANAGE = 'inventory.supplier.manage';

    // Settings
    public const SETTINGS_PROPERTY_VIEW = 'settings.property.view';
    public const SETTINGS_CONFIGURATION_VIEW = 'settings.configuration.view';
    public const SETTINGS_ROOM_MANAGE = 'settings.room.manage';
    public const SETTINGS_ROOM_RATE_MANAGE = 'settings.room_rate.manage';
    public const SETTINGS_PROMO_RATE_MANAGE = 'settings.promo_rate.manage';
    public const SETTINGS_EXTRA_CHARGE_MANAGE = 'settings.extra_charge.manage';
    public const SETTINGS_CHANGE_LOG_VIEW = 'settings.change_log.view';
    public const SETTINGS_ROLE_VIEW = 'settings.role.view';
    public const SETTINGS_DEPOSIT_RULE_MANAGE = 'settings.deposit_rule.manage';
    public const SETTINGS_RESERVATION_RULE_MANAGE = 'settings.reservation_rule.manage';
    public const SETTINGS_PAYROLL_VIEW = 'settings.payroll.view';
    public const SETTINGS_PAYROLL_EDIT = 'settings.payroll.edit';
    public const SETTINGS_HOUSEKEEPING_MANAGE = 'settings.housekeeping.manage';
    // Overtime filing (OT1, approved by Alleth with HAG-14 item 8): hours only.
    public const SETTINGS_OVERTIME_EDIT = 'settings.overtime.edit';

    // Staff
    public const STAFF_ACCOUNT_VIEW = 'staff.account.view';
    public const STAFF_ACCOUNT_MANAGE = 'staff.account.manage';
    public const STAFF_ACCESS_HISTORY_VIEW = 'staff.access_history.view';
    public const STAFF_TIME_CLOCK = 'staff.time.clock';
    public const STAFF_TIME_VIEW = 'staff.time.view';
    public const STAFF_TIME_VIEW_ALL = 'staff.time.view_all';
    public const STAFF_TIME_CORRECT = 'staff.time.correct';
    public const STAFF_TIMESHEET_APPROVE = 'staff.timesheet.approve';
    public const STAFF_OVERTIME_FILE = 'staff.overtime.file';
    public const STAFF_OVERTIME_VIEW = 'staff.overtime.view';
    public const STAFF_OVERTIME_VIEW_ALL = 'staff.overtime.view_all';
    public const STAFF_OVERTIME_APPROVE = 'staff.overtime.approve';
    public const STAFF_OVERTIME_FILE_ON_BEHALF = 'staff.overtime.file_on_behalf';
    public const STAFF_MANAGER_OVERSEE = 'staff.manager.oversee';

    /**
     * Every permission, in catalog order.
     */
    public const ALL = [
        self::PLATFORM_DASHBOARD_VIEW,
        self::PLATFORM_PROPERTY_MANAGE,
        self::PLATFORM_SUPPORT_ACCESS_START,
        self::PLATFORM_ENFORCEMENT_MANAGE,
        self::PLATFORM_ROLE_MANAGE,
        self::OPERATIONS_TODAY_VIEW,
        self::OPERATIONS_STAFF_VIEW,
        self::FINANCE_COLLECTIONS_VIEW,
        self::FINANCE_COLLECTIONS_VIEW_RANGE,
        self::FINANCE_ANALYTICS_VIEW,
        self::FINANCE_INVOICE_VIEW,
        self::FINANCE_INVOICE_SETTLE,
        self::FINANCE_INVOICE_REVERSE,
        self::FINANCE_INVOICE_REFUND,
        self::FINANCE_INVOICE_VOID_REQUEST,
        self::FINANCE_INVOICE_VOID_APPROVE,
        self::FINANCE_INVOICE_VOID_VIEW,
        self::FINANCE_RECEIPT_SERIES_MANAGE,
        self::FINANCE_COLLECTIONS_EXPORT,
        self::FINANCE_INVOICE_EXPORT,
        self::FINANCE_DEPOSIT_RECORD,
        self::FINANCE_DEPOSIT_REFUND,
        self::FINANCE_DEPOSIT_BACKDATE,
        self::FINANCE_DEPOSIT_VOID,
        self::FRONT_DESK_RESERVATION_VIEW,
        self::FRONT_DESK_RESERVATION_MANAGE,
        self::FRONT_DESK_RESERVATION_BACKDATE,
        self::FRONT_DESK_RESERVATION_CORRECT,
        self::FRONT_DESK_RESERVATION_DELETE,
        self::FRONT_DESK_RESERVATION_EXPORT,
        self::GUESTS_GUEST_VIEW,
        self::GUESTS_GUEST_MANAGE,
        self::GUESTS_GUEST_EXPORT,
        self::GUESTS_GUEST_VIEW_HISTORY,
        self::GUESTS_GUEST_MERGE,
        self::GUESTS_GUEST_UNMERGE,
        self::POS_SALE_VIEW,
        self::POS_SALE_MANAGE,
        self::POS_SALE_CANCEL_PAID,
        self::POS_MENU_MANAGE,
        self::ROOMS_ROOM_VIEW,
        self::ROOMS_ROOM_UPDATE_STATUS,
        self::ROOMS_ROOM_REMOVE_FROM_SERVICE,
        self::ROOMS_ROOM_VIEW_HISTORY,
        self::ROOMS_HOUSEKEEPING_VIEW,
        self::ROOMS_HOUSEKEEPING_CLEAN,
        self::ROOMS_HOUSEKEEPING_ASSIGN,
        self::ROOMS_HOUSEKEEPING_INSPECT,
        self::ROOMS_HOUSEKEEPING_SEND_BACK,
        self::ROOMS_HOUSEKEEPING_VOID,
        self::ROOMS_HOUSEKEEPING_VIEW_HISTORY,
        self::ROOMS_WORKORDER_VIEW,
        self::ROOMS_WORKORDER_REPORT,
        self::ROOMS_WORKORDER_UPDATE,
        self::ROOMS_WORKORDER_VOID,
        self::ROOMS_WORKORDER_VIEW_HISTORY,
        self::INVENTORY_ITEM_VIEW,
        self::INVENTORY_ITEM_MANAGE,
        self::INVENTORY_CATEGORY_MANAGE,
        self::INVENTORY_STOCK_ADJUST,
        self::INVENTORY_COUNT_VIEW,
        self::INVENTORY_COUNT_START,
        self::INVENTORY_COUNT_SUBMIT,
        self::INVENTORY_COUNT_APPROVE,
        self::INVENTORY_COUNT_VIEW_HISTORY,
        self::INVENTORY_COUNT_CONFIGURE,
        self::INVENTORY_PURCHASING_VIEW,
        self::INVENTORY_PURCHASING_ORDER,
        self::INVENTORY_PURCHASING_APPROVE,
        self::INVENTORY_PURCHASING_RECEIVE,
        self::INVENTORY_PURCHASING_CANCEL,
        self::INVENTORY_PURCHASING_VIEW_HISTORY,
        self::INVENTORY_PURCHASING_CONFIGURE,
        self::INVENTORY_SUPPLIER_MANAGE,
        self::SETTINGS_PROPERTY_VIEW,
        self::SETTINGS_CONFIGURATION_VIEW,
        self::SETTINGS_ROOM_MANAGE,
        self::SETTINGS_ROOM_RATE_MANAGE,
        self::SETTINGS_PROMO_RATE_MANAGE,
        self::SETTINGS_EXTRA_CHARGE_MANAGE,
        self::SETTINGS_CHANGE_LOG_VIEW,
        self::SETTINGS_ROLE_VIEW,
        self::SETTINGS_DEPOSIT_RULE_MANAGE,
        self::SETTINGS_RESERVATION_RULE_MANAGE,
        self::SETTINGS_PAYROLL_VIEW,
        self::SETTINGS_PAYROLL_EDIT,
        self::SETTINGS_HOUSEKEEPING_MANAGE,
        self::SETTINGS_OVERTIME_EDIT,
        self::STAFF_ACCOUNT_VIEW,
        self::STAFF_ACCOUNT_MANAGE,
        self::STAFF_ACCESS_HISTORY_VIEW,
        self::STAFF_TIME_CLOCK,
        self::STAFF_TIME_VIEW,
        self::STAFF_TIME_VIEW_ALL,
        self::STAFF_TIME_CORRECT,
        self::STAFF_TIMESHEET_APPROVE,
        self::STAFF_OVERTIME_FILE,
        self::STAFF_OVERTIME_VIEW,
        self::STAFF_OVERTIME_VIEW_ALL,
        self::STAFF_OVERTIME_APPROVE,
        self::STAFF_OVERTIME_FILE_ON_BEHALF,
        self::STAFF_MANAGER_OVERSEE,
    ];

    /**
     * Sensitive actions: using one requires a reason (authorizeElevated()).
     */
    public const ELEVATED = [
        self::PLATFORM_SUPPORT_ACCESS_START,
        self::PLATFORM_ENFORCEMENT_MANAGE,
        self::PLATFORM_ROLE_MANAGE,
        self::FINANCE_INVOICE_REVERSE,
        self::FINANCE_INVOICE_REFUND,
        self::FINANCE_INVOICE_VOID_APPROVE,
        self::FINANCE_DEPOSIT_REFUND,
        self::FINANCE_DEPOSIT_BACKDATE,
        self::FINANCE_DEPOSIT_VOID,
        self::SETTINGS_DEPOSIT_RULE_MANAGE,
        self::SETTINGS_RESERVATION_RULE_MANAGE,
        self::SETTINGS_PAYROLL_EDIT,
        self::SETTINGS_HOUSEKEEPING_MANAGE,
        self::SETTINGS_OVERTIME_EDIT,
        self::ROOMS_HOUSEKEEPING_SEND_BACK,
        self::ROOMS_HOUSEKEEPING_VOID,
        self::ROOMS_WORKORDER_VOID,
        self::INVENTORY_COUNT_CONFIGURE,
        self::INVENTORY_PURCHASING_APPROVE,
        self::INVENTORY_PURCHASING_CANCEL,
        self::INVENTORY_PURCHASING_CONFIGURE,
        self::GUESTS_GUEST_MERGE,
        self::GUESTS_GUEST_UNMERGE,
        self::STAFF_TIME_CORRECT,
        self::FRONT_DESK_RESERVATION_BACKDATE,
        self::FRONT_DESK_RESERVATION_CORRECT,
        self::FRONT_DESK_RESERVATION_DELETE,
        self::POS_SALE_CANCEL_PAID,
        self::STAFF_MANAGER_OVERSEE,
    ];

    /**
     * What every hotel staff role can do (Manager and Front Desk Staff).
     */
    private const PROPERTY_STAFF = [
        self::FINANCE_COLLECTIONS_VIEW,
        self::FINANCE_INVOICE_VIEW,
        self::FINANCE_INVOICE_SETTLE,
        self::FINANCE_DEPOSIT_RECORD,
        self::FRONT_DESK_RESERVATION_VIEW,
        self::FRONT_DESK_RESERVATION_MANAGE,
        self::GUESTS_GUEST_VIEW,
        self::GUESTS_GUEST_MANAGE,
        self::POS_SALE_VIEW,
        self::POS_SALE_MANAGE,
        self::ROOMS_ROOM_VIEW,
        self::ROOMS_ROOM_UPDATE_STATUS,
        // Rooms (R1, R2): what Front Desk Staff holds of the housekeeping and
        // work-order permissions; the Manager holds these and the rest below.
        self::ROOMS_HOUSEKEEPING_VIEW,
        self::ROOMS_HOUSEKEEPING_CLEAN,
        self::ROOMS_WORKORDER_VIEW,
        self::ROOMS_WORKORDER_REPORT,
        self::INVENTORY_ITEM_VIEW,
        self::SETTINGS_PROPERTY_VIEW,
        self::SETTINGS_CONFIGURATION_VIEW,
        self::STAFF_TIME_CLOCK,
        self::STAFF_TIME_VIEW,
        // Overtime (OT4): everyone who clocks files and sees their own requests.
        self::STAFF_OVERTIME_FILE,
        self::STAFF_OVERTIME_VIEW,
    ];

    /**
     * Configuration and control a Manager holds over their property.
     */
    private const PROPERTY_CONTROL = [
        self::FINANCE_COLLECTIONS_VIEW_RANGE,
        self::FINANCE_RECEIPT_SERIES_MANAGE,
        self::POS_SALE_CANCEL_PAID,
        self::POS_MENU_MANAGE,
        self::INVENTORY_ITEM_MANAGE,
        self::INVENTORY_CATEGORY_MANAGE,
        self::INVENTORY_STOCK_ADJUST,
        self::SETTINGS_ROOM_MANAGE,
        self::SETTINGS_ROOM_RATE_MANAGE,
        self::SETTINGS_PROMO_RATE_MANAGE,
        self::SETTINGS_EXTRA_CHARGE_MANAGE,
        self::STAFF_ACCOUNT_VIEW,
        self::STAFF_ACCOUNT_MANAGE,
    ];

    /**
     * What every property role holds (catalog: "every property role").
     */
    private const EVERY_ROLE = [
        self::SETTINGS_PROPERTY_VIEW,
        self::STAFF_TIME_CLOCK,
        self::STAFF_TIME_VIEW,
        self::STAFF_OVERTIME_FILE,
        self::STAFF_OVERTIME_VIEW,
    ];

    /**
     * The Manager's permissions. A constant of its own so the Property Owner is
     * derived from it (never a second copy that could drift).
     */
    private const MANAGER = [
        ...self::PROPERTY_STAFF,
        ...self::PROPERTY_CONTROL,
        self::OPERATIONS_TODAY_VIEW,
        self::OPERATIONS_STAFF_VIEW,
        self::FINANCE_ANALYTICS_VIEW,
        self::SETTINGS_CHANGE_LOG_VIEW,
        self::SETTINGS_ROLE_VIEW,
        self::STAFF_ACCESS_HISTORY_VIEW,
        self::FINANCE_INVOICE_REVERSE,
        self::FINANCE_INVOICE_REFUND,
        self::FINANCE_INVOICE_VOID_REQUEST,
        self::FINANCE_INVOICE_VOID_APPROVE,
        self::FINANCE_INVOICE_VOID_VIEW,
        self::FINANCE_DEPOSIT_REFUND,
        self::FINANCE_DEPOSIT_BACKDATE,
        self::FINANCE_DEPOSIT_VOID,
        self::SETTINGS_DEPOSIT_RULE_MANAGE,
        self::SETTINGS_RESERVATION_RULE_MANAGE,
        // Time keeping T1 (approved 2026-12-09): the Manager sees everyone's
        // hours, corrects them (never their own), approves timesheets and
        // sets the pay period and breaks.
        self::STAFF_TIME_VIEW_ALL,
        self::STAFF_TIME_CORRECT,
        self::STAFF_TIMESHEET_APPROVE,
        // Overtime (OT4): the Manager sees everyone's requests, decides them and files for someone who
        // forgot. `settings.overtime.edit` (the approval switch) is not here: the Property Owner holds it.
        self::STAFF_OVERTIME_VIEW_ALL,
        self::STAFF_OVERTIME_APPROVE,
        self::STAFF_OVERTIME_FILE_ON_BEHALF,
        self::SETTINGS_PAYROLL_VIEW,
        self::SETTINGS_PAYROLL_EDIT,
        self::FRONT_DESK_RESERVATION_BACKDATE,
        self::FRONT_DESK_RESERVATION_CORRECT,
        self::FRONT_DESK_RESERVATION_DELETE,
        // Data exports (step 10c, X1): Managers only.
        self::FRONT_DESK_RESERVATION_EXPORT,
        self::GUESTS_GUEST_EXPORT,
        self::FINANCE_INVOICE_EXPORT,
        self::FINANCE_COLLECTIONS_EXPORT,
        // Who changed a guest, and why (G3, GU1): Managers only.
        self::GUESTS_GUEST_VIEW_HISTORY,
        // Room service (G4): out of service and back, and who changed it (R1).
        self::ROOMS_ROOM_REMOVE_FROM_SERVICE,
        self::ROOMS_ROOM_VIEW_HISTORY,
        // Rooms (R1, R2): the rest of housekeeping and work orders.
        self::ROOMS_HOUSEKEEPING_ASSIGN,
        self::ROOMS_HOUSEKEEPING_INSPECT,
        self::ROOMS_HOUSEKEEPING_SEND_BACK,
        self::ROOMS_HOUSEKEEPING_VOID,
        self::ROOMS_HOUSEKEEPING_VIEW_HISTORY,
        self::SETTINGS_HOUSEKEEPING_MANAGE,
        self::ROOMS_WORKORDER_UPDATE,
        self::ROOMS_WORKORDER_VOID,
        self::ROOMS_WORKORDER_VIEW_HISTORY,
        // Stock counts (Inventory, approved 2026-12-10): the Manager approves, never
        // their own count unless the small-hotel switch is on (4a).
        self::INVENTORY_COUNT_VIEW,
        self::INVENTORY_COUNT_START,
        self::INVENTORY_COUNT_SUBMIT,
        self::INVENTORY_COUNT_APPROVE,
        self::INVENTORY_COUNT_VIEW_HISTORY,
        self::INVENTORY_COUNT_CONFIGURE,
        // Purchasing (Inventory A3, approved 2026-12-10, HAG-14 item 7b): the Manager
        // approves, never an order they prepared; quantities only. The switch that
        // lets a preparer approve (P15) is the Property Owner's alone.
        self::INVENTORY_PURCHASING_VIEW,
        self::INVENTORY_PURCHASING_ORDER,
        self::INVENTORY_PURCHASING_APPROVE,
        self::INVENTORY_PURCHASING_RECEIVE,
        self::INVENTORY_PURCHASING_CANCEL,
        self::INVENTORY_PURCHASING_VIEW_HISTORY,
        self::INVENTORY_SUPPLIER_MANAGE,
        self::GUESTS_GUEST_MERGE,
        self::GUESTS_GUEST_UNMERGE,
    ];

    /**
     * Stored role value => what it holds (the presets, seeded into
     * role_permissions). Changing a grant is a behavior change: it goes
     * through docs/PERMISSIONS.md first, and ships as a migration.
     */
    public const ROLE_GRANTS = [
        // Platform Owner (the platform flag, step 10b): the platform, the
        // properties' records and their Managers, and support access. Hotel
        // data only through a read-only support session (supportGrants()).
        'owner' => [
            self::PLATFORM_DASHBOARD_VIEW,
            self::PLATFORM_PROPERTY_MANAGE,
            self::PLATFORM_SUPPORT_ACCESS_START,
            self::PLATFORM_ENFORCEMENT_MANAGE,
            self::PLATFORM_ROLE_MANAGE,
            self::SETTINGS_PROPERTY_VIEW,
            self::STAFF_ACCOUNT_VIEW,
            self::STAFF_ACCOUNT_MANAGE,
        ],
        // Manager
        'admin' => self::MANAGER,
        // Front Desk Staff
        'receptionist' => [
            ...self::PROPERTY_STAFF,
            self::OPERATIONS_TODAY_VIEW,
        ],
        // Property Owner (starter roles): everything the Manager holds plus the
        // tier marker, derived so it can never fall behind the Manager. A strict
        // superset is what puts it above the Manager in StaffHierarchy.
        'property_owner' => [
            ...self::MANAGER,
            self::STAFF_MANAGER_OVERSEE,
            // P15 (A3): only the Property Owner may let a preparer approve their own order.
            self::INVENTORY_PURCHASING_CONFIGURE,
            // Overtime (OT4): only the Property Owner may switch overtime approval off.
            self::SETTINGS_OVERTIME_EDIT,
        ],
        'housekeeping' => [
            self::ROOMS_ROOM_VIEW,
            self::ROOMS_HOUSEKEEPING_VIEW,
            self::ROOMS_HOUSEKEEPING_CLEAN,
            self::ROOMS_WORKORDER_VIEW,
            self::ROOMS_WORKORDER_REPORT,
            ...self::EVERY_ROLE,
        ],
        'maintenance' => [
            self::ROOMS_ROOM_VIEW,
            self::ROOMS_ROOM_UPDATE_STATUS,
            self::ROOMS_HOUSEKEEPING_VIEW,
            self::ROOMS_WORKORDER_VIEW,
            self::ROOMS_WORKORDER_REPORT,
            self::ROOMS_WORKORDER_UPDATE,
            ...self::EVERY_ROLE,
        ],
        'cashier' => [
            self::POS_SALE_VIEW,
            self::POS_SALE_MANAGE,
            self::GUESTS_GUEST_VIEW,
            self::GUESTS_GUEST_MANAGE,
            self::FRONT_DESK_RESERVATION_VIEW,
            self::FINANCE_COLLECTIONS_VIEW,
            ...self::EVERY_ROLE,
        ],
        'storekeeper' => [
            self::INVENTORY_ITEM_VIEW,
            self::INVENTORY_ITEM_MANAGE,
            self::INVENTORY_CATEGORY_MANAGE,
            self::INVENTORY_STOCK_ADJUST,
            self::INVENTORY_COUNT_VIEW,
            self::INVENTORY_COUNT_START,
            self::INVENTORY_COUNT_SUBMIT,
            self::INVENTORY_PURCHASING_VIEW,
            self::INVENTORY_PURCHASING_ORDER,
            self::INVENTORY_PURCHASING_RECEIVE,
            ...self::EVERY_ROLE,
        ],
        'accountant' => [
            self::FINANCE_COLLECTIONS_VIEW,
            self::FINANCE_COLLECTIONS_VIEW_RANGE,
            self::FINANCE_ANALYTICS_VIEW,
            self::FINANCE_INVOICE_VIEW,
            self::FINANCE_INVOICE_SETTLE,
            self::FINANCE_INVOICE_REVERSE,
            self::FINANCE_INVOICE_REFUND,
            self::FINANCE_INVOICE_VOID_REQUEST,
            self::FINANCE_INVOICE_VOID_VIEW,
            self::FINANCE_INVOICE_EXPORT,
            self::FINANCE_COLLECTIONS_EXPORT,
            self::FINANCE_RECEIPT_SERIES_MANAGE,
            self::FINANCE_DEPOSIT_RECORD,
            self::FINANCE_DEPOSIT_REFUND,
            self::FINANCE_DEPOSIT_BACKDATE,
            self::FINANCE_DEPOSIT_VOID,
            self::FRONT_DESK_RESERVATION_VIEW,
            self::POS_SALE_VIEW,
            ...self::EVERY_ROLE,
        ],
    ];

    /**
     * What a property in its read-only period keeps besides every view
     * permission (A7, B1 and B2, approved 2026-10-06): exporting its data
     * (10c), settling invoices and recording refunds, so guests already in
     * house are billed and paid back
     * (controlled wind-down), and account security (deactivate, reactivate,
     * reset a password), because security always takes precedence over
     * subscription enforcement. Creating accounts stays refused
     * (UsersController::add()).
     */
    public const READ_ONLY_KEEPS = [
        self::FINANCE_INVOICE_SETTLE,
        self::FINANCE_INVOICE_REFUND,
        // Paying a guest back stays possible; taking a new deposit doesn't.
        self::FINANCE_DEPOSIT_REFUND,
        self::POS_SALE_CANCEL_PAID,
        self::STAFF_ACCOUNT_MANAGE,
        // A lapsed hotel can still take its data (A7, step 10c).
        self::FRONT_DESK_RESERVATION_EXPORT,
        self::GUESTS_GUEST_EXPORT,
        self::FINANCE_INVOICE_EXPORT,
        self::FINANCE_COLLECTIONS_EXPORT,
    ];

    /**
     * Permissions a read-only property may still use for named wind-down
     * actions only, never in general (AppController::authorizeWindDown()):
     * checking a guest out and posting the room charge of a stay that has
     * started. New bookings, check-ins and edits stay refused. Time keeping
     * (T1, K7): clocking out and ending a break, and a Manager closing a
     * forgotten open entry (`clocked_out_at` only); nothing else about time.
     */
    public const WIND_DOWN = [
        self::FRONT_DESK_RESERVATION_MANAGE,
        self::STAFF_TIME_CLOCK,
        self::STAFF_TIME_CORRECT,
    ];

    /**
     * Whether a permission only reads (its action is `view`, `view_*` or `*_view`, as `void_view`).
     * Read-only access (a support session; a lapsed subscription, step 10b)
     * keeps these and loses every other.
     */
    public static function isView(string $permission): bool
    {
        $action = substr($permission, (int)strrpos($permission, '.') + 1);

        return $action === 'view' || str_starts_with($action, 'view_') || str_ends_with($action, '_view');
    }

    /**
     * What the Platform Owner holds during a support session (A6, B8): every
     * view permission of the Manager preset, and support access itself (to
     * end the session). Nothing that changes data.
     *
     * @return list<string>
     */
    public static function supportGrants(): array
    {
        $view = array_values(array_filter(self::ROLE_GRANTS['admin'], [self::class, 'isView']));

        return [...$view, self::PLATFORM_SUPPORT_ACCESS_START];
    }

    /**
     * What a stored role value holds. Unknown or missing roles hold nothing.
     */
    public static function forRole(?string $role): PermissionSet
    {
        return new PermissionSet(self::ROLE_GRANTS[$role ?? ''] ?? []);
    }
}
