<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payments;

use App\Tests\Support\PaymentWorld;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Made-up schools whose truth is known: no pass may go to the wrong student, twice, or for money that
 * was something else. One small school in the suite; for thousands of payments set the environment, one
 * database per process:
 *
 *     PAYMENT_WORLDS=20 PAYMENT_SEED=1000 DATABASE_URL=sqlite:////tmp/sim1.db vendor/bin/phpunit --filter PaymentSimulation
 */
#[ResetDatabase]
final class PaymentSimulationTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    public function test_every_pass_is_for_the_payment_that_paid_it(): void
    {
        $isLong = false !== getenv('PAYMENT_WORLDS');
        $worlds = $isLong ? (int) getenv('PAYMENT_WORLDS') : 1;
        $seed = false === getenv('PAYMENT_SEED') ? 1 : (int) getenv('PAYMENT_SEED');
        $sum = ['payments' => 0, 'wrong' => [], 'ignored' => [], 'asked' => []];
        $counts = [];
        self::mockTime();
        for ($i = 0; $i < $worlds; ++$i) {
            self::ensureKernelShutdown();
            self::bootKernel();
            $world = new PaymentWorld(self::getContainer(), $seed + $i, $isLong ? 26 : 10, $isLong ? 22 : 12);
            $world->run();
            $sum['payments'] += $world->payments;
            foreach (['wrong', 'ignored', 'asked'] as $what) {
                $sum[$what] = [...$sum[$what], ...$world->$what];
            }
            foreach ($world->counts as $what => $count) {
                $counts[$what] = ($counts[$what] ?? 0) + $count;
            }
        }
        if ($isLong) {
            ksort($counts);
            fwrite(\STDERR, json_encode($sum + ['counts' => $counts], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n");
        }

        self::assertGreaterThan(0, $sum['payments']);
        self::assertSame([], $sum['wrong']);
    }
}
