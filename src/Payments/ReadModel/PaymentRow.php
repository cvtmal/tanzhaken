<?php

declare(strict_types=1);

namespace App\Payments\ReadModel;

use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Entity\MatchBasis;
use App\Payments\Entity\ReviewReason;
use Symfony\Component\Uid\Uuid;

/**
 * One bank payment in the review list or among the recent credits.
 */
final readonly class PaymentRow
{
    /**
     * @param int          $amount             cents; negative for a returned payment
     * @param list<string> $credits            "Anna Müller · Salsa Beginners" per credited pass (credited payments only)
     * @param Uuid|null    $suggestedStudentId the student of the suggestion, for a link to their page
     * @param Uuid|null    $returnedPaymentId  for a returned payment: the credited payment the bank took back, when it is found for certain
     * @param string       $state              what the undo page showed and sends back (PaymentReview::state())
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
        public ?Uuid $suggestedStudentId = null,
        public ?Uuid $returnedPaymentId = null,
        public BankPaymentStatus $status = BankPaymentStatus::Review,
        public string $state = '',
    ) {
    }
}
