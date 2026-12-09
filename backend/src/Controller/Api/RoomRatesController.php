<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Auth\Permissions;
use Cake\Http\Exception\BadRequestException;

/**
 * Room rates. A rate may target a specific room (room_id) or apply
 * property-wide (room_id null). Pricing is owner/admin territory — receptionists
 * read rates but don't create or edit them.
 */
class RoomRatesController extends AppController
{
    /**
     * GET /api/room-rates[?room_id=NN]
     */
    public function index(): void
    {
        $this->authorize(Permissions::SETTINGS_CONFIGURATION_VIEW);
        $rates = $this->fetchTable('RoomRates');
        $query = $this->scopeToProperty(
            $rates->find()->contain(['Rooms'])->orderBy(['RoomRates.id' => 'ASC']),
        );

        $roomId = $this->request->getQuery('room_id');
        if ($roomId !== null) {
            $query->where(['RoomRates.room_id IS' => (int)$roomId]);
        }

        $this->set('roomRates', $query->all());
        $this->viewBuilder()->setOption('serialize', ['roomRates']);
    }

    /**
     * POST /api/room-rates
     */
    public function add(): void
    {
        $this->request->allowMethod('post');

        $this->authorize(Permissions::SETTINGS_ROOM_RATE_MANAGE, 'Only Managers may add rates.');

        $propertyId = $this->effectivePropertyId();
        if ($propertyId === null) {
            throw new BadRequestException('property_id is required.');
        }

        $rates = $this->fetchTable('RoomRates');
        $rate = $rates->newEntity([
            'property_id' => $propertyId,
            'room_id' => $this->ownReference('Rooms', 'room_id', $propertyId, 'The selected room was not found.'),
            'description' => $this->request->getData('description'),
            'base_rate' => $this->request->getData('base_rate'),
        ]);

        if (!$rates->save($rate, $this->auditOptions())) {
            $this->response = $this->response->withStatus(422);
            $this->set('errors', $rate->getErrors());
            $this->viewBuilder()->setOption('serialize', ['errors']);

            return;
        }

        $this->response = $this->response->withStatus(201);
        $this->set('roomRate', $rate);
        $this->viewBuilder()->setOption('serialize', ['roomRate']);
    }

    /**
     * PATCH/PUT /api/room-rates/{id} — fix a mistyped description, target room, or rate.
     */
    public function edit(int $id): void
    {
        $this->request->allowMethod(['patch', 'put', 'post']);

        $this->authorize(Permissions::SETTINGS_ROOM_RATE_MANAGE, 'Only Managers may edit rates.');

        $rates = $this->fetchTable('RoomRates');
        $rate = $this->scopeToProperty($rates->find()->where(['RoomRates.id' => $id]))->firstOrFail();

        // room_id may be intentionally set to null ("all rooms").
        $roomId = $this->ownReference('Rooms', 'room_id', (int)$rate->property_id, 'The selected room was not found.');
        $rates->patchEntity($rate, [
            'description' => $this->request->getData('description'),
            'base_rate' => $this->request->getData('base_rate'),
            'room_id' => $roomId,
        ], ['accessibleFields' => ['property_id' => false]]);

        if (!$rates->save($rate, $this->auditOptions(true))) {
            $this->response = $this->response->withStatus(422);
            $this->set('errors', $rate->getErrors());
            $this->viewBuilder()->setOption('serialize', ['errors']);

            return;
        }

        $this->set('roomRate', $rate);
        $this->viewBuilder()->setOption('serialize', ['roomRate']);
    }
}
