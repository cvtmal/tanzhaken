<?php

declare(strict_types=1);

namespace App\CheckIn\Service;

use App\Account\Entity\Teacher;
use App\Payments\Service\Code\PaymentCodeImage;
use App\Payments\Service\PassRenewals;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Asks Payments for the next pass after a check-in. The check-in is already recorded, and paying is
 * an extra: whatever goes wrong here is logged and the student sees the page without the card.
 */
final class NextPass
{
    public function __construct(
        private readonly PassRenewals $renewals,
        private readonly PaymentCodeImage $image,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function cardFor(Teacher $teacher, Uuid $enrollmentId, int $balance): ?NextPassCard
    {
        if ($balance > 0) {
            return null;
        }

        try {
            $offer = $this->renewals->offerFor($teacher, $enrollmentId);

            return null === $offer?->code ? null : new NextPassCard($offer, $offer->code, $this->image->svg($offer->code));
        } catch (\Throwable $e) {
            $this->logger->error('The payment card of a check-in could not be built.', ['enrollment' => $enrollmentId->toRfc4122(), 'exception' => $e]);

            return null;
        }
    }
}
