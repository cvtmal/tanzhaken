<?php

declare(strict_types=1);

namespace App\Tests\Integration\Payments;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Course;
use App\Courses\Entity\Enrollment;
use App\Credits\ReadModel\Balances;
use App\Credits\Service\CreditLedger;
use App\Payments\Entity\BankPayment;
use App\Payments\Entity\PassRequestStatus;
use App\Payments\Entity\ReviewReason;
use App\Payments\Exception\InvalidPaymentAction;
use App\Payments\Exception\PaymentNotFound;
use App\Payments\Exception\UnreadableStatement;
use App\Payments\ReadModel\OpenPasses;
use App\Payments\ReadModel\Payments;
use App\Payments\Repository\PassRequestRepository;
use App\Payments\Service\Code\References;
use App\Payments\Service\ImportReport;
use App\Payments\Service\PassRenewals;
use App\Payments\Service\PaymentReview;
use App\Payments\Service\PaymentSettings;
use App\Payments\Service\StatementImports;
use App\Tests\Factory\CourseFactory;
use App\Tests\Factory\EnrollmentFactory;
use App\Tests\Factory\PaymentProfileFactory;
use App\Tests\Factory\StudentFactory;
use App\Tests\Factory\TeacherFactory;
use App\Tests\Integration\DbalRows;
use App\Tests\Support\CamtFile;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * A statement file from upload to balance: what is credited, what is asked, what is left alone, and
 * that no file, however often it comes, credits twice.
 */
#[ResetDatabase]
final class StatementImportsTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use DbalRows;

    private Teacher $teacher;
    private Enrollment $anna;
    private Enrollment $marco;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-03-02 18:00:00');
        $this->teacher = TeacherFactory::createOne();
        PaymentProfileFactory::createOne(['teacher' => $this->teacher]);
        $course = CourseFactory::createOne(['teacher' => $this->teacher, 'name' => 'Salsa Beginners']);
        $this->anna = $this->enroll($course, 'Anna', 'Müller');
        $this->marco = $this->enroll($course, 'Marco', 'Rossi');
    }

    public function test_a_file_credits_asks_and_ignores(): void
    {
        $rf = $this->ask($this->anna);
        $this->ask($this->marco);
        self::mockTime('2026-03-12 09:00:00');

        $report = $this->import($this->file()
            ->credit('2026-03-04', '180.00', 'Oma Müller', 'Danke '.$rf)
            ->credit('2026-03-05', '180.00', 'Marco Rossi', 'Workshop')
            ->credit('2026-03-06', '99.00', 'Gemeinde Musterwil', 'Saal'));

        self::assertSame([1, 1, 0, 1, 0], self::counts($report));
        self::assertSame(10, $this->balance($this->anna));
        self::assertSame(0, $this->balance($this->marco));
        // The other income is counted, not kept.
        self::assertSame(2, self::countRows('bank_payment'));
        self::assertSame('2026-03-04 00:00:00', self::connection()->fetchOne('SELECT granted_at FROM credit_grant'));

        $owing = self::service(OpenPasses::class)->forTeacher($this->teacher);
        self::assertSame(['Marco'], array_map(static fn ($row): string => $row->firstName, $owing));
        self::assertTrue($owing[0]->inReview);
        self::assertSame(['Anna Müller · Salsa Beginners'], self::service(Payments::class)->credited($this->teacher)[0]->credits);
    }

    public function test_the_same_file_again_changes_nothing(): void
    {
        $file = $this->file()
            ->credit('2026-03-04', '180.00', 'Anna Müller', $this->ask($this->anna))
            ->credit('2026-03-05', '180.00', 'Chris Baumann', 'Tanzen');
        $this->ask($this->marco);

        self::assertSame([1, 1, 0, 0, 0], self::counts($this->import($file)));
        self::assertSame([0, 0, 2, 0, 0], self::counts($this->import($file)));
        self::assertSame(10, $this->balance($this->anna));
    }

    public function test_an_overlapping_longer_file_adds_only_the_new_lines(): void
    {
        $anna = $this->ask($this->anna);
        $marco = $this->ask($this->marco);
        $this->import($this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $anna));

        $report = $this->import($this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $anna)->credit('2026-03-06', '180.00', 'Marco Rossi', $marco));

        self::assertSame([1, 0, 1, 0, 0], self::counts($report));
        self::assertSame([10, 10], [$this->balance($this->anna), $this->balance($this->marco)]);
    }

    public function test_one_pass_paid_twice_is_credited_once(): void
    {
        $rf = $this->ask($this->anna);
        $twice = $this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf)->credit('2026-03-04', '180.00', 'Anna Müller', $rf);

        self::assertSame([1, 1, 0, 0, 0], self::counts($this->import($twice)));
        self::assertSame(10, $this->balance($this->anna));
        self::assertSame(ReviewReason::PaidTwice, self::service(Payments::class)->toReview($this->teacher)[0]->reason);
        self::assertSame([0, 0, 2, 0, 0], self::counts($this->import($twice)));
    }

    public function test_the_second_of_two_equal_payments_in_a_later_file_is_a_question(): void
    {
        $rf = $this->ask($this->anna);
        $this->import($this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf));

        $report = $this->import($this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf)->credit('2026-03-04', '180.00', 'Anna Müller', $rf));

        self::assertSame([0, 1, 1, 0, 0], self::counts($report));
        self::assertSame(10, $this->balance($this->anna));
    }

    public function test_a_pass_added_by_hand_is_not_added_again(): void
    {
        $rf = $this->ask($this->anna);
        self::service(CreditLedger::class)->grant($this->teacher, $this->anna->getId(), 10);

        self::assertSame([0, 1, 0, 0, 0], self::counts($this->import($this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf))));
        $payment = self::service(Payments::class)->toReview($this->teacher)[0];
        self::assertSame(ReviewReason::PassAddedByHand, $payment->reason);

        self::service(PaymentReview::class)->belongsToAddedPass($this->teacher, $payment->id);
        self::assertSame(10, $this->balance($this->anna));
        self::assertSame([], self::service(Payments::class)->toReview($this->teacher));
    }

    public function test_undo_takes_the_pass_back_and_asks_again(): void
    {
        $rf = $this->ask($this->anna);
        $file = $this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf);
        $this->import($file);
        $review = self::service(PaymentReview::class);
        $payment = self::service(Payments::class)->credited($this->teacher)[0];

        $review->undo($this->teacher, $payment->id);
        self::assertSame(0, $this->balance($this->anna));
        self::assertSame(ReviewReason::Undone, self::service(Payments::class)->toReview($this->teacher)[0]->reason);
        self::assertTrue(self::service(PassRequestRepository::class)->findOpenFor($this->anna)?->isOpen());
        // The file does not bring it back.
        self::assertSame([0, 0, 1, 0, 0], self::counts($this->import($file)));

        $review->creditTo($this->teacher, $payment->id, $this->marco->getId());
        self::assertSame([0, 10], [$this->balance($this->anna), $this->balance($this->marco)]);

        $this->expectExceptionObject(new InvalidPaymentAction(InvalidPaymentAction::ALREADY_DECIDED));
        $review->creditTo($this->teacher, $payment->id, $this->anna->getId());
    }

    public function test_undo_reads_the_paid_passes_behind_the_lock(): void
    {
        $this->import($this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $this->ask($this->anna)));
        $payment = self::service(Payments::class)->credited($this->teacher)[0];
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        $holder->reset();

        self::service(PaymentReview::class)->undo($this->teacher, $payment->id);

        // Read before it, a second tab could have moved the payment to another student: that pass would
        // stay while the payment waits to be credited again.
        $queries = array_column($holder->getData()['default'] ?? [], 'sql');
        $lock = array_find_key($queries, static fn (string $sql): bool => str_starts_with($sql, 'UPDATE payment_profile'));
        $read = array_find_key($queries, static fn (string $sql): bool => str_contains($sql, 'FROM pass_request'));
        self::assertNotNull($lock);
        self::assertGreaterThan($lock, $read);
    }

    public function test_a_long_history_does_not_slow_down_each_credit(): void
    {
        $file = $this->file();
        for ($i = 0; $i < 20; ++$i) {
            $file->credit('2026-03-04', '180.00', 'Unknown '.$i, 'Workshop', bankId: 'B'.$i);
        }
        $this->import($file);
        self::assertSame(20, self::countRows('bank_payment'));

        $this->import($this->file()->credit('2026-03-05', '180.00', 'Anna Müller', $this->ask($this->anna)));

        // Doctrine compares every managed row on each flush: the stored payments must not be among them.
        $loaded = self::service(EntityManagerInterface::class)->getUnitOfWork()->getIdentityMap()[BankPayment::class] ?? [];
        self::assertCount(1, $loaded);
    }

    public function test_a_price_change_keeps_the_old_code_payable(): void
    {
        $old = $this->ask($this->anna);
        self::service(PaymentSettings::class)->setCoursePrice($this->teacher, $this->anna->getCourse()->getId(), 10, 20000);
        $new = $this->ask($this->anna);
        self::assertNotSame($old, $new);

        self::assertSame([1, 0, 0, 0, 0], self::counts($this->import($this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $old))));
        self::assertSame([PassRequestStatus::Paid, PassRequestStatus::Replaced], array_map(
            static fn ($request): PassRequestStatus => $request->getStatus(),
            self::service(PassRequestRepository::class)->findAllFor($this->teacher),
        ));
    }

    public function test_a_returned_payment_waits_for_the_teacher(): void
    {
        $rf = $this->ask($this->anna);
        $this->import($this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf));
        self::mockTime('2026-03-12 09:00:00');

        self::assertSame([0, 1, 0, 0, 0], self::counts($this->import($this->file()->returned('2026-03-09', '180.00', 'Anna Müller', $rf))));
        self::assertSame(10, $this->balance($this->anna));
        self::assertSame(ReviewReason::Returned, self::service(Payments::class)->toReview($this->teacher)[0]->reason);
    }

    public function test_money_that_came_and_went_in_one_file_pays_nothing(): void
    {
        $rf = $this->ask($this->anna);
        $credit = $this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf);
        $both = $this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf)->returned('2026-03-09', '180.00', 'Anna Müller', $rf);

        self::assertSame([0, 0, 0, 2, 0], self::counts($this->import($both)));
        self::assertSame([['dismissed', 'returned']], self::connection()->fetchAllNumeric('SELECT status, reason FROM bank_payment'));
        // A file that only has the first half does not bring it back, and the whole one stays quiet.
        self::assertSame([0, 0, 1, 0, 0], self::counts($this->import($credit)));
        self::assertSame([0, 0, 1, 1, 0], self::counts($this->import($both)));
        self::assertSame(0, $this->balance($this->anna));

        // Paid again afterwards, that counts.
        $again = $both->credit('2026-03-11', '180.00', 'Anna Müller', $rf);
        self::assertSame([1, 0, 1, 1, 0], self::counts($this->import($again)));
        self::assertSame(10, $this->balance($this->anna));
    }

    public function test_a_returned_payment_without_a_reference_pays_nothing(): void
    {
        $this->ask($this->anna);
        $file = $this->file()->credit('2026-03-04', '180.00', 'Anna Müller', '10er Abo')->debit('2026-03-06', '180.00', 'Anna Müller', 'Rückruf 10er Abo');

        self::assertSame([0, 0, 0, 2, 0], self::counts($this->import($file)));
        self::assertSame(0, $this->balance($this->anna));
    }

    public function test_money_in_one_file_and_its_return_in_another_of_the_same_upload(): void
    {
        $rf = $this->ask($this->anna);
        $files = [
            'b' => $this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf)->xml(),
            'not a statement' => 'x',
            'a' => $this->file()->returned('2026-03-09', '180.00', 'Anna Müller', $rf)->xml(),
        ];

        $results = self::service(StatementImports::class)->importAll($this->teacher, $files);

        self::assertSame(['b', 'not a statement', 'a'], array_keys($results));
        self::assertInstanceOf(UnreadableStatement::class, $results['not a statement']);
        self::assertSame(0, $this->balance($this->anna));
        self::assertSame([], self::service(Payments::class)->toReview($this->teacher));
    }

    public function test_the_return_comes_first(): void
    {
        $rf = $this->ask($this->anna);
        self::assertSame([0, 1, 0, 0, 0], self::counts($this->import($this->file()->returned('2026-03-09', '180.00', 'Anna Müller', $rf))));

        self::assertSame([0, 0, 0, 1, 0], self::counts($this->import($this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf))));
        self::assertSame(0, $this->balance($this->anna));
        self::assertSame([], self::service(Payments::class)->toReview($this->teacher));
    }

    /**
     * A later return of a credited payment is a question, also when the pass was found by name or the
     * bank does not flag the return.
     */
    #[DataProvider('laterReturns')]
    public function test_a_later_return_without_a_flag_or_a_reference(string $paidWith, string $text, bool $isFlagged): void
    {
        $rf = $this->ask($this->anna);
        self::assertSame([1, 0, 0, 0, 0], self::counts($this->import($this->file()->credit('2026-03-04', '180.00', 'Anna Müller', str_replace('RF', $rf, $paidWith)))));

        $file = $this->file();
        $text = str_replace('RF', $rf, $text);
        $file = $isFlagged ? $file->returned('2026-03-09', '180.00', 'Anna Müller', $text) : $file->debit('2026-03-09', '180.00', 'Anna Müller', $text);

        self::assertSame([0, 1, 0, 0, 0], self::counts($this->import($file)));
        $question = self::service(Payments::class)->toReview($this->teacher)[0];
        self::assertSame(ReviewReason::Returned, $question->reason);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function laterReturns(): iterable
    {
        yield 'flagged, paid by name' => ['10er Abo', '', true];
        yield 'flagged, paid by reference, without it' => ['RF', 'Konto geschlossen', true];
        yield 'only words' => ['10er Abo', 'Retoure 10er Abo', false];
        yield 'only our reference' => ['RF', 'Belastung RF', false];
    }

    public function test_an_expense_of_the_same_amount_is_no_return(): void
    {
        $rf = $this->ask($this->anna);
        $file = $this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf)->debit('2026-03-05', '180.00', 'Gemeinde Musterwil', 'Miete Saal')
            ->debit('2026-03-06', '180.00', 'Anna Müller', 'Aushilfe Unterricht');

        self::assertSame([1, 0, 0, 2, 0], self::counts($this->import($file)));
    }

    /**
     * The same payments from another export of the bank: a shorter id, the address after the name.
     */
    public function test_another_export_of_the_same_account_brings_nothing_back(): void
    {
        $anna = $this->ask($this->anna);
        $this->ask($this->marco);
        $this->import($this->file()
            ->credit('2026-03-04', '180.00', 'Anna Müller', $anna, bankId: 'Z260630000001-0001')
            ->credit('2026-03-05', '180.00', 'Marco Rossi', 'Workshop', bankId: 'Z260640000002-0001')
            ->credit('2026-03-05', '180.00', 'Chris Baumann', 'Tanzen', bankId: 'Z260640000003-0001'));

        $rows = [
            '04.03.2026;Gutschrift;"Anna Müller, Lindenweg 4, 8000 Zürich";"'.$anna.'";Z26063000000;180.00',
            '05.03.2026;Gutschrift;"Marco Rossi, Lindenweg 5, 8000 Zürich";Workshop;Z26064000000;180.00',
            '05.03.2026;Gutschrift;"Chris Baumann, Lindenweg 6, 8000 Zürich";Tanzen;X;180.00',
        ];
        $head = "Datum;Buchungstext;Auftraggeber;Zahlungszweck;ZKB-Referenz;Betrag CHF\n";
        $report = self::service(StatementImports::class)->import($this->teacher, $head.implode("\n", $rows)."\n");
        self::assertSame([0, 0, 3, 0, 0], self::counts($report));

        // The second of two equal payments is a new one in this format too.
        $rows[] = '05.03.2026;Gutschrift;"Chris Baumann, Lindenweg 6, 8000 Zürich";Tanzen;Y;180.00';
        $report = self::service(StatementImports::class)->import($this->teacher, $head.implode("\n", $rows)."\n");
        self::assertSame([0, 1, 3, 0, 0], self::counts($report));
    }

    public function test_a_number_that_the_bank_uses_again_is_another_payment(): void
    {
        $head = "Datum;Buchungstext;Auftraggeber;Zahlungszweck;ZKB-Referenz;Betrag CHF\n";
        $this->import($this->file()->credit('2026-01-05', '180.00', 'Anna Müller', $this->ask($this->anna), bankId: '000000017-0001')
            ->credit('2026-03-04', '180.00', 'Marco Rossi', 'Workshop', bankId: '000000018-0001'));
        $marco = $this->ask($this->marco);

        $rows = '04.03.2026;Gutschrift;Marco Rossi;'.$marco.";000000017;180.00\n04.03.2026;Gutschrift;Chris Baumann;Abo;000000018;180.00\n";
        $report = self::service(StatementImports::class)->import($this->teacher, $head.$rows);

        // Neither the old number nor the number of somebody else hides a payment.
        self::assertSame(0, $report->alreadyImported);
    }

    public function test_a_payment_with_the_day_of_another_export_is_not_credited_again(): void
    {
        $this->ask($this->anna);
        $this->import($this->file()->credit('2026-03-06', '180.00', 'Anna Müller', '10er Abo'));
        $payment = self::service(Payments::class)->credited($this->teacher)[0];
        self::service(PaymentReview::class)->undo($this->teacher, $payment->id);
        self::service(PaymentReview::class)->dismiss($this->teacher, $payment->id);

        $csv = "Datum;Auftraggeber;Zahlungszweck;Betrag CHF\n09.03.2026;Anna Müller;10er Abo;180.00\n";
        self::assertSame([0, 1, 0, 0, 0], self::counts(self::service(StatementImports::class)->import($this->teacher, $csv)));
        self::assertSame(0, $this->balance($this->anna));
    }

    public function test_a_payment_with_a_date_to_come_is_a_question(): void
    {
        $rf = $this->ask($this->anna);

        self::assertSame([0, 1, 0, 0, 0], self::counts($this->import($this->file()->credit('2026-03-13', '180.00', 'Anna Müller', $rf))));
        self::assertSame(ReviewReason::NotBookedYet, self::service(Payments::class)->toReview($this->teacher)[0]->reason);
        self::assertSame(0, $this->balance($this->anna));
    }

    public function test_a_file_without_a_currency_is_in_the_one_of_the_teacher(): void
    {
        $rf = $this->ask($this->anna);
        self::mockTime('2026-03-12 09:00:00');

        $report = self::service(StatementImports::class)->import($this->teacher, "Datum;Auftraggeber;Zahlungszweck;Betrag\n04.03.2026;Anna Müller;$rf;180.00\n");

        self::assertSame([1, 0, 0, 0, 0], self::counts($report));
        self::assertSame('CHF', self::connection()->fetchOne('SELECT currency FROM bank_payment'));
        self::assertSame(10, $this->balance($this->anna));
    }

    /**
     * Nobody showed a code, but the last lesson of the pass was before the payment.
     */
    public function test_a_used_up_pass_is_paid_without_a_code(): void
    {
        self::service(CreditLedger::class)->grant($this->teacher, $this->marco->getId(), 10);
        $file = $this->file()->credit('2026-03-04', '180.00', 'Anna Müller', '10er Abo Salsa')->credit('2026-03-04', '180.00', 'Marco Rossi', '10er Abo Salsa');

        self::assertSame([1, 1, 0, 0, 0], self::counts($this->import($file)));
        self::assertSame([10, 10], [$this->balance($this->anna), $this->balance($this->marco)]);
    }

    public function test_the_reference_of_another_teacher_credits_nobody(): void
    {
        $other = TeacherFactory::createOne();
        PaymentProfileFactory::createOne(['teacher' => $other]);

        self::assertSame(
            [0, 1, 0, 0, 0],
            self::counts(self::service(StatementImports::class)->import($other, $this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $this->ask($this->anna))->xml())),
        );
        self::assertSame(0, self::countRows('credit_grant'));

        $payment = self::service(Payments::class)->toReview($other)[0];
        $this->expectException(PaymentNotFound::class);
        self::service(PaymentReview::class)->creditTo($other, $payment->id, $this->anna->getId());
    }

    public function test_an_unreadable_file_changes_nothing(): void
    {
        try {
            self::service(StatementImports::class)->import($this->teacher, "\x89PNG not a statement");
            self::fail('A picture is not a statement.');
        } catch (UnreadableStatement) {
            self::assertSame(0, self::countRows('statement_import'));
        }
    }

    public function test_paid_another_way_grants_the_pass_and_closes_the_request(): void
    {
        $rf = $this->ask($this->anna);
        self::service(PassRenewals::class)->settleByHand($this->teacher, $this->anna->getId(), 'cash');
        self::assertSame(10, $this->balance($this->anna));

        self::assertSame([0, 1, 0, 0, 0], self::counts($this->import($this->file()->credit('2026-03-04', '180.00', 'Anna Müller', $rf))));
        self::assertSame(10, $this->balance($this->anna));
    }

    public function test_a_second_device_cannot_add_the_pass_paid_another_way_again(): void
    {
        $renewals = self::service(PassRenewals::class);
        $renewals->settleByHand($this->teacher, $this->anna->getId(), seenBalance: 0);
        try {
            $renewals->settleByHand($this->teacher, $this->anna->getId(), seenBalance: 0);
            self::fail('The balance is another one now.');
        } catch (InvalidPaymentAction $refusal) {
            self::assertSame(InvalidPaymentAction::BALANCE_CHANGED, $refusal->reason);
        }
        self::assertSame(10, $this->balance($this->anna));
    }

    private function enroll(Course $course, string $first, string $last): Enrollment
    {
        return EnrollmentFactory::createOne([
            'course' => $course,
            'student' => StudentFactory::createOne(['teacher' => $this->teacher, 'firstName' => $first, 'lastName' => $last]),
        ]);
    }

    /**
     * Shows the code to the student; the reference on it.
     */
    private function ask(Enrollment $enrollment): string
    {
        $offer = self::service(PassRenewals::class)->offerFor($this->teacher, $enrollment->getId());
        self::assertNotNull($offer);
        $request = self::service(PassRequestRepository::class)->find($offer->requestId);
        self::assertNotNull($request);

        return References::creditorReference($request->getReferenceNumber());
    }

    private function file(): CamtFile
    {
        self::mockTime('2026-03-12 09:00:00');

        return new CamtFile(PaymentProfileFactory::IBAN);
    }

    private function import(CamtFile $file): ImportReport
    {
        return self::service(StatementImports::class)->import($this->teacher, $file->xml());
    }

    private function balance(Enrollment $enrollment): ?int
    {
        return self::service(Balances::class)->forEnrollment($this->teacher, $enrollment->getId())?->balance;
    }

    /**
     * @return array{int, int, int, int, int} credited, to review, already imported, other, unreadable
     */
    private static function counts(ImportReport $report): array
    {
        return [$report->credited, $report->toReview, $report->alreadyImported, $report->otherIncome, $report->unreadable];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
