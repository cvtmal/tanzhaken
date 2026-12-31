<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Account\Entity\Teacher;
use App\Courses\Repository\EnrollmentRepository;
use App\Credits\ReadModel\Balances;
use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Entity\PassRequest;
use App\Payments\Entity\PaymentProfile;
use App\Payments\ReadModel\HandGrants;
use App\Payments\Repository\BankPaymentRepository;
use App\Payments\Repository\PassRequestRepository;
use App\Payments\Service\Code\Iban;
use App\Payments\Service\PassPrice;
use App\Payments\Service\PassRenewals;
use App\Payments\Service\PaymentSettings;

/**
 * Fills the matcher's Book from the database.
 */
final class BookLoader
{
    public function __construct(
        private readonly EnrollmentRepository $enrollments,
        private readonly Balances $balances,
        private readonly PaymentSettings $settings,
        private readonly PassRequestRepository $requests,
        private readonly BankPaymentRepository $payments,
        private readonly HandGrants $handGrants,
    ) {
    }

    public function load(Teacher $teacher, PaymentProfile $profile, ?string $accountIban): Book
    {
        $zone = new \DateTimeZone($teacher->getTimezone());
        $usual = new PassPrice($profile->getLessons(), $profile->getAmount(), $profile->getCurrency());
        $coursePrices = $this->settings->coursePrices($profile);
        $byHand = $this->handGrants->requestsWithOne($teacher);

        $requests = [];
        $payers = [];
        foreach ($this->requests->findAllFor($teacher) as $request) {
            $seatId = $request->getEnrollment()->getId()->toRfc4122();
            $requests[$seatId][] = self::facts($request, isset($byHand[$request->getId()->toRfc4122()]), $zone);
            $payer = $request->getPayment()?->getPayerIban();
            if (null !== $payer) {
                $payers[$payer][$seatId][] = $request->getPayment()->getPayerName();
            }
        }

        $usedUp = $this->balances->usedUpSince($teacher);
        $balances = $this->balances->forTeacher($teacher);
        $lastAdded = $this->handGrants->lastAdded($teacher);

        $seats = [];
        foreach ($this->enrollments->findAllOf($teacher) as $enrollment) {
            $course = $enrollment->getCourse();
            $student = $enrollment->getStudent();
            $price = $coursePrices[$course->getId()->toRfc4122()] ?? $usual;
            $id = $enrollment->getId()->toRfc4122();
            $left = $balances[$id]->balance ?? 0;
            $seats[] = new Seat(
                $id,
                $student->getId()->toRfc4122(),
                $student->getFirstName(),
                $student->getLastName(),
                $course->getName(),
                PassRenewals::isLive($enrollment),
                PassRenewals::isLive($enrollment) && $left <= 0,
                $price->amount,
                $price->currency,
                $requests[$id] ?? [],
                $price->lessons,
                $left,
                isset($usedUp[$id]) ? self::day($usedUp[$id], $zone) : null,
                isset($lastAdded[$id]) ? self::day($lastAdded[$id], $zone) : null,
            );
        }

        $waiting = [];
        foreach ($this->payments->findBy(['teacher' => $teacher, 'status' => BankPaymentStatus::Review]) as $payment) {
            $suggestion = $payment->getSuggestion();
            if (null !== $suggestion && $payment->getAmount() > 0) {
                $waiting[$suggestion->getId()->toRfc4122()] = true;
            }
        }

        return new Book(
            $seats, $payers, $waiting, self::accountMatches($profile->getIban(), $accountIban), [...Words::of($profile->getHolder()), ...Words::of($teacher->getDisplayName())],
        );
    }

    /**
     * The date in the teacher's timezone, as midnight UTC like a booking date.
     */
    private static function day(\DateTimeImmutable $at, \DateTimeZone $zone): \DateTimeImmutable
    {
        return new \DateTimeImmutable($at->setTimezone($zone)->format('Y-m-d'), new \DateTimeZone('UTC'));
    }

    private static function facts(PassRequest $request, bool $addedByHand, \DateTimeZone $zone): RequestFacts
    {
        $payment = $request->getPayment();

        return new RequestFacts(
            $request->getId()->toRfc4122(),
            $request->getReferenceNumber(),
            $request->getLessons(),
            $request->getAmount(),
            $request->getCurrency(),
            self::day($request->getCreatedAt(), $zone),
            $request->getStatus(),
            $addedByHand,
            $payment?->getBookedOn(),
            $payment?->getBankReference(),
            $payment?->getId()->toRfc4122(),
        );
    }

    /**
     * A QR-IBAN is a second number of an account whose statements show the ordinary one, so the two
     * cannot be compared; without an account in the file there is nothing to compare either.
     */
    private static function accountMatches(string $profileIban, ?string $accountIban): bool
    {
        return null === $accountIban || $accountIban === $profileIban || Iban::isQrIban($profileIban);
    }
}
