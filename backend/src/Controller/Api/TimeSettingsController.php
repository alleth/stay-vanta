<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use App\Model\BusinessTime;
use App\Model\Table\PayPeriodSchedulesTable;
use App\Time\PayPeriods;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;

/**
 * A property's time-keeping settings (Time keeping T1, slice 1): its break
 * settings and its pay-period schedule, set by a Manager in Settings.
 */
class TimeSettingsController extends AppController
{
    /** The most periods one request lists. */
    private const MAX_PERIODS = 24;

    /**
     * GET /api/time-settings (settings.payroll.view) → {time_settings}.
     */
    public function view(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::SETTINGS_PAYROLL_VIEW);
        $this->respondWithSettings($this->requiredPropertyId());
    }

    /**
     * PUT /api/time-settings {breaks_enabled?, breaks_paid?, pay_period?, reason, version?}
     * (settings.payroll.edit, a Manager, with a reason), recorded in
     * config_changes. Breaks change at once; a pay period starts with the next
     * period (a new schedule row, K3). 400 when nothing changes; 409 when the
     * version is stale.
     */
    public function edit(): void
    {
        $this->request->allowMethod('put');
        $this->authorizeElevated(Permissions::SETTINGS_PAYROLL_EDIT, 'Only a Manager can change the time settings.');
        $propertyId = $this->requiredPropertyId();
        $data = (array)$this->request->getData();

        $breaks = [];
        foreach (['breaks_enabled', 'breaks_paid'] as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $value = is_bool($data[$field]) ? $data[$field] : filter_var(
                $data[$field],
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE,
            );
            if ($value === null) {
                $this->validationFailed([$field => ['Send true or false.']]);

                return;
            }
            $breaks[$field] = $value;
        }
        $schedule = null;
        if (array_key_exists('pay_period', $data)) {
            [$schedule, $errors] = $this->parseSchedule($data['pay_period']);
            if ($errors !== []) {
                $this->validationFailed(['pay_period' => $errors]);

                return;
            }
        }
        if ($breaks === [] && $schedule === null) {
            throw new BadRequestException('Nothing to change: send breaks_enabled, breaks_paid or pay_period.');
        }
        $version = $data['version'] ?? null;

        $settings = $this->fetchTable('TimeSettings');
        $settings->getConnection()->transactional(
            function () use ($settings, $propertyId, $breaks, $schedule, $version): void {
                // The property is the lock: the settings row may not exist yet,
                // and two Managers saving at once must not both create one.
                $this->fetchTable('Properties')->find()->where(['Properties.id' => $propertyId])
                    ->epilog('FOR UPDATE')->firstOrFail();
                $row = $settings->find()->where(['property_id' => $propertyId])->first();
                $current = $row === null ? null : (int)$row->version;
                $stale = $current === null
                    ? $version !== null
                    : (!is_numeric($version) || (int)$version !== $current);
                if ($stale) {
                    throw new ConflictException(
                        'The settings were changed meanwhile: reload them and try again.',
                    );
                }

                $changed = false;
                $enabled = $breaks['breaks_enabled'] ?? ($row === null ? false : (bool)$row->breaks_enabled);
                $paid = $breaks['breaks_paid'] ?? ($row === null ? false : (bool)$row->breaks_paid);
                $breaksChanged = $row === null
                    ? ($enabled || $paid)
                    : ($enabled !== (bool)$row->breaks_enabled || $paid !== (bool)$row->breaks_paid);
                if ($breaksChanged) {
                    if ($row === null) {
                        $row = $settings->newEmptyEntity();
                        $row->set('property_id', $propertyId, ['guard' => false]);
                    }
                    $row->patch([
                        'breaks_enabled' => $enabled,
                        'breaks_paid' => $paid,
                        'version' => $current === null ? 1 : $current + 1,
                    ], ['guard' => false]);
                    $settings->saveOrFail($row, $this->auditOptions() + ['atomic' => false]);
                    $changed = true;
                }

                if ($schedule !== null) {
                    $today = BusinessTime::todayString();
                    $periods = PayPeriods::of($propertyId);
                    $willApply = $periods->pending($today) ?? $periods->inForce($today);
                    if ($willApply === null || !PayPeriods::same($willApply, $schedule)) {
                        $schedules = $this->fetchTable('PayPeriodSchedules');
                        $entity = $schedules->newEmptyEntity();
                        $entity->patch(PayPeriods::shape($schedule) + [
                            'property_id' => $propertyId,
                            'effective_from' => $periods->nextStart($today),
                            'created_by' => $this->eventContext()->actorId,
                        ], ['guard' => false]);
                        $schedules->saveOrFail($entity, $this->auditOptions() + ['atomic' => false]);
                        $changed = true;
                    }
                }

                if (!$changed) {
                    throw new BadRequestException('Nothing to change: it already reads like this.');
                }
            },
        );
        $this->respondWithSettings($propertyId);
    }

    /**
     * GET /api/pay-periods[?from=YYYY-MM-DD&to=YYYY-MM-DD] (staff.time.view) →
     * {configured, periods}: the periods the schedule cuts over the range (the
     * period holding today when none is given). At most 24 periods; 400 when
     * wider. Nothing is listed until a Manager sets a schedule.
     */
    public function periods(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::STAFF_TIME_VIEW);
        $propertyId = $this->requiredPropertyId();
        $today = BusinessTime::todayString();
        $from = $this->dateParam('from') ?? $today;
        $to = $this->dateParam('to') ?? $from;
        if ($to < $from) {
            throw new BadRequestException('to must not be before from.');
        }
        $periods = PayPeriods::of($propertyId);
        $list = $periods->between($from, $to, self::MAX_PERIODS);
        if (count($list) > self::MAX_PERIODS) {
            throw new BadRequestException('That range holds more than ' . self::MAX_PERIODS . ' pay periods.');
        }

        $this->set(['configured' => $periods->configured(), 'periods' => $list]);
        $this->viewBuilder()->setOption('serialize', ['configured', 'periods']);
    }

    /**
     * A valid pay_period body as a schedule, or what is wrong with it.
     *
     * @return array{0: array<string, mixed>|null, 1: list<string>}
     */
    private function parseSchedule(mixed $given): array
    {
        if (!is_array($given)) {
            return [null, ['Send the pay period as an object.']];
        }
        $type = $given['type'] ?? null;
        if (!is_string($type) || !in_array($type, PayPeriodSchedulesTable::TYPES, true)) {
            return [null, ['type must be one of ' . implode(', ', PayPeriodSchedulesTable::TYPES) . '.']];
        }
        $whole = function (string $field, int $min, int $max) use ($given): ?int {
            $value = $given[$field] ?? null;
            $number = is_bool($value) || $value === null ? false : filter_var($value, FILTER_VALIDATE_INT);

            return $number !== false && $number >= $min && $number <= $max ? $number : null;
        };
        $schedule = ['period_type' => $type, 'cutoff_1' => null, 'cutoff_2' => null, 'week_start' => null,
            'anchor_date' => null];
        $errors = [];
        if (in_array($type, ['semi_monthly', 'monthly'], true)) {
            $schedule['cutoff_1'] = $whole('cutoff_1', 1, 31);
            if ($schedule['cutoff_1'] === null) {
                $errors[] = 'cutoff_1 must be a day from 1 to 31 (31 is the last day of the month).';
            }
        }
        if ($type === 'semi_monthly') {
            $schedule['cutoff_2'] = $whole('cutoff_2', 1, 31);
            if ($schedule['cutoff_2'] === null) {
                $errors[] = 'cutoff_2 must be a day from 1 to 31 (31 is the last day of the month).';
            } elseif ($schedule['cutoff_1'] !== null && $schedule['cutoff_1'] >= $schedule['cutoff_2']) {
                $errors[] = 'cutoff_1 must be before cutoff_2.';
            }
        }
        if ($type === 'weekly') {
            $schedule['week_start'] = $whole('week_start', 0, 6);
            if ($schedule['week_start'] === null) {
                $errors[] = 'week_start must be a day from 0 (Sunday) to 6 (Saturday).';
            }
        }
        if ($type === 'biweekly') {
            $anchor = $given['anchor_date'] ?? null;
            $valid = is_string($anchor) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $anchor) === 1
                && date_create_immutable($anchor) !== false
                && date_create_immutable($anchor)->format('Y-m-d') === $anchor;
            if (!$valid) {
                $errors[] = 'anchor_date must be the first day of a period, as YYYY-MM-DD.';
            } else {
                $schedule['anchor_date'] = $anchor;
            }
        }

        return [$errors === [] ? $schedule : null, $errors];
    }

    /**
     * A `YYYY-MM-DD` query parameter, or null when absent.
     *
     * @throws \Cake\Http\Exception\BadRequestException When present but malformed.
     */
    private function dateParam(string $name): ?string
    {
        $value = $this->request->getQuery($name);
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            throw new BadRequestException("{$name} must be a YYYY-MM-DD date.");
        }

        return $value;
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
     * Answer {time_settings}: breaks, the schedule in force and a later one.
     */
    private function respondWithSettings(int $propertyId): void
    {
        $row = $this->fetchTable('TimeSettings')->find()->where(['property_id' => $propertyId])->first();
        $periods = PayPeriods::of($propertyId);
        $today = BusinessTime::todayString();
        $shown = function (?array $schedule): ?array {
            if ($schedule === null) {
                return null;
            }
            $shape = PayPeriods::shape($schedule);
            $type = $shape['period_type'];
            unset($shape['period_type']);

            return ['type' => $type] + $shape + ['effective_from' => $schedule['effective_from'] ?? null];
        };
        $inForceRow = $periods->inForce($today);
        $pendingRow = $periods->pending($today);
        // A change back to the schedule already in force is no change to show.
        if ($inForceRow !== null && $pendingRow !== null && PayPeriods::same($inForceRow, $pendingRow)) {
            $pendingRow = null;
        }
        $inForce = $shown($inForceRow);
        $pending = $shown($pendingRow);

        $this->set('time_settings', [
            'timezone' => BusinessTime::timezone(),
            'breaks_enabled' => $row === null ? false : (bool)$row->breaks_enabled,
            'breaks_paid' => $row === null ? false : (bool)$row->breaks_paid,
            'version' => $row === null ? null : (int)$row->version,
            'pay_period' => $inForce,
            'pending_pay_period' => $pending,
        ]);
        $this->viewBuilder()->setOption('serialize', ['time_settings']);
    }

    /**
     * Answer 422 with what is wrong.
     *
     * @param array<string, mixed> $errors Field => messages.
     */
    private function validationFailed(array $errors): void
    {
        $this->response = $this->response->withStatus(422);
        $this->set('errors', $errors);
        $this->viewBuilder()->setOption('serialize', ['errors']);
    }
}
