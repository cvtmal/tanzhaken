<?php

declare(strict_types=1);

namespace App\Payments\ReadModel;

/**
 * One student in one course, as an option of a select. Ids in RFC 4122.
 */
final readonly class PassHolder
{
    public function __construct(
        public string $enrollmentId,
        public string $courseId,
        public string $courseName,
        public string $studentName,
    ) {
    }
}
