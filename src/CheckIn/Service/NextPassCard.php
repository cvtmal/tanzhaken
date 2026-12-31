<?php

declare(strict_types=1);

namespace App\CheckIn\Service;

use App\Payments\Service\Code\PaymentCode;
use App\Payments\Service\PassOffer;

/**
 * The payment card of the result page: the next pass and its code, drawn already.
 */
final readonly class NextPassCard
{
    public function __construct(
        public PassOffer $offer,
        public PaymentCode $code,
        public string $codeSvg,
    ) {
    }
}
