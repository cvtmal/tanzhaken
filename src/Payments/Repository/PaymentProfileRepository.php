<?php

declare(strict_types=1);

namespace App\Payments\Repository;

use App\Account\Entity\Teacher;
use App\Payments\Entity\PaymentProfile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PaymentProfile>
 */
class PaymentProfileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaymentProfile::class);
    }

    public function findFor(Teacher $teacher): ?PaymentProfile
    {
        return $this->findOneBy(['teacher' => $teacher]);
    }
}
