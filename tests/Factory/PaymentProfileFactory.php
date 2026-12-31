<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Payments\Entity\PaymentProfile;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * A Swiss teacher with an ordinary IBAN: 10 lessons for CHF 180. The IBAN is the published example
 * of the Swiss payment standards.
 *
 * @extends PersistentObjectFactory<PaymentProfile>
 */
final class PaymentProfileFactory extends PersistentObjectFactory
{
    public const IBAN = 'CH5800791123000889012';
    public const QR_IBAN = 'CH4431999123000889012';
    public const GERMAN_IBAN = 'DE89370400440532013000';

    public static function class(): string
    {
        return PaymentProfile::class;
    }

    public function german(): static
    {
        return $this->with(['country' => 'DE', 'postalCode' => '80331', 'town' => 'München', 'iban' => self::GERMAN_IBAN, 'currency' => 'EUR', 'amount' => 15000]);
    }

    protected function defaults(): array
    {
        return [
            'teacher' => TeacherFactory::new(),
            'holder' => 'Tanzschule Muster',
            'street' => 'Bahnhofstrasse',
            'houseNumber' => '1',
            'postalCode' => '8001',
            'town' => 'Zürich',
            'country' => 'CH',
            'iban' => self::IBAN,
            'currency' => 'CHF',
            'lessons' => 10,
            'amount' => 18000,
            'updatedAt' => Clock::get()->now(),
        ];
    }
}
