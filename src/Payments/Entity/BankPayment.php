<?php

declare(strict_types=1);

namespace App\Payments\Entity;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Enrollment;
use App\Shared\Security\TeacherOwned;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * One incoming payment that credited a pass or waits for the teacher. The unique key
 * (teacher, fingerprint, occurrence) makes a second import of the same line impossible, also when
 * two uploads race: the losing transaction rolls back with its credits.
 */
#[ORM\Entity]
#[ORM\Table(name: 'bank_payment')]
#[ORM\UniqueConstraint(name: 'uk_bank_payment_line', columns: ['teacher_id', 'fingerprint', 'occurrence'])]
#[ORM\Index(name: 'idx_bank_payment_teacher_status', columns: ['teacher_id', 'status'])]
#[ORM\Index(name: 'idx_bank_payment_suggestion', columns: ['suggested_enrollment_id'])]
#[ORM\Index(name: 'idx_bank_payment_import', columns: ['import_id'])]
class BankPayment implements TeacherOwned
{
    public const NAME_MAX = 140;
    public const TEXT_MAX = 500;
    public const BANK_REFERENCE_MAX = 64;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Teacher $teacher;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'import_id', nullable: false, onDelete: 'CASCADE')]
    private StatementImport $import;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $bookedOn;

    /** Cents; negative for a returned payment. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $amount;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(length: self::NAME_MAX, nullable: true)]
    private ?string $payerName;

    #[ORM\Column(length: 34, nullable: true)]
    private ?string $payerIban;

    #[ORM\Column(length: self::TEXT_MAX)]
    private string $text;

    #[ORM\Column(length: self::BANK_REFERENCE_MAX, nullable: true)]
    private ?string $bankReference;

    /** SHA-256 of what identifies the line (Service\Matching\Fingerprint). */
    #[ORM\Column(type: Types::STRING, length: 64, options: ['fixed' => true])]
    private string $fingerprint;

    /** 1 for the first of several identical lines, 2 for the next. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $occurrence;

    #[ORM\Column(length: 16, enumType: BankPaymentStatus::class)]
    private BankPaymentStatus $status = BankPaymentStatus::Review;

    #[ORM\Column(length: 16, nullable: true, enumType: MatchBasis::class)]
    private ?MatchBasis $basis = null;

    #[ORM\Column(length: 32, nullable: true, enumType: ReviewReason::class)]
    private ?ReviewReason $reason = null;

    /** Whose pass the payment most likely is: the first suggestion in the review list. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'suggested_enrollment_id', nullable: true, onDelete: 'SET NULL')]
    private ?Enrollment $suggestion = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    public function __construct(
        StatementImport $import,
        \DateTimeImmutable $bookedOn,
        int $amount,
        string $currency,
        ?string $payerName,
        ?string $payerIban,
        string $text,
        ?string $bankReference,
        string $fingerprint,
        int $occurrence,
    ) {
        $this->id = Uuid::v7();
        $this->teacher = $import->getTeacher();
        $this->import = $import;
        $this->bookedOn = $bookedOn;
        $this->amount = $amount;
        $this->currency = $currency;
        $this->payerName = null === $payerName ? null : mb_substr($payerName, 0, self::NAME_MAX);
        $this->payerIban = $payerIban;
        $this->text = mb_substr($text, 0, self::TEXT_MAX);
        $this->bankReference = null === $bankReference ? null : mb_substr($bankReference, 0, self::BANK_REFERENCE_MAX);
        $this->fingerprint = $fingerprint;
        $this->occurrence = $occurrence;
    }

    public function credit(MatchBasis $basis, \DateTimeImmutable $now): void
    {
        $this->status = BankPaymentStatus::Credited;
        $this->basis = $basis;
        $this->reason = null;
        $this->suggestion = null;
        $this->resolvedAt = $now;
    }

    public function review(ReviewReason $reason, ?Enrollment $suggestion): void
    {
        $this->status = BankPaymentStatus::Review;
        $this->basis = null;
        $this->reason = $reason;
        $this->suggestion = $suggestion;
        $this->resolvedAt = null;
    }

    public function dismiss(\DateTimeImmutable $now): void
    {
        $this->status = BankPaymentStatus::Dismissed;
        $this->basis = null;
        $this->resolvedAt = $now;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function ownerId(): Uuid
    {
        return $this->teacher->getId();
    }

    public function getImport(): StatementImport
    {
        return $this->import;
    }

    public function getBookedOn(): \DateTimeImmutable
    {
        return $this->bookedOn;
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getPayerName(): ?string
    {
        return $this->payerName;
    }

    public function getPayerIban(): ?string
    {
        return $this->payerIban;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function getBankReference(): ?string
    {
        return $this->bankReference;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getOccurrence(): int
    {
        return $this->occurrence;
    }

    public function getStatus(): BankPaymentStatus
    {
        return $this->status;
    }

    public function getBasis(): ?MatchBasis
    {
        return $this->basis;
    }

    public function getReason(): ?ReviewReason
    {
        return $this->reason;
    }

    public function getSuggestion(): ?Enrollment
    {
        return $this->suggestion;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }
}
