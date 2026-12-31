<?php

declare(strict_types=1);

namespace App\Payments\ReadModel;

use App\Account\Entity\Teacher;
use Doctrine\DBAL\Connection;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * The active enrollments a payment can be credited to, for the "another student" choice of the
 * review list: by course name, then student name. One query.
 */
final class PassHolders
{
    private const ACTIVE = <<<'SQL'
        SELECT e.id, c.id AS course_id, c.name AS course_name, s.first_name, s.last_name
        FROM enrollment e
        INNER JOIN course c ON c.id = e.course_id
        INNER JOIN student s ON s.id = e.student_id
        WHERE c.teacher_id = :teacher AND e.left_at IS NULL AND c.archived_at IS NULL AND s.archived_at IS NULL
        ORDER BY c.name, c.id, s.first_name, s.last_name, e.id
        SQL;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<PassHolder>
     */
    public function forTeacher(Teacher $teacher): array
    {
        return array_map(static fn (array $row): PassHolder => new PassHolder(
            Uuid::fromBinary((string) $row['id'])->toRfc4122(),
            Uuid::fromBinary((string) $row['course_id'])->toRfc4122(),
            (string) $row['course_name'],
            trim($row['first_name'].' '.$row['last_name']),
        ), $this->connection->fetchAllAssociative(self::ACTIVE, ['teacher' => $teacher->getId()], ['teacher' => UuidType::NAME]));
    }
}
