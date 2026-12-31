<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payments;

use App\Payments\Service\PassRenewals;
use App\Tests\Factory\EnrollmentFactory;
use App\Tests\Factory\PaymentProfileFactory;
use App\Tests\Integration\DbalRows;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PassRenewalsTest extends KernelTestCase
{
    use DbalRows;

    public function test_a_request_is_only_created_after_a_look_at_the_balance_behind_the_lock(): void
    {
        $enrollment = EnrollmentFactory::createOne();
        $teacher = $enrollment->getCourse()->getTeacher();
        PaymentProfileFactory::createOne(['teacher' => $teacher]);
        $renewals = self::getContainer()->get(PassRenewals::class);
        self::assertInstanceOf(PassRenewals::class, $renewals);
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        $holder->reset();

        self::assertNotNull($renewals->offerFor($teacher, $enrollment->getId()));

        // Without it an upload that credits the pass at the same moment leaves an open request for a paid pass.
        $queries = array_column($holder->getData()['default'] ?? [], 'sql');
        $lock = array_find_key($queries, static fn (string $sql): bool => str_starts_with($sql, 'UPDATE payment_profile'));
        $insert = array_find_key($queries, static fn (string $sql): bool => str_starts_with($sql, 'INSERT INTO pass_request'));
        self::assertNotNull($lock);
        self::assertNotNull($insert);
        self::assertStringContainsString('credit_grant', implode(' ', \array_slice($queries, $lock, $insert - $lock)));
        self::assertSame(1, self::countRows('pass_request'));

        // The code is shown again without the lock: a check-in does not wait for an upload.
        $holder->reset();
        $renewals->offerFor($teacher, $enrollment->getId());
        self::assertStringNotContainsString('UPDATE', implode(' ', array_column($holder->getData()['default'] ?? [], 'sql')));
    }
}
