<?php

declare(strict_types=1);

namespace App\Payments\Service;

use App\Account\Entity\Teacher;
use App\Courses\Entity\Enrollment;
use App\Courses\Repository\EnrollmentRepository;
use App\Payments\Entity\BankPayment;
use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Entity\PassRequest;
use App\Payments\Entity\PassRequestStatus;
use App\Payments\Entity\PaymentProfile;
use App\Payments\Entity\ReviewReason;
use App\Payments\Entity\StatementImport;
use App\Payments\Exception\InvalidPaymentAction;
use App\Payments\Exception\UnreadableStatement;
use App\Payments\Repository\BankPaymentRepository;
use App\Payments\Repository\PassRequestRepository;
use App\Payments\Service\Matching\Book;
use App\Payments\Service\Matching\BookLoader;
use App\Payments\Service\Matching\Decision;
use App\Payments\Service\Matching\DecisionKind;
use App\Payments\Service\Matching\Fingerprint;
use App\Payments\Service\Matching\KnownPayments;
use App\Payments\Service\Matching\PaymentMatcher;
use App\Payments\Service\Matching\RequestFacts;
use App\Payments\Service\Matching\Returns;
use App\Payments\Service\Matching\Seat;
use App\Payments\Service\Matching\SeenLines;
use App\Payments\Service\Statement\ParsedStatement;
use App\Payments\Service\Statement\StatementLine;
use App\Payments\Service\Statement\StatementReader;
use App\Shared\Audit\ActorType;
use App\Shared\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Reads an uploaded statement and credits the passes it pays for. One transaction: a file is
 * imported completely or not at all, and importing it again changes nothing. Neither the file nor
 * the lines that have nothing to do with passes are stored.
 */
final class StatementImports
{
    /** Money given back later than this is for another pass. */
    private const REFUND_DAYS = 60;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StatementReader $reader,
        private readonly PaymentSettings $settings,
        private readonly BookLoader $books,
        private readonly KnownPayments $knownPayments,
        private readonly PaymentMatcher $matcher,
        private readonly PassRequestRepository $requests,
        private readonly BankPaymentRepository $payments,
        private readonly EnrollmentRepository $enrollments,
        private readonly PassCredit $credit,
        private readonly TeacherLock $lock,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws UnreadableStatement  the file is not a statement we can read; nothing was changed
     * @throws InvalidPaymentAction renewals are off
     */
    public function import(Teacher $teacher, string $bytes): ImportReport
    {
        $result = $this->importAll($teacher, [$bytes])[0];

        return $result instanceof ImportReport ? $result : throw $result;
    }

    /**
     * The files of one upload, each in its own transaction. They know of each other: money that came in
     * one file and went back in another pays for nothing.
     *
     * @template K of array-key
     *
     * @param array<K, string> $files
     *
     * @return array<K, ImportReport|UnreadableStatement> the exception for a file that is not a statement we can read
     *
     * @throws InvalidPaymentAction renewals are off
     */
    public function importAll(Teacher $teacher, array $files): array
    {
        $profile = $this->settings->enabledProfile($teacher) ?? throw new InvalidPaymentAction(InvalidPaymentAction::NOT_SET_UP);
        $statements = [];
        $results = [];
        foreach ($files as $key => $bytes) {
            try {
                $statements[$key] = $this->reader->read($bytes, $profile->getCurrency());
            } catch (UnreadableStatement $refusal) {
                $statements[$key] = $refusal;
            }
        }
        foreach ($statements as $key => $statement) {
            if ($statement instanceof UnreadableStatement) {
                $results[$key] = $statement;
                continue;
            }
            $others = array_merge([], ...array_values(array_map(
                static fn (ParsedStatement|UnreadableStatement $other): array => $other instanceof ParsedStatement ? $other->lines : [],
                array_diff_key($statements, [$key => true]),
            )));
            $results[$key] = $this->em->wrapInTransaction(function () use ($teacher, $profile, $statement, $others): ImportReport {
                $this->lock->acquire($teacher);

                return $this->apply($teacher, $profile, $statement, $others);
            });
        }

        return $results;
    }

    /**
     * @param list<StatementLine> $others the lines of the other files of the upload
     */
    private function apply(Teacher $teacher, PaymentProfile $profile, ParsedStatement $statement, array $others): ImportReport
    {
        $import = new StatementImport($teacher, $statement->format, $this->clock->now());
        $this->em->persist($import);
        $book = $this->books->load($teacher, $profile, $statement->accountIban);
        // A file may have the IBAN where the codes have the QR-IBAN of one account: money with one of our references proves it.
        $book->accountMatches = $book->accountMatches || array_any($statement->lines, static fn (StatementLine $line): bool => $line->amount > 0
            && array_any(PaymentMatcher::numbers($line), static fn (string $number): bool => null !== $book->byNumber($number)));
        $isOurs = $this->areOnOurAccount($statement, $book, $profile);
        $matches = $book->accountMatches;
        $stored = $this->knownPayments->of($teacher, $statement->lines);
        $known = new SeenLines($stored, $statement->format);
        $this->forgetLoadedRows();
        $today = $this->clock->now()->setTimezone(new \DateTimeZone($teacher->getTimezone()))->format('Y-m-d');

        $counts = ['credited' => 0, 'review' => 0, 'already' => 0, 'other' => 0];
        $claimed = $known->claim($statement->lines);
        foreach ($claimed as $payment) {
            $book->accountFor($payment->id);
            ++$counts['already'];
        }
        $new = array_diff_key($statement->lines, $claimed);
        // A credited payment may be here once more with another day: then its return is the return of that one.
        $firstSeen = array_filter($new, static fn (StatementLine $line): bool => $line->amount < 0 || !$known->mayHave($line, true));
        $returns = new Returns($firstSeen, $others, $stored, $statement->format);
        foreach ($returns->explained as $payment) {
            $this->putAside($this->payments->findOwned($teacher, Uuid::fromString($payment->id)));
        }
        $refunds = $this->unexplainedRefunds($statement->lines, $others, $returns, $book);
        foreach (self::referencesFirst($new) as $key => $line) {
            $original = $returns->takenBack[$key] ?? null;
            if (null !== $original && BankPaymentStatus::Credited === $original->status) {
                $seats = $book->paidBy($original->id);
                $payment = $this->store($import, $line, $known);
                $payment->review(ReviewReason::Returned, 1 === \count($seats) ? $this->enrollment($teacher, $seats[0]->id) : null);
                ++$counts['review'];
                continue;
            }
            if (null !== $original) {
                // It never paid for a pass, and now nobody has to decide about it any more.
                $this->putAside($this->payments->findOwned($teacher, Uuid::fromString($original->id)));
                ++$counts['other'];
                continue;
            }
            $book->accountMatches = $isOurs[$line->accountIban ?? ''] ?? $matches;
            $decision = $this->matcher->decide($line, $book);
            if (isset($returns->undone[$key])) {
                // The money that came is kept, so that a file without its return does not credit it later.
                if ($line->amount > 0 && \in_array($decision->kind, [DecisionKind::Credit, DecisionKind::Review], true)) {
                    $this->putAside($this->store($import, $line, $known));
                }
                ++$counts['other'];
                continue;
            }
            if (DecisionKind::Credit === $decision->kind) {
                $seat = 1 === \count($decision->credits) ? $decision->credits[0][0] : null;
                if ($line->bookedOn->format('Y-m-d') > $today) {
                    $decision = Decision::review(ReviewReason::NotBookedYet, $seat);
                } elseif (isset($returns->doubtful[$key]) || self::mayBeRefunded($line, $decision, $refunds)) {
                    $decision = Decision::review(ReviewReason::Returned, $seat);
                } elseif ($known->mayHave($line)) {
                    $decision = Decision::review(ReviewReason::PaidTwice, $seat);
                } elseif ($line->isDoubtful) {
                    $decision = Decision::review(ReviewReason::NotCertain, $seat);
                }
            }
            ++$counts[$this->carryOut($teacher, $profile, $import, $line, $known, $decision, $book)];
        }

        $import->count($counts['credited'], $counts['review'], $counts['already'], $counts['other'], $statement->unreadable);
        $this->audit->record($teacher->getId(), ActorType::Teacher, 'statement.imported', 'statement_import', $import->getId(), $counts + ['format' => $import->getFormat()]);

        return new ImportReport($import->getId(), $import->getFormat(), $counts['credited'], $counts['review'], $counts['already'], $counts['other'], $statement->unreadable);
    }

    /**
     * For each account of a file with several: whether it is the one on the codes. Money on another one may be a
     * transfer between them.
     *
     * @return array<string, bool>
     */
    private function areOnOurAccount(ParsedStatement $statement, Book $book, PaymentProfile $profile): array
    {
        $isOurs = [];
        foreach (null === $statement->accountIban ? $statement->lines : [] as $line) {
            $account = $line->accountIban;
            if (null !== $account) {
                $isOurs[$account] ??= BookLoader::accountMatches($profile->getIban(), $account);
                $isOurs[$account] = $isOurs[$account] || ($line->amount > 0
                    && array_any(PaymentMatcher::numbers($line), static fn (string $number): bool => null !== $book->byNumber($number)));
            }
        }

        return $isOurs;
    }

    /**
     * Money given back for a pass that is not paired with a payment, as when a parent paid and the student got it back.
     *
     * @param array<int, StatementLine> $lines
     * @param list<StatementLine>       $others the lines of the other files of the upload
     *
     * @return list<array{string, StatementLine}> the id of a seat and the money out
     */
    private function unexplainedRefunds(array $lines, array $others, Returns $returns, Book $book): array
    {
        $explained = array_intersect_key($lines, $returns->undone + $returns->takenBack);
        $isExplained = static fn (StatementLine $line): bool => array_any($explained, static fn (StatementLine $one): bool => $one->amount === $line->amount && $one->bookedOn->format('Y-m-d') === $line->bookedOn->format('Y-m-d'));
        $refunds = [];
        foreach ([...array_diff_key($lines, $explained), ...array_filter($others, static fn (StatementLine $line): bool => $line->amount < 0 && !$isExplained($line))] as $line) {
            foreach ($this->matcher->refunded($line, $book) as $seat) {
                $refunds[] = [$seat->id, $line];
            }
        }

        return $refunds;
    }

    /**
     * @param list<array{string, StatementLine}> $refunds
     */
    private static function mayBeRefunded(StatementLine $line, Decision $decision, array $refunds): bool
    {
        $seats = array_map(static fn (array $credit): string => $credit[0]->id, $decision->credits);

        return array_any($refunds, static function (array $refund) use ($line, $seats): bool {
            $days = (int) $line->bookedOn->diff($refund[1]->bookedOn)->format('%r%a');

            return $refund[1]->currency === $line->currency && \in_array($refund[0], $seats, true) && $days >= 0 && $days <= self::REFUND_DAYS;
        });
    }

    /**
     * Book and known lines hold what the matcher needs. Doctrine would compare every loaded row again on
     * each flush, and a credit flushes several times: with 10,000 stored payments that was 0.4 seconds per
     * credit, all of it behind the lock. A request that is paid now is read again by its id.
     */
    private function forgetLoadedRows(): void
    {
        $loaded = $this->em->getUnitOfWork()->getIdentityMap();
        foreach ([PassRequest::class, BankPayment::class] as $class) {
            foreach ($loaded[$class] ?? [] as $row) {
                $this->em->detach($row);
            }
        }
    }

    /**
     * @return 'already'|'credited'|'other'|'review'
     */
    private function carryOut(
        Teacher $teacher,
        PaymentProfile $profile,
        StatementImport $import,
        StatementLine $line,
        SeenLines $known,
        Decision $decision,
        Book $book,
    ): string {
        if (DecisionKind::Other === $decision->kind) {
            return 'other';
        }
        if (DecisionKind::AlreadyImported === $decision->kind) {
            foreach (PaymentMatcher::numbers($line) as $number) {
                $found = $book->byNumber($number);
                if (null !== $found) {
                    $found[1]->isAccountedFor = true;
                }
            }

            return 'already';
        }

        $payment = $this->store($import, $line, $known);

        if (DecisionKind::Review === $decision->kind) {
            $suggestion = $decision->suggestion;
            $payment->review(
                $decision->reason ?? throw new \LogicException('A review decision has a reason.'),
                null === $suggestion ? null : $this->enrollment($teacher, $suggestion->id),
            );
            if (null !== $suggestion && $line->amount > 0) {
                $book->waiting[$suggestion->id] = true;
            }

            return 'review';
        }

        $payment->credit($decision->basis ?? throw new \LogicException('A credit has a basis.'), $this->clock->now());
        foreach ($decision->credits as [$seat, $facts]) {
            $this->creditSeat($teacher, $profile, $payment, $seat, $facts, $line, $book);
        }

        return 'credited';
    }

    /**
     * Money that went back: seen under "put aside", no question.
     */
    private function putAside(?BankPayment $payment): void
    {
        if (BankPaymentStatus::Review === $payment?->getStatus()) {
            $payment->review(ReviewReason::Returned, null);
            $payment->dismiss($this->clock->now());
        }
    }

    private function store(StatementImport $import, StatementLine $line, SeenLines $known): BankPayment
    {
        $payment = new BankPayment(
            $import, $line->bookedOn, $line->amount, $line->currency, $line->payerName, $line->payerIban, $line->text,
            $line->bankReference, Fingerprint::of($line), $known->nextOccurrence($line),
        );
        $this->em->persist($payment);

        return $payment;
    }

    private function creditSeat(
        Teacher $teacher,
        PaymentProfile $profile,
        BankPayment $payment,
        Seat $seat,
        ?RequestFacts $facts,
        StatementLine $line,
        Book $book,
    ): void {
        $enrollment = $this->enrollment($teacher, $seat->id);
        $request = null === $facts
            ? $this->credit->newRequest($profile, $enrollment)
            : $this->requests->find(Uuid::fromString($facts->id)) ?? throw new \LogicException('A matched request exists.');
        $this->credit->pay($teacher, $request, $payment);

        if (null === $facts) {
            $facts = new RequestFacts(
                $request->getId()->toRfc4122(), $request->getReferenceNumber(), $request->getLessons(), $request->getAmount(),
                $request->getCurrency(), $line->bookedOn, PassRequestStatus::Open,
            );
            $book->add($seat, $facts);
        }
        // The next line of this file sees the new state; so does a second line with the same reference.
        foreach ($seat->requests as $other) {
            if ($other !== $facts && PassRequestStatus::Open === $other->status) {
                $other->status = PassRequestStatus::Replaced;
            }
        }
        $facts->status = PassRequestStatus::Paid;
        $facts->paidOn = $line->bookedOn;
        $facts->paidBankId = $line->bankReference;
        $facts->isAccountedFor = true;
        $seat->addLessons($facts->lessons, $line->bookedOn);
        if (null !== $line->payerIban) {
            $book->payers[$line->payerIban][$seat->id][] = $line->payerName;
        }
        $book->seatsChanged();
    }

    private function enrollment(Teacher $teacher, string $id): Enrollment
    {
        return $this->enrollments->findOwned($teacher, Uuid::fromString($id)) ?? throw new \LogicException('A seat is an enrollment of the teacher.');
    }

    /**
     * Payments with a reference claim their pass before payments that are matched by name.
     *
     * @param array<int, StatementLine> $lines
     *
     * @return array<int, StatementLine> with their keys
     */
    private static function referencesFirst(array $lines): array
    {
        $byName = array_map(static fn (StatementLine $line): bool => [] === PaymentMatcher::numbers($line), $lines);
        uksort($lines, static fn (int $a, int $b): int => [$byName[$a], $lines[$a]->bookedOn, $a] <=> [$byName[$b], $lines[$b]->bookedOn, $b]);

        return $lines;
    }
}
