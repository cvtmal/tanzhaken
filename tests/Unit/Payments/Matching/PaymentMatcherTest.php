<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Matching;

use App\Payments\Entity\MatchBasis;
use App\Payments\Entity\PassRequestStatus;
use App\Payments\Entity\ReviewReason;
use App\Payments\Service\Code\References;
use App\Payments\Service\Matching\Book;
use App\Payments\Service\Matching\Decision;
use App\Payments\Service\Matching\DecisionKind;
use App\Payments\Service\Matching\PaymentMatcher;
use App\Payments\Service\Matching\RequestFacts;
use App\Payments\Service\Matching\Seat;
use App\Payments\Service\Statement\StatementLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Who gets a pass for which payment. Every "review" case here is a pass that would go to the wrong
 * student, or twice to the same one, if the matcher guessed.
 *
 * The class: Anna Müller owes in Salsa (request asked 2026-03-02, number …01); Marco Rossi owes in
 * Tango (…02); Lea and Noah Keller are siblings and both owe (…03, …04); Sofia Weber has lessons
 * left; Jan Huber left the course (…05).
 */
final class PaymentMatcherTest extends TestCase
{
    private const DAY = '2026-03-10';

    public function test_reference_with_the_exact_amount_credits_whoever_paid(): void
    {
        $decision = $this->decide(self::line(text: 'irgendwas '.self::rf(2), payer: 'Oma Bianchi'));

        self::assertCredits($decision, MatchBasis::Reference, ['marco']);
    }

    /**
     * A code saved for one child and used for the other, or for somebody else: only the text tells.
     */
    #[DataProvider('contradictedReferences')]
    public function test_a_reference_against_the_name_in_the_text_is_a_question(StatementLine $line): void
    {
        $decision = $this->decide($line);

        self::assertSame(DecisionKind::Review, $decision->kind);
        self::assertSame(ReviewReason::Ambiguous, $decision->reason);
    }

    /**
     * @return iterable<string, array{StatementLine}>
     */
    public static function contradictedReferences(): iterable
    {
        yield 'full name' => [self::line(text: 'Anna Müller Salsa Abo '.self::rf(2))];
        yield 'first name of the sibling' => [self::line(text: self::rf(3).' für Noah', payer: 'Oma Bianchi')];
        yield 'first name, family name of the payer' => [self::line(text: 'Abo Marco '.self::rf(1), payer: 'Rossi Carla')];
        yield 'the bank repeats the payer, who is the student of the code' => [
            self::line(text: self::rf(3).' Abo Noah Keller ABSENDER: LEA KELLER Lindenweg 4 8000 Zürich', payer: 'LEA KELLER'),
        ];
        yield 'the payer is a student and says so' => [self::line(text: 'Noah Keller '.self::rf(3), payer: 'Noah Keller')];
    }

    public function test_a_family_name_that_is_a_first_name_too(): void
    {
        $book = new Book([self::seat('peter', 'Peter', 'Peter', 'Salsa 1', [self::request(1)]), self::seat('laura', 'Laura', 'Peter', 'Zouk Monday', [self::request(2)])]);

        self::assertSame(ReviewReason::Ambiguous, $this->decide(self::line(text: 'Laura Peter '.self::rf(1), payer: 'Oma Bianchi'), $book)->reason);
        self::assertCredits($this->decide(self::line(text: 'Laura Peter '.self::rf(2), payer: 'Oma Bianchi'), $book), MatchBasis::Reference, ['laura']);
        self::assertCredits($this->decide(self::line(text: 'Salsa 1, Peter P. '.self::rf(1), payer: 'Laura Peter'), $book), MatchBasis::Reference, ['peter']);

        $sisters = new Book([self::seat('lena', 'Lena', 'Keller', 'Salsa 1', [self::request(1)]), self::seat('annalena', 'Anna-Lena', 'Keller', 'Zouk Monday', [self::request(2)])]);
        self::assertSame(ReviewReason::Ambiguous, $this->decide(self::line(text: 'für Anna-Lena '.self::rf(1), payer: 'Lena Keller'), $sisters)->reason);
        self::assertCredits($this->decide(self::line(text: 'für Lena '.self::rf(1), payer: 'Beat Keller'), $sisters), MatchBasis::Reference, ['lena']);
    }

    public function test_one_transfer_with_the_code_of_one_and_the_name_of_the_other(): void
    {
        $line = static fn (string $text): StatementLine => self::line(36000, payer: 'Karin Keller', text: $text, references: [self::rf(3)]);

        self::assertCredits($this->decide($line('+ Noah'), self::book()), MatchBasis::Name, ['lea', 'noah']);
        self::assertCredits($this->decide($line('Lea Noah'), self::book()), MatchBasis::Name, ['lea', 'noah']);
        self::assertSame(ReviewReason::AmountDiffers, $this->decide($line('für Noah'), self::book())->reason);
    }

    public function test_one_transfer_that_may_be_for_a_course_left_or_with_another_price_since(): void
    {
        $line = self::line(36000, payer: 'Karin Keller', text: 'Abo Lea + Noah');
        $replaced = [self::request(6, status: PassRequestStatus::Replaced), self::request(7, 20000)];
        $lea = self::seat('lea', 'Lea', 'Keller', 'Salsa Beginners', [self::request(3)]);
        $noah = self::seat('noah', 'Noah', 'Keller', 'Salsa Beginners', [self::request(4)]);

        self::assertCredits($this->decide($line, new Book([$lea, $noah])), MatchBasis::Name, ['lea', 'noah']);
        $left = self::seat('left', 'Noah', 'Keller', 'Tango Tuesday', [self::request(5)], live: false, studentId: 'noah');
        self::assertSame(DecisionKind::Review, $this->decide($line, new Book([$lea, $noah, $left]))->kind);
        $dearer = self::seat('dearer', 'Noah', 'Keller', 'Tango Tuesday', $replaced, studentId: 'noah');
        self::assertSame(DecisionKind::Review, $this->decide($line, new Book([$lea, $noah, $dearer]))->kind);
    }

    public function test_another_second_first_name_is_another_person(): void
    {
        $book = new Book([self::seat('hans', 'Hans Jürg', 'Schmid', 'Salsa 1', [self::request(1)])]);

        self::assertSame(DecisionKind::Review, $this->decide(self::line(payer: 'Hans Peter Schmid und Al Weber', text: '10er Abo'), $book)->kind);
        self::assertCredits($this->decide(self::line(payer: 'Hans Jürg Schmid', text: '10er Abo'), $book), MatchBasis::Name, ['hans']);
        self::assertCredits($this->decide(self::line(payer: 'Schmid Hans', text: '10er Abo'), $book), MatchBasis::Name, ['hans']);
    }

    public function test_a_student_in_two_courses_may_pay_early_for_the_other_one(): void
    {
        $due = self::seat('due', 'Mia', 'Frei', 'Salsa 1', [self::request(1)], studentId: 'mia');
        $other = self::seat('other', 'Mia', 'Frei', 'Tango Tuesday', [], owes: false, studentId: 'mia');
        $line = self::line(payer: 'Mia Frei', text: '10er Abo');

        $other->lessonsLeft = 4;
        self::assertSame(DecisionKind::Review, $this->decide($line, new Book([$due, $other]))->kind);
        self::assertCredits($this->decide(self::line(payer: 'Mia Frei', text: 'Abo Salsa 1'), new Book([$due, $other])), MatchBasis::Name, ['due']);
        $other->lessonsLeft = 5;
        self::assertCredits($this->decide($line, new Book([$due, $other])), MatchBasis::Name, ['due']);
        // A pass was added for the other course a week later: it was nearly used up.
        $other->lastAddedOn = self::day('2026-03-20');
        self::assertSame(DecisionKind::Review, $this->decide($line, new Book([$due, $other]))->kind);
    }

    public function test_the_same_payment_twice_is_not_for_the_other_course(): void
    {
        $due = self::seat('due', 'Mia', 'Frei', 'Salsa 1', [self::request(1)], studentId: 'mia');
        $other = static fn (string $paid): Seat => self::seat('other', 'Mia', 'Frei', 'Tango Tuesday', [self::paid(2, $paid)], owes: false, studentId: 'mia');
        $line = self::line(payer: 'Mia Frei', text: '10er Abo', day: '2026-03-13');

        self::assertSame(DecisionKind::Review, $this->decide($line, new Book([$due, $other('2026-03-11')]))->kind);
        self::assertCredits($this->decide($line, new Book([$due, $other('2026-02-11')])), MatchBasis::Name, ['due']);
        self::assertCredits($this->decide(self::line(payer: 'Mia Frei', text: 'Abo Salsa 1', day: '2026-03-13'), new Book([$due, $other('2026-03-11')])), MatchBasis::Name, ['due']);
    }

    public function test_what_may_be_for_a_pass_is_never_ignored(): void
    {
        $book = new Book([self::seat('luca', 'Luca', 'Martin', 'Salsa 1', [self::request(1)]), self::seat('mia', 'Mia', 'Frei', 'Salsa 1', [], owes: false)]);

        self::assertSame(ReviewReason::AmountDiffers, $this->decide(self::line(36000, payer: 'Reto Bauer', text: 'Luca'), $book)->reason);
        self::assertSame(DecisionKind::Review, $this->decide(self::line(20000, payer: 'Ursula Frei', text: 'Abo'), $book)->kind);
        self::assertSame(DecisionKind::Other, $this->decide(self::line(20000, payer: 'Ursula Frei', text: 'Miete'), $book)->kind);
        self::assertSame(ReviewReason::AmountDiffers, $this->decide(self::line(9000, payer: 'Beat Frei', text: 'Sal sa 1'), $book)->reason);
        self::assertSame(DecisionKind::Other, $this->decide(self::line(9000, payer: 'Beat Lang', text: 'Salsa 1'), $book)->kind);
        self::assertSame(DecisionKind::Other, $this->decide(self::line(9000, payer: 'Beat Frei', text: 'Miete Salsa 1'), $book)->kind);
    }

    public function test_brothers_who_share_the_first_of_two_first_names(): void
    {
        $book = new Book([self::seat('peter', 'Hans Peter', 'Pass', 'Salsa 2', [self::request(1)]), self::seat('juerg', 'Hans Jürg', 'Pass', 'Hip-Hop Kids', [self::request(2)])]);
        $line = static fn (string $text): StatementLine => self::line(payer: 'Beat Pass', text: $text, references: [self::rf(1)]);

        self::assertSame(DecisionKind::Review, $this->decide($line('Hans Jürg'), $book)->kind);
        self::assertCredits($this->decide($line('Salsa 2, Hans Peter P.'), $book), MatchBasis::Reference, ['peter']);
        self::assertCredits($this->decide($line('Hans'), $book), MatchBasis::Reference, ['peter']);
    }

    public function test_the_money_for_a_brother_whose_pass_was_added_by_hand(): void
    {
        $jan = self::seat('jan', 'Jan', 'Martin', 'Hip-Hop Kids', [self::request(1)]);
        $noah = self::seat('noah', 'Noah', 'Martin', 'Hip-Hop Kids', [self::request(2, status: PassRequestStatus::Settled)], owes: false);

        self::assertSame(DecisionKind::Review, $this->decide(self::line(payer: 'Martin Reto und Jan', text: 'Tanzen'), new Book([$jan, $noah]))->kind);
        self::assertCredits($this->decide(self::line(payer: 'Martin Reto und Jan', text: 'Tanzen'), new Book([$jan])), MatchBasis::Name, ['jan']);
    }

    public function test_a_parent_of_two_who_owe_has_to_say_for_whom(): void
    {
        $theresa = self::seat('theresa', 'Theresa', 'Haas', 'Bollywood', [self::request(1)]);
        $marlene = new Seat('marlene', 'marlene', 'Marlene', 'Haas', 'Ballett', true, true, 11500, 'CHF', [self::request(2, 11500)]);
        $paid = ['ACCOUNT' => ['theresa' => ['Marija Haas'], 'marlene' => ['Marija Haas']]];
        $line = static fn (string $text): StatementLine => self::line(payer: 'Marija Haas', text: $text, iban: 'ACCOUNT');

        self::assertSame(DecisionKind::Review, $this->decide($line('Tanzabo'), new Book([$theresa, $marlene], $paid))->kind);
        self::assertSame(DecisionKind::Review, $this->decide($line('Tanzabo'), new Book([$theresa, $marlene], ['ACCOUNT' => ['theresa' => ['Marija Haas']]]))->kind);
        self::assertCredits($this->decide($line('Tanzabo Theresa'), new Book([$theresa, $marlene], $paid)), MatchBasis::Name, ['theresa']);
        self::assertCredits($this->decide($line('Tanzabo Bollywood'), new Book([$theresa, $marlene], $paid)), MatchBasis::Payer, ['theresa']);
        self::assertCredits($this->decide($line('Tanzabo'), new Book([$theresa], $paid)), MatchBasis::Payer, ['theresa']);
    }

    public function test_two_students_of_one_name_are_told_apart_by_the_course(): void
    {
        $tango = self::seat('tango', 'Silke', 'Bauer', 'Tango Argentino', [self::request(1)]);
        $salsa = self::seat('salsa', 'Silke', 'Bauer', 'Salsa Basis', [self::request(2)]);
        $line = static fn (string $text, ?string $iban = null): StatementLine => self::line(payer: 'Bauer, Silke', text: $text, iban: $iban);

        self::assertCredits($this->decide($line('Zehnerkarte Tango Argentino'), new Book([$tango, $salsa])), MatchBasis::Name, ['tango']);
        self::assertSame(DecisionKind::Review, $this->decide($line('Zehnerkarte'), new Book([$tango, $salsa]))->kind);
        self::assertSame(DecisionKind::Review, $this->decide($line('Zehnerkarte Tango Argentino', 'ACCOUNT'), new Book([$tango, $salsa], ['ACCOUNT' => ['salsa' => ['Silke Bauer']]]))->kind);
        // Another Silke Bauer, who left this very course.
        $left = self::seat('left', 'Silke', 'Bauer', 'Tango Argentino', [], live: false, owes: false);
        self::assertSame(DecisionKind::Review, $this->decide($line('Zehnerkarte Tango Argentino'), new Book([$tango, $left]))->kind);
    }

    #[DataProvider('bankTexts')]
    public function test_what_the_bank_writes_around_the_text_says_nothing(string $text): void
    {
        $book = new Book([self::seat('leonie', 'Leonie', 'Sutter', 'Ballett Aufbaukurs', [self::request(1)])]);

        self::assertCredits($this->decide(self::line(payer: 'Regula Hess', text: $text), $book), MatchBasis::Name, ['leonie']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bankTexts(): iterable
    {
        foreach ([
            'Regula Hess,Lindenweg 9, 3999 Musterlingen Gutschrift Zahlungsgrund: Zehnerkarte Leonie Sutter, Kosten: E-Banking CHF Inland, Transaktions-Nr. 260330920470D01181',
            'Regula Hess Lindenweg 9 9999 St. Muster Zehnerkarte Leonie Sutter',
            'Auftraggeber: Regula Hess Zahlungsreferenz: TANZKARTE LEONIE SUTTER BIC Auftraggeber: MUSTATWWXXX',
            'Tanzabo für Leonie Sutter End-to-End-Ref.: NOTPROVIDED Kundenreferenz: 260331158688E34208',
            'Leonie Sutter, Ballett Aufbauk urs, näch ste 10 Stunden',
        ] as $text) {
            yield $text => [$text];
        }
    }

    public function test_the_short_first_name_is_the_sister(): void
    {
        $book = new Book([self::seat('long', 'Anna-Lena', 'Martin', 'Tango Tuesday', [self::request(1)]), self::seat('short', 'Anna', 'Martin', 'Zouk Monday', [self::request(2)])]);
        $line = static fn (string $text): StatementLine => self::line(payer: 'Anna-Lena Martin', text: $text, references: [self::rf(1)]);

        self::assertSame(DecisionKind::Review, $this->decide($line('Anna'), $book)->kind);
        self::assertSame(DecisionKind::Review, $this->decide(self::line(payer: 'Anna Martin', text: 'Abo Anna-Lena', references: [self::rf(2)]), $book)->kind);
        self::assertCredits($this->decide($line('Tango Tuesday, Anna-Lena M.'), $book), MatchBasis::Reference, ['long']);
        self::assertCredits($this->decide($line(''), $book), MatchBasis::Reference, ['long']);
    }

    public function test_a_first_name_two_students_have_may_be_the_other_one(): void
    {
        $martin = self::seat('martin', 'Emma', 'Martin', 'Zouk Monday', [self::request(1)]);
        $ball = self::seat('ball', 'Emma', 'Ball', 'Tango Tuesday', [self::request(2)]);
        // The mother of Emma Ball may be called Martin.
        $line = self::line(payer: 'Ursula Martin', text: 'Abo Emma', iban: 'ACCOUNT');

        self::assertSame(DecisionKind::Review, $this->decide($line, new Book([$martin, $ball]))->kind);
        self::assertCredits($this->decide($line, new Book([$martin])), MatchBasis::Name, ['martin']);
        self::assertCredits($this->decide($line, new Book([$martin, $ball], ['ACCOUNT' => ['martin' => ['Ursula Martin']]])), MatchBasis::Name, ['martin']);
    }

    #[DataProvider('brokenNames')]
    public function test_a_name_the_bank_broke_is_still_another_student(string $text, DecisionKind $kind): void
    {
        $book = new Book([
            self::seat('clemens', 'Clemens', 'Bauer', 'Bollywood', [self::request(1)]),
            self::seat('lukas', 'Lukas', 'Bauer', 'Bollywood', [self::request(2)]),
            self::seat('zoe', 'Zoé', 'Müller', 'Zouk Monday', []),
        ]);

        self::assertSame($kind, $this->decide(self::line(payer: 'Leopold Bauer', text: $text, references: [self::rf(1)]), $book)->kind);
    }

    /**
     * @return iterable<string, array{string, DecisionKind}>
     */
    public static function brokenNames(): iterable
    {
        foreach (['für Lukas', 'für Luka s', 'FÜR LUKA S IBAN', 'für Lu ka s', "für Luk\nas", 'fürLukas', 'Bollywood, L ukas B.', 'BollywoodLukas B.', 'für Zo é Müller', 'für Zoé Mü ller', 'ZoéMüller'] as $text) {
            yield $text => [$text, DecisionKind::Review];
        }
        foreach (['für Clemens', 'für Cle mens', 'Bolly wood, Clem ens B.', 'BollywoodClemens B.', 'Danke, Leo', 'Gruss Leopold Ba uer', ''] as $text) {
            yield 'fits: '.$text => [$text, DecisionKind::Credit];
        }
    }

    public function test_a_student_with_one_name_twice(): void
    {
        $book = new Book([self::seat('martin', 'Martin', 'Martin', 'Salsa 1', [self::request(1)])]);

        self::assertNotSame(DecisionKind::Credit, $this->decide(self::line(payer: 'Martin Kuhn und Rosa Lang', text: 'Tanz'), $book)->kind);
        self::assertNotSame(DecisionKind::Credit, $this->decide(self::line(payer: 'Martin Kuhn', text: 'Tanz'), $book)->kind);
        self::assertCredits($this->decide(self::line(payer: 'Martin Martin', text: 'Tanz'), $book), MatchBasis::Name, ['martin']);
    }

    #[DataProvider('confirmedReferences')]
    public function test_a_reference_is_not_contradicted_by(StatementLine $line, string $seat): void
    {
        self::assertCredits($this->decide($line), MatchBasis::Reference, [$seat]);
    }

    /**
     * @return iterable<string, array{StatementLine, string}>
     */
    public static function confirmedReferences(): iterable
    {
        yield 'the message of the code, paid by the sibling' => [self::line(text: 'Salsa Beginners, Lea K. '.self::rf(3).' ABSENDER: NOAH KELLER', payer: 'NOAH KELLER'), 'lea'];
        yield 'both names' => [self::line(text: 'Lea (Schwester von Noah) '.self::rf(3), payer: 'Beat Keller'), 'lea'];
        yield 'the first name of a student from another family' => [self::line(text: 'Grüsse Marco '.self::rf(3), payer: 'Oma Bianchi'), 'lea'];
    }

    public function test_a_course_that_is_called_like_a_student_contradicts_nothing(): void
    {
        $book = new Book([
            self::seat('lea', 'Lea', 'Keller', 'Bachata mit Carmen', [self::request(3)]),
            self::seat('carmen', 'Carmen', 'Keller', 'Salsa Beginners', [self::request(4)]),
            self::seat('hans', 'Hans Peter', 'Frei', 'Salsa Beginners', [self::request(6)]),
            self::seat('peter', 'Peter', 'Frei', 'Salsa Beginners', [self::request(7)]),
        ]);

        self::assertCredits($this->decide(self::line(text: 'Bachata mit Carmen '.self::rf(3)), $book), MatchBasis::Reference, ['lea']);
        self::assertCredits($this->decide(self::line(text: 'Salsa Beginners, Hans Peter F. '.self::rf(6)), $book), MatchBasis::Reference, ['hans']);
    }

    /**
     * One wrong, missing or swapped digit is no reference, but with the name and the amount of the same
     * open request it is clear.
     */
    #[DataProvider('mistypedReferences')]
    public function test_a_mistyped_reference_with_the_name_and_the_amount(string $typed): void
    {
        self::assertCredits($this->decide(self::line(text: $typed.' Tango Tuesday, Marco R.', payer: 'Oma Bianchi')), MatchBasis::Name, ['marco']);
        self::assertCredits($this->decide(self::line(text: $typed, payer: 'Carla Rossi')), MatchBasis::Name, ['marco']);

        $questions = [
            'nobody named' => self::line(text: $typed, payer: 'Oma Bianchi'),
            'another amount' => self::line(amount: 17000, text: $typed.' Marco', payer: 'Carla Rossi'),
            'another student' => self::line(text: $typed.' Anna Müller', payer: 'Carla Rossi'),
        ];
        foreach ($questions as $why => $line) {
            self::assertSame(ReviewReason::UnknownReference, $this->decide($line)->reason, $why);
        }
        $paid = new Book([self::seat('marco', 'Marco', 'Rossi', 'Tango Tuesday', [self::paid(2, '2026-02-01')])]);
        self::assertSame(ReviewReason::UnknownReference, $this->decide(self::line(text: $typed, payer: 'Carla Rossi'), $paid)->reason);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mistypedReferences(): iterable
    {
        $rf = self::rf(2);
        yield 'wrong digit' => [substr_replace($rf, '4', 8, 1)];
        yield 'missing digit' => [substr_replace($rf, '', 7, 1)];
        yield 'additional digit' => [substr_replace($rf, '9', 17, 0)];
        yield 'swapped digits' => [substr_replace($rf, '53', 7, 2)];
        yield 'in groups' => [implode(' ', str_split(substr_replace($rf, '4', 8, 1), 4))];
        yield 'QR reference' => [substr_replace(References::qrReference(self::number(2)), '4', 16, 1)];
    }

    public function test_a_broken_reference_is_never_ignored(): void
    {
        self::assertSame(ReviewReason::UnknownReference, $this->decide(self::line(amount: 9000, text: 'RF11 TH73 5123 9999 02'))->reason);
    }

    #[DataProvider('familyTransfers')]
    public function test_one_transfer_for_several_students(StatementLine $line): void
    {
        self::assertCredits($this->decide($line), MatchBasis::Name, ['lea', 'noah']);
    }

    /**
     * @return iterable<string, array{StatementLine}>
     */
    public static function familyTransfers(): iterable
    {
        yield 'one reference and the other name' => [self::line(amount: 36000, text: self::rf(3).' + Noah', payer: 'Beat Keller')];
        yield 'one reference, name of the sibling, somebody else pays' => [self::line(amount: 36000, text: self::rf(3).' + Noah', payer: 'Oma Bianchi')];
        yield 'both names' => [self::line(amount: 36000, text: '10er Abo Lea und Noah Keller', payer: 'Oma Bianchi')];
        yield 'both first names, the family name pays' => [self::line(amount: 36000, text: 'Abo Lea + Noah', payer: 'KELLER BEAT')];
    }

    public function test_one_transfer_for_two_courses_with_their_own_prices(): void
    {
        $seat = static fn (string $student, string $course, int $price, int $n, string $askedOn): Seat => new Seat(
            $student.$price, $student, $student, 'Keller', $course, true, true, $price, 'CHF', [new RequestFacts('r'.$n, self::number($n), 10, $price, 'CHF', self::day($askedOn), PassRequestStatus::Open)],
        );
        $lea = $seat('Lea', 'Hip-Hop Kids', 14000, 1, '2026-03-02');
        $noah = $seat('Noah', 'Ballett Mini', 12000, 2, '2026-03-14');
        $line = static fn (int $amount): StatementLine => self::line(amount: $amount, text: 'Hip-Hop Kids, Lea K. + Noah '.self::rf(1), payer: 'Sabine Berger');

        self::assertCredits($this->decide($line(26000), new Book([$lea, $noah])), MatchBasis::Name, ['Lea14000', 'Noah12000']);
        // Noah has two passes to pay: the amount tells which.
        $other = $seat('Noah', 'Salsa 1', 16000, 3, '2026-03-02');
        self::assertCredits($this->decide($line(26000), new Book([$lea, $noah, $other])), MatchBasis::Name, ['Lea14000', 'Noah12000']);
        self::assertSame(DecisionKind::Review, $this->decide($line(26000), new Book([$lea, $noah, $seat('Noah', 'Salsa 2', 12000, 4, '2026-03-02')]))->kind);
        self::assertSame(DecisionKind::Review, $this->decide($line(25000), new Book([$lea, $noah, $other]))->kind);
    }

    /**
     * What the bank calls a payment is no word of the payer, also where it stands in the same field.
     */
    #[DataProvider('wordsOfBanks')]
    public function test_the_words_of_the_bank_are_no_evidence_against_a_pass(string $words): void
    {
        self::assertCredits($this->decide(self::line(payer: 'Beat Keller', text: $words.' Abo Lea')), MatchBasis::Name, ['lea']);
        self::assertCredits($this->decide(self::line(payer: 'Anna Müller', text: $words)), MatchBasis::Name, ['anna']);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function wordsOfBanks(): iterable
    {
        foreach ([
            'GUTSCHR. UEBERWEISUNG', 'Überweisungsgutschr.', 'DAUERAUFTRAGSGUTSCHR', 'SEPA-Gutschrift', 'ECHTZEIT-GUTSCHRIFT', 'Echtzeitüberweisung', 'Instant', 'Zahlungseingang', 'Eingang',
            'Gutschrift QR-Rechnung', 'Bonifico', 'Accredito', 'Virement reçu', 'Versement', 'Giroeingang', 'E-Banking Auftrag', 'TWINT Gutschrift', 'Vergütungseingang', 'Crédit', 'Credit transfer', 'Kontoübertrag',
        ] as $words) {
            yield $words => [$words];
        }
    }

    #[DataProvider('unclearFamilyTransfers')]
    public function test_a_transfer_for_several_students_that_is_not_clear(StatementLine $line): void
    {
        self::assertNotSame(DecisionKind::Credit, $this->decide($line)->kind);
    }

    /**
     * @return iterable<string, array{StatementLine}>
     */
    public static function unclearFamilyTransfers(): iterable
    {
        yield 'another sum' => [self::line(amount: 35000, text: 'Abo Lea und Noah Keller')];
        yield 'a third name' => [self::line(amount: 36000, text: 'Abo Lea, Noah und Mia Keller')];
        yield 'something else' => [self::line(amount: 36000, text: 'Tanzlager Lea und Noah Keller')];
        yield 'one of them owes nothing' => [self::line(amount: 36000, text: self::rf(1).' und Sofia Weber', payer: 'Beat Weber')];
        yield 'long before it was asked for' => [self::line(amount: 36000, text: 'Abo Lea und Noah Keller', day: '2026-02-01')];
        yield 'somebody of another family' => [self::line(amount: 36000, text: self::rf(1).' + Noah', payer: 'Peter Müller')];
    }

    public function test_two_passes_for_one_of_two_students_with_a_first_name_are_no_family_transfer(): void
    {
        $book = new Book([
            self::seat('frei', 'Lea', 'Frei', 'Salsa Beginners', [self::request(3)]),
            self::seat('schmid', 'Lea', 'Schmid', 'Salsa Beginners', [self::request(4)]),
        ]);

        self::assertSame(ReviewReason::AmountDiffers, $this->decide(self::line(amount: 36000, text: self::rf(3).' Salsa Beginners, Lea F.', payer: 'Ursula Schmid'), $book)->reason);
    }

    public function test_reference_in_the_structured_field(): void
    {
        self::assertCredits($this->decide(self::line(text: '', references: [References::qrReference(self::number(1))])), MatchBasis::Reference, ['anna']);
    }

    public function test_a_transfer_with_two_references_credits_both_siblings(): void
    {
        self::assertCredits(
            $this->decide(self::line(amount: 36000, text: self::rf(3).' '.self::rf(4))),
            MatchBasis::Reference,
            ['lea', 'noah'],
        );
    }

    public function test_a_replaced_request_can_still_be_paid(): void
    {
        $anna = self::anna([
            self::request(1, amount: 16000, status: PassRequestStatus::Replaced),
            self::request(11),
        ]);

        self::assertCredits($this->decide(self::line(amount: 16000, text: self::rf(1)), new Book([$anna])), MatchBasis::Reference, ['anna']);
    }

    public function test_a_saved_code_pays_the_next_open_request(): void
    {
        $anna = self::anna([self::paid(1, '2026-01-05'), self::request(11)]);
        $decision = $this->decide(self::line(text: self::rf(1)), new Book([$anna]));

        self::assertCredits($decision, MatchBasis::Reference, ['anna']);
        self::assertSame(self::number(11), $decision->credits[0][1]?->number);
    }

    public function test_a_saved_code_used_weeks_later_pays_in_advance(): void
    {
        $decision = $this->decide(self::line(text: self::rf(1)), new Book([self::anna([self::paid(1, '2026-02-01')], owes: false)]));

        self::assertCredits($decision, MatchBasis::Reference, ['anna']);
        self::assertNull($decision->credits[0][1]);
    }

    /**
     * @param \Closure(): Book $book
     */
    #[DataProvider('referenceQuestions')]
    public function test_a_reference_alone_is_not_enough(ReviewReason $reason, StatementLine $line, \Closure $book): void
    {
        $decision = $this->decide($line, $book());

        self::assertSame(DecisionKind::Review, $decision->kind);
        self::assertSame($reason, $decision->reason);
    }

    /**
     * @return iterable<string, array{ReviewReason, StatementLine, \Closure(): Book}>
     */
    public static function referenceQuestions(): iterable
    {
        $rf = self::rf(1);
        yield 'too little' => [ReviewReason::AmountDiffers, self::line(amount: 17900, text: $rf), self::book(...)];
        yield 'two passes at once' => [ReviewReason::AmountDiffers, self::line(amount: 36000, text: $rf), self::book(...)];
        yield 'other currency' => [ReviewReason::AmountDiffers, self::line(currency: 'EUR', text: $rf), self::book(...)];
        yield 'unknown number' => [ReviewReason::UnknownReference, self::line(text: self::rf(99)), self::book(...)];
        yield 'one of two unknown' => [ReviewReason::UnknownReference, self::line(amount: 36000, text: $rf.' '.self::rf(99)), self::book(...)];
        yield 'left the course' => [ReviewReason::NotActive, self::line(text: self::rf(5)), self::book(...)];
        yield 'siblings, sum differs' => [ReviewReason::AmountDiffers, self::line(amount: 18000, text: self::rf(3).' '.self::rf(4)), self::book(...)];
        yield 'pass added by hand' => [
            ReviewReason::PassAddedByHand, self::line(text: $rf),
            static fn (): Book => new Book([self::anna([self::request(1, addedByHand: true)])]),
        ];
        yield 'settled in cash' => [
            ReviewReason::PassAddedByHand, self::line(text: $rf),
            static fn (): Book => new Book([self::anna([self::request(1, status: PassRequestStatus::Settled)])]),
        ];
        yield 'paid again a week later' => [
            ReviewReason::PaidTwice, self::line(text: $rf),
            static fn (): Book => new Book([self::anna([self::paid(1, '2026-03-03')], owes: false)]),
        ];
        yield 'paid twice on one day in one file' => [
            ReviewReason::PaidTwice, self::line(text: $rf),
            static fn (): Book => new Book([self::anna([self::paid(1, self::DAY, isAccountedFor: true)], owes: false)]),
        ];
        yield 'both codes around a price change' => [
            ReviewReason::PaidTwice, self::line(amount: 16000, text: $rf),
            static fn (): Book => new Book([self::anna([self::request(1, amount: 16000, status: PassRequestStatus::Replaced), self::paid(11, '2026-03-08')], owes: false)]),
        ];
        yield 'booked before the open request was asked' => [
            ReviewReason::PaidTwice, self::line(text: $rf, day: '2026-03-01'),
            static fn (): Book => new Book([self::anna([self::paid(1, '2026-02-27'), self::request(11)])]),
        ];
    }

    public function test_the_same_transaction_from_another_file_is_already_imported(): void
    {
        $book = new Book([self::anna([self::paid(1, self::DAY)], owes: false)]);

        self::assertSame(DecisionKind::AlreadyImported, $this->decide(self::line(text: self::rf(1)), $book)->kind);
    }

    public function test_a_returned_payment_is_shown_and_never_credited(): void
    {
        $decision = $this->decide(self::line(amount: -18000, text: self::rf(1), isReversal: true));
        self::assertSame(ReviewReason::Returned, $decision->reason);

        self::assertSame(DecisionKind::Other, $this->decide(self::line(text: self::rf(1), isReversal: true))->kind);
    }

    public function test_a_return_that_the_bank_only_describes(): void
    {
        // Money out with our reference is about a pass, whatever the bank calls it.
        self::assertSame(ReviewReason::Returned, $this->decide(self::line(amount: -18000, text: self::rf(1)))->reason);
        $decision = $this->decide(self::line(amount: -18000, payer: 'Anna Müller', text: 'Rückbuchung Abo'));
        self::assertSame(ReviewReason::Returned, $decision->reason);
        self::assertSame('anna', $decision->suggestion?->id);

        self::assertSame(DecisionKind::Other, $this->decide(self::line(amount: -18000, payer: 'Anna Müller', text: 'Rückerstattung Workshop'))->kind);
        self::assertSame(DecisionKind::Other, $this->decide(self::line(amount: -5000, payer: 'Anna Müller', text: 'Retoure'))->kind);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('certainNames')]
    public function test_names_that_are_certain(StatementLine $line, array $expected): void
    {
        self::assertCredits($this->decide($line), MatchBasis::Name, $expected);
    }

    /**
     * @return iterable<string, array{StatementLine, list<string>}>
     */
    public static function certainNames(): iterable
    {
        yield 'student pays, text says pass' => [self::line(payer: 'Anna Müller', text: '10er Abo'), ['anna']];
        yield 'bank writes ue, last name first' => [self::line(payer: 'MUELLER ANNA', text: 'SALSA'), ['anna']];
        yield 'joint account' => [self::line(payer: 'Müller Peter und Anna', text: 'Abo Salsa'), ['anna']];
        yield 'no text at all' => [self::line(payer: 'Anna Müller', text: 'NOTPROVIDED'), ['anna']];
        yield 'name in the text' => [self::line(payer: 'Peter Schmid', text: 'Tanzkurs Anna Müller'), ['anna']];
        yield 'parent with the family name' => [self::line(payer: 'Beat Keller', text: 'Abo Lea'), ['lea']];
        yield 'the bank repeats payer and address' => [self::line(payer: 'ANNA MÜLLER', text: '10er Abo GUTSCHRIFT CH5604835012345678009 ABSENDER: ANNA MÜLLER Rue du Lac 3 8000 Zürich'), ['anna']];
        yield 'payer with an address' => [self::line(payer: 'Anna Müller, Lindenweg 4, 8000 Zürich', text: '10er Abo'), ['anna']];
        yield 'couple with one name each' => [self::line(payer: 'Peter Schmid und Anna Müller', text: '10er Abo'), ['anna']];
        yield 'greeting of the payer' => [self::line(payer: 'Beat Keller', text: '10er Karte Lea, liebe Grüsse Beat'), ['lea']];
        yield 'one pass, counted' => [self::line(payer: 'Anna Müller', text: '1x 10er-Abo, 10 Lektionen'), ['anna']];
        yield 'other child' => [self::line(payer: 'Beat Keller', text: 'für Noah, 10er Karte'), ['noah']];
    }

    #[DataProvider('uncertainNames')]
    public function test_names_that_are_not_certain(StatementLine $line, ?string $suggestion): void
    {
        $decision = $this->decide($line);

        self::assertSame(DecisionKind::Review, $decision->kind);
        self::assertSame($suggestion, $decision->suggestion?->id);
    }

    /**
     * @return iterable<string, array{StatementLine, string|null}>
     */
    public static function uncertainNames(): iterable
    {
        yield 'a workshop at the same price' => [self::line(payer: 'Anna Müller', text: 'Workshop Mai'), 'anna'];
        yield 'an unknown name in the text' => [self::line(payer: 'Anna Müller', text: 'Abo für Mia'), 'anna'];
        yield 'another student in the text' => [self::line(payer: 'Anna Müller', text: 'Abo Marco'), 'anna'];
        yield 'another course in the text' => [self::line(payer: 'Anna Müller', text: 'Tango Abo'), 'anna'];
        yield 'parent of two, no first name' => [self::line(payer: 'Beat Keller', text: 'Tanzkurs'), null];
        yield 'one sibling pays, perhaps for the other' => [self::line(payer: 'Lea Keller', text: 'Abo'), 'lea'];
        yield 'two students in one transfer' => [self::line(payer: 'Beat Keller', text: 'Lea und Noah'), null];
        yield 'long before the code was shown' => [self::line(payer: 'Anna Müller', text: 'Abo Salsa', day: '2026-02-01'), 'anna'];
        yield 'before the code was shown, without a word' => [self::line(payer: 'Anna Müller', day: '2026-03-01'), 'anna'];
        yield 'a joint account without a word' => [self::line(payer: 'Anna Müller und Peter Schmid', text: 'Danke'), 'anna'];
        yield 'has lessons left' => [self::line(payer: 'Sofia Weber', text: 'Abo Tango'), 'sofia'];
        yield 'fewer lessons at the same price' => [self::line(payer: 'Anna Müller', text: '3 Lektionen'), 'anna'];
        yield 'another kind of pass' => [self::line(payer: 'Anna Müller', text: '5er Abo'), 'anna'];
        yield 'two passes' => [self::line(payer: 'Anna Müller', text: '2 x Abo'), 'anna'];
        yield 'an unknown name of two letters' => [self::line(payer: 'Anna Müller', text: 'Abo Jo'), 'anna'];
        yield 'an unknown name beside the name of the student' => [self::line(payer: 'Peter Müller', text: 'Abo für Mia, Gruss Anna Müller'), 'anna'];
        yield 'another Anna, from the same family name' => [self::line(payer: 'Anna und Peter Müller', text: 'Abo Peter'), 'anna'];
        yield 'first and family name of two people' => [self::line(payer: 'Oma Bianchi', text: 'Abo Anna Rossi, Peter Müller'), 'anna'];
        yield 'asked for, and then left the course' => [self::line(payer: 'Beat Huber', text: 'Tanz'), 'jan'];
        yield 'nobody we know pays what is owed' => [self::line(payer: 'Chris Baumann', text: 'Tanzen'), null];
    }

    public function test_a_payer_with_the_words_of_a_name_is_not_that_student(): void
    {
        $decision = $this->decide(self::line(payer: 'Anna Rossi und Marco Müller', text: 'Abo'));

        self::assertSame(DecisionKind::Review, $decision->kind);
        self::assertNull($decision->suggestion);
    }

    public function test_umlauts_make_another_name(): void
    {
        $book = new Book([
            self::seat('baur', 'Lea', 'Baur', 'Salsa Beginners', [self::request(3)]),
            self::seat('kuhn', 'Noah', 'Kühn', 'Tango Tuesday', [self::request(4)]),
        ]);

        self::assertNotSame(DecisionKind::Credit, $this->decide(self::line(payer: 'Lea Bauer', text: 'Abo'), $book)->kind);
        self::assertCredits($this->decide(self::line(payer: 'NOAH KUEHN', text: 'Abo'), $book), MatchBasis::Name, ['kuhn']);
        self::assertCredits($this->decide(self::line(payer: 'NOAH KUHN', text: 'Abo'), $book), MatchBasis::Name, ['kuhn']);
    }

    public function test_a_name_that_is_a_word_of_every_day(): void
    {
        $book = new Book([
            self::seat('juli', 'Juli', 'Keller', 'Salsa Beginners', [self::request(3)]),
            self::seat('zoe', 'Zoé', 'Pass', 'Tango Tuesday', [self::request(4)]),
        ]);

        self::assertSame(DecisionKind::Review, $this->decide(self::line(payer: 'Beat Keller', text: 'Abo Juli'), $book)->kind);
        self::assertCredits($this->decide(self::line(payer: 'Juli Keller', text: 'Abo Juli'), $book), MatchBasis::Name, ['juli']);
        self::assertCredits($this->decide(self::line(payer: 'Beat Pass', text: '10er Abo Zoé Pass'), $book), MatchBasis::Name, ['zoe']);
    }

    #[DataProvider('courseTexts')]
    public function test_the_student_pays_and_writes_the_course(string $payer, string $text): void
    {
        $book = new Book([
            self::seat('rahel', 'Rahel', 'Steiner', 'Contemporary & Improvisation', [self::request(3)]),
            self::seat('marco', 'Marco', 'Rossi', 'Bachata Sensual', [self::request(4)]),
        ]);

        self::assertCredits($this->decide(self::line(payer: $payer, text: $text), $book), MatchBasis::Name, ['rahel']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function courseTexts(): iterable
    {
        yield 'course with an ampersand' => ['Rahel Steiner', '10er Abo Contemporary & Improvisation'];
        yield 'a part of its name' => ['Rahel Steiner', '10er Abo Contemporary'];
        yield 'joint account' => ['Severin Steiner u. Rahel Steiner', '10er Abo'];
    }

    public function test_courses_that_differ_in_a_number(): void
    {
        $book = new Book([
            self::seat('one', 'Anna', 'Müller', 'Salsa 1', [self::request(1)], studentId: 'anna'),
            self::seat('two', 'Anna', 'Müller', 'Salsa 2', [self::request(12)], studentId: 'anna'),
        ]);

        self::assertCredits($this->decide(self::line(payer: 'Anna Müller', text: 'Abo Salsa 2'), $book), MatchBasis::Name, ['two']);
        self::assertSame(ReviewReason::Ambiguous, $this->decide(self::line(payer: 'Anna Müller', text: 'Abo Salsa'), $book)->reason);
    }

    public function test_a_payer_with_a_second_pass_due_must_say_which(): void
    {
        $left = self::seat('left', 'Anna', 'Müller', 'Tango Tuesday', [self::request(12)], live: false, studentId: 'anna');
        $sister = self::seat('eva', 'Eva', 'Müller', 'Salsa Beginners', [self::request(13)]);
        foreach ([$left, $sister] as $other) {
            $book = new Book([self::anna([self::request(1)]), $other]);
            self::assertSame(ReviewReason::NoReference, $this->decide(self::line(payer: 'Anna Müller', text: 'Abo'), $book)->reason, $other->id);
        }
    }

    public function test_the_name_of_somebody_who_left_is_a_question(): void
    {
        $left = self::seat('old', 'Anna', 'Müller', 'Tango Tuesday', [], live: false, studentId: 'another');

        self::assertSame(DecisionKind::Review, $this->decide(self::line(payer: 'Anna Müller', text: 'Abo'), new Book([self::anna([self::request(1)]), $left]))->kind);
    }

    public function test_a_used_up_pass_is_paid_before_the_code_was_shown(): void
    {
        $seat = static fn (?string $usedUpOn, string $lastAddedOn = '2026-01-05'): Book => new Book([
            new Seat('anna', 'anna', 'Anna', 'Müller', 'Salsa Beginners', true, true, 18000, 'CHF', [], 10, 0, null === $usedUpOn ? null : self::day($usedUpOn), self::day($lastAddedOn)),
        ]);
        $line = self::line(payer: 'Anna Müller', text: '10er Abo');

        self::assertCredits($this->decide($line, $seat('2026-03-09')), MatchBasis::Name, ['anna']);
        self::assertSame(DecisionKind::Review, $this->decide($line, $seat(null))->kind);
        // Some pay before the last lesson.
        self::assertCredits($this->decide($line, $seat('2026-03-20')), MatchBasis::Name, ['anna']);
        self::assertSame(DecisionKind::Review, $this->decide($line, $seat('2026-04-20'))->kind, 'weeks early');
        self::assertSame(DecisionKind::Review, $this->decide($line, $seat('2026-03-20', '2026-02-25'))->kind, 'the last pass was added on trust');
        self::assertSame(DecisionKind::Review, $this->decide(self::line(payer: 'Anna Müller'), $seat('2026-03-20'))->kind, 'without a word');
    }

    public function test_a_transfer_for_a_pass_that_was_settled_by_hand_does_not_pay_the_next_one(): void
    {
        // Two lessons were owed, so the next code came right after the pass was added by hand.
        $next = new RequestFacts('r11', self::number(11), 10, 18000, 'CHF', self::day('2026-03-09'), PassRequestStatus::Open);
        $book = new Book([self::anna([self::request(1, status: PassRequestStatus::Settled), $next])]);

        self::assertSame(ReviewReason::PassAddedByHand, $this->decide(self::line(payer: 'Anna Müller', text: 'Abo'), $book)->reason);
        self::assertSame(ReviewReason::PassAddedByHand, $this->decide(self::line(text: self::rf(1)), $book)->reason);
        self::assertCredits($this->decide(self::line(text: self::rf(11)), $book), MatchBasis::Reference, ['anna']);
        self::assertCredits($this->decide(self::line(payer: 'Anna Müller', text: 'Abo', day: '2026-03-23'), $book), MatchBasis::Name, ['anna']);
        self::assertCredits($this->decide(self::line(text: self::rf(1), day: '2026-03-23'), $book), MatchBasis::Reference, ['anna']);
    }

    public function test_a_saved_code_does_not_pay_twice_for_a_pass_that_was_settled_by_hand(): void
    {
        $book = static fn (PassRequestStatus $status, bool $addedByHand): Book => new Book([
            self::anna([self::paid(1, '2026-01-05'), self::request(2, status: $status, addedByHand: $addedByHand), self::paid(3, '2026-05-04')], owes: false),
        ]);
        $line = self::line(text: self::rf(1));

        self::assertSame(ReviewReason::PassAddedByHand, $this->decide($line, $book(PassRequestStatus::Settled, false))->reason);
        self::assertSame(ReviewReason::PassAddedByHand, $this->decide($line, $book(PassRequestStatus::Replaced, true))->reason);
    }

    public function test_a_course_that_had_this_price_when_the_money_came_is_a_rival(): void
    {
        $salsa = [self::request(1, status: PassRequestStatus::Replaced), new RequestFacts('r2', self::number(2), 10, 16000, 'CHF', self::day('2026-03-20'), PassRequestStatus::Open)];
        $tango = self::seat('tango', 'Anna', 'Müller', 'Tango Tuesday', [self::request(3)], studentId: 'anna');

        self::assertSame(DecisionKind::Review, $this->decide(self::line(payer: 'Beat Müller', text: 'Tanzkurs Anna'), new Book([self::anna($salsa), $tango]))->kind);
        self::assertCredits($this->decide(self::line(payer: 'Beat Müller', text: 'Tango Anna'), new Book([self::anna($salsa), $tango])), MatchBasis::Name, ['tango']);
    }

    public function test_a_second_transfer_within_a_week_is_a_question(): void
    {
        $book = static fn (string $day): Book => new Book([self::anna([self::paid(1, $day), self::request(11)])]);

        foreach (['by name' => self::line(payer: 'Anna Müller', text: 'Abo'), 'by the old code' => self::line(text: self::rf(1))] as $how => $line) {
            self::assertSame(DecisionKind::Review, $this->decide($line, $book('2026-03-07'))->kind, $how);
            self::assertSame(DecisionKind::Credit, $this->decide($line, $book('2026-02-25'))->kind, $how);
        }
    }

    public function test_two_students_with_one_name_are_a_question(): void
    {
        $twin = self::seat('anna2', 'Anna', 'Müller', 'Tango Tuesday', [self::request(12)]);
        $decision = $this->decide(self::line(payer: 'Anna Müller', text: 'Abo'), new Book([self::anna([self::request(1)]), $twin]));

        self::assertSame(ReviewReason::Ambiguous, $decision->reason);
    }

    public function test_one_student_in_two_courses_needs_the_course(): void
    {
        $tango = self::seat('anna-tango', 'Anna', 'Müller', 'Tango Tuesday', [self::request(12)], studentId: 'anna');
        $book = new Book([self::anna([self::request(1)]), $tango]);

        self::assertSame(ReviewReason::Ambiguous, $this->decide(self::line(payer: 'Anna Müller', text: 'Abo'), $book)->reason);
        self::assertCredits($this->decide(self::line(payer: 'Anna Müller', text: 'Abo Tango'), $book), MatchBasis::Name, ['anna-tango']);
    }

    public function test_an_account_that_only_ever_paid_for_one_student(): void
    {
        $iban = 'CH5604835012345678009';
        $line = self::line(payer: 'P. Schmid', text: 'Abo', iban: $iban);

        $name = ['P. Schmid'];

        self::assertCredits($this->decide($line, self::book([$iban => ['anna' => $name]])), MatchBasis::Payer, ['anna']);
        // Paid for two children, or for a sibling: a question.
        self::assertSame(DecisionKind::Review, $this->decide($line, self::book([$iban => ['anna' => $name, 'marco' => $name]]))->kind);
        self::assertSame(DecisionKind::Review, $this->decide($line, self::book([$iban => ['lea' => $name]]))->kind);
    }

    public function test_the_account_of_a_payment_service_says_nothing(): void
    {
        $iban = 'CH5604835012345678009';
        $wise = self::book([$iban => ['anna' => ['Wise Payments']]]);
        self::assertSame(DecisionKind::Review, $this->decide(self::line(payer: 'Wise Payments', text: 'Abo', iban: $iban), $wise)->kind);

        $other = self::book([$iban => ['anna' => ['P. Schmid']]]);
        self::assertSame(DecisionKind::Review, $this->decide(self::line(payer: 'K. Lehmann', text: 'Abo', iban: $iban), $other)->kind);
    }

    public function test_nothing_is_matched_by_name_on_another_account_or_while_a_payment_waits(): void
    {
        $line = self::line(payer: 'Anna Müller', text: 'Abo');

        self::assertSame(DecisionKind::Review, $this->decide($line, new Book([self::anna([self::request(1)])], accountMatches: false))->kind);
        self::assertSame(DecisionKind::Review, $this->decide($line, new Book([self::anna([self::request(1)])], waiting: ['anna' => true]))->kind);
    }

    public function test_other_income_is_left_alone(): void
    {
        self::assertSame(DecisionKind::Other, $this->decide(self::line(amount: 25000, payer: 'Gemeinde Musterwil', text: 'Miete Saal'))->kind);
        self::assertSame(DecisionKind::Other, $this->decide(self::line(amount: 4200, payer: 'Anna Müller', text: 'Pizza'))->kind);
        self::assertSame(ReviewReason::AmountDiffers, $this->decide(self::line(amount: 9000, payer: 'Anna Müller', text: 'Abo Anna'))->reason);
        self::assertSame(DecisionKind::Other, $this->decide(self::line(amount: -18000, payer: 'Anna Müller', text: 'Abo'))->kind);
    }

    private function decide(StatementLine $line, ?Book $book = null): Decision
    {
        return (new PaymentMatcher())->decide($line, $book ?? self::book());
    }

    /**
     * @param list<string> $seats
     */
    private static function assertCredits(Decision $decision, MatchBasis $basis, array $seats): void
    {
        self::assertSame(DecisionKind::Credit, $decision->kind, $decision->reason->value ?? '');
        self::assertSame($basis, $decision->basis);
        self::assertSame($seats, array_map(static fn (array $credit): string => $credit[0]->id, $decision->credits));
    }

    /**
     * @param array<string, array<string, list<string>>> $payers
     */
    private static function book(array $payers = []): Book
    {
        return new Book([
            self::anna([self::request(1)]),
            self::seat('marco', 'Marco', 'Rossi', 'Tango Tuesday', [self::request(2)]),
            self::seat('lea', 'Lea', 'Keller', 'Salsa Beginners', [self::request(3)]),
            self::seat('noah', 'Noah', 'Keller', 'Salsa Beginners', [self::request(4)]),
            self::seat('sofia', 'Sofia', 'Weber', 'Tango Tuesday', [], owes: false),
            self::seat('jan', 'Jan', 'Huber', 'Salsa Beginners', [self::request(5)], live: false),
        ], $payers);
    }

    /**
     * @param list<RequestFacts> $requests
     */
    private static function anna(array $requests, bool $owes = true): Seat
    {
        return self::seat('anna', 'Anna', 'Müller', 'Salsa Beginners', $requests, owes: $owes);
    }

    /**
     * @param list<RequestFacts> $requests
     */
    private static function seat(string $id, string $first, string $last, string $course, array $requests, bool $live = true, bool $owes = true, ?string $studentId = null): Seat
    {
        return new Seat($id, $studentId ?? $id, $first, $last, $course, $live, $owes, 18000, 'CHF', $requests);
    }

    private static function request(int $n, int $amount = 18000, PassRequestStatus $status = PassRequestStatus::Open, bool $addedByHand = false): RequestFacts
    {
        return new RequestFacts('r'.$n, self::number($n), 10, $amount, 'CHF', self::day('2026-03-02'), $status, $addedByHand);
    }

    private static function paid(int $n, string $day, bool $isAccountedFor = false): RequestFacts
    {
        return new RequestFacts('r'.$n, self::number($n), 10, 18000, 'CHF', self::day('2025-12-20'), PassRequestStatus::Paid, paidOn: self::day($day), isAccountedFor: $isAccountedFor);
    }

    /**
     * @param list<string> $references
     */
    private static function line(
        int $amount = 18000,
        string $currency = 'CHF',
        ?string $payer = null,
        string $text = '',
        array $references = [],
        ?string $iban = null,
        string $day = self::DAY,
        bool $isReversal = false,
    ): StatementLine {
        return new StatementLine(self::day($day), $amount, $currency, $payer, $iban, $text, $references, null, $isReversal);
    }

    private static function day(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
    }

    private static function number(int $n): string
    {
        return str_pad((string) (735_000_000_000 + $n), 12, '0', \STR_PAD_LEFT);
    }

    private static function rf(int $n): string
    {
        return References::creditorReference(self::number($n));
    }
}
