<?php

declare(strict_types=1);

namespace App\Payments\Exception;

/**
 * Unknown or another teacher's: answer 404.
 */
final class PaymentNotFound extends \DomainException
{
}
