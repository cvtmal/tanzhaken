<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

/**
 * The text or the payer's name of a statement line as words.
 */
final readonly class Phrase
{
    /** @var list<string> as Words::of() */
    public array $words;
    /** @var list<string> as Words::spelled() */
    public array $spelled;
    /** @var list<list<string>> the persons of a joint account, each as Words::spelled() */
    private array $parts;

    /**
     * @param self|null $payer whose name is taken out of the text: many banks print it there once more, which
     *                         says nothing about whom the payment is for
     */
    public function __construct(?string $raw, ?self $payer = null)
    {
        $raw = Words::withoutAddress($raw ?? '');
        $words = Words::of($raw);
        $spelled = Words::spelled($raw);
        $length = null === $payer ? 0 : \count($payer->words);
        for ($i = 0; $length > 1 && $i <= \count($words) - $length;) {
            if (\array_slice($words, $i, $length) === $payer->words) {
                array_splice($words, $i, $length);
                array_splice($spelled, $i, $length);
            } else {
                ++$i;
            }
        }
        $this->words = $words;
        $this->spelled = $spelled;
        $parts = preg_split('/[,;\/&+]|(?<!\pL)(?:und|and|et|oder|ou|od|u|o|e)(?!\pL)\.?/iu', $raw);
        $this->parts = array_values(array_filter(array_map(Words::spelled(...), false === $parts ? [] : $parts)));
    }

    /**
     * @param list<list<string>> $name each word with its spellings
     */
    public function has(array $name): bool
    {
        return self::covers($this->spelled, $name);
    }

    /**
     * The words of the name side by side, in this order.
     *
     * @param list<list<string>> $name
     */
    public function hasInRow(array $name): bool
    {
        return self::isInRow($this->spelled, $name);
    }

    /**
     * @param list<string> $words as Words::of()
     */
    public function hasWordsInRow(array $words): bool
    {
        return self::isInRow($this->words, array_map(static fn (string $word): array => [$word], $words));
    }

    /**
     * Whether this payer is the person with these names: "Müller Anna", "Anna Maria Müller", "Müller Peter
     * und Anna", "Anna Rossi-Müller"; but not "Anna Rossi und Peter Müller".
     *
     * @param list<list<string>> $firstNames
     * @param list<list<string>> $lastName
     */
    public function isPerson(array $firstNames, array $lastName): bool
    {
        $first = \array_slice($firstNames, 0, 1);
        $isAlone = false;
        $hasFamily = false;
        foreach ($this->parts as $part) {
            $hasFirst = self::covers($part, $first);
            $hasLast = self::covers($part, $lastName);
            if ($hasFirst && $hasLast) {
                return \count(self::others($part, [...$firstNames, ...$lastName])) <= 1;
            }
            $isAlone = $isAlone || ($hasFirst && [] === self::others($part, $firstNames));
            $hasFamily = $hasFamily || $hasLast;
        }

        return $isAlone && $hasFamily;
    }

    /**
     * @param list<string>       $words
     * @param list<list<string>> $name
     */
    private static function covers(array $words, array $name): bool
    {
        return [] !== $name && array_all($name, static fn (array $spellings): bool => [] !== array_intersect($spellings, $words));
    }

    /**
     * @param list<string>       $words
     * @param list<list<string>> $name
     */
    private static function isInRow(array $words, array $name): bool
    {
        for ($i = 0; [] !== $name && $i <= \count($words) - \count($name); ++$i) {
            if (array_all($name, static fn (array $spellings, int $j): bool => \in_array($words[$i + $j], $spellings, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string>       $words
     * @param list<list<string>> $name
     *
     * @return list<string> the words that are neither part of the name nor a title or an initial
     */
    private static function others(array $words, array $name): array
    {
        return array_values(array_diff(
            array_filter($words, static fn (string $word): bool => mb_strlen($word) > 1 && !\in_array($word, ['dr', 'prof', 'herr', 'frau', 'med', 'dipl', 'ing'], true)),
            ...$name,
        ));
    }
}
