<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Model\Finance\DepositRefusedException;
use App\Model\Finance\DuplicateDepositException;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;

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
        $deposit->set('refundable', $deposits->refundable($deposit));

        $this->set('deposit', $deposit);
        $this->viewBuilder()->setOption('serialize', ['deposit']);
    }
}
