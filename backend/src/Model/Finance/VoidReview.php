<?php
declare(strict_types=1);

namespace App\Model\Finance;

use App\Model\Table\InvoiceEventsTable;
use App\Model\Table\InvoiceVoidRequestsTable;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

/**
 * The Needs-review list of Void & Reissue (V8): the cases a Manager or Property Owner should look at,
 * each kind reported on its own (never merged). Read-only: it reads the requests and the invoice events.
 */
final class VoidReview
{
    public const SELF_APPROVED = 'SELF_APPROVED';
    public const PEER_AFTER_WAIT = 'PEER_AFTER_WAIT';
    public const SETTLED_BY_APPROVER_NO_OTHER = 'SAME_USER_APPROVED_AND_SETTLED_NO_OTHER_SETTLER';
    public const SETTLED_BY_APPROVER_DECLARED = 'SAME_USER_APPROVED_AND_SETTLED_DECLARED_UNAVAILABLE';
    public const UNAVAILABLE_OTHER = 'UNAVAILABLE_OTHER';
    public const DIFFERENCE_DIFFERS = 'DIFFERENCE_DIFFERS_FROM_INTENDED';
    public const PENDING_LONG = 'PENDING_LONG';

    public const KINDS = [
        self::SELF_APPROVED, self::PEER_AFTER_WAIT, self::SETTLED_BY_APPROVER_NO_OTHER,
        self::SETTLED_BY_APPROVER_DECLARED, self::UNAVAILABLE_OTHER, self::DIFFERENCE_DIFFERS, self::PENDING_LONG,
    ];

    /**
     * @return array{counts: array<string, int>, items: list<array<string, mixed>>}
     */
    public static function forProperty(int $propertyId, int $days = 90): array
    {
        $requests = TableRegistry::getTableLocator()->get('InvoiceVoidRequests')->find()
            ->where(['property_id' => $propertyId, 'requested_at >=' => DateTime::now()->subDays($days)])
            ->orderBy(['id' => 'DESC'])->limit(500)->all()->toList();
        $replacementIds = array_values(array_filter(array_map(fn($r) => $r->replacement_invoice_id, $requests)));
        $settled = [];
        if ($replacementIds !== []) {
            foreach (
                TableRegistry::getTableLocator()->get('InvoiceEvents')->find()
                    ->where(['invoice_id IN' => $replacementIds, 'event_type' => InvoiceEventsTable::SETTLED])
                    ->all() as $event
            ) {
                $settled[(int)$event->invoice_id] = $event;
            }
        }
        $userIds = [];
        foreach ($requests as $r) {
            array_push($userIds, $r->requested_by, $r->decided_by, $r->settled_by);
        }
        $userIds = array_values(array_unique(array_filter($userIds)));
        $names = $userIds === [] ? [] : TableRegistry::getTableLocator()->get('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $userIds])->all()->combine('id', 'name')->toArray();

        $items = [];
        foreach ($requests as $r) {
            $base = [
                'request_id' => (int)$r->id,
                'invoice_id' => (int)$r->invoice_id,
                'replacement_invoice_id' => $r->replacement_invoice_id === null ? null : (int)$r->replacement_invoice_id,
                'requested_by' => $names[$r->requested_by] ?? null,
                'decided_by' => $names[$r->decided_by] ?? null,
                'settled_by' => $names[$r->settled_by] ?? null,
                'reason' => $r->reason,
                'decision_reason' => $r->decision_reason,
            ];
            $add = function (string $kind, $at, array $extra = []) use (&$items, $base): void {
                $items[] = ['kind' => $kind, 'at' => $at] + $base + $extra;
            };
            $event = $settled[(int)$r->replacement_invoice_id] ?? null;
            $settledAt = $event?->occurred_at ?? $r->modified;
            if ($r->status === InvoiceVoidRequestsTable::APPROVED) {
                if ($r->approval_basis === VoidApprovals::SELF_APPROVED) {
                    $add(self::SELF_APPROVED, $r->decided_at);
                } elseif ($r->approval_basis === VoidApprovals::PEER_AFTER_WAIT) {
                    $add(self::PEER_AFTER_WAIT, $r->decided_at);
                }
                if ($r->settlement_flag === InvoiceVoids::SETTLED_NO_OTHER) {
                    $add(self::SETTLED_BY_APPROVER_NO_OTHER, $settledAt);
                } elseif ($r->settlement_flag === InvoiceVoids::SETTLED_DECLARED) {
                    $add(self::SETTLED_BY_APPROVER_DECLARED, $settledAt, [
                        'category' => $r->unavailable_category,
                        'text' => $r->unavailable_text,
                    ]);
                    if ($r->unavailable_category === InvoiceVoids::CATEGORY_OTHER) {
                        $add(self::UNAVAILABLE_OTHER, $settledAt, [
                            'category' => $r->unavailable_category,
                            'text' => $r->unavailable_text,
                        ]);
                    }
                }
                if ($event !== null && $event->difference !== null) {
                    $intended = round((float)$r->intended_difference, 2);
                    $actual = round((float)$event->difference, 2);
                    if (abs($actual - $intended) > 0.004) {
                        $add(self::DIFFERENCE_DIFFERS, $event->occurred_at, [
                            'intended_difference' => $intended,
                            'actual_difference' => $actual,
                        ]);
                    }
                }
            } elseif (
                $r->status === InvoiceVoidRequestsTable::PENDING
                && $r->requested_at->addDays(VoidApprovals::WAIT_DAYS)->isPast()
            ) {
                $add(self::PENDING_LONG, $r->requested_at, [
                    'age_days' => (int)$r->requested_at->diffInDays(DateTime::now()),
                ]);
            }
        }
        $counts = array_fill_keys(self::KINDS, 0);
        foreach ($items as $item) {
            $counts[$item['kind']]++;
        }

        return ['counts' => $counts, 'items' => $items];
    }

    /**
     * Count of items to look at, for Operations (display only).
     */
    public static function count(int $propertyId, int $days = 30): int
    {
        return count(self::forProperty($propertyId, $days)['items']);
    }
}
