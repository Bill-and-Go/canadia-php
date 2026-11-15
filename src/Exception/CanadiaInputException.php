<?php

declare(strict_types=1);

namespace BasilBook\Canadia\Exception;

/**
 * What was asked cannot be sent as it is; nothing was sent. `problem`: `format` (a QR is asked as
 * 'string' or 'image') or `amount` (a partial refund needs a whole amount above zero and its
 * currency). `CanadiaInputError` in the TypeScript.
 */
final class CanadiaInputException extends CanadiaException
{
    /** @param 'format'|'amount' $problem */
    public function __construct(public readonly string $problem, string $message)
    {
        parent::__construct($message);
    }
}
