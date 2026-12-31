<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

/**
 * Our 12-digit reference number inside the two reference standards, and back.
 */
final class References
{
    /** "TH" as ISO 11649 counts letters (T = 29, H = 17), twice: long enough that no other number has it by chance. */
    private const QRR_MARK = '29172917';
    private const QRR_PREFIX = '000000'.self::QRR_MARK;

    private const MOD10 = [0, 9, 4, 6, 8, 2, 7, 1, 3, 5];

    /** What may stand between two characters of a reference: spaces, line breaks, punctuation. */
    private const GAP = '[^\p{L}\p{N}]{0,10}';
    /** A digit, or the letter people type for 0 and 1. */
    private const DIGIT = '[0-9OIL]';

    /**
     * ISO 11649: `RF` + 2 check digits + `TH` + the 12 digits.
     */
    public static function creditorReference(string $number): string
    {
        $body = 'TH'.self::guard($number);

        return 'RF'.Mod97::checkDigits('RF', $body).$body;
    }

    /**
     * Swiss QR reference: 27 digits with the recursive modulo 10 check digit; only valid with a QR-IBAN.
     */
    public static function qrReference(string $number): string
    {
        $digits = self::QRR_PREFIX.self::guard($number);

        return $digits.self::mod10($digits);
    }

    /**
     * In the groups people read: `RF18 TH12 3456 7890 12` (ISO 11649) or `00 00002 91729 …` (QR-bill).
     */
    public static function format(string $reference): string
    {
        return str_starts_with($reference, 'RF')
            ? implode(' ', str_split($reference, 4))
            : substr($reference, 0, 2).' '.implode(' ', str_split(substr($reference, 2), 5));
    }

    /**
     * Every one of our reference numbers in a text, in order, without repeats. Spaces, line breaks,
     * punctuation and lower case inside a reference are tolerated; the check digits must be right.
     *
     * A wrong hit gives a pass to the wrong student, so each form needs a fixed mark besides its check
     * digits, and a digit string counts as a QR reference only when no further digit touches it:
     *
     * - `RF`, two digits, `TH`, twelve digits. Anything may be glued to either end.
     * - 27 digits that begin with our prefix, in any grouping. Letters may touch it, digits may not:
     *   a longer number is another number, and its only other guard is one check digit in ten.
     * - The same without (some) leading zeros, as a spreadsheet writes it: one unbroken run of digits.
     *
     * O, I and l count as 0, 1 and 1. As the last character they must not run on into a word, else the
     * "O" of "...Olaf" could complete a reference that lacks a digit.
     *
     * @return list<string> 12-digit numbers
     */
    public static function find(string $text): array
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        $gap = self::GAP;
        $digit = self::DIGIT;
        $last = '(?:[0-9]|[OIL](?!\\p{L}))';
        $prefix = implode($gap, array_map(
            static fn (string $character): string => ['0' => '[0O]', '1' => '[1IL]'][$character] ?? $character,
            str_split(self::QRR_PREFIX),
        ));

        // Lookaheads, so that a broken reference cannot swallow the start of a good one.
        $found = self::matches("/(?=(R{$gap}F{$gap}(?:{$digit}{$gap}){2}T{$gap}H{$gap}(?:{$digit}{$gap}){11}{$last}))/iu", $text)
            + self::matches("/(?<![0-9])(?=({$prefix}{$gap}(?:{$digit}{$gap}){12}{$last}(?![0-9])))/iu", $text)
            + self::matches('/(?<![0-9])(?=(0{0,5}'.self::QRR_MARK.'[0-9]{13}(?![0-9])))/', $text);
        ksort($found);

        $numbers = [];
        foreach ($found as $candidate) {
            $number = self::numberOf($candidate);
            if (null !== $number && !\in_array($number, $numbers, true)) {
                $numbers[] = $number;
            }
        }

        return $numbers;
    }

    /**
     * Which of these reference numbers a text has with one mistake: a wrong, a missing or an additional
     * character, or two neighbours swapped. Evidence for a person to look at, or beside a name and an
     * amount; never enough on its own.
     *
     * @param list<string> $numbers 12-digit numbers
     *
     * @return list<string>
     */
    public static function almost(string $text, array $numbers): array
    {
        $text = self::digits(strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $text)));
        if (!self::looksLikeOne($text)) {
            return [];
        }

        return array_values(array_filter($numbers, static fn (string $number): bool => self::isAlmostIn($text, self::creditorReference($number))
            // Leading zeros may be lost.
            || self::isAlmostIn($text, self::QRR_MARK.substr(self::qrReference($number), -13))));
    }

    /**
     * Whether a text has something like one of our references, right or wrong.
     */
    public static function looksLikeOne(string $text): bool
    {
        return 1 === preg_match('/R'.self::GAP.'F'.self::GAP.'(?:'.self::DIGIT.self::GAP.'){1,3}T'.self::GAP.'H'.self::GAP.'(?:'.self::DIGIT.self::GAP.'){6}|T'.self::GAP.'H'.self::GAP.'(?:[0-9]'.self::GAP.'){11}|'.self::QRR_MARK.'/iu', $text);
    }

    private static function isAlmostIn(string $text, string $reference): bool
    {
        // One mistake leaves one half as it is.
        $length = \strlen($reference);
        $middle = intdiv($length, 2);
        foreach ([[substr($reference, 0, $middle), 0], [substr($reference, $middle), $middle]] as [$half, $before]) {
            for ($at = strpos($text, $half); false !== $at; $at = strpos($text, $half, $at + 1)) {
                $other = 0 === $before ? substr($reference, $middle) : substr($reference, 0, $middle);
                foreach ([-1, 0, 1] as $more) {
                    $size = \strlen($other) + $more;
                    $start = 0 === $before ? $at + $middle : $at - $size;
                    $found = $start < 0 ? '' : substr($text, $start, $size);
                    if (levenshtein($found, $other) <= 1 || self::isSwapped($found, $other)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private static function isSwapped(string $a, string $b): bool
    {
        if (\strlen($a) !== \strlen($b)) {
            return false;
        }
        for ($i = 0; $i < \strlen($a) - 1; ++$i) {
            if ($a[$i] !== $b[$i]) {
                return $a[$i] === $b[$i + 1] && $a[$i + 1] === $b[$i] && substr($a, $i + 2) === substr($b, $i + 2);
            }
        }

        return false;
    }

    /**
     * @return array<int, string> the candidates by their offset
     */
    private static function matches(string $pattern, string $text): array
    {
        preg_match_all($pattern, $text, $matches, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE);

        $found = [];
        foreach ($matches as $match) {
            $found[$match[1][1]] = $match[1][0];
        }

        return $found;
    }

    private static function numberOf(string $candidate): ?string
    {
        $characters = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $candidate));

        if (str_starts_with($characters, 'RF')) {
            $check = self::digits(substr($characters, 2, 2));
            $number = self::digits(substr($characters, 6));

            return self::creditorReference($number) === 'RF'.$check.'TH'.$number ? $number : null;
        }

        $reference = str_pad(self::digits($characters), 27, '0', \STR_PAD_LEFT);
        $number = substr($reference, -13, 12);

        return self::qrReference($number) === $reference ? $number : null;
    }

    private static function digits(string $typed): string
    {
        return strtr($typed, ['O' => '0', 'I' => '1', 'L' => '1']);
    }

    /** Recursive modulo 10, the check digit of the former orange payment slips. */
    private static function mod10(string $digits): int
    {
        $carry = 0;
        foreach (str_split($digits) as $digit) {
            $carry = self::MOD10[($carry + (int) $digit) % 10];
        }

        return (10 - $carry) % 10;
    }

    private static function guard(string $number): string
    {
        if (1 !== preg_match('/^[0-9]{12}$/D', $number)) {
            throw new \InvalidArgumentException('A reference number has 12 digits.');
        }

        return $number;
    }
}
