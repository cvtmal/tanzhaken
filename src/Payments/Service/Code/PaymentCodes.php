<?php

declare(strict_types=1);

namespace App\Payments\Service\Code;

use App\Payments\Entity\PassRequest;
use App\Payments\Entity\PaymentProfile;

/**
 * The payment code of a request: a Swiss QR-bill for a CH/LI account, else a GiroCode.
 */
final class PaymentCodes
{
    /** Both standards: 999 999 999.99 at most, 0.01 at least. */
    private const AMOUNT_MAX = 99_999_999_999;
    private const MESSAGE_MAX = 140;
    /** A longer label is cut first, so that the message always names both the course and the student. */
    private const LABEL_MAX = 60;

    /**
     * The amount and the currency are those of the request; they were fixed when it was made.
     *
     * @param string $studentLabel the public check-in label ("Anna M."), never the full name
     *
     * @throws \InvalidArgumentException when the account cannot receive this request: an invalid IBAN,
     *                                   a currency other than EUR for a GiroCode (CHF or EUR for a
     *                                   QR-bill, only CHF with a QR-IBAN), or a holder without any usable character
     */
    public function forRequest(PaymentProfile $profile, PassRequest $request, string $studentLabel): PaymentCode
    {
        $iban = Iban::normalise($profile->getIban()) ?? throw new \InvalidArgumentException('The IBAN is not valid.');
        if ($request->getAmount() < 1 || $request->getAmount() > self::AMOUNT_MAX) {
            throw new \InvalidArgumentException('The amount is out of range.');
        }

        $courseName = $request->getEnrollment()->getCourse()->getName();

        return Iban::isSwiss($iban)
            ? $this->swissQrBill($profile, $request, $iban, $courseName, $studentLabel)
            : $this->giroCode($profile, $request, $iban, $courseName, $studentLabel);
    }

    /**
     * Swiss Implementation Guidelines for the QR-bill, version 2.4 (valid since 14 November 2026;
     * for francs the same as 2.3).
     *
     * - § 4.1.4: one separator throughout, LF here. None after the last element.
     * - § 4.2.2: every element up to the trailer is present, empty when unused: the ultimate creditor
     *   (reserved, must stay empty) and the debtor, whom we do not disclose. The elements after the
     *   trailer (billing information, alternative procedures) are left out when unused.
     * - Since 2.3 only the structured address type "S" is allowed.
     * - A QR-IBAN demands a QR reference, any other IBAN must not have one.
     * - Since 2.4 a QR-IBAN is for francs only; euros need the ordinary IBAN.
     * - The message shares its 140 characters with the billing information, which we do not use.
     */
    private function swissQrBill(PaymentProfile $profile, PassRequest $request, string $iban, string $courseName, string $studentLabel): PaymentCode
    {
        $currency = $request->getCurrency();
        if (!\in_array($currency, ['CHF', 'EUR'], true)) {
            throw new \InvalidArgumentException('A QR-bill is in CHF or EUR.');
        }

        $isQrIban = Iban::isQrIban($iban);
        if ($isQrIban && 'CHF' !== $currency) {
            throw new \InvalidArgumentException('A QR-IBAN takes CHF only.');
        }
        $number = $request->getReferenceNumber();
        $reference = $isQrIban ? References::qrReference($number) : References::creditorReference($number);
        $message = $this->describe(PaymentText::swiss(...), $courseName, $studentLabel, self::MESSAGE_MAX);

        // The country has its own element: "CH-8004" is written "8004".
        $postalCode = self::required((string) preg_replace('/^[A-Z]{1,3}-/i', '', PaymentText::swiss($profile->getPostalCode(), 16)));
        $town = self::required(PaymentText::swiss($profile->getTown(), 35));

        $elements = [
            'SPC',
            '0200',
            '1', // UTF-8
            $iban,
            'S',
            self::required(PaymentText::swiss($profile->getHolder(), 70)),
            PaymentText::swiss($profile->getStreet(), 70),
            PaymentText::swiss($profile->getHouseNumber(), 16),
            $postalCode,
            $town,
            strtoupper($profile->getCountry()),
            ...array_fill(0, 7, ''), // ultimate creditor
            self::decimal($request->getAmount()),
            $currency,
            ...array_fill(0, 7, ''), // ultimate debtor
            $isQrIban ? 'QRR' : 'SCOR',
            $reference,
            $message,
            'EPD',
        ];

        return $this->code(CodeScheme::SwissQrBill, implode("\n", $elements), $profile, $request, $iban, $reference, $message, $postalCode.' '.$town);
    }

    /**
     * EPC069-12, "Quick Response Code: Guidelines to enable data capture for the initiation of a SEPA
     * credit transfer".
     *
     * - Version 002: the BIC may stay empty for an account in the EEA. Version 001 demands it, and we
     *   have none to give.
     * - Character set 1 (UTF-8), the one every app reads. All text is reduced to ASCII anyway, so an app
     *   that ignores the setting shows it correctly too.
     * - The reference goes into the unstructured text, before anything a bank may cut off. Only one of
     *   the two elements may be used, and banking apps support the structured one unevenly.
     * - The last element used ends the text: no separator after it, no empty elements.
     *
     * At most 278 bytes, below the limit of 331 that belongs to symbol version 13.
     */
    private function giroCode(PaymentProfile $profile, PassRequest $request, string $iban, string $courseName, string $studentLabel): PaymentCode
    {
        if ('EUR' !== $request->getCurrency()) {
            throw new \InvalidArgumentException('A GiroCode is in EUR.');
        }

        $reference = References::creditorReference($request->getReferenceNumber());
        $message = rtrim($reference.' '.$this->describe(PaymentText::sepa(...), $courseName, $studentLabel, self::MESSAGE_MAX - \strlen($reference) - 1));

        $elements = [
            'BCD',
            '002',
            '1',
            'SCT',
            '', // BIC
            self::required(PaymentText::sepa($profile->getHolder(), 70)),
            $iban,
            'EUR'.self::decimal($request->getAmount()),
            '', // purpose
            '', // structured remittance information
            $message,
        ];

        return $this->code(CodeScheme::GiroCode, implode("\n", $elements), $profile, $request, $iban, $reference, $message);
    }

    private function code(CodeScheme $scheme, string $payload, PaymentProfile $profile, PassRequest $request, string $iban, string $reference, string $message, ?string $holderPlace = null): PaymentCode
    {
        return new PaymentCode(
            $scheme,
            $payload,
            $profile->getHolder(),
            $iban,
            $request->getAmount(),
            $request->getCurrency(),
            $reference,
            References::format($reference),
            $message,
            $holderPlace,
        );
    }

    /**
     * "Salsa Monday, Anna M."; the course name gives way when both do not fit.
     *
     * @param \Closure(string, int): string $clean
     */
    private function describe(\Closure $clean, string $courseName, string $studentLabel, int $max): string
    {
        $label = $clean($studentLabel, self::LABEL_MAX);
        $course = $clean($courseName, '' === $label ? $max : $max - mb_strlen($label) - 2);

        return implode(', ', array_filter([$course, $label], static fn (string $part): bool => '' !== $part));
    }

    private static function required(string $value): string
    {
        return '' !== $value ? $value : throw new \InvalidArgumentException('The holder needs a name, a postal code and a town.');
    }

    private static function decimal(int $cents): string
    {
        return \sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
