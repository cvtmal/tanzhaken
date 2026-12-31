<?php

declare(strict_types=1);

namespace App\Payments\Entity;

/**
 * Why a payment was credited, from the strongest evidence to the weakest.
 */
enum MatchBasis: string
{
    /** Our own reference, check digits valid, amount exact. */
    case Reference = 'reference';
    /** An account that has paid for this one enrollment before. */
    case Payer = 'payer';
    /** The full name of one student only. */
    case Name = 'name';
    /** The teacher decided in the review list. */
    case Teacher = 'teacher';
}
