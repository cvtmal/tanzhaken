<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Camt;

use App\Payments\Exception\UnreadableStatement;
use App\Payments\Service\Statement\StatementLine;

/**
 * Joins the statements of one upload. Portals pack a camt.053 and the camt.054 of the same day into one
 * ZIP, or the same statement twice: a line that another statement of the upload already has counts once.
 * Equal lines inside one statement are different payments and all stay.
 */
final class StatementUnion
{
    /** Lines of one day and amount are compared one by one; a crafted ZIP of 100 kB kept that busy for 36 seconds. */
    private const MAX_COMPARISONS = 5_000_000;

    private int $comparisons = 0;

    /** @var array<int, StatementLine> */
    private array $lines = [];

    /** @var list<string> the message each line came from, e.g. "camt.054.001.08" */
    private array $formats = [];

    /** @var array<string, list<int>> positions in by date, amount and currency */
    private array $index = [];

    /**
     * @param list<StatementLine> $lines one statement
     *
     * @throws UnreadableStatement too many equal days and amounts to tell apart
     */
    public function add(array $lines, string $format): void
    {
        $taken = [];
        $new = [];
        foreach ($lines as $line) {
            $key = $line->bookedOn->format('Ymd').' '.$line->amount.' '.$line->currency;
            foreach ($this->index[$key] ?? [] as $position) {
                if (++$this->comparisons > self::MAX_COMPARISONS) {
                    throw new UnreadableStatement(UnreadableStatement::TOO_LARGE, 'comparisons');
                }
                if (!isset($taken[$position]) && $this->isSame($position, $line, $format)) {
                    $taken[$position] = true;
                    if ($this->information($line) > $this->information($this->lines[$position])) {
                        $this->lines[$position] = $line;
                    }
                    continue 2;
                }
            }
            $new[] = [$key, $line];
        }
        foreach ($new as [$key, $line]) {
            $this->index[$key][] = \count($this->lines);
            $this->lines[] = $line;
            $this->formats[] = $format;
        }
    }

    /**
     * @return list<StatementLine>
     */
    public function lines(): array
    {
        return array_values($this->lines);
    }

    private function isSame(int $position, StatementLine $b, string $format): bool
    {
        $a = $this->lines[$position];
        if (null !== $a->bankReference && null !== $b->bankReference) {
            if ($a->bankReference === $b->bankReference) {
                // A batch gives all its details the reference of the entry: the payer tells them apart.
                return null === $a->payerName || null === $b->payerName || $a->payerName === $b->payerName;
            }
            if ($this->formats[$position] === $format) {
                return false;
            }
        }
        if ([] !== $a->references && [] !== $b->references) {
            return $a->references === $b->references && $a->payerName === $b->payerName;
        }

        return $a->payerName === $b->payerName && $a->payerIban === $b->payerIban && $a->text === $b->text;
    }

    private function information(StatementLine $line): int
    {
        return (null === $line->payerName ? 0 : 1000) + 1000 * \count($line->references) + \strlen($line->text);
    }
}
