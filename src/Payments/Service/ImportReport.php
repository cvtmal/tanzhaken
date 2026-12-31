<?php

declare(strict_types=1);

namespace App\Payments\Service;

use Symfony\Component\Uid\Uuid;

/**
 * What one upload did. The counts are also on the StatementImport row.
 */
final readonly class ImportReport
{
    public function __construct(
        public Uuid $importId,
        public string $format,
        public int $credited,
        public int $toReview,
        public int $alreadyImported,
        public int $otherIncome,
        public int $unreadable,
    ) {
    }
}
