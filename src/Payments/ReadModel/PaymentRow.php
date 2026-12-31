<?php

declare(strict_types=1);

namespace App\Payments\ReadModel;

use App\Payments\Entity\MatchBasis;
use App\Payments\Entity\ReviewReason;
use Symfony\Component\Uid\Uuid;

/**
 * One bank payment in the review list or among the recent credits.
 */
final readonly class PaymentRow
{
    /**
     * @param int          $amount  cents; negative for a returned payment
     * @param list<string> $credits "Anna Müller · Salsa Beginners" per credited pass (credited payments only)
     */
    public function __construct(
        public Uuid $id,
        public \DateTimeImmutable $bookedOn,
        public int $amount,
        public string $currency,
        public ?string $payerName,
        public string $text,
        public ?ReviewReason $reason,
        public ?MatchBasis $basis,
        public ?Uuid $suggestedEnrollmentId,
        public ?string $suggestedStudent,
        public ?string $suggestedCourse,
        public array $credits,
    ) {
    }
}
