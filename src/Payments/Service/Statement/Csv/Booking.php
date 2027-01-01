<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

/**
 * One booking of a table while its rows are read: later rows may add text or the payments of a batch.
 */
final class Booking
{
    /** @var list<string> */
    public array $texts = [];

    /** @var list<array{amount: ?int, currency: ?string, name: ?string, iban: ?string, text: string, bankReference: ?string}> */
    public array $details = [];

    /** @var list<array{list<string>, list<string>}> further rows without an amount where one is expected, and their texts */
    public array $rows = [];

    public ?string $name = null;
    public ?string $iban = null;
    public ?string $bankReference = null;
    public bool $isReversal = false;

    /** The row may be about money that is not there; true when it says so, false when it only looks unlike the others. */
    public ?bool $doubt = null;

    /** The account it was booked on, when the row or its table says it. */
    public ?string $account = null;

    /** Further rows added to its text. */
    public bool $isContinued = false;

    public function __construct(
        public readonly \DateTimeImmutable $bookedOn,
        public readonly int $amount,
        public readonly string $currency,
        public readonly ?int $balance,
        public readonly bool $isCurrencyAssumed,
    ) {
    }
}
