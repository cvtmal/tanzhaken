<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

/**
 * What the QR symbol holds, plus the same facts for people who type the transfer.
 */
final readonly class PaymentCode
{
    /**
     * @param string      $payload            the exact text of the symbol
     * @param string      $iban               electronic format
     * @param int         $amount             cents
     * @param string      $reference          electronic format: `RF..TH............` or 27 digits
     * @param string      $formattedReference in the groups people read
     * @param string      $message            the unstructured text of the transfer
     * @param string|null $holderPlace        postal code and town as in the QR-bill; null for a GiroCode, which
     *                                        holds no address, so it must not be shown either
     */
    public function __construct(
        public CodeScheme $scheme,
        public string $payload,
        public string $holder,
        public string $iban,
        public int $amount,
        public string $currency,
        public string $reference,
        public string $formattedReference,
        public string $message,
        public ?string $holderPlace = null,
    ) {
    }
}
