<?php

declare(strict_types=1);

namespace App\Payments\Service;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Enrollment;
use App\Courses\Repository\EnrollmentRepository;
use App\Credits\Entity\CreditGrant;
use App\Credits\Exception\InvalidCreditGrant;
use App\Credits\ReadModel\Balances;
use App\Credits\Service\CreditLedger;
use App\Payments\Entity\PassRequest;
use App\Payments\Entity\PassRequestStatus;
use App\Payments\Entity\PaymentProfile;
use App\Payments\Exception\InvalidPaymentAction;
use App\Payments\Exception\PaymentNotFound;
use App\Payments\ReadModel\HandGrants;
use App\Payments\Repository\PassRequestRepository;
use App\Payments\Service\Code\PaymentCodes;
use App\Shared\Audit\ActorType;
use App\Shared\Audit\AuditLogger;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Asks for the next pass: one open PassRequest per enrollment whose pass has run out, reused until
 * it is paid, settled by hand or the price changes.
 */
final class PassRenewals
{
    /** So long the page behind a link still says thank you; an unpaid one stays. */
    private const LINK_DAYS = 30;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PaymentSettings $settings,
        private readonly PassRequestRepository $requests,
        private readonly EnrollmentRepository $enrollments,
        private readonly Balances $balances,
        private readonly HandGrants $handGrants,
        private readonly CreditLedger $ledger,
        private readonly PaymentCodes $codes,
        private readonly PaymentTokens $tokens,
        private readonly TeacherLock $lock,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * What to show a student whose pass has run out; null when renewals are off, lessons are left or
     * the enrollment is not active. Creates the request on the first call (after a check-in: actor
     * Student; from the teacher's list: actor Teacher).
     */
    public function offerFor(Teacher $teacher, Uuid $enrollmentId, ActorType $actor = ActorType::Student): ?PassOffer
    {
        $profile = $this->settings->enabledProfile($teacher);
        if (null === $profile) {
            return null;
        }
        $enrollment = $this->enrollments->findOwned($teacher, $enrollmentId);
        if (null === $enrollment || !self::isLive($enrollment)) {
            return null;
        }
        $balance = $this->balances->forEnrollment($teacher, $enrollmentId);
        if (null === $balance || $balance->balance > 0) {
            return null;
        }

        $request = $this->currentRequest($teacher, $profile, $enrollment, $actor);

        return null === $request ? null : $this->offer($profile, $request);
    }

    /**
     * The payment page behind a token; null when the token is not genuine, renewals are off, the
     * student is no longer in the course or the pass was paid long ago.
     */
    public function byToken(string $token): ?PassOffer
    {
        $id = $this->tokens->requestId($token);
        $request = null === $id ? null : $this->requests->find($id);
        if (null === $request) {
            return null;
        }
        $enrollment = $request->getEnrollment();
        $teacher = $enrollment->getCourse()->getTeacher();
        $profile = $this->settings->enabledProfile($teacher);
        if (null === $profile || !self::isLive($enrollment)) {
            return null;
        }
        $metAt = $this->requests->findMetInstead($request)?->getClosedAt();
        if (null !== $metAt && $metAt < $this->clock->now()->modify('-'.self::LINK_DAYS.' days')) {
            return null;
        }
        if (\in_array($request->getStatus(), [PassRequestStatus::Paid, PassRequestStatus::Settled], true)) {
            return $this->done($profile, $request);
        }

        $balance = $this->balances->forEnrollment($teacher, $enrollment->getId());
        if (null === $balance || $balance->balance > 0) {
            // Lessons were added some other way.
            return $this->done($profile, $request);
        }

        // Reads only (a GET): after a price change the saved code stays payable until a new one is asked for.
        return $this->offer($profile, $this->requests->findOpenFor($enrollment) ?? $request);
    }

    /**
     * The student paid another way (cash, TWINT): grants the pass and closes the request.
     *
     * @param int|null $seenBalance the balance the teacher acted on; another one now means that the pass
     *                              was added meanwhile (a second tap or device, an upload): nothing is added
     *
     * @throws PaymentNotFound      the enrollment is unknown or another teacher's
     * @throws InvalidPaymentAction renewals are off, the enrollment is not active, or the balance is another
     */
    public function settleByHand(Teacher $teacher, Uuid $enrollmentId, ?string $note = null, ?int $seenBalance = null): CreditGrant
    {
        $profile = $this->settings->enabledProfile($teacher) ?? throw new InvalidPaymentAction(InvalidPaymentAction::NOT_SET_UP);
        $enrollment = $this->enrollments->findOwned($teacher, $enrollmentId) ?? throw new PaymentNotFound('enrollment');
        if (!self::isLive($enrollment)) {
            throw new InvalidPaymentAction(InvalidPaymentAction::NOT_ACTIVE);
        }

        try {
            return $this->em->wrapInTransaction(function () use ($teacher, $profile, $enrollment, $note, $seenBalance): CreditGrant {
                $this->lock->acquire($teacher);
                if (null !== $seenBalance && $seenBalance !== $this->balances->forEnrollment($teacher, $enrollment->getId())?->balance) {
                    throw new InvalidPaymentAction(InvalidPaymentAction::BALANCE_CHANGED);
                }
                $request = $this->requests->findOpenFor($enrollment);
                $lessons = $request?->getLessons() ?? $this->settings->priceFor($profile, $enrollment->getCourse())->lessons;
                $grant = $this->ledger->grant($teacher, $enrollment->getId(), $lessons, null, $note);
                $request?->settle($grant, $this->clock->now());
                $this->audit->record($teacher->getId(), ActorType::Teacher, 'credit_grant.paid_another_way', 'credit_grant', $grant->getId(), array_filter([
                    'enrollment' => $enrollment->getId()->toRfc4122(),
                    'request' => $request?->getId()->toRfc4122(),
                ], static fn (?string $value): bool => null !== $value));

                return $grant;
            });
        } catch (InvalidCreditGrant) {
            throw new InvalidPaymentAction(InvalidPaymentAction::NOT_ACTIVE);
        }
    }

    public static function isLive(Enrollment $enrollment): bool
    {
        return $enrollment->isActive() && !$enrollment->getCourse()->isArchived() && !$enrollment->getStudent()->isArchived();
    }

    /**
     * 12 random digits; 10^12 values, and the unique key refuses the rare repeat.
     */
    public static function newReferenceNumber(): string
    {
        return str_pad((string) random_int(0, 999_999_999_999), 12, '0', \STR_PAD_LEFT);
    }

    private function done(PaymentProfile $profile, PassRequest $request): PassOffer
    {
        return $this->offer($profile, $request, true);
    }

    private function offer(PaymentProfile $profile, PassRequest $request, bool $isPaid = false): PassOffer
    {
        $enrollment = $request->getEnrollment();
        $label = self::label($enrollment);

        return new PassOffer(
            $request->getId(),
            $this->tokens->tokenFor($request->getId()),
            $profile->getTeacher()->getDisplayName(),
            $enrollment->getCourse()->getName(),
            $label,
            $request->getLessons(),
            $isPaid ? null : $this->codes->forRequest($profile, $request, $label),
            $isPaid,
        );
    }

    /**
     * The student's public name: the teacher's check-in label, else first name and last initial.
     */
    private static function label(Enrollment $enrollment): string
    {
        $custom = trim($enrollment->getPublicCheckinLabel() ?? '');
        if ('' !== $custom) {
            return $custom;
        }
        $student = $enrollment->getStudent();
        $last = trim($student->getLastName());

        return trim($student->getFirstName().('' === $last ? '' : ' '.mb_substr($last, 0, 1).'.'));
    }

    private function currentRequest(Teacher $teacher, PaymentProfile $profile, Enrollment $enrollment, ActorType $actor): ?PassRequest
    {
        $price = $this->settings->priceFor($profile, $enrollment->getCourse());
        $open = $this->requests->findOpenFor($enrollment);
        $byHand = null !== $open && $this->handGrants->existsSince($open);
        if (null !== $open && !$byHand && $this->matches($open, $price)) {
            return $open;
        }

        // Written with DBAL: two first check-ins may race, and a unique-key violation inside an ORM
        // flush would close the EntityManager of a request that still has a page to render.
        $new = new PassRequest($enrollment, self::newReferenceNumber(), $price->lessons, $price->amount, $price->currency, $this->clock->now());
        $connection = $this->em->getConnection();
        try {
            $isOwed = $connection->transactional(function () use ($connection, $teacher, $enrollment, $open, $byHand, $new, $actor): bool {
                $this->lock->acquire($teacher);
                if (($this->balances->forEnrollment($teacher, $enrollment->getId())->balance ?? 1) > 0) {
                    // An upload or a tap of the teacher added the pass a moment ago.
                    return false;
                }
                if (null !== $open) {
                    $closed = $connection->update('pass_request', [
                        'status' => ($byHand ? PassRequestStatus::Settled : PassRequestStatus::Replaced)->value,
                        'open_marker' => null,
                        'closed_at' => $new->getCreatedAt(),
                    ], ['id' => $open->getId(), 'open_marker' => $enrollment->getId()], [
                        'closed_at' => Types::DATETIME_IMMUTABLE, 'id' => UuidType::NAME, 'open_marker' => UuidType::NAME,
                    ]);
                    if (0 === $closed) {
                        // Paid or replaced a moment ago: no new pass is owed.
                        return true;
                    }
                }
                $connection->insert('pass_request', [
                    'id' => $new->getId(),
                    'enrollment_id' => $new->getEnrollment()->getId(),
                    'reference_number' => $new->getReferenceNumber(),
                    'lessons' => $new->getLessons(),
                    'amount' => $new->getAmount(),
                    'currency' => $new->getCurrency(),
                    'status' => $new->getStatus()->value,
                    'open_marker' => $new->getEnrollment()->getId(),
                    'created_at' => $new->getCreatedAt(),
                ], [
                    'id' => UuidType::NAME,
                    'enrollment_id' => UuidType::NAME,
                    'open_marker' => UuidType::NAME,
                    'created_at' => Types::DATETIME_IMMUTABLE,
                ]);
                $this->audit->record($teacher->getId(), $actor, 'pass_request.created', 'pass_request', $new->getId(), [
                    'enrollment' => $new->getEnrollment()->getId()->toRfc4122(),
                    'lessons' => $new->getLessons(),
                    'amount' => $new->getAmount(),
                    'currency' => $new->getCurrency(),
                ]);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            // Another request won; its row is read below.
            $isOwed = true;
        }
        if (!$isOwed) {
            return null;
        }
        if (null !== $open) {
            $this->em->refresh($open);
        }

        return $this->requests->findOpenFor($enrollment);
    }

    private function matches(PassRequest $request, PassPrice $price): bool
    {
        return $request->getLessons() === $price->lessons && $request->getAmount() === $price->amount && $request->getCurrency() === $price->currency;
    }
}
