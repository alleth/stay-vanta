<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Auth\StaffHierarchy;
use App\Model\BusinessTime;
use App\Model\Entity\Reservation;
use App\Model\Finance\Collections;
use App\Model\Finance\VoidReview;
use App\Model\Table\DepositEventsTable;
use App\Model\Table\HousekeepingEventsTable;
use App\Model\Table\HousekeepingTasksTable;
use App\Model\Table\InvoiceEventsTable;
use App\Model\Table\PurchaseOrderEventsTable;
use App\Model\Table\PurchaseOrdersTable;
use App\Model\Table\ReservationEventsTable;
use App\Model\Table\ReservationsTable;
use App\Model\Table\StockCountEventsTable;
use App\Model\Table\TimeEntriesTable;
use App\Model\Table\TimeEntryEventsTable;
use App\Model\Table\OvertimeEventsTable;
use App\Model\Table\TimesheetEventsTable;
use App\Model\Table\WorkOrderEventsTable;
use Cake\Http\Exception\BadRequestException;
use Cake\I18n\DateTime;

/**
 * Operations: what is happening at the property right now (display only).
 *
 * GET /api/operations/today and /api/operations/activity. The old
 * /api/reports/operations and /api/reports/activity routes point here too
 * until they're removed (build step 3 compatibility window).
 */
class OperationsController extends AppController
{
    /** How many rows each dashboard list shows; the module behind it has the rest. */
    private const LIST_LIMIT = 8;

    /**
     * Invoice events shown in the activity feed as their own lines (step 6).
     * `opened` and `line_added` stay out: every sale and stay posts them, and
     * the sale lines already show.
     */
    private const FEED_INVOICE_EVENTS = [
        InvoiceEventsTable::SETTLED,
        InvoiceEventsTable::SETTLED_ON_CREATION,
        InvoiceEventsTable::LINE_REVERSED,
        InvoiceEventsTable::LINE_REVERSED_ON_CANCEL,
        InvoiceEventsTable::REFUND_RECORDED,
        InvoiceEventsTable::REFUNDED,
        InvoiceEventsTable::REFUNDED_ON_CANCEL,
        // Void & Reissue (V8): a request and a void show in the feed; the rest stays in the invoice's history.
        InvoiceEventsTable::VOID_REQUESTED,
        InvoiceEventsTable::VOIDED,
    ];

    /**
     * Reservation events shown in the activity feed (build step 8): the
     * lifecycle and discount changes. A plain `edited` stays in the
     * reservation's own history (R5).
     */
    private const FEED_RESERVATION_EVENTS = [
        ReservationEventsTable::BOOKED,
        ReservationEventsTable::WALKED_IN,
        ReservationEventsTable::BACKDATED,
        ReservationEventsTable::CORRECTED,
        ReservationEventsTable::DISCOUNT_CHANGED,
        ReservationEventsTable::CHECKED_IN,
        ReservationEventsTable::CHECKED_OUT,
        ReservationEventsTable::CANCELLED,
        ReservationEventsTable::CANCELLED_AFTER_PAYMENT,
        ReservationEventsTable::MARKED_NO_SHOW,
        ReservationEventsTable::REBOOKED,
        ReservationEventsTable::DELETED,
    ];

    /**
     * Deposit events shown in the activity feed: money taken, given back or
     * kept. Applying one shows through the invoice's own lines.
     */
    private const FEED_DEPOSIT_EVENTS = [
        DepositEventsTable::RECEIVED,
        DepositEventsTable::REFUNDED_ON_CANCEL,
        DepositEventsTable::RETAINED,
        DepositEventsTable::REFUNDED,
        DepositEventsTable::VOIDED,
    ];

    /** The trailing window for the sales trend, top sellers and most-used stock. */
    private const TREND_DAYS = 7;

    /**
     * What a room needs today, for the Hotel Status map; when a room has
     * several (a guest leaving, the next arriving), the higher rank wins.
     */
    private const ROOM_FLAG_RANK = [
        'arriving' => 1,
        'departing' => 2,
        'late_arrival' => 3,
        'overdue_checkout' => 4,
    ];

    /**
     * GET /api/operations/today  (Manager + Front Desk Staff, own property; old path /api/reports/operations)
     *
     * The operational Dashboard in one call: room status, today's arrivals and
     * departures, POS (food & orders) activity, stock alerts, and the counts
     * behind the computed "Needs attention" panel. `staff` and `activity` are
     * admin-only (null for a receptionist — Staff is an admin module).
     *
     * Everything is aggregated in PHP from plain row fetches, one query per
     * bucket — never `GROUP BY` (ONLY_FULL_GROUP_BY on prod MySQL 8, see
     * CLAUDE.md). A property's daily volume is small enough for that.
     */
    public function today(): void
    {
        $this->authorize(Permissions::OPERATIONS_TODAY_VIEW, 'Only Managers and Front Desk Staff can view Operations.');
        $propertyId = (int)$this->effectivePropertyId();
        $seesStaff = $this->can(Permissions::OPERATIONS_STAFF_VIEW);
        $seesTime = $this->can(Permissions::STAFF_TIME_VIEW_ALL);
        $today = BusinessTime::todayString();
        $dayStart = BusinessTime::startOf($today);
        $dayEnd = BusinessTime::endOf($today);
        $trendFrom = BusinessTime::startOf(
            BusinessTime::today()->subDays(self::TREND_DAYS - 1)->format('Y-m-d'),
        );

        [$rooms, $guests, $reservationAttention] = $this->roomsAndGuests($propertyId, $today, $dayStart, $dayEnd);
        [$pos, $todaysOrders] = $this->posSummary($propertyId, $dayStart, $dayEnd, $trendFrom);
        $inventory = $this->inventorySummary($propertyId, $trendFrom);

        // The one money figure Operations keeps: today's cash movement, from
        // the shared definition (Collections). Everything else about money
        // lives in Finance.
        $today = (new Collections($propertyId))->figures($dayStart, $dayEnd);

        $this->set('operations', [
            'date' => $today,
            'rooms' => $rooms,
            'guests' => $guests,
            'pos' => $pos,
            'revenue_today' => [
                // Cash in, by part; then cash out and Net Collected (step 7c).
                'collected' => $today['collected']['total'],
                'invoices' => $today['collected']['invoices']['total'],
                'pos' => $today['collected']['pos']['total'],
                'deposits' => $today['collected']['deposits']['total'],
                'refunded' => $today['refunded']['total'],
                'net' => $today['net'],
            ],
            'inventory' => $inventory,
            'staff' => $seesStaff ? $this->staffSummary($propertyId, $dayStart, $dayEnd) : null,
            'activity' => $seesStaff ? $this->recentActivity($propertyId) : null,
            // Time keeping (T1): who is on shift now; display only, for those who may see everyone's time.
            'on_shift' => $seesTime ? $this->onShift($propertyId) : null,
            // Operational only — unpaid stays and open invoices are the
            // Revenue page's "To collect".
            'attention' => $reservationAttention + [
                'open_food_orders' => count(array_filter(
                    $todaysOrders,
                    fn($o) => $o->status === 'open',
                )),
                'out_of_stock' => $inventory['out_of_stock_count'],
                'low_stock' => $inventory['low_stock_count'],
                'maintenance_rooms' => $rooms['maintenance'],
                'out_of_service_rooms' => $rooms['out_of_service'],
                // Rooms (R3): display only. Null without the view permission, so a
                // role that can't open the Housekeeping or Work Orders screens sees no card.
                'rooms_to_clean' => $this->can(Permissions::ROOMS_HOUSEKEEPING_VIEW)
                    ? $this->fetchTable('HousekeepingTasks')->find()
                        ->where(['property_id' => $propertyId, 'status IN' => [
                            HousekeepingTasksTable::DIRTY, HousekeepingTasksTable::IN_PROGRESS,
                        ]])->count()
                    : null,
                'rooms_to_inspect' => $this->can(Permissions::ROOMS_HOUSEKEEPING_VIEW)
                    ? $this->fetchTable('HousekeepingTasks')->find()
                        ->where([
                            'property_id' => $propertyId,
                            'status' => HousekeepingTasksTable::CLEANED,
                            'inspection_waived' => false,
                        ])->count()
                    : null,
                'open_work_orders' => $this->can(Permissions::ROOMS_WORKORDER_VIEW)
                    ? $this->fetchTable('WorkOrders')->attention($propertyId)['open']
                    : null,
                'urgent_work_orders' => $this->can(Permissions::ROOMS_WORKORDER_VIEW)
                    ? $this->fetchTable('WorkOrders')->attention($propertyId)['urgent']
                    : null,
                // Stock counts (Inventory): display only, for whoever may approve one.
                'counts_to_approve' => $this->can(Permissions::INVENTORY_COUNT_APPROVE)
                    ? $this->fetchTable('StockCounts')->attention($propertyId)['to_approve']
                    : null,
                'open_count_since' => $this->can(Permissions::INVENTORY_COUNT_APPROVE)
                    ? TimeEntriesTable::iso($this->fetchTable('StockCounts')->attention($propertyId)['open_since'])
                    : null,
                // Purchasing (A3): display only. Orders waiting for an approver, and approved
                // orders not yet fully received with the earliest expected date.
                'orders_to_approve' => $this->can(Permissions::INVENTORY_PURCHASING_APPROVE)
                    ? $this->fetchTable('PurchaseOrders')->attention($propertyId)['to_approve']
                    : null,
                'orders_awaiting_delivery' => $this->can(Permissions::INVENTORY_PURCHASING_VIEW)
                    ? $this->ordersAwaitingDelivery($propertyId)
                    : null,
                // Void & Reissue (VR3): counts only. Requests waiting for a decision, replacements still open,
                // and cases to look at (the Needs-review list); each null without its permission.
                'voids_to_approve' => $this->can(Permissions::FINANCE_INVOICE_VOID_APPROVE)
                    ? $this->fetchTable('InvoiceVoidRequests')->find()
                        ->where(['property_id' => $propertyId, 'status' => 'pending'])->count()
                    : null,
                'voids_to_review' => $this->can(Permissions::FINANCE_INVOICE_VOID_APPROVE)
                    ? VoidReview::count($propertyId)
                    : null,
                'open_replacements' => $this->can(Permissions::FINANCE_INVOICE_VOID_VIEW)
                    ? $this->fetchTable('Invoices')->find()
                        ->where(['property_id' => $propertyId, 'status' => 'open', 'replaces_invoice_id IS NOT' => null])
                        ->count()
                    : null,
                'open_past_clockouts' => $seesTime ? $this->openPastClockouts($propertyId) : null,
                // Overtime filing (OT3): requests waiting for a decision and the age in hotel days of
                // the oldest; null without the right to decide them. Hours only.
                'overtime_waiting' => $this->can(Permissions::STAFF_OVERTIME_APPROVE)
                    ? $this->overtimeWaiting($propertyId)
                    : null,
                'timesheets_to_approve' => $this->can(Permissions::STAFF_TIMESHEET_APPROVE)
                    ? $this->fetchTable('Timesheets')->find()
                        ->where(['property_id' => $propertyId, 'status' => 'submitted'])->count()
                    : null,
            ],
        ]);
        $this->viewBuilder()->setOption('serialize', ['operations']);
    }

    /**
     * Who is on shift now (Time keeping T1): people with an open entry at this
     * property, oldest first, and whether each is on a break. Display only.
     *
     * @return array{count: int, people: list<array<string, mixed>>}
     */
    private function onShift(int $propertyId): array
    {
        $entries = $this->fetchTable('TimeEntries')->find()
            ->contain(['Breaks'])
            ->where(['TimeEntries.property_id' => $propertyId, 'TimeEntries.status' => TimeEntriesTable::OPEN])
            ->orderBy(['TimeEntries.clocked_in_at' => 'ASC', 'TimeEntries.id' => 'ASC'])
            ->all()->toList();
        $ids = array_values(array_unique(array_map(fn($e) => (int)$e->user_id, $entries)));
        $names = $ids === [] ? [] : $this->fetchTable('Users')->find()->select(['id', 'name'])
            ->where(['id IN' => $ids])->all()->combine('id', 'name')->toArray();

        $people = [];
        foreach ($entries as $entry) {
            $onBreak = false;
            foreach ((array)$entry->breaks as $break) {
                if ($break->ended_at === null && $break->voided_at === null) {
                    $onBreak = true;
                }
            }
            $people[] = [
                'user_id' => (int)$entry->user_id,
                'name' => $names[$entry->user_id] ?? null,
                'since' => TimeEntriesTable::iso($entry->clocked_in_at),
                'on_break' => $onBreak,
            ];
        }

        return ['count' => count($people), 'people' => $people];
    }

    /**
     * Entries still open after 16 hours (K5), for the Needs attention panel.
     */
    private function openPastClockouts(int $propertyId): int
    {
        return $this->fetchTable('TimeEntries')->find()
            ->where([
                'TimeEntries.property_id' => $propertyId,
                'TimeEntries.status' => TimeEntriesTable::OPEN,
                'TimeEntries.clocked_in_at <=' => DateTime::now()
                    ->subMinutes(TimeEntriesTable::OPEN_PAST_DAY_MINUTES)->format('Y-m-d H:i:s'),
            ])->count();
    }

    /**
     * Room status counts + today's guest movements.
     *
     * "Reserved" isn't a room status: it's an available room held by a
     * `booked` reservation whose stay covers today (arriving, or a late
     * arrival not yet checked in). `available` excludes those.
     *
     * @return array{0: array, 1: array, 2: array}
     */
    private function roomsAndGuests(int $propertyId, string $today, string $dayStart, string $dayEnd): array
    {
        $roomRows = $this->fetchTable('Rooms')->find()
            ->select(['id', 'room_number', 'room_type', 'status', 'service_status'])
            ->where(['property_id' => $propertyId])
            ->disableHydration()
            ->all();

        $reservations = $this->fetchTable('Reservations');
        $fields = ['Reservations.id', 'Reservations.room_id', 'Reservations.check_in', 'Reservations.check_out',
            'Reservations.status', 'Reservations.source', 'Reservations.total_guests',
            'Reservations.checked_in_at', 'Reservations.checked_out_at',
            'Rooms.id', 'Rooms.room_number', 'Guests.id', 'Guests.full_name'];

        // Everything that holds a room today: in-house stays, and bookings due
        // in by today (future bookings aren't today's business).
        $holding = $reservations->find()
            ->select($fields)
            ->contain(['Rooms', 'Guests'])
            ->where(['Reservations.property_id' => $propertyId])
            ->where(['OR' => [
                ['Reservations.status' => 'checked_in'],
                ['Reservations.status' => 'booked', 'Reservations.check_in <=' => $today],
            ]])
            ->orderBy(['Reservations.check_in' => 'ASC', 'Reservations.id' => 'ASC'])
            ->all()
            ->toList();

        $departedToday = $reservations->find()
            ->select($fields)
            ->contain(['Rooms', 'Guests'])
            ->where([
                'Reservations.property_id' => $propertyId,
                'Reservations.status' => 'checked_out',
                'Reservations.checked_out_at >=' => $dayStart,
                'Reservations.checked_out_at <' => $dayEnd,
            ])
            ->orderBy(['Reservations.checked_out_at' => 'DESC'])
            ->all()
            ->toList();

        $dateOf = fn($d): ?string => $d?->format('Y-m-d');
        $inToday = fn($moment): bool => $moment !== null
            && BusinessTime::stored($moment) >= $dayStart && BusinessTime::stored($moment) < $dayEnd;

        $reservedRoomIds = [];
        // room id → what needs doing there today, most urgent kept.
        $roomFlags = [];
        $flag = function (?int $roomId, string $what) use (&$roomFlags): void {
            $current = $roomFlags[(int)$roomId] ?? null;
            if (
                $roomId !== null
                && ($current === null || self::ROOM_FLAG_RANK[$what] > self::ROOM_FLAG_RANK[$current])
            ) {
                $roomFlags[$roomId] = $what;
            }
        };
        $arrivals = [];
        $departures = [];
        $inHouse = [];
        $lateArrivals = 0;
        $overdueDepartures = 0;
        foreach ($holding as $r) {
            $checkIn = $dateOf($r->check_in);
            $checkOut = $dateOf($r->check_out);
            if ($r->status === 'booked') {
                if ($checkOut === null || $checkOut > $today) {
                    $reservedRoomIds[(int)$r->room_id] = true;
                }
                $late = $checkIn < $today;
                $lateArrivals += $late ? 1 : 0;
                $arrivals[] = $this->guestRow($r, $late ? 'late' : 'due');
                $flag($r->room_id, $late ? 'late_arrival' : 'arriving');
                continue;
            }
            // checked_in
            $inHouse[] = $this->guestRow($r, 'in_house');
            if ($inToday($r->checked_in_at)) {
                $arrivals[] = $this->guestRow($r, 'arrived');
            }
            if ($checkOut !== null && $checkOut <= $today) {
                $overdue = $checkOut < $today;
                $overdueDepartures += $overdue ? 1 : 0;
                $departures[] = $this->guestRow($r, $overdue ? 'overdue' : 'due');
                $flag($r->room_id, $overdue ? 'overdue_checkout' : 'departing');
            }
        }
        foreach ($departedToday as $r) {
            $departures[] = $this->guestRow($r, 'departed');
        }

        $count = [
            'total' => 0, 'occupied' => 0, 'maintenance' => 0, 'out_of_service' => 0, 'reserved' => 0,
            'available' => 0,
        ];
        $map = [];
        foreach ($roomRows as $room) {
            // Occupied comes from check-in; maintenance and out of service
            // from the room's service status (G4). Neither can be sold.
            $service = $room['service_status'] ?? 'in_service';
            if ($room['status'] === 'occupied') {
                $status = 'occupied';
            } elseif ($service === 'out_of_service') {
                $status = 'out_of_service';
            } elseif ($service === 'maintenance') {
                $status = 'maintenance';
            } elseif (isset($reservedRoomIds[(int)$room['id']])) {
                $status = 'reserved';
            } else {
                $status = 'available';
            }
            $count['total']++;
            $count[$status]++;
            $map[] = [
                'id' => (int)$room['id'],
                'number' => (string)$room['room_number'],
                'type' => $room['room_type'],
                'status' => $status,
                'flag' => $roomFlags[(int)$room['id']] ?? null,
            ];
        }
        usort($map, fn($a, $b) => strnatcasecmp($a['number'], $b['number']));
        $count['map'] = $map;
        // Same definition as Front Desk's Rooms card: occupied over all rooms.
        $count['occupancy_rate'] = $count['total'] > 0
            ? round($count['occupied'] / $count['total'] * 100, 1)
            : 0.0;

        $pending = fn(array $rows, array $states) => count(array_filter(
            $rows,
            fn($row) => in_array($row['state'], $states, true),
        ));

        $newBookings = $this->fetchTable('Reservations')->find()->where([
            'property_id' => $propertyId,
            'source !=' => 'walk_in',
            // A Rebook replacement is the same booking again, not a new one.
            'rebooked_from_id IS' => null,
            'created >=' => $dayStart,
            'created <' => $dayEnd,
        ])->count();

        $guests = [
            'arrivals' => [
                'total' => count($arrivals),
                'done' => $pending($arrivals, ['arrived']),
                'rows' => array_slice($arrivals, 0, self::LIST_LIMIT),
            ],
            'departures' => [
                'total' => count($departures),
                'done' => $pending($departures, ['departed']),
                'rows' => array_slice($departures, 0, self::LIST_LIMIT),
            ],
            'in_house' => [
                'total' => count($inHouse),
                'guests' => array_sum(array_map(fn($r) => $r['guests'], $inHouse)),
                'rows' => array_slice($inHouse, 0, self::LIST_LIMIT),
            ],
        ];

        $attention = [
            'arrivals_pending' => $pending($arrivals, ['due', 'late']),
            'late_arrivals' => $lateArrivals,
            'departures_pending' => $pending($departures, ['due', 'overdue']),
            'overdue_departures' => $overdueDepartures,
            'new_bookings' => $newBookings,
            // Whatever the arrival date: Front Desk's `?hold=expired` lists them.
            'holds_expired' => $this->fetchTable('Reservations')->find()
                ->where(['Reservations.property_id' => $propertyId] + ReservationsTable::holdExpiredConditions())
                ->count(),
        ];

        return [$count, $guests, $attention];
    }

    /**
     * One reservation as a dashboard list row.
     */
    private function guestRow(Reservation $r, string $state): array
    {
        return [
            'id' => (int)$r->id,
            'room' => $r->room?->room_number,
            'guest' => $r->guest?->full_name,
            'guests' => (int)$r->total_guests,
            'source' => (string)$r->source,
            'check_in' => $r->check_in?->format('Y-m-d'),
            'check_out' => $r->check_out?->format('Y-m-d'),
            'state' => $state,
        ];
    }

    /**
     * Food & Orders (the POS) for today plus a trailing trend. "Sales" here is
     * the same as the collection report's food figure: `paid` orders. Food
     * charged to a room is shown beside it — it's collected when the invoice
     * is settled, so it isn't added in.
     *
     * @return array{0: array, 1: list<\App\Model\Entity\FoodOrder>}
     */
    private function posSummary(
        int $propertyId,
        string $dayStart,
        string $dayEnd,
        string $trendFrom,
    ): array {
        $orders = $this->fetchTable('FoodOrders');
        $todaysOrders = $orders->find()
            ->select(['id', 'status', 'payment_status', 'total'])
            ->where([
                'property_id' => $propertyId,
                'status !=' => 'cancelled',
                'created >=' => $dayStart,
                'created <' => $dayEnd,
            ])
            ->all()
            ->toList();

        $sum = fn(array $rows, string $payment) => round(array_sum(array_map(
            fn($o) => $o->payment_status === $payment ? (float)$o->total : 0.0,
            $rows,
        )), 2);

        // Paid sales per day net of POS refunds, oldest first (Collections'
        // POS parts; a few queries per day, no GROUP BY DATE(...)).
        $money = new Collections($propertyId);
        $trend = [];
        for ($i = self::TREND_DAYS - 1; $i >= 0; $i--) {
            $date = BusinessTime::today()->subDays($i)->format('Y-m-d');
            $figures = $money->figuresOn($date);
            $trend[] = [
                'date' => $date,
                'total' => round($figures['collected']['pos']['total'] - $figures['refunded']['pos']['total'], 2),
            ];
        }

        // Top sellers over the trend window: menu items only — a custom line
        // is one-off by definition, so it can't be a best seller.
        $lines = $this->fetchTable('FoodOrderItems')->find()
            ->select(['FoodOrderItems.food_menu_item_id', 'FoodOrderItems.quantity',
                'FoodOrderItems.line_total', 'FoodMenuItems.id', 'FoodMenuItems.name'])
            ->contain(['FoodMenuItems'])
            ->innerJoinWith('FoodOrders')
            ->where([
                'FoodOrders.property_id' => $propertyId,
                'FoodOrders.status !=' => 'cancelled',
                'FoodOrders.created >=' => $trendFrom,
                'FoodOrderItems.food_menu_item_id IS NOT' => null,
            ])
            ->all();
        $sellers = [];
        foreach ($lines as $line) {
            $id = (int)$line->food_menu_item_id;
            $sellers[$id] ??= [
                'name' => $line->food_menu_item?->name ?? 'Removed item',
                'quantity' => 0,
                'total' => 0.0,
            ];
            $sellers[$id]['quantity'] += (int)$line->quantity;
            $sellers[$id]['total'] += (float)$line->line_total;
        }
        usort($sellers, fn($a, $b) => [$b['quantity'], $b['total']] <=> [$a['quantity'], $a['total']]);
        $topSellers = array_map(
            fn($s) => ['name' => $s['name'], 'quantity' => $s['quantity'], 'total' => round($s['total'], 2)],
            array_slice($sellers, 0, 5),
        );

        $recent = $orders->find()
            ->select(['FoodOrders.id', 'FoodOrders.status', 'FoodOrders.payment_status',
                'FoodOrders.total', 'FoodOrders.created',
                'Rooms.id', 'Rooms.room_number', 'Guests.id', 'Guests.full_name'])
            ->contain(['Rooms', 'Guests'])
            ->where(['FoodOrders.property_id' => $propertyId])
            ->orderBy(['FoodOrders.created' => 'DESC', 'FoodOrders.id' => 'DESC'])
            ->limit(6)
            ->all()
            ->map(fn($o) => [
                'id' => (int)$o->id,
                'status' => $o->status,
                'payment_status' => $o->payment_status,
                'total' => round((float)$o->total, 2),
                'created' => $o->created,
                'room' => $o->room?->room_number,
                'guest' => $o->guest?->full_name,
            ])
            ->toList();

        $yesterday = $trend[count($trend) - 2]['total'] ?? 0.0;

        return [[
            'today' => [
                'orders' => count($todaysOrders),
                // The trend's today, not $sum(): every order paid today, as
                // the collection report counts it, so the two never disagree.
                'paid' => $trend[count($trend) - 1]['total'],
                'charged_to_room' => $sum($todaysOrders, 'charge_to_room'),
                'unpaid' => $sum($todaysOrders, 'unpaid'),
            ],
            'yesterday_paid' => $yesterday,
            'trend' => $trend,
            'top_sellers' => $topSellers,
            'recent' => $recent,
        ], $todaysOrders];
    }

    /**
     * Stock alerts + what's moving. Out of stock = nothing on the shelf; low
     * = at or under its reorder level (the Inventory page's rule). A parent
     * item with sub-items is a container — its sub-items carry the stock — so
     * it's left out of the alerts.
     */
    private function inventorySummary(int $propertyId, string $trendFrom): array
    {
        $items = $this->fetchTable('InventoryItems');
        $query = $items->find();
        $rows = $query
            ->select([
                'InventoryItems.id', 'InventoryItems.name', 'InventoryItems.unit',
                'InventoryItems.quantity', 'InventoryItems.reorder_level', 'InventoryItems.tracking_type',
                'has_children' => $query->expr(
                    'EXISTS (SELECT 1 FROM inventory_items ci'
                    . ' WHERE ci.parent_id = InventoryItems.id AND ci.deleted_at IS NULL)',
                ),
            ])
            ->where(['InventoryItems.property_id' => $propertyId, 'InventoryItems.deleted_at IS' => null])
            ->disableHydration()
            ->all();

        $out = [];
        $low = [];
        foreach ($rows as $row) {
            if ((bool)$row['has_children']) {
                continue;
            }
            $qty = (float)$row['quantity'];
            $reorder = (float)$row['reorder_level'];
            $entry = [
                'id' => (int)$row['id'],
                'name' => $row['name'],
                'unit' => $row['unit'],
                'quantity' => $qty,
                'reorder_level' => $reorder,
                'tracking_type' => $row['tracking_type'],
            ];
            if ($qty <= 0) {
                $out[] = $entry;
            } elseif ($qty <= $reorder) {
                $low[] = $entry;
            }
        }
        // Closest to empty first, relative to what the item should hold.
        usort($low, fn($a, $b) => $a['quantity'] / $a['reorder_level'] <=> $b['quantity'] / $b['reorder_level']);
        usort($out, fn($a, $b) => strcmp($a['name'], $b['name']));

        $movements = $this->fetchTable('StockMovements')->find()
            ->select(['StockMovements.inventory_item_id', 'StockMovements.quantity',
                'InventoryItems.name', 'InventoryItems.unit'])
            ->contain(['InventoryItems'])
            ->where([
                'StockMovements.property_id' => $propertyId,
                'StockMovements.direction' => 'out',
                'StockMovements.created >=' => $trendFrom,
            ])
            ->all();
        $used = [];
        foreach ($movements as $m) {
            $id = (int)$m->inventory_item_id;
            $used[$id] ??= [
                'name' => $m->inventory_item?->name,
                'unit' => $m->inventory_item?->unit,
                'quantity' => 0.0,
            ];
            $used[$id]['quantity'] += (float)$m->quantity;
        }
        usort($used, fn($a, $b) => $b['quantity'] <=> $a['quantity']);

        return [
            'items' => count($rows),
            'out_of_stock_count' => count($out),
            'low_stock_count' => count($low),
            'out_of_stock' => array_slice($out, 0, 5),
            'low_stock' => array_slice($low, 0, 5),
            'most_used' => array_slice($used, 0, 5),
        ];
    }

    /**
     * Active staff accounts and how many actions each took today: the
     * distinct requests they made that recorded anything in any ledger
     * (activity_index: stock, POS sales, invoices and, since step 8,
     * reservations). One action is one request, however many events it
     * wrote: a sale that moves three stock items, or a check-out that posts
     * its room charge, counts once. Imported history has no actor and never
     * counts.
     */
    private function staffSummary(int $propertyId, string $dayStart, string $dayEnd): array
    {
        // Who works here and in what role, from their memberships (Phase 3a):
        // higher roles (more permissions) first, then by name.
        // People with an active membership here (Phase 3d-1), never users.property_id.
        $candidates = $this->fetchTable('Users')->find()
            ->select(['id', 'name'])
            ->where([
                'Users.id IN' => $this->fetchTable('PropertyMemberships')->find('active')
                    ->select(['PropertyMemberships.user_id'])
                    ->where(['PropertyMemberships.property_id' => $propertyId]),
                'is_active' => true,
                'is_platform' => false,
            ])
            ->disableHydration()
            ->all()->toList();
        $roles = StaffHierarchy::rolesOf(array_map(fn($u) => (int)$u['id'], $candidates), $propertyId);
        $grants = [];
        $users = [];
        foreach ($candidates as $u) {
            $role = $roles[(int)$u['id']] ?? null;
            if ($role === null) {
                continue;
            }
            $grants[$role['id']] ??= StaffHierarchy::grants($role['id']);
            $users[] = $u + [
                'role' => $role['code'],
                'role_name' => $role['name'],
                'weight' => count($grants[$role['id']]),
                'manages_staff' => in_array(Permissions::STAFF_ACCOUNT_MANAGE, $grants[$role['id']], true),
            ];
        }
        usort($users, fn($a, $b) => [$b['weight'], $a['name']] <=> [$a['weight'], $b['name']]);

        $requests = [];
        $rows = $this->fetchTable('ActivityIndex')->find()
            ->select(['actor_id', 'correlation_id'])
            ->where([
                'property_id' => $propertyId,
                'actor_id IS NOT' => null,
                'occurred_at >=' => $dayStart,
                'occurred_at <' => $dayEnd,
            ])
            ->disableHydration()
            ->all();
        foreach ($rows as $row) {
            $requests[(int)$row['actor_id']][(string)$row['correlation_id']] = true;
        }
        $actions = array_map('count', $requests);

        $list = [];
        foreach ($users as $u) {
            $list[] = [
                'id' => (int)$u['id'],
                'name' => $u['name'],
                'role' => $u['role'],
                'role_name' => $u['role_name'],
                'manages_staff' => $u['manages_staff'],
                'actions_today' => $actions[(int)$u['id']] ?? 0,
            ];
        }

        return [
            'active' => count($list),
            // Front-line staff: those whose role doesn't manage staff.
            'receptionists' => count(array_filter($list, fn($u) => !$u['manages_staff'])),
            'active_today' => count(array_filter($list, fn($u) => $u['actions_today'] > 0)),
            'members' => $list,
        ];
    }

    /** Page size and deepest page for GET /operations/activity. */
    private const ACTIVITY_PAGE_SIZE = 25;
    private const ACTIVITY_MAX_PAGE = 40;

    /**
     * GET /api/operations/activity[?page=N]  (Manager only, own property; old path /api/reports/activity)
     *
     * The whole activity feed behind the Dashboard's Staff card ("View all
     * activity"), newest first, 25 per page → {activity, page, has_more}.
     */
    public function activity(): void
    {
        $this->authorize(Permissions::OPERATIONS_STAFF_VIEW, 'Only a Manager can view staff activity.');
        $page = (int)($this->request->getQuery('page') ?? 1);
        if ($page < 1 || $page > self::ACTIVITY_MAX_PAGE) {
            throw new BadRequestException(sprintf('page must be 1-%d.', self::ACTIVITY_MAX_PAGE));
        }
        // One more than a page, so we know whether another page exists.
        $events = $this->recentActivity(
            (int)$this->effectivePropertyId(),
            self::ACTIVITY_PAGE_SIZE + 1,
            ($page - 1) * self::ACTIVITY_PAGE_SIZE,
        );

        $this->set([
            'activity' => array_slice($events, 0, self::ACTIVITY_PAGE_SIZE),
            'page' => $page,
            'has_more' => count($events) > self::ACTIVITY_PAGE_SIZE,
        ]);
        $this->viewBuilder()->setOption('serialize', ['activity', 'page', 'has_more']);
    }

    /**
     * Ledgered actions newest first, from activity_index (build step 5): every
     * stock movement, and each sale once (its `placed` event). The index
     * decides which lines exist and their order; what each line shows is read
     * now, as the feed always has (the item's and person's current names, the
     * sale's current status and total), so it looks exactly as before. The
     * moment-in-time summaries in the index are kept for the event feed that
     * steps 6-8 bring.
     *
     * At the same instant, stock lines come before sale lines and later ids
     * first, which is the order the earlier two-table merge produced.
     *
     * @return list<array<string, mixed>>
     */
    private function recentActivity(int $propertyId, int $limit = self::LIST_LIMIT, int $offset = 0): array
    {
        $rows = $this->fetchTable('ActivityIndex')->find()
            ->select(['event_table', 'event_type', 'event_id', 'subject_id'])
            ->where([
                'property_id' => $propertyId,
                'OR' => [
                    ['event_table' => 'stock_movements'],
                    ['event_table' => 'food_order_events', 'event_type IN' => ['placed', 'refunded']],
                    ['event_table' => 'invoice_events', 'event_type IN' => self::FEED_INVOICE_EVENTS],
                    ['event_table' => 'reservation_events', 'event_type IN' => self::FEED_RESERVATION_EVENTS],
                    ['event_table' => 'deposit_events', 'event_type IN' => self::FEED_DEPOSIT_EVENTS],
                    // Configuration (step 9, C4): price changes (updates) and deletions;
                    // everything else is in Settings → Change log.
                    "event_table = 'config_changes' AND EXISTS (SELECT 1 FROM config_changes cc
                        WHERE cc.id = ActivityIndex.event_id AND cc.event_type != 'baseline_recorded'
                        AND ((cc.event_type = 'updated' AND cc.impact = 'price') OR cc.event_type = 'deleted'))",
                    // Account administration (step 10, A9); only those types
                    // are indexed, sign-ins never are.
                    ['event_table' => 'access_events'],
                    // Guests (G3, GU4): renames and look-alike overrides only;
                    // only those types are indexed.
                    ['event_table' => 'guest_events'],
                    // Room service changes (G4, R2): every one.
                    ['event_table' => 'room_events'],
                    // Time keeping (T1): a Manager's changes to entries and every
                    // timesheet step; clock-ins and breaks are never indexed.
                    ['event_table' => 'time_entry_events', 'event_type IN' => TimeEntryEventsTable::FEED_TYPES],
                    ['event_table' => 'timesheet_events', 'event_type IN' => TimesheetEventsTable::FEED_TYPES],
                    // Overtime (OT3): filed on behalf, approved (by hand or automatically), declined, revoked.
                    ['event_table' => 'overtime_events', 'event_type IN' => OvertimeEventsTable::FEED_TYPES],
                    // Rooms (R3): exceptions only. A failed inspection, a voided task or work
                    // order, an urgent report, a reopening, a room taken off sale from an order.
                    ['event_table' => 'housekeeping_events', 'event_type IN' => HousekeepingEventsTable::FEED_TYPES],
                    ['event_table' => 'work_order_events', 'event_type IN' => WorkOrderEventsTable::FEED_TYPES],
                    // Stock counts: a rejected, a voided and an approved count; the routine steps stay out.
                    ['event_table' => 'stock_count_events', 'event_type IN' => StockCountEventsTable::FEED_TYPES],
                    // Purchasing (A3): decisions and receipts; drafting and submitting stay out.
                    ['event_table' => 'purchase_order_events', 'event_type IN' => PurchaseOrderEventsTable::FEED_TYPES],
                ],
            ])
            ->orderBy(['occurred_at' => 'DESC'])
            ->orderBy(fn($exp, $q) => $q->expr(
                "CASE event_table WHEN 'stock_movements' THEN 0 WHEN 'food_order_events' THEN 1 ELSE 2 END",
            ))
            // Later movement first, later sale first (by order id: a sale's
            // placed event may be backfilled after a newer sale recorded live).
            ->orderBy(fn($exp, $q) => $q->expr(
                "CASE event_table WHEN 'stock_movements' THEN event_id ELSE subject_id END DESC",
            ))
            ->orderBy(['id' => 'DESC'])
            ->limit($limit)
            ->offset($offset)
            ->disableHydration()
            ->all()
            ->toList();

        $movementIds = [];
        $orderIds = [];
        $invoiceEventIds = [];
        $saleRefundIds = [];
        $reservationEventIds = [];
        $configChangeIds = [];
        $accessEventIds = [];
        $guestEventIds = [];
        $roomEventIds = [];
        $depositEventIds = [];
        $timeEventIds = [];
        $sheetEventIds = [];
        $overtimeEventIds = [];
        $housekeepingEventIds = [];
        $workOrderEventIds = [];
        $stockCountEventIds = [];
        $purchaseEventIds = [];
        foreach ($rows as $row) {
            if ($row['event_table'] === 'purchase_order_events') {
                $purchaseEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'stock_count_events') {
                $stockCountEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'housekeeping_events') {
                $housekeepingEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'work_order_events') {
                $workOrderEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'time_entry_events') {
                $timeEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'timesheet_events') {
                $sheetEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'overtime_events') {
                $overtimeEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'deposit_events') {
                $depositEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'room_events') {
                $roomEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'guest_events') {
                $guestEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'access_events') {
                $accessEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'reservation_events') {
                $reservationEventIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'config_changes') {
                $configChangeIds[] = (int)$row['event_id'];
                continue;
            }
            if ($row['event_table'] === 'stock_movements') {
                $movementIds[] = (int)$row['event_id'];
            } elseif ($row['event_table'] === 'food_order_events' && $row['event_type'] === 'refunded') {
                $saleRefundIds[] = (int)$row['event_id'];
            } elseif ($row['event_table'] === 'invoice_events') {
                $invoiceEventIds[] = (int)$row['event_id'];
            } else {
                $orderIds[] = (int)$row['subject_id'];
            }
        }
        $invoiceLines = $this->invoiceFeedLines($invoiceEventIds);
        $saleRefundLines = $this->saleRefundFeedLines($saleRefundIds);
        $reservationLines = $this->reservationFeedLines($reservationEventIds);
        $configLines = $this->configFeedLines($configChangeIds);
        $accessLines = $this->accessFeedLines($accessEventIds);
        $guestLines = $this->guestFeedLines($guestEventIds);
        $roomLines = $this->roomFeedLines($roomEventIds);
        $depositLines = $this->depositFeedLines($depositEventIds);
        $timeLines = $this->timeFeedLines('TimeEntryEvents', 'time_entry', $timeEventIds);
        $sheetLines = $this->timeFeedLines('TimesheetEvents', 'timesheet', $sheetEventIds);
        $overtimeLines = $this->overtimeFeedLines($overtimeEventIds);
        $housekeepingLines = $this->roomsFeedLines('HousekeepingEvents', 'housekeeping', $housekeepingEventIds);
        $workOrderLines = $this->roomsFeedLines('WorkOrderEvents', 'work_order', $workOrderEventIds);
        $stockCountLines = $this->stockCountFeedLines($stockCountEventIds);
        $purchaseLines = $this->purchaseFeedLines($purchaseEventIds);
        $movements = $movementIds === [] ? [] : $this->fetchTable('StockMovements')->find()
            ->contain([
                'InventoryItems' => ['fields' => ['id', 'name', 'unit']],
                'Receptionist' => self::USER_BRIEF,
            ])
            ->where(['StockMovements.id IN' => $movementIds])
            ->all()
            ->indexBy('id')
            ->toArray();
        $orders = $orderIds === [] ? [] : $this->fetchTable('FoodOrders')->find()
            ->contain(['Rooms' => ['fields' => ['id', 'room_number']], 'Receptionist' => self::USER_BRIEF])
            ->where(['FoodOrders.id IN' => $orderIds])
            ->all()
            ->indexBy('id')
            ->toArray();

        $events = [];
        foreach ($rows as $row) {
            if ($row['event_table'] === 'stock_movements') {
                $m = $movements[(int)$row['event_id']] ?? null;
                if ($m !== null) {
                    $events[] = [
                        'type' => 'stock',
                        'id' => 'stock-' . $m->id,
                        'at' => $m->created,
                        'actor' => $m->receptionist?->name,
                        'direction' => $m->direction,
                        'quantity' => (float)$m->quantity,
                        'item' => $m->inventory_item?->name,
                        'unit' => $m->inventory_item?->unit,
                        'reason' => $m->reason,
                    ];
                }
                continue;
            }
            if ($row['event_table'] === 'purchase_order_events') {
                if (isset($purchaseLines[(int)$row['event_id']])) {
                    $events[] = $purchaseLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'stock_count_events') {
                if (isset($stockCountLines[(int)$row['event_id']])) {
                    $events[] = $stockCountLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'housekeeping_events') {
                if (isset($housekeepingLines[(int)$row['event_id']])) {
                    $events[] = $housekeepingLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'work_order_events') {
                if (isset($workOrderLines[(int)$row['event_id']])) {
                    $events[] = $workOrderLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'time_entry_events') {
                if (isset($timeLines[(int)$row['event_id']])) {
                    $events[] = $timeLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'timesheet_events') {
                if (isset($sheetLines[(int)$row['event_id']])) {
                    $events[] = $sheetLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'overtime_events') {
                if (isset($overtimeLines[(int)$row['event_id']])) {
                    $events[] = $overtimeLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'deposit_events') {
                if (isset($depositLines[(int)$row['event_id']])) {
                    $events[] = $depositLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'reservation_events') {
                if (isset($reservationLines[(int)$row['event_id']])) {
                    $events[] = $reservationLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'config_changes') {
                if (isset($configLines[(int)$row['event_id']])) {
                    $events[] = $configLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'access_events') {
                if (isset($accessLines[(int)$row['event_id']])) {
                    $events[] = $accessLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'guest_events') {
                if (isset($guestLines[(int)$row['event_id']])) {
                    $events[] = $guestLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'room_events') {
                if (isset($roomLines[(int)$row['event_id']])) {
                    $events[] = $roomLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'food_order_events' && $row['event_type'] === 'refunded') {
                if (isset($saleRefundLines[(int)$row['event_id']])) {
                    $events[] = $saleRefundLines[(int)$row['event_id']];
                }
                continue;
            }
            if ($row['event_table'] === 'invoice_events') {
                if (isset($invoiceLines[(int)$row['event_id']])) {
                    $events[] = $invoiceLines[(int)$row['event_id']];
                }
                continue;
            }
            $o = $orders[(int)$row['subject_id']] ?? null;
            if ($o !== null) {
                $events[] = [
                    'type' => 'order',
                    'id' => 'order-' . $o->id,
                    'at' => $o->created,
                    'actor' => $o->receptionist?->name,
                    'order_id' => (int)$o->id,
                    'total' => round((float)$o->total, 2),
                    'room' => $o->room?->room_number,
                    'payment_status' => $o->payment_status,
                    'status' => $o->status,
                ];
            }
        }

        return $events;
    }

    /**
     * Feed lines for invoice events (build step 6: the feed starts showing
     * business events as their own lines). Unlike stock and sale lines, these
     * show the event as it happened: its time (`occurred_at`), who did it,
     * its amount, receipt numbers and reason. An event imported from before
     * step 6 has no recorded actor: `actor` is null and `recorded` false, so
     * the screen can say so rather than guess. The guest and the invoice's
     * total are read now.
     *
     * @param list<int> $eventIds invoice_events ids on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function invoiceFeedLines(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable('InvoiceEvents')->find()->where(['id IN' => $eventIds])->all()->toList();
        $actorIds = array_values(array_unique(array_filter(array_map(fn($e) => $e->actor_id, $events))));
        $actors = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();
        $invoiceIds = array_values(array_unique(array_map(fn($e) => (int)$e->invoice_id, $events)));
        $invoices = $this->fetchTable('Invoices')->find()
            ->contain(['Guests' => ['fields' => ['id', 'full_name']]])
            ->where(['Invoices.id IN' => $invoiceIds])->all()->indexBy('id')->toArray();

        $lines = [];
        foreach ($events as $e) {
            $invoice = $invoices[(int)$e->invoice_id] ?? null;
            $lines[(int)$e->id] = [
                'type' => 'invoice',
                'id' => 'invoice-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($actors[$e->actor_id] ?? null) : null,
                'recorded' => $e->source !== 'import',
                'event' => $e->event_type,
                'invoice_id' => (int)$e->invoice_id,
                'amount' => $e->amount !== null ? round((float)$e->amount, 2) : null,
                'total' => $invoice !== null ? round((float)$invoice->total, 2) : null,
                'guest' => $invoice?->guest?->full_name,
                'invoice_number' => $e->invoice_number,
                'or_number' => $e->or_number,
                'line' => $e->changes['reverses']['description'] ?? null,
                'reason' => $e->reason,
                'method' => $e->method,
                'approval_basis' => $e->approval_basis,
            ];
        }

        return $lines;
    }

    /**
     * Feed lines for deposits: money taken, given back or kept, with who, the
     * guest as the event recorded them, the method and the reason.
     *
     * @param list<int> $eventIds deposit_events ids on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function depositFeedLines(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable('DepositEvents')->find()->where(['id IN' => $eventIds])->all()->toList();
        $actorIds = array_values(array_unique(array_filter(array_map(fn($e) => $e->actor_id, $events))));
        $actors = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();

        $lines = [];
        foreach ($events as $e) {
            $lines[(int)$e->id] = [
                'type' => 'deposit',
                'id' => 'deposit-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($actors[$e->actor_id] ?? null) : null,
                'event' => $e->event_type,
                'deposit_id' => (int)$e->deposit_id,
                'reservation_id' => (int)$e->reservation_id,
                'guest' => $e->snapshot['guest_name'] ?? null,
                'amount' => round(abs((float)$e->amount), 2),
                'method' => $e->method,
                'reason' => $e->reason,
            ];
        }

        return $lines;
    }

    /**
     * Feed lines for POS refunds (build step 7c): money returned for a
     * cancelled paid sale, as it happened: when, who, how much, how, why.
     *
     * @param list<int> $eventIds food_order_events ids (refunded) on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function saleRefundFeedLines(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable('FoodOrderEvents')->find()->where(['id IN' => $eventIds])->all()->toList();
        $actorIds = array_values(array_unique(array_filter(array_map(fn($e) => $e->actor_id, $events))));
        $actors = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();

        $lines = [];
        foreach ($events as $e) {
            $lines[(int)$e->id] = [
                'type' => 'sale_refund',
                'id' => 'sale-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($actors[$e->actor_id] ?? null) : null,
                'order_id' => (int)$e->food_order_id,
                'amount' => round(-(float)$e->amount, 2),
                'method' => $e->method,
                'reason' => $e->reason,
            ];
        }

        return $lines;
    }

    /**
     * Feed lines for reservation events (build step 8): what happened, when,
     * who (null and `recorded: false` for history imported from before step
     * 8, never a guess), the guest and room as the event recorded them, the
     * reason, and for a discount change which discounts changed.
     *
     * @param list<int> $eventIds reservation_events ids on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function reservationFeedLines(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable('ReservationEvents')->find()->where(['id IN' => $eventIds])->all()->toList();
        $actorIds = array_values(array_unique(array_filter(array_map(fn($e) => $e->actor_id, $events))));
        $actors = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();

        $lines = [];
        foreach ($events as $e) {
            $snapshot = (array)$e->snapshot;
            $changes = (array)$e->changes;
            $lines[(int)$e->id] = [
                'type' => 'reservation',
                'id' => 'reservation-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($actors[$e->actor_id] ?? null) : null,
                'recorded' => $e->source !== 'import',
                'event' => $e->event_type,
                'reservation_id' => (int)$e->reservation_id,
                'guest' => $snapshot['guest_name'] ?? null,
                'room' => $snapshot['room'] ?? $snapshot['room_at_import'] ?? null,
                'check_in' => $snapshot['check_in'] ?? null,
                'check_out' => $snapshot['check_out'] ?? null,
                'reason' => $e->reason,
                'backdated_entry' => !empty($changes['backdated_entry']),
                'changed' => $e->event_type === ReservationEventsTable::DISCOUNT_CHANGED
                    ? array_keys($changes) : null,
            ];
            if ($e->event_type === ReservationEventsTable::REBOOKED) {
                $lines[(int)$e->id] += [
                    'rebooked_from' => $changes['rebooked_from'] ?? null,
                    'rebooked_to' => $changes['rebooked_to'] ?? null,
                ];
            }
        }

        return $lines;
    }

    /**
     * Feed lines for configuration changes (build step 9): price changes and
     * deletions, as they happened — what (entity type and its label), who,
     * when, why, the impact, and each changed price field before and after.
     *
     * @param list<int> $changeIds config_changes ids on this page.
     * @return array<int, array<string, mixed>> Feed line per change id.
     */
    private function configFeedLines(array $changeIds): array
    {
        if ($changeIds === []) {
            return [];
        }
        $changes = $this->fetchTable('ConfigChanges')->find()->where(['id IN' => $changeIds])->all()->toList();
        $actorIds = array_values(array_unique(array_filter(array_map(fn($c) => $c->actor_id, $changes))));
        $actors = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();

        $lines = [];
        foreach ($changes as $c) {
            // Scalar fields only (a menu's options are in the change log).
            $fields = [];
            if ($c->event_type === 'updated') {
                foreach ((array)$c->changes as $field => $change) {
                    $scalar = is_array($change)
                        && !is_array($change['before'] ?? null)
                        && !is_array($change['after'] ?? null);
                    if ($scalar) {
                        $fields[$field] = $change;
                    }
                }
            }
            $lines[(int)$c->id] = [
                'type' => 'config',
                'id' => 'config-change-' . $c->id,
                'at' => $c->occurred_at,
                'actor' => $c->actor_id !== null ? ($actors[$c->actor_id] ?? null) : null,
                'recorded' => $c->source !== 'import',
                'source' => $c->source,
                'event' => $c->event_type,
                'entity_type' => $c->entity_type,
                'entity_id' => (int)$c->entity_id,
                'label' => $c->snapshot['label'] ?? null,
                'impact' => $c->impact,
                'reason' => $c->reason,
                'fields' => $fields,
            ];
        }

        return $lines;
    }

    /**
     * Feed lines for account administration (build step 10): an account
     * created, deactivated or reactivated, a password reset; who did it,
     * whose account, and why.
     *
     * @param list<int> $eventIds access_events ids on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function accessFeedLines(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable('AccessEvents')->find()->where(['id IN' => $eventIds])->all()->toList();
        $ids = array_values(array_unique(array_filter(array_merge(
            array_map(fn($e) => $e->actor_id, $events),
            array_map(fn($e) => $e->subject_user_id, $events),
        ))));
        $names = $ids === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $ids])->all()->combine('id', 'name')->toArray();

        $lines = [];
        foreach ($events as $e) {
            $lines[(int)$e->id] = [
                'type' => 'access',
                'id' => 'access-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($names[$e->actor_id] ?? null) : null,
                'recorded' => $e->source !== 'import',
                'source' => $e->source,
                'event' => $e->event_type,
                'person' => $names[$e->subject_user_id] ?? ($e->snapshot['name'] ?? null),
                'person_role' => $e->snapshot['role'] ?? null,
                // Its name as recorded (3c-2); older events carry only the code.
                'person_role_name' => $e->snapshot['role_name'] ?? null,
                'reason' => $e->reason,
                // What changed: a role's before/after, an export's list, dates and rows.
                'changes' => $e->changes,
            ];
        }

        return $lines;
    }

    /**
     * Feed lines for guest events (final review G3, GU4): a rename and a guest
     * created despite look-alikes, with who did it, the guest, what changed
     * and why. Routine registrations and updates stay in the guest's history.
     *
     * @param list<int> $eventIds guest_events ids on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function guestFeedLines(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable('GuestEvents')->find()->where(['id IN' => $eventIds])->all()->toList();
        $actorIds = array_values(array_unique(array_filter(array_map(fn($e) => $e->actor_id, $events))));
        $names = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();

        $lines = [];
        foreach ($events as $e) {
            $lines[(int)$e->id] = [
                'type' => 'guest',
                'id' => 'guest-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($names[$e->actor_id] ?? null) : null,
                'event' => $e->event_type,
                'guest_id' => (int)$e->guest_id,
                'guest' => $e->snapshot['name'] ?? null,
                'changes' => $e->changes,
                'reason' => $e->reason,
            ];
        }

        return $lines;
    }

    /**
     * Feed lines for room service changes (final review G4, R2): every one,
     * with the room, the status before and after, who and why.
     *
     * @param list<int> $eventIds room_events ids on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function roomFeedLines(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable('RoomEvents')->find()->where(['id IN' => $eventIds])->all()->toList();
        $actorIds = array_values(array_unique(array_filter(array_map(fn($e) => $e->actor_id, $events))));
        $names = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();

        $lines = [];
        foreach ($events as $e) {
            $lines[(int)$e->id] = [
                'type' => 'room',
                'id' => 'room-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($names[$e->actor_id] ?? null) : null,
                'event' => $e->event_type,
                'room_id' => (int)$e->room_id,
                'room' => $e->snapshot['room_number'] ?? null,
                'before' => $e->service_before,
                'after' => $e->service_after,
                'reason' => $e->reason,
            ];
        }

        return $lines;
    }

    /**
     * Approved orders not yet fully received, and the earliest expected date
     * among them (Purchasing A3, display only).
     *
     * @return array{count: int, oldest_expected_on: ?string}
     */
    private function ordersAwaitingDelivery(int $propertyId): array
    {
        /** @var \App\Model\Table\PurchaseOrdersTable $orders */
        $orders = $this->fetchTable('PurchaseOrders');
        $attention = $orders->attention($propertyId);

        return [
            'count' => $attention['awaiting'],
            'oldest_expected_on' => $attention['oldest_expected_on']?->format('Y-m-d'),
        ];
    }

    /**
     * Feed lines for purchase orders (A3): an order approved, rejected,
     * cancelled, closed short, or goods received. Each shows who did it, the
     * order's number and supplier, how many lines and how many are fully
     * received, whether the approver had prepared it (the Property Owner's
     * switch) and why. Quantities only, never money.
     *
     * @param list<int> $eventIds Event ids on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function purchaseFeedLines(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable('PurchaseOrderEvents')->find()->where(['id IN' => $eventIds])->all()->toList();
        $orderIds = array_values(array_unique(array_map(fn($e) => (int)$e->purchase_order_id, $events)));
        $orders = $this->fetchTable('PurchaseOrders')->find()->select(['id', 'number', 'supplier_id'])
            ->where(['id IN' => $orderIds])->all()->indexBy('id')->toArray();
        $supplierIds = array_values(array_unique(array_map(fn($o) => (int)$o->supplier_id, $orders)));
        $suppliers = $supplierIds === [] ? [] : $this->fetchTable('Suppliers')->find()->select(['id', 'name'])
            ->where(['id IN' => $supplierIds])->all()->combine('id', 'name')->toArray();
        $query = $this->fetchTable('PurchaseOrderLines')->find();
        $stats = $query->select([
            'purchase_order_id',
            'total' => $query->func()->count('*'),
            'received' => $query->expr('SUM(CASE WHEN quantity_received >= quantity_ordered THEN 1 ELSE 0 END)'),
        ])->where(['purchase_order_id IN' => $orderIds])->groupBy(['purchase_order_id'])
            ->disableHydration()->all()->indexBy('purchase_order_id')->toArray();
        $actors = array_values(array_unique(array_filter(array_map(fn($e) => $e->actor_id, $events))));
        $names = $actors === [] ? [] : $this->fetchTable('Users')->find()->select(['id', 'name'])
            ->where(['id IN' => $actors])->all()->combine('id', 'name')->toArray();

        $out = [];
        foreach ($events as $e) {
            $order = $orders[(int)$e->purchase_order_id] ?? null;
            if ($order === null) {
                continue;
            }
            $s = $stats[(int)$order->id] ?? ['total' => 0, 'received' => 0];
            $out[(int)$e->id] = [
                'type' => 'purchase_order',
                'id' => 'purchase-order-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($names[$e->actor_id] ?? null) : null,
                'event' => $e->event_type,
                'order_id' => (int)$order->id,
                'number' => (int)$order->number,
                'label' => PurchaseOrdersTable::label((int)$order->number),
                'supplier' => $suppliers[(int)$order->supplier_id] ?? null,
                'lines_total' => (int)$s['total'],
                'lines_received' => (int)$s['received'],
                'self_approved' => $e->event_type === PurchaseOrderEventsTable::APPROVED
                    ? (bool)($e->changes['self_approved'] ?? false) : null,
                'reason' => $e->reason,
            ];
        }

        return $out;
    }

    /**
     * Feed lines for stock counts: a count sent back, voided or approved. Each
     * shows who did it, who counted, how many lines and how many differed, and
     * whether the approver had counted it themselves (the small-hotel switch).
     *
     * @param list<int> $eventIds Event ids on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function stockCountFeedLines(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable('StockCountEvents')->find()->where(['id IN' => $eventIds])->all()->toList();
        $countIds = array_values(array_unique(array_map(fn($e) => (int)$e->count_id, $events)));
        $totals = [];
        $lines = $this->fetchTable('StockCountLines');
        $query = $lines->find();
        $rows = $query->select(['count_id', 'n' => $query->func()->count('*')])
            ->where(['count_id IN' => $countIds])->groupBy(['count_id'])->disableHydration()->all();
        foreach ($rows as $r) {
            $totals[(int)$r['count_id']] = (int)$r['n'];
        }
        $people = [];
        foreach ($events as $e) {
            foreach ([$e->actor_id, $e->snapshot['started_by'] ?? null] as $id) {
                if ($id !== null) {
                    $people[(int)$id] = true;
                }
            }
        }
        $names = $people === [] ? [] : $this->fetchTable('Users')->find()->select(['id', 'name'])
            ->where(['id IN' => array_keys($people)])->all()->combine('id', 'name')->toArray();

        $out = [];
        foreach ($events as $e) {
            $starter = $e->snapshot['started_by'] ?? null;
            $out[(int)$e->id] = [
                'type' => 'stock_count',
                'id' => 'stock-count-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($names[$e->actor_id] ?? null) : null,
                'event' => $e->event_type,
                'count_id' => (int)$e->count_id,
                'counter' => $starter !== null
                    ? ['id' => (int)$starter, 'name' => $names[(int)$starter] ?? null] : null,
                'lines_total' => $totals[(int)$e->count_id] ?? 0,
                'variance_lines' => $e->event_type === StockCountEventsTable::APPROVED
                    ? (int)($e->changes['variance_lines'] ?? 0) : null,
                'self_approved' => $e->event_type === StockCountEventsTable::APPROVED
                    ? (bool)($e->changes['self_approved'] ?? false) : null,
                'reason' => $e->reason,
            ];
        }

        return $out;
    }

    /**
     * Feed lines for Rooms (R3): the exceptions only. A housekeeping line is a
     * room sent back after inspection or a cleaning task voided; a work order
     * line is an urgent report, a void, a reopening, or a room's service
     * status changed from the order. Each shows who did it, the room (as it
     * was then; a common area shows its place) and why. Never a guest.
     *
     * @param string $table 'HousekeepingEvents' or 'WorkOrderEvents'.
     * @param string $type Line type: 'housekeeping' or 'work_order'.
     * @param list<int> $eventIds Event ids on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function roomsFeedLines(string $table, string $type, array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable($table)->find()->where(['id IN' => $eventIds])->all()->toList();
        $actorIds = array_values(array_unique(array_filter(array_map(fn($e) => $e->actor_id, $events))));
        $names = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();

        $lines = [];
        foreach ($events as $e) {
            $line = [
                'type' => $type,
                'id' => $type . '-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($names[$e->actor_id] ?? null) : null,
                'event' => $e->event_type,
                'room' => $e->snapshot['room_number'] ?? null,
                'reason' => $e->reason,
            ];
            if ($type === 'work_order') {
                $line['title'] = $e->snapshot['title'] ?? null;
                $line['location'] = $e->snapshot['location'] ?? null;
                $line['priority'] = $e->snapshot['priority'] ?? null;
                $line['work_order_id'] = (int)$e->work_order_id;
            } else {
                $line['task_id'] = (int)$e->task_id;
            }
            $lines[(int)$e->id] = $line;
        }

        return $lines;
    }

    /**
     * Overtime requests waiting for a decision: how many, and how many hotel days the oldest has
     * waited (since it was filed). Display only.
     *
     * @return array{count: int, oldest_days: int|null}
     */
    private function overtimeWaiting(int $propertyId): array
    {
        $query = $this->fetchTable('OvertimeRequests')->find()
            ->where(['property_id' => $propertyId, 'status' => 'pending']);
        $count = $query->count();
        $oldest = $count === 0 ? null : $this->fetchTable('OvertimeRequests')->find()
            ->select(['created'])->where(['property_id' => $propertyId, 'status' => 'pending'])
            ->orderBy(['created' => 'ASC', 'id' => 'ASC'])->first()?->get('created');
        $days = null;
        if ($oldest !== null) {
            $filed = strtotime($oldest->setTimezone(BusinessTime::timezone())->format('Y-m-d'));
            $days = max(0, (int)round((strtotime(BusinessTime::todayString()) - $filed) / 86400));
        }

        return ['count' => $count, 'oldest_days' => $days];
    }

    /**
     * Feed lines for overtime (OT3, Q-OT5): `{type: 'overtime', event, staff, work_date, hours, reason,
     * auto, actor}` for filed on behalf, approved, approved automatically, declined and revoked.
     * An automatic approval has no actor; `responsible` names who filed it.
     *
     * @param list<int> $eventIds Event ids on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function overtimeFeedLines(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable('OvertimeEvents')->find()->where(['id IN' => $eventIds])->all()->toList();
        $ids = [];
        foreach ($events as $e) {
            $ids[] = $e->actor_id;
            $ids[] = $e->changes['responsible'] ?? null;
        }
        $ids = array_values(array_unique(array_filter($ids)));
        $names = $ids === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $ids])->all()->combine('id', 'name')->toArray();

        $lines = [];
        foreach ($events as $e) {
            $responsible = $e->changes['responsible'] ?? null;
            $lines[(int)$e->id] = [
                'type' => 'overtime',
                'id' => 'overtime-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($names[$e->actor_id] ?? null) : null,
                'event' => $e->event_type,
                'staff' => $e->snapshot['staff_name'] ?? null,
                'work_date' => $e->work_date->format('Y-m-d'),
                'hours' => (float)$e->hours,
                'reason' => $e->reason,
                'auto' => $e->event_type === OvertimeEventsTable::APPROVED_AUTOMATICALLY,
                'responsible' => $responsible !== null ? ($names[$responsible] ?? null) : null,
            ];
        }

        return $lines;
    }

    /**
     * Feed lines for time keeping (T1): a Manager's added, corrected and
     * voided entries, and timesheet submits, approvals and reopenings. Each
     * shows who did it, whose time it concerns, when it happened and why.
     *
     * @param string $table 'TimeEntryEvents' or 'TimesheetEvents'.
     * @param string $type Line type: 'time_entry' or 'timesheet'.
     * @param list<int> $eventIds Event ids on this page.
     * @return array<int, array<string, mixed>> Feed line per event id.
     */
    private function timeFeedLines(string $table, string $type, array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $events = $this->fetchTable($table)->find()->where(['id IN' => $eventIds])->all()->toList();
        $actorIds = array_values(array_unique(array_filter(array_map(fn($e) => $e->actor_id, $events))));
        $names = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();

        $lines = [];
        foreach ($events as $e) {
            $line = [
                'type' => $type,
                'id' => $type . '-event-' . $e->id,
                'at' => $e->occurred_at,
                'actor' => $e->actor_id !== null ? ($names[$e->actor_id] ?? null) : null,
                'event' => $e->event_type,
                'person' => $e->snapshot['user_name'] ?? null,
                'reason' => $e->reason,
            ];
            if ($type === 'timesheet') {
                $line['period_start'] = is_object($e->period_start)
                    ? $e->period_start->format('Y-m-d')
                    : (string)$e->period_start;
                $line['on_behalf'] = (bool)($e->changes['on_behalf'] ?? false);
            }
            $lines[(int)$e->id] = $line;
        }

        return $lines;
    }
}
