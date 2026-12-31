<?php

declare(strict_types=1);

namespace App\Payments\Exception;

/**
 * A refused teacher action; the reason is the translation key suffix (`payments.refused.<reason>`).
 */
final class InvalidPaymentAction extends \DomainException
{
    /** The payment was credited or dismissed in the meantime. */
    public const ALREADY_DECIDED = 'already_decided';
    /** The enrollment, course or student is no longer active. */
    public const NOT_ACTIVE = 'not_active';
    /** There is no enabled payment profile. */
    public const NOT_SET_UP = 'not_set_up';
    /** The pass granted for the payment was voided or corrected by hand since. */
    public const GRANT_CHANGED = 'grant_changed';
    /** Lessons were added or used since the page was shown. */
    public const BALANCE_CHANGED = 'balance_changed';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
