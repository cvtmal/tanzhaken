<?php

declare(strict_types=1);

namespace App\Tests\Functional\Payments;

use App\Account\Entity\Teacher;
use App\Payments\Entity\BankPayment;
use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Entity\PassRequest;
use App\Payments\Repository\PassRequestRepository;
use App\Tests\Factory\CreditGrantFactory;
use App\Tests\Factory\PaymentProfileFactory;
use App\Tests\Factory\TeacherFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The teacher's payments page without JavaScript: upload, "Please check", who still owes, undo.
 */
#[ResetDatabase]
final class PaymentsPageTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use PaymentPages;

    private KernelBrowser $client;
    private Teacher $teacher;

    protected function setUp(): void
    {
        self::mockTime('2026-03-05 12:00:00');
        $this->client = self::createClient();
        $this->teacher = $this->logInTeacher($this->client);
        PaymentProfileFactory::createOne(['teacher' => $this->teacher]);
    }

    public function test_without_settings_the_page_only_explains_and_leads_to_them(): void
    {
        $this->logInTeacher($this->client);

        $crawler = $this->client->request('GET', '/payments');

        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawler->filter('main a[href="/payments/settings"]')->count());
        self::assertCount(0, $crawler->filter('main form'));
    }

    public function test_an_uploaded_file_credits_the_pass_and_the_same_file_again_changes_nothing(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $file = self::camt(
            self::entry('180.00', 'Anna Muster', self::reference(self::asked($anna))),
            self::entry('49.90', 'Shoe Shop', 'Refund 4711'),
        );

        $crawler = $this->upload(['march.xml' => $file]);

        self::assertSelectorTextContains('.payments-report', '1 pass added');
        self::assertSelectorTextContains('.payments-report', '1 other payment ignored');
        self::assertSame(10, $this->balance($anna));
        self::assertStringContainsString('Anna Muster · Salsa Beginners', $crawler->filter('.payments__history')->text());
        self::assertStringContainsString('Found by the payment code', $crawler->filter('.payments__history')->text());
        self::assertSelectorTextContains('.payments__owing', 'Nobody owes a pass');
        self::assertSelectorTextContains('.payments__last', 'Last upload: Mar 5, 2026.');

        $this->upload(['march.xml' => $file]);

        self::assertSelectorTextContains('.payments-report', 'No new payments for passes');
        self::assertSelectorTextContains('.payments-report', '1 payment was already here');
        self::assertSame(10, $this->balance($anna));
        self::assertSame(1, self::countRows($this->client, 'credit_grant'));
        self::assertSame(1, self::countRows($this->client, 'bank_payment'));
    }

    public function test_several_files_make_one_report_and_a_wrong_file_is_named(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');

        $this->upload([
            'holiday.jpg' => "\xFF\xD8\xFF\xE0 not a statement",
            'march.xml' => self::camt(self::entry('180.00', 'Anna Muster', self::reference(self::asked($anna)))),
            'empty.csv' => ' ',
            'half.xml' => substr(self::camt(self::entry('180.00', 'A', 'B')), 0, 400),
        ]);

        $report = $this->client->getCrawler()->filter('.payments-report')->text();
        self::assertStringContainsString('1 pass added', $report);
        self::assertStringContainsString('“holiday.jpg” was not readThis is not a file we can read.', $report);
        self::assertStringContainsString('“empty.csv” was not readThis file is empty.', $report);
        self::assertStringContainsString('“half.xml” was not readThis file is damaged.', $report);
        self::assertSame(1, self::countRows($this->client, 'statement_import'));
    }

    public function test_a_refused_file_whose_name_is_not_utf_8_is_named(): void
    {
        $this->upload(["caf\xE9<b>.csv" => 'nope']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.payments-report', '“caf?<b>.csv” was not read');
    }

    public function test_the_page_needs_as_many_queries_for_many_payments_as_for_few(): void
    {
        $this->paidAndWaiting(2);
        $few = $this->queriesOfPage();
        $this->paidAndWaiting(12);

        self::assertSame($few, $this->queriesOfPage());
    }

    public function test_the_page_does_not_load_what_was_paid_long_ago(): void
    {
        $this->paidAndWaiting(3);
        $em = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->clear();

        $requests = $this->client->getContainer()->get(PassRequestRepository::class);
        self::assertInstanceOf(PassRequestRepository::class, $requests);
        self::assertCount(3, $requests->findOpenOf($this->teacher));
        self::assertCount(3, $em->getUnitOfWork()->getIdentityMap()[PassRequest::class] ?? []);
        self::assertArrayNotHasKey(BankPayment::class, $em->getUnitOfWork()->getIdentityMap());
    }

    public function test_an_upload_without_a_file_or_token_or_with_a_huge_file_is_refused(): void
    {
        $this->upload([]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.payments__upload', 'Choose a file first.');

        $this->upload(['huge.xml' => str_repeat('x', 5_000_001)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.payments__upload', 'This file is too large.');

        $this->client->request('POST', '/payments/upload', ['statement_upload' => ['_token' => 'invalid']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, self::countRows($this->client, 'statement_import'));
    }

    public function test_the_suggested_student_is_credited_with_one_tap_and_it_can_be_undone(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $crawler = $this->upload(['march.xml' => self::camt(self::entry('90.00', 'Petra Muster', self::reference(self::asked($anna))))]);
        self::assertSelectorTextContains('.payments-report', '1 payment needs your answer');
        self::assertSelectorTextContains('.payment__reason', "The amount is not the price of the pass (CHF\u{A0}180.00).");
        self::assertSelectorTextContains('.owing', 'Payment to check');
        self::assertSame('Add the pass for Anna Muster', $crawler->filter('.payment .btn--primary')->text());

        $this->client->submit($crawler->selectButton('Add the pass for Anna Muster')->form());
        $this->toMessage('toast', 'Pass added for Anna Muster (Salsa Beginners).');
        self::assertSame(10, $this->balance($anna));

        $crawler = $this->client->click($this->client->getCrawler()->filter('.payments__history')->selectLink('Undo')->link());
        self::assertSelectorTextContains('.payments-page__names', 'Anna Muster · Salsa Beginners');
        $this->client->submit($crawler->selectButton('Yes, undo')->form());
        $this->toMessage('toast', 'Undone.');
        self::assertSame(0, $this->balance($anna));
        self::assertSelectorTextContains('.payment__reason', 'You took this pass back.');
    }

    public function test_another_student_with_another_number_of_lessons(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $ben = self::enrolled($this->teacher, 'Ben', 'Beispiel', course: $anna->getCourse());
        $crawler = $this->upload(['march.xml' => self::camt(self::entry('90.00', 'Petra Muster', self::reference(self::asked($anna))))]);
        // The page itself holds no list of students: with 200 of them every card would repeat it.
        self::assertSelectorNotExists('.payment select');
        $form = $this->client->click($crawler->selectLink('Another student or number of lessons')->link())->filter('.payments-page form')->form();
        self::assertSelectorTextContains('.payments-page', 'Petra Muster');
        $page = (string) parse_url($this->client->getRequest()->getUri(), \PHP_URL_PATH);
        self::assertSame($anna->getId()->toRfc4122(), $form->getValues()['enrollment']);

        foreach (['0', '101', 'five'] as $wrong) {
            $this->client->request('POST', $form->getUri(), ['lessons' => $wrong] + $form->getPhpValues());
            self::assertResponseRedirects($page, 303);
            $this->client->followRedirect();
            self::assertSelectorTextContains('.flash-region .alert--danger', 'Enter a number of lessons between 1 and 100.');
        }
        $this->client->request('POST', $form->getUri(), ['enrollment' => ''] + $form->getPhpValues());
        self::assertResponseRedirects($page, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-region .alert--danger', 'Choose a student first.');
        self::assertSame(0, self::countRows($this->client, 'credit_grant'));

        $this->client->submit($form, ['enrollment' => $ben->getId()->toRfc4122(), 'lessons' => '5']);
        $this->toMessage('toast', 'Pass added for Ben Beispiel');
        self::assertSame([0, 5], [$this->balance($anna), $this->balance($ben)]);

        $this->client->request('GET', $page);
        $this->toMessage('alert--danger', 'This payment is already done.');
    }

    public function test_a_payment_nobody_can_be_suggested_for_leads_to_the_choice(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $crawler = $this->upload(['march.xml' => self::camt(self::entry('180.00', 'Petra Beispiel', 'Course fee'))]);
        self::assertSame('Choose a student', trim($crawler->filter('.payment .btn--primary')->text()));

        $form = $this->client->click($crawler->filter('.payment .btn--primary')->link())->filter('.payments-page form')->form();
        self::assertSame('', $form->getValues()['enrollment']);
        $this->client->submit($form, ['enrollment' => $anna->getId()->toRfc4122()]);
        $this->toMessage('toast', 'Pass added for Anna Muster');
        self::assertSame(10, $this->balance($anna));
    }

    public function test_an_undo_page_that_shows_an_older_decision_changes_nothing(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $ben = self::enrolled($this->teacher, 'Ben', 'Beispiel', course: $anna->getCourse());
        $this->upload(['march.xml' => self::camt(self::entry('180.00', 'Anna Muster', self::reference(self::asked($anna))))]);
        $id = $this->payment(BankPaymentStatus::Credited)->getId()->toRfc4122();
        $old = $this->client->request('GET', '/payments/received/'.$id.'/undo')->selectButton('Yes, undo')->form();

        // Another tab undoes it and gives the pass to Ben.
        $this->client->submit($old);
        $choose = $this->client->request('GET', '/payments/received/'.$id.'/choose')->filter('.payments-page form')->form();
        $this->client->submit($choose, ['enrollment' => $ben->getId()->toRfc4122()]);
        self::assertSame([0, 10], [$this->balance($anna), $this->balance($ben)]);

        foreach ([$old->getPhpValues(), array_diff_key($old->getPhpValues(), ['state' => 1])] as $values) {
            $this->client->request('POST', $old->getUri(), $values);
            $this->toMessage('alert--danger', 'This payment is already done. Nothing was changed.');
        }
        self::assertSame([0, 10], [$this->balance($anna), $this->balance($ben)]);
    }

    public function test_an_amount_the_database_cannot_hold_counts_as_unreadable(): void
    {
        $reference = self::reference(self::asked(self::enrolled($this->teacher, 'Anna', 'Muster')));
        $this->upload(['march.xml' => self::camt(
            self::entry('21474836.48', 'Anna Muster', $reference),
            self::entry('-21474836.48', 'Anna Muster', $reference),
            self::entry('21474836.47', 'Anna Muster', $reference),
        )]);

        self::assertSelectorTextContains('.payments-report', '2 lines could not be read.');
        self::assertSame([2147483647], array_map(intval(...), self::db($this->client)->fetchFirstColumn('SELECT amount FROM bank_payment')));
    }

    public function test_the_audit_trail_tells_where_a_pass_came_from(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $ben = self::enrolled($this->teacher, 'Ben', 'Beispiel', course: $anna->getCourse());
        $cleo = self::enrolled($this->teacher, 'Cleo', 'Muster', course: $anna->getCourse());
        $crawler = $this->upload(['march.xml' => self::camt(
            self::entry('180.00', 'Oma', self::reference(self::asked($anna))),
            self::entry('90.00', 'Opa', self::reference(self::asked($ben))),
        )]);
        $this->client->submit($crawler->selectButton('Add the pass for Ben Beispiel')->form());
        $this->client->submit($this->client->request('GET', '/payments/passes/'.$cleo->getId()->toRfc4122().'/paid')->filter('.payments-page form')->form());

        $grants = array_map(static fn (string $id): string => Uuid::fromBinary($id)->toRfc4122(), self::db($this->client)->fetchFirstColumn('SELECT id FROM credit_grant ORDER BY id'));
        $events = self::db($this->client)->fetchAllAssociative("SELECT action, entity_id, details_json FROM audit_event WHERE action IN ('bank_payment.credited', 'credit_grant.paid_another_way') ORDER BY id");
        self::assertSame(['bank_payment.credited', 'bank_payment.credited', 'credit_grant.paid_another_way'], array_column($events, 'action'));
        $details = array_map(static fn (array $event): array => (array) json_decode((string) $event['details_json'], true, flags: \JSON_THROW_ON_ERROR), $events);
        self::assertSame(['amount' => 18000, 'enrollment' => $anna->getId()->toRfc4122(), 'basis' => 'reference', 'grant' => $grants[0]], $details[0]);
        self::assertSame(['amount' => 9000, 'enrollment' => $ben->getId()->toRfc4122(), 'basis' => 'teacher', 'grant' => $grants[1]], $details[1]);
        self::assertSame([$grants[2], ['enrollment' => $cleo->getId()->toRfc4122()]], [Uuid::fromBinary((string) $events[2]['entity_id'])->toRfc4122(), $details[2]]);
    }

    public function test_a_second_tap_on_a_decided_payment_changes_nothing(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $crawler = $this->upload(['march.xml' => self::camt(self::entry('90.00', 'Petra Muster', self::reference(self::asked($anna))))]);
        $form = $crawler->selectButton('Add the pass for Anna Muster')->form();
        $this->client->submit($form);
        $this->client->submit($form);

        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-region .alert--danger', 'This payment is already done.');
        self::assertSame(10, $this->balance($anna));
    }

    public function test_not_for_a_pass_puts_the_payment_aside_and_undo_brings_it_back(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $crawler = $this->upload(['march.xml' => self::camt(self::entry('90.00', 'Petra Muster', self::reference(self::asked($anna))))]);

        $this->client->submit($crawler->selectButton('Not for a pass')->form());
        $this->toMessage('toast', 'Put aside.');
        self::assertSelectorNotExists('.payments__review');
        self::assertSelectorTextContains('.payments__history', 'Put aside (1)');

        $crawler = $this->client->click($this->client->getCrawler()->filter('.payments__history')->selectLink('Undo')->link());
        self::assertSelectorNotExists('.payments-page__names');
        $this->client->submit($crawler->selectButton('Yes, undo')->form());
        $this->toMessage('toast', 'Undone.');
        self::assertSelectorExists('.payments__review');
        self::assertSame(0, self::countRows($this->client, 'credit_grant'));
    }

    public function test_money_for_a_pass_that_was_added_by_hand_adds_nothing(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $request = self::asked($anna);
        CreditGrantFactory::createOne(['enrollment' => $anna, 'quantity' => 10]);

        $crawler = $this->upload(['march.xml' => self::camt(self::entry('180.00', 'Anna Muster', self::reference($request)))]);
        self::assertSame('It is for the pass I already added', $crawler->filter('.payment .btn--primary')->text());

        $this->client->submit($crawler->selectButton('It is for the pass I already added')->form());
        $this->toMessage('toast', 'No extra lessons were added.');
        self::assertSame(10, $this->balance($anna));
        self::assertSame('settled', self::db($this->client)->fetchOne('SELECT status FROM pass_request'));
    }

    public function test_a_returned_payment_leads_to_taking_the_pass_back(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $reference = self::reference(self::asked($anna));
        $this->upload(['march.xml' => self::camt(self::entry('180.00', 'Anna Muster', $reference))]);
        $credited = $this->payment(BankPaymentStatus::Credited)->getId()->toRfc4122();

        $crawler = $this->upload(['april.xml' => self::camt(self::entry('-180.00', 'Anna Muster', $reference))]);
        self::assertSelectorTextContains('.payment__reason', 'The bank took this payment back');
        self::assertCount(0, $crawler->filter('.payment select'));
        $link = $crawler->selectLink('Take the pass back from Anna Muster')->link();
        self::assertStringEndsWith('/payments/received/'.$credited.'/undo', $link->getUri());

        $this->client->submit($this->client->click($link)->selectButton('Yes, undo')->form());
        $this->toMessage('toast', 'Undone.');
        self::assertSame(0, $this->balance($anna));
        self::assertSelectorTextContains('.payments__owing', 'Anna Muster');
    }

    public function test_the_payment_link_can_be_sent_before_and_after_the_code_was_shown(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $crawler = $this->client->request('GET', '/payments');
        self::assertSelectorTextContains('.owing', 'Code not shown yet');

        $this->client->submit($crawler->filter('.owing form')->form());
        self::assertResponseRedirects('/payments/passes/'.$anna->getId()->toRfc4122().'/link', 303);
        $crawler = $this->client->followRedirect();
        $url = (string) $crawler->filter('#payment-url')->attr('value');
        self::assertMatchesRegularExpression('#^http://localhost/p/[A-Za-z0-9_-]{43}$#', $url);
        self::assertStringContainsString('Hi Anna, your Salsa Beginners pass is used up.', $crawler->filter('#payment-message')->text());
        self::assertStringContainsString($url, $crawler->filter('#payment-message')->text());

        $crawler = $this->client->request('GET', '/payments');
        self::assertSelectorTextContains('.owing', 'Code shown on Mar 5, 2026');
        self::assertSame($url, $crawler->filter('.owing [data-copy]')->attr('data-copy'));
        self::assertSame('teacher', self::db($this->client)->fetchOne("SELECT actor_type FROM audit_event WHERE action = 'pass_request.created'"));

        $this->resetLoginThrottling($this->client); // the public page counts in the same pool
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
    }

    public function test_paid_another_way_adds_the_pass_once(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster', -12);
        self::asked($anna);
        $crawler = $this->client->click($this->client->request('GET', '/payments')->selectLink('Paid another way')->link());
        self::assertSelectorTextContains('main', 'This adds 10 lessons for Anna Muster');
        $form = $crawler->selectButton('Yes, add 10 lessons')->form();

        $this->client->submit($form, ['note' => 'Cash']);
        $this->toMessage('toast', '10 lessons added for Anna Muster (Salsa Beginners).');
        self::assertSame(-2, $this->balance($anna));
        self::assertSame('Cash', self::db($this->client)->fetchOne('SELECT note FROM credit_grant'));

        // Still owing: only the balance the page showed tells a second tap from a second pass.
        $this->client->submit($form, ['note' => 'Cash']);
        $this->toMessage('alert--info', 'This list has changed.');
        self::assertSame(-2, $this->balance($anna));
    }

    public function test_a_student_who_owes_nothing_has_no_link_and_no_paid_page(): void
    {
        $id = self::enrolled($this->teacher, 'Anna', 'Muster', 4)->getId()->toRfc4122();

        foreach (['link', 'paid'] as $page) {
            $this->client->request('GET', '/payments/passes/'.$id.'/'.$page);
            $this->toMessage('alert--info', 'This list has changed.');
        }
    }

    public function test_foreign_and_unknown_ids_answer_404(): void
    {
        $other = TeacherFactory::createOne();
        PaymentProfileFactory::createOne(['teacher' => $other]);
        $foreign = self::enrolled($other, 'Fremde', 'Person');
        $file = self::camt(self::entry('90.00', 'Petra Muster', self::reference(self::asked($foreign))));
        $this->client->loginUser($other, 'main');
        $this->upload(['march.xml' => $file]);
        $foreignPayment = $this->payment(BankPaymentStatus::Review)->getId()->toRfc4122();

        $this->client->loginUser($this->teacher, 'main');
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $crawler = $this->upload(['march.xml' => self::camt(self::entry('90.00', 'Petra Muster', self::reference(self::asked($anna))))]);
        $credit = $crawler->selectButton('Add the pass for Anna Muster')->form();
        $token = $credit->getPhpValues()['_token'];
        self::assertStringNotContainsString('Fremde', $crawler->filter('main')->text());

        foreach ([$foreignPayment, Uuid::v7()->toRfc4122()] as $id) {
            foreach (['credit', 'added', 'dismiss', 'undo'] as $action) {
                $this->client->request('POST', '/payments/received/'.$id.'/'.$action, ['_token' => $token, 'enrollment' => $anna->getId()->toRfc4122()]);
                self::assertResponseStatusCodeSame(404, $action);
            }
            foreach (['undo', 'choose'] as $page) {
                $this->client->request('GET', '/payments/received/'.$id.'/'.$page);
                self::assertResponseStatusCodeSame(404);
            }
        }
        foreach ([$foreign->getId()->toRfc4122(), Uuid::v7()->toRfc4122()] as $id) {
            $this->client->request('POST', $credit->getUri(), ['_token' => $token, 'enrollment' => $id]);
            self::assertResponseStatusCodeSame(404);
            foreach (['link', 'paid'] as $page) {
                foreach (['GET', 'POST'] as $method) {
                    $this->client->request($method, '/payments/passes/'.$id.'/'.$page, ['_token' => $token, 'balance' => '0']);
                    self::assertResponseStatusCodeSame(404, $method.' '.$page);
                }
            }
        }
        self::assertSame(0, self::countRows($this->client, 'credit_grant'));
    }

    public function test_a_post_without_a_valid_token_changes_nothing(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $this->upload(['march.xml' => self::camt(self::entry('90.00', 'Petra Muster', self::reference(self::asked($anna))))]);
        $payment = '/payments/received/'.$this->payment(BankPaymentStatus::Review)->getId()->toRfc4122();
        $pass = '/payments/passes/'.$anna->getId()->toRfc4122();

        foreach ([$payment.'/credit', $payment.'/added', $payment.'/dismiss', $payment.'/undo', $pass.'/link', $pass.'/paid', '/payments/settings/off'] as $path) {
            foreach ([[], ['_token' => 'invalid']] as $token) {
                $this->client->request('POST', $path, $token + ['enrollment' => $anna->getId()->toRfc4122(), 'balance' => '0']);
                // An invalid token is an authentication error: the firewall sends to the login.
                self::assertResponseRedirects('/login', 302, $path);
            }
        }
        self::assertSame(0, self::countRows($this->client, 'credit_grant'));
        self::assertSame('review', self::db($this->client)->fetchOne('SELECT status FROM bank_payment'));
        self::assertSame(1, (int) self::db($this->client)->fetchOne('SELECT enabled FROM payment_profile'));
    }

    public function test_the_dashboard_shows_how_many_payments_wait(): void
    {
        $anna = self::enrolled($this->teacher, 'Anna', 'Muster');
        $this->client->request('GET', '/dashboard');
        self::assertSelectorTextSame('.dashboard__payments', 'Go to payments');

        $this->upload(['march.xml' => self::camt(self::entry('90.00', 'Petra Muster', self::reference(self::asked($anna))))]);
        $this->client->request('GET', '/dashboard');
        self::assertSelectorTextSame('.dashboard__payments', '1 payment to check');

        $this->logInTeacher($this->client);
        $this->client->request('GET', '/dashboard');
        self::assertSelectorNotExists('.dashboard__payments');
    }

    public function test_a_visitor_is_sent_to_the_login(): void
    {
        $this->client->request('GET', '/logout');
        $this->client->getCookieJar()->clear();
        foreach (['/payments', '/payments/settings'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/login');
        }
    }

    /**
     * Per item one student whose pass was credited, and one whose payment waits with a suggestion.
     */
    private function paidAndWaiting(int $count): void
    {
        $entries = [];
        for ($i = 0; $i < $count; ++$i) {
            $entries[] = self::entry('180.00', 'P'.$i, self::reference(self::asked(self::enrolled($this->teacher, 'Paid', 'Muster'.$i))));
            $entries[] = self::entry('90.00', 'W'.$i, self::reference(self::asked(self::enrolled($this->teacher, 'Waiting', 'Muster'.$i))));
        }
        $this->upload(['march.xml' => self::camt(...$entries)]);
        self::assertSelectorTextContains('.payments-report', $count.' passes added');
    }

    private function queriesOfPage(): int
    {
        $container = $this->client->getContainer();
        $em = $container->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->clear();
        $holder = $container->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        $holder->reset();
        $this->client->request('GET', '/payments');
        self::assertResponseIsSuccessful();

        return \count($holder->getData()['default'] ?? []);
    }
}
