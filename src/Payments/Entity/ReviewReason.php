<?php

declare(strict_types=1);

namespace App\Payments\Entity;

/**
 * Why a payment waits for the teacher. The value is the translation key suffix.
 */
enum ReviewReason: string
{
    case NoReference = 'no_reference';
    case Ambiguous = 'ambiguous';
    case AmountDiffers = 'amount_differs';
    case PaidTwice = 'paid_twice';
    /** A pass was added by hand after the code was shown; the money may be for that pass. */
    case PassAddedByHand = 'pass_added_by_hand';
    case UnknownReference = 'unknown_reference';
    /** The date lies in the future: the money may not have arrived. */
    case NotBookedYet = 'not_booked_yet';
    /** The file marks it in a way that may mean the money has not arrived. */
    case NotCertain = 'not_certain';
    case NotActive = 'not_active';
    /** The bank took a credited payment back. */
    case Returned = 'returned';
    /** The teacher took a credit back. */
    case Undone = 'undone';
}
