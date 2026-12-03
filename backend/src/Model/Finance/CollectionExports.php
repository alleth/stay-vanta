<?php
declare(strict_types=1);

namespace App\Model\Finance;

use App\Model\BusinessTime;
use App\Model\Table\AccessEventsTable;
use Cake\ORM\TableRegistry;

/**
 * Collections files already downloaded (G7): a deposit entered or voided for a
 * day such a file covers changes that day after the fact, and the file stays
 * as it was. Read from the `data_exported` access events.
 */
class CollectionExports
{
    /**
     * Collections exports of this property whose range covers `$day`
     * (Y-m-d, a hotel day), newest first.
     *
     * @return list<array{exported_at: mixed, exported_by: string|null, from: string, to: string}>
     */
    public static function covering(int $propertyId, string $day): array
    {
        $locator = TableRegistry::getTableLocator();
        $events = $locator->get('AccessEvents')->find()->where([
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
        $names = $actorIds === [] ? [] : $locator->get('Users')->find()
            ->select(['id', 'name'])->where(['id IN' => $actorIds])->all()->combine('id', 'name')->toArray();

        return array_map(fn($e) => [
            'exported_at' => $e->occurred_at,
            'exported_by' => $e->actor_id !== null ? ($names[$e->actor_id] ?? null) : null,
            'from' => $e->changes['from'],
            'to' => $e->changes['to'],
        ], $covering);
    }
}
