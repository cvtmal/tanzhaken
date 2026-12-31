<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Service\Statement\StatementLine;

/**
 * What makes two statement lines the same line. The bank's own id is left out: some exports of the
 * same account have it and others do not.
 */
final class Fingerprint
{
    public static function of(StatementLine $line): string
    {
        return hash('sha256', implode('|', [
            $line->bookedOn->format('Y-m-d'),
            (string) $line->amount,
            $line->currency,
            $line->payerIban ?? implode(' ', Words::of($line->payerName)),
            implode(' ', Words::of($line->text)),
            implode(' ', $line->references),
        ]));
    }
}
