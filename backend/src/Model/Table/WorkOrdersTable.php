<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;

/**
 * A repair or problem to fix, for a room or a common area (Rooms R2,
 * contract specs/rooms-housekeeping-contract.md): open → in progress → done,
 * or void; a done or void one can be reopened with a reason. It is the why
 * and who of a repair; it never changes a room's service status by itself
 * (H7). Written only by WorkOrdersController, under a lock on the room row (if
 * any) and then the work order row (H8), with a `work_order_events` row in the
 * same transaction. Never deleted.
 */
class WorkOrdersTable extends Table
{
    public const OPEN = 'open';
    public const IN_PROGRESS = 'in_progress';
    public const DONE = 'done';
    public const VOID = 'void';

    public const STATUSES = [self::OPEN, self::IN_PROGRESS, self::DONE, self::VOID];

    /** Still to be worked. */
    public const ACTIVE = [self::OPEN, self::IN_PROGRESS];

    public const LOW = 'low';
    public const NORMAL = 'normal';
    public const URGENT = 'urgent';

    public const PRIORITIES = [self::LOW, self::NORMAL, self::URGENT];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('work_orders');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }

    /**
     * Take a write lock on the property's room (H8: before the work order).
     * Null when the room isn't this property's.
     */
    public function lockRoom(int $roomId, int $propertyId): ?EntityInterface
    {
        return TableRegistry::getTableLocator()->get('Rooms')->find()
            ->where(['Rooms.id' => $roomId, 'Rooms.property_id' => $propertyId])
            ->epilog('FOR UPDATE')
            ->first();
    }

    /**
     * Active work orders by property: how many, and how many urgent.
     *
     * @return array{open: int, urgent: int}
     */
    public function attention(int $propertyId): array
    {
        $active = $this->find()->where(['property_id' => $propertyId, 'status IN' => self::ACTIVE]);

        return [
            'open' => (clone $active)->count(),
            'urgent' => (clone $active)->where(['priority' => self::URGENT])->count(),
        ];
    }
}
