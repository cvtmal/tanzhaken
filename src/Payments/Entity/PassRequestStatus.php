<?php

declare(strict_types=1);

namespace App\Payments\Entity;

/**
 * The life of one asked-for pass. A `Replaced` request (the price changed, or a payment was undone
 * while a newer request is open) can still be paid: a student may have kept its code.
 */
enum PassRequestStatus: string
{
    case Open = 'open';
    case Paid = 'paid';
    /** Settled without a bank payment: cash, or the teacher added the pass by hand. */
    case Settled = 'settled';
    case Replaced = 'replaced';
}
