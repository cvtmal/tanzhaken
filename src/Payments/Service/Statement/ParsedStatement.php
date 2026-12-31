<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement;

final readonly class ParsedStatement
{
    /**
     * @param string              $format      for people, e.g. "camt.053.001.08" or "CSV (Sparkasse)"
     * @param string|null         $accountIban the statement's own account when the file says so
     * @param list<StatementLine> $lines       booked lines only, in file order; a batch booking is split when the file has its details
     * @param int                 $unreadable  rows that look like bookings but whose date or amount cannot be read with certainty
     */
    public function __construct(
        public string $format,
        public ?string $accountIban,
        public array $lines,
        public int $unreadable = 0,
    ) {
    }
}
