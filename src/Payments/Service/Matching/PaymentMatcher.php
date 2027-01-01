<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Entity\MatchBasis;
use App\Payments\Entity\PassRequestStatus;
use App\Payments\Entity\ReviewReason;
use App\Payments\Service\Code\References;
use App\Payments\Service\Statement\ReturnText;
use App\Payments\Service\Statement\StatementLine;

/**
 * Decides what one incoming payment pays for. Pure: no database, no clock.
 *
 * A wrong credit is worse than a question, so every rule needs positive evidence for one student and
 * course, the exact amount, and no evidence for anybody else; everything else goes to the review list
 * when it could be for a pass, and is ignored when nothing points to one.
 *
 *  1. Our reference (check digits valid, known to this teacher) with the amount its code showed, unless
 *     the text names another student. An older code pays the pass that is asked for now, unless one was
 *     settled in cash just before.
 *  2. Our reference with one mistake, and the name and the amount of the same open request.
 *  3. Without a reference, only for a seat whose code was shown, or whose pass was used up, when the
 *     payment was made; and only when every word of the text is understood:
 *     a) the full name of one student, or a first name in the text with that family name as payer;
 *     b) an account that has paid for this seat before, under the same name.
 *     The student as payer says who paid, not for whom: then no relative may be due as well, and a joint
 *     account must say what the money is for.
 *     A payment up to three weeks early counts too, when it says what it is for and the last pass was not
 *     added in the three weeks before it.
 *     Not in the weeks after a shown code was settled in cash: the money may be for that pass.
 *  4. One transfer for several students whose passes add up to it exactly, all of them named.
 */
final class PaymentMatcher
{
    /** A paid code used again this many days later is taken for the next pass, not for a slip. */
    public const REUSE_AFTER_DAYS = 21;
    /** The same when the next pass was asked for: two transfers so close may be one sent twice. */
    private const SLIP_DAYS = 7;
    /** People pay so many days before the last lesson. */
    private const EARLY_DAYS = 21;
    /** The same in lessons, for somebody in two courses. */
    private const EARLY_LESSONS = 4;

    /** Many people pay through the one account of such a service. */
    private const COLLECTORS = ['twint', 'paypal', 'wise', 'stripe', 'sumup', 'klarna', 'postfinance', 'payrexx', 'adyen', 'acquiring', 'worldline', 'datatrans'];

    public function decide(StatementLine $line, Book $book): Decision
    {
        $numbers = self::numbers($line);
        if ($line->amount <= 0 || $line->isReversal) {
            return $this->moneyOut($line, $numbers, $book);
        }

        $known = array_values(array_filter(array_map($book->byNumber(...), $numbers)));
        if (\count($known) > 1) {
            return $this->several($line, $known, \count($numbers));
        }
        if (1 === \count($known) && 1 === \count($numbers)) {
            [$seat, $request] = $known[0];
            $decision = $this->reference($line, $seat, $request);
            if (DecisionKind::Credit === $decision->kind) {
                return $this->namesSomebodyElse($line, $seat, $book) ? Decision::review(ReviewReason::Ambiguous) : $decision;
            }

            return ReviewReason::AmountDiffers === $decision->reason ? $this->together($line, $known[0], $book) ?? $decision : $decision;
        }
        if ([] !== $numbers) {
            return Decision::review(ReviewReason::UnknownReference, $known[0][0] ?? null);
        }

        $decision = $this->almostReference($line, $book) ?? $this->together($line, null, $book) ?? $this->withoutReference($line, $book);

        return DecisionKind::Other === $decision->kind && References::looksLikeOne($line->text) ? Decision::review(ReviewReason::UnknownReference) : $decision;
    }

    /**
     * @return list<string>
     */
    public static function numbers(StatementLine $line): array
    {
        $numbers = References::find($line->text);
        foreach ($line->references as $reference) {
            $numbers = [...$numbers, ...References::find($reference)];
        }

        return array_values(array_unique($numbers));
    }

    /**
     * Money out with one of our references, or a return that names a student whose pass costs as much.
     * Returns of payments we know are found before (Returns).
     *
     * @param list<string> $numbers
     */
    private function moneyOut(StatementLine $line, array $numbers, Book $book): Decision
    {
        if ($line->amount >= 0) {
            return Decision::other();
        }
        foreach ($numbers as $number) {
            $found = $book->byNumber($number);
            if (null !== $found) {
                return Decision::review(ReviewReason::Returned, $found[0]);
            }
        }
        if ($line->isReversal || ReturnText::isNamedIn($line->text)) {
            $seats = array_values(array_filter($this->paidOutTo($line, $book), static fn (Seat $seat): bool => $seat->price <= -$line->amount));
            if ([] !== $seats) {
                return Decision::review(ReviewReason::Returned, 1 === \count($seats) ? $seats[0] : null);
            }
        }

        return Decision::other();
    }

    private static function isReturn(StatementLine $line): bool
    {
        return $line->isReversal || ReturnText::isKind($line->text);
    }

    /**
     * The seats whose pass this money out may give back: it names one of their codes or the student, whoever had paid.
     *
     * @return list<Seat>
     */
    public function refunded(StatementLine $line, Book $book): array
    {
        if ($line->amount >= 0) {
            return [];
        }
        $known = array_values(array_filter(array_map($book->byNumber(...), self::numbers($line))));

        if ([] !== $known) {
            return array_column($known, 0);
        }
        $payee = new Phrase($line->payerName);

        // "Aushilfe" to a student is a wage.
        return array_values(array_filter($this->paidOutTo($line, $book), static fn (Seat $seat): bool => self::isReturn($line) || \in_array('zuruck', Words::of($line->text), true)
            || !Words::speakOfSomethingElse(array_values(array_diff((new Phrase($line->text, $payee))->words, $payee->words, $seat->nameWords)))));
    }

    /**
     * @return list<Seat>
     */
    private function paidOutTo(StatementLine $line, Book $book): array
    {
        $payee = new Phrase($line->payerName);

        // The bank may take a fee with the money or on its own, and one order may pay back several.
        $isReturn = self::isReturn($line);

        return array_values(array_filter(
            array_column($this->named(new Phrase($line->text, $payee), $payee, $book), 0),
            static fn (Seat $seat): bool => $seat->currency === $line->currency && ($isReturn || $seat->price === -$line->amount),
        ));
    }

    private function reference(StatementLine $line, Seat $seat, RequestFacts $request): Decision
    {
        if (null !== $request->paidOn && $line->amount === $request->amount && $this->isSamePayment($line, $request)) {
            return Decision::alreadyImported();
        }
        if (!$seat->live) {
            return Decision::review(ReviewReason::NotActive, $seat);
        }
        if ($line->currency !== $request->currency) {
            return Decision::review(ReviewReason::AmountDiffers, $seat);
        }
        if ($request->isUnpaid() && $line->amount === $request->amount) {
            return $this->isPaidByAnother($line, $seat, $request)
                ? Decision::review(ReviewReason::PaidTwice, $seat)
                : $this->creditUnlessAddedByHand(MatchBasis::Reference, $seat, $request);
        }

        // An older code of this student: the next pass, if one is asked for at exactly this price.
        $open = $seat->open();
        if (null !== $open && $open !== $request && $line->amount === $open->amount && $line->currency === $open->currency) {
            $isLater = null === $request->paidOn || $line->bookedOn > $request->paidOn;
            if ($this->wasSettledAround($seat, $line->bookedOn)) {
                return Decision::review(ReviewReason::PassAddedByHand, $seat);
            }

            return $isLater && $line->bookedOn >= $open->askedOn && !$this->wasPaidAround($seat, $line->bookedOn, self::SLIP_DAYS)
                ? $this->creditUnlessAddedByHand(MatchBasis::Reference, $seat, $open)
                : Decision::review(ReviewReason::PaidTwice, $seat);
        }
        if ($line->amount !== $request->amount) {
            return Decision::review(ReviewReason::AmountDiffers, $seat);
        }
        if (null === $request->paidOn) {
            // Settled in cash or with a pass added by hand, and now the money comes as well.
            return Decision::review(ReviewReason::PassAddedByHand, $seat);
        }

        if ($this->wasSettledAround($seat, $line->bookedOn)) {
            return Decision::review(ReviewReason::PassAddedByHand, $seat);
        }

        // Paid before and nothing is asked for yet: the saved code used early for the next pass.
        $isNextPass = null === $open
            && $line->bookedOn > $request->paidOn && !$this->wasPaidAround($seat, $line->bookedOn)
            && $line->amount === $seat->price && $line->currency === $seat->currency
            && !$this->addedByHandSinceLastPayment($seat);

        return $isNextPass
            ? Decision::credit(MatchBasis::Reference, [[$seat, null]])
            : Decision::review(ReviewReason::PaidTwice, $seat);
    }

    /**
     * One transfer with several references: a parent who pays for two children.
     *
     * @param non-empty-list<array{Seat, RequestFacts}> $known
     */
    private function several(StatementLine $line, array $known, int $count): Decision
    {
        $sum = 0;
        $seats = [];
        $paidBefore = 0;
        foreach ($known as [$seat, $request]) {
            $sum += $request->amount;
            $seats[$seat->id] = true;
            if (null !== $request->paidOn && $this->isSamePayment($line, $request)) {
                ++$paidBefore;
            }
        }
        if ($paidBefore === \count($known) && $sum === $line->amount) {
            return Decision::alreadyImported();
        }
        foreach ($known as [$seat, $request]) {
            if (!$seat->live || !$request->isUnpaid() || $request->addedByHand || $line->currency !== $request->currency || $this->isPaidByAnother($line, $seat, $request)) {
                return Decision::review(ReviewReason::Ambiguous, $seat);
            }
        }

        return $sum === $line->amount && $count === \count($known) && \count($seats) === \count($known)
            ? Decision::credit(MatchBasis::Reference, $known)
            : Decision::review(ReviewReason::AmountDiffers, $known[0][0]);
    }

    /**
     * A reference with one mistake: with the name and the amount of the same open request it is that one.
     */
    private function almostReference(StatementLine $line, Book $book): ?Decision
    {
        $near = $book->nearlyNamed($line->text.' '.implode(' ', $line->references));
        if ([] === $near) {
            return null;
        }
        [$seat, $request] = $near[0];
        $payer = new Phrase($line->payerName);
        $text = new Phrase($line->text, $payer);
        $hasName = $text->has(\array_slice($seat->firstNames, 0, 1)) || $payer->has($seat->lastName);
        if (1 !== \count($near) || !$seat->live || $request !== $seat->open() || $line->amount !== $request->amount || $line->currency !== $request->currency
            || !$hasName || !$book->accountMatches || $this->namesSomebodyElse($line, $seat, $book)) {
            return Decision::review(ReviewReason::UnknownReference, 1 === \count($near) ? $seat : null);
        }

        return $this->creditUnlessAddedByHand(MatchBasis::Name, $seat, $request);
    }

    /**
     * One transfer for several students: every one is named, has one pass due, and these add up to it.
     *
     * @param array{Seat, RequestFacts}|null $known the pass whose reference the line has
     */
    private function together(StatementLine $line, ?array $known, Book $book): ?Decision
    {
        $payer = new Phrase($line->payerName);
        $text = new Phrase($line->text, $payer);
        $byStudent = null === $known ? [] : [$known[0]->studentId => [$known]];
        foreach ($book->mentioned($text) as $seat) {
            if ((!$seat->live && null === $seat->open()) || $seat->studentId === ($known[0]->studentId ?? null) || !$text->has($seat->firstNames)) {
                continue;
            }
            $isFamily = $text->has($seat->lastName) || $payer->has($seat->lastName) || (null !== $known && $known[0]->sharesFamilyName($seat));
            if (!$isFamily) {
                continue;
            }
            if ($this->isCommonName($seat, $payer, $book) && !$text->hasInRow([...$seat->firstNames, ...$seat->lastName])) {
                return null;
            }
            $byStudent[$seat->studentId] ??= [];
            if ($seat->isDue() || null !== $seat->open()) {
                $byStudent[$seat->studentId][] = [$seat, $seat->open()];
            }
            $byStudent[$seat->studentId] = [...$byStudent[$seat->studentId], ...array_map(static fn (RequestFacts $request): array => [$seat, $request], $this->formerPrices($seat, $line))];
        }
        // The reference of one and "for Laura": both, or a wrong code? "+ Laura" is clear.
        if (null !== $known && !$text->has(\array_slice($known[0]->firstNames, 0, 1)) && !(new Phrase(str_ireplace($line->payerName ?? '', ' ', $line->text)))->isJoint) {
            return null;
        }
        if (\count($byStudent) < 2 || !$book->accountMatches) {
            return null;
        }
        // "Hans Peter und Anna" does not name Peter.
        $all = array_merge(null === $known ? [] : [$known[0]], ...array_map(static fn (array $passes): array => array_column($passes, 0), array_values($byStudent)));
        $byStudent = array_filter($byStudent, static fn (array $passes): bool => [] === $passes
            || !array_any($all, static fn (Seat $seat): bool => $passes[0][0]->isPartOfName($seat) && $text->has($seat->firstNames)));
        // "Anna" from Müller, with two students called Anna, is one of them.
        $firstNames = [];
        foreach ($book->seats as $seat) {
            if (isset($byStudent[$seat->studentId])) {
                $firstNames[$seat->studentId] = $seat->nameWords[0];
            }
        }
        if (\count($byStudent) < 2 || \count(array_unique($firstNames)) < \count($byStudent)) {
            return null;
        }

        // Somebody with two passes due: only one choice may add up to the amount.
        $choices = self::choices(array_values($byStudent), $line->amount);
        if (1 !== \count($choices)) {
            return null;
        }

        $credits = [];
        foreach ($choices[0] as [$seat, $request]) {
            $isKnown = null !== $known && $request === $known[1];
            // The course was left, or has another price since then: it only shows that the money may be for it.
            if (!$isKnown && (!$seat->live || $request !== $seat->open())) {
                return null;
            }
            if ($isKnown ? !$request->isUnpaid() || $this->isPaidByAnother($line, $seat, $request) : !$this->isTimely($line, $seat, true) || isset($book->waiting[$seat->id])) {
                return null;
            }
            if (($request->addedByHand ?? false) || $this->wasSettledAround($seat, $line->bookedOn) || $line->currency !== ($request->currency ?? $seat->currency) || $this->hasNamesake($seat, $book)) {
                return null;
            }
            $credits[] = [$seat, $request];
        }
        $seats = array_column($credits, 0);

        return $this->isAboutAPass($line, $text, $payer, $seats, NameEvidence::Text, $book) && !$this->pointsElsewhere($line, $payer, $seats, $book)
            ? Decision::credit(MatchBasis::Name, $credits)
            : null;
    }

    /**
     * Every way to take one pass of each student that costs exactly this.
     *
     * @param list<list<array{Seat, RequestFacts|null}>> $byStudent
     *
     * @return list<list<array{Seat, RequestFacts|null}>>
     */
    private static function choices(array $byStudent, int $amount): array
    {
        $first = array_shift($byStudent);
        if (null === $first) {
            return 0 === $amount ? [[]] : [];
        }
        $found = [];
        foreach ($first as [$seat, $request]) {
            $left = $amount - ($request->amount ?? $seat->price);
            foreach ($left < 0 ? [] : self::choices($byStudent, $left) as $others) {
                $found[] = [[$seat, $request], ...$others];
            }
        }

        return $found;
    }

    private function withoutReference(StatementLine $line, Book $book): Decision
    {
        $payer = new Phrase($line->payerName);
        $text = new Phrase($line->text, $payer);
        $named = $this->named($text, $payer, $book);

        $payable = array_values(array_filter($named, fn (array $found): bool => $this->costs($found[0], $line)));
        $payable = $this->narrow($payable, $text);
        $history = $this->history($line, $book);
        $paidBefore = array_values(array_filter($history, fn (Seat $seat): bool => $seat->isDue() && $this->costs($seat, $line)));

        if (1 === \count($payable)) {
            [$seat, $evidence] = $payable[0];
            $basis = MatchBasis::Name;
        } elseif ([] === $named && 1 === \count($paidBefore)) {
            [$seat, $evidence, $basis] = [$paidBefore[0], NameEvidence::Payer, MatchBasis::Payer];
        } elseif ([] !== $payable) {
            return Decision::review(ReviewReason::Ambiguous);
        } else {
            return $this->unplaced($line, $text, array_column($named, 0), $history, $book);
        }

        if ($this->wasSettledAround($seat, $line->bookedOn)) {
            return Decision::review(ReviewReason::PassAddedByHand, $seat);
        }
        if ($this->isCertain($line, $text, $payer, $seat, $evidence, $named, $book)) {
            $open = $seat->open();

            return null === $open ? Decision::credit($basis, [[$seat, null]]) : $this->creditUnlessAddedByHand($basis, $seat, $open);
        }

        return Decision::review(ReviewReason::NoReference, $seat);
    }

    /**
     * @param list<array{Seat, NameEvidence}> $named
     */
    private function isCertain(StatementLine $line, Phrase $text, Phrase $payer, Seat $seat, NameEvidence $evidence, array $named, Book $book): bool
    {
        foreach ($named as [$other, $how]) {
            // Two people are named; the two of a joint account are looked at as rivals below.
            if ($other->studentId !== $seat->studentId && $other->nameWords !== $seat->nameWords && NameEvidence::Payer !== $how) {
                return false;
            }
        }

        // The name of the payer alone, without a word about lessons.
        $saysWhatFor = NameEvidence::Payer !== $evidence || Words::speakOfAPass($text->words) || [] !== array_intersect($seat->courseWords, $text->words);

        $paid = $book->payers[$line->payerIban ?? ''] ?? [];

        return NameEvidence::Weak !== $evidence
            && ($saysWhatFor || !$payer->isJoint)
            && $book->accountMatches
            && !isset($book->waiting[$seat->id])
            && $this->isTimely($line, $seat, $saysWhatFor)
            && !$this->wasPaidAround($seat, $line->bookedOn, self::SLIP_DAYS)
            && !$this->pointsElsewhere($line, $payer, [$seat], $book)
            && !$this->hasRival($line, $text, $payer, $seat, $evidence, $named, $book)
            && !$this->hasNamesake($seat, $book, $text, $paid)
            && $this->isAboutAPass($line, $text, $payer, [$seat], $evidence, $book);
    }

    /**
     * Nobody can be credited: a question if the money may well be for a pass, else nothing.
     *
     * @param list<Seat> $named
     * @param list<Seat> $history the seats this account paid for before
     */
    private function unplaced(StatementLine $line, Phrase $text, array $named, array $history, Book $book): Decision
    {
        $speaksOfAPass = Words::speakOfAPass($text->words);
        $people = [] === $named ? $history : $named;
        $course = array_merge([], ...array_column($people, 'courseWords'));
        $names = array_merge(Words::of($line->payerName), ...array_column($people, 'nameWords'));
        $says = Words::special(array_values(array_diff($text->words, $names)));
        $saysNothingElse = [] === array_diff($says, $course) && array_any($people, static fn (Seat $seat): bool => $seat->isDue());
        if ([] !== $people && ($speaksOfAPass || $saysNothingElse)) {
            $isPrice = array_any($people, fn (Seat $seat): bool => $this->costs($seat, $line));

            return Decision::review($isPrice ? ReviewReason::NoReference : ReviewReason::AmountDiffers, 1 === \count($people) ? $people[0] : null);
        }
        $payer = new Phrase($line->payerName);
        // Asked for, and then the student left the course.
        $left = array_values(array_filter($book->costing($line->amount, $line->currency), static fn (Seat $seat): bool => !$seat->live && null !== $seat->open()
            && ($payer->has($seat->lastName) || $text->has([...$seat->firstNames, ...$seat->lastName]) || isset($book->payers[$line->payerIban ?? ''][$seat->id]))));
        if ([] !== $left && !Words::speakOfSomethingElse($text->words)) {
            return Decision::review(ReviewReason::NotActive, 1 === \count($left) ? $left[0] : null);
        }

        // Another amount "for the pass", from a family or for a first name we know.
        if ($speaksOfAPass && array_any($book->mentioned($text, $payer), static fn (Seat $seat): bool => ($seat->isDue() && $text->has($seat->firstNames)) || $payer->has($seat->lastName))) {
            return Decision::review(ReviewReason::NoReference);
        }

        if ($speaksOfAPass && array_any($book->courses(), static fn (Seat $seat): bool => [] !== $seat->courseWords && [] === array_diff($seat->courseWords, $text->words))) {
            return Decision::review([] === $book->costing($line->amount, $line->currency) ? ReviewReason::AmountDiffers : ReviewReason::NoReference);
        }

        // Another amount with only the course, from a family that dances there: half of it, or two passes.
        $mended = new Phrase($book->mended($line->text), $payer);
        $family = array_values(array_filter($book->mentioned($payer), static fn (Seat $seat): bool => $seat->live && $payer->has($seat->lastName) && Words::contains($mended->words, $seat->courseWords)));
        if ([] !== $family && !Words::speakOfSomethingElse($text->words)) {
            return Decision::review(ReviewReason::AmountDiffers, 1 === \count($family) ? $family[0] : null);
        }

        // Two passes or more for a first name we know.
        $severalFor = array_values(array_filter($book->mentioned($text), static fn (Seat $seat): bool => $seat->isDue() && $seat->price > 0 && $line->amount > $seat->price && 0 === $line->amount % $seat->price && $text->has($seat->firstNames)));
        if ([] !== $severalFor && !Words::speakOfSomethingElse($text->words)) {
            return Decision::review(ReviewReason::AmountDiffers, 1 === \count($severalFor) ? $severalFor[0] : null);
        }

        // The price of a pass, from somebody we cannot place: somebody owes one, or the text speaks of one.
        $payable = array_values(array_filter($book->costing($line->amount, $line->currency), static fn (Seat $seat): bool => $seat->live));
        $owed = array_values(array_filter($payable, static fn (Seat $seat): bool => $seat->owes || null !== $seat->open()));
        $calledSo = array_values(array_filter($payable, static fn (Seat $seat): bool => $text->has($seat->firstNames)));
        if ([] !== $owed || [] !== $calledSo || ([] !== $payable && $speaksOfAPass && !Words::speakOfSomethingElse(array_values(array_diff($text->words, Words::of($line->payerName)))))) {
            $byHistory = array_values(array_filter($owed, static fn (Seat $seat): bool => \in_array($seat, $history, true)));
            $likely = [] === $calledSo ? $byHistory : $calledSo;

            return Decision::review(ReviewReason::NoReference, 1 === \count($likely) ? $likely[0] : null);
        }

        return Decision::other();
    }

    /**
     * The seats whose student is named. A name in the text beats the payer's own name.
     *
     * @return list<array{Seat, NameEvidence}>
     */
    private function named(Phrase $text, Phrase $payer, Book $book): array
    {
        $inText = [];
        $asPayer = [];
        foreach ($book->mentioned($text, $payer) as $seat) {
            if (!$seat->live || [] === $seat->firstNames || [] === $seat->lastName) {
                continue;
            }
            $first = \array_slice($seat->firstNames, 0, 1);
            $isPayer = $payer->isPerson($seat->firstNames, $seat->lastName);
            $isInText = array_any([
                [...$seat->firstNames, ...$seat->lastName], [...$seat->lastName, ...$seat->firstNames], [...$first, ...$seat->lastName], [...$seat->lastName, ...$first],
            ], $text->hasInRow(...));
            if ($isPayer && !$text->has($first)) {
                $asPayer[] = [$seat, NameEvidence::Payer];
            } elseif ($isInText) {
                $inText[] = [$seat, $isPayer || !$this->isCommonName($seat, $payer, $book) ? NameEvidence::Text : NameEvidence::Weak];
            } elseif ($text->has($first) && $payer->has($seat->lastName)) {
                $isCertain = $isPayer || (!$payer->has($first) && !$this->isCommonName($seat, $payer, $book));
                $inText[] = [$seat, $isCertain ? NameEvidence::Child : NameEvidence::Weak];
            } elseif ($text->has([...$first, ...$seat->lastName])) {
                $inText[] = [$seat, NameEvidence::Weak];
            }
        }

        $found = [] === $inText ? $asPayer : $inText;

        // "Hans Peter Frei" does not name Peter Frei.
        return array_values(array_filter($found, static fn (array $one): bool => !array_any(
            $found,
            static fn (array $other): bool => $one[0]->isPartOfName($other[0]) && ([] === $inText ? $payer : $text)->has($other[0]->firstNames),
        )));
    }

    /**
     * The named seats that are left when the text says the course, or when only one of them is due.
     *
     * @param list<array{Seat, NameEvidence}> $named
     *
     * @return list<array{Seat, NameEvidence}>
     */
    private function narrow(array $named, Phrase $text): array
    {
        if (\count($named) < 2) {
            return $named;
        }
        $told = array_values(array_filter($named, fn (array $one): bool => array_all(
            $named,
            fn (array $other): bool => $other[0] === $one[0] || $this->isToldByCourse($text, $one[0], $other[0]),
        )));
        if (1 === \count($told)) {
            return $told;
        }
        $due = array_values(array_filter($named, static fn (array $one): bool => $one[0]->isDue()));

        return 1 === \count($due) ? $due : $named;
    }

    /**
     * The text has the course of the one seat and not that of the other.
     */
    private function isToldByCourse(Phrase $text, Seat $one, Seat $other): bool
    {
        return [] !== array_intersect(array_diff($one->courseWords, $other->courseWords), $text->words)
            || ($one->courseName !== $other->courseName && $text->hasWordsInRow($one->courseName) && !$text->hasWordsInRow($other->courseName));
    }

    /**
     * The seats this account paid for before, if it is one person's account.
     *
     * @return list<Seat>
     */
    private function history(StatementLine $line, Book $book): array
    {
        $payer = Words::of($line->payerName);
        if ([] !== array_intersect($payer, self::COLLECTORS)) {
            return [];
        }
        $found = [];
        foreach ($book->payers[$line->payerIban ?? ''] ?? [] as $id => $names) {
            $seat = $book->seat($id);
            $isSame = static fn (?string $name): bool => Words::contains(Words::of($name), $payer) || Words::contains($payer, Words::of($name));
            if (null !== $seat && $seat->live && array_any($names, $isSame)) {
                $found[] = $seat;
            }
        }

        return $found;
    }

    private function costs(Seat $seat, StatementLine $line): bool
    {
        return $line->currency === $seat->currency && $line->amount === ($seat->open()->amount ?? $seat->price);
    }

    /**
     * The price has changed since: the code shown when the money came had this amount.
     */
    private function didCost(Seat $seat, StatementLine $line): bool
    {
        return array_any($this->formerPrices($seat, $line), static fn (RequestFacts $request): bool => $request->amount === $line->amount && $request->currency === $line->currency);
    }

    /**
     * @return list<RequestFacts> codes shown before the money came that another price has replaced
     */
    private function formerPrices(Seat $seat, StatementLine $line): array
    {
        $price = $seat->open()->amount ?? $seat->price;

        return array_values(array_filter($seat->requests, static fn (RequestFacts $request): bool => PassRequestStatus::Replaced === $request->status && null === $request->paidOn
            && $request->amount !== $price && $request->askedOn <= $line->bookedOn));
    }

    /**
     * Without a reference a payment only counts for a pass that was asked for, or used up, when it was made;
     * or that was soon to be, when the text says what the money is for and it cannot be for the last pass.
     */
    private function isTimely(StatementLine $line, Seat $seat, bool $saysWhatFor): bool
    {
        $from = array_filter([$seat->open()?->askedOn, $seat->usedUpOn]);
        if ([] === $from) {
            return false;
        }
        $days = self::daysBetween($line->bookedOn, min($from));

        return $days <= 0 || ($saysWhatFor && $days <= self::EARLY_DAYS
            && (null === $seat->lastAddedOn || self::daysBetween($seat->lastAddedOn, $line->bookedOn) >= self::REUSE_AFTER_DAYS));
    }

    private static function daysBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) $from->diff($to)->format('%r%a');
    }

    /**
     * The text names another student, and not the one of the reference. The payer's own name counts only when
     * the message of the code is gone: then somebody wrote it, or it is all there is.
     */
    private function namesSomebodyElse(StatementLine $line, Seat $seat, Book $book): bool
    {
        return array_any(array_unique([$line->text, $book->mended($line->text)]), fn (string $text): bool => $this->isOfSomebodyElse($text, new Phrase($line->payerName), $seat, $book));
    }

    private function isOfSomebodyElse(string $raw, Phrase $payer, Seat $seat, Book $book): bool
    {
        $text = new Phrase($raw, $payer);
        $whole = $text->hasWordsInRow($seat->courseName) || $text->has(\array_slice($seat->firstNames, 0, 1)) ? $text : new Phrase($raw);
        $first = \array_slice($seat->firstNames, 0, 1);
        foreach ($book->mentioned($whole) as $other) {
            if ($other->studentId === $seat->studentId || !$whole->has($other->firstNames) || ($other->isPartOfName($seat) && $text->has($seat->firstNames))) {
                continue;
            }
            $isSameFirst = \array_slice($other->firstNames, 0, 1) === $first;
            if ($isSameFirst ? $text->has([...$seat->firstNames, ...$seat->lastName]) : $text->hasBeside($first, $text->hasInRow($whose = [...$other->firstNames, ...$other->lastName]) ? $whose : $other->firstNames)) {
                continue;
            }
            // "Anna" is Anna Martin, not her sister Anna-Lena; and the other way round.
            if (($other->isPartOfName($seat) || $seat->isPartOfName($other)) && $other->sharesFamilyName($seat) && $text->has($other->firstNames)) {
                return true;
            }
            // "Hans Jürg" is not his brother Hans Peter.
            if ($isSameFirst && $other->sharesFamilyName($seat) && !$text->has($seat->firstNames)) {
                return true;
            }
            $hasLast = $whole->has($other->lastName);
            // The code says "Salsa, Anna M.": another Anna is only named with her family name.
            if ($isSameFirst ? $hasLast : $hasLast || $payer->has($other->lastName) || $other->sharesFamilyName($seat)) {
                return $isSameFirst || !$this->isCourseWord($other, $book) || $hasLast;
            }
        }

        return false;
    }

    /**
     * The text names another student or another course than those of these seats.
     *
     * @param list<Seat> $seats
     */
    private function pointsElsewhere(StatementLine $line, Phrase $payer, array $seats, Book $book): bool
    {
        return array_any(array_unique([$line->text, $book->mended($line->text)]), fn (string $text): bool => $this->isElsewhere(new Phrase($text, $payer), $payer, $seats, $book));
    }

    /**
     * @param list<Seat> $seats
     */
    private function isElsewhere(Phrase $text, Phrase $payer, array $seats, Book $book): bool
    {
        $students = array_column($seats, 'studentId');
        $own = array_merge($payer->words, ...array_column($seats, 'nameWords'), ...array_column($seats, 'courseWords'));
        foreach ($book->mentioned($text) as $other) {
            if (!\in_array($other->studentId, $students, true) && $text->has(\array_slice($other->firstNames, 0, 1))) {
                $first = $other->nameWords[0];
                $isRelated = $payer->has($other->lastName) || $text->has($other->lastName) || array_any($seats, $other->sharesFamilyName(...));
                $isOwn = array_any($seats, static fn (Seat $seat): bool => \in_array($first, $seat->nameWords, true));
                if (!$isOwn && ($isRelated || !\in_array($first, $own, true))) {
                    return true;
                }
            }
        }
        foreach ($book->courses() as $other) {
            $isNamed = [] !== array_intersect(array_diff($other->courseWords, $own), $text->words)
                || ($text->hasWordsInRow($other->courseName) && array_all($seats, static fn (Seat $seat): bool => !$text->hasWordsInRow($seat->courseName)
                    && !(new Phrase(implode(' ', $seat->courseName)))->hasWordsInRow($other->courseName)));
            if ($isNamed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Another pass that this payment could just as well be for: same price, due as well, and of the same
     * student, of a relative or of somebody this account has paid for, unless the text tells them apart.
     * A pass that was asked for before the student left the course counts too, and one of the same student
     * with few lessons left: it may be paid early. Or it was paid just now, and this is the same once more.
     *
     * @param list<array{Seat, NameEvidence}> $named
     */
    private function hasRival(StatementLine $line, Phrase $text, Phrase $payer, Seat $seat, NameEvidence $evidence, array $named, Book $book): bool
    {
        $namedIds = array_map(static fn (array $found): string => $found[0]->id, $named);
        $paid = $book->payers[$line->payerIban ?? ''] ?? [];
        foreach ($book->seats as $other) {
            $isSoonDue = $other->studentId === $seat->studentId && ($other->isDueWithin(self::EARLY_LESSONS) || $this->gotAPassSoonAfter($other, $line->bookedOn) || $this->wasPaidAround($other, $line->bookedOn, self::SLIP_DAYS));
            // Somebody who pays for two students has to say for whom, also when only one pass has this price.
            if (NameEvidence::Payer === $evidence && $other->studentId !== $seat->studentId && ($other->isDue() || null !== $other->open())
                && (isset($paid[$other->id]) || ($other->sharesFamilyName($seat) && !$payer->isPerson($seat->firstNames, $seat->lastName))) && !$this->isToldByCourse($text, $seat, $other)) {
                return true;
            }
            // The pass of a brother was added by hand, and here is the money for it.
            $isSettled = NameEvidence::Payer === $evidence && $this->wasSettledAround($other, $line->bookedOn);
            if ($other->id === $seat->id || !($isSoonDue || $isSettled || $other->isDue() || null !== $other->open()) || !($this->costs($other, $line) || $this->didCost($other, $line)) || $this->isToldByCourse($text, $seat, $other)) {
                continue;
            }
            if ($other->studentId === $seat->studentId) {
                return true;
            }
            $hasPaidFor = isset($paid[$other->id]);
            if (NameEvidence::Payer === $evidence
                ? $hasPaidFor || $other->sharesFamilyName($seat) || $payer->has($other->lastName) || \in_array($other->id, $namedIds, true)
                // "Lea" from Keller is Lea Keller, if this account paid for her before or no other Lea owes a pass:
                // the mother of Lea Weber may be a Keller.
                : ($hasPaidFor || (NameEvidence::Child === $evidence && !isset($paid[$seat->id]))) && \array_slice($other->firstNames, 0, 1) === \array_slice($seat->firstNames, 0, 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Then few lessons were left on that day.
     */
    private function gotAPassSoonAfter(Seat $seat, \DateTimeImmutable $day): bool
    {
        $days = null === $seat->lastAddedOn ? -1 : self::daysBetween($day, $seat->lastAddedOn);

        return $days >= 0 && $days <= 2 * self::EARLY_DAYS;
    }

    /**
     * Somebody of the same name, also one who left: the money may be theirs, unless the text has the course of
     * this one only and the account never paid for the other.
     *
     * @param array<string, list<?string>> $paid the seats this account paid for before
     */
    private function hasNamesake(Seat $seat, Book $book, ?Phrase $text = null, array $paid = []): bool
    {
        return array_any($book->seats, fn (Seat $other): bool => $other->studentId !== $seat->studentId && $other->nameWords === $seat->nameWords
            && (null === $text || (isset($paid[$other->id]) && !isset($paid[$seat->id])) || !$this->isToldByCourse($text, $seat, $other)));
    }

    /**
     * "April", "Juli", or a first name that a course has too; a family name like "Pass" or "Ball" only counts
     * when the payer has it as well.
     */
    private function isCommonName(Seat $seat, Phrase $payer, Book $book): bool
    {
        return Words::isCommon($seat->firstNames[0][0]) || $this->isCourseWord($seat, $book)
            || (!$payer->has($seat->lastName) && array_all($seat->lastName, static fn (array $word): bool => Words::isCommon($word[0])));
    }

    private function isCourseWord(Seat $seat, Book $book): bool
    {
        return array_any($book->courses(), static fn (Seat $other): bool => \in_array($seat->nameWords[0] ?? '', $other->courseName, true));
    }

    /**
     * Every word of the text is a name we know, the course, or what people write about a pass. An unknown
     * word may be a child that is not a student here, or another purpose.
     *
     * @param list<Seat> $seats
     */
    private function isAboutAPass(StatementLine $line, Phrase $text, Phrase $payer, array $seats, NameEvidence $evidence, Book $book): bool
    {
        if (Words::speakOfSomethingElse(array_values(array_diff($text->words, $payer->words, ...array_column($seats, 'nameWords')))) || array_any($seats, static fn (Seat $seat): bool => Words::countSomethingElse($line->text, $seat->open()->lessons ?? $seat->lessons))) {
            return false;
        }
        $names = array_merge([], ...array_column($seats, 'nameWords'));
        $known = array_merge($names, $book->ownWords, ...array_column($seats, 'courseName'));
        // "Abo Peter" from "Peter und Anna Müller" is not for Anna.
        if (NameEvidence::Payer !== $evidence) {
            $known = [...$known, ...$payer->words];
        }
        $initials = array_map(static fn (string $word): string => mb_substr($word, 0, 1), [...$names, ...$payer->words]);

        $isKnown = static fn (string $word): bool => Words::isKnown($word) || \in_array($word, $known, true) || \in_array($word, $initials, true);

        // The bank may have broken "Aufbaukurs" at the end of a line.
        return array_all($text->words, $isKnown) || array_all((new Phrase($book->mended($line->text), $payer))->words, $isKnown);
    }

    /**
     * The same bank transaction from another file: same booking day, not contradicted by the bank's ids.
     */
    private function isSamePayment(StatementLine $line, RequestFacts $request): bool
    {
        if ($request->isAccountedFor || null === $request->paidOn || $request->paidOn->format('Y-m-d') !== $line->bookedOn->format('Y-m-d')) {
            return false;
        }

        return null === $request->paidBankId || null === $line->bankReference || $request->paidBankId === $line->bankReference;
    }

    private function creditUnlessAddedByHand(MatchBasis $basis, Seat $seat, RequestFacts $request): Decision
    {
        return $request->addedByHand
            ? Decision::review(ReviewReason::PassAddedByHand, $seat)
            : Decision::credit($basis, [[$seat, $request]]);
    }

    /**
     * A code that a price change replaced, right after its successor was paid: the same pass twice.
     */
    private function isPaidByAnother(StatementLine $line, Seat $seat, RequestFacts $request): bool
    {
        return $request !== $seat->open() && $this->wasPaidAround($seat, $line->bookedOn);
    }

    private function wasPaidAround(Seat $seat, \DateTimeImmutable $day, int $days = self::REUSE_AFTER_DAYS): bool
    {
        return array_any($seat->requests, static fn (RequestFacts $request): bool => null !== $request->paidOn
            && abs((int) $request->paidOn->diff($day)->format('%r%a')) < $days);
    }

    /**
     * A code shown shortly before was settled in cash or with a pass added by hand: without the reference of
     * the next pass the money is more likely for that one.
     */
    private function wasSettledAround(Seat $seat, \DateTimeImmutable $day): bool
    {
        return array_any($seat->requests, static function (RequestFacts $request) use ($day): bool {
            $days = (int) $request->askedOn->diff($day)->format('%r%a');

            return (PassRequestStatus::Settled === $request->status || $request->addedByHand) && $days >= 0 && $days < self::REUSE_AFTER_DAYS;
        });
    }

    private function addedByHandSinceLastPayment(Seat $seat): bool
    {
        $last = $seat->requests[array_key_last($seat->requests) ?? 0] ?? null;

        return null !== $last && $last->addedByHand;
    }
}
