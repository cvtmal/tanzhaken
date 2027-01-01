<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Exception\UnreadableStatement;
use App\Payments\Service\Code\Iban;
use App\Payments\Service\Statement\BankText;
use App\Payments\Service\Statement\ReturnText;
use App\Payments\Service\Statement\StatementLine;
use App\Payments\Service\Statement\StateText;

/**
 * Turns the rows below one header into statement lines.
 */
final class TableReader
{
    /** What a whole cell holds when the bank has nothing to say, or only that money came in. */
    private const SAYS_NOTHING = '/^(?:null|nil|none|n\/?a|-+|yes|no|ja|nein|true|false|income|einnahmen?|entrate|revenus?)$/iD';

    /** Money that came in is worth something soon after the booking. */
    private const LATEST_VALUE_DAY = 10;

    public int $unreadable = 0;

    private ?Booking $open = null;

    /** Rows without a date still belong to the row above; false after an empty line. */
    private bool $isContinuing = false;
    private bool $hasDebitKind = false;
    private int $lastWidth = 0;
    private bool $endsInAmount = false;
    private bool $lacksCurrency = false;

    /** @var array<string, CurrencyHints> by currency that no part of the file states */
    public array $assumed = [];

    /** @var array<string, true> what the file states as currencies of its bookings, known to us or not */
    public array $stated = [];

    /** @var list<array{?int, ?int, string}> amount, balance and day of every booking, readable or not */
    private array $chain = [];

    /** @var array<int, list<StatementLine>> by position in the chain */
    private array $lines = [];

    /** @var array<int, bool> by position in the chain: why the money may not be there; true when no balance can prove that it is */
    private array $doubts = [];

    /** Some row says that it is not booked, so those that are not would say it. */
    private bool $hasOpenRow = false;

    /** The list has booked rows and others, and only they can tell which they are. */
    public bool $isMixed = false;

    private readonly Dates $dates;

    /**
     * @param string|null         $currency from the lines above the header, for files without a currency column
     * @param string|null         $fallback what to assume when nothing states a currency
     * @param array<string, true> $ownIbans the statement's own accounts; those in the rows are added
     * @param list<string>        $signs    signs that a note in the file explains as "not booked"
     */
    public function __construct(
        private readonly Layout $layout,
        private readonly Profile $profile,
        public ?string $currency,
        private readonly ?string $fallback,
        public array $ownIbans,
        private readonly array $signs = [],
    ) {
        if (null === $layout->date) {
            throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'no dates');
        }
        if (null !== $layout->ownOfPairs) {
            $this->ownIbans[$layout->ownOfPairs] = true;
        }
        $this->dates = $profile->dates[$layout->date];
        foreach ($profile->dates as $other) {
            $this->dates->learnFrom($other);
        }
        if (!$this->dates->isCertain()) {
            throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'day and month cannot be told apart');
        }
    }

    /**
     * @param list<string> $row
     */
    public function read(array $row): void
    {
        if ([] === $row) {
            $this->isContinuing = false;

            return;
        }
        $this->lastWidth = \count($row);
        // "180" at the very end of a file with "180.00" may have been 1800.
        $this->endsInAmount = $this->profile->amounts->hasCents && \in_array($this->lastWidth - 1, [...$this->layout->amounts, ...$this->layout->credits, ...$this->layout->debits], true)
            && '' !== $row[$this->lastWidth - 1] && !Amounts::hasCents($row[$this->lastWidth - 1]);

        if (CsvText::hasRowInside($row)) {
            $this->fail(array_sum(array_map(static fn (string $cell): int => substr_count($cell, "\n"), $row)));

            return;
        }
        $status = null === $this->layout->status ? '' : $row[$this->layout->status] ?? '';
        if (false === StateText::isBooked($status) || $this->isPending($row)) {
            $this->leaveOut();

            return;
        }
        $dateCell = $row[$this->layout->date] ?? '';
        $date = '' === $dateCell ? null : $this->dates->parse($dateCell);
        $hasAmount = $this->hasAny($row, [...$this->layout->amounts, ...$this->layout->credits, ...$this->layout->debits]);

        if (null === $date) {
            if (!$hasAmount) {
                $this->continue($row);
            } elseif (false === StateText::isBooked($dateCell) || $this->isOnlyOrdered($row)) {
                $this->leaveOut();
            } elseif (!array_any($row, Words::isSummary(...))) {
                if (null !== $this->open && $this->isContinuing && !$this->hasAny($row, $this->layout->dates)) {
                    $this->addDetail($row, $this->amount($row));
                } else {
                    $this->fail();
                }
            }

            return;
        }

        if ('' !== $status && null === StateText::isBooked($status)) {
            $this->fail();

            return;
        }
        $detail = null === $this->layout->detail ? '' : $row[$this->layout->detail] ?? '';
        if (!$hasAmount && null !== $this->open && $this->isContinuing && $this->bankReference($row) === $this->open->bankReference
            && ('' !== $detail || null !== $this->open->bankReference)) {
            if ('' !== $detail) {
                $this->addDetail($row, $this->profile->amounts->parse($detail));
            } else {
                // UBS once explained a booking in further rows without any amount.
                array_push($this->open->texts, ...array_diff($this->purpose($row), $this->open->texts));
            }

            return;
        }
        $isBalance = !$this->hasAny($row, [...$this->layout->parties, ...$this->layout->payers, ...$this->layout->payees])
            && array_any($row, Words::isBalance(...));
        // Date and balance alone say nothing about a booking.
        $isBare = !$hasAmount && [] === $this->texts($row) && $this->hasAny($row, null === $this->layout->balance ? [] : [$this->layout->balance]);
        if ($isBalance || $isBare) {
            $this->skip();

            return;
        }
        $amount = $this->amount($row);
        $isShifted = '' !== implode('', \array_slice($row, $this->layout->width));
        // Volksbanken end with "closing balance" rows that look like a credit but have no value date.
        $isOdd = null !== $this->layout->valueDate && '' === ($row[$this->layout->valueDate] ?? '')
            && !$this->hasAny($row, [...$this->layout->parties, ...$this->layout->payers, ...$this->layout->payees]);
        if (null === $amount || $isOdd || $isShifted || $this->hasWordForDate($row)) {
            $this->fail();

            return;
        }

        $this->start($row, $date, $amount);
    }

    /**
     * Consorsbank writes "vorgemerkt" where the value date comes later: money that may never arrive.
     *
     * @param list<string> $row
     */
    private function isPending(array $row): bool
    {
        return array_any($this->layout->dates, static fn (int $i): bool => false === StateText::isBooked($row[$i] ?? ''))
            || array_any(array_diff_key($row, array_flip([...$this->layout->parties, ...$this->layout->payers, ...$this->layout->texts])), static fn (string $cell): bool => StateText::isOpen($cell, true))
            || array_any($this->layout->flags, static fn (bool $isBooked, int $i): bool => (Words::isYes($row[$i] ?? '') ?? true) !== $isBooked);
    }

    /**
     * Where other rows have a day, this one has something we do not understand.
     *
     * @param list<string> $row
     */
    private function hasWordForDate(array $row): bool
    {
        return array_any($this->usualDates(), static fn (int $i): bool => !\in_array($row[$i] ?? '', ['', '-', '--', 'N/A', 'n/a'], true) && !Dates::looksLikeDate($row[$i]));
    }

    /**
     * @return list<int> the date columns that most rows fill in, without that of the order
     */
    private function usualDates(): array
    {
        return array_values(array_filter(
            array_diff($this->layout->dates, $this->layout->orderDates),
            fn (int $i): bool => 2 * $this->profile->dated[$i] >= $this->profile->rows && $this->profile->dated[$i] > $this->profile->undated[$i],
        ));
    }

    /**
     * Whether something in the row may mean that the money is not there. True: it says so; false: the row looks
     * unlike the others, and a balance can prove that it is booked; null: nothing.
     *
     * @param list<string> $row
     */
    private function doubt(array $row, \DateTimeImmutable $date): ?bool
    {
        $texts = [...$this->rawTexts($row), ...$this->cells($row, [...$this->layout->parties, ...$this->layout->payers])];
        if (array_any($row, static fn (string $cell): bool => StateText::isOpen($cell)) || array_any($texts, StateText::isDoubtful(...)) || StateText::isSigned($row, $this->signs)
            || array_any($texts, static fn (string $text): bool => Words::startsWithTotal($text) || ReturnText::isKind($text))) {
            return true;
        }
        // Not one minus in the file: it may be a list of what was paid out, or the sign is missing.
        if ($this->layout->isUnsigned && !$this->layout->isBankKnown && !array_any($texts, Words::saysMoneyIn(...))) {
            return false;
        }
        if (array_any($this->layout->marks, static fn (array $values, int $i): bool => \in_array(trim($row[$i] ?? '', '-'), $values, true))) {
            return false;
        }

        return array_any($this->usualDates(), function (int $i) use ($row, $date): bool {
            $other = $this->profile->dates[$i]->parse($row[$i] ?? '');

            return null === $other || (int) $date->diff($other)->format('%r%a') > self::LATEST_VALUE_DAY;
        }) ? false : null;
    }

    /**
     * UBS lists payments of today with the day of the order but without any booking date.
     *
     * @param list<string> $row
     */
    private function isOnlyOrdered(array $row): bool
    {
        return $this->hasAny($row, $this->layout->orderDates)
            && !$this->hasAny($row, array_values(array_diff($this->layout->dates, $this->layout->orderDates)));
    }

    /**
     * @param bool $isCut the file does not end with a line break, so its last row may have lost its end
     *
     * @return list<StatementLine>
     */
    public function finish(bool $isCut): array
    {
        if ($isCut && null !== $this->open && $this->isContinuing && ($this->endsInAmount || $this->lastWidth < (1 < $this->profile->rows ? $this->profile->usualCells() : $this->layout->width))) {
            $this->open = null;
            ++$this->unreadable;
        }
        $this->close();
        if ($this->lacksCurrency && [] === $this->lines) {
            throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'no currency');
        }
        $check = new BalanceCheck($this->chain);
        if ($check->isInverted) {
            throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'the balance contradicts the signs');
        }
        if ($this->layout->isUnsigned && $this->hasDebitKind && 0 === $check->confirmed) {
            throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'money in and money out cannot be told apart');
        }
        $parts = $this->partsOfMoneyOut();
        foreach ($this->lines as $position => $lines) {
            $isProven = isset($check->included[$position]);
            $isDoubtful = isset($check->leftOut[$position]) || ($this->doubts[$position] ?? false)
                || (!$isProven && (isset($this->doubts[$position]) || isset($parts[$position]) || ($this->isMixed && !$this->hasOpenRow && null === $this->layout->status)));
            if ($isDoubtful) {
                $this->lines[$position] = array_map(static fn (StatementLine $line): StatementLine => $line->withDoubt(), $lines);
            }
        }
        foreach ($check->contradicted as $position) {
            if (isset($this->lines[$position])) {
                unset($this->lines[$position]);
                ++$this->unreadable;
            }
        }

        return array_merge([], ...array_values($this->lines));
    }

    /**
     * An order to several people, and beside it the payments in it without a minus sign.
     *
     * @return array<int, true> the positions of these payments
     */
    private function partsOfMoneyOut(): array
    {
        $parts = [];
        foreach ($this->chain as $position => [$total, , $day]) {
            foreach (($total ?? 0) < 0 ? [-1, 1] : [] as $step) {
                $sum = 0;
                $found = [];
                for ($i = $position + $step; $sum < -$total && ($this->chain[$i][0] ?? 0) > 0 && $this->chain[$i][2] === $day; $i += $step) {
                    $sum += $this->chain[$i][0];
                    $found[$i] = true;
                }
                if (\count($found) > 1 && $sum === -$total) {
                    $parts += $found;
                }
            }
        }

        return $parts;
    }

    /**
     * @param list<string> $row
     */
    private function start(array $row, \DateTimeImmutable $date, int $amount): void
    {
        [$currency, $isAssumed] = $this->currency($row);
        if (null === $currency) {
            $this->lacksCurrency = true;
            $this->fail();

            return;
        }
        $this->close();
        $account = $this->iban($row, $this->layout->ownIbans);
        if (null !== $account) {
            $this->ownIbans[$account] = true;
        } elseif ([] === $this->layout->ownIbans && 1 === \count($this->ownIbans)) {
            $account = (string) array_key_first($this->ownIbans);
        }
        $balance = null === $this->layout->balance ? null : $this->profile->amounts->parse($row[$this->layout->balance] ?? '');
        $booking = new Booking($date, $amount, $currency, $balance, $isAssumed);
        [$booking->name, $booking->iban, $rest] = $this->party($row, $amount);
        $booking->texts = [...$this->purpose($row), ...$rest];
        $cells = $this->rawTexts($row);
        $booking->name ??= PayerText::name($cells, $amount > 0);
        $booking->iban ??= PayerText::iban($cells, $amount > 0, $this->ownIbans);
        $booking->bankReference = $this->bankReference($row);
        $booking->isReversal = $this->isReversal($row, $booking);
        foreach ($this->layout->isUnsigned ? $this->layout->texts : [] as $i) {
            $this->hasDebitKind = $this->hasDebitKind || Words::isDebitKind($row[$i] ?? '');
        }
        if ($amount < 0 && $this->hasAny($row, $this->layout->credits) && !$this->hasAny($row, $this->layout->debits)) {
            $booking->isReversal = true;
        }
        if (null !== $this->layout->direction && Words::isReversedDirection($row[$this->layout->direction] ?? '')) {
            $booking->isReversal = true;
        }
        $booking->account = $account;
        $booking->doubt = $this->doubt($row, $date);
        $this->open = $booking;
        $this->isContinuing = true;
    }

    /**
     * @param list<string> $row
     */
    private function isReversal(array $row, Booking $booking): bool
    {
        if (array_any($this->layout->kinds, static fn (int $i): bool => ReturnText::isKind($row[$i] ?? ''))) {
            return true;
        }
        // Without a column for the kind, the first text may be the bank's or the payer's.
        $text = $row[$this->layout->texts[0] ?? -1] ?? '';

        return $booking->amount < 0
            ? ReturnText::isKind($text) || ReturnText::isNamedIn(implode(' ', $booking->texts))
            : [] === $this->layout->kinds && ReturnText::opens($text);
    }

    /**
     * A row without date and amount: one payment of the batch above, more text, or a footer.
     *
     * @param list<string> $row
     */
    private function continue(array $row): void
    {
        if (null === $this->open || !$this->isContinuing || array_any($row, Words::isSummary(...))) {
            $this->isContinuing = false;

            return;
        }
        $detail = null === $this->layout->detail ? '' : $row[$this->layout->detail] ?? '';
        if ('' !== $detail) {
            $this->addDetail($row, $this->profile->amounts->parse($detail));

            return;
        }
        // Raiffeisen puts such a text into varying columns, a line of it can be nothing but the reference.
        $texts = $this->cells($row, array_keys($row));
        if ([] === $this->open->details) {
            $this->open->rows[] = [$row, $texts];
            array_push($this->open->texts, ...$texts);
            $this->open->isContinued = true;
        } else {
            $last = array_key_last($this->open->details);
            $this->open->details[$last]['text'] = $this->join([$this->open->details[$last]['text'], ...$texts]);
        }
    }

    /**
     * @param list<string> $row
     */
    private function addDetail(array $row, ?int $amount): void
    {
        if (null === $this->open) {
            return;
        }
        [$name, $iban, $rest] = $this->party($row, $this->open->amount);
        $currency = $row[$this->layout->currencies[$this->layout->detail ?? -1] ?? -1] ?? '';
        // A batch detail without a name column starts with the name (ZKB).
        if (null === $name && [] === $this->layout->parties) {
            $name = PayerText::name($this->rawTexts($row), $this->open->amount > 0) ?? PayerText::alone($this->texts($row)[0] ?? '');
        }
        $this->open->details[] = [
            'amount' => $amount,
            'currency' => Currency::isCode($currency) ? $currency : null,
            'name' => $name,
            'iban' => $iban,
            'text' => $this->join([...$this->purpose($row), ...$rest]),
            'bankReference' => $this->bankReference($row),
        ];
    }

    /**
     * LUKB lists the payments of a total with their amounts in a column for text: they are payments when they add up.
     */
    private function findDetails(Booking $booking): void
    {
        $rows = array_column($booking->rows, 0);
        foreach ([] === $booking->details ? array_keys($rows[0] ?? []) : [] as $column) {
            $amounts = array_map(fn (array $row): ?int => $this->profile->amounts->parse($row[$column] ?? ''), $rows);
            if (null === $amounts[0] || 0 === $amounts[0] || abs($booking->amount) !== abs(array_sum($amounts))) {
                continue;
            }
            array_splice($booking->texts, -\count(array_merge(...array_column($booking->rows, 1))));
            foreach ($rows as $i => $row) {
                $last = array_key_last($booking->details);
                if (null === $amounts[$i] && null !== $last) {
                    $booking->details[$last]['text'] = $this->join([$booking->details[$last]['text'], ...$booking->rows[$i][1]]);
                } else {
                    $row[$column] = '';
                    $this->addDetail(array_values($row), $amounts[$i]);
                }
            }

            return;
        }
    }

    private function close(): void
    {
        $booking = $this->open;
        if (null !== $booking) {
            $this->findDetails($booking);
        }
        $this->open = null;
        if (null === $booking) {
            return;
        }

        // The address may stand in the lines below the name.
        if (null === $booking->name && $booking->isContinued) {
            $booking->name = PayerText::name([implode("\n", $booking->texts)], $booking->amount > 0);
        }

        $position = \count($this->chain);
        $this->chain[] = [$booking->amount, $booking->balance, $booking->bookedOn->format('Ymd')];
        if ($booking->isContinued && array_any($booking->texts, StateText::isDoubtful(...))) {
            $booking->doubt = true;
        }
        if (null !== $booking->doubt) {
            $this->doubts[$position] = $booking->doubt;
        }
        if (0 === $booking->amount) {
            return;
        }

        $amounts = $this->split($booking);
        if (null === $amounts && null !== $booking->balance) {
            // The payments inside do not explain the total, but the balance proves it or finish() drops it.
            $amounts = [];
        }
        if (null === $amounts || !$this->isCurrencyPlausible($booking)) {
            ++$this->unreadable;

            return;
        }
        if ([] === $amounts) {
            $this->lines[$position] = [new StatementLine(
                $booking->bookedOn,
                $booking->amount,
                $booking->currency,
                $booking->name,
                $booking->iban,
                $this->join([...$booking->texts, ...array_map(fn (array $d): string => $this->join([$d['name'] ?? '', $d['text']]), $booking->details)]),
                [],
                $booking->bankReference,
                $booking->isReversal,
                accountIban: $booking->account,
            )];

            return;
        }

        foreach ($booking->details as $i => $detail) {
            $this->lines[$position][] = new StatementLine(
                $booking->bookedOn,
                $amounts[$i],
                $booking->currency,
                $detail['name'],
                $detail['iban'],
                $this->join([$detail['text'], ...$booking->texts]),
                [],
                $detail['bankReference'] ?? $booking->bankReference,
                $booking->isReversal,
                accountIban: $booking->account,
            );
        }
    }

    private function isCurrencyPlausible(Booking $booking): bool
    {
        if (!$booking->isCurrencyAssumed) {
            $this->stated[$booking->currency] = true;

            return true;
        }
        $details = array_map(
            static fn (array $detail): string => implode(' ', [$detail['name'], $detail['iban'], $detail['text'], $detail['currency']]),
            $booking->details,
        );

        return ($this->assumed[$booking->currency] ??= new CurrencyHints($booking->currency))
            ->observeBooking(implode(' ', [$booking->iban, ...$booking->texts, ...$details]), $booking->amount);
    }

    /**
     * The signed amounts of the payments in a batch booking.
     *
     * @return list<int>|null empty: read the booking as one line; null: its details contradict it
     */
    private function split(Booking $booking): ?array
    {
        $amounts = [];
        foreach ($booking->details as $detail) {
            if (null !== $detail['currency'] && $detail['currency'] !== $booking->currency) {
                // One payment in another currency: its amount only explains the booking.
                return 1 === \count($booking->details) ? [] : null;
            }
            if (null === $detail['amount']) {
                return null;
            }
            $amounts[] = $detail['amount'];
        }
        if ([] === $amounts) {
            return [];
        }
        $sum = array_sum($amounts);
        if ($sum === $booking->amount) {
            return $amounts;
        }
        // Details without signs go the way of the booking.
        if (-$sum === $booking->amount && array_all($amounts, static fn (int $a): bool => $a >= 0)) {
            return array_map(static fn (int $a): int => -$a, $amounts);
        }

        return null;
    }

    private function skip(): void
    {
        $this->close();
        $this->isContinuing = false;
    }

    /**
     * A row that is no booking, or not yet: the balance goes on without it.
     */
    public function leaveOut(): void
    {
        $this->skip();
        $this->hasOpenRow = true;
    }

    private function fail(int $rows = 1): void
    {
        $this->skip();
        $this->chain[] = [null, null, ''];
        $this->unreadable += $rows;
    }

    /**
     * Signed cents; null when the columns disagree or the sign is not certain.
     *
     * @param list<string> $row
     */
    private function amount(array $row): ?int
    {
        [$single, $isBad] = $this->singleAmount($row);
        [$pair, $isBadPair] = $this->pairAmount($row);
        if ($isBad || $isBadPair) {
            return null;
        }
        if (null === $single || null === $pair) {
            return $single ?? $pair;
        }
        if (abs($single) !== abs($pair) || ($this->layout->isSigned && $single !== $pair)) {
            return null;
        }

        return $pair;
    }

    /**
     * @param list<string> $row
     *
     * @return array{?int, bool} the amount, null when there is none; true when it is there but not certain
     */
    private function singleAmount(array $row): array
    {
        $amount = null;
        foreach ($this->layout->amounts as $i) {
            $cell = $row[$i] ?? '';
            if ('' === $cell) {
                continue;
            }
            $value = $this->profile->amounts->parse($cell);
            if (null === $value || (null !== $amount && $value !== $amount)) {
                return [null, true];
            }
            $amount = $value;
        }
        if (null === $amount || null === $this->layout->direction || 0 === $amount) {
            return [$amount, false];
        }

        $direction = Words::direction($row[$this->layout->direction] ?? '');
        if (null === $direction
            || ($amount < 0 && $direction > 0)
            || ($amount > 0 && $direction < 0 && $this->layout->isSigned)) {
            return [null, true];
        }

        return [abs($amount) * $direction, false];
    }

    /**
     * @param list<string> $row
     *
     * @return array{?int, bool} as singleAmount()
     */
    private function pairAmount(array $row): array
    {
        $isBad = false;
        $found = [];
        $hasZero = false;
        foreach ([[$this->layout->credits, 1], [$this->layout->debits, -1]] as [$columns, $sign]) {
            foreach ($columns as $i) {
                $cell = $row[$i] ?? '';
                if ('' === $cell || '-' === $cell) {
                    continue;
                }
                $value = $this->profile->amounts->parse($cell);
                if (0 === $value) {
                    $hasZero = true;
                } elseif (null !== $value && $sign > 0 && $value < 0 && $this->profile->positives($i) > $this->profile->negatives($i)) {
                    // Money that came in is taken back in the column where it stood.
                    $found[] = $value;
                } elseif (null === $value || ($sign > 0 && $value < 0) || ($sign < 0 && $value < 0 !== $this->layout->debitsAreNegative)) {
                    $isBad = true;
                } else {
                    $found[] = abs($value) * $sign;
                }
            }
        }

        return $isBad || \count($found) > 1 ? [null, true] : [$found[0] ?? ($hasZero ? 0 : null), false];
    }

    /**
     * @param list<string> $row
     *
     * @return array{?string, bool} null when unknown; true when nothing in the file states it
     */
    private function currency(array $row): array
    {
        $cell = '';
        foreach ([...$this->layout->amounts, ...$this->layout->credits, ...$this->layout->debits] as $i) {
            if ('' === ($row[$i] ?? '')) {
                continue;
            }
            $inCell = Amounts::currency($row[$i]) ?? $this->layout->headerCurrencies[$i] ?? null;
            if (null !== $inCell) {
                return [$inCell, false];
            }
            if ('' === $cell) {
                $cell = $row[$this->layout->currencies[$i] ?? -1] ?? '';
            }
        }
        if ('' !== $cell) {
            // A currency we do not know is not the one of the account.
            $currency = Currency::isCode($cell) ? $cell : Currency::find($cell);
            if (null === $currency) {
                $this->stated[$cell] = true;
            }

            return [$currency, false];
        }
        $currency = array_values($this->layout->headerCurrencies)[0] ?? $this->layout->balanceCurrency ?? $this->currency;
        if (null !== $currency) {
            return [$currency, false];
        }
        // The account's country, wherever the file names the account; then what the caller knows.
        $accounts = 1 === \count($this->ownIbans) ? [(string) array_key_first($this->ownIbans)] : [];
        foreach ([...array_map(static fn (int $i): string => $row[$i] ?? '', $this->layout->ownIbans), ...$accounts] as $account) {
            $currency ??= Currency::ofAccount($account);
        }

        return [$currency ?? $this->fallback, true];
    }

    /**
     * Name and IBAN of the other party, and what these columns say besides.
     *
     * @param list<string> $row
     *
     * @return array{?string, ?string, list<string>}
     */
    private function party(array $row, int $amount): array
    {
        $isCredit = $amount > 0;
        // Some banks keep the roles of the original payment when it is returned.
        $source = $this->iban($row, $isCredit ? $this->layout->payerIbans : $this->layout->payeeIbans);
        if (null !== $source && isset($this->ownIbans[$source])) {
            $isCredit = !$isCredit;
        }
        $name = $this->join($this->cells($row, $this->layout->parties));
        $own = $this->cells($row, $isCredit ? $this->layout->payees : $this->layout->payers);
        $rest = [];
        if ('' === $name) {
            $name = $this->join($this->cells($row, $isCredit ? $this->layout->payers : $this->layout->payees));
            $rest = '' === $name ? $own : [];
        } else {
            $rest = $this->cells($row, [...$this->layout->payers, ...$this->layout->payees]);
        }

        $iban = null;
        foreach ([...$this->layout->partyIbans, ...($isCredit ? $this->layout->payerIbans : $this->layout->payeeIbans)] as $i) {
            $cell = $row[$i] ?? '';
            $iban ??= Iban::normalise($cell);
            if (null === Iban::normalise($cell) && '' !== $cell) {
                $rest[] = $cell;
            }
        }
        if (null === $iban && [] !== $this->ownIbans) {
            $iban = $this->iban($row, $isCredit ? $this->layout->payeeIbans : $this->layout->payerIbans);
        }
        // With both accounts there and neither known as our own, a return would name us as the payer.
        $isOpen = $amount < 0 && [] === $this->ownIbans
            && null !== $this->iban($row, $this->layout->payerIbans) && null !== $this->iban($row, $this->layout->payeeIbans);
        if ($isOpen || (null !== $iban && isset($this->ownIbans[$iban]))) {
            $iban = null;
        }

        return ['' === $name ? null : $name, $iban, $rest];
    }

    /**
     * @param list<string> $row
     * @param list<int>    $columns
     */
    private function iban(array $row, array $columns): ?string
    {
        $iban = null;
        foreach ($columns as $i) {
            $iban ??= Iban::normalise($row[$i] ?? '');
        }

        return $iban;
    }

    /**
     * @param list<string> $row
     *
     * @return list<string>
     */
    private function texts(array $row): array
    {
        return $this->cells($row, $this->layout->texts);
    }

    /**
     * The texts without how the bank sorts the booking, and without what only names its kind, in the column for it.
     *
     * @param list<string> $row
     *
     * @return list<string>
     */
    private function purpose(array $row): array
    {
        $isKind = fn (int $i): bool => \in_array($i, $this->layout->categories, true) || (\in_array($i, $this->layout->kinds, true) && BankText::isKind($row[$i] ?? ''));

        return $this->cells($row, array_values(array_filter($this->layout->texts, static fn (int $i): bool => !$isKind($i))));
    }

    /**
     * @param list<string> $row
     *
     * @return list<string> the text cells as they are, without empty ones
     */
    private function rawTexts(array $row): array
    {
        $cells = [];
        foreach ($this->layout->texts as $i) {
            if ('' !== ($row[$i] ?? '')) {
                $cells[] = $row[$i];
            }
        }

        return $cells;
    }

    /**
     * @param list<string> $row
     * @param list<int>    $columns
     *
     * @return list<string> the cells that are not empty, in one line
     */
    private function cells(array $row, array $columns): array
    {
        $cells = [];
        foreach ($columns as $i) {
            $cell = trim((string) preg_replace('/\s+/u', ' ', $row[$i] ?? ''));
            if (preg_match('/^"([^"]*)"$/D', $cell, $match)) {
                $cell = $match[1];
            }
            if ('' !== $cell && 1 !== preg_match(self::SAYS_NOTHING, $cell)) {
                $cells[] = $cell;
            }
        }

        return $cells;
    }

    /**
     * Excel saves long numbers as 1,23E+26: many payments would share such a reference.
     *
     * @param list<string> $row
     */
    private function bankReference(array $row): ?string
    {
        $cell = null === $this->layout->bankReference ? '' : $row[$this->layout->bankReference] ?? '';

        return '' === $cell || preg_match('/^\d([.,]\d+)?E\+?\d+$/iD', $cell) ? null : $cell;
    }

    /**
     * @param list<string> $row
     * @param list<int>    $columns
     */
    private function hasAny(array $row, array $columns): bool
    {
        foreach ($columns as $i) {
            if ('' !== ($row[$i] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $parts
     */
    private function join(array $parts): string
    {
        return implode(' ', array_filter($parts, static fn (string $part): bool => '' !== $part));
    }
}
