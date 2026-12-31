<?php

declare(strict_types=1);

namespace App\Payments\Service;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Course;
use App\Courses\Repository\CourseRepository;
use App\Payments\Entity\CoursePassPrice;
use App\Payments\Entity\PaymentProfile;
use App\Payments\Exception\InvalidPaymentAction;
use App\Payments\Exception\PaymentNotFound;
use App\Payments\Repository\CoursePassPriceRepository;
use App\Payments\Repository\PaymentProfileRepository;
use App\Shared\Audit\ActorType;
use App\Shared\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Where a teacher is paid and what a pass costs. Without an enabled profile nothing of the
 * Payments module shows to students.
 */
final class PaymentSettings
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PaymentProfileRepository $profiles,
        private readonly CoursePassPriceRepository $prices,
        private readonly CourseRepository $courses,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The saved values, also when renewals are switched off (to fill the form).
     */
    public function profile(Teacher $teacher): ?PaymentProfile
    {
        return $this->profiles->findFor($teacher);
    }

    /**
     * The profile while renewals are on, else null.
     */
    public function enabledProfile(Teacher $teacher): ?PaymentProfile
    {
        $profile = $this->profile($teacher);

        return null !== $profile && $profile->isEnabled() ? $profile : null;
    }

    /**
     * Saves the values and switches renewals on.
     */
    public function save(Teacher $teacher, PaymentProfileData $data): PaymentProfile
    {
        $profile = $this->profile($teacher);
        $now = $this->clock->now();

        return $this->em->wrapInTransaction(function () use ($teacher, $data, $profile, $now): PaymentProfile {
            if (null === $profile) {
                $profile = new PaymentProfile(
                    $teacher, $data->holder, $data->street, $data->houseNumber, $data->postalCode, $data->town, $data->country,
                    $data->iban, $data->currency, $data->lessons, $data->amount, $now,
                );
                $this->em->persist($profile);
            } else {
                $profile->change(
                    $data->holder, $data->street, $data->houseNumber, $data->postalCode, $data->town, $data->country,
                    $data->iban, $data->currency, $data->lessons, $data->amount, $now,
                );
            }
            // The IBAN itself stays out of the audit trail; its last four digits tell two accounts apart.
            $this->audit->record($teacher->getId(), ActorType::Teacher, 'payment_profile.saved', 'payment_profile', $profile->getId(), [
                'iban_end' => substr($data->iban, -4),
                'currency' => $data->currency,
                'lessons' => $data->lessons,
                'amount' => $data->amount,
            ]);

            return $profile;
        });
    }

    public function disable(Teacher $teacher): void
    {
        $profile = $this->enabledProfile($teacher);
        if (null === $profile) {
            return;
        }
        $now = $this->clock->now();
        $this->em->wrapInTransaction(function () use ($teacher, $profile, $now): void {
            $profile->disable($now);
            $this->audit->record($teacher->getId(), ActorType::Teacher, 'payment_profile.disabled', 'payment_profile', $profile->getId());
        });
    }

    /**
     * A course with a pass of its own; both values null go back to the usual pass.
     *
     * @throws PaymentNotFound      the course is unknown or another teacher's
     * @throws InvalidPaymentAction there is no payment profile yet
     */
    public function setCoursePrice(Teacher $teacher, Uuid $courseId, ?int $lessons, ?int $amount): void
    {
        $course = $this->courses->findOwned($teacher, $courseId) ?? throw new PaymentNotFound('course');
        $profile = $this->profile($teacher) ?? throw new InvalidPaymentAction(InvalidPaymentAction::NOT_SET_UP);
        $price = $this->prices->findForCourse($course);

        $this->em->wrapInTransaction(function () use ($teacher, $course, $profile, $price, $lessons, $amount): void {
            if (null === $lessons && null === $amount) {
                if (null === $price) {
                    return;
                }
                // Configuration, not history: the audit event keeps what it was.
                $this->em->remove($price);
            } elseif (null === $price) {
                $this->em->persist(new CoursePassPrice($course, $lessons ?? $profile->getLessons(), $amount ?? $profile->getAmount()));
            } else {
                $price->change($lessons ?? $profile->getLessons(), $amount ?? $profile->getAmount());
            }
            $this->audit->record($teacher->getId(), ActorType::Teacher, 'course_pass_price.changed', 'course', $course->getId(), [
                'lessons' => $lessons,
                'amount' => $amount,
            ]);
        });
    }

    public function priceFor(PaymentProfile $profile, Course $course): PassPrice
    {
        $own = $this->prices->findForCourse($course);

        return new PassPrice($own?->getLessons() ?? $profile->getLessons(), $own?->getAmount() ?? $profile->getAmount(), $profile->getCurrency());
    }

    /**
     * The prices that differ from the usual pass, keyed by course id (RFC 4122).
     *
     * @return array<string, PassPrice>
     */
    public function coursePrices(PaymentProfile $profile): array
    {
        return array_map(
            static fn (CoursePassPrice $own): PassPrice => new PassPrice($own->getLessons(), $own->getAmount(), $profile->getCurrency()),
            $this->prices->findAllFor($profile->getTeacher()),
        );
    }
}
