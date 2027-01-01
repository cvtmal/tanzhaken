<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Camt;

use App\Payments\Service\Code\Iban;
use App\Payments\Service\Statement\BankText;
use App\Payments\Service\Statement\ReturnText;
use App\Payments\Service\Statement\StateText;

/**
 * One TxDtls of an entry, reduced to what a statement line needs.
 */
final readonly class Transaction
{
    /** Where versions and banks put a detail's own amount, best first. */
    private const AMOUNT_PATHS = ['Amt', 'AmtDtls/TxAmt/Amt', 'AmtDtls/InstdAmt/Amt', 'AmtDtls/CntrValAmt/Amt'];

    /**
     * @param array<string, array{?int, ?string}> $amounts    cents and currency by path; null cents when unreadable
     * @param int|null                            $sign       1 credit, -1 debit, null when the detail does not say
     * @param list<string>                        $references
     */
    private function __construct(
        public array $amounts,
        public ?int $sign,
        public bool $isReturn,
        public bool $isDoubtful,
        public bool $hasCharges,
        public ?string $debtorName,
        public ?string $debtorIban,
        public ?string $creditorName,
        public ?string $creditorIban,
        public string $text,
        public array $references,
        public ?string $bankReference,
    ) {
    }

    public static function fromElement(Element $details): self
    {
        $amounts = [];
        foreach (self::AMOUNT_PATHS as $path) {
            $amount = $details->first($path);
            if (null !== $amount) {
                $amounts[$path] = [self::cents($amount->text), $amount->currency];
            }
        }

        $references = $details->texts('RmtInf/Strd/CdtrRefInf/Ref');
        $debtorName = $details->text('RltdPties/Dbtr/Nm', 'RltdPties/Dbtr/Pty/Nm');

        return new self(
            $amounts,
            self::sign($details->text('CdtDbtInd')),
            null !== $details->first('RtrInf') || self::isTrue($details->text('RvslInd')) || self::isReturnCode($details),
            self::isDoubt($details, 'AddtlTxInf'),
            null !== $details->first('Chrgs'),
            $debtorName,
            self::iban($details, 'RltdPties/DbtrAcct/Id/IBAN'),
            $details->text('RltdPties/Cdtr/Nm', 'RltdPties/Cdtr/Pty/Nm'),
            self::iban($details, 'RltdPties/CdtrAcct/Id/IBAN'),
            implode(' ', array_filter([
                ...$details->texts('RmtInf/Ustrd'),
                ...$references,
                // PostFinance puts processing marks there.
                ...preg_grep('/^\?[A-Z]+\?/', $details->texts('RmtInf/Strd/AddtlRmtInf'), \PREG_GREP_INVERT) ?: [],
                ...$details->texts('RmtInf/Strd/RfrdDocInf/Nb'),
                $details->text('RltdPties/UltmtDbtr/Nm', 'RltdPties/UltmtDbtr/Pty/Nm'),
                $details->text('RltdPties/UltmtCdtr/Nm', 'RltdPties/UltmtCdtr/Pty/Nm'),
                // Some banks put the payer into the address lines only.
                ...(null === $debtorName ? [
                    ...$details->texts('RltdPties/Dbtr/PstlAdr/AdrLine'),
                    ...$details->texts('RltdPties/Dbtr/Pty/PstlAdr/AdrLine'),
                ] : []),
                self::given($details->text('Refs/EndToEndId')),
                ...$details->texts('RtrInf/AddtlInf'),
                ...array_filter($details->texts('AddtlTxInf'), static fn (string $text): bool => !BankText::isKind($text)),
            ], static fn (?string $part): bool => null !== $part && '' !== $part)),
            $references,
            self::given($details->text('Refs/AcctSvcrRef')),
        );
    }

    /**
     * An XML decimal as cents; null when it is not one or has fractions of a cent.
     */
    public static function cents(string $amount): ?int
    {
        if (!preg_match('/^\+?(\d{1,13})(?:\.(\d{0,2})0*)?$/D', $amount, $match)) {
            return null;
        }

        return (int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0');
    }

    public static function sign(?string $indicator): ?int
    {
        return match ($indicator) {
            'CRDT' => 1,
            'DBIT' => -1,
            default => null,
        };
    }

    /**
     * Null for the placeholders banks write when there is no value.
     */
    public static function given(?string $reference): ?string
    {
        return null === $reference || preg_match('/^(NOT[ _-]?PROVIDED|NONREF|NONE|N\/A)$/iD', $reference) ? null : $reference;
    }

    /**
     * The bank transaction code says that a payment came back: ISO sub-families, or the German
     * business transaction codes 108 and 109 (direct debit returned) and 159 (transfer returned).
     */
    public static function isReturnCode(Element $element): bool
    {
        return \in_array($element->text('BkTxCd/Domn/Fmly/SubFmlyCd'), ['RRTN', 'RPCR', 'UPDD', 'RCDD', 'PRDD', 'UPCT', 'UPCQ', 'CQRV', 'RPBC', 'ARPD', 'RVSL'], true)
            || 1 === preg_match('/^[A-Z]{4}\+(108|109|159)(\+|$)/', $element->text('BkTxCd/Prtry/Cd') ?? '');
    }

    public static function isTrue(?string $value): bool
    {
        return \in_array(strtolower($value ?? ''), ['true', '1'], true);
    }

    /**
     * What the bank says about the payment may mean that the money is not there: an adjustment, a fee, or a word like
     * "Vorabinformation".
     */
    public static function isDoubt(Element $element, string $information): bool
    {
        return \in_array($element->text('BkTxCd/Domn/Fmly/SubFmlyCd'), ['CAJT', 'DAJT', 'ADJT', 'COMM', 'CHRG', 'FEES'], true)
            || array_any($element->texts($information), static fn (string $text): bool => StateText::isDoubtful($text) || StateText::isOpen($text) || ReturnText::isKind($text));
    }

    private static function iban(Element $details, string $path): ?string
    {
        $iban = $details->text($path);

        return null === $iban ? null : Iban::normalise($iban);
    }
}
