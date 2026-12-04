<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Model\BusinessTime;
use App\Model\Entity\Deposit;
use App\Model\Finance\DepositDateRules;
use App\Model\Finance\DepositRefusedException;
use App\Model\Finance\DuplicateDepositException;
use App\Model\Table\AccessEventsTable;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\I18n\Date;
use DateTimeImmutable;

/**
 * Deposits (Reservation Types phase 3). Taking one belongs to the
 * reservation (ReservationsController); giving money back is here.
 */
class DepositsController extends AppController
{
    /**
     * POST /api/deposits/{id}/refund {amount, method, transaction_reference?,
     * reason, refund_key} (finance.deposit.refund, a Manager, with a reason):
     * give back a retained deposit, or one recorded by mistake (held, in
     * full). Cash out today. A repeated refund_key is 409 and records
     * nothing. Returns {deposit} with what is still refundable.
     */
    public function refund(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::FINANCE_DEPOSIT_REFUND, 'Only a Manager can refund a deposit.');
        /** @var \App\Model\Table\DepositsTable $deposits */
        $deposits = $this->fetchTable('Deposits');
        $deposit = $this->scopeToProperty($deposits->find()->where(['Deposits.id' => $id]))->firstOrFail();

        $amount = $this->request->getData('amount');
        if (!is_numeric($amount)) {
            throw new BadRequestException('Enter the amount returned to the guest.');
        }
        $key = $this->request->getData('refund_key');
        if (!is_string($key) || $key === '' || strlen($key) > 64) {
            throw new BadRequestException('refund_key must be a string of up to 64 characters.');
        }
        $reference = $this->request->getData('transaction_reference');

        try {
            $deposit = $deposits->refund(
                $this->eventContext(),
                $deposit,
                (float)$amount,
                (string)$this->request->getData('method'),
                is_string($reference) ? $reference : null,
                $key,
            );
        } catch (DuplicateDepositException $e) {
            throw new ConflictException($e->getMessage());
        } catch (DepositRefusedException $e) {
            throw new BadRequestException($e->getMessage());
        }
        $this->respondWithDeposit($deposit);
    }

    /**
     * POST /api/deposits/{id}/void {reason} (finance.deposit.void, a Manager,
     * with a reason): cancel a wrong entry (G8). Only a held deposit with
     * nothing refunded, dated a day the property's rules still open; it then
     * counts on no day. 409 when already voided. Returns {deposit}.
     */
    public function void(int $id): void
    {
        $this->request->allowMethod('post');
        $this->authorizeElevated(Permissions::FINANCE_DEPOSIT_VOID, 'Only a Manager can void a deposit.');
        /** @var \App\Model\Table\DepositsTable $deposits */
        $deposits = $this->fetchTable('Deposits');
        $deposit = $this->scopeToProperty($deposits->find()->where(['Deposits.id' => $id]))->firstOrFail();

        try {
            $deposit = $deposits->void($this->eventContext(), $deposit);
        } catch (DuplicateDepositException $e) {
            throw new ConflictException($e->getMessage());
        } catch (DepositRefusedException $e) {
            throw new BadRequestException($e->getMessage());
        }
        $this->respondWithDeposit($deposit);
    }

    /**
     * GET /api/deposit-date-rules (settings.configuration.view): the
     * property's limits on earlier received dates, and the earliest day open
     * today.
     */
    public function dateRules(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::SETTINGS_CONFIGURATION_VIEW);
        $this->respondWithRules(DepositDateRules::of($this->requiredPropertyId()));
    }

    /**
     * PATCH /api/deposit-date-rules {max_days_back, previous_month_until_day,
     * reason} (settings.deposit_rule.manage, a Manager, with a reason): the
     * two limits (G4, G5), recorded in config_changes. 400 out of range or
     * unchanged.
     */
    public function updateDateRules(): void
    {
        $this->request->allowMethod('patch');
        $this->authorizeElevated(
            Permissions::SETTINGS_DEPOSIT_RULE_MANAGE,
            'Only a Manager can change the deposit date rules.',
        );
        $propertyId = $this->requiredPropertyId();
        $values = [];
        $limits = [
            'max_days_back' => DepositDateRules::LIMIT_MAX_DAYS_BACK,
            'previous_month_until_day' => DepositDateRules::LIMIT_PREVIOUS_MONTH_UNTIL_DAY,
        ];
        foreach ($limits as $field => $max) {
            $given = $this->request->getData($field);
            $value = is_bool($given) ? false : filter_var($given, FILTER_VALIDATE_INT);
            if ($value === false || $value < 0 || $value > $max) {
                throw new BadRequestException("{$field} must be a whole number from 0 to {$max}.");
            }
            $values[$field] = $value;
        }

        $rules = $this->fetchTable('DepositDateRules');
        $rules->getConnection()->transactional(function () use ($rules, $propertyId, $values): void {
            // The property is the lock: its rules row may not exist yet.
            $this->fetchTable('Properties')->find()->where(['Properties.id' => $propertyId])
                ->epilog('FOR UPDATE')->firstOrFail();
            // Checked here: saving an unchanged row never reaches the audit.
            $current = DepositDateRules::of($propertyId);
            if (
                $values['max_days_back'] === $current->maxDaysBack
                && $values['previous_month_until_day'] === $current->previousMonthUntilDay
            ) {
                throw new BadRequestException('Nothing to change: it already reads like this.');
            }
            $row = $rules->find()->where(['property_id' => $propertyId])->first();
            if ($row === null) {
                $row = $rules->newEmptyEntity();
                $row->set('property_id', $propertyId, ['guard' => false]);
            }
            $row->patch($values, ['guard' => false]);
            $rules->saveOrFail($row, $this->auditOptions() + ['atomic' => false]);
        });
        $this->respondWithRules(DepositDateRules::of($propertyId));
    }

    /**
     * GET /api/deposit-date-check?date=YYYY-MM-DD (finance.deposit.record):
     * whether the caller may enter a deposit for that day, why not, and, for
     * someone who may backdate, the collections exports already made that
     * cover it (G7): a downloaded file is never changed.
     */
    public function dateCheck(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::FINANCE_DEPOSIT_RECORD, 'You can\'t take deposits.');
        $propertyId = $this->requiredPropertyId();
        $value = (string)$this->request->getQuery('date');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new BadRequestException('Choose a date (YYYY-MM-DD).');
        }
        $today = BusinessTime::today();
        $day = new Date($value);
        $backdated = $day < $today;
        $mayBackdate = $this->can(Permissions::FINANCE_DEPOSIT_BACKDATE);
        $refusal = DepositDateRules::of($propertyId)->refusal($day, $today);
        if ($backdated && !$mayBackdate) {
            $refusal = 'Only a Manager can enter a deposit received on an earlier day.';
        }

        $this->set('deposit_date', [
            'date' => $value,
            'backdated' => $backdated,
            'allowed' => $refusal === null,
            'refusal' => $refusal,
            'exports' => $backdated && $mayBackdate ? $this->exportsCovering($propertyId, $value) : [],
        ]);
        $this->viewBuilder()->setOption('serialize', ['deposit_date']);
    }

    /**
     * Collections exports of this property whose range covers `$day`, newest
     * first.
     *
     * @return list<array{exported_at: mixed, exported_by: string|null, from: string, to: string}>
     */
    private function exportsCovering(int $propertyId, string $day): array
    {
        $events = $this->fetchTable('AccessEvents')->find()->where([
            'property_id' => $propertyId,
            'event_type' => AccessEventsTable::DATA_EXPORTED,
            // A file made before the day began can't hold it.
            'occurred_at >=' => BusinessTime::startOf($day),
        ])->orderBy(['id' => 'DESC'])->all();
        $covering = [];
        foreach ($events as $e) {
            $changes = (array)$e->changes;
            if (($changes['dataset'] ?? null) === 'collections' && $changes['from'] <= $day && $changes['to'] >= $day) {
                $covering[] = $e;
            }
        }
        $actorIds = array_values(array_unique(array_filter(array_map(fn($e) => $e->actor_id, $covering))));
        $names = $actorIds === [] ? [] : $this->fetchTable('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();

        return array_map(fn($e) => [
            'exported_at' => $e->occurred_at,
            'exported_by' => $e->actor_id !== null ? ($names[$e->actor_id] ?? null) : null,
            'from' => $e->changes['from'],
            'to' => $e->changes['to'],
        ], $covering);
    }

    /**
     * The request's property; 400 without one.
     */
    private function requiredPropertyId(): int
    {
        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }

        return $propertyId;
    }

    /**
     * Answer {deposit} as every response shows one.
     */
    private function respondWithDeposit(Deposit $deposit): void
    {
        /** @var \App\Model\Table\DepositsTable $deposits */
        $deposits = $this->fetchTable('Deposits');
        $deposits->describe($deposit, DepositDateRules::of((int)$deposit->property_id));
        $this->set('deposit', $deposit);
        $this->viewBuilder()->setOption('serialize', ['deposit']);
    }

    /**
     * Answer {deposit_date_rules}.
     */
    private function respondWithRules(DepositDateRules $rules): void
    {
        $this->set('deposit_date_rules', $rules->toArray(BusinessTime::today()));
        $this->viewBuilder()->setOption('serialize', ['deposit_date_rules']);
    }
}
