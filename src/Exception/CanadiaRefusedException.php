<?php

declare(strict_types=1);

namespace BasilBook\Canadia\Exception;

/**
 * Canadia Bank's gateway refused a call: its reason, and the body code it answered with
 * (`canadiaCode`; `NONE` when it gave none, `NO_QR` / `NO_TOKEN` when a success came back without
 * what it should carry). Most refusals come back as HTTP 200 with the code in the body.
 * `CanadiaRefusedError` in the TypeScript.
 */
final class CanadiaRefusedException extends CanadiaException
{
    /**
     * @param 'unauthorized'|'invalid_request'|'duplicate'|'not_found'|'expired'|'deeplink'|'merchant_inactive'|'merchant_unknown'|'merchant_unauthorized'|'maintenance'|'unknown' $reason
     */
    public function __construct(public readonly string $reason, public readonly string $canadiaCode)
    {
        parent::__construct("Canadia Bank refused the request: {$reason} ({$canadiaCode})");
    }
}
