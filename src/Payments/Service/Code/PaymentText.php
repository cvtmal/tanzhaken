<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

use Symfony\Component\String\UnicodeString;

/**
 * Names as the two payment codes accept them: one line, only permitted characters, not too long.
 * What has no counterpart (an emoji, say) is left out rather than replaced by a question mark.
 *
 * @internal
 */
final class PaymentText
{
    /**
     * QR-bill guidelines 2.3, § 4.1.1: Basic Latin, Latin-1 Supplement, Latin Extended-A, Ș ș Ț ț and €.
     * The soft hyphen lies in that range but is invisible, so it goes too.
     */
    private const SWISS = '\x{20}-\x{7E}\x{A1}-\x{AC}\x{AE}-\x{17F}\x{218}-\x{21B}\x{20AC}';

    /** EPC217-08, the basic Latin set every SEPA bank must accept. */
    private const SEPA = 'A-Za-z0-9\/\-?:().,\'+ ';

    private const PUNCTUATION = [
        '‐' => '-', '‑' => '-', '‒' => '-', '–' => '-', '—' => '-', '―' => '-', '−' => '-',
        '‘' => "'", '’' => "'", '‚' => "'", '‛' => "'", '′' => "'",
        '“' => '"', '”' => '"', '„' => '"', '‟' => '"', '″' => '"',
        '…' => '...', '•' => '-',
    ];

    private const SEPA_PUNCTUATION = [
        '&' => '+', '_' => '-', '|' => '/', '\\' => '/', '~' => '-', '·' => '-', '×' => 'x', '´' => "'", '`' => "'",
        '[' => '(', ']' => ')', '{' => '(', '}' => ')', ';' => ',', '!' => '.', '@' => '(at)', '€' => 'EUR',
        '"' => '', '«' => '', '»' => '', '#' => '', '*' => ' ', '=' => ' ', '<' => ' ', '>' => ' ',
    ];

    public static function swiss(string $text, int $max): string
    {
        $text = strtr(self::oneLine($text), self::PUNCTUATION);
        $text = (string) preg_replace_callback(
            '/[^'.self::SWISS.']+/u',
            static fn (array $run): string => self::ascii($run[0]),
            $text,
        );

        return self::cut($text, $max);
    }

    /** Plain ASCII; ä, ö, ü, ß become ae, oe, ue, ss as German and Austrian banks write them. */
    public static function sepa(string $text, int $max): string
    {
        $text = strtr(self::oneLine($text), self::PUNCTUATION);
        $text = strtr($text, self::SEPA_PUNCTUATION);
        $text = (string) preg_replace_callback(
            '/[^\x00-\x7F]+/u',
            static fn (array $run): string => self::ascii($run[0]),
            self::umlauts($text),
        );
        $text = (string) preg_replace('/[^'.self::SEPA.']+/', '', strtr($text, self::SEPA_PUNCTUATION));
        // EPC guidance on the character set: no slash at either end and no double slash.
        $text = trim((string) preg_replace('#/{2,}#', '/', $text), '/ ');

        return rtrim(self::cut($text, $max), '/ ');
    }

    private static function oneLine(string $text): string
    {
        $text = \Normalizer::normalize(mb_scrub($text, 'UTF-8'), \Normalizer::FORM_C);
        $text = (string) preg_replace('/\p{Cf}+/u', '', (string) $text);

        return (string) preg_replace('/[\s\p{Z}\p{Cc}]+/u', ' ', $text);
    }

    private static function umlauts(string $text): string
    {
        // "Übung" is "Uebung", "ÜBUNG" is "UEBUNG".
        $text = (string) preg_replace_callback(
            '/[ÄÖÜ](?=\p{Ll})/u',
            static fn (array $letter): string => ['Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue'][$letter[0]] ?? '',
            $text,
        );

        return strtr($text, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'Ä' => 'AE', 'Ö' => 'OE', 'Ü' => 'UE', 'ẞ' => 'SS']);
    }

    private static function ascii(string $text): string
    {
        return (string) preg_replace('/[^\x20-\x3E\x40-\x7E]+/', '', (new UnicodeString($text))->ascii()->toString());
    }

    private static function cut(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/ {2,}/', ' ', $text));

        return rtrim(mb_substr($text, 0, max(0, $max)));
    }
}
