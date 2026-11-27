<?php

declare(strict_types=1);

namespace BasilBook\Canadia;

/** What Canadia says about one payment, asked by your `externalId` (`CanadiaPayment` in `@bill-and-go/canadia`). */
final class CanadiaPayment
{
    public const PENDING = 'pending';
    public const PAID = 'paid';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';
    /** The QR's time ran out before anyone paid. */
    public const EXPIRED = 'expired';

    /**
     * @param self::PENDING|self::PAID|self::FAILED|self::CANCELLED|self::EXPIRED $status
     * @param string|null $refNumber Canadia's bank transaction id (`refNumber`): what a refund names. Null until it has one.
     * @param int|null    $amount    Minor units; null when Canadia gave no amount.
     * @param string|null $currency  Null when Canadia gave no amount.
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $refNumber,
        public readonly ?int $amount,
        public readonly ?string $currency,
    ) {
    }
}
