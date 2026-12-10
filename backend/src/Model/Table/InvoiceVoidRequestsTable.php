<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\InvoiceVoidRequest;
use Cake\ORM\Table;

/**
 * Requests to void a settled invoice (Void & Reissue, VR1; contract
 * specs/void-reissue-contract.md draft 3). A row changes only through
 * App\Model\Finance\InvoiceVoids and InvoicesTable::voidAndReplace(), each
 * with its invoice_events row in the same transaction (VN16). At most one
 * request per invoice is pending: `open_flag` is 1 while pending and null
 * after, and the unique index on (invoice_id, open_flag) allows one of the
 * first and any number of the second.
 *
 * @method \App\Model\Entity\InvoiceVoidRequest get(mixed $primaryKey, array $options = [])
 */
class InvoiceVoidRequestsTable extends Table
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const WITHDRAWN = 'withdrawn';

    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED, self::WITHDRAWN];

    /**
     * @param array<string, mixed> $config Table config.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('invoice_void_requests');
        $this->setPrimaryKey('id');
        $this->addBehavior('Timestamp');
        $this->setEntityClass(InvoiceVoidRequest::class);
    }
}
