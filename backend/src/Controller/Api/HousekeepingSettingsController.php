<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;

/**
 * A property's housekeeping setting (Rooms R1): whether a cleaned room waits
 * for an inspection before it is Ready. A Manager changes it, with a reason,
 * and every change is a `config_changes` row.
 */
class HousekeepingSettingsController extends AppController
{
    /**
     * GET /api/housekeeping-settings (rooms.housekeeping.view) → {housekeeping_settings}.
     */
    public function view(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::ROOMS_HOUSEKEEPING_VIEW);
        $this->respondWithSettings($this->requiredPropertyId());
    }

    /**
     * PUT /api/housekeeping-settings {inspection_required, reason, version?}
     * (settings.housekeeping.manage, a Manager, with a reason). 422 when
     * inspection_required isn't true or false; 400 when it already reads so;
     * 409 when the version is stale.
     */
    public function edit(): void
    {
        $this->request->allowMethod('put');
        $this->authorizeElevated(
            Permissions::SETTINGS_HOUSEKEEPING_MANAGE,
            'Only a Manager can change the housekeeping setting.',
        );
        $propertyId = $this->requiredPropertyId();
        $data = (array)$this->request->getData();
        if (!array_key_exists('inspection_required', $data)) {
            throw new BadRequestException('Nothing to change: send inspection_required.');
        }
        $value = is_bool($data['inspection_required']) ? $data['inspection_required'] : filter_var(
            $data['inspection_required'],
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE,
        );
        if ($value === null) {
            $this->response = $this->response->withStatus(422);
            $this->set('errors', ['inspection_required' => ['Send true or false.']]);
            $this->viewBuilder()->setOption('serialize', ['errors']);

            return;
        }
        $version = $data['version'] ?? null;

        $settings = $this->fetchTable('HousekeepingSettings');
        $settings->getConnection()->transactional(
            function () use ($settings, $propertyId, $value, $version): void {
                // The property is the lock: the row may not exist yet, and two
                // Managers saving at once must not both create one.
                $this->fetchTable('Properties')->find()->where(['Properties.id' => $propertyId])
                    ->epilog('FOR UPDATE')->firstOrFail();
                $row = $settings->find()->where(['property_id' => $propertyId])->first();
                $current = $row === null ? null : (int)$row->version;
                $stale = $current === null
                    ? $version !== null
                    : (!is_numeric($version) || (int)$version !== $current);
                if ($stale) {
                    throw new ConflictException('The setting was changed meanwhile: reload it and try again.');
                }
                $was = $row === null ? true : (bool)$row->inspection_required;
                if ($was === $value) {
                    throw new BadRequestException('Nothing to change: it already reads like this.');
                }
                if ($row === null) {
                    $row = $settings->newEmptyEntity();
                    $row->set('property_id', $propertyId, ['guard' => false]);
                }
                $row->patch([
                    'inspection_required' => $value,
                    'version' => $current === null ? 1 : $current + 1,
                ], ['guard' => false]);
                $settings->saveOrFail($row, $this->auditOptions() + ['atomic' => false]);
            },
        );
        $this->respondWithSettings($propertyId);
    }

    /**
     * Answer {housekeeping_settings}.
     */
    private function respondWithSettings(int $propertyId): void
    {
        $row = $this->fetchTable('HousekeepingSettings')->find()->where(['property_id' => $propertyId])->first();
        $this->set('housekeeping_settings', [
            'inspection_required' => $row === null ? true : (bool)$row->inspection_required,
            'version' => $row === null ? null : (int)$row->version,
        ]);
        $this->viewBuilder()->setOption('serialize', ['housekeeping_settings']);
    }

    /**
     * The property this request acts in; 400 without one.
     */
    private function requiredPropertyId(): int
    {
        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }

        return $propertyId;
    }
}
