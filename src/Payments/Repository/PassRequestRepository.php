<?php

declare(strict_types=1);

namespace App\Payments\Repository;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Enrollment;
use App\Payments\Entity\BankPayment;
use App\Payments\Entity\PassRequest;
use App\Payments\Entity\PassRequestStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * @extends ServiceEntityRepository<PassRequest>
 */
class PassRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PassRequest::class);
    }

    public function findOpenFor(Enrollment $enrollment): ?PassRequest
    {
        return $this->findOneBy(['openMarker' => $enrollment->getId()]);
    }

    /**
     * @return list<PassRequest>
     */
    public function findPaidBy(BankPayment $payment): array
    {
        return $this->findBy(['payment' => $payment]);
    }

    /**
     * The request of the enrollment that a bank payment paid last.
     */
    public function findLastPaidFor(Enrollment $enrollment): ?PassRequest
    {
        return $this->findOneBy(['enrollment' => $enrollment, 'status' => PassRequestStatus::Paid], ['closedAt' => 'DESC', 'id' => 'DESC']);
    }

    /**
     * The request itself when it was paid or settled; for a replaced one the first that was paid or
     * settled in its place. Null while the pass is owed.
     */
    public function findMetInstead(PassRequest $request): ?PassRequest
    {
        $met = [PassRequestStatus::Paid, PassRequestStatus::Settled];
        if (PassRequestStatus::Replaced !== $request->getStatus()) {
            return \in_array($request->getStatus(), $met, true) ? $request : null;
        }
        $found = $this->createQueryBuilder('r')
            ->andWhere('r.enrollment = :enrollment')
            ->andWhere('r.status IN (:met)')
            ->andWhere('r.closedAt >= :replaced')
            ->setParameter('enrollment', $request->getEnrollment()->getId(), UuidType::NAME)
            ->setParameter('met', $met)
            ->setParameter('replaced', $request->getClosedAt(), Types::DATETIME_IMMUTABLE)
            ->orderBy('r.closedAt', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $found instanceof PassRequest ? $found : null;
    }

    /**
     * Every request of the teacher, oldest first, with its enrollment, course and student loaded; read
     * anew, also when another file was imported in the same request.
     *
     * @return list<PassRequest>
     */
    public function findAllFor(Teacher $teacher): array
    {
        $found = $this->createQueryBuilder('r')
            ->innerJoin('r.enrollment', 'e')
            ->innerJoin('e.course', 'c')
            ->innerJoin('e.student', 's')
            ->leftJoin('r.payment', 'p')
            ->addSelect('e', 'c', 's', 'p')
            ->andWhere('c.teacher = :teacher')
            ->setParameter('teacher', $teacher->getId(), UuidType::NAME)
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return array_values(array_filter(\is_array($found) ? $found : [], static fn (mixed $r): bool => $r instanceof PassRequest));
    }

    /**
     * The open requests of the teacher: at most one per enrollment, however many were paid before.
     *
     * @return list<PassRequest>
     */
    public function findOpenOf(Teacher $teacher): array
    {
        $found = $this->createQueryBuilder('r')
            ->innerJoin('r.enrollment', 'e')
            ->innerJoin('e.course', 'c')
            ->addSelect('e', 'c')
            ->andWhere('c.teacher = :teacher')
            ->andWhere('r.openMarker IS NOT NULL')
            ->setParameter('teacher', $teacher->getId(), UuidType::NAME)
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter(\is_array($found) ? $found : [], static fn (mixed $r): bool => $r instanceof PassRequest));
    }

    /**
     * With enrollment, course and student loaded, for a list.
     *
     * @param array<BankPayment> $payments
     *
     * @return list<PassRequest>
     */
    public function findPaidByAny(array $payments): array
    {
        $found = $this->createQueryBuilder('r')
            ->innerJoin('r.enrollment', 'e')
            ->innerJoin('e.course', 'c')
            ->innerJoin('e.student', 's')
            ->addSelect('e', 'c', 's')
            ->andWhere('r.payment IN (:payments)')
            ->setParameter('payments', array_map(static fn (BankPayment $payment): string => $payment->getId()->toBinary(), array_values($payments)), ArrayParameterType::STRING)
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter(\is_array($found) ? $found : [], static fn (mixed $r): bool => $r instanceof PassRequest));
    }
}
