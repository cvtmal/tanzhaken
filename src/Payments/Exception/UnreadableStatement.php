<?php

declare(strict_types=1);

namespace App\Payments\Exception;

/**
 * The uploaded file cannot be used. The reason is the translation key suffix
 * (`payments.import.error.<reason>`); nothing was imported.
 */
final class UnreadableStatement extends \DomainException
{
    /** Not a camt file and not a CSV we can find date, amount and text columns in. */
    public const UNKNOWN_FORMAT = 'unknown_format';
    public const EMPTY = 'empty';
    public const TOO_LARGE = 'too_large';
    /** Broken XML, or XML with a DOCTYPE. */
    public const BROKEN = 'broken';

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct(trim($reason.' '.$detail));
    }
}
