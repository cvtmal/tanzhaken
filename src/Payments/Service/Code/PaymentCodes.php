<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

use App\Payments\Entity\PassRequest;
use App\Payments\Entity\PaymentProfile;

/**
 * The payment code of a request: a Swiss QR-bill for a CH/LI account, else a GiroCode.
 */
final class PaymentCodes
{
    /**
     * @param string $studentLabel the public check-in label ("Anna M."), never the full name
     */
    public function forRequest(PaymentProfile $profile, PassRequest $request, string $studentLabel): PaymentCode
    {
        throw new \LogicException('not built yet '.$profile->getIban().$request->getReferenceNumber().$studentLabel);
    }
}
