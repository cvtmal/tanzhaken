<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement;

use App\Payments\Service\Code\Iban;

/**
 * Finds valid IBANs in what a bank printed: grouped or not, with words before and after.
 */
final class IbanText
{
    private const MIN_LENGTH = 15;

    /**
     * @return list<string> electronic format, without repeats
     */
    public static function find(string $text): array
    {
        preg_match_all('/(?<![A-Za-z0-9])(?=([A-Z]{2}\d{2}(?: ?[A-Z0-9]){11,30}))/', $text, $matches);

        $found = [];
        foreach ($matches[1] as $candidate) {
            // Words may follow: only one length is right for the country and passes the check digits.
            for ($length = \strlen($candidate); $length >= self::MIN_LENGTH; --$length) {
                $isWhole = ' ' === ($candidate[$length] ?? ' ') || ' ' === $candidate[$length - 1];
                $iban = $isWhole ? Iban::normalise(substr($candidate, 0, $length)) : null;
                if (null !== $iban) {
                    $found[$iban] = true;
                    break;
                }
            }
        }

        return array_map(strval(...), array_keys($found));
    }
}
