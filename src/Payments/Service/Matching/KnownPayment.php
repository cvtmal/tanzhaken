<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Entity\BankPaymentStatus;

/**
 * A stored payment, to compare the lines of a file with.
 */
final readonly class KnownPayment
{
    public function __construct(
        public string $id,
        public \DateTimeImmutable $bookedOn,
        public int $amount,
        public string $currency,
        public ?string $payerName,
        public ?string $payerIban,
        public string $text,
        public ?string $bankReference,
        public string $fingerprint,
        public int $occurrence,
        public BankPaymentStatus $status,
        public string $format,
        /** Came and went: put aside because of a return. */
        public bool $isUndone = false,
    ) {
    }
}
