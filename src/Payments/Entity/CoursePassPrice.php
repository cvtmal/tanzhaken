<?php

declare(strict_types=1);

namespace App\Payments\Entity;

use App\Courses\Entity\Course;
use App\Shared\Security\TeacherOwned;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * A course whose pass differs from the usual one of the PaymentProfile. The currency is the profile's.
 */
#[ORM\Entity]
#[ORM\Table(name: 'course_pass_price')]
#[ORM\UniqueConstraint(name: 'uk_course_pass_price_course', columns: ['course_id'])]
class CoursePassPrice implements TeacherOwned
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Course $course;

    /**
     * @param int $amount price of one pass in cents
     */
    public function __construct(
        Course $course,
        #[ORM\Column(type: Types::INTEGER)]
        private int $lessons,
        #[ORM\Column(type: Types::INTEGER)]
        private int $amount,
    ) {
        $this->id = Uuid::v7();
        $this->course = $course;
    }

    public function change(int $lessons, int $amount): void
    {
        $this->lessons = $lessons;
        $this->amount = $amount;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function ownerId(): Uuid
    {
        return $this->course->ownerId();
    }

    public function getCourse(): Course
    {
        return $this->course;
    }

    public function getLessons(): int
    {
        return $this->lessons;
    }

    public function getAmount(): int
    {
        return $this->amount;
    }
}
