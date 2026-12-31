<?php

declare(strict_types=1);

namespace App\Tests\Functional\Payments;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Enrollment;
use App\Payments\Entity\PassRequest;
use App\Payments\Service\PaymentThrottle;
use App\Payments\Service\PaymentTokens;
use App\Tests\Factory\CourseFactory;
use App\Tests\Factory\CreditGrantFactory;
use App\Tests\Factory\EnrollmentFactory;
use App\Tests\Factory\PassRequestFactory;
use App\Tests\Factory\PaymentProfileFactory;
use App\Tests\Factory\StudentFactory;
use App\Tests\Factory\TeacherFactory;
use App\Tests\Functional\CheckIn\OpensPublicCheckIn;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The public payment page /p/{token} and its picture: what a student gets from a saved link.
 */
#[ResetDatabase]
final class PublicPaymentPageTest extends WebTestCase
{
    use OpensPublicCheckIn;

    private const TEACHER_EMAIL = 'mara.lindqvist@tanzraum.example';
    private const STUDENT = ['firstName' => 'Anna', 'lastName' => 'Vanderhoeven', 'email' => 'anna.vanderhoeven@example.com', 'notes' => 'Knee injury in March'];
    private const NUMBER = '123456789012';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->resetCheckInLimits($this->browser);
    }

    public function test_the_page_shows_the_code_and_every_value_to_copy(): void
    {
        $request = self::request();

        $crawler = $this->browser->request('GET', self::path($request));

        self::assertResponseStatusCodeSame(200);
        self::assertPublicResponse($this->browser);
        self::assertSelectorTextSame('h1', 'Next pass for Anna V.');
        self::assertSelectorTextSame('.pay-page__what', '10 lessons · Salsa basics with '.self::TEACHER_NAME);
        self::assertSelectorTextSame('.pay-amount', "CHF\u{A0}180.00");
        self::assertCount(1, $crawler->filter('.pay-code[role="img"] svg'));
        $values = self::values($crawler);
        self::assertSame(['Pay to', 'Postal code and town', 'IBAN', 'Amount', 'Reference'], array_keys($values));
        self::assertSame(['8001 Zürich', '8001 Zürich'], $values['Postal code and town']);
        self::assertSame(['Tanzschule Muster', 'Tanzschule Muster'], $values['Pay to']);
        self::assertSame(['CH58 0079 1123 0008 8901 2', PaymentProfileFactory::IBAN], $values['IBAN']);
        self::assertSame(['CHF 180.00', '180'], $values['Amount']);
        self::assertStringEndsWith('TH'.self::NUMBER, $values['Reference'][1]);
        self::assertSame($values['Reference'][1], str_replace(' ', '', $values['Reference'][0]));
        // Without JavaScript there is no button that does nothing.
        self::assertCount(0, $crawler->filter('[data-copy-value]:not([hidden])'));
        self::assertSame('http://localhost'.self::path($request), $crawler->filter('button[data-copied-label="Link copied"]')->attr('data-copy-value'));
        self::assertSame(self::path($request).'/code.png', $crawler->filter('a[download]')->attr('href'));
        self::assertSelectorNotExists('main [style], main style, main script');
    }

    public function test_a_euro_account_gets_a_giro_code_and_a_comma(): void
    {
        $request = self::request(['amount' => 15050, 'currency' => 'EUR'], profile: ['iban' => PaymentProfileFactory::GERMAN_IBAN, 'currency' => 'EUR', 'amount' => 15050]);

        $values = self::values($this->browser->request('GET', self::path($request)));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['€150.50', '150,50'], $values['Amount']);
        // A GiroCode holds no address, so the page does not give it away either.
        self::assertSame(['Pay to', 'IBAN', 'Amount', 'Reference'], array_keys($values));
        self::assertStringNotContainsString('8001', (string) $this->browser->getCrawler()->filter('.pay-page')->text());
        self::assertSame(PaymentProfileFactory::GERMAN_IBAN, $values['IBAN'][1]);
    }

    public function test_the_picture_is_a_png_with_the_same_protection(): void
    {
        $this->browser->request('GET', self::path(self::request()).'/code.png');

        self::assertResponseStatusCodeSame(200);
        $response = $this->browser->getResponse();
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        self::assertStringStartsWith("\x89PNG\r\n\x1a\n", (string) $response->getContent());
        self::assertPublicHeaders($response);
    }

    public function test_only_public_facts_reach_the_page(): void
    {
        $request = self::request();
        $other = self::request(['referenceNumber' => '999999999999'], ['firstName' => 'Ben', 'lastName' => 'Kowalczykowski'], ['name' => 'Someone Else', 'email' => 'else@example.com'], 'Tango');

        $this->browser->request('GET', self::path($request));
        $body = (string) $this->browser->getResponse()->getContent();

        $enrollment = $request->getEnrollment();
        $secrets = [
            self::TEACHER_EMAIL, ...array_values(array_diff_key(self::STUDENT, ['firstName' => 1])),
            $enrollment->getId()->toRfc4122(), $enrollment->getStudent()->getId()->toRfc4122(), $request->getId()->toRfc4122(),
            'Bahnhofstrasse',
            'Ben', 'Kowalczykowski', 'Someone Else', 'Tango', '999999999999', self::path($other),
        ];
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $body);
        }
    }

    public function test_a_custom_label_is_used(): void
    {
        $request = self::request();
        $request->getEnrollment()->changeLabel('Annie');
        self::flush();

        $this->browser->request('GET', self::path($request));

        self::assertSelectorTextSame('h1', 'Next pass for Annie');
    }

    /**
     * @return iterable<string, array{\Closure(string): string}>
     */
    public static function badTokens(): iterable
    {
        yield 'not a token' => [static fn (string $token): string => 'nonsense'];
        yield 'too long' => [static fn (string $token): string => $token.'A'];
        yield 'tampered signature' => [static fn (string $token): string => substr($token, 0, 30).('A' === $token[30] ? 'B' : 'A').substr($token, 31)];
        yield 'tampered request' => [static fn (string $token): string => ('A' === $token[0] ? 'B' : 'A').substr($token, 1)];
        yield 'genuine, but no such request' => [static fn (string $token): string => self::tokens()->tokenFor(Uuid::v7())];
    }

    /**
     * @param \Closure(string): string $change
     */
    #[DataProvider('badTokens')]
    public function test_any_other_token_gets_the_one_neutral_404(\Closure $change): void
    {
        $token = $change(self::tokens()->tokenFor(self::request()->getId()));

        $this->assertUnavailable('/p/'.$token);
    }

    public function test_switched_off_renewals_answer_404(): void
    {
        $request = self::request();
        $profile = PaymentProfileFactory::repository()->findOneBy(['teacher' => $request->getEnrollment()->getCourse()->getTeacher()]);
        self::assertNotNull($profile);
        $profile->disable(Clock::get()->now());
        self::flush();

        $this->assertUnavailable(self::path($request));
    }

    public function test_an_account_that_cannot_receive_the_payment_answers_404_not_500(): void
    {
        $this->assertUnavailable(self::path(self::request(profile: ['iban' => PaymentProfileFactory::GERMAN_IBAN])));
    }

    public function test_a_settled_request_says_thank_you_and_shows_no_code(): void
    {
        $request = self::request();
        $grant = CreditGrantFactory::createOne(['enrollment' => $request->getEnrollment()]);
        $request->settle($grant, Clock::get()->now());
        self::flush();

        $this->assertThanks($request);
    }

    public function test_the_link_ends_30_days_after_the_pass_was_settled_and_an_unpaid_one_stays(): void
    {
        $now = Clock::get()->now();
        $old = $now->modify('-1 year');
        $settled = self::request();
        $grant = CreditGrantFactory::createOne(['enrollment' => $settled->getEnrollment()]);
        $settled->settle($grant, $now);
        self::flush();
        $replaced = PassRequestFactory::createOne(['enrollment' => $settled->getEnrollment(), 'referenceNumber' => '222222222222', 'now' => $old]);
        $replaced->replace($old);
        $unpaid = self::request(['now' => $old, 'referenceNumber' => '111111111111'], teacher: ['email' => 'else@example.com']);

        foreach ([['-29 days', true], ['-31 days', false]] as [$age, $isShown]) {
            self::connection()->executeStatement("UPDATE pass_request SET closed_at = ? WHERE status = 'settled'", [$now->modify($age)->format('Y-m-d H:i:s')]);
            foreach ([$settled, $replaced] as $request) {
                $isShown ? $this->assertThanks($request) : $this->assertUnavailable(self::path($request));
            }
        }
        $this->browser->request('GET', self::path($unpaid));
        self::assertResponseStatusCodeSame(200);
        self::assertSelectorExists('.pay-code');
    }

    public function test_a_pass_added_by_hand_ends_the_request_for_money(): void
    {
        $request = self::request();
        CreditGrantFactory::createOne(['enrollment' => $request->getEnrollment()]);

        $this->assertThanks($request);
    }

    public function test_after_a_price_change_a_saved_link_keeps_its_price_and_writes_nothing(): void
    {
        $request = self::request(['amount' => 15000]);

        $this->browser->request('GET', self::path($request));

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextSame('.pay-amount', "CHF\u{A0}150.00");
        self::assertSame(['open'], self::connection()->fetchFirstColumn('SELECT status FROM pass_request'));
    }

    public function test_a_link_to_a_replaced_request_shows_the_open_one(): void
    {
        $request = self::request(['amount' => 15000]);
        $request->replace(Clock::get()->now());
        self::flush();

        // Nothing newer was asked for: the saved code can still be paid.
        $this->browser->request('GET', self::path($request));
        self::assertSelectorTextSame('.pay-amount', "CHF\u{A0}150.00");

        $newer = PassRequestFactory::createOne(['enrollment' => $request->getEnrollment()]);
        $crawler = $this->browser->request('GET', self::path($request));
        self::assertSelectorTextSame('.pay-amount', "CHF\u{A0}180.00");
        // The picture is the one of the code on the page.
        self::assertSame(self::path($newer).'/code.png', $crawler->filter('a[download]')->attr('href'));
    }

    public function test_a_student_who_left_the_course_is_not_asked_for_money(): void
    {
        $request = self::request();
        $request->getEnrollment()->leave(Clock::get()->now());
        self::flush();

        $this->assertUnavailable(self::path($request));
    }

    public function test_the_ip_limit_answers_429_for_page_and_picture(): void
    {
        $request = self::request();
        $throttle = self::getContainer()->get(PaymentThrottle::class);
        self::assertInstanceOf(PaymentThrottle::class, $throttle);
        for ($i = 0; $i < 1000 && null === $throttle->allowIp('127.0.0.1'); ++$i) {
        }

        foreach (['', '/code.png'] as $suffix) {
            $this->browser->request('GET', self::path($request).$suffix);

            self::assertResponseStatusCodeSame(429);
            self::assertPublicResponse($this->browser);
            self::assertSelectorTextSame('h1', 'Too many attempts');
            self::assertGreaterThanOrEqual(1, (int) $this->browser->getResponse()->headers->get('Retry-After'));
        }
    }

    private function assertThanks(PassRequest $request): void
    {
        $this->browser->request('GET', self::path($request));

        self::assertResponseStatusCodeSame(200);
        self::assertPublicResponse($this->browser);
        self::assertSelectorTextSame('h1', 'Thank you, Anna V.');
        self::assertSelectorNotExists('.pay-code');
        self::assertStringNotContainsString(PaymentProfileFactory::IBAN, (string) $this->browser->getResponse()->getContent());

        $this->browser->request('GET', self::path($request).'/code.png');
        self::assertResponseStatusCodeSame(404);
    }

    private function assertUnavailable(string $path): void
    {
        foreach (['', '/code.png'] as $suffix) {
            $this->browser->request('GET', $path.$suffix);

            self::assertResponseStatusCodeSame(404);
            self::assertPublicResponse($this->browser);
            self::assertSelectorTextSame('h1', "This payment page isn't available");
            self::assertSelectorTextSame('.error-page__text', 'Ask your teacher for a new link.');
        }
    }

    private static function assertPublicHeaders(Response $response): void
    {
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame([], $response->headers->getCookies());
    }

    /**
     * An asked-for pass of a teacher who takes payments.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $student
     * @param array<string, mixed> $teacher
     * @param array<string, mixed> $profile
     */
    private static function request(
        array $attributes = [],
        array $student = self::STUDENT,
        array $teacher = ['name' => self::TEACHER_NAME, 'email' => self::TEACHER_EMAIL],
        string $course = self::COURSE_NAME,
        array $profile = [],
    ): PassRequest {
        $owner = TeacherFactory::createOne($teacher);
        PaymentProfileFactory::createOne(['teacher' => $owner] + $profile);

        return PassRequestFactory::createOne($attributes + ['enrollment' => self::enrollment($owner, $course, $student), 'referenceNumber' => self::NUMBER]);
    }

    /**
     * @param array<string, mixed> $student
     */
    private static function enrollment(Teacher $teacher, string $course, array $student): Enrollment
    {
        return EnrollmentFactory::createOne([
            'course' => CourseFactory::createOne(['teacher' => $teacher, 'name' => $course]),
            'student' => StudentFactory::createOne(['teacher' => $teacher] + $student),
        ]);
    }

    /**
     * @return array<string, array{string, string}> label => [shown, copied]
     */
    private static function values(Crawler $crawler): array
    {
        $values = [];
        foreach ($crawler->filter('.pay-value')->each(static fn (Crawler $value): array => [
            $value->filter('dt')->text(),
            str_replace("\u{A0}", ' ', $value->filter('.pay-value__text')->text()),
            (string) $value->filter('button')->attr('data-copy-value'),
        ]) as [$label, $shown, $copied]) {
            $values[$label] = [$shown, $copied];
        }

        return $values;
    }

    private static function path(PassRequest $request): string
    {
        return '/p/'.self::tokens()->tokenFor($request->getId());
    }

    private static function tokens(): PaymentTokens
    {
        $tokens = self::getContainer()->get(PaymentTokens::class);
        self::assertInstanceOf(PaymentTokens::class, $tokens);

        return $tokens;
    }

    private static function flush(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->flush();
    }
}
