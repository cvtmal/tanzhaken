<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Account\Entity\Teacher;
use App\Attendance\Entity\AttendanceSource;
use App\Attendance\Entity\AttendanceStatus;
use App\Courses\Entity\LessonStatus;
use App\Courses\Repository\CourseRepository;
use App\Courses\Repository\EnrollmentRepository;
use App\Credits\ReadModel\Balances;
use App\Credits\Service\CreditLedger;
use App\Payments\Repository\PassRequestRepository;
use App\Payments\Service\Code\References;
use App\Payments\Service\Matching\Fingerprint;
use App\Payments\Service\PassRenewals;
use App\Payments\Service\PaymentReview;
use App\Payments\Service\PaymentSettings;
use App\Payments\Service\Statement\StatementReader;
use App\Payments\Service\StatementImports;
use App\Tests\Factory\CourseFactory;
use App\Tests\Factory\EnrollmentFactory;
use App\Tests\Factory\PaymentProfileFactory;
use App\Tests\Factory\StudentFactory;
use App\Tests\Factory\TeacherFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A made-up dance school over some months with a known truth: who paid what for which pass, and what
 * was not for a pass. The payments are written into statement files of several formats that overlap,
 * come late and in any order; the teacher answers the review list truthfully. Every pass the import
 * adds is held against the truth.
 *
 * @phpstan-type Seat array{id: string, first: string, last: string, course: int, payer: int, live: bool}
 * @phpstan-type Person array{name: string, iban: string, way: string, text: string, bank: int, street: string}
 * @phpstan-type Truth array{kind: string, seats: list<int>, amount: int, day: string, payer: int, text: string, ref: ?string, returned: ?string, returnRef?: string, way: string, seen: bool, asked: bool, credited: ?string}
 */
final class PaymentWorld
{
    private const FIRST = [
        'Anna', 'Anna-Lena', 'Lena', 'Lea', 'Noah', 'Marco', 'Martin', 'Sofia', 'Tim', 'Mia', 'Rosa', 'Tanja', 'April', 'Juli', 'Jo', 'Hans Peter',
        'Hans Jürg', 'Jörg', 'Zoé', 'François', 'Luca', 'Nina', 'Peter', 'Manuel', 'Jan', 'Emma', 'Ben', 'Laura', 'Simon', 'Eva',
    ];
    private const LAST = [
        'Müller', 'Keller', 'Rossi', 'Baur', 'Bauer', 'Martin', 'Peter', 'von Arx', 'von Allmen', 'da Silva', 'Ball', 'Pass', 'Block', 'Meier-Huber', 'Huber',
        'Schär', 'Schmid', 'Kühn', 'Kuhn', 'Weber', 'Frei', 'Simon', 'Brunner', 'Lang',
    ];
    private const COURSES = ['Salsa Beginners', 'Contemporary & Improvisation', 'Tango Tuesday', 'Hip-Hop Kids', 'Zouk Monday', 'Salsa 1', 'Salsa 2', 'Bachata mit Carmen'];
    /** What people write who do not use the code. F first name, L last name, C course, P payer's first name. */
    private const TEXTS = [
        'Tanzkurs F', '10er Abo F L', 'Abo C F', 'F L', 'F', '10er Karte F, liebe Grüsse P', 'C', '', 'Tanzen', 'Abo F März', '10 Lektionen C F L', 'Kursgebühr F L', 'für F',
        'Zehnerabo C', 'Abo', 'Vielen Dank! F L, C', '10er Abo C', '10er Abo',
    ];
    /** Money that is not for a pass, from the students' own families. N is a name that no student has. */
    private const OTHER_FAMILY = [
        'Workshop', 'Workshop F', 'Salsa Party F L', 'Privatstunden F', '3 Lektionen F L', 'Abo N', 'Abo für N', '10er Abo N L, Gruss P', 'Geburtstag', 'Tanzferien F', '5er Abo F',
        'Zumba F L', 'Anteil Saal', 'Tanzkurs N L', 'Kostüm F', '2 x Abo N', 'Tanzlager F',
    ];
    /** The same from strangers. */
    private const OTHER_STRANGER = ['Miete', 'Rechnung 180', 'Workshop', 'Abo', 'Tanzkurs', '', 'Danke', 'Abo N', 'Kurs N', 'Beitrag 2026', 'Tanz'];
    private const STRANGERS = ['Quentin', 'Ottilie', 'Bo', 'Ferdinand', 'Wanda', 'Xaver', 'Ida', 'Al'];
    /** What banks call a payment that came in. */
    private const BANK_WORDS = [
        'GUTSCHRIFT', 'GUTSCHR. UEBERWEISUNG', 'Überweisungsgutschr.', 'DAUERAUFTRAGSGUTSCHR', 'SEPA-Gutschrift', 'ECHTZEIT-GUTSCHRIFT', 'Zahlungseingang', 'Gutschrift QR-Rechnung', 'Bonifico', 'Virement reçu',
        'Giroeingang', 'Gutschrift',
    ];
    private const FORMATS = ['053', '054', 'csv-iban', 'csv-text', 'csv-short'];

    public int $payments = 0;
    /** @var array<string, int> */
    public array $counts = [];
    /** @var list<string> */
    public array $wrong = [];
    /** @var list<string> payments for a pass that nobody was told about */
    public array $ignored = [];
    /** @var list<string> payments for a pass that were a question, with the reason */
    public array $asked = [];

    private readonly \Random\Randomizer $random;
    private readonly string $teacherId;
    private readonly string $iban;
    private readonly string $currency;
    /** @var list<Seat> */
    private array $seats = [];
    /** @var list<Person> */
    private array $people = [];
    /** @var array<int, Truth> */
    private array $truth = [];
    /** @var list<array{id: string, days: list<int>, price: int, name: string}> */
    private array $courses = [];
    /** @var array<int, array{request: string, ref: string}> what a seat was shown last */
    private array $shown = [];
    /** @var array<int, string> the reference a payer saved the first time, by seat */
    private array $saved = [];
    /** @var list<array{string, string, string, int}> files the teacher has not uploaded yet: format, from, to, days to wait */
    private array $files = [];
    private \DateTimeImmutable $today;

    public function __construct(private readonly ContainerInterface $container, private readonly int $seed, private readonly int $weeks, int $students)
    {
        $this->random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $this->today = new \DateTimeImmutable('2026-01-05 00:00:00', new \DateTimeZone('UTC'));
        $this->clock('08:00');

        $teacher = TeacherFactory::createOne();
        $this->teacherId = $teacher->getId()->toRfc4122();
        $kind = $this->random->getInt(1, 100);
        $profile = PaymentProfileFactory::new(['teacher' => $teacher]);
        $profile = match (true) {
            $kind <= 70 => $profile->create(),
            $kind <= 85 => $profile->create(['iban' => PaymentProfileFactory::QR_IBAN]),
            default => $profile->german()->create(),
        };
        $this->iban = $profile->getIban();
        $this->currency = $profile->getCurrency();

        foreach (\array_slice($this->random->shuffleArray(self::COURSES), 0, 4) as $i => $name) {
            $course = CourseFactory::createOne(['teacher' => $teacher, 'name' => $name, 'weekday' => 1 + $i]);
            // Two lessons a week, so that passes run out often.
            $this->courses[] = ['id' => $course->getId()->toRfc4122(), 'days' => [1 + $i, 1 + ($i + 3) % 6], 'price' => $profile->getAmount(), 'name' => $name];
            if ($this->chance(25)) {
                $this->setPrice($i, 20000);
            }
        }
        $this->enroll($students);
        $this->em()->clear();
    }

    public function run(): void
    {
        $format = $this->pick(self::FORMATS);
        $mixes = $this->chance(35);
        $from = $this->today;
        $next = $this->random->getInt(3, 30);
        for ($day = 0; $day < 7 * $this->weeks; ++$day) {
            $this->lessons();
            $this->others();
            if (--$next <= 0) {
                $next = $this->random->getInt(3, 35);
                $file = $mixes && $this->chance(50) ? $this->pick(self::FORMATS) : $format;
                $start = $from->modify('-'.$this->random->getInt(0, 20).' days');
                $this->files[] = [$file, $start->format('Y-m-d'), $this->today->format('Y-m-d'), $this->chance(15) ? $this->random->getInt(5, 60) : 0];
                $from = $this->today;
                if ($this->chance(2)) {
                    $this->setPrice($this->random->getInt(0, 3), 1000 * $this->random->getInt(16, 21));
                }
            }
            $this->upload();
            $this->today = $this->today->modify('+1 day');
        }
        $this->files[] = [$format, '2026-01-01', $this->today->format('Y-m-d'), 0];
        $this->files = array_map(static fn (array $file): array => [$file[0], $file[1], $file[2], 0], $this->files);
        $this->upload();
        $this->balances();

        foreach ($this->truth as $id => $payment) {
            if (!\in_array($payment['kind'], ['pass', 'odd'], true) || !$payment['seen'] || null !== $payment['returned']) {
                continue;
            }
            $outcome = null !== $payment['credited'] && 'teacher' !== $payment['credited'] ? 'credited' : ($payment['asked'] ? 'asked' : 'ignored');
            if ('pass' === $payment['kind']) {
                ++$this->payments;
                $this->count('way '.$payment['way'].': '.$outcome);
                $this->count('total '.$outcome);
            } else {
                $this->count('odd amount: '.$outcome);
            }
            if ('ignored' === $outcome) {
                $this->ignored[] = $this->describe($id);
            }
        }
    }

    private function enroll(int $students): void
    {
        $teacher = $this->teacher();
        $taken = [];
        while (\count($taken) < $students) {
            $last = $this->pick(self::LAST);
            $family = $this->chance(30) ? 2 : 1;
            $payer = null;
            for ($i = 0; $i < $family; ++$i) {
                $first = $this->pick(self::FIRST);
                if (isset($taken["$first $last"])) {
                    continue;
                }
                $taken["$first $last"] = true;
                if (null === $payer || $this->chance(30)) {
                    $payer = $this->person($first, $last);
                }
                $student = StudentFactory::createOne(['teacher' => $teacher, 'firstName' => $first, 'lastName' => $last]);
                foreach (\array_slice($this->random->shuffleArray(array_keys($this->courses)), 0, $this->chance(15) ? 2 : 1) as $c) {
                    $course = $this->service(CourseRepository::class)->find(Uuid::fromString($this->courses[$c]['id']));
                    $enrollment = EnrollmentFactory::createOne(['course' => $course, 'student' => $student]);
                    $this->seats[] = ['id' => $enrollment->getId()->toRfc4122(), 'first' => $first, 'last' => $last, 'course' => $c, 'payer' => $payer, 'live' => true];
                    if ($this->chance(70)) {
                        $this->service(CreditLedger::class)->grant($teacher, $enrollment->getId(), $this->random->getInt(1, 10));
                    }
                }
            }
        }
    }

    private function lessons(): void
    {
        $weekday = (int) $this->today->format('N');
        $connection = $this->connection();
        foreach ($this->courses as $c => $course) {
            if (!\in_array($weekday, $course['days'], true)) {
                continue;
            }
            $this->clock($this->pick(['17:30', '19:00', '22:50', '23:30']));
            $now = Clock::get()->now()->format('Y-m-d H:i:s');
            $lesson = Uuid::v7()->toBinary();
            $connection->insert('lesson_session', [
                'id' => $lesson, 'course_id' => Uuid::fromString($course['id'])->toBinary(), 'starts_at_utc' => $now, 'ends_at_utc' => $now, 'status' => LessonStatus::Completed->value,
            ]);
            foreach ($this->seats as $s => $seat) {
                if ($seat['course'] !== $c || !$seat['live'] || !$this->chance(88)) {
                    continue;
                }
                if ($this->random->getInt(1, 250) <= 1) {
                    $this->leave($s);
                    continue;
                }
                $student = $connection->fetchOne('SELECT student_id FROM enrollment WHERE id = ?', [Uuid::fromString($seat['id'])->toBinary()]);
                $connection->insert('attendance', [
                    'id' => Uuid::v7()->toBinary(), 'lesson_session_id' => $lesson, 'student_id' => $student, 'status' => AttendanceStatus::Present->value,
                    'source' => AttendanceSource::Teacher->value, 'marked_at' => $now, 'updated_at' => $now,
                ]);
            }
            $balances = $this->service(Balances::class)->forCourse($this->teacher(), Uuid::fromString($course['id']));
            foreach ($this->seats as $s => $seat) {
                if ($seat['course'] !== $c || !$seat['live']) {
                    continue;
                }
                $balance = $balances[$seat['id']]->balance;
                if ($balance <= 0) {
                    $this->show($s);
                } elseif ($balance <= 2 && 'types' === $this->people[$seat['payer']]['way'] && !$this->isUnseen($s) && $this->chance(8)) {
                    // Pays before the code was ever shown.
                    $this->shown[$s] = ['request' => 'early', 'ref' => ''];
                    $this->pay($s, 'early');
                }
            }
        }
    }

    /**
     * The student sees the code after class; a new one makes the family pay.
     */
    private function show(int $s): void
    {
        $offer = $this->service(PassRenewals::class)->offerFor($this->teacher(), Uuid::fromString($this->seats[$s]['id']));
        if (null === $offer || ($this->shown[$s]['request'] ?? '') === $offer->requestId->toRfc4122()) {
            return;
        }
        $request = $this->service(PassRequestRepository::class)->find($offer->requestId) ?? throw new \LogicException();
        $this->shown[$s] = [
            'request' => $offer->requestId->toRfc4122(),
            'ref' => PaymentProfileFactory::QR_IBAN === $this->iban ? References::qrReference($request->getReferenceNumber()) : References::creditorReference($request->getReferenceNumber()),
        ];
        // The payment of last week is still on its way into a file.
        if ($this->isUnseen($s)) {
            return;
        }
        $this->saved[$s] ??= $this->shown[$s]['ref'];
        $dice = $this->random->getInt(1, 1000);
        $seat = Uuid::fromString($this->seats[$s]['id']);
        if ($dice <= 20) {
            $this->service(PassRenewals::class)->settleByHand($this->teacher(), $seat, 'cash');
            $this->count('cash');
        } elseif ($dice <= 40) {
            // "I paid it yesterday": the teacher adds the pass, and the money comes as well.
            $this->service(CreditLedger::class)->grant($this->teacher(), $seat);
            $this->pay($s, 'added by hand');
            $id = (int) array_key_last($this->truth);
            $this->truth[$id]['day'] = $this->day($this->truth[$id]['day'], $this->random->getInt(0, 14));
        } elseif ($dice <= 45) {
            $this->pay($s, 'odd', 2);
        } elseif ($dice <= 50) {
            $this->pay($s, 'odd', 0.5);
            $this->pay($s, 'odd', 0.5);
        } elseif (!$this->join($s)) {
            $this->pay($s, 'pass');
            if ($dice <= 60) {
                $first = $this->truth[(int) array_key_last($this->truth)]['day'];
                $this->pay($s, 'twice');
                $this->truth[(int) array_key_last($this->truth)]['day'] = $this->day($first, $this->random->getInt(0, 6));
            } elseif ($dice <= 80) {
                $id = (int) array_key_last($this->truth);
                $payment = $this->truth[$id];
                $payment['returned'] = $back = $this->day($this->truth[$id]['day'], $this->random->getInt(0, 9));
                if (isset($this->saved[$s]) && $this->chance(20)) {
                    // The bank's text of the return has the wrong one of two references.
                    $payment['returnRef'] = $this->saved[$s];
                }
                $this->truth[$id] = $payment;
                if ($this->chance(40)) {
                    // And the family sends it again.
                    $this->pay($s, 'pass');
                    $id = (int) array_key_last($this->truth);
                    $payment = $this->truth[$id];
                    $payment['day'] = $this->day($back, $this->random->getInt(1, 3));
                    if ($this->chance(30)) {
                        // It goes back once more.
                        $payment['returned'] = $this->day($payment['day'], $this->random->getInt(0, 9));
                    }
                    $this->truth[$id] = $payment;
                }
            }
        }
    }

    /**
     * One transfer for two children instead of two.
     */
    private function join(int $s): bool
    {
        foreach ($this->truth as $id => $payment) {
            $other = $payment['seats'][0] ?? $s;
            if (array_any($this->truth, static fn (array $one): bool => 'twice' === $one['kind'] && !$one['seen'] && $one['seats'] === $payment['seats'])) {
                continue;
            }
            if ('pass' !== $payment['kind'] || 1 !== \count($payment['seats']) || $payment['seen'] || null !== $payment['returned'] || $payment['day'] < $this->today->format('Y-m-d')
                || !\in_array($payment['way'], ['scans', 'types'], true) || $payment['payer'] !== $this->seats[$s]['payer'] || $this->seats[$other]['first'] === $this->seats[$s]['first'] || !$this->chance(60)) {
                continue;
            }
            $a = $this->seats[$other];
            $b = $this->seats[$s];
            $this->truth[$id] = [
                'seats' => [$other, $s],
                'amount' => $payment['amount'] + $this->courses[$b['course']]['price'],
                'ref' => null,
                'way' => 'joins',
                'text' => $this->pick([
                    $this->shown[$other]['ref'].' '.$this->shown[$s]['ref'],
                    $this->shown[$other]['ref'].' + '.$b['first'],
                    $this->courses[$a['course']]['name'].', '.$a['first'].' '.mb_substr($a['last'], 0, 1).'. + '.$b['first'].' '.$this->shown[$other]['ref'],
                    '10er Abo '.$a['first'].' und '.$b['first'].' '.$b['last'],
                    'Abo '.$a['first'].' + '.$b['first'],
                ]),
            ] + $payment;

            return true;
        }

        return false;
    }

    /**
     * A payment of this seat is not in any uploaded file yet.
     */
    private function isUnseen(int $s): bool
    {
        foreach ($this->truth as $payment) {
            if (\in_array($s, $payment['seats'], true) && 'pass' === $payment['kind'] && null === $payment['credited'] && null === $payment['returned'] && !$payment['asked']) {
                return true;
            }
        }

        return false;
    }

    private function pay(int $s, string $kind, float $times = 1): void
    {
        $seat = $this->seats[$s];
        $payer = $this->people[$seat['payer']];
        $way = 'early' === $kind ? 'early' : $payer['way'];
        $text = $this->fill($payer['text'], $seat, $payer);
        $ref = null;
        if (\in_array($way, ['scans', 'saves'], true)) {
            $ref = 'saves' === $way ? $this->saved[$s] : $this->shown[$s]['ref'];
            $text = $this->courses[$seat['course']]['name'].', '.$seat['first'].' '.mb_substr($seat['last'], 0, 1).'.';
            $sibling = $this->sibling($s);
            if (null !== $sibling && isset($this->saved[$sibling]) && $this->chance(6)) {
                // Repeats the last payment, which was for the other child, and only changes the message.
                [$way, $ref, $text] = ['wrong code', $this->saved[$sibling], $this->pick(['Abo ', '', 'für ']).$seat['first'].$this->pick(['', ' '.$seat['last']])];
            }
            if (!str_starts_with($this->iban, 'CH') || $this->chance(15)) {
                // The reference is part of the text; some type it in groups, some make a mistake.
                if ('scans' === $way && $this->chance(8)) {
                    $way = 'typo';
                    $at = $this->random->getInt(8, \strlen($ref) - 1);
                    $ref = $this->chance(50) ? substr_replace($ref, '', $at, 1) : substr_replace($ref, (string) (((int) $ref[$at] + $this->random->getInt(1, 9)) % 10), $at, 1);
                }
                $text = ($this->chance(20) ? References::format($ref) : $ref).' '.$text;
                $ref = null;
            }
        }
        $this->truth[] = [
            'kind' => 'early' === $kind ? 'pass' : $kind,
            'seats' => [$s],
            'amount' => (int) round($this->courses[$seat['course']]['price'] * $times),
            'day' => $this->day($this->today->format('Y-m-d'), $this->random->getInt(0, 6)),
            'payer' => $seat['payer'],
            'text' => $this->broken($text),
            'ref' => $ref,
            'returned' => null,
            'way' => $way,
            'seen' => false,
            'asked' => false,
            'credited' => null,
        ];
    }

    /**
     * Some banks cut the text into lines of a fixed length: a blank inside a word, or none between two.
     */
    private function broken(string $text): string
    {
        $at = mb_strlen($text) < 4 ? null : $this->random->getInt(1, mb_strlen($text) - 2);
        if (null === $at || !$this->chance(15)) {
            return $text;
        }

        return ' ' === mb_substr($text, $at, 1) ? mb_substr($text, 0, $at).mb_substr($text, $at + 1) : mb_substr($text, 0, $at).' '.mb_substr($text, $at);
    }

    private function sibling(int $s): ?int
    {
        foreach ($this->seats as $other => $seat) {
            if ($seat['payer'] === $this->seats[$s]['payer'] && $seat['first'] !== $this->seats[$s]['first']) {
                return $other;
            }
        }

        return null;
    }

    /**
     * Money that is not for a pass, a good part of it with the amount of one.
     */
    private function others(): void
    {
        while ($this->chance(14)) {
            $amount = $this->chance(60) ? $this->courses[$this->random->getInt(0, 3)]['price'] : 100 * $this->random->getInt(10, 900);
            if ([] !== $this->seats && $this->chance(60)) {
                $seat = $this->pick($this->seats);
                $payer = $seat['payer'];
                $text = $this->fill($this->pick(self::OTHER_FAMILY), $seat, $this->people[$payer]);
            } else {
                $payer = $this->person($this->pick(self::STRANGERS), $this->pick(self::LAST), $this->chance(30));
                $text = (string) preg_replace('/\bN\b/', $this->pick(self::STRANGERS), $this->pick(self::OTHER_STRANGER));
                $name = $this->people[$payer]['name'];
                if (\in_array($text, ['Abo', 'Tanzkurs', 'Tanz'], true) && array_any($this->seats, static fn (array $seat): bool => str_contains($name, $seat['first'].' '.$seat['last']))) {
                    // Nobody could tell this from the payment of that student.
                    continue;
                }
            }
            $this->truth[] = [
                'kind' => 'other', 'seats' => [], 'amount' => $amount, 'day' => $this->today->format('Y-m-d'), 'payer' => $payer, 'text' => $text, 'ref' => null,
                'returned' => null, 'way' => 'other', 'seen' => false, 'asked' => false, 'credited' => null,
            ];
        }
    }

    private function upload(): void
    {
        $this->clock($this->pick(['09:00', '21:15', '23:40']));
        $wait = [];
        $due = [];
        foreach ($this->files as [$format, $from, $to, $days]) {
            if ($days > 0) {
                $wait[] = [$format, $from, $to, $days - 1];
            } else {
                $due[] = [$format, $from, $to];
            }
        }
        $this->files = $wait;
        foreach ($this->random->shuffleArray($due) as [$format, $from, $to]) {
            $this->import($format, $from, $to);
            if ($this->chance(8)) {
                $this->import($format, $from, $to);
            }
        }
    }

    private function import(string $format, string $from, string $to): void
    {
        [$bytes, $ids] = $this->render($format, $from, $to);
        if ([] === $ids) {
            return;
        }
        $lines = (new StatementReader())->read($bytes)->lines;
        if (\count($lines) !== \count($ids)) {
            throw new \LogicException(\sprintf('The reader found %d of %d lines: %s', \count($lines), \count($ids), $bytes));
        }
        $byLine = [];
        foreach ($lines as $i => $line) {
            $byLine[Fingerprint::of($line)][] = $ids[$i];
            if ($ids[$i] >= 0) {
                $this->truth[$ids[$i]]['seen'] = true;
            }
        }
        $truth = $byLine;

        $report = $this->service(StatementImports::class)->import($this->teacher(), $bytes);
        $this->count('files');
        $connection = $this->connection();
        $import = $report->importId->toBinary();
        $rows = $connection->fetchAllAssociative('SELECT id, fingerprint, status, basis, reason FROM bank_payment WHERE import_id = ? ORDER BY id', [$import]);
        $told = [];
        foreach ($rows as $row) {
            $fingerprint = (string) $row['fingerprint'];
            $candidates = $byLine[$fingerprint];
            // Two equal lines: the payment for the pass comes before the one by mistake.
            usort($candidates, fn (int $a, int $b): int => [$this->isDone($a), $a] <=> [$this->isDone($b), $b]);
            $id = $candidates[0];
            if (\count($candidates) > 1) {
                $byLine[$fingerprint] = array_values(array_diff($candidates, [$id]));
            }
            if ('credited' === $row['status']) {
                $seats = $connection->fetchFirstColumn('SELECT enrollment_id FROM pass_request WHERE payment_id = ?', [$row['id']]);
                $this->check($id, array_map(static fn (mixed $seat): string => Uuid::fromBinary((string) $seat)->toRfc4122(), $seats), (string) $row['basis'], \in_array(-1 - $id, $ids, true));
            } elseif ($id >= 0) {
                if ('review' === $row['status']) {
                    $payment = $this->truth[$id];
                    $this->truth[$id]['asked'] = true;
                    $this->count('question '.$row['reason'].' for '.$payment['kind']);
                    if ('pass' === $payment['kind'] && null === $payment['returned'] && null === $payment['credited']) {
                        $this->asked[] = $row['reason'].': '.$this->describe($id);
                    }
                }
            } else {
                $told[] = -1 - $id;
            }
        }
        foreach ($ids as $id) {
            if ($id < 0 && null !== $this->truth[-1 - $id]['credited'] && 'told' !== $this->truth[-1 - $id]['returned']) {
                $this->count(\in_array(-1 - $id, $told, true) ? 'return of a credited payment: shown' : 'return of a credited payment: silent');
                $this->truth[-1 - $id]['returned'] = 'told';
            }
        }
        $this->em()->clear();
        $this->answer($import, $truth);
    }

    /**
     * The teacher knows what each payment was for and says so, mostly.
     *
     * @param array<string, list<int>> $truth
     */
    private function answer(string $import, array $truth): void
    {
        $review = $this->service(PaymentReview::class);
        foreach ($this->connection()->fetchAllAssociative("SELECT id, fingerprint FROM bank_payment WHERE status = 'review' AND import_id = ?", [$import]) as $row) {
            if ($this->chance(7)) {
                continue;
            }
            $uuid = Uuid::fromBinary((string) $row['id']);
            $open = array_values(array_filter($truth[(string) $row['fingerprint']], fn (int $id): bool => !$this->isDone($id)));
            $id = $open[0] ?? null;
            if (null === $id || null !== $this->truth[$id]['returned'] || !$this->seats[$this->truth[$id]['seats'][0]]['live'] || \count($this->truth[$id]['seats']) > 1) {
                $review->dismiss($this->teacher(), $uuid);
                continue;
            }
            $review->creditTo($this->teacher(), $uuid, Uuid::fromString($this->seats[$this->truth[$id]['seats'][0]]['id']), 10);
            $this->truth[$id]['credited'] = 'teacher';
            if ($this->chance(3)) {
                // Changes their mind: this money was something else after all.
                $review->undo($this->teacher(), $uuid);
                $review->dismiss($this->teacher(), $uuid);
                $this->truth[$id]['kind'] = 'refused';
                $this->truth[$id]['credited'] = null;
            }
        }
        $this->em()->clear();
    }

    private function isDone(int $id): bool
    {
        return $id < 0 || 'pass' !== $this->truth[$id]['kind'] || null !== $this->truth[$id]['credited'];
    }

    /**
     * @param list<string> $credited enrollment ids
     */
    private function check(int $id, array $credited, string $basis, bool $isReturned): void
    {
        // Two equal transfers of which one was returned: it does not matter which of them counts.
        $twin = $id >= 0 && $isReturned ? $this->twin($id) : null;
        if (null !== $twin) {
            [$id, $isReturned] = [$twin, false];
        }
        if ($id < 0) {
            $id = -1 - $id;
            $problem = 'a returned payment';
        } else {
            $payment = $this->truth[$id];
            $seats = array_map(fn (int $s): string => $this->seats[$s]['id'], $payment['seats']);
            sort($seats);
            sort($credited);
            $problem = match (true) {
                'pass' !== $payment['kind'] => 'not for a pass',
                $seats !== $credited => 'another pass',
                null !== $payment['credited'] => 'again',
                $isReturned => 'returned in the same file',
                default => null,
            };
        }
        if ('not for a pass' === $problem && 'twice' === $this->truth[$id]['kind']) {
            // Of two transfers for one pass it does not matter which one paid for it.
            foreach ($this->truth as $twin => $payment) {
                if ('pass' === $payment['kind'] && null === $payment['credited'] && null === $payment['returned'] && $payment['seats'] === $this->truth[$id]['seats']
                    && abs(strtotime($payment['day']) - strtotime($this->truth[$id]['day'])) <= 6 * 86400) {
                    $this->truth[$twin]['kind'] = 'twice';
                    $this->truth[$id]['kind'] = 'pass';
                    $problem = null;
                    break;
                }
            }
        }
        $this->truth[$id]['credited'] = $basis;
        $this->count('basis '.$basis);
        if (null !== $problem) {
            $given = array_filter($this->seats, static fn (array $seat): bool => \in_array($seat['id'], $credited, true));
            $this->wrong[] = \sprintf('seed %d, %s, by %s, given to %s: %s', $this->seed, $problem, $basis, $this->names(array_keys($given)), $this->describe($id));
        }
    }

    private function twin(int $id): ?int
    {
        $payment = $this->truth[$id];

        return array_find_key($this->truth, static fn (array $other, int $key): bool => $key !== $id && 'pass' === $other['kind'] && null === $other['returned'] && null === $other['credited']
            && [$other['seats'], $other['ref'], $other['text'], $other['amount'], $other['payer']] === [$payment['seats'], $payment['ref'], $payment['text'], $payment['amount'], $payment['payer']]
            && abs((int) (new \DateTimeImmutable($payment['day']))->diff(new \DateTimeImmutable($other['day']))->format('%r%a')) <= 14);
    }

    /**
     * The passes in the ledger that a payment paid are exactly the payments credited.
     */
    private function balances(): void
    {
        $grants = (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM credit_grant g INNER JOIN pass_request r ON r.credit_grant_id = g.id INNER JOIN bank_payment p ON p.id = r.payment_id WHERE g.voided_at IS NULL AND p.teacher_id = ?',
            [Uuid::fromString($this->teacherId)->toBinary()],
        );
        $known = 0;
        foreach ($this->truth as $payment) {
            $known += null === $payment['credited'] ? 0 : max(1, 'teacher' === $payment['credited'] ? 1 : \count($payment['seats']));
        }
        if ($grants !== $known) {
            $this->wrong[] = \sprintf('seed %d: %d passes in the ledger for %d paid', $this->seed, $grants, $known);
        }
    }

    private function describe(int $id): string
    {
        $payment = $this->truth[$id];

        return \sprintf(
            '%s %d "%s" from "%s" %s; really %s (%s) for %s, returned %s',
            $payment['day'], $payment['amount'], $payment['text'], $this->people[$payment['payer']]['name'], $payment['ref'] ?? 'no reference',
            $payment['kind'], $payment['way'], $this->names($payment['seats']), $payment['returned'] ?? 'no',
        );
    }

    /**
     * @param list<int> $seats
     */
    private function names(array $seats): string
    {
        return implode(' + ', array_map(fn (int $s): string => $this->seats[$s]['first'].' '.$this->seats[$s]['last'].' in '.$this->courses[$this->seats[$s]['course']]['name'], $seats));
    }

    /**
     * @return array{string, list<int>} the file and what each of its lines is: the payment, or -1 - payment for its return
     */
    private function render(string $format, string $from, string $to): array
    {
        $rows = [];
        foreach ($this->truth as $id => $payment) {
            $rows[] = [$this->booked($format, $payment['day'], $id), $id, false];
            if (null !== $payment['returned'] && 'told' !== $payment['returned']) {
                $rows[] = [$this->booked($format, $payment['returned'], $id), $id, true];
            }
        }
        $rows = array_values(array_filter($rows, static fn (array $row): bool => $row[0] >= $from && $row[0] <= $to));
        usort($rows, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $ids = [];
        $out = '';
        foreach ($rows as [$day, $id, $isReturn]) {
            $payment = $this->truth[$id];
            $person = $this->people[$payment['payer']];
            $name = $this->printed($person['name'], $person['bank'] + (str_starts_with($format, 'csv') ? 1 : 0));
            $amount = \sprintf('%d.%02d', intdiv($payment['amount'], 100), $payment['amount'] % 100);
            $signed = ($isReturn ? '-' : '').$amount;
            $text = $payment['text'];
            $ref = $payment['ref'];
            if ($isReturn && isset($payment['returnRef'])) {
                [$ref, $text] = [null, 'Rückgabe '.$payment['returnRef']];
            }
            $whole = trim($text.' '.$ref);
            $kind = self::BANK_WORDS[($person['bank'] + $id) % \count(self::BANK_WORDS)];
            $date = implode('.', array_reverse(explode('-', $day)));
            $ids[] = $isReturn ? -1 - $id : $id;
            $out .= match ($format) {
                'csv-iban' => implode(';', [$date, $isReturn && $id % 2 ? 'Storno' : $kind, $name, $person['iban'], '"'.($isReturn && 0 === $id % 2 ? 'Retoure ' : '').$whole.'"', $signed, $this->currency])."\n",
                'csv-text' => implode(';', [
                    $date, '"'.($isReturn ? 'Rückbuchung ' : '').$kind.', '.$name.', '.$person['street'].', 8000 Zürich, '.mb_substr(trim($ref.' '.$text), 0, 70).'"', $signed,
                ])."\n",
                'csv-short' => implode(';', [$date, $isReturn ? 'Rückweisung' : $kind, '"'.$name.', '.$person['street'].', 8000 Zürich"', '"'.$whole.'"', substr($this->bankId($id, $isReturn), 0, 12), $signed])."\n",
                default => $this->entry($format, $day, $id, $isReturn, $name, $person, $amount, $text, $ref, $kind),
            };
        }

        return [match ($format) {
            'csv-iban' => "Buchungsdatum;Buchungstext;Auftraggeber;IBAN Auftraggeber;Verwendungszweck;Betrag;Währung\n".$out,
            'csv-text' => 'Datum;Text;Betrag '.$this->currency."\n".$out,
            'csv-short' => 'Datum;Buchungstext;Auftraggeber;Zahlungszweck;ZKB-Referenz;Betrag '.$this->currency."\n".$out,
            '053' => '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt><Stmt><Acct><Id><IBAN>'.$this->iban.'</IBAN></Id></Acct>'.$out.'</Stmt></BkToCstmrStmt></Document>',
            default => '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.054.001.04"><BkToCstmrDbtCdtNtfctn><Ntfctn><Acct><Id><IBAN>'.$this->iban.'</IBAN></Id></Acct>'.$out.'</Ntfctn></BkToCstmrDbtCdtNtfctn></Document>',
        }, $ids];
    }

    /**
     * @param Person $person
     */
    private function entry(string $format, string $day, int $id, bool $isReturn, string $name, array $person, string $amount, string $text, ?string $ref, string $kind): string
    {
        $x = static fn (string $value): string => htmlspecialchars($value, \ENT_XML1);
        $money = '<Amt Ccy="'.$this->currency.'">'.$amount.'</Amt><CdtDbtInd>'.($isReturn ? 'DBIT' : 'CRDT').'</CdtDbtInd>';
        $isNew = '053' === $format;
        $party = '<Nm>'.$x($name).'</Nm>';
        $remittance = ('' === $text ? '' : '<Ustrd>'.$x(mb_substr($text, 0, 140)).'</Ustrd>')
            .(null === $ref ? '' : '<Strd><CdtrRefInf><Tp><CdOrPrtry><Cd>SCOR</Cd></CdOrPrtry></Tp><Ref>'.$ref.'</Ref></CdtrRefInf></Strd>');
        $information = match ($person['bank'] % 3) {
            0 => $kind,
            1 => $kind.' '.$person['iban'].' ABSENDER: '.$x($name).' '.$x($person['street']).' 8000 Zürich',
            default => '',
        };

        return '<Ntry>'.$money.($isReturn ? '<RvslInd>true</RvslInd>' : '').'<Sts>'.($isNew ? '<Cd>BOOK</Cd>' : 'BOOK').'</Sts><BookgDt><Dt>'.$day.'</Dt></BookgDt>'
            .'<AcctSvcrRef>'.($isNew ? $this->bankId($id, $isReturn) : 'N'.$id.($isReturn ? 'R' : '')).'</AcctSvcrRef>'
            .'<NtryDtls><TxDtls>'.$money.'<RltdPties><Dbtr>'.($isNew ? '<Pty>'.$party.'</Pty>' : $party).'</Dbtr><DbtrAcct><Id><IBAN>'.$person['iban'].'</IBAN></Id></DbtrAcct></RltdPties>'
            .('' === $remittance ? '' : '<RmtInf>'.$remittance.'</RmtInf>').'</TxDtls></NtryDtls>'
            .('' === $information || !$isNew ? '' : '<AddtlNtryInf>'.$information.'</AddtlNtryInf>').'</Ntry>';
    }

    private function bankId(int $id, bool $isReturn): string
    {
        return \sprintf('Z%s%010d-0001', $isReturn ? 'R' : 'C', $id * 7919);
    }

    /**
     * The day a kind of file gives: a notification knows the day itself, a statement the next working day.
     */
    private function booked(string $format, string $day, int $id): string
    {
        $date = new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
        if ('054' !== $format && $date->format('N') >= 6) {
            $date = $date->modify('next monday');
        }

        return $date->modify('csv-text' === $format && 0 === $id % 7 ? '+1 day' : '+0 day')->format('Y-m-d');
    }

    /**
     * A name as banks print it.
     */
    private function printed(string $name, int $bank): string
    {
        return match ($bank % 4) {
            0 => $name,
            1 => strtr($name, ['ü' => 'ue', 'ö' => 'oe', 'ä' => 'ae', 'é' => 'e', 'ç' => 'c']),
            2 => mb_strtoupper(strtr($name, ['ü' => 'u', 'ö' => 'o', 'ä' => 'a', 'é' => 'e', 'ç' => 'c'])),
            default => mb_strtoupper($name),
        };
    }

    /**
     * Whoever pays for a student: the student, a parent, a couple, somebody with another name.
     */
    private function person(string $first, string $last, bool $isCouple = false): int
    {
        $other = $this->pick(['Beat', 'Ursula', 'Karin', 'Reto']);
        $name = match (true) {
            $isCouple => $this->pick(self::FIRST).' '.$last.' und '.$first.' '.$this->pick(self::LAST),
            $this->chance(45) => $first.' '.$last,
            $this->chance(55) => $other.' '.$last,
            $this->chance(30) => $last.' '.$other.' und '.$first,
            default => $this->pick([$first.' '.$last.' u. '.$other.' '.$last, $other.' '.$this->pick(self::LAST), $other.' '.$this->pick(self::LAST)]),
        };
        $dice = $this->random->getInt(1, 100);
        $this->people[] = [
            'name' => $name,
            'iban' => self::iban(\count($this->people) + 1),
            'way' => $dice <= 74 ? 'scans' : ($dice <= 86 ? 'saves' : 'types'),
            'text' => $this->pick(self::TEXTS),
            'bank' => $this->random->getInt(0, 11),
            'street' => $this->pick(['Lindenweg 4', 'Hauptstrasse 12a', 'Rue du Lac 3', 'Im Feld 7']),
        ];

        return \count($this->people) - 1;
    }

    /**
     * @param Seat   $seat
     * @param Person $payer
     */
    private function fill(string $text, array $seat, array $payer): string
    {
        return (string) preg_replace_callback('/\b[FLCPN]\b/', fn (array $m): string => match ($m[0]) {
            'F' => $seat['first'],
            'L' => $seat['last'],
            'C' => $this->courses[$seat['course']]['name'],
            'P' => explode(' ', $payer['name'])[0],
            default => $this->pick(self::STRANGERS),
        }, $text);
    }

    private function leave(int $s): void
    {
        $enrollment = $this->service(EnrollmentRepository::class)->find(Uuid::fromString($this->seats[$s]['id']));
        $enrollment?->leave(Clock::get()->now());
        $this->em()->flush();
        $this->seats[$s]['live'] = false;
    }

    private function setPrice(int $c, int $amount): void
    {
        $this->service(PaymentSettings::class)->setCoursePrice($this->teacher(), Uuid::fromString($this->courses[$c]['id']), 10, $amount);
        $this->courses[$c]['price'] = $amount;
    }

    private function clock(string $time): void
    {
        Clock::set(new MockClock($this->today->format('Y-m-d').' '.$time, 'UTC'));
    }

    private function teacher(): Teacher
    {
        return $this->em()->find(Teacher::class, Uuid::fromString($this->teacherId)) ?? throw new \LogicException();
    }

    private function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->service(Connection::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = $this->container->get($class);

        return $service instanceof $class ? $service : throw new \LogicException($class);
    }

    private function day(string $day, int $later): string
    {
        return (new \DateTimeImmutable($day, new \DateTimeZone('UTC')))->modify("+$later days")->format('Y-m-d');
    }

    private function count(string $what): void
    {
        $this->counts[$what] = ($this->counts[$what] ?? 0) + 1;
    }

    private function chance(int $percent): bool
    {
        return $this->random->getInt(1, 100) <= $percent;
    }

    /**
     * @template T
     *
     * @param non-empty-list<T> $of
     *
     * @return T
     */
    private function pick(array $of): mixed
    {
        return $of[$this->random->getInt(0, \count($of) - 1)];
    }

    private static function iban(int $n): string
    {
        $account = \sprintf('00762%012d', $n);
        $check = 98 - (int) bcmod($account.'121700', '97');

        return 'CH'.str_pad((string) $check, 2, '0', \STR_PAD_LEFT).$account;
    }
}
