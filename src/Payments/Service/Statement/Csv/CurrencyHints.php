<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Service\Statement\IbanText;

/**
 * Looks for signs that a file is in another currency than the one assumed for it because it names none.
 * A euro account read as francs would turn euros into passes paid in francs.
 */
final class CurrencyHints
{
    /** Header words of SEPA payments and of German banks; Swiss ones say Buchungsdatum, Valuta and Mitteilung. */
    private const EURO_HEADERS = '/(?<!\pL)(BLZ|SEPA|Buchungstag|Wertstellung|Verwendungszweck|Gl(ä|ae)ubiger|Mandatsref|Mandate Ref|Creditor ID)/iu';

    private const SWISS_HEADERS = '/Avisierungstext|Testo d.avviso|Texte d.avis|Booked At|ZKB/iu';

    /** PostFinance numbers its euro accounts 91-. */
    private const EURO_ACCOUNT = '/(?<![\d-])91-\d{1,6}-\d(?![\d-])/';

    private int $bookings = 0;
    private int $othersNamed = 0;

    /** @var array<string, int> accounts named in the bookings by the currency of their country */
    private array $accounts = ['CHF' => 0, 'EUR' => 0];
    private bool $isOther = false;
    private bool $isSwissBank = false;

    public function __construct(private readonly string $currency)
    {
    }

    /**
     * What stands around the bookings: the header, the lines above it, and the bank they belong to.
     *
     * @param list<string> $headers
     * @param list<string> $preamble
     */
    public function observeFile(array $headers, array $preamble, ?string $bankCurrency): void
    {
        $text = implode("\n", [...$headers, ...$preamble]);
        if (null === $bankCurrency && preg_match(self::SWISS_HEADERS, implode("\n", $headers))) {
            $bankCurrency = 'CHF';
        }
        $this->isSwissBank = 'CHF' === $bankCurrency;
        $this->isOther = $this->isOther
            || $this->namesOther($text)
            || (null !== $bankCurrency && $bankCurrency !== $this->currency)
            || ('EUR' !== $this->currency && (preg_match(self::EURO_HEADERS, implode("\n", $headers)) || preg_match(self::EURO_ACCOUNT, implode("\n", $preamble))));
    }

    /**
     * How the amounts are printed: "1'234.56" is Swiss, a decimal comma only at banks known to use it.
     * Call observeFile() first.
     */
    public function observeNotation(Amounts $amounts): void
    {
        $this->isOther = $this->isOther
            || ('CHF' === $this->currency && !$this->isSwissBank && $amounts->hasDecimalComma())
            || ('EUR' === $this->currency && $amounts->hasApostrophe);
    }

    /**
     * @return bool false when this booking is money in and its text names another currency
     */
    public function observeBooking(string $text, int $amount): bool
    {
        ++$this->bookings;
        foreach (IbanText::find($text) as $iban) {
            ++$this->accounts[Currency::ofAccount($iban) ?? 'EUR'];
        }
        $isEuroScheme = 'EUR' !== $this->currency && 1 === preg_match('/(?<!\pL)SEPA(?!\pL)/i', $text);
        $namesOther = $this->namesOther($text);
        if ($namesOther || $isEuroScheme) {
            ++$this->othersNamed;
        }
        if (!$namesOther) {
            return true;
        }
        // A purchase abroad names its price there; the same amount as booked is the currency of the account.
        foreach (Currency::amountsIn($text) as [$currency, $cell]) {
            if ($currency !== $this->currency && (new Amounts())->parse($cell) === abs($amount)) {
                $this->isOther = true;
            }
        }

        return $amount < 0;
    }

    public function areAgainstIt(): bool
    {
        $ours = $this->accounts[$this->currency] ?? 0;

        return $this->isOther || 2 * $this->othersNamed > $this->bookings || array_sum($this->accounts) - $ours > $ours;
    }

    private function namesOther(string $text): bool
    {
        return [] !== array_diff(Currency::namedIn($text), [$this->currency]);
    }
}
