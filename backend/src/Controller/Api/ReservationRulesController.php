<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Model\ReservationRules;
use Cake\Http\Exception\BadRequestException;

/**
 * Each property's rules for holding a booking (Reservation Types phase 4).
 */
class ReservationRulesController extends AppController
{
    /**
     * GET /api/reservation-rules (front_desk.reservation.view: the booking
     * form shows the latest time allowed). No names of who changed them.
     */
    public function view(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::FRONT_DESK_RESERVATION_VIEW);
        $this->respondWithRules($this->requiredPropertyId());
    }

    /**
     * PATCH /api/reservation-rules {hold_latest_days_before, hold_latest_time,
     * reason} (settings.reservation_rule.manage, a Manager, with a reason),
     * recorded in config_changes. 400 out of range or unchanged. Holds already
     * saved stay as they are.
     */
    public function edit(): void
    {
        $this->request->allowMethod('patch');
        $this->authorizeElevated(
            Permissions::SETTINGS_RESERVATION_RULE_MANAGE,
            'Only a Manager can change the reservation rules.',
        );
        $propertyId = $this->requiredPropertyId();
        $given = $this->request->getData('hold_latest_days_before');
        $days = is_bool($given) ? false : filter_var($given, FILTER_VALIDATE_INT);
        $max = ReservationRules::LIMIT_HOLD_LATEST_DAYS_BEFORE;
        if ($days === false || $days < 0 || $days > $max) {
            throw new BadRequestException("hold_latest_days_before must be a whole number from 0 to {$max}.");
        }
        $time = $this->request->getData('hold_latest_time');
        if (!is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            throw new BadRequestException('hold_latest_time must be a time as HH:MM.');
        }

        $rules = $this->fetchTable('ReservationRules');
        $rules->getConnection()->transactional(function () use ($rules, $propertyId, $days, $time): void {
            // The property is the lock: its rules row may not exist yet.
            $this->fetchTable('Properties')->find()->where(['Properties.id' => $propertyId])
                ->epilog('FOR UPDATE')->firstOrFail();
            // Checked here: saving an unchanged row never reaches the audit.
            $current = ReservationRules::of($propertyId);
            if ($days === $current->holdLatestDaysBefore && $time === $current->holdLatestTime) {
                throw new BadRequestException('Nothing to change: it already reads like this.');
            }
            $row = $rules->find()->where(['property_id' => $propertyId])->first();
            if ($row === null) {
                $row = $rules->newEmptyEntity();
                $row->set('property_id', $propertyId, ['guard' => false]);
            }
            $row->patch(['hold_latest_days_before' => $days, 'hold_latest_time' => $time], ['guard' => false]);
            $rules->saveOrFail($row, $this->auditOptions() + ['atomic' => false]);
        });
        $this->respondWithRules($propertyId);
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
     * Answer {reservation_rules}.
     */
    private function respondWithRules(int $propertyId): void
    {
        $this->set('reservation_rules', ReservationRules::of($propertyId)->toArray());
        $this->viewBuilder()->setOption('serialize', ['reservation_rules']);
    }
}
