<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Payments\Entity\PassRequest;
use App\Payments\Service\PassRenewals;
use Symfony\Component\Clock\Clock;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * @extends PersistentObjectFactory<PassRequest>
 */
final class PassRequestFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return PassRequest::class;
    }

    protected function defaults(): array
    {
        return [
            'enrollment' => EnrollmentFactory::new(),
            'referenceNumber' => PassRenewals::newReferenceNumber(),
            'lessons' => 10,
            'amount' => 18000,
            'currency' => 'CHF',
            'now' => Clock::get()->now(),
        ];
    }
}
