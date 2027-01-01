<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement;

/**
 * One booked line of a bank statement, whatever file it came from.
 */
final readonly class StatementLine
{
    /**
     * @param \DateTimeImmutable $bookedOn      booking date (midnight UTC)
     * @param int                $amount        cents; positive = money in, negative = money out
     * @param string             $currency      ISO 4217, upper case
     * @param string|null        $payerName     the other party as the bank prints it (the ultimate debtor is in $text)
     * @param string|null        $payerIban     electronic format, or null when absent or not a valid IBAN
     * @param string             $text          everything else a human could read on the line: remittance text, structured
     *                                          references, end-to-end id, ultimate debtor; parts joined with one space
     * @param list<string>       $references    structured creditor references exactly as given (QRR, SCOR), if the file has them
     * @param string|null        $bankReference the bank's own id of this transaction (AcctSvcrRef or a CSV id column)
     * @param bool               $isReversal    the bank took back or corrected an earlier booking
     * @param bool               $isDoubtful    something in the file may mean that the money is not there: ask before it pays for a pass
     * @param string|null        $accountIban   the account it was booked on, when the file says it
     */
    public function __construct(
        public \DateTimeImmutable $bookedOn,
        public int $amount,
        public string $currency,
        public ?string $payerName,
        public ?string $payerIban,
        public string $text,
        public array $references = [],
        public ?string $bankReference = null,
        public bool $isReversal = false,
        public bool $isDoubtful = false,
        public ?string $accountIban = null,
    ) {
    }

    public function withDoubt(): self
    {
        return new self($this->bookedOn, $this->amount, $this->currency, $this->payerName, $this->payerIban, $this->text, $this->references, $this->bankReference, $this->isReversal, true, $this->accountIban);
    }
}
