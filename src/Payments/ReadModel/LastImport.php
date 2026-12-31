<?php

declare(strict_types=1);

namespace App\Payments\ReadModel;

use App\Account\Entity\Teacher;
use Doctrine\DBAL\Connection;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * When the teacher last uploaded a bank file, so they know from which day the next one must start.
 */
final class LastImport
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function at(Teacher $teacher): ?\DateTimeImmutable
    {
        $at = $this->connection->fetchOne(
            'SELECT MAX(imported_at) FROM statement_import WHERE teacher_id = :teacher',
            ['teacher' => $teacher->getId()],
            ['teacher' => UuidType::NAME],
        );

        return \is_string($at) ? new \DateTimeImmutable($at, new \DateTimeZone('UTC')) : null;
    }
}
