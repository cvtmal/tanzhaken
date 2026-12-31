<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payments;

use App\Payments\Service\PassRenewals;
use App\Payments\Service\StatementImports;
use App\Tests\Factory\CourseFactory;
use App\Tests\Factory\EnrollmentFactory;
use App\Tests\Factory\PaymentProfileFactory;
use App\Tests\Factory\TeacherFactory;
use App\Tests\Support\CamtFile;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PilotFiguresTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    public function test_only_codes_that_had_their_seven_days_count(): void
    {
        self::bootKernel();
        self::mockTime('2026-03-02 18:00:00');
        self::assertStringContainsString('none yet', $this->figures());

        $teacher = TeacherFactory::createOne();
        PaymentProfileFactory::createOne(['teacher' => $teacher]);
        $course = CourseFactory::createOne(['teacher' => $teacher]);
        $renewals = self::getContainer()->get(PassRenewals::class);
        self::assertInstanceOf(PassRenewals::class, $renewals);
        $imports = self::getContainer()->get(StatementImports::class);
        self::assertInstanceOf(StatementImports::class, $imports);
        $references = [];
        $ask = static function () use ($renewals, $teacher, $course, &$references): void {
            $offer = $renewals->offerFor($teacher, EnrollmentFactory::createOne(['course' => $course])->getId());
            self::assertNotNull($offer?->code);
            $references[] = $offer->code->reference;
        };
        $ask(); // paid on the seventh day
        $ask(); // paid on the eighth
        $ask(); // not paid
        self::mockTime('2026-03-20 18:00:00');
        $ask(); // too new to count
        $imports->import($teacher, new CamtFile('CH5800791123000889012')
            ->credit('2026-03-09', '180.00', 'A', $references[0])
            ->credit('2026-03-10', '180.00', 'B', $references[1])
            ->credit('2026-03-10', '170.00', 'C', $references[2])
            ->xml());

        $output = $this->figures();
        self::assertStringContainsString('1 of 3 (33.3 %)', $output);
        self::assertStringContainsString('2 of 3 (66.7 %)', $output);
    }

    private function figures(): string
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('app:payments:figures'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }
}
