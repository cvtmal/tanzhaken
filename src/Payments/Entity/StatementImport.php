<?php

declare(strict_types=1);

namespace App\Payments\Entity;

use App\Account\Entity\Teacher;
use App\Shared\Security\TeacherOwned;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * One uploaded statement file: counts only. The file itself and the lines that have nothing to do
 * with passes are never stored.
 */
#[ORM\Entity]
#[ORM\Table(name: 'statement_import')]
#[ORM\Index(name: 'idx_statement_import_teacher', columns: ['teacher_id', 'imported_at'])]
class StatementImport implements TeacherOwned
{
    public const FORMAT_MAX = 60;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Teacher $teacher;

    #[ORM\Column(length: self::FORMAT_MAX)]
    private string $format;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $importedAt;

    #[ORM\Column(type: Types::INTEGER)]
    private int $credited = 0;

    #[ORM\Column(type: Types::INTEGER)]
    private int $toReview = 0;

    #[ORM\Column(type: Types::INTEGER)]
    private int $alreadyImported = 0;

    #[ORM\Column(type: Types::INTEGER)]
    private int $otherIncome = 0;

    #[ORM\Column(type: Types::INTEGER)]
    private int $unreadable = 0;

    public function __construct(Teacher $teacher, string $format, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->teacher = $teacher;
        $this->format = mb_substr($format, 0, self::FORMAT_MAX);
        $this->importedAt = $now;
    }

    public function count(int $credited, int $toReview, int $alreadyImported, int $otherIncome, int $unreadable): void
    {
        $this->credited = $credited;
        $this->toReview = $toReview;
        $this->alreadyImported = $alreadyImported;
        $this->otherIncome = $otherIncome;
        $this->unreadable = $unreadable;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function ownerId(): Uuid
    {
        return $this->teacher->getId();
    }

    public function getTeacher(): Teacher
    {
        return $this->teacher;
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    public function getImportedAt(): \DateTimeImmutable
    {
        return $this->importedAt;
    }

    public function getCredited(): int
    {
        return $this->credited;
    }

    public function getToReview(): int
    {
        return $this->toReview;
    }

    public function getAlreadyImported(): int
    {
        return $this->alreadyImported;
    }

    public function getOtherIncome(): int
    {
        return $this->otherIncome;
    }

    public function getUnreadable(): int
    {
        return $this->unreadable;
    }
}
