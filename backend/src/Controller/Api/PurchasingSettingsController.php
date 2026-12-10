<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;

/**
 * A property's purchasing setting (P15, approved by Alleth with HAG-14 item
 * 7b): whether a purchase order must be approved by someone other than the
 * people who prepared it. Only the Property Owner changes it, with a reason,
 * and every change is a `config_changes` row. With it off, an approver may
 * approve an order they prepared: the approved event then says
 * `self_approved` and shows in Activity. It is never silent.
 */
class PurchasingSettingsController extends AppController
{
    /**
     * GET /api/purchasing-settings (inventory.purchasing.view) → {purchasing_settings}.
     */
    public function view(): void
    {
        $this->request->allowMethod('get');
        $this->authorize(Permissions::INVENTORY_PURCHASING_VIEW);
        $this->respondWithSettings($this->requiredPropertyId());
    }

    /**
     * PUT /api/purchasing-settings {approval_required, reason, version?}
     * (inventory.purchasing.configure, with a reason). 422 when approval_required
     * isn't true or false; 400 when it already reads so; 409 when the version
     * is stale.
     */
    public function edit(): void
    {
        $this->request->allowMethod('put');
        $this->authorizeElevated(
            Permissions::INVENTORY_PURCHASING_CONFIGURE,
            'Only the Property Owner can change the purchasing approval setting.',
        );
        $propertyId = $this->requiredPropertyId();
        $data = (array)$this->request->getData();
        if (!array_key_exists('approval_required', $data)) {
            throw new BadRequestException('Nothing to change: send approval_required.');
        }
        $value = is_bool($data['approval_required']) ? $data['approval_required'] : filter_var(
            $data['approval_required'],
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE,
        );
        if ($value === null) {
            $this->response = $this->response->withStatus(422);
            $this->set('errors', ['approval_required' => ['Send true or false.']]);
            $this->viewBuilder()->setOption('serialize', ['errors']);

            return;
        }
        $version = $data['version'] ?? null;

        $settings = $this->fetchTable('PurchasingSettings');
        $settings->getConnection()->transactional(
            function () use ($settings, $propertyId, $value, $version): void {
                // The property is the lock: the row may not exist yet, and two
                // people saving at once must not both create one.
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
                $was = $row === null ? true : (bool)$row->approval_required;
                if ($was === $value) {
                    throw new BadRequestException('Nothing to change: it already reads like this.');
                }
                if ($row === null) {
                    $row = $settings->newEmptyEntity();
                    $row->set('property_id', $propertyId, ['guard' => false]);
                }
                $row->patch([
                    'approval_required' => $value,
                    'version' => $current === null ? 1 : $current + 1,
                ], ['guard' => false]);
                $settings->saveOrFail($row, $this->auditOptions() + ['atomic' => false]);
            },
        );
        $this->respondWithSettings($propertyId);
    }

    /**
     * Answer {purchasing_settings}.
     */
    private function respondWithSettings(int $propertyId): void
    {
        $row = $this->fetchTable('PurchasingSettings')->find()->where(['property_id' => $propertyId])->first();
        $this->set('purchasing_settings', [
            'approval_required' => $row === null ? true : (bool)$row->approval_required,
            'version' => $row === null ? null : (int)$row->version,
        ]);
        $this->viewBuilder()->setOption('serialize', ['purchasing_settings']);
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
