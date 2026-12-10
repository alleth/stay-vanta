<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

/**
 * A request to void a settled invoice (Void & Reissue). Written only through
 * InvoiceVoids and InvoicesTable::voidAndReplace(); nothing is mass-assignable.
 *
 * @property int $id
 * @property int $property_id
 * @property int $invoice_id
 * @property int $requested_by
 * @property \Cake\I18n\DateTime $requested_at
 * @property string $reason
 * @property string $intended_total
 * @property string $intended_difference
 * @property string $status pending | approved | rejected | withdrawn
 * @property int|null $open_flag 1 while pending, null after
 * @property int|null $decided_by
 * @property \Cake\I18n\DateTime|null $decided_at
 * @property string|null $approval_basis
 * @property string|null $decision_reason
 * @property int|null $replacement_invoice_id
 * @property int $version
 */
class InvoiceVoidRequest extends Entity
{
    protected array $_accessible = [];
}
