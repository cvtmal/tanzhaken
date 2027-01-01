<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Service\Code\References;

/**
 * Everything the matcher may know about one teacher: the seats, and which account paid for which
 * student before.
 */
final class Book
{
    /** @var array<string, Seat> */
    private array $seatsByNumber = [];
    /** @var array<string, RequestFacts> */
    private array $requestsByNumber = [];
    /** @var array<string, list<string>> the numbers of the requests a stored payment paid, by its id */
    private array $numbersByPayment = [];
    /** @var array<string, array<int, true>> positions of the seats by each word of their students' names */
    private array $seatsByWord = [];
    /** @var array<string, list<Seat>>|null by amount and currency of the pass each could pay now */
    private ?array $seatsByPrice = null;
    /** @var array<string, Seat> */
    private array $coursesByName = [];
    /** @var array<string, Seat> */
    private array $seatsById = [];
    /** @var array<string, true>|null every word of a name or a course */
    private ?array $words = null;

    /**
     * @param list<Seat>                                  $seats
     * @param array<string, array<string, list<?string>>> $payers         payer IBAN => ids of the seats it was credited to => names of that payer
     * @param array<string, true>                         $waiting        seat ids for which a payment already waits in the review list
     * @param bool                                        $accountMatches false when the file is of another account than the one on the codes
     * @param list<string>                                $ownWords       the teacher's own names: people write whom they pay
     */
    public function __construct(
        public readonly array $seats,
        public array $payers = [],
        public array $waiting = [],
        public bool $accountMatches = true,
        public readonly array $ownWords = [],
    ) {
        foreach ($seats as $i => $seat) {
            $this->seatsById[$seat->id] = $seat;
            $this->coursesByName[implode(' ', $seat->courseName)] ??= $seat;
            foreach (array_merge([], ...$seat->firstNames, ...$seat->lastName) as $word) {
                $this->seatsByWord[$word][$i] = true;
            }
            foreach ($seat->requests as $request) {
                $this->index($seat, $request);
            }
        }
    }

    /**
     * @return array{Seat, RequestFacts}|null
     */
    public function byNumber(string $number): ?array
    {
        return isset($this->requestsByNumber[$number]) ? [$this->seatsByNumber[$number], $this->requestsByNumber[$number]] : null;
    }

    /**
     * The requests whose reference the text has with one mistake.
     *
     * @return list<array{Seat, RequestFacts}>
     */
    public function nearlyNamed(string $text): array
    {
        $found = [];
        foreach (References::almost($text, array_map(strval(...), array_keys($this->requestsByNumber))) as $number) {
            $found[] = [$this->seatsByNumber[$number], $this->requestsByNumber[$number]];
        }

        return $found;
    }

    /**
     * The seats a stored payment paid for.
     *
     * @return list<Seat>
     */
    public function paidBy(string $paymentId): array
    {
        return array_map(fn (string $number): Seat => $this->seatsByNumber[$number], $this->numbersByPayment[$paymentId] ?? []);
    }

    public function seat(string $id): ?Seat
    {
        return $this->seatsById[$id] ?? null;
    }

    /**
     * The seats whose student has a name with a word of one of these phrases, in the order of the book: all
     * others are not named, and a file has thousands of lines about nobody here.
     *
     * @return list<Seat>
     */
    public function mentioned(Phrase ...$phrases): array
    {
        $found = [];
        foreach ($phrases as $phrase) {
            foreach ($phrase->spelled as $word) {
                $found += $this->seatsByWord[$word] ?? [];
            }
        }
        ksort($found);

        return array_map(fn (int $i): Seat => $this->seats[$i], array_keys($found));
    }

    /**
     * The text with the names and courses whole that a bank broke at the end of its line ("Luka s"), and apart
     * from the word before that it lost the blank to ("fürLukas"). Only good to find what speaks against a
     * credit: "Tim O." may become Timo.
     */
    public function mended(string $text): string
    {
        $this->words ??= array_fill_keys([...array_map(strval(...), array_keys($this->seatsByWord)), ...array_merge([], ...array_column($this->courses(), 'courseWords'))], true);
        $isOurs = fn (string $word): bool => array_any([...Words::spellings($word), ...Words::of($word)], fn (string $spelling): bool => isset($this->words[$spelling]));

        // Up to three pieces, each only letters: "Lu ka s".
        $pieces = preg_split('/(?<=\pL)\s+(?=\pL)/u', $text) ?: [];
        $whole = array_shift($pieces) ?? '';
        while ([] !== $pieces) {
            $glue = ' ';
            $next = array_shift($pieces);
            $start = 1 === preg_match('/\pL+$/u', $whole, $match) ? $match[0] : '';
            $end = 1 === preg_match('/^\pL+/u', $next, $match) ? $match[0] : '';
            if ($isOurs($start.$end) || (mb_strlen($start.$end) > 4 && Words::isKnown(Words::of($start.$end)[0] ?? ''))) {
                $glue = '';
            } elseif ($end === $next && 1 === preg_match('/^\pL+/u', $pieces[0] ?? '', $match) && $isOurs($start.$end.$match[0])) {
                $glue = '';
                $next .= array_shift($pieces);
            }
            $whole .= $glue.$next;
        }

        return (string) preg_replace_callback('/\pL{5,}/u', static function (array $match) use ($isOurs): string {
            $word = $match[0];
            if ($isOurs($word) || Words::isKnown(Words::of($word)[0] ?? '')) {
                return $word;
            }
            for ($i = 2; $i <= mb_strlen($word) - 2; ++$i) {
                $parts = [mb_substr($word, 0, $i), mb_substr($word, $i)];
                $ours = array_map($isOurs, $parts);
                $known = array_map(static fn (string $part): bool => mb_strlen($part) > 2 && Words::isKnown(Words::of($part)[0] ?? ''), $parts);
                if (($ours[0] && ($ours[1] || $known[1])) || ($ours[1] && $known[0])) {
                    return implode(' ', $parts);
                }
            }

            return $word;
        }, $whole);
    }

    /**
     * The seats, left ones too, whose next pass costs exactly this.
     *
     * @return list<Seat>
     */
    public function costing(int $amount, string $currency): array
    {
        if (null === $this->seatsByPrice) {
            $this->seatsByPrice = [];
            foreach ($this->seats as $seat) {
                $this->seatsByPrice[($seat->open()->amount ?? $seat->price).$seat->currency][] = $seat;
            }
        }

        return $this->seatsByPrice[$amount.$currency] ?? [];
    }

    /**
     * After a pass was paid.
     */
    public function seatsChanged(): void
    {
        $this->seatsByPrice = null;
    }

    /**
     * One seat of each course.
     *
     * @return list<Seat>
     */
    public function courses(): array
    {
        return array_values($this->coursesByName);
    }

    public function add(Seat $seat, RequestFacts $request): void
    {
        $seat->requests[] = $request;
        $this->index($seat, $request);
    }

    /**
     * A line of the file is this stored payment; another line with the same reference is a new one.
     */
    public function accountFor(string $paymentId): void
    {
        foreach ($this->numbersByPayment[$paymentId] ?? [] as $number) {
            $this->requestsByNumber[$number]->isAccountedFor = true;
        }
    }

    private function index(Seat $seat, RequestFacts $request): void
    {
        $this->seatsByNumber[$request->number] = $seat;
        $this->requestsByNumber[$request->number] = $request;
        if (null !== $request->paymentId) {
            $this->numbersByPayment[$request->paymentId][] = $request->number;
        }
    }
}
