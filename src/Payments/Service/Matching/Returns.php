<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Service\Statement\ReturnText;
use App\Payments\Service\Statement\StatementLine;

/**
 * Pairs money that came with the booking that took it back: such money never pays for a pass. Each
 * return takes back one payment only, so a payment made again afterwards counts.
 */
final class Returns
{
    /** Another kind of file may give the days a weekend apart. */
    private const TOLERANCE = 3;
    /** The bank names another payment of the same person: it may still be this one. */
    private const OTHER_REFERENCE = -1;
    private const SAME_PERSON = 1;
    private const SAME_TEXT = 2;
    private const SAME_REFERENCE_AND_TEXT = 5;
    private const SAME_RETURN_DAYS = 5;
    private const SOON_BACK = 14;

    /** @var array<int, true> the lines of the file that came and went, by their key */
    public private(set) array $undone = [];
    /** @var array<int, KnownPayment> the stored payment that a line of the file takes back, by the key of that line */
    public private(set) array $takenBack = [];
    /** @var list<KnownPayment> stored returns whose payment only comes with this file */
    public private(set) array $explained = [];

    /** @var array<int, true> the lines of the file that may have been taken back, by their key: enough to ask before a pass is added */
    public private(set) array $doubtful = [];

    /** @var array<string, true> the stored payments that added a pass */
    private array $credited = [];
    /** @var array<string, true> the stored payments that a return took back already; it may be in this file once more */
    private array $wasUndone = [];
    /** A stored payment that added a pass, and the last return may be about it. */
    private ?string $rival = null;
    /** @var array<int, array<string, Movement>> money that came and is not paired yet, by amount: "line 5" of the file, "stored 3" */
    private array $credits = [];

    /**
     * @param array<int, StatementLine> $lines  the new lines of the file
     * @param list<StatementLine>       $others the lines of the other files of the same upload
     * @param list<KnownPayment>        $stored
     * @param string                    $format of the file
     */
    public function __construct(array $lines, array $others, array $stored, string $format = '')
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
                if (BankPaymentStatus::Credited === $payment->status) {
                    $this->credited['stored '.$i] = true;
                } elseif ($payment->isUndone) {
                    $this->wasUndone['stored '.$i] = true;
                }
            }
        }
        foreach ($lines as $key => $line) {
            if (isset($amounts[$line->amount])) {
                $this->credits[$line->amount]['line '.$key] = Movement::ofLine($line);
            }
        }

        foreach (self::byDay($before) as $i => $return) {
            $found = $this->take($return, true, $stored[$i]->format !== $format);
            if (null !== $found && $this->undo($found)) {
                $this->explained[] = $stored[$i];
            }
        }
        foreach (self::byDay($out) as $key => $return) {
            $found = $this->take($return, self::isReturn($lines[$key]) || [] !== $return->numbers(), false);
            if (null !== $this->rival) {
                $this->takenBack[$key] = $stored[(int) substr($this->rival, 7)];
                continue;
            }
            if (null === $found) {
                continue;
            }
            if ($this->undo($found)) {
                $this->undone[$key] = true;
            } else {
                $this->takenBack[$key] = $stored[(int) substr($found, 7)];
            }
        }
        $this->doubtTotals($lines, [...$out, ...$elsewhere]);
        $this->doubtUnsigned($lines);
        $seen = [...array_values($before), ...array_values($out)];
        foreach ($elsewhere as $i => $return) {
            if (!(self::isReturn($others[$i]) || [] !== $return->numbers()) || array_any($seen, static fn (Movement $one): bool => self::isSameReturn($one, $return))) {
                continue;
            }
            $seen[] = $return;
            $found = $this->take($return, true, true);
            if (null !== $found) {
                $this->undo($found);
            }
        }
    }

    /**
     * Another amount with the reference of a return: a part of it went back, or all of it with a fee.
     *
     * @param array<int, StatementLine> $lines
     * @param list<Movement>            $returns
     */
    private function doubtTotals(array $lines, array $returns): void
    {
        $amounts = [];
        foreach ($returns as $return) {
            foreach ($return->numbers() as $number) {
                $amounts[$number][-$return->amount] = true;
            }
        }
        foreach ([] === $amounts ? [] : $lines as $key => $line) {
            if ($line->amount > 0 && array_any(PaymentMatcher::numbers($line), static fn (string $number): bool => [] !== array_diff_key($amounts[$number] ?? [], [$line->amount => true]))) {
                $this->doubtful[$key] = true;
            }
        }
    }

    /**
     * "Storno" without a minus sign, with the reference of the payment beside it. Only with a name it may be
     * money of the teacher that came back.
     *
     * @param array<int, StatementLine> $lines
     */
    private function doubtUnsigned(array $lines): void
    {
        foreach (array_filter($lines, static fn (StatementLine $line): bool => $line->amount > 0 && ($line->isReversal || ReturnText::opens($line->text))) as $key => $return) {
            foreach ($lines as $other => $line) {
                if ($other !== $key && $line->amount === $return->amount && $line->bookedOn <= $return->bookedOn && [] !== array_intersect(PaymentMatcher::numbers($return), PaymentMatcher::numbers($line))) {
                    $this->doubtful[$other] = true;
                }
            }
        }
    }

    private static function isReturn(StatementLine $line): bool
    {
        return $line->isReversal || ReturnText::isKind($line->text) || 1 === preg_match('/\br(?:ü|ue)ck(?:gabe|zahlung|erstattung)/iu', $line->text);
    }

    /**
     * The payment a return most likely takes back; no other return gets it. A booking that does not say it
     * is a return must repeat the payer and the text of a payment in the same file.
     *
     * @param bool $isOtherFile the return is from another kind of file, with days of its own
     */
    private function take(Movement $return, bool $isClear, bool $isOtherFile): ?string
    {
        $best = null;
        $highest = null;
        $this->rival = null;
        $credits = $this->credits[-$return->amount] ?? [];
        foreach ($credits as $key => $credit) {
            // It went back long ago. Paid again with the same code and back again, this return is about the later payment.
            if (isset($this->wasUndone[$key]) && $credit->daysTo($return) > self::SOON_BACK
                && array_any($credits, fn (Movement $other, string $one): bool => !isset($this->wasUndone[$one]) && $credit->daysTo($other) > 0 && null !== self::rank($return, $other, false))) {
                continue;
            }
            // One code paid twice, weeks apart: the later payment went back. The texts do not tell, each export has its own.
            if ($return->sharesReferenceWith($credit)
                && array_any($credits, static fn (Movement $other): bool => $credit->daysTo($other) > self::SOON_BACK && $other->daysTo($return) >= 0 && $return->sharesReferenceWith($other) && null !== self::evidence($return, $other))) {
                continue;
            }
            $rank = self::rank($return, $credit, isset($this->wasUndone[$key]));
            if (null !== $rank && (null === $highest || $rank > $highest)
                && ($isClear || (str_starts_with($key, 'line') && $return->hasPayerOf($credit) && $return->saysExactly($credit)))) {
                [$best, $highest] = [$key, $rank];
            }
        }
        if (null === $best || null === $highest) {
            $this->doubt($return, $isClear && $isOtherFile);
            $this->doubtAnyPayer($return, $isClear);

            return null;
        }
        $credit = $this->credits[-$return->amount][$best];
        unset($this->credits[-$return->amount][$best]);
        $isGuess = $this->doubtRivals($return, $credit, $highest[0], str_starts_with($best, 'line'), str_starts_with($best, 'stored') && !isset($this->credited[$best])) && str_starts_with($best, 'line');
        // The same person, but each text says something else: the payment it is about may not be here.
        $isGuess = $isGuess || (self::SAME_PERSON === $highest[0] && str_starts_with($best, 'line') && $return->saysSomethingElseThan($credit));
        if (!isset($this->credited[$best]) && !isset($this->wasUndone[$best]) && !($highest[0] > self::SAME_TEXT && $highest[3])) {
            // It would be settled without a word, although a pass may have lost its payment.
            $this->rival = $this->creditedRival($return);
            $isGuess = $isGuess || null !== $this->rival;
        }
        if (self::OTHER_REFERENCE !== $highest[0] && !$isGuess) {
            return $best;
        }
        if (str_starts_with($best, 'line')) {
            $this->doubtful[(int) substr($best, 5)] = true;
        }

        return null;
    }

    /**
     * Other payments of the same person and amount that the return may be about as well. One that came
     * after the payment the return names: banks and payers mix up such references. Any one of these days
     * when the return only tells who and how much, or when the payment it fits best is an earlier one that added no pass.
     *
     * @return bool whether the return only tells who and how much, and there are others
     */
    private function doubtRivals(Movement $return, Movement $best, int $evidence, bool $isLine, bool $addedNoPass): bool
    {
        $isVague = $evidence <= self::SAME_PERSON;
        $hasRival = false;
        foreach ($this->credits[-$return->amount] ?? [] as $key => $credit) {
            $days = $credit->daysTo($return);
            $other = self::evidence($return, $credit);
            $isSameCode = $addedNoPass && $return->sharesReferenceWith($credit);
            // With one reference for both, the text has told which.
            $isTold = !$addedNoPass && self::SAME_REFERENCE_AND_TEXT === $evidence && $return->sharesReferenceWith($credit);
            if ($isTold || null === $other || $days < 0 || !($isSameCode || ($days <= self::SOON_BACK && self::isOfSamePerson($return, $credit)))
                || ($isVague ? $credit->saysExactly($best) : $best->daysTo($credit) <= 0 || ($isLine && $other >= $evidence))) {
                continue;
            }
            $hasRival = true;
            if (str_starts_with($key, 'line')) {
                $this->doubtful[(int) substr($key, 5)] = true;
            }
        }

        return $isVague && $hasRival;
    }

    private function creditedRival(Movement $return): ?string
    {
        return array_find_key($this->credits[-$return->amount] ?? [], function (Movement $credit, string $key) use ($return): bool {
            $days = $credit->daysTo($return);

            return isset($this->credited[$key]) && $days >= 0 && $days <= self::SOON_BACK && null !== self::evidence($return, $credit) && self::isOfSamePerson($return, $credit);
        });
    }

    /**
     * Money never goes back before it came, but the other file may have booked both on earlier days.
     */
    private function doubt(Movement $return, bool $isOtherFile): void
    {
        foreach ($isOtherFile ? $this->credits[-$return->amount] ?? [] : [] as $key => $credit) {
            $days = $credit->daysTo($return);
            if (str_starts_with($key, 'line') && $days < 0 && $days >= -self::TOLERANCE && null !== self::evidence($return, $credit)) {
                $this->doubtful[(int) substr($key, 5)] = true;
            }
        }
    }

    /**
     * "STORNO -180.00" from "Bank" or "Familie Müller": any payment of this amount, or of this family, may be the one.
     */
    private function doubtAnyPayer(Movement $return, bool $isClear): void
    {
        foreach ([] === $return->numbers() ? $this->credits[-$return->amount] ?? [] : [] as $key => $credit) {
            $days = $credit->daysTo($return);
            if (str_starts_with($key, 'line') && $days >= 0 && $days <= self::SOON_BACK && $credit->currency === $return->currency
                && ($isClear ? $return->isOfNobody() || $return->sharesNameWith($credit) : $return->saysNothing())) {
                $this->doubtful[(int) substr($key, 5)] = true;
            }
        }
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
     * How well a payment fits a return: the same reference, else the same payer; then most of
     * its words; then the last one before it. When the
     * payer sent the money again on the day it came back, the first transfer is the one that was returned.
     *
     * @return array{int, int, bool, bool, int}|null null when it does not fit
     */
    private static function rank(Movement $return, Movement $credit, bool $wasUndone): ?array
    {
        $days = $credit->daysTo($return);
        $evidence = $days < 0 ? null : self::evidence($return, $credit);

        return null === $evidence ? null : [$evidence, -$return->countWordsMissingIn($credit), $wasUndone && $days <= self::SOON_BACK, $days > 0 && $days <= self::SOON_BACK, -$days];
    }

    private static function evidence(Movement $return, Movement $credit): ?int
    {
        return match (true) {
            $credit->currency !== $return->currency => null,
            $credit->contradicts($return) => self::isOfSamePerson($return, $credit) ? self::OTHER_REFERENCE : null,
            $return->sharesReferenceWith($credit) => $return->repeats($credit) ? self::SAME_REFERENCE_AND_TEXT : 4,
            // It names one of our codes, and this payment came without: it may be about one we do not see here.
            [] !== $return->numbers() && [] === $credit->numbers() => self::isOfSamePerson($return, $credit) ? self::OTHER_REFERENCE : null,
            $return->hasPayerOf($credit) && $return->repeats($credit) => 3,
            self::isOfSamePerson($return, $credit) => $return->saysTheSameAs($credit) && !$return->saysMoreOrLessThan($credit) ? self::SAME_TEXT : self::SAME_PERSON,
            $return->hasNoPayer() && $return->saysExactly($credit) => 0,
            default => null,
        };
    }

    private static function isOfSamePerson(Movement $return, Movement $credit): bool
    {
        return $return->hasPayerOf($credit) || $return->mentionsPayerOf($credit);
    }

    private static function isSameReturn(Movement $one, Movement $other): bool
    {
        return $one->amount === $other->amount && $one->currency === $other->currency && abs($one->daysTo($other)) <= self::SAME_RETURN_DAYS
            && ($one->sharesReferenceWith($other) || (!$one->contradicts($other) && $one->hasPayerOf($other)));
    }
}
