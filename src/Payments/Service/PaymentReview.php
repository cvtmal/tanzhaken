<?php

declare(strict_types=1);

namespace App\Payments\Service;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Enrollment;
use App\Courses\Repository\EnrollmentRepository;
use App\Credits\Service\CreditLedger;
use App\Payments\Entity\BankPayment;
use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Entity\MatchBasis;
use App\Payments\Entity\PassRequest;
use App\Payments\Entity\ReviewReason;
use App\Payments\Exception\InvalidPaymentAction;
use App\Payments\Exception\PaymentNotFound;
use App\Payments\ReadModel\HandGrants;
use App\Payments\Repository\BankPaymentRepository;
use App\Payments\Repository\PassRequestRepository;
use App\Shared\Audit\ActorType;
use App\Shared\Audit\AuditLogger;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * What the teacher decides about a payment that was not matched for certain, and the way back.
 */
final class PaymentReview
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly BankPaymentRepository $payments,
        private readonly PassRequestRepository $requests,
        private readonly EnrollmentRepository $enrollments,
        private readonly PaymentSettings $settings,
        private readonly PassCredit $credit,
        private readonly CreditLedger $ledger,
        private readonly HandGrants $handGrants,
        private readonly TeacherLock $lock,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The payment is for this student's pass: grants it, whatever the amount.
     *
     * @throws PaymentNotFound      the payment or the enrollment is unknown or another teacher's
     * @throws InvalidPaymentAction already decided, money out, enrollment not active, renewals off
     */
    public function creditTo(Teacher $teacher, Uuid $paymentId, Uuid $enrollmentId, ?int $lessons = null): void
    {
        $payment = $this->undecided($teacher, $paymentId);
        $enrollment = $this->enrollments->findOwned($teacher, $enrollmentId) ?? throw new PaymentNotFound('enrollment');
        $profile = $this->settings->enabledProfile($teacher) ?? throw new InvalidPaymentAction(InvalidPaymentAction::NOT_SET_UP);
        if ($payment->getAmount() <= 0) {
            throw new InvalidPaymentAction(InvalidPaymentAction::ALREADY_DECIDED);
        }
        if (!PassRenewals::isLive($enrollment)) {
            throw new InvalidPaymentAction(InvalidPaymentAction::NOT_ACTIVE);
        }

        $this->em->wrapInTransaction(function () use ($teacher, $payment, $enrollment, $profile, $lessons): void {
            $this->lockUndecided($teacher, $payment);
            $request = $this->requests->findOpenFor($enrollment) ?? $this->credit->newRequest($profile, $enrollment, $lessons);
            $payment->credit(MatchBasis::Teacher, $this->clock->now());
            $this->credit->pay($teacher, $request, $payment, $lessons);
        });
    }

    /**
     * The payment is for a pass the teacher has added by hand already: nothing is granted, and the
     * student no longer owes it.
     *
     * @throws PaymentNotFound
     * @throws InvalidPaymentAction
     */
    public function belongsToAddedPass(Teacher $teacher, Uuid $paymentId): void
    {
        $payment = $this->undecided($teacher, $paymentId);
        $enrollment = $payment->getSuggestion();

        $this->em->wrapInTransaction(function () use ($teacher, $payment, $enrollment): void {
            $this->lockUndecided($teacher, $payment);
            $open = null === $enrollment ? null : $this->requests->findOpenFor($enrollment);
            if (null !== $open && $this->handGrants->existsSince($open)) {
                $open->settle(null, $this->clock->now());
            }
            $payment->dismiss($this->clock->now());
            $this->record($teacher, $payment, 'bank_payment.added_before', $enrollment);
        });
    }

    /**
     * Not for a pass.
     *
     * @throws PaymentNotFound
     * @throws InvalidPaymentAction
     */
    public function dismiss(Teacher $teacher, Uuid $paymentId): void
    {
        $payment = $this->undecided($teacher, $paymentId);

        $this->em->wrapInTransaction(function () use ($teacher, $payment): void {
            $this->lockUndecided($teacher, $payment);
            $payment->dismiss($this->clock->now());
            $this->record($teacher, $payment, 'bank_payment.dismissed', null);
        });
    }

    /**
     * Takes a decision back, the program's or the teacher's: voids the passes the payment credited,
     * asks for them again and puts the payment back into the review list.
     *
     * @param string|null $seen the state() the teacher acted on; another one now means that the payment was
     *                          decided anew meanwhile, perhaps for another student: nothing is changed
     *
     * @throws PaymentNotFound
     * @throws InvalidPaymentAction still in review, another state, or a pass was voided or corrected by hand since
     */
    public function undo(Teacher $teacher, Uuid $paymentId, ?string $seen = null): void
    {
        $payment = $this->payments->findOwned($teacher, $paymentId) ?? throw new PaymentNotFound('payment');
        if (BankPaymentStatus::Review === $payment->getStatus()) {
            throw new InvalidPaymentAction(InvalidPaymentAction::ALREADY_DECIDED);
        }
        $status = $payment->getStatus();

        $this->em->wrapInTransaction(function () use ($teacher, $payment, $status, $seen): void {
            $this->lock->acquire($teacher);
            $this->em->refresh($payment, LockMode::NONE);
            if ($payment->getStatus() !== $status) {
                throw new InvalidPaymentAction(InvalidPaymentAction::ALREADY_DECIDED);
            }
            // Read behind the lock: undone and credited to somebody else meanwhile, the payment is "credited" as before.
            $paid = $this->requests->findPaidBy($payment);
            if (null !== $seen && self::state($payment, $paid) !== $seen) {
                throw new InvalidPaymentAction(InvalidPaymentAction::ALREADY_DECIDED);
            }
            foreach ($paid as $request) {
                if ($request->getCreditGrant()?->isVoided() ?? true) {
                    throw new InvalidPaymentAction(InvalidPaymentAction::GRANT_CHANGED);
                }
            }
            foreach ($paid as $request) {
                $grant = $request->getCreditGrant() ?? throw new \LogicException('Checked above.');
                $this->ledger->void($teacher, $grant->getId());
                $isFree = null === $this->requests->findOpenFor($request->getEnrollment());
                $request->reopen($isFree, $this->clock->now());
                $this->em->flush();
            }
            $payment->review(ReviewReason::Undone, 1 === \count($paid) ? $paid[0]->getEnrollment() : null);
            $this->record($teacher, $payment, 'bank_payment.undone', null);
        });
    }

    /**
     * Which decision a payment is in: another credit, also for the same student, is another state.
     *
     * @param list<PassRequest> $paid the requests it paid
     */
    public static function state(BankPayment $payment, array $paid): string
    {
        $grants = array_map(static fn (PassRequest $request): string => $request->getCreditGrant()?->getId()->toRfc4122() ?? '', $paid);
        sort($grants);

        return implode(' ', [$payment->getStatus()->value, $payment->getResolvedAt()?->getTimestamp() ?? '', ...$grants]);
    }

    private function undecided(Teacher $teacher, Uuid $paymentId): BankPayment
    {
        $payment = $this->payments->findOwned($teacher, $paymentId) ?? throw new PaymentNotFound('payment');
        if (BankPaymentStatus::Review !== $payment->getStatus()) {
            throw new InvalidPaymentAction(InvalidPaymentAction::ALREADY_DECIDED);
        }

        return $payment;
    }

    /**
     * Two tabs, two clicks: the second one finds the payment decided.
     */
    private function lockUndecided(Teacher $teacher, BankPayment $payment): void
    {
        $this->lock->acquire($teacher);
        $this->em->refresh($payment, LockMode::NONE);
        if (BankPaymentStatus::Review !== $payment->getStatus()) {
            throw new InvalidPaymentAction(InvalidPaymentAction::ALREADY_DECIDED);
        }
    }

    private function record(Teacher $teacher, BankPayment $payment, string $event, ?Enrollment $enrollment): void
    {
        $this->audit->record($teacher->getId(), ActorType::Teacher, $event, 'bank_payment', $payment->getId(), array_filter([
            'amount' => $payment->getAmount(),
            'enrollment' => $enrollment?->getId()->toRfc4122(),
        ], static fn (mixed $value): bool => null !== $value));
    }
}
