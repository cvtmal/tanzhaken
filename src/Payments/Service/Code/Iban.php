<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

final class Iban
{
    /**
     * The electronic format (upper case, no spaces) of a valid IBAN; null when it is not one.
     */
    public static function normalise(string $input): ?string
    {
        throw new \LogicException('not built yet '.$input);
    }

    /** A Swiss or Liechtenstein QR-IBAN (institution id 30000-31999). */
    public static function isQrIban(string $iban): bool
    {
        throw new \LogicException('not built yet '.$iban);
    }

    /** Groups of four. */
    public static function format(string $iban): string
    {
        throw new \LogicException('not built yet '.$iban);
    }
}
