<?php
declare(strict_types=1);

namespace App\Model\Finance;

use RuntimeException;

/**
 * The same deposit request arrived twice (same duplicate_request_key): the
 * second is refused and records nothing.
 */
class DuplicateDepositException extends RuntimeException
{
}
