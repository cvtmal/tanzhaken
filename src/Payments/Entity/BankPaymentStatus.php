<?php

declare(strict_types=1);

namespace App\Payments\Entity;

enum BankPaymentStatus: string
{
    case Credited = 'credited';
    case Review = 'review';
    /** The teacher looked at it and it credits nothing. */
    case Dismissed = 'dismissed';
}
