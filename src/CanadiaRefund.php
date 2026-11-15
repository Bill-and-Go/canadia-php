<?php

declare(strict_types=1);

namespace BasilBook\Canadia;

/** A refund Canadia made: its own reference, and the money given back. */
final class CanadiaRefund
{
    /**
     * @param string   $refundRef Canadia's reference for the refund (`refundTrxnRef`).
     * @param int|null $amount    Minor units given back (`refundAmount`); null when Canadia gave none.
     * @param string   $currency  `refundCcy`, else the currency asked.
     * @param string   $at        Canadia's `refundTrxnDate`, as it sent it.
     */
    public function __construct(
        public readonly string $refundRef,
        public readonly ?int $amount,
        public readonly string $currency,
        public readonly string $at,
    ) {
    }
}
