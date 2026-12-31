<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Code;

use App\Payments\Service\Code\PaymentCodeImage;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The structure of the images. That they decode was checked with two independent decoders.
 */
final class PaymentCodeImageTest extends TestCase
{
    #[TestWith([PaymentRequests::CH_IBAN, 'CHF', 6])]
    #[TestWith([PaymentRequests::DE_IBAN, 'EUR', 2])]
    public function test_the_svg_is_inline_and_free_of_styles(string $iban, string $currency, int $paths): void
    {
        $svg = (new PaymentCodeImage())->svg(PaymentRequests::code(iban: $iban, currency: $currency));

        self::assertSame(1, preg_match('/^<svg xmlns="[^"]+" viewBox="0 0 (\d+) \1" shape-rendering="crispEdges">/', $svg));
        self::assertDoesNotMatchRegularExpression('/<\?xml|\swidth=|\sheight=|style|<script/', $svg);
        self::assertSame($paths, substr_count($svg, '<path '), 'The background, the modules, and for a QR-bill the four parts of the cross.');
        self::assertLessThan(20_000, \strlen($svg));
        self::assertNotFalse(simplexml_load_string($svg));
    }

    #[TestWith([PaymentRequests::CH_IBAN, 'CHF', true])]
    #[TestWith([PaymentRequests::DE_IBAN, 'EUR', false])]
    public function test_the_png_shows_the_same_modules_as_the_svg(string $iban, string $currency, bool $hasCross): void
    {
        $image = new PaymentCodeImage();
        $code = PaymentRequests::code(iban: $iban, currency: $currency);
        $rows = self::pixels($image->png($code), $size);

        self::assertGreaterThan(900, $size);
        self::assertLessThan(1100, $size);
        self::assertLessThan(10_000, \strlen($image->png($code)));

        if (1 !== preg_match('/viewBox="0 0 (\d+) /', $image->svg($code), $match)) {
            self::fail('The SVG has a square view box.');
        }
        $modules = (int) $match[1];
        self::assertSame(0, $size % $modules);
        $scale = intdiv($size, $modules);

        // The quiet zone is white, the finder pattern starts at module 4.
        self::assertSame(str_repeat('1', $size), $rows[4 * $scale - 1]);
        self::assertStringStartsWith(str_repeat('1', 4 * $scale).str_repeat('0', 7 * $scale).'1', $rows[4 * $scale]);

        // Along the middle: white cross, black square, white border, symmetrical.
        $middle = $rows[intdiv($size, 2)];
        $symbol = ($modules - 8) * $scale;
        $at = static fn (float $mm): string => $middle[(int) ($size / 2 + $mm * $symbol / 46)];
        if ($hasCross) {
            self::assertSame(['1', '1', '0', '0', '1', '1'], [$at(0), $at(1.8), $at(2.1), $at(2.8), $at(3.15), $at(3.4)]);
            self::assertSame(['1', '0', '0', '1'], [$at(-1.8), $at(-2.1), $at(-2.8), $at(-3.15)]);
        }
    }

    public function test_the_same_code_gives_the_same_image(): void
    {
        $image = new PaymentCodeImage();

        self::assertSame($image->png(PaymentRequests::code()), $image->png(PaymentRequests::code()));
        self::assertNotSame($image->svg(PaymentRequests::code()), $image->svg(PaymentRequests::code(number: '000000000001')));
    }

    /**
     * A small reader for what the encoder writes: 1 bit per pixel, filters 0 and 2.
     *
     * @param-out int $size
     *
     * @return list<string>
     */
    private static function pixels(string $png, ?int &$size = null): array
    {
        self::assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
        $data = '';
        $size = 0;
        for ($offset = 8; $offset < \strlen($png); $offset += 12 + $length) {
            $length = self::uint32($png, $offset);
            $type = substr($png, $offset + 4, 4);
            $body = substr($png, $offset + 8, $length);
            self::assertSame(crc32($type.$body), self::uint32($png, $offset + 8 + $length));
            if ('IHDR' === $type) {
                $size = self::uint32($body, 0);
                self::assertSame($size, self::uint32($body, 4));
                self::assertSame("\x01\x00\x00\x00\x00", substr($body, 8));
            } elseif ('IDAT' === $type) {
                $data .= $body;
            }
        }

        $stride = intdiv($size + 7, 8);
        $raw = (string) gzuncompress($data);
        self::assertSame($size * ($stride + 1), \strlen($raw));
        $rows = [];
        $previous = str_repeat("\x00", $stride);
        for ($y = 0; $y < $size; ++$y) {
            $row = substr($raw, $y * ($stride + 1) + 1, $stride);
            if ("\x02" === $raw[$y * ($stride + 1)]) {
                self::assertSame(str_repeat("\x00", $stride), $row);
                $row = $previous;
            }
            $rows[] = substr(implode('', array_map(static fn (string $byte): string => \sprintf('%08b', \ord($byte)), str_split($row))), 0, $size);
            $previous = $row;
        }

        return $rows;
    }

    private static function uint32(string $bytes, int $offset): int
    {
        return (\ord($bytes[$offset]) << 24) | (\ord($bytes[$offset + 1]) << 16) | (\ord($bytes[$offset + 2]) << 8) | \ord($bytes[$offset + 3]);
    }
}
