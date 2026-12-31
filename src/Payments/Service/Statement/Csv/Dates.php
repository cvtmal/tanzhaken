<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

/**
 * Reads the dates of one file. 03/04/2026 is two different days, so the order of day and month is
 * learned from every date of the file; it is never assumed.
 */
final class Dates
{
    private const MONTHS = [
        'jan' => 1, 'feb' => 2, 'fev' => 2, 'mar' => 3, 'mrz' => 3, 'apr' => 4, 'avr' => 4, 'mai' => 5, 'may' => 5, 'mag' => 5,
        'jun' => 6, 'juin' => 6, 'giu' => 6, 'jul' => 7, 'juil' => 7, 'lug' => 7, 'aug' => 8, 'aou' => 8, 'ago' => 8,
        'sep' => 9, 'set' => 9, 'okt' => 10, 'oct' => 10, 'ott' => 10, 'nov' => 11, 'dez' => 12, 'dec' => 12, 'dic' => 12,
    ];

    private bool $monthFirst = false;
    private bool $isUndecided = false;

    /** @var array<string, true> */
    private array $notations = [];

    public function __construct(
        private bool $dayFirst = false,
    ) {
    }

    public function observe(string $cell): void
    {
        $date = self::split($cell);
        if (null === $date) {
            return;
        }
        [$notation, , $second, $third] = $date;
        $this->notations[$notation] = true;
        if ('slash' !== $notation) {
            return;
        }
        if ($third > 12) {
            $this->dayFirst = true;
        } elseif ($second > 12) {
            $this->monthFirst = true;
        } elseif ($second !== $third) {
            $this->isUndecided = true;
        }
    }

    /**
     * Another date column of the same table was written by the same program.
     */
    public function learnFrom(self $other): void
    {
        if (['slash'] === array_keys($this->notations) && ['slash'] === array_keys($other->notations)) {
            $this->dayFirst = $this->dayFirst || $other->dayFirst;
            $this->monthFirst = $this->monthFirst || $other->monthFirst;
        }
    }

    /**
     * Whether every observed date has exactly one meaning.
     */
    public function isCertain(): bool
    {
        if (!isset($this->notations['slash'])) {
            return true;
        }

        // Excel turns the dates it understands into its own notation and leaves the others: a mix means
        // that days and months may be swapped in some of them.
        return 1 === \count($this->notations)
            && !($this->dayFirst && $this->monthFirst)
            && ($this->dayFirst || $this->monthFirst || !$this->isUndecided);
    }

    public function parse(string $cell): ?\DateTimeImmutable
    {
        $date = self::split($cell);
        if (null === $date) {
            return null;
        }
        [$notation, $year, $month, $day] = $date;
        if ('slash' === $notation && $this->monthFirst) {
            [$month, $day] = [$day, $month];
        }
        if (!checkdate($month, $day, $year)) {
            return null;
        }

        return new \DateTimeImmutable(\sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day), new \DateTimeZone('UTC'));
    }

    public static function looksLikeDate(string $cell): bool
    {
        return null !== self::split($cell);
    }

    /**
     * @return array{string, int, int, int}|null notation, year, month, day; for "slash" as if the day came first
     */
    private static function split(string $cell): ?array
    {
        $cell = trim($cell);
        if (\strlen($cell) < 6 || \strlen($cell) > 40) {
            return null;
        }
        $time = '(?:,?(?:T| +)\d{1,2}:\d{2}(?:[:.]\d{2}(?:[.:,]\d+)?)?(?: ?(?:Z|UTC|[AP]M|[+-]\d{2}:?\d{2}))?)?';
        if (preg_match('/^(\d{4})([-\/.]?)(\d{2})\2(\d{2})'.$time.'$/D', $cell, $m)) {
            $date = ['iso', (int) $m[1], (int) $m[3], (int) $m[4]];
        } elseif (preg_match('/^(\d{1,2})\. ?(\d{1,2})\. ?(\d{4}|\d{2})'.$time.'$/D', $cell, $m)) {
            $date = ['dot', self::year($m[3]), (int) $m[2], (int) $m[1]];
        } elseif (preg_match('/^(\d{1,2})([\/-])(\d{1,2})\2(\d{4}|(?<=\/)\d{2})'.$time.'$/D', $cell, $m)) {
            $date = ['slash', self::year($m[4]), (int) $m[3], (int) $m[1]];
        } elseif (preg_match('/^(\d{1,2})[. -]{1,2}(\p{L}{3,9})\.?[ -]?(\d{4}|\d{2})'.$time.'$/Du', $cell, $m)) {
            $word = strtr(mb_strtolower($m[2]), ['é' => 'e', 'û' => 'u', 'ä' => 'a']);
            $month = self::MONTHS[substr($word, 0, 4)] ?? self::MONTHS[substr($word, 0, 3)] ?? 0;
            $date = ['name', self::year($m[3]), $month, (int) $m[1]];
        } else {
            return null;
        }

        $isOrdered = checkdate($date[2], $date[3], $date[1]);
        $isSwapped = 'slash' === $date[0] && checkdate($date[3], $date[2], $date[1]);

        return $date[1] >= 1990 && $date[1] < 2100 && ($isOrdered || $isSwapped) ? $date : null;
    }

    private static function year(string $digits): int
    {
        return 2 === \strlen($digits) ? 2000 + (int) $digits : (int) $digits;
    }
}
