<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

/**
 * A person's pay period, submitted for approval (Time keeping T1, slice 3).
 * A row exists from the submit on; its totals are the snapshot taken then.
 * Written only by TimesheetsController, under a lock on the person's `users`
 * row and then this row, with a `timesheet_events` row in the same
 * transaction. Never deleted: a reopened period keeps its row.
 */
class TimesheetsTable extends Table
{
    public const SUBMITTED = 'submitted';
    public const APPROVED = 'approved';
    public const REOPENED = 'reopened';
    /** Derived (no row): nothing submitted yet. */
    public const OPEN = 'open';

    /** A submitted or approved period freezes its entries. */
    public const FROZEN = [self::SUBMITTED, self::APPROVED];

    public const STATUSES = [self::OPEN, self::SUBMITTED, self::APPROVED, self::REOPENED];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('timesheets');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
    }
}
