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
 * Where a teacher's students pay, and the usual pass. One per teacher. Without an enabled profile
 * the app shows no payment code anywhere. The values are validated by Service\PaymentSettings.
 */
#[ORM\Entity]
#[ORM\Table(name: 'payment_profile')]
#[ORM\UniqueConstraint(name: 'uk_payment_profile_teacher', columns: ['teacher_id'])]
class PaymentProfile implements TeacherOwned
{
    public const HOLDER_MAX = 70;
    public const STREET_MAX = 70;
    public const HOUSE_NUMBER_MAX = 16;
    public const POSTAL_CODE_MAX = 16;
    public const TOWN_MAX = 35;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Teacher $teacher;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $enabled = true;

    /**
     * @param string $iban     electronic format, upper case, no spaces
     * @param string $country  ISO 3166-1 alpha-2 of the holder's address
     * @param string $currency CHF or EUR
     * @param int    $amount   price of one pass in cents
     */
    public function __construct(
        Teacher $teacher,
        #[ORM\Column(length: self::HOLDER_MAX)]
        private string $holder,
        #[ORM\Column(length: self::STREET_MAX)]
        private string $street,
        #[ORM\Column(length: self::HOUSE_NUMBER_MAX)]
        private string $houseNumber,
        #[ORM\Column(length: self::POSTAL_CODE_MAX)]
        private string $postalCode,
        #[ORM\Column(length: self::TOWN_MAX)]
        private string $town,
        #[ORM\Column(length: 2)]
        private string $country,
        #[ORM\Column(length: 34)]
        private string $iban,
        #[ORM\Column(length: 3)]
        private string $currency,
        #[ORM\Column(type: Types::INTEGER)]
        private int $lessons,
        #[ORM\Column(type: Types::INTEGER)]
        private int $amount,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $updatedAt,
    ) {
        $this->id = Uuid::v7();
        $this->teacher = $teacher;
    }

    public function change(
        string $holder,
        string $street,
        string $houseNumber,
        string $postalCode,
        string $town,
        string $country,
        string $iban,
        string $currency,
        int $lessons,
        int $amount,
        \DateTimeImmutable $now,
    ): void {
        $this->holder = $holder;
        $this->street = $street;
        $this->houseNumber = $houseNumber;
        $this->postalCode = $postalCode;
        $this->town = $town;
        $this->country = $country;
        $this->iban = $iban;
        $this->currency = $currency;
        $this->lessons = $lessons;
        $this->amount = $amount;
        $this->updatedAt = $now;
        $this->enabled = true;
    }

    public function disable(\DateTimeImmutable $now): void
    {
        $this->enabled = false;
        $this->updatedAt = $now;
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

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getHolder(): string
    {
        return $this->holder;
    }

    public function getStreet(): string
    {
        return $this->street;
    }

    public function getHouseNumber(): string
    {
        return $this->houseNumber;
    }

    public function getPostalCode(): string
    {
        return $this->postalCode;
    }

    public function getTown(): string
    {
        return $this->town;
    }

    public function getCountry(): string
    {
        return $this->country;
    }

    public function getIban(): string
    {
        return $this->iban;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getLessons(): int
    {
        return $this->lessons;
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
