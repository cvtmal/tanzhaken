<?php

declare(strict_types=1);

namespace App\Tests\Functional\Payments;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Course;
use App\Payments\Entity\PaymentProfile;
use App\Payments\Repository\PaymentProfileRepository;
use App\Payments\Service\PaymentSettings;
use App\Tests\Factory\CourseFactory;
use App\Tests\Factory\PaymentProfileFactory;
use App\Tests\Factory\TeacherFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The payment settings: account, address, price, own course prices, switching off.
 */
#[ResetDatabase]
final class PaymentSettingsPageTest extends WebTestCase
{
    use PaymentPages;

    private const SWISS = [
        'price' => '180,00', 'currency' => 'CHF', 'lessons' => '10', 'holder' => 'Tanzschule Muster', 'iban' => 'ch58 0079 1123 0008 8901 2',
        'street' => 'Bahnhofstrasse', 'houseNumber' => '1', 'postalCode' => '8001', 'town' => 'Zürich', 'country' => 'CH',
    ];
    private const GERMAN = [
        'currency' => 'EUR', 'iban' => 'DE89 3704 0044 0532 0130 00', 'street' => '', 'houseNumber' => '', 'postalCode' => '', 'town' => '', 'country' => 'DE',
    ] + self::SWISS;

    private KernelBrowser $client;
    private Teacher $teacher;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->teacher = $this->logInTeacher($this->client, TeacherFactory::createOne(['name' => 'Mara Muster', 'timezone' => 'Europe/Zurich']));
    }

    public function test_the_first_save_switches_payments_on(): void
    {
        $form = $this->client->request('GET', '/payments/settings')->selectButton('Save and switch on')->form();
        self::assertSame('Mara Muster', $form->getValues()['payment_settings[holder]']);
        self::assertSame(['CHF', 'CH', '10'], [$form->getValues()['payment_settings[currency]'], $form->getValues()['payment_settings[country]'], $form->getValues()['payment_settings[lessons]']]);

        $this->save(self::SWISS);
        $this->toMessage('toast', 'Payments are on.');

        $profile = $this->profile();
        self::assertTrue($profile->isEnabled());
        self::assertSame([PaymentProfileFactory::IBAN, 18000, 'CHF', 10], [$profile->getIban(), $profile->getAmount(), $profile->getCurrency(), $profile->getLessons()]);

        $form = $this->client->request('GET', '/payments/settings')->selectButton('Save')->form();
        self::assertSame('CH58 0079 1123 0008 8901 2', $form->getValues()['payment_settings[iban]']);
        self::assertSame('180.00', $form->getValues()['payment_settings[price]']);
    }

    public function test_a_german_account_needs_no_address(): void
    {
        $this->save(self::GERMAN);
        $this->toMessage('toast', 'Payments are on.');
        self::assertSame(['EUR', ''], [$this->profile()->getCurrency(), $this->profile()->getTown()]);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'typo in the IBAN' => [['iban' => 'CH59 0079 1123 0008 8901 2'] + self::SWISS, 'iban', 'This IBAN is not right.'];
        yield 'an account elsewhere' => [['iban' => 'NL91 ABNA 0417 1643 00'] + self::GERMAN, 'iban', 'The account must be in Switzerland'];
        yield 'francs to a German account' => [['currency' => 'CHF'] + self::GERMAN, 'currency', 'only takes euros'];
        yield 'euros to a QR-IBAN' => [['iban' => 'CH44 3199 9123 0008 8901 2', 'currency' => 'EUR'] + self::SWISS, 'currency', 'A QR-IBAN only takes francs.'];
        yield 'no town for a QR-bill' => [['town' => ''] + self::SWISS, 'town', 'The Swiss QR-bill needs this.'];
        yield 'only a country prefix' => [['postalCode' => 'CH-'] + self::SWISS, 'postalCode', 'The Swiss QR-bill needs this.'];
        yield 'nothing usable in the name' => [['holder' => '💃'] + self::SWISS, 'holder', 'Latin letters'];
        yield 'no price' => [['price' => ''] + self::SWISS, 'price', 'Enter the price of a pass.'];
        yield 'a price that could be two' => [['price' => '1,800'] + self::SWISS, 'price', 'Enter a price like 180'];
        yield 'a forgotten decimal point' => [['price' => '18000'] + self::SWISS, 'price', 'up to 5000'];
        yield 'no lessons' => [['lessons' => '0'] + self::SWISS, 'lessons', 'between 1 and 100'];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('mistakes')]
    public function test_a_mistake_is_explained_at_its_field(array $values, string $field, string $message): void
    {
        $this->save($values);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#payment_settings_'.$field.'_errors', $message);
        self::assertSame(0, self::countRows($this->client, 'payment_profile'));
    }

    public function test_a_post_without_a_valid_token_saves_nothing(): void
    {
        $this->client->request('POST', '/payments/settings', ['payment_settings' => self::SWISS + ['_token' => 'invalid']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, self::countRows($this->client, 'payment_profile'));
    }

    public function test_courses_can_have_their_own_price_and_go_back_to_the_usual_one(): void
    {
        PaymentProfileFactory::createOne(['teacher' => $this->teacher]);
        $salsa = CourseFactory::createOne(['teacher' => $this->teacher, 'name' => 'Salsa']);
        $tango = CourseFactory::createOne(['teacher' => $this->teacher, 'name' => 'Tango']);

        $this->saveCourses([[$salsa, '200', ''], [$tango, '180.00', '10']]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.toast', 'Course prices saved.');
        self::assertSame([$salsa->getId()->toRfc4122() => [10, 20000]], $this->ownPrices());

        $this->saveCourses([[$salsa, '', '']]);
        self::assertSame([], $this->ownPrices());

        $this->saveCourses([[$salsa, 'much', '']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('details[open] .field__error', 'Enter a price like 180');
    }

    public function test_the_price_of_a_foreign_course_answers_404(): void
    {
        PaymentProfileFactory::createOne(['teacher' => $this->teacher]);
        CourseFactory::createOne(['teacher' => $this->teacher]);
        $form = $this->client->request('GET', '/payments/settings')->selectButton('Save course prices')->form();
        $values = $form->getPhpValues();
        $values['course_prices']['courses'][CourseFactory::createOne()->getId()->toRfc4122()] = ['price' => '1', 'lessons' => '1'];

        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->ownPrices());
    }

    public function test_switching_off_asks_first_and_keeps_the_settings(): void
    {
        PaymentProfileFactory::createOne(['teacher' => $this->teacher]);
        $crawler = $this->client->click($this->client->request('GET', '/payments/settings')->selectLink('Switch payments off')->link());
        self::assertTrue($this->profile()->isEnabled());

        $this->client->submit($crawler->selectButton('Yes, switch off')->form());
        $this->toMessage('toast', 'Payments are switched off.');
        self::assertSelectorTextContains('.empty-state', 'Payments are switched off');
        self::assertFalse($this->profile()->isEnabled());

        $form = $this->client->request('GET', '/payments/settings')->selectButton('Save and switch on')->form();
        $this->client->submit($form);
        $this->toMessage('toast', 'Payments are on.');
        self::assertTrue($this->profile()->isEnabled());
    }

    /**
     * @param array<string, string> $values
     */
    private function save(array $values): void
    {
        $form = $this->client->request('GET', '/payments/settings')->filter('form[name="payment_settings"]')->form();
        $this->client->request('POST', $form->getUri(), ['payment_settings' => $values + $form->getPhpValues()['payment_settings']]);
    }

    /**
     * @param list<array{Course, string, string}> $prices
     */
    private function saveCourses(array $prices): void
    {
        $values = [];
        foreach ($prices as [$course, $price, $lessons]) {
            $values['course_prices[courses]['.$course->getId()->toRfc4122().'][price]'] = $price;
            $values['course_prices[courses]['.$course->getId()->toRfc4122().'][lessons]'] = $lessons;
        }
        $this->client->submit($this->client->request('GET', '/payments/settings')->selectButton('Save course prices')->form(), $values);
    }

    /**
     * @return array<string, array{int, int}> lessons and cents by course id
     */
    private function ownPrices(): array
    {
        $settings = self::getContainer()->get(PaymentSettings::class);
        self::assertInstanceOf(PaymentSettings::class, $settings);

        return array_map(static fn ($price): array => [$price->lessons, $price->amount], $settings->coursePrices($this->profile()));
    }

    private function profile(): PaymentProfile
    {
        $profiles = self::getContainer()->get(PaymentProfileRepository::class);
        self::assertInstanceOf(PaymentProfileRepository::class, $profiles);
        $profile = $profiles->findOneBy([]);
        self::assertNotNull($profile);

        return $profile;
    }
}
