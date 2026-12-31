<?php

declare(strict_types=1);

namespace App\Payments\Repository;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Course;
use App\Payments\Entity\CoursePassPrice;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * @extends ServiceEntityRepository<CoursePassPrice>
 */
class CoursePassPriceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CoursePassPrice::class);
    }

    public function findForCourse(Course $course): ?CoursePassPrice
    {
        return $this->findOneBy(['course' => $course]);
    }

    /**
     * @return array<string, CoursePassPrice> keyed by course id (RFC 4122)
     */
    public function findAllFor(Teacher $teacher): array
    {
        $prices = [];
        $found = $this->createQueryBuilder('p')
            ->innerJoin('p.course', 'c')
            ->addSelect('c')
            ->andWhere('c.teacher = :teacher')
            ->setParameter('teacher', $teacher->getId(), UuidType::NAME)
            ->getQuery()
            ->getResult();
        foreach (\is_array($found) ? $found : [] as $price) {
            if ($price instanceof CoursePassPrice) {
                $prices[$price->getCourse()->getId()->toRfc4122()] = $price;
            }
        }

        return $prices;
    }
}
