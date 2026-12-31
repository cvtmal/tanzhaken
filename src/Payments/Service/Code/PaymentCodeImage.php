<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

/**
 * Draws a payment code: error correction M, quiet zone, and the Swiss cross for a QR-bill.
 */
final class PaymentCodeImage
{
    /** Inline SVG sized by CSS through its viewBox; no XML declaration, no inline style. */
    public function svg(PaymentCode $code): string
    {
        throw new \LogicException('not built yet '.$code->payload);
    }

    /** A PNG a student can save and open in a banking app; needs only ext-zlib. */
    public function png(PaymentCode $code): string
    {
        throw new \LogicException('not built yet '.$code->payload);
    }
}
