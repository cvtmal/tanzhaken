<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Camt;

use App\Payments\Exception\UnreadableStatement;
use App\Payments\Service\Code\Iban;
use App\Payments\Service\Statement\BankText;
use App\Payments\Service\Statement\ParsedStatement;
use App\Payments\Service\Statement\ReturnText;
use App\Payments\Service\Statement\StatementLine;
use App\Payments\Service\Statement\StatementReader;

/**
 * Reads ISO 20022 camt.052, camt.053 and camt.054 of any version, streaming entry by entry.
 */
final class CamtReader
{
    private const MESSAGES = [
        'BkToCstmrAcctRpt' => 'camt.052',
        'BkToCstmrStmt' => 'camt.053',
        'BkToCstmrDbtCdtNtfctn' => 'camt.054',
    ];
    private const CONTAINERS = ['Rpt', 'Stmt', 'Ntfctn'];

    public static function looksLikeXml(string $bytes): bool
    {
        $start = ltrim(str_replace("\0", '', substr($bytes, 0, 200)), "\u{FEFF}\xFE\xFF \t\r\n");

        return 1 === preg_match('/^<(\?xml|!--|!DOCTYPE|[A-Za-z_])/i', $start);
    }

    /**
     * @param iterable<string> $documents XML files that belong to one upload
     *
     * @throws UnreadableStatement
     */
    public function read(iterable $documents): ParsedStatement
    {
        $formats = [];
        $accounts = [];
        $unreadable = 0;
        $read = 0;
        $union = new StatementUnion();
        foreach ($documents as $xml) {
            foreach ($this->containers($xml) as [$format, $account, $lines, $unread]) {
                $formats[$format] = true;
                if (null !== $account) {
                    $accounts[$account] = true;
                }
                $read += \count($lines);
                if ($read > StatementReader::MAX_LINES) {
                    throw new UnreadableStatement(UnreadableStatement::TOO_LARGE, 'entries');
                }
                $union->add($lines, $format);
                $unreadable += $unread;
            }
        }
        if ([] === $formats) {
            throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'no camt message');
        }

        return new ParsedStatement(
            implode(', ', array_keys($formats)),
            1 === \count($accounts) ? (string) array_key_first($accounts) : null,
            $union->lines(),
            $unreadable,
        );
    }

    /**
     * @return \Generator<int, array{string, ?string, list<StatementLine>, int}> format, account, lines, unreadable entries
     */
    private function containers(string $xml): \Generator
    {
        $xml = ltrim($xml, " \t\r\n");
        // No bank sends a document type; refusing it closes entity expansion and external entities.
        if (false !== stripos($xml, '<!DOCTYPE')) {
            throw new UnreadableStatement(UnreadableStatement::BROKEN, 'DOCTYPE');
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = null;
        try {
            $reader = \XMLReader::XML($xml, null, \LIBXML_NONET | \LIBXML_COMPACT);
            if (!$reader instanceof \XMLReader) {
                throw new UnreadableStatement(UnreadableStatement::BROKEN, 'XML');
            }

            $format = null;
            while ($reader->read()) {
                if (\XMLReader::DOC_TYPE === $reader->nodeType) {
                    throw new UnreadableStatement(UnreadableStatement::BROKEN, 'DOCTYPE');
                }
                if (\XMLReader::ELEMENT !== $reader->nodeType) {
                    continue;
                }
                if (isset(self::MESSAGES[$reader->localName])) {
                    $format = preg_match('/camt\.05[234]\.\d{3}\.\d{2}/', $reader->namespaceURI, $match)
                        ? $match[0]
                        : self::MESSAGES[$reader->localName];
                    // A message without any statement in it is still a readable file.
                    yield [$format, null, [], 0];
                } elseif (null !== $format && \in_array($reader->localName, self::CONTAINERS, true)) {
                    yield [$format, ...$this->container($reader)];
                }
            }
            $error = array_filter(libxml_get_errors(), static fn (\LibXMLError $e): bool => \LIBXML_ERR_FATAL === $e->level);
            if ([] !== $error) {
                throw new UnreadableStatement(UnreadableStatement::BROKEN, trim(reset($error)->message));
            }
        } finally {
            if ($reader instanceof \XMLReader) {
                $reader->close();
            }
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return array{?string, list<StatementLine>, int}
     */
    private function container(\XMLReader $reader): array
    {
        $account = null;
        $lines = [];
        $unreadable = 0;
        foreach ($this->children($reader) as $name) {
            if ('Acct' === $name) {
                $iban = Element::read($reader)->text('Id/IBAN');
                $account = null === $iban ? null : Iban::normalise($iban);
            } elseif ('Ntry' === $name) {
                $entry = $this->entry($reader, $account);
                if (null === $entry) {
                    ++$unreadable;
                } else {
                    array_push($lines, ...$entry);
                }
                if (\count($lines) > StatementReader::MAX_LINES) {
                    throw new UnreadableStatement(UnreadableStatement::TOO_LARGE, 'entries');
                }
            }
        }

        return [$account, $lines, $unreadable];
    }

    /**
     * Steps through the child elements of the element the reader stands on.
     *
     * @return \Generator<int, string>
     */
    private function children(\XMLReader $reader): \Generator
    {
        if ($reader->isEmptyElement) {
            return;
        }
        $depth = $reader->depth;
        while ($reader->read() && $reader->depth > $depth) {
            if (\XMLReader::ELEMENT === $reader->nodeType && $reader->depth === $depth + 1) {
                yield $reader->localName;
            }
        }
    }

    /**
     * @return list<StatementLine>|null null when the entry is booked but cannot be read with certainty
     */
    private function entry(\XMLReader $reader, ?string $account): ?array
    {
        $fields = [];
        $transactions = [];
        $announced = 0;
        foreach ($this->children($reader) as $name) {
            if ('NtryDtls' !== $name) {
                $fields[] = Element::read($reader);
                continue;
            }
            foreach ($this->children($reader) as $detail) {
                if ('TxDtls' === $detail) {
                    $transactions[] = Transaction::fromElement(Element::read($reader));
                } elseif ('Btch' === $detail) {
                    $announced += (int) Element::read($reader)->text('NbOfTxs');
                }
            }
        }
        $entry = new Element('Ntry', '', null, $fields);

        $status = $entry->text('Sts', 'Sts/Cd', 'Sts/Prtry');
        if (null !== $status && 'BOOK' !== $status) {
            return [];
        }
        $amount = $entry->first('Amt');
        $cents = null === $amount ? null : Transaction::cents($amount->text);
        $sign = Transaction::sign($entry->text('CdtDbtInd'));
        $currency = $amount->currency ?? '';
        $bookedOn = $this->date($entry);
        if (null === $status || null === $cents || null === $sign || null === $bookedOn || !preg_match('/^[A-Z]{3}$/D', $currency)) {
            return null;
        }
        if (0 === $cents) {
            return [];
        }

        $isReversal = Transaction::isTrue($entry->text('RvslInd')) || Transaction::isReturnCode($entry);
        $information = $entry->text('AddtlNtryInf');
        $isDoubtful = $sign > 0 && Transaction::isDoubt($entry, 'AddtlNtryInf');
        $isReversal = $isReversal || ($sign < 0 && ReturnText::isNamedIn(mb_substr($information ?? '', 0, 120)));
        $information = null === $information || BankText::isKind($information) ? null : $information;
        $bankReference = Transaction::given($entry->text('AcctSvcrRef'));

        $amounts = $this->split($transactions, $sign * $cents, $currency, $entry, $announced);
        if (null === $amounts) {
            return null;
        }
        if ([] === $amounts) {
            $references = array_merge([], ...array_map(static fn (Transaction $t): array => $t->references, $transactions));

            return [new StatementLine(
                $bookedOn,
                $sign * $cents,
                $currency,
                null,
                null,
                $this->join(...[...array_map(
                    static fn (Transaction $t): string => trim(($sign > 0 ? $t->debtorName : $t->creditorName).' '.$t->text),
                    $transactions,
                ), $information]),
                $references,
                $bankReference,
                $isReversal,
                $isDoubtful || array_any($transactions, static fn (Transaction $t): bool => $t->isDoubtful),
                $account,
            )];
        }

        $lines = [];
        foreach ($transactions as $i => $transaction) {
            if (0 === $amounts[$i]) {
                continue;
            }
            $reversal = $isReversal || $transaction->isReturn;
            [$name, $iban] = $this->otherParty($transaction, $amounts[$i] > 0, $reversal, $account);
            $lines[] = new StatementLine(
                $bookedOn,
                $amounts[$i],
                $currency,
                $name,
                $iban,
                $this->join($transaction->text, $information),
                $transaction->references,
                $transaction->bankReference ?? $bankReference,
                $reversal,
                $isDoubtful || $transaction->isDoubtful,
                $account,
            );
        }

        return $lines;
    }

    /**
     * The signed amount of every transaction of the entry. They must add up to the entry.
     *
     * @param list<Transaction> $transactions
     *
     * @return list<int>|null an empty list when the details have no amounts of their own, null when they contradict the entry
     */
    private function split(array $transactions, int $total, string $currency, Element $entry, int $announced): ?array
    {
        if ([] === $transactions) {
            return [];
        }

        $entrySign = $total <=> 0;
        // The bank lists only some payments of a collective order. Money out is right as one line; of
        // money in, somebody's payment would be missing.
        if ($announced > \count($transactions) && $entrySign < 0 && array_all($transactions, static fn (Transaction $t): bool => [] === $t->amounts && 1 !== $t->sign)) {
            return [];
        }

        $paths = [];
        foreach ($transactions as $transaction) {
            foreach ($transaction->amounts as $path => [$cents, $detailCurrency]) {
                // An amount of zero for the only payment of an entry means that it is not given.
                if (0 === $cents && 1 === \count($transactions)) {
                    continue;
                }
                if (null === $detailCurrency || $detailCurrency === $currency) {
                    $paths[$path] = true;
                }
            }
        }
        $charges = $this->includedCharges($entry);
        foreach (array_keys($paths) as $path) {
            $amounts = [];
            foreach ($transactions as $transaction) {
                [$cents, $detailCurrency] = $transaction->amounts[$path] ?? [null, null];
                if (null === $cents || (null !== $detailCurrency && $detailCurrency !== $currency)) {
                    continue 2;
                }
                $amounts[] = $cents * ($transaction->sign ?? $entrySign);
            }
            $sum = array_sum($amounts);
            if ($sum === $total || (0 !== $charges && $sum + $charges === $total && \count($amounts) > 1)) {
                return $amounts;
            }
        }

        if (1 === \count($transactions)) {
            $only = $transactions[0];
            // One payment is the whole entry. A different amount is explained by charges or an exchange.
            $explained = [] === $paths || $only->hasCharges || null !== $entry->first('Chrgs')
                || [] !== array_filter($only->amounts, static fn (array $a): bool => null !== $a[1] && $a[1] !== $currency);

            return $explained && $announced < 2 && (null === $only->sign || $only->sign === $entrySign) ? [$total] : null;
        }

        return [] === $paths ? [] : null;
    }

    /**
     * Signed cents of the charges the bank already took off the entry (version 02 has no Rcrd level).
     */
    private function includedCharges(Element $entry): int
    {
        $charges = 0;
        foreach ([...$entry->all('Chrgs/Rcrd'), ...$entry->all('Chrgs')] as $record) {
            if (\in_array($record->text('ChrgInclInd'), ['true', '1'], true)) {
                $charge = Transaction::cents($record->text('Amt') ?? '') ?? 0;
                $charges += 'CRDT' === $record->text('CdtDbtInd') ? $charge : -$charge;
            }
        }

        return $charges;
    }

    /**
     * Name and IBAN of who paid us or whom we paid. In a returned payment the roles are those of the
     * original one, so the account's own IBAN decides when the file has it.
     *
     * @return array{?string, ?string}
     */
    private function otherParty(Transaction $transaction, bool $isCredit, bool $isReversal, ?string $account): array
    {
        $debtor = [$transaction->debtorName, $transaction->debtorIban];
        $creditor = [$transaction->creditorName, $transaction->creditorIban];
        if (null !== $account && $transaction->debtorIban !== $transaction->creditorIban) {
            if ($transaction->debtorIban === $account) {
                return $creditor;
            }
            if ($transaction->creditorIban === $account) {
                return $debtor;
            }
        }

        return $isCredit !== $isReversal ? $debtor : $creditor;
    }

    private function date(Element $entry): ?\DateTimeImmutable
    {
        $date = $entry->text('BookgDt/Dt', 'BookgDt/DtTm') ?? $entry->text('ValDt/Dt', 'ValDt/DtTm');
        if (null === $date || !preg_match('/^(\d{4})-(\d{2})-(\d{2})(?=$|[TZ+-])/', $date, $match)
            || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return null;
        }

        return new \DateTimeImmutable("$match[1]-$match[2]-$match[3] 00:00:00", new \DateTimeZone('UTC'));
    }

    private function join(?string ...$parts): string
    {
        return implode(' ', array_filter($parts, static fn (?string $part): bool => null !== $part && '' !== $part));
    }
}
