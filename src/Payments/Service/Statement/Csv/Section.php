<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Service\Statement\StateText;

/**
 * The titles between the rows of a file: "Vorgemerkte Umsätze" holds for every row until another title.
 */
final class Section
{
    /** The rows here are not booked. */
    public bool $isOpen = false;

    /** What a title between the rows says, as "Eurokonto EUR". */
    public ?string $currency = null;

    /** @var list<list<string>> the rows since the last booking */
    public array $above = [];

    /** Some of the rows here may not be booked. */
    public bool $isMixed = false;

    private bool $isInTable = false;
    private bool $hasTitle = false;
    private bool $isAfterBooking = false;

    /**
     * @param list<string> $row
     */
    public function read(array $row): void
    {
        $cells = array_values(array_filter($row, static fn (string $cell): bool => '' !== $cell));
        if (array_any($row, Dates::looksLikeDate(...)) && \count($cells) > 2) {
            $this->above = [];
            $this->isAfterBooking = true;

            return;
        }
        if ([] === $cells) {
            $this->isAfterBooking = false;

            return;
        }
        $this->above[] = $row;
        // "offen;Anna;180.00" is a booking, and below one, a single cell that is not the first one is more of its text.
        if (($this->isInTable && \count($cells) > 2) || ($this->isAfterBooking && (2 === \count($cells) || '' === $row[0]) && !StateText::isOpenList($cells[0]))) {
            return;
        }
        // Between the rows a title may have the number or the sum of those below it beside it.
        [$isBooked, $isMixed] = StateText::title($this->isInTable ? $cells[0] : implode(';', $cells));
        if (null !== $isBooked || $isMixed) {
            $this->isOpen = false === $isBooked;
            $this->isMixed = $isMixed;
            $this->hasTitle = true;
        }
        if (1 === \count($cells)) {
            $named = Currency::namedIn($cells[0]);
            $this->currency = Currency::find($cells[0]) ?? (1 === \count($named) ? $named[0] : $this->currency);
        }
    }

    public function startTable(): void
    {
        $this->currency = null;
        $this->isInTable = true;
        $this->isAfterBooking = false;
        if ($this->isOpen && !$this->hasTitle) {
            // A second table after one that was not booked, and nothing says what it is.
            $this->isOpen = false;
            $this->isMixed = true;
        }
        $this->hasTitle = false;
    }
}
