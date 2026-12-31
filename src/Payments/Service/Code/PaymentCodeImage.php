<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\ByteMatrix;
use BaconQrCode\Encoder\Encoder;

/**
 * Draws a payment code: error correction M, quiet zone, and the Swiss cross for a QR-bill.
 *
 * Both formats are measured in modules. The quiet zone is the 4 modules of ISO/IEC 18004, which the
 * QR-bill guidelines ask for too (their 5 mm are a layout rule for the printed slip).
 */
final class PaymentCodeImage
{
    private const QUIET = 4;
    private const PNG_WIDTH = 1000;

    /** QR-bill guidelines 2.3, § 6.4.2: a 7 mm mark in the centre of a 46 mm symbol. */
    private const SYMBOL_MM = 46;
    private const CROSS_BORDER_MM = 7;
    private const CROSS_SQUARE_MM = 6;
    private const CROSS_LENGTH_MM = 3.89;
    private const CROSS_WIDTH_MM = 1.17;

    /** Inline SVG sized by CSS through its viewBox; no XML declaration, no inline style. */
    public function svg(PaymentCode $code): string
    {
        $matrix = $this->matrix($code);
        $size = $matrix->getWidth() + 2 * self::QUIET;

        $shapes = \sprintf('<path fill="#fff" d="M0 0h%1$dv%1$dH0z"/><path fill="#000" fill-rule="evenodd" d="%2$s"/>', $size, $this->outline($matrix));
        foreach ($this->cross($code) as [$isDark, $widthMm, $heightMm]) {
            $width = $widthMm * $matrix->getWidth() / self::SYMBOL_MM;
            $height = $heightMm * $matrix->getWidth() / self::SYMBOL_MM;
            $shapes .= \sprintf(
                '<path fill="%s" d="M%s %sh%sv%sh-%sz"/>',
                $isDark ? '#000' : '#fff',
                self::number(($size - $width) / 2),
                self::number(($size - $height) / 2),
                self::number($width),
                self::number($height),
                self::number($width),
            );
        }

        return \sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %1$d" shape-rendering="crispEdges">%2$s</svg>', $size, $shapes);
    }

    /** A PNG a student can save and open in a banking app; needs only ext-zlib. */
    public function png(PaymentCode $code): string
    {
        $matrix = $this->matrix($code);
        $modules = $matrix->getWidth() + 2 * self::QUIET;
        $scale = max(1, (int) round(self::PNG_WIDTH / $modules));
        $size = $modules * $scale;

        // One character per pixel, "1" is white.
        $rows = [];
        for ($y = -self::QUIET; $y < $modules - self::QUIET; ++$y) {
            $row = '';
            for ($x = -self::QUIET; $x < $modules - self::QUIET; ++$x) {
                $row .= str_repeat(self::isDark($matrix, $x, $y) ? '0' : '1', $scale);
            }
            array_push($rows, ...array_fill(0, $scale, $row));
        }

        foreach ($this->cross($code) as [$isDark, $widthMm, $heightMm]) {
            $width = self::centred($widthMm * $matrix->getWidth() * $scale / self::SYMBOL_MM, $size);
            $height = self::centred($heightMm * $matrix->getWidth() * $scale / self::SYMBOL_MM, $size);
            for ($y = intdiv($size - $height, 2), $end = $y + $height; $y < $end; ++$y) {
                $rows[$y] = substr_replace($rows[$y], str_repeat($isDark ? '0' : '1', $width), intdiv($size - $width, 2), $width);
            }
        }

        // PNG (ISO/IEC 15948): 1 bit per pixel, greyscale. A row like the one above it is written as "no change" (filter 2).
        $data = '';
        $previous = null;
        foreach ($rows as $row) {
            $data .= $row === $previous
                ? "\x02".str_repeat("\x00", intdiv($size + 7, 8))
                : "\x00".implode('', array_map(static fn (string $bits): string => \chr((int) bindec(str_pad($bits, 8, '0'))), str_split($row, 8)));
            $previous = $row;
        }

        return "\x89PNG\r\n\x1a\n"
            .self::chunk('IHDR', pack('NNC5', $size, $size, 1, 0, 0, 0, 0))
            .self::chunk('IDAT', (string) gzcompress($data, 9))
            .self::chunk('IEND', '');
    }

    private function matrix(PaymentCode $code): ByteMatrix
    {
        // Without a non-ASCII character the UTF-8 marker (ECI) says nothing, and some scanners stumble over it.
        $isAscii = mb_check_encoding($code->payload, 'ASCII');

        return Encoder::encode($code->payload, ErrorCorrectionLevel::M(), $isAscii ? Encoder::DEFAULT_BYTE_MODE_ENCODING : 'UTF-8')->getMatrix();
    }

    /**
     * Back to front: white border, black square, white cross. Error correction makes up for the modules below.
     *
     * @return list<array{bool, float|int, float|int}> dark?, width and height in mm, all centred
     */
    private function cross(PaymentCode $code): array
    {
        return CodeScheme::SwissQrBill !== $code->scheme ? [] : [
            [false, self::CROSS_BORDER_MM, self::CROSS_BORDER_MM],
            [true, self::CROSS_SQUARE_MM, self::CROSS_SQUARE_MM],
            [false, self::CROSS_LENGTH_MM, self::CROSS_WIDTH_MM],
            [false, self::CROSS_WIDTH_MM, self::CROSS_LENGTH_MM],
        ];
    }

    /**
     * The dark areas as one path along their edges, so that no renderer leaves hairlines between modules.
     */
    private function outline(ByteMatrix $matrix): string
    {
        // Every edge between dark and light, clockwise around the dark side: start => the commands that leave it.
        $size = $matrix->getWidth();
        $edges = [];
        for ($y = 0; $y < $size; ++$y) {
            for ($x = 0; $x < $size; ++$x) {
                if (!self::isDark($matrix, $x, $y)) {
                    continue;
                }
                self::isDark($matrix, $x, $y - 1) || $edges[$y][$x][] = 'h';
                self::isDark($matrix, $x + 1, $y) || $edges[$y][$x + 1][] = 'v';
                self::isDark($matrix, $x, $y + 1) || $edges[$y + 1][$x + 1][] = 'h-';
                self::isDark($matrix, $x - 1, $y) || $edges[$y + 1][$x][] = 'v-';
            }
        }

        $path = '';
        foreach ($edges as $startY => $row) {
            foreach (array_keys($row) as $startX) {
                while ([] !== $edges[$startY][$startX]) {
                    [$x, $y] = [$startX, $startY];
                    $path .= \sprintf('M%d %d', $x + self::QUIET, $y + self::QUIET);
                    $current = '';
                    $length = 0;
                    do {
                        // Where two areas touch at a corner either way on is right: the fill is even-odd.
                        $command = array_pop($edges[$y][$x]);
                        if ($command !== $current && $length > 0) {
                            $path .= $current.$length;
                            $length = 0;
                        }
                        $current = $command;
                        ++$length;
                        match ($command) {
                            'h' => ++$x,
                            'h-' => --$x,
                            'v' => ++$y,
                            default => --$y,
                        };
                    } while ($x !== $startX || $y !== $startY);
                    $path .= $current.$length.'z';
                }
            }
        }

        return $path;
    }

    private static function isDark(ByteMatrix $matrix, int $x, int $y): bool
    {
        return $x >= 0 && $y >= 0 && $x < $matrix->getWidth() && $y < $matrix->getHeight() && 1 === $matrix->get($x, $y);
    }

    /** Whole pixels, even or odd like the image, so that the shape sits exactly in the middle. */
    private static function centred(float $length, int $size): int
    {
        return 2 * (int) round(($length - $size % 2) / 2) + $size % 2;
    }

    private static function number(float $value): string
    {
        return (string) round($value, 3);
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }
}
