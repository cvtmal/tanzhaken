<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Exception\UnreadableStatement;

/**
 * The bytes of a CSV file as UTF-8 text, and its rows.
 */
final class CsvText
{
    /** Empty lines and the lines of a long text included: several per booking. */
    private const MAX_ROWS = 100_000;

    /**
     * Null when the bytes are not text (a photo, a PDF, a spreadsheet).
     */
    public static function decode(string $bytes): ?string
    {
        if (str_starts_with($bytes, '%PDF') || str_starts_with($bytes, "\xD0\xCF\x11\xE0")) {
            return null;
        }
        if (str_starts_with($bytes, "\u{FEFF}")) {
            $text = substr($bytes, 3);
        } elseif (str_starts_with($bytes, "\xFF\xFE")) {
            $text = self::convert(substr($bytes, 2), 'UTF-16LE');
        } elseif (str_starts_with($bytes, "\xFE\xFF")) {
            $text = self::convert(substr($bytes, 2), 'UTF-16BE');
        } else {
            $head = substr($bytes, 0, 1000);
            $zeros = substr_count($head, "\0");
            if ($zeros > \strlen($head) / 3) {
                $text = self::convert($bytes, "\0" === $head[0] ? 'UTF-16BE' : 'UTF-16LE');
            } else {
                $text = $bytes;
            }
        }
        if (!preg_match('//u', $text)) {
            // Older exports are ISO-8859-15, where the euro has the place of the general currency sign.
            $text = str_replace('¤', '€', self::convert($text, 'Windows-1252'));
        }
        $text = rtrim($text, "\0\x1A");
        if ('' === $text || preg_match('/[\x00-\x08\x0E-\x1F]/', $text)) {
            return null;
        }

        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * The cells of every row, trimmed, without the ="..." that keeps Excel from changing them. An empty
     * line is an empty list.
     *
     * @return \Generator<int, list<string>>
     *
     * @throws UnreadableStatement more rows than any statement has
     */
    public static function rows(string $text, string $delimiter): \Generator
    {
        $stream = fopen('php://memory', 'r+');
        if (false === $stream) {
            throw new \RuntimeException('No memory stream.');
        }
        fwrite($stream, $text);
        rewind($stream);
        $count = 0;
        try {
            while (false !== $row = fgetcsv($stream, null, $delimiter, '"', '')) {
                if (++$count > self::MAX_ROWS) {
                    throw new UnreadableStatement(UnreadableStatement::TOO_LARGE, 'rows');
                }
                $cells = array_map(self::cell(...), $row);
                yield '' === implode('', $cells) ? [] : $cells;
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * An open quote makes the parser put whole rows into one cell.
     *
     * @param list<string> $row
     */
    public static function hasRowInside(array $row): bool
    {
        return array_any($row, static fn (string $cell): bool => str_contains($cell, "\n")
            && 1 === preg_match('/\n[^\n]*(?:[;,\t|][^;,\t|\n]*){'.max(3, \count($row) - 3).'}/', $cell));
    }

    /**
     * Rows that Excel wrapped as a whole into one quoted cell, unwrapped; null when the file has none.
     */
    public static function unwrap(string $text): ?string
    {
        $lines = [];
        $wrapped = 0;
        foreach (self::rows($text, "\0") as $row) {
            $line = $row[0] ?? '';
            $lines[] = $line;
            $wrapped += (int) (preg_match('/[;,\t|]/', $line) && !str_contains($line, "\n"));
        }
        $unwrapped = implode("\n", $lines);

        return $wrapped > 1 && preg_match('/^"/m', $text) && $unwrapped !== $text ? $unwrapped : null;
    }

    /**
     * A name for comparing words: lower case, no accents, no punctuation, "ae" as "a".
     */
    public static function key(string $words): string
    {
        $words = (string) preg_replace('/[^a-z0-9]+/', '', self::plain($words));

        return str_replace(['ae', 'oe', 'ue'], ['a', 'o', 'u'], $words);
    }

    /**
     * Lower case without accents, one blank between words.
     */
    public static function words(string $text): string
    {
        $words = (string) preg_replace(['/[^\p{L}\p{N}]+/u', '/[^a-z0-9 ]+/', '/ {2,}/'], [' ', '', ' '], self::plain($text));

        return trim(str_replace(['ae', 'oe', 'ue'], ['a', 'o', 'u'], $words));
    }

    private static function plain(string $text): string
    {
        return strtr(mb_strtolower($text), [
            'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'à' => 'a', 'â' => 'a', 'á' => 'a', 'é' => 'e', 'è' => 'e',
            'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ì' => 'i', 'ô' => 'o', 'ò' => 'o', 'ù' => 'u', 'û' => 'u',
            'ç' => 'c', 'œ' => 'o', '€' => '',
        ]);
    }

    private static function cell(?string $cell): string
    {
        $cell = trim($cell ?? '');
        if (str_starts_with($cell, '=')) {
            $cell = trim(substr($cell, 1), ' "');
        }
        // Or the apostrophe: 'DE12345'.
        if (str_starts_with($cell, "'") && preg_match('/^\'([A-Z0-9]{5,40})\'?$/D', $cell, $match)) {
            $cell = $match[1];
        }
        if (str_contains($cell, "\u{A0}")) {
            $cell = mb_trim($cell);
        }

        return $cell;
    }

    private static function convert(string $bytes, string $encoding): string
    {
        if (str_starts_with($encoding, 'UTF-16') && 1 === \strlen($bytes) % 2) {
            // Half a character is missing somewhere, and everything after it is garbage.
            return '';
        }
        $text = mb_convert_encoding($bytes, 'UTF-8', $encoding);

        return \is_string($text) ? $text : '';
    }
}
