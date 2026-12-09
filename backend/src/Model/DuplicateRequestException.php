<?php
declare(strict_types=1);

namespace App\Model;

use RuntimeException;
use Throwable;

/**
 * A request whose key was already used (UI-016): what it asked for happened
 * once, and this repeat records nothing. Answered as 409.
 */
class DuplicateRequestException extends RuntimeException
{
    /**
     * Whether a failed save was the unique request key refusing a second,
     * simultaneous copy of a request.
     */
    public static function isKeyClash(Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, '_request_key')
            && (str_contains($message, 'Duplicate entry') || str_contains($message, 'UNIQUE constraint'));
    }
}
