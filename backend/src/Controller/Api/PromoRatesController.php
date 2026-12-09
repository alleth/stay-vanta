<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use Cake\Http\Exception\BadRequestException;
use InvalidArgumentException;

/**
 * Promo rates — per-OTA rate multipliers the admin configures per booking
 * source, optionally per room. Adding/editing a promo rate takes a typed
 * `source_name` and resolves-or-creates the underlying `booking_sources` row
 * by name (BookingSourcesTable::resolveOrCreate) — there's no separate "add
 * a source first" step; typing a new name here is what registers it, and it
 * immediately shows up on the New Reservation form's Source dropdown. The
 * promo nightly price is the room's original rate × the multiplier; the New
 * Reservation form auto-fills from these. Receptionists read them but only
 * owners/admins create, edit, or delete them.
 */
class PromoRatesController extends AppController
{
    /**
     * GET /api/promo-rates[?source=agoda]
     */
    public function index(): void
    {
        $this->authorize(Permissions::SETTINGS_CONFIGURATION_VIEW);
        $promoRates = $this->fetchTable('PromoRates');
        $query = $this->scopeToProperty(
            $promoRates->find()->contain(['Rooms'])
                ->orderBy(['PromoRates.source' => 'ASC', 'PromoRates.room_id' => 'ASC']),
        );

        $source = $this->request->getQuery('source');
        if ($source !== null) {
            $query->where(['PromoRates.source' => $source]);
        }

        $this->set('promoRates', $query->all());
        $this->viewBuilder()->setOption('serialize', ['promoRates']);
    }

    /**
     * POST /api/promo-rates
     */
    public function add(): void
    {
        $this->request->allowMethod('post');

        $this->authorize(Permissions::SETTINGS_PROMO_RATE_MANAGE, 'Only Managers may add promo rates.');

        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }

        // Checked before the source, which may register a new booking source.
        $roomId = $this->ownReference('Rooms', 'room_id', $propertyId, 'The selected room was not found.');
        $source = $this->resolveSource($propertyId, (string)$this->request->getData('source_name'));

        $promoRates = $this->fetchTable('PromoRates');
        $rate = $promoRates->newEntity([
            'property_id' => $propertyId,
            'room_id' => $roomId,
            'source' => $source,
            'multiplier' => $this->request->getData('multiplier'),
        ]);

        if (!$promoRates->save($rate, $this->auditOptions())) {
            $this->response = $this->response->withStatus(422);
            $this->set('errors', $rate->getErrors());
            $this->viewBuilder()->setOption('serialize', ['errors']);

            return;
        }

        $this->response = $this->response->withStatus(201);
        $this->set('promoRate', $rate);
        $this->viewBuilder()->setOption('serialize', ['promoRate']);
    }

    /**
     * PATCH/PUT /api/promo-rates/{id} — fix the source, target room, or multiplier.
     */
    public function edit(int $id): void
    {
        $this->request->allowMethod(['patch', 'put', 'post']);

        $this->authorize(Permissions::SETTINGS_PROMO_RATE_MANAGE, 'Only Managers may edit promo rates.');

        $promoRates = $this->fetchTable('PromoRates');
        $rate = $this->scopeToProperty($promoRates->find()->where(['PromoRates.id' => $id]))->firstOrFail();

        // room_id may be intentionally set to null ("all rooms").
        $roomId = $this->ownReference('Rooms', 'room_id', (int)$rate->property_id, 'The selected room was not found.');
        $source = $this->resolveSource((int)$rate->property_id, (string)$this->request->getData('source_name'));

        $promoRates->patchEntity($rate, [
            'source' => $source,
            'multiplier' => $this->request->getData('multiplier'),
            'room_id' => $roomId,
        ], ['accessibleFields' => ['property_id' => false]]);

        if (!$promoRates->save($rate, $this->auditOptions(true))) {
            $this->response = $this->response->withStatus(422);
            $this->set('errors', $rate->getErrors());
            $this->viewBuilder()->setOption('serialize', ['errors']);

            return;
        }

        $this->set('promoRate', $rate);
        $this->viewBuilder()->setOption('serialize', ['promoRate']);
    }

    /**
     * DELETE /api/promo-rates/{id}
     */
    public function delete(int $id): void
    {
        $this->request->allowMethod('delete');

        $this->authorize(Permissions::SETTINGS_PROMO_RATE_MANAGE, 'Only Managers may delete promo rates.');

        $promoRates = $this->fetchTable('PromoRates');
        $rate = $this->scopeToProperty($promoRates->find()->where(['PromoRates.id' => $id]))->firstOrFail();

        // Soft delete with a reason (step 9).
        $this->softDelete($promoRates, $rate);

        $this->set('deleted', true);
        $this->viewBuilder()->setOption('serialize', ['deleted']);
    }

    /**
     * Resolve a typed source name to its code, creating the underlying
     * `booking_sources` row if it's new (BookingSourcesTable::resolveOrCreate).
     */
    private function resolveSource(int $propertyId, string $sourceName): string
    {
        try {
            return $this->fetchTable('BookingSources')
                ->resolveOrCreate($propertyId, $sourceName, $this->eventContext());
        } catch (InvalidArgumentException $e) {
            throw new BadRequestException($e->getMessage());
        }
    }
}
