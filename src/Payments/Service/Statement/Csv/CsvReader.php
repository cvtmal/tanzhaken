<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Exception\UnreadableStatement;
use App\Payments\Service\Statement\IbanText;
use App\Payments\Service\Statement\ParsedStatement;
use App\Payments\Service\Statement\StateText;

/**
 * Reads the CSV export of any bank: finds the header row, learns the notations of the file from all of
 * its rows, then reads the bookings. The file is parsed twice so that its rows are never all in memory.
 */
final class CsvReader
{
    private const DELIMITERS = [';', ',', "\t", '|'];
    private const HEADER_SEARCH_ROWS = 300;

    /**
     * @throws UnreadableStatement
     */
    public function read(string $bytes, ?string $fallbackCurrency = null): ParsedStatement
    {
        $text = CsvText::decode($bytes) ?? throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'not a text file');
        $unwrapped = null;
        $table = $this->withHeader($text, $fallbackCurrency);
        if (null === $table) {
            $unwrapped = CsvText::unwrap($text);
            $table = null === $unwrapped ? null : $this->withHeader($unwrapped, $fallbackCurrency);
        }
        $table ??= $this->withoutHeader($text, $fallbackCurrency);
        if (null === $table && null !== $unwrapped) {
            $table = $this->withoutHeader($unwrapped, $fallbackCurrency);
        }

        return $table ?? throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'no date and amount columns');
    }

    private function withHeader(string $text, ?string $fallbackCurrency): ?ParsedStatement
    {
        $delimiter = $header = null;
        foreach ([false, true] as $isGuessing) {
            $best = 0;
            foreach (self::DELIMITERS as $candidate) {
                foreach ($this->firstRows($text, $candidate) as $row) {
                    $score = \count(Columns::fromHeader($row, $isGuessing)->roles ?? []);
                    if ($score > $best) {
                        $best = $score;
                        $delimiter = $candidate;
                        $header = $row;
                    }
                }
            }
            if (null !== $header) {
                break;
            }
        }
        if (null === $delimiter || null === $header) {
            return null;
        }

        $sample = $this->firstRows($text, $delimiter);
        $sample = \array_slice($sample, 1 + (int) array_search($header, $sample, true));

        // First pass: a file may have several tables, one per account.
        $tables = [];
        $current = null;
        $preamble = [];
        $signs = [];
        foreach (CsvText::rows($text, $delimiter) as $row) {
            $columns = Columns::fromHeader($row, $row === $header);
            $signs[] = \count($row) < 10 ? StateText::legend(trim(implode(' ', $row))) : null;
            if (null !== $columns) {
                $columns = ColumnCheck::apply($columns, $sample);
                $current = \count($tables);
                $tables[] = [$columns, new Profile($columns)];
            } elseif (null !== $current) {
                $tables[$current][1]->observe($row);
            } elseif ([] !== $row) {
                $preamble[] = $row;
            }
        }

        return $this->bookings($text, $delimiter, $tables, $preamble, $fallbackCurrency, $header, array_values(array_unique(array_filter($signs))));
    }

    private function withoutHeader(string $text, ?string $fallbackCurrency): ?ParsedStatement
    {
        foreach (self::DELIMITERS as $delimiter) {
            $columns = HeaderlessTable::columns($this->firstRows($text, $delimiter));
            if (null === $columns) {
                continue;
            }
            $profile = new Profile($columns);
            foreach (CsvText::rows($text, $delimiter) as $row) {
                $profile->observe($row);
            }

            return $this->bookings($text, $delimiter, [[$columns, $profile]], [], $fallbackCurrency);
        }

        return null;
    }

    /**
     * @param list<array{Columns, Profile}> $tables   one without header names when the file has no header
     * @param list<list<string>>            $preamble
     * @param list<string>|null             $header
     * @param list<string>                  $signs    that the file explains as "not booked"
     */
    private function bookings(string $text, string $delimiter, array $tables, array $preamble, ?string $fallbackCurrency, ?array $header = null, array $signs = []): ParsedStatement
    {
        $currency = $this->preambleCurrency($preamble);
        $accounts = $this->preambleAccounts($preamble);
        $bank = BankName::guess($tables[0][0], array_map(static fn (array $row): string => implode(' ', $row), $preamble));

        /** @var list<TableReader> $readers */
        $readers = [];
        $next = 0;
        $reader = null;
        $section = new Section();
        $hasBalance = array_any($tables, static fn (array $table): bool => $table[0]->has(Role::Balance));
        foreach (CsvText::rows($text, $delimiter) as $row) {
            if (null !== $header ? null !== Columns::fromHeader($row, $row === $header) : 0 === $next) {
                [$columns, $profile] = $tables[$next++];
                if (0 === $profile->rows && $profile->hasUnreadableAmounts) {
                    throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'no amounts');
                }
                // Another account may begin with another table.
                $currency = 1 === $next ? $currency : $this->preambleCurrency($section->above) ?? $currency;
                $own = 1 === $next ? [] : $this->preambleAccounts($section->above);
                // A statement without bookings is fine.
                $reader = 0 === $profile->rows ? null : new TableReader(Layout::resolve($columns, $profile), $profile, $currency ?? $columns->currency, $fallbackCurrency, [] === $own ? $accounts : $own, $signs);
                if (null !== $reader) {
                    $readers[] = $reader;
                }
                $section->startTable();
                // Beside a list with a balance, one without may be about money that is not in it.
                $section->isMixed = $section->isMixed || ($hasBalance && !$columns->has(Role::Balance));
                if (null !== $header) {
                    continue;
                }
            }
            $section->read($row);
            if ($section->isOpen) {
                $reader?->leaveOut();
            } elseif (null !== $reader) {
                $reader->isMixed = $reader->isMixed || $section->isMixed;
                $reader->currency = $section->currency ?? $reader->currency;
                $reader->read($row);
            }
        }

        // One table that cannot be trusted refuses the whole file: nobody would notice the gap.
        $lines = [];
        $unreadable = 0;
        foreach ($readers as $reader) {
            array_push($lines, ...$reader->finish(!str_ends_with($text, "\n")));
            $unreadable += $reader->unreadable;
            $accounts += $reader->ownIbans;
        }

        if (null !== $header && null === Columns::fromHeader($header) && $unreadable >= \count($lines)) {
            throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'no certain columns');
        }
        $this->refuseWrongCurrency($readers, $tables, $preamble, $bank);

        return new ParsedStatement(
            null === $bank ? 'CSV' : "CSV ($bank)",
            1 === \count($accounts) ? array_key_first($accounts) : null,
            $lines,
            $unreadable,
        );
    }

    /**
     * @param list<TableReader>             $readers
     * @param list<array{Columns, Profile}> $tables
     * @param list<list<string>>            $preamble
     */
    private function refuseWrongCurrency(array $readers, array $tables, array $preamble, ?string $bank): void
    {
        // A label with a currency we do not know states one all the same.
        $isUnknown = array_any($preamble, static fn (array $row): bool => self::isCurrencyLabel($row[0] ?? '') && '' !== implode('', \array_slice($row, 1)));
        foreach ($readers as $reader) {
            foreach ($reader->assumed as $currency => $hints) {
                $hints->observeFile(
                    array_merge([], ...array_map(static fn (array $table): array => $table[0]->headers, $tables)),
                    array_merge([], ...$preamble),
                    null === $bank ? null : BankName::currency($bank),
                );
                foreach ($tables as [, $profile]) {
                    $hints->observeNotation($profile->amounts);
                }
                $isStatedElsewhere = array_any($readers, static fn (TableReader $other): bool => [] !== array_diff_key($other->stated, [$currency => true]));
                if ($isUnknown || $isStatedElsewhere || $hints->areAgainstIt()) {
                    throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'no currency, and signs of another one than '.$currency);
                }
            }
        }
    }

    /**
     * @return list<list<string>>
     */
    private function firstRows(string $text, string $delimiter): array
    {
        $rows = [];
        foreach (CsvText::rows($text, $delimiter) as $row) {
            if ([] !== $row) {
                $rows[] = $row;
            }
            if (\count($rows) >= self::HEADER_SEARCH_ROWS) {
                break;
            }
        }

        return $rows;
    }

    /**
     * @param list<list<string>> $preamble
     *
     * @return array<string, true>
     */
    private function preambleAccounts(array $preamble): array
    {
        $accounts = [];
        foreach ($preamble as $row) {
            // What the export was filtered by is somebody else's account.
            if (preg_match('/(?<!\pL)(filter|such|suche|search|recherche|ricerca|gegenkonto|partner|empf(ä|ae)nger|auftraggeber|zahler|payer|counterparty|contrepartie|controparte)/iu', implode(' ', $row))) {
                continue;
            }
            foreach ($row as $cell) {
                foreach (IbanText::find($cell) as $iban) {
                    $accounts[$iban] = true;
                }
            }
        }

        return $accounts;
    }

    private static function isCurrencyLabel(string $cell): bool
    {
        return 1 === preg_match('/^(wahrung|kontowahrung|bewertetin|currency|valuedin|devise|monnaie|evalueen|divisa|moneta|valutatoin)/', CsvText::key($cell));
    }

    /**
     * The currency next to a label, else the only one named above the header.
     *
     * @param list<list<string>> $preamble
     */
    private function preambleCurrency(array $preamble): ?string
    {
        foreach ($preamble as $row) {
            if (self::isCurrencyLabel($row[0] ?? '')) {
                $currency = Currency::find(implode(' ', $row));
                if (null !== $currency) {
                    return $currency;
                }
            }
        }

        return Currency::find(implode(' ', array_merge([], ...$preamble)));
    }
}
