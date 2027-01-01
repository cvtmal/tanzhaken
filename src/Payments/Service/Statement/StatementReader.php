<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement;

use App\Payments\Exception\UnreadableStatement;
use App\Payments\Service\Statement\Camt\CamtReader;
use App\Payments\Service\Statement\Csv\CsvReader;

/**
 * Reads an uploaded statement file of any supported kind. The content decides, never the file name.
 */
final class StatementReader
{
    public const MAX_BYTES = 25_000_000;

    /** Bookings in one upload, those that a second file of a ZIP repeats included. */
    public const MAX_LINES = 50_000;

    /** Cents: the largest number of a 32-bit INT. */
    private const MAX_AMOUNT = 2_147_483_647;

    /** All XML files of one ZIP together, unpacked. */
    private const MAX_UNPACKED_BYTES = 60_000_000;
    private const MAX_ZIP_FILES = 1000;

    public function __construct(
        private readonly CamtReader $camt = new CamtReader(),
        private readonly CsvReader $csv = new CsvReader(),
    ) {
    }

    /**
     * @param string|null $fallbackCurrency the currency of the account the file should be from; used only when a
     *                                      CSV neither names a currency nor its account nor hints at another one
     *
     * @throws UnreadableStatement
     */
    public function read(string $bytes, ?string $fallbackCurrency = null): ParsedStatement
    {
        if (\strlen($bytes) > self::MAX_BYTES) {
            throw new UnreadableStatement(UnreadableStatement::TOO_LARGE);
        }
        if ('' === trim($bytes, " \t\r\n\0\u{FEFF}")) {
            throw new UnreadableStatement(UnreadableStatement::EMPTY);
        }
        if (str_starts_with($bytes, "PK\x03\x04")) {
            return self::storable($this->camt->read($this->unzip($bytes)));
        }
        if (CamtReader::looksLikeXml($bytes)) {
            return self::storable($this->camt->read([$bytes]));
        }

        $statement = $this->csv->read($bytes, $fallbackCurrency);
        if (\count($statement->lines) > self::MAX_LINES) {
            throw new UnreadableStatement(UnreadableStatement::TOO_LARGE, 'lines');
        }

        return self::storable($statement);
    }

    /**
     * An amount above 21 million has no place in the database column: such a line counts as unreadable.
     */
    private static function storable(ParsedStatement $statement): ParsedStatement
    {
        $lines = array_values(array_filter($statement->lines, static fn (StatementLine $line): bool => abs($line->amount) <= self::MAX_AMOUNT));
        $left = \count($statement->lines) - \count($lines);

        return 0 === $left ? $statement : new ParsedStatement($statement->format, $statement->accountIban, $lines, $statement->unreadable + $left);
    }

    /**
     * The XML files of the archive, one at a time so that only one is in memory.
     *
     * @return \Generator<int, string>
     */
    private function unzip(string $bytes): \Generator
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new UnreadableStatement(UnreadableStatement::UNKNOWN_FORMAT, 'ZIP support is not installed');
        }
        $path = tempnam(sys_get_temp_dir(), 'statement');
        if (false === $path) {
            throw new \RuntimeException('No temporary file for the uploaded ZIP.');
        }

        $zip = new \ZipArchive();
        $open = false;
        try {
            file_put_contents($path, $bytes);
            $open = true === $zip->open($path, \ZipArchive::RDONLY);
            // The open archive stays readable. Gone now, the file is not left behind when PHP stops at a limit.
            @unlink($path);
            if (!$open) {
                throw new UnreadableStatement(UnreadableStatement::BROKEN, 'ZIP');
            }
            if ($zip->numFiles > self::MAX_ZIP_FILES) {
                throw new UnreadableStatement(UnreadableStatement::TOO_LARGE, 'files in ZIP');
            }

            $left = self::MAX_UNPACKED_BYTES;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $name = (string) $zip->getNameIndex($i);
                if (!preg_match('/\.xml$/iD', $name) || str_starts_with(basename($name), '.') || str_contains($name, '__MACOSX/')) {
                    continue;
                }
                // The size in the directory is a claim: read at most one byte more than it or than allowed.
                $size = $zip->statIndex($i)['size'] ?? 0;
                $xml = $zip->getFromIndex($i, min($left, self::MAX_BYTES, $size) + 1);
                if (false === $xml || (\strlen($xml) > $size && $size < min($left, self::MAX_BYTES))) {
                    throw new UnreadableStatement(UnreadableStatement::BROKEN, 'ZIP entry');
                }
                $left -= \strlen($xml);
                if ($left < 0 || \strlen($xml) > self::MAX_BYTES) {
                    throw new UnreadableStatement(UnreadableStatement::TOO_LARGE, 'ZIP entry');
                }
                if (CamtReader::looksLikeXml($xml)) {
                    yield $xml;
                }
            }
        } finally {
            if ($open) {
                $zip->close();
            }
            @unlink($path);
        }
    }
}
