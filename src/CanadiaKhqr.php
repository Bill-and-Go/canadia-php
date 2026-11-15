<?php

declare(strict_types=1);

namespace BasilBook\Canadia;

/** A KHQR made by Canadia for one amount: the string a bank app scans, and when it stops taking payment. */
final class CanadiaKhqr
{
    /**
     * @param string             $paymentId Canadia's `paymentId`, kept beside your `externalId`.
     * @param string             $qr        The KHQR text a screen draws as a QR code (`paymentQr`).
     * @param \DateTimeImmutable $expiresAt When the QR stops taking payment (`paymentTimeoutMillis`, read as epoch milliseconds).
     * @param string|null        $link      Canadia's hosted KHQR page for it (`paymentKHQRLink`), when it gave one.
     * @param string|null        $image     Asked with format 'image': the QR drawn from `qr`, as a `data:` URL (Canadia sends no picture).
     */
    public function __construct(
        public readonly string $paymentId,
        public readonly string $qr,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly ?string $link = null,
        public readonly ?string $image = null,
    ) {
    }
}
