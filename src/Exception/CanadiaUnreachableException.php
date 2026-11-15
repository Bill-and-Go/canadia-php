<?php

declare(strict_types=1);

namespace BasilBook\Canadia\Exception;

/**
 * Canadia did not answer at all: no connection, a timeout, or no readable status (`status`: the
 * HTTP status, when there was one). Try again. `CanadiaUnreachableError` in the TypeScript.
 */
final class CanadiaUnreachableException extends CanadiaException
{
    public function __construct(public readonly ?int $status = null)
    {
        parent::__construct('Canadia Bank did not answer');
    }
}
