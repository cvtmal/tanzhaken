<?php

declare(strict_types=1);

namespace App\Payments\Service;

/**
 * The values of the payment settings, already validated and normalised by the form.
 */
final readonly class PaymentProfileData
{
    /**
     * @param int $amount cents
     */
    public function __construct(
        public string $holder,
        public string $street,
        public string $houseNumber,
        public string $postalCode,
        public string $town,
        public string $country,
        public string $iban,
        public string $currency,
        public int $lessons,
        public int $amount,
    ) {
    }
}
