<?php

declare(strict_types=1);

namespace App\Tests\Functional\CheckIn;

use App\Attendance\Entity\AttendanceStatus;
use App\Tests\Factory\AttendanceFactory;
use App\Tests\Factory\PaymentProfileFactory;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The payment card on the check-in result: only when the pass has run out and the teacher takes
 * payments, and never at the cost of the check-in itself.
 */
#[ResetDatabase]
final class NextPassCardTest extends WebTestCase
{
    use OpensPublicCheckIn;

    private const LAST_LESSON = [['firstName' => 'Anna', 'lastName' => 'Vanderhoeven', 'credits' => 1]];

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->resetCheckInLimits($this->browser);
    }

    public function test_the_last_lesson_shows_the_code_for_the_next_pass_below_the_check_in(): void
    {
        [$teacher, , [$anna]] = self::openPublicCheckIn(self::LAST_LESSON);
        PaymentProfileFactory::createOne(['teacher' => $teacher]);

        $crawler = self::confirm($this->browser, $anna->getId()->toRfc4122());

        self::assertResponseStatusCodeSame(200);
        self::assertPublicResponse($this->browser);
        self::assertSelectorTextSame('h1', "You're checked in, Anna V.");
        self::assertSame('0', $crawler->filter('.checkin-pass__number')->text());
        self::assertSelectorNotExists('.checkin-pass__note');
        self::assertCount(1, $crawler->filter('.checkin-pass ~ .pay-card'));
        self::assertSelectorTextSame('.pay-amount', "CHF\u{A0}180.00");
        self::assertSelectorTextSame('.pay-card__what', '10 lessons with '.self::TEACHER_NAME);
        self::assertSelectorTextSame('.pay-card__lead', 'That was the last lesson on your pass.');
        self::assertCount(1, $crawler->filter('.pay-code[role="img"] svg'));
        self::assertSame('Payment code: 10 lessons, CHF 180.00 to Tanzschule Muster', str_replace("\u{A0}", ' ', (string) $crawler->filter('.pay-code')->attr('aria-label')));
        self::assertStringNotContainsString('Vanderhoeven', $crawler->html());

        // Both links of the card work without the check-in.
        $this->browser->click($crawler->selectLink('Pay later or copy the details')->link());
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextSame('h1', 'Next pass for Anna V.');
        $this->browser->request('GET', (string) $crawler->filter('.pay-card a[download]')->attr('href'));
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'image/png');
    }

    public function test_a_repeated_check_in_shows_the_same_request_again(): void
    {
        [$teacher, , [$anna]] = self::openPublicCheckIn(self::LAST_LESSON);
        PaymentProfileFactory::createOne(['teacher' => $teacher]);

        $first = self::confirm($this->browser, $anna->getId()->toRfc4122())->filter('.pay-card')->html();
        $second = self::confirm($this->browser, $anna->getId()->toRfc4122())->filter('.pay-card')->html();

        self::assertSelectorTextSame('h1', 'Already checked in');
        self::assertSame($first, $second);
        self::assertSame(1, self::requestCount());
    }

    public function test_an_owed_lesson_says_that_it_comes_off_the_next_pass(): void
    {
        [$teacher, , [$anna]] = self::openPublicCheckIn([['firstName' => 'Anna', 'lastName' => 'Berg', 'credits' => 0]]);
        PaymentProfileFactory::createOne(['teacher' => $teacher]);

        self::confirm($this->browser, $anna->getId()->toRfc4122());

        self::assertSelectorTextSame('.checkin-pass__owed', '1 lesson owed');
        self::assertSelectorTextSame('.pay-card__lead', 'This lesson comes off your next pass.');
    }

    public function test_no_card_while_lessons_are_left(): void
    {
        [$teacher, , [$anna]] = self::openPublicCheckIn([['firstName' => 'Anna', 'lastName' => 'Berg', 'credits' => 2]]);
        PaymentProfileFactory::createOne(['teacher' => $teacher]);

        self::confirm($this->browser, $anna->getId()->toRfc4122());

        self::assertPlainResult('Nearly used up. Ask '.self::TEACHER_NAME.' about a new pass next time.');
        self::assertSame(0, self::requestCount());
    }

    public function test_no_card_when_the_teacher_takes_no_payments(): void
    {
        [, , [$anna]] = self::openPublicCheckIn(self::LAST_LESSON);
        PaymentProfileFactory::createOne();

        self::confirm($this->browser, $anna->getId()->toRfc4122());

        self::assertPlainResult('That was the last lesson on your pass. Time for a new one.');
        self::assertSame(0, self::requestCount());
    }

    public function test_nothing_is_asked_for_a_lesson_the_teacher_marked(): void
    {
        [$teacher, $lesson, [$anna]] = self::openPublicCheckIn([['firstName' => 'Anna', 'lastName' => 'Berg', 'credits' => 0]]);
        PaymentProfileFactory::createOne(['teacher' => $teacher]);
        AttendanceFactory::createOne(['lessonSession' => $lesson, 'student' => $anna->getStudent(), 'status' => AttendanceStatus::Absent]);

        self::confirm($this->browser, $anna->getId()->toRfc4122());

        self::assertSelectorTextSame('h1', 'Your teacher has already marked this lesson.');
        self::assertSelectorNotExists('.pay-card');
        self::assertSame(0, self::requestCount());
    }

    public function test_a_failing_database_table_does_not_touch_the_check_in(): void
    {
        [$teacher, , [$anna]] = self::openPublicCheckIn(self::LAST_LESSON);
        PaymentProfileFactory::createOne(['teacher' => $teacher]);
        // A temporary table hides the real one. ALTER TABLE would end the transaction of the test on MariaDB
        // and leave the database without the table.
        self::connection()->executeStatement('CREATE TEMPORARY TABLE pass_request (hidden INTEGER)');
        try {
            self::confirm($this->browser, $anna->getId()->toRfc4122());
        } finally {
            self::connection()->executeStatement(self::connection()->getDatabasePlatform() instanceof SQLitePlatform ? 'DROP TABLE temp.pass_request' : 'DROP TEMPORARY TABLE pass_request');
        }

        $this->assertCheckedInWithoutCard();
        self::assertSame(0, self::balanceOf($anna));
    }

    public function test_a_code_that_cannot_be_drawn_does_not_touch_the_check_in(): void
    {
        [$teacher, , [$anna]] = self::openPublicCheckIn(self::LAST_LESSON);
        PaymentProfileFactory::createOne(['teacher' => $teacher, 'iban' => PaymentProfileFactory::GERMAN_IBAN, 'currency' => 'CHF']);

        self::confirm($this->browser, $anna->getId()->toRfc4122());

        $this->assertCheckedInWithoutCard();
        self::assertSame(0, self::balanceOf($anna));
    }

    private function assertCheckedInWithoutCard(): void
    {
        self::assertPublicResponse($this->browser);
        self::assertSelectorTextSame('h1', "You're checked in, Anna V.");
        self::assertPlainResult('That was the last lesson on your pass. Time for a new one.');
        self::assertSame(1, self::attendanceCount());
    }

    private static function assertPlainResult(string $note): void
    {
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextSame('.checkin-pass__note', $note);
        self::assertSelectorNotExists('.pay-card');
        self::assertSelectorNotExists('a[href^="/p/"]');
    }

    private static function requestCount(): int
    {
        return (int) self::connection()->fetchOne('SELECT COUNT(*) FROM pass_request');
    }
}
