<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Code;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Course;
use App\Courses\Entity\Enrollment;
use App\Payments\Entity\PassRequest;
use App\Payments\Entity\PaymentProfile;
use App\Payments\Service\Code\PaymentCode;
use App\Payments\Service\Code\PaymentCodes;
use App\Students\Entity\Student;

/**
 * Builds a payment code from plain values, without a database.
 */
final class PaymentRequests
{
    /** The example IBANs of the SIX guidelines and of the SWIFT registry. */
    public const CH_IBAN = 'CH5800791123000889012';
    public const CH_QR_IBAN = 'CH4431999123000889012';
    public const LI_IBAN = 'LI21088100002324013AA';
    public const DE_IBAN = 'DE89370400440532013000';
    public const AT_IBAN = 'AT611904300234573201';

    public static function code(
        string $iban = self::CH_IBAN,
        string $currency = 'CHF',
        string $holder = 'Tanzschule Müller GmbH',
        string $street = 'Bahnhofstrasse',
        string $houseNumber = '12a',
        string $postalCode = '8004',
        string $town = 'Zürich',
        string $country = 'CH',
        int $amount = 22000,
        string $number = '123456789012',
        string $courseName = 'Salsa für Anfänger',
        string $studentLabel = 'Anna M.',
    ): PaymentCode {
        $now = new \DateTimeImmutable('2026-12-30 10:00:00');
        $teacher = new Teacher('Ann Example', 'ann@example.com', 'hash', $now);
        $course = new Course($teacher, $courseName, 'Europe/Zurich', 3, new \DateTimeImmutable('19:30'), 60, new \DateTimeImmutable('2026-09-01'), $now);
        $enrollment = new Enrollment($course, new Student($teacher, 'Anna', 'Muster', $now), $now);
        $profile = new PaymentProfile($teacher, $holder, $street, $houseNumber, $postalCode, $town, $country, $iban, $currency, 10, $amount, $now);

        return (new PaymentCodes())->forRequest($profile, new PassRequest($enrollment, $number, 10, $amount, $currency, $now), $studentLabel);
    }

    /**
     * Seeded random requests over the four kinds of code. Also used by the decoder check outside the suite.
     *
     * @return iterable<int, PaymentCode>
     */
    public static function random(int $count, int $seed): iterable
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $words = ['Salsa', 'Bachata', 'Für', 'Anfänger', 'ÜBUNG', 'Größe', '💃🏽', '👩‍👩‍👧', 'Lindy–Hop', '„Tango“', "O'Neill", 'L’Été', 'Çelik', 'Şahin', 'Łódź',
            'Œuvre', 'Дмитрий', '社交ダンス', 'Fox/Trot', '//', '&', 'Kurs;2', "Zeile\r\n2", "Tab\t", '50 %', '€', "e\u{301}te\u{301}", '🕺', 'x@y.ch', '<b>', '№5', 'مرحبا', 'Țară', '?', "\u{AD}weich", "\u{A0}", str_repeat('Lang', 30)];
        $text = static function (int $max) use ($random, $words): string {
            $parts = array_map(static fn (): string => $words[$random->getInt(0, \count($words) - 1)], range(1, $random->getInt(1, 14)));

            // An A first, because a holder or a course always has a readable character.
            return mb_substr('A'.implode(' ', $parts), 0, $max);
        };

        for ($i = 0; $i < $count; ++$i) {
            [$iban, $currency] = [
                [self::CH_IBAN, 'CHF'],
                [self::CH_QR_IBAN, 'CHF'],
                [2 === $i % 8 ? self::CH_IBAN : self::LI_IBAN, 'EUR'],
                [0 === $random->getInt(0, 1) ? self::DE_IBAN : self::AT_IBAN, 'EUR'],
            ][$i % 4];

            yield $i => self::code(
                iban: $iban,
                currency: $currency,
                holder: $text(70),
                street: 0 === $random->getInt(0, 4) ? '' : $text(70),
                houseNumber: 0 === $random->getInt(0, 4) ? '' : (string) $random->getInt(1, 400),
                postalCode: (string) $random->getInt(1000, 99999),
                town: $text(35),
                country: ['CH', 'LI', 'DE', 'AT'][$random->getInt(0, 3)],
                amount: 0 === $random->getInt(0, 20) ? 99_999_999_999 : $random->getInt(1, 100_000),
                number: \sprintf('%012d', $random->getInt(0, 999_999_999_999)),
                courseName: $text(120),
                studentLabel: $text(120),
            );
        }
    }
}
