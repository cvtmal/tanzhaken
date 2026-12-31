<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Service\Statement\StatementLine;

/**
 * Tells for each line of a file whether it was imported before. Each stored payment answers for one
 * line only, so the second of two equal payments in a file is still a new one.
 */
final class SeenLines
{
    /** One export gives the day of the payment, another the next working day. */
    private const DAYS_BETWEEN_EXPORTS = 5;

    /** @var array<string, list<KnownPayment>> by fingerprint */
    private array $byFingerprint = [];
    /** @var array<string, int> highest occurrence by fingerprint */
    private array $occurrences = [];
    /** @var array<string, list<array{KnownPayment, Movement}>> payments that another kind of file may show differently, by amount, currency and day */
    private array $byDay = [];
    /** @var array<string, true> */
    private array $claimed = [];

    /**
     * @param array<KnownPayment> $payments
     */
    public function __construct(array $payments, private readonly string $format)
    {
        foreach ($payments as $payment) {
            $fingerprint = $payment->fingerprint;
            $this->byFingerprint[$fingerprint][] = $payment;
            $this->occurrences[$fingerprint] = max($this->occurrences[$fingerprint] ?? 0, $payment->occurrence);
            // Two camt files of one kind print a payment alike; a bank may change its CSV.
            if ($payment->format !== $format || !self::isCamt($format)) {
                $this->byDay[self::key($payment->amount, $payment->currency, $payment->bookedOn)][] = [$payment, Movement::ofPayment($payment)];
            }
        }
    }

    /**
     * The stored payment that each line of a file is, by the key of the line. The surest matches choose
     * first, so that of two similar payments each finds its own.
     *
     * @param array<int, StatementLine> $lines
     *
     * @return array<int, KnownPayment>
     */
    public function claim(array $lines): array
    {
        $found = [];
        foreach ([true, false] as $mustHaveId) {
            foreach ($lines as $key => $line) {
                foreach (isset($found[$key]) ? [] : $this->byFingerprint[Fingerprint::of($line)] ?? [] as $payment) {
                    $id = $payment->bankReference;
                    $isSame = $mustHaveId
                        ? null !== $id && $id === $line->bankReference
                        : null === $id || null === $line->bankReference || !self::isCamt($payment->format);
                    if ($isSame && $this->take($payment)) {
                        $found[$key] = $payment;
                        break;
                    }
                }
            }
        }

        // The same transaction from another export of the bank, with the text cut or ordered differently.
        $isSame = [
            static fn (Movement $line, Movement $known): bool => $line->hasIdOf($known) && !$line->contradicts($known) && ($line->hasPayerOf($known) || $line->hasNoPayer() || $known->hasNoPayer()),
            static fn (Movement $line, Movement $known): bool => $line->hasPayerOf($known) && $line->numbers() === $known->numbers() && $line->saysTheSameAs($known),
            static fn (Movement $line, Movement $known): bool => $line->hasPayerOf($known) && !$line->contradicts($known)
                && ($line->sharesReferenceWith($known) || $line->saysTheSameAs($known)),
        ];
        $movements = array_map(Movement::ofLine(...), array_filter(
            $lines,
            fn (StatementLine $line, int $key): bool => !isset($found[$key]) && [] !== $this->similar($line, self::DAYS_BETWEEN_EXPORTS),
            \ARRAY_FILTER_USE_BOTH,
        ));
        foreach ($isSame as $i => $rule) {
            // Only an id tells that it is the same payment with another day.
            $days = 0 === $i ? self::DAYS_BETWEEN_EXPORTS : 0;
            foreach ($movements as $key => $movement) {
                foreach (isset($found[$key]) ? [] : $this->similar($lines[$key], $days) as [$payment, $known]) {
                    if (!isset($this->claimed[$payment->id]) && $rule($movement, $known) && $this->take($payment)) {
                        $found[$key] = $payment;
                        break;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Whether a line that claimed nothing may still be a payment we have, with the day of another export:
     * enough to ask before a pass is added.
     *
     * @param bool $credited only look at payments that added a pass
     */
    public function mayHave(StatementLine $line, bool $credited = false): bool
    {
        $new = Movement::ofLine($line);
        foreach ($this->similar($line, self::DAYS_BETWEEN_EXPORTS) as [$payment, $known]) {
            if (!isset($this->claimed[$payment->id]) && (!$credited || BankPaymentStatus::Credited === $payment->status) && !$new->contradicts($known)
                && ($new->sharesReferenceWith($known) || (($new->hasPayerOf($known) || $new->hasNoPayer() || $known->hasNoPayer()) && $new->saysTheSameAs($known)))) {
                return true;
            }
        }

        return false;
    }

    public function nextOccurrence(StatementLine $line): int
    {
        $fingerprint = Fingerprint::of($line);

        return $this->occurrences[$fingerprint] = ($this->occurrences[$fingerprint] ?? 0) + 1;
    }

    /**
     * @param int $days how many the booking days may lie apart
     *
     * @return list<array{KnownPayment, Movement}> the nearest day first
     */
    private function similar(StatementLine $line, int $days): array
    {
        $found = [];
        for ($i = 0; $i <= $days; ++$i) {
            foreach (0 === $i ? [0] : [-$i, $i] as $shift) {
                foreach ($this->byDay[self::key($line->amount, $line->currency, $line->bookedOn->modify($shift.' days'))] ?? [] as $one) {
                    $found[] = $one;
                }
            }
        }

        return $found;
    }

    private static function key(int $amount, string $currency, \DateTimeImmutable $day): string
    {
        return $amount.$currency.$day->format('Y-m-d');
    }

    private function take(KnownPayment $payment): bool
    {
        $id = $payment->id;
        if (isset($this->claimed[$id])) {
            return false;
        }

        return $this->claimed[$id] = true;
    }

    private static function isCamt(string $format): bool
    {
        return str_contains($format, 'camt');
    }
}
