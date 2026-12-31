<?php

declare(strict_types=1);

namespace App\Payments\ReadModel;

use App\Account\Entity\Teacher;
use App\Credits\ReadModel\Balances;
use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Repository\BankPaymentRepository;
use App\Payments\Repository\PassRequestRepository;
use App\Payments\Service\PassPrice;
use App\Payments\Service\PaymentSettings;
use App\Payments\Service\PaymentTokens;

/**
 * Who still owes the next pass: every active enrollment without lessons left.
 */
final class OpenPasses
{
    public function __construct(
        private readonly PaymentSettings $settings,
        private readonly Balances $balances,
        private readonly PassRequestRepository $requests,
        private readonly BankPaymentRepository $payments,
        private readonly HandGrants $handGrants,
        private readonly PaymentTokens $tokens,
    ) {
    }

    /**
     * Lowest balance first; empty while renewals are off.
     *
     * @return list<OpenPassRow>
     */
    public function forTeacher(Teacher $teacher): array
    {
        $profile = $this->settings->enabledProfile($teacher);
        if (null === $profile) {
            return [];
        }
        $usual = new PassPrice($profile->getLessons(), $profile->getAmount(), $profile->getCurrency());
        $coursePrices = $this->settings->coursePrices($profile);

        $byHand = $this->handGrants->requestsWithOne($teacher);
        $open = [];
        foreach ($this->requests->findOpenOf($teacher) as $request) {
            // A request the teacher has met by hand meanwhile is over; the next look at it asks anew.
            if (!isset($byHand[$request->getId()->toRfc4122()])) {
                $open[$request->getEnrollment()->getId()->toRfc4122()] = $request;
            }
        }
        $inReview = [];
        foreach ($this->payments->findBy(['teacher' => $teacher, 'status' => BankPaymentStatus::Review]) as $payment) {
            $suggestion = $payment->getSuggestion();
            if (null !== $suggestion && $payment->getAmount() > 0) {
                $inReview[$suggestion->getId()->toRfc4122()] = true;
            }
        }

        $rows = [];
        foreach ($this->balances->renewalNeeded($teacher) as $balance) {
            $id = $balance->enrollmentId->toRfc4122();
            $request = $open[$id] ?? null;
            $price = $coursePrices[$balance->courseId->toRfc4122()] ?? $usual;
            $rows[] = new OpenPassRow(
                $balance->enrollmentId,
                $balance->studentId,
                $balance->courseId,
                $balance->studentFirstName,
                $balance->studentLastName,
                $balance->courseName,
                $balance->balance,
                $request?->getLessons() ?? $price->lessons,
                $request?->getAmount() ?? $price->amount,
                $request?->getCurrency() ?? $price->currency,
                $request?->getCreatedAt(),
                null === $request ? null : $this->tokens->tokenFor($request->getId()),
                isset($inReview[$id]),
            );
        }

        return $rows;
    }
}
