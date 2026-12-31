<?php

declare(strict_types=1);

namespace App\Payments\Entity;

use App\Courses\Entity\Enrollment;
use App\Credits\Entity\CreditGrant;
use App\Shared\Security\TeacherOwned;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * The next pass a student was asked to pay: one enrollment (= student and course), a number of
 * lessons and a price, fixed when the code was first shown. Its reference is what the payment code
 * carries, so the reference alone says who paid for what. At most one is open per enrollment
 * (`open_marker` is the enrollment id while open, else NULL, and unique).
 */
#[ORM\Entity]
#[ORM\Table(name: 'pass_request')]
#[ORM\UniqueConstraint(name: 'uk_pass_request_reference', columns: ['reference_number'])]
#[ORM\UniqueConstraint(name: 'uk_pass_request_open', columns: ['open_marker'])]
#[ORM\UniqueConstraint(name: 'uk_pass_request_grant', columns: ['credit_grant_id'])]
#[ORM\Index(name: 'idx_pass_request_enrollment', columns: ['enrollment_id'])]
#[ORM\Index(name: 'idx_pass_request_payment', columns: ['payment_id'])]
class PassRequest implements TeacherOwned
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Enrollment $enrollment;

    /** 12 random digits (Service\Code\References puts them into an RF or a QR reference). */
    #[ORM\Column(type: Types::STRING, length: 12, options: ['fixed' => true])]
    private string $referenceNumber;

    #[ORM\Column(type: Types::INTEGER)]
    private int $lessons;

    /** Cents. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $amount;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(length: 16, enumType: PassRequestStatus::class)]
    private PassRequestStatus $status = PassRequestStatus::Open;

    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $openMarker;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'payment_id', nullable: true, onDelete: 'SET NULL')]
    private ?BankPayment $payment = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'credit_grant_id', nullable: true, onDelete: 'SET NULL')]
    private ?CreditGrant $creditGrant = null;

    public function __construct(Enrollment $enrollment, string $referenceNumber, int $lessons, int $amount, string $currency, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7();
        $this->enrollment = $enrollment;
        $this->referenceNumber = $referenceNumber;
        $this->lessons = $lessons;
        $this->amount = $amount;
        $this->currency = $currency;
        $this->openMarker = $enrollment->getId();
        $this->createdAt = $now;
    }

    public function pay(BankPayment $payment, CreditGrant $grant, \DateTimeImmutable $now): void
    {
        $this->close(PassRequestStatus::Paid, $now);
        $this->payment = $payment;
        $this->creditGrant = $grant;
    }

    /**
     * @param CreditGrant|null $grant the pass granted for it; null when the teacher had added one already
     */
    public function settle(?CreditGrant $grant, \DateTimeImmutable $now): void
    {
        $this->close(PassRequestStatus::Settled, $now);
        $this->creditGrant = $grant;
    }

    public function replace(\DateTimeImmutable $now): void
    {
        $this->close(PassRequestStatus::Replaced, $now);
    }

    /**
     * The credit was undone: the pass is owed again. `$open` is false when a newer request is open.
     */
    public function reopen(bool $open, \DateTimeImmutable $now): void
    {
        $this->payment = null;
        $this->creditGrant = null;
        $this->status = $open ? PassRequestStatus::Open : PassRequestStatus::Replaced;
        $this->openMarker = $open ? $this->enrollment->getId() : null;
        $this->closedAt = $open ? null : $now;
    }

    private function close(PassRequestStatus $status, \DateTimeImmutable $now): void
    {
        $this->status = $status;
        $this->openMarker = null;
        $this->closedAt = $now;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function ownerId(): Uuid
    {
        return $this->enrollment->ownerId();
    }

    public function getEnrollment(): Enrollment
    {
        return $this->enrollment;
    }

    public function getReferenceNumber(): string
    {
        return $this->referenceNumber;
    }

    public function getLessons(): int
    {
        return $this->lessons;
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getStatus(): PassRequestStatus
    {
        return $this->status;
    }

    public function isOpen(): bool
    {
        return null !== $this->openMarker;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getClosedAt(): ?\DateTimeImmutable
    {
        return $this->closedAt;
    }

    public function getPayment(): ?BankPayment
    {
        return $this->payment;
    }

    public function getCreditGrant(): ?CreditGrant
    {
        return $this->creditGrant;
    }
}
