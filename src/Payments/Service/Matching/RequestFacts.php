<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Entity\PassRequestStatus;

/**
 * One asked-for pass as the matcher sees it. Mutable: a file can hold several payments for the same
 * student, and each decision must see the ones before it.
 */
final class RequestFacts
{
    /**
     * @param string                  $id             RFC 4122
     * @param string                  $number         12-digit reference number
     * @param \DateTimeImmutable      $askedOn        the day the code was first shown, teacher's timezone, midnight UTC
     * @param bool                    $addedByHand    the teacher added a pass by hand after the code was shown
     * @param \DateTimeImmutable|null $paidOn         booking date of the payment that paid it
     * @param string|null             $paidBankId     the bank's id of that payment
     * @param string|null             $paymentId      the stored payment that paid it
     * @param bool                    $isAccountedFor an earlier line of the file being read is the payment that paid it
     */
    public function __construct(
        public readonly string $id,
        public readonly string $number,
        public readonly int $lessons,
        public readonly int $amount,
        public readonly string $currency,
        public readonly \DateTimeImmutable $askedOn,
        public PassRequestStatus $status,
        public bool $addedByHand = false,
        public ?\DateTimeImmutable $paidOn = null,
        public ?string $paidBankId = null,
        public readonly ?string $paymentId = null,
        public bool $isAccountedFor = false,
    ) {
    }

    /** Still payable: shown to the student and neither paid nor settled. */
    public function isUnpaid(): bool
    {
        return PassRequestStatus::Open === $this->status || PassRequestStatus::Replaced === $this->status;
    }
}
