<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Service\Code\References;
use App\Payments\Service\Statement\StatementLine;

/**
 * What a line of a file and a stored payment have in common, to tell whether they are the same money.
 */
final class Movement
{
    /** @var list<string>|null our reference numbers */
    private ?array $numbers;
    /** @var list<string>|null who paid, or who got it back */
    private ?array $payer = null;
    /** @var list<string>|null our references and what the text says besides the payer, addresses and the bank's own words */
    private ?array $says = null;

    /**
     * @param list<string>|null $numbers when known already
     */
    private function __construct(
        public readonly \DateTimeImmutable $day,
        public readonly int $amount,
        public readonly string $currency,
        private readonly ?string $payerName,
        private readonly ?string $payerIban,
        private readonly string $text,
        private readonly ?string $bankId,
        ?array $numbers = null,
    ) {
        $this->numbers = $numbers;
    }

    public static function ofLine(StatementLine $line): self
    {
        return new self($line->bookedOn, $line->amount, $line->currency, $line->payerName, $line->payerIban, $line->text, $line->bankReference, PaymentMatcher::numbers($line));
    }

    public static function ofPayment(KnownPayment $payment): self
    {
        return new self($payment->bookedOn, $payment->amount, $payment->currency, $payment->payerName, $payment->payerIban, $payment->text, $payment->bankReference);
    }

    /**
     * @return list<string>
     */
    public function numbers(): array
    {
        return $this->numbers ??= References::find($this->text);
    }

    /**
     * @return list<string>
     */
    private function payer(): array
    {
        // "Anna Müller, Im Feld 7, 8000 Zürich"
        return $this->payer ??= Words::of(Words::withoutAddress((string) preg_replace('/[,;][^,;]*\d.*$/su', '', $this->payerName ?? '')));
    }

    /**
     * @return list<string>
     */
    private function says(): array
    {
        return $this->says ??= [...$this->numbers(), ...array_values(array_unique(array_diff(Words::meaning(Words::of(Words::withoutAddress($this->text))), $this->payer())))];
    }

    public function daysTo(self $other): int
    {
        return (int) $this->day->diff($other->day)->format('%r%a');
    }

    /**
     * One export prints a shorter form of the bank's id than another.
     */
    public function hasIdOf(self $other): bool
    {
        [$short, $long] = \strlen($this->bankId ?? '') <= \strlen($other->bankId ?? '') ? [$this->bankId ?? '', $other->bankId ?? ''] : [$other->bankId ?? '', $this->bankId ?? ''];

        return \strlen($short) >= 8 && (str_starts_with($long, $short) || str_ends_with($long, $short));
    }

    /**
     * Same account or same name, where one may have more than the other ("Anna Müller, Zürich").
     */
    public function hasPayerOf(self $other): bool
    {
        return (null !== $this->payerIban && $this->payerIban === $other->payerIban)
            || Words::contains($this->payer(), $other->payer()) || Words::contains($other->payer(), $this->payer());
    }

    public function hasNoPayer(): bool
    {
        return null === $this->payerIban && [] === $this->payer();
    }

    /**
     * No name, or only one word as "Bank".
     */
    public function isOfNobody(): bool
    {
        return null === $this->payerIban && \count($this->payer()) < 2;
    }

    public function sharesNameWith(self $other): bool
    {
        return [] !== array_intersect($this->payer(), $other->payer());
    }

    public function saysNothing(): bool
    {
        return null === $this->payerIban && '' === trim($this->payerName.$this->text);
    }

    /**
     * The payer of the other one is in this text: some banks have no field for it.
     */
    public function mentionsPayerOf(self $other): bool
    {
        return \count($other->payer()) > 1 && Words::contains(Words::of($this->text), $other->payer());
    }

    /**
     * Both have our references, and not the same: two payments.
     */
    public function contradicts(self $other): bool
    {
        return [] !== $this->numbers() && [] !== $other->numbers() && [] === array_intersect($this->numbers(), $other->numbers());
    }

    public function sharesReferenceWith(self $other): bool
    {
        return [] !== array_intersect($this->numbers(), $other->numbers());
    }

    /**
     * One text has every word of the other; its last word may be cut.
     */
    public function saysTheSameAs(self $other): bool
    {
        return self::isPartOf($this->says(), $other->says()) || self::isPartOf($other->says(), $this->says());
    }

    public function saysExactly(self $other): bool
    {
        return [] !== $this->says() && [] === array_diff($this->says(), $other->says()) && [] === array_diff($other->says(), $this->says());
    }

    /**
     * How many words of this one the other one lacks: "Sofia Peter, Tango Hans Peter" has all of "Tango Sofia", but not
     * the other way round.
     */
    public function countWordsMissingIn(self $other): int
    {
        return \count(array_diff([...$this->says(), ...$this->payer()], $other->says(), $other->payer()));
    }

    /**
     * Only one of the two says what the money is for.
     */
    public function saysMoreOrLessThan(self $other): bool
    {
        return ([] === $this->says()) !== ([] === $other->says());
    }

    /**
     * Both say what the money is for, and it is not the same.
     */
    public function saysSomethingElseThan(self $other): bool
    {
        return [] !== $this->says() && [] !== $other->says() && !$this->saysTheSameAs($other);
    }

    /**
     * This text has every word and number of the other one.
     */
    public function repeats(self $other): bool
    {
        return Words::contains(Words::of($this->text), Words::of($other->text));
    }

    /**
     * @param list<string> $some
     * @param list<string> $all
     */
    private static function isPartOf(array $some, array $all): bool
    {
        $missing = array_values(array_diff($some, $all));

        return [] === $missing || (1 === \count($missing) && $missing[0] === $some[\count($some) - 1]
            && array_any($all, static fn (string $word): bool => str_starts_with($word, $missing[0])));
    }
}
