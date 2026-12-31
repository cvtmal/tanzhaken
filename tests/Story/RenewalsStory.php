<?php

declare(strict_types=1);

namespace App\Tests\Story;

use App\Courses\Entity\Course;
use App\Courses\Entity\Enrollment;
use App\Tests\Factory\EnrollmentFactory;
use App\Tests\Factory\PassRequestFactory;
use App\Tests\Factory\PaymentProfileFactory;
use App\Tests\Factory\StudentFactory;
use App\Tests\Factory\TeacherFactory;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\Attribute\AsFixture;
use Zenstruck\Foundry\Story;

/**
 * On top of the main story: the demo teacher takes renewals by bank transfer (CHF 180, the example
 * IBAN of the Swiss payment standards) and four passes are due in Salsa: Elias Huber, the siblings
 * Nina and Tim Roth, whose parent pays, and Livia Baumann. The first three saw their code last week.
 */
#[AsFixture(name: 'renewals')]
final class RenewalsStory extends Story
{
    public function build(): void
    {
        MainStory::load();
        $now = Clock::get()->now();
        $askedAt = $now->modify('-6 days');
        $teacher = TeacherFactory::find(['email' => 'demo@example.com']);
        PaymentProfileFactory::createOne(['teacher' => $teacher, 'holder' => 'Mara Lindqvist', 'updatedAt' => $now->modify('-20 days')]);

        $elias = EnrollmentFactory::find(['student' => StudentFactory::find(['lastName' => 'Huber'])]);
        $salsa = $elias->getCourse();
        PassRequestFactory::createOne(['enrollment' => $elias, 'now' => $askedAt]);
        foreach (['Nina', 'Tim'] as $firstName) {
            PassRequestFactory::createOne(['enrollment' => $this->newcomer($salsa, $firstName, 'Roth'), 'now' => $askedAt]);
        }
        $this->newcomer($salsa, 'Livia', 'Baumann');
    }

    private function newcomer(Course $course, string $firstName, string $lastName): Enrollment
    {
        $joinedAt = Clock::get()->now()->modify('-7 days');
        $student = StudentFactory::createOne([
            'teacher' => $course->getTeacher(),
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => strtolower($firstName.'.'.$lastName).'@example.com',
            'now' => $joinedAt,
        ]);

        return EnrollmentFactory::createOne(['course' => $course, 'student' => $student, 'now' => $joinedAt]);
    }
}
