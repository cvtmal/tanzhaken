<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Service\Statement\ReturnText;
use App\Payments\Service\Statement\StatementLine;

/**
 * Pairs money that came with the booking that took it back: such money never pays for a pass. Each
 * return takes back one payment only, so a payment made again afterwards counts.
 */
final class Returns
{
    /** Two files of one upload may give days a weekend apart. */
    private const TOLERANCE = 3;
    private const SAME_RETURN_DAYS = 5;

    /** @var array<int, true> the lines of the file that came and went, by their key */
    public private(set) array $undone = [];
    /** @var array<int, KnownPayment> the stored payment that a line of the file takes back, by the key of that line */
    public private(set) array $takenBack = [];
    /** @var list<KnownPayment> stored returns whose payment only comes with this file */
    public private(set) array $explained = [];

    /** @var array<int, array<string, Movement>> money that came and is not paired yet, by amount: "line 5" of the file, "stored 3" */
    private array $credits = [];

    /**
     * @param array<int, StatementLine> $lines  the new lines of the file
     * @param list<StatementLine>       $others the lines of the other files of the same upload
     * @param list<KnownPayment>        $stored
     */
    public function __construct(array $lines, array $others, array $stored)
    {
        $before = array_map(Movement::ofPayment(...), array_filter($stored, static fn (KnownPayment $payment): bool => $payment->amount < 0));
        $out = array_map(Movement::ofLine(...), array_filter($lines, static fn (StatementLine $line): bool => $line->amount < 0));
        $elsewhere = array_map(Movement::ofLine(...), array_filter($others, static fn (StatementLine $line): bool => $line->amount < 0));
        $amounts = [];
        foreach ([...$before, ...$out, ...$elsewhere] as $return) {
            $amounts[-$return->amount] = true;
        }
        foreach ($stored as $i => $payment) {
            if (isset($amounts[$payment->amount])) {
                $this->credits[$payment->amount]['stored '.$i] = Movement::ofPayment($payment);
            }
        }
        foreach ($lines as $key => $line) {
            if (isset($amounts[$line->amount])) {
                $this->credits[$line->amount]['line '.$key] = Movement::ofLine($line);
            }
        }

        foreach (self::byDay($before) as $i => $return) {
            $found = $this->take($return, true);
            if (null !== $found && $this->undo($found)) {
                $this->explained[] = $stored[$i];
            }
        }
        foreach (self::byDay($out) as $key => $return) {
            $found = $this->take($return, self::isReturn($lines[$key]) || [] !== $return->numbers());
            if (null === $found) {
                continue;
            }
            if ($this->undo($found)) {
                $this->undone[$key] = true;
            } else {
                $this->takenBack[$key] = $stored[(int) substr($found, 7)];
            }
        }
        $seen = [...array_values($before), ...array_values($out)];
        foreach ($elsewhere as $i => $return) {
            if (!(self::isReturn($others[$i]) || [] !== $return->numbers()) || array_any($seen, static fn (Movement $one): bool => self::isSameReturn($one, $return))) {
                continue;
            }
            $seen[] = $return;
            $found = $this->take($return, true);
            if (null !== $found) {
                $this->undo($found);
            }
        }
    }

    private static function isReturn(StatementLine $line): bool
    {
        return $line->isReversal || ReturnText::isNamedIn($line->text);
    }

    /**
     * The payment a return most likely takes back; no other return gets it. A booking that does not say it
     * is a return must repeat the payer and the text of a payment in the same file.
     */
    private function take(Movement $return, bool $isClear): ?string
    {
        $best = null;
        $highest = null;
        foreach ($this->credits[-$return->amount] ?? [] as $key => $credit) {
            $rank = self::rank($return, $credit);
            if (null !== $rank && (null === $highest || $rank > $highest)
                && ($isClear || (str_starts_with($key, 'line') && $return->hasPayerOf($credit) && $return->saysExactly($credit)))) {
                [$best, $highest] = [$key, $rank];
            }
        }
        if (null !== $best) {
            unset($this->credits[-$return->amount][$best]);
        }

        return $best;
    }

    /**
     * @return bool whether the payment is a line of this file
     */
    private function undo(string $credit): bool
    {
        if (!str_starts_with($credit, 'line')) {
            return false;
        }

        return $this->undone[(int) substr($credit, 5)] = true;
    }

    /**
     * @param array<int, Movement> $movements
     *
     * @return array<int, Movement>
     */
    private static function byDay(array $movements): array
    {
        uasort($movements, static fn (Movement $a, Movement $b): int => $a->day <=> $b->day);

        return $movements;
    }

    /**
     * How well a payment fits a return: the same reference, else the same payer; then the last one before it.
     *
     * @return array{int, bool, int}|null null when it does not fit
     */
    private static function rank(Movement $return, Movement $credit): ?array
    {
        $days = $credit->daysTo($return);
        if ($credit->currency !== $return->currency || $days < -self::TOLERANCE || $credit->contradicts($return)) {
            return null;
        }
        $evidence = match (true) {
            $return->sharesReferenceWith($credit) => 4,
            $return->hasPayerOf($credit) && $return->repeats($credit) => 3,
            $return->hasPayerOf($credit), $return->mentionsPayerOf($credit) => $return->saysTheSameAs($credit) ? 2 : 1,
            $return->hasNoPayer() && $return->saysExactly($credit) => 0,
            default => null,
        };

        return null === $evidence ? null : [$evidence, $days >= 0, -abs($days)];
    }

    private static function isSameReturn(Movement $one, Movement $other): bool
    {
        return $one->amount === $other->amount && $one->currency === $other->currency && abs($one->daysTo($other)) <= self::SAME_RETURN_DAYS
            && ($one->sharesReferenceWith($other) || (!$one->contradicts($other) && $one->hasPayerOf($other)));
    }
}
