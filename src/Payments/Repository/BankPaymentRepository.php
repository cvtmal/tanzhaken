<?php

declare(strict_types=1);

namespace App\Payments\Repository;

use App\Account\Entity\Teacher;
use App\Payments\Entity\BankPayment;
use App\Payments\Entity\BankPaymentStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<BankPayment>
 */
class BankPaymentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankPayment::class);
    }

    /**
     * The teacher's payment with this id; null when it does not exist or belongs to another teacher.
     */
    public function findOwned(Teacher $teacher, Uuid $id): ?BankPayment
    {
        return $this->findOneBy(['id' => $id, 'teacher' => $teacher]);
    }

    /**
     * The teacher's payments in one state by booking day, with the suggested student and course loaded, for a list.
     *
     * @param 'ASC'|'DESC' $order
     *
     * @return list<BankPayment>
     */
    public function findForList(Teacher $teacher, BankPaymentStatus $status, string $order, ?int $limit = null): array
    {
        $found = $this->createQueryBuilder('p')
            ->leftJoin('p.suggestion', 'e')
            ->leftJoin('e.course', 'c')
            ->leftJoin('e.student', 's')
            ->addSelect('e', 'c', 's')
            ->andWhere('p.teacher = :teacher')
            ->andWhere('p.status = :status')
            ->setParameter('teacher', $teacher->getId(), UuidType::NAME)
            ->setParameter('status', $status)
            ->orderBy('p.bookedOn', $order)
            ->addOrderBy('p.id', $order)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_values(array_filter(\is_array($found) ? $found : [], static fn (mixed $p): bool => $p instanceof BankPayment));
    }
}
