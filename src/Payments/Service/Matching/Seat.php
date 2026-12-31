<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Entity\PassRequestStatus;

/**
 * One enrollment (a student in a course) with its price and its requests, for the matcher.
 */
final class Seat
{
    /** With so few lessons left somebody may pay for the next pass before being asked. */
    private const SOON = 2;
    private const PARTICLES = ['von', 'van', 'vom', 'zu', 'de', 'da', 'do', 'dos', 'di', 'del', 'della', 'du', 'la', 'le', 'der', 'den', 'el', 'al', 'ben', 'ter', 'am'];

    /** @var list<list<string>> each word with its spellings */
    public readonly array $firstNames;
    /** @var list<list<string>> each word with its spellings */
    public readonly array $lastName;
    /** @var list<string> first and family name as Words::of() */
    public readonly array $nameWords;
    /** @var list<string> the words that say which course it is */
    public readonly array $courseWords;
    /** @var list<string> the whole name of the course as Words::of() */
    public readonly array $courseName;

    /**
     * @param string                  $id          enrollment id (RFC 4122)
     * @param bool                    $live        enrollment, course and student are active
     * @param bool                    $owes        no lessons left
     * @param int                     $price       cents of the next pass today
     * @param list<RequestFacts>      $requests    oldest first
     * @param int                     $lessons     lessons of the next pass today
     * @param int|null                $lessonsLeft null when not known
     * @param \DateTimeImmutable|null $usedUpOn    the day the last paid lesson was used, for a seat that owes; teacher's timezone, midnight UTC
     * @param \DateTimeImmutable|null $lastAddedOn the day the last pass was added, by hand or paid; null when there was none
     */
    public function __construct(
        public readonly string $id,
        public readonly string $studentId,
        string $firstName,
        string $lastName,
        string $courseName,
        public readonly bool $live,
        public bool $owes,
        public readonly int $price,
        public readonly string $currency,
        public array $requests = [],
        public readonly int $lessons = 10,
        public ?int $lessonsLeft = null,
        public ?\DateTimeImmutable $usedUpOn = null,
        public ?\DateTimeImmutable $lastAddedOn = null,
    ) {
        $this->firstNames = array_map(Words::spellings(...), self::split($firstName));
        $this->lastName = array_map(Words::spellings(...), self::split($lastName));
        $this->nameWords = [...Words::of($firstName), ...Words::of($lastName)];
        $this->courseName = Words::of($courseName);
        $this->courseWords = Words::special($this->courseName);
    }

    public function open(): ?RequestFacts
    {
        return array_find($this->requests, static fn (RequestFacts $request): bool => PassRequestStatus::Open === $request->status);
    }

    /**
     * Whether a payment could be for this seat now: asked for, used up, or nearly.
     */
    public function isDue(): bool
    {
        return $this->live && (null !== $this->open() || $this->owes || (null !== $this->lessonsLeft && $this->lessonsLeft <= self::SOON));
    }

    /**
     * Also for a course the student left since: they may have paid before that.
     */
    public function isDueWithin(int $lessons): bool
    {
        return null !== $this->lessonsLeft && $this->lessonsLeft <= $lessons;
    }

    /**
     * "von" and "da" do not make a family.
     */
    public function sharesFamilyName(self $other): bool
    {
        return array_any($this->lastName, static fn (array $word): bool => !\in_array($word[0], self::PARTICLES, true)
            && array_any($other->lastName, static fn (array $theirs): bool => [] !== array_intersect($word, $theirs)));
    }

    /**
     * Whether this first name is only a part of the other one: "Peter" of "Hans Peter".
     */
    public function isPartOfName(self $other): bool
    {
        return \count($this->firstNames) < \count($other->firstNames)
            && array_all($this->firstNames, static fn (array $word): bool => \in_array($word, $other->firstNames, true));
    }

    /**
     * A pass was added while a file is read.
     */
    public function addLessons(int $lessons, \DateTimeImmutable $day): void
    {
        $this->lessonsLeft = null === $this->lessonsLeft ? null : $this->lessonsLeft + $lessons;
        $this->owes = null !== $this->lessonsLeft && $this->lessonsLeft <= 0;
        $this->usedUpOn = null;
        $this->lastAddedOn = max($this->lastAddedOn, $day);
    }

    /**
     * @return list<string>
     */
    private static function split(string $name): array
    {
        return preg_split('/[^\p{L}\p{M}\p{N}]+/u', $name, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
