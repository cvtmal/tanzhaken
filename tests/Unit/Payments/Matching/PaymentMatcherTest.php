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
        yield 'before it was asked for' => [self::line(amount: 36000, text: 'Abo Lea und Noah Keller', day: '2026-03-01')];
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
        yield 'before the code was shown' => [self::line(payer: 'Anna Müller', text: 'Abo Salsa', day: '2026-03-01'), 'anna'];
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
        $seat = static fn (?string $usedUpOn): Book => new Book([
            new Seat('anna', 'anna', 'Anna', 'Müller', 'Salsa Beginners', true, true, 18000, 'CHF', [], lessonsLeft: 0, usedUpOn: null === $usedUpOn ? null : self::day($usedUpOn)),
        ]);
        $line = self::line(payer: 'Anna Müller', text: '10er Abo');

        self::assertCredits($this->decide($line, $seat('2026-03-09')), MatchBasis::Name, ['anna']);
        self::assertSame(DecisionKind::Review, $this->decide($line, $seat('2026-03-11'))->kind);
        self::assertSame(DecisionKind::Review, $this->decide($line, $seat(null))->kind);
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
