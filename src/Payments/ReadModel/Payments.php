<?php

declare(strict_types=1);

namespace App\Payments\ReadModel;

use App\Account\Entity\Teacher;
use App\Payments\Entity\BankPayment;
use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Entity\PassRequest;
use App\Payments\Entity\ReviewReason;
use App\Payments\Repository\BankPaymentRepository;
use App\Payments\Repository\PassRequestRepository;
use App\Payments\Service\PaymentReview;
use Symfony\Component\Uid\Uuid;

/**
 * The stored bank payments for the teacher's lists.
 */
final class Payments
{
    public function __construct(
        private readonly BankPaymentRepository $payments,
        private readonly PassRequestRepository $requests,
    ) {
    }

    /**
     * Waiting for the teacher, oldest first.
     *
     * @return list<PaymentRow>
     */
    public function toReview(Teacher $teacher): array
    {
        return $this->rows($this->payments->findForList($teacher, BankPaymentStatus::Review, 'ASC'));
    }

    public function countToReview(Teacher $teacher): int
    {
        return $this->payments->count(['teacher' => $teacher, 'status' => BankPaymentStatus::Review]);
    }

    /**
     * One payment, whatever its state; null when it is unknown or another teacher's.
     */
    public function find(Teacher $teacher, Uuid $id): ?PaymentRow
    {
        $payment = $this->payments->findOwned($teacher, $id);

        return null === $payment ? null : $this->rows([$payment])[0];
    }

    /**
     * The latest payments that credited a pass, newest first; each can be undone.
     *
     * @return list<PaymentRow>
     */
    public function credited(Teacher $teacher, int $limit = 50): array
    {
        return $this->rows($this->payments->findForList($teacher, BankPaymentStatus::Credited, 'DESC', $limit));
    }

    /**
     * The latest payments the teacher put aside, newest first; each can be taken back.
     *
     * @return list<PaymentRow>
     */
    public function dismissed(Teacher $teacher, int $limit = 20): array
    {
        return $this->rows($this->payments->findForList($teacher, BankPaymentStatus::Dismissed, 'DESC', $limit));
    }

    /**
     * @param array<BankPayment> $payments
     *
     * @return list<PaymentRow>
     */
    private function rows(array $payments): array
    {
        $paid = [];
        foreach ([] === $payments ? [] : $this->requests->findPaidByAny($payments) as $request) {
            $paid[$request->getPayment()?->getId()->toRfc4122()][] = $request;
        }

        return array_values(array_map(function (BankPayment $payment) use ($paid): PaymentRow {
            $requests = $paid[$payment->getId()->toRfc4122()] ?? [];
            $suggestion = $payment->getSuggestion();

            return new PaymentRow(
                $payment->getId(),
                $payment->getBookedOn(),
                $payment->getAmount(),
                $payment->getCurrency(),
                $payment->getPayerName(),
                $payment->getText(),
                $payment->getReason(),
                $payment->getBasis(),
                $suggestion?->getId(),
                null === $suggestion ? null : trim($suggestion->getStudent()->getFirstName().' '.$suggestion->getStudent()->getLastName()),
                $suggestion?->getCourse()->getName(),
                array_map(self::label(...), $requests),
                $suggestion?->getStudent()->getId(),
                $this->returnedPayment($payment)?->getId(),
                $payment->getStatus(),
                PaymentReview::state($payment, $requests),
            );
        }, $payments));
    }

    /**
     * The payment a returned one takes back: the latest one for the same pass holder, if the amount agrees.
     */
    private function returnedPayment(BankPayment $payment): ?BankPayment
    {
        $enrollment = $payment->getSuggestion();
        if (BankPaymentStatus::Review !== $payment->getStatus() || ReviewReason::Returned !== $payment->getReason() || null === $enrollment) {
            return null;
        }
        $original = $this->requests->findLastPaidFor($enrollment)?->getPayment();

        return null !== $original && $original->getAmount() === -$payment->getAmount() && $original->getCurrency() === $payment->getCurrency() ? $original : null;
    }

    private static function label(PassRequest $request): string
    {
        $student = $request->getEnrollment()->getStudent();

        return trim($student->getFirstName().' '.$student->getLastName()).' · '.$request->getEnrollment()->getCourse()->getName();
    }
}
