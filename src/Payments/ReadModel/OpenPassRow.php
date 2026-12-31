<?php

declare(strict_types=1);

namespace App\Payments\ReadModel;

use Symfony\Component\Uid\Uuid;

/**
 * One student who owes the next pass in one course.
 */
final readonly class OpenPassRow
{
    /**
     * @param int                     $balance  lessons left; zero or negative
     * @param int                     $amount   cents
     * @param \DateTimeImmutable|null $askedAt  when the code was first shown; null when it never was
     * @param string|null             $token    of the public payment page; null while there is no request
     * @param bool                    $inReview a payment that may be theirs waits in the review list
     */
    public function __construct(
        public Uuid $enrollmentId,
        public Uuid $studentId,
        public Uuid $courseId,
        public string $firstName,
        public string $lastName,
        public string $courseName,
        public int $balance,
        public int $lessons,
        public int $amount,
        public string $currency,
        public ?\DateTimeImmutable $askedAt,
        public ?string $token,
        public bool $inReview,
    ) {
    }
}
