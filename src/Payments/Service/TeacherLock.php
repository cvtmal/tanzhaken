<?php

declare(strict_types=1);

namespace App\Payments\Service;

use App\Account\Entity\Teacher;
use Doctrine\DBAL\Connection;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * Makes two payment actions of one teacher run one after the other: two uploads of the same file in
 * two tabs must not both see the student's pass as unpaid.
 */
final class TeacherLock
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * Must be the first statement of the transaction. A write that changes nothing takes the row lock
     * on MariaDB and the write lock on SQLite; what is read afterwards is current.
     */
    public function acquire(Teacher $teacher): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new \LogicException('The teacher lock only holds inside a transaction.');
        }
        $this->connection->executeStatement(
            'UPDATE payment_profile SET enabled = enabled WHERE teacher_id = :teacher',
            ['teacher' => $teacher->getId()],
            ['teacher' => UuidType::NAME],
        );
    }
}
