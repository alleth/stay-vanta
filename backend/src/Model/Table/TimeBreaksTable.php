<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * A break inside a time entry (Time keeping T1). `paid` is the property's
 * policy when it was taken, kept as it was (K4). Never deleted: a corrected
 * break is voided (`voided_at`).
 */
class TimeBreaksTable extends Table
{
    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('time_breaks');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }
}
