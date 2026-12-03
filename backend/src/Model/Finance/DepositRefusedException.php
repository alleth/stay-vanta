<?php
declare(strict_types=1);

namespace App\Model\Finance;

use RuntimeException;

/**
 * A deposit action a rule refuses: nothing changed, nothing recorded. Its
 * message is for the person asking.
 */
class DepositRefusedException extends RuntimeException
{
}
