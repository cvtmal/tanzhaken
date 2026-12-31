<?php

declare(strict_types=1);

namespace App\Payments\Service;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Enrollment;
use App\Credits\Service\CreditLedger;
use App\Payments\Entity\BankPayment;
use App\Payments\Entity\PassRequest;
use App\Payments\Entity\PaymentProfile;
use App\Payments\Repository\PassRequestRepository;
use App\Shared\Audit\ActorType;
use App\Shared\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The one place where a bank payment becomes a pass: a grant in the ledger and a paid request.
 * Runs inside the caller's transaction.
 */
final class PassCredit
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PaymentSettings $settings,
        private readonly PassRequestRepository $requests,
        private readonly CreditLedger $ledger,
        private readonly TranslatorInterface $translator,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    public function newRequest(PaymentProfile $profile, Enrollment $enrollment, ?int $lessons = null): PassRequest
    {
        $price = $this->settings->priceFor($profile, $enrollment->getCourse());
        $request = new PassRequest(
            $enrollment, PassRenewals::newReferenceNumber(), $lessons ?? $price->lessons, $price->amount, $price->currency, $this->clock->now(),
        );
        // Written open first; pay() closes it in the same transaction.
        $this->em->persist($request);
        $this->em->flush();

        return $request;
    }

    /**
     * @param int|null $lessons other than asked for, when the teacher says so
     */
    public function pay(Teacher $teacher, PassRequest $request, BankPayment $payment, ?int $lessons = null): void
    {
        $now = $this->clock->now();
        $note = $this->translator->trans('grant.note', ['date' => $payment->getBookedOn()], 'payments');
        $grant = $this->ledger->grant(
            $teacher,
            $request->getEnrollment()->getId(),
            $lessons ?? $request->getLessons(),
            min($payment->getBookedOn(), $now),
            $note,
        );
        $open = $this->requests->findOpenFor($request->getEnrollment());
        if (null !== $open && $open !== $request) {
            $open->replace($now);
        }
        $request->pay($payment, $grant, $now);
        // The ledger's own event does not say where the pass came from.
        $this->audit->record($teacher->getId(), ActorType::Teacher, 'bank_payment.credited', 'bank_payment', $payment->getId(), [
            'amount' => $payment->getAmount(),
            'enrollment' => $request->getEnrollment()->getId()->toRfc4122(),
            'basis' => $payment->getBasis()?->value,
            'grant' => $grant->getId()->toRfc4122(),
        ]);
        $this->em->flush();
    }
}
