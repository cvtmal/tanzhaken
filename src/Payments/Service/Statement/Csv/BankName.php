<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

/**
 * Names the bank when its header row is unmistakable: for people to read, and as a hint to its currency.
 */
final class BankName
{
    /** Header cells that together only one bank uses. */
    private const HEADERS = [
        'Sparkasse' => ['Auftragskonto', 'Buchungstag', 'Beguenstigter/Zahlungspflichtiger'],
        'Volksbank Raiffeisenbank' => ['Bezeichnung Auftragskonto', 'Name Zahlungsbeteiligter'],
        'Volksbank' => ['Empfänger/Zahlungspflichtiger', 'Vorgang/Verwendungszweck'],
        'DKB' => ['Buchungsdatum', 'Zahlungspflichtige*r', 'Zahlungsempfänger*in'],
        'DKB (old export)' => ['Buchungstag', 'Wertstellung', 'Auftraggeber / Begünstigter', 'Gläubiger-ID'],
        'Deutsche Bank / Postbank' => ['Begünstigter / Auftraggeber', 'Anzahl der Schecks'],
        'ING' => ['Buchung', 'Auftraggeber/Empfänger', 'Saldo'],
        'Commerzbank' => ['Umsatzart', 'Buchungstext', 'IBAN Auftraggeberkonto'],
        'Commerzbank (new export)' => ['Umsatzart', 'IBAN Kontoinhaber', 'Sender'],
        'comdirect' => ['Buchungstag', 'Vorgang', 'Umsatz in EUR'],
        'Consorsbank' => ['Sender / Empfänger', 'IBAN / Konto-Nr.'],
        'HypoVereinsbank' => ['Kontonummer', 'Empfaenger 1', 'Empfaenger 2'],
        'N26' => ['Partner Iban', 'Payment Reference', 'Original Currency'],
        'Revolut' => ['Started Date', 'Completed Date', 'State'],
        'Wise' => ['TransferWise ID'],
        'PostFinance' => ['Bewegungstyp', 'Avisierungstext'],
        'ZKB' => ['ZKB-Referenz'],
        'Raiffeisen' => ['Booked At', 'Credit/Debit Amount', 'Valuta Date'],
        'Neon' => ['Original currency', 'Subject', 'Spaces'],
        'Yuh' => ['ACTIVITY TYPE', 'DEBIT CURRENCY'],
        'BEKB' => ['Zusatzinfos Buchung', 'Name Auftraggeber / Begünstigter'],
        'Bank Cler / BKB' => ['Auftragsart', 'Belastungsbetrag (CHF)'],
        'Migros Bank' => ['Buchungstext', 'Mitteilung', 'Referenznummer'],
        'Credit Suisse' => ['Text', 'Belastung', 'Valutasaldo'],
        'GLS' => ['VWZ1', 'VWZ14'],
        'Postbank (old export)' => ['Umsatzart', 'Buchungsdetails', 'Auftraggeber'],
        'N26 (old export)' => ['Transaktionstyp', 'Betrag (Fremdwährung)'],
        'Oberbank' => ['Auftraggeber IBAN/Kto.Nr.'],
        'Hypo Vorarlberg' => ['Auszugsnummer', 'Umsatzzeit', 'Umsatztext', 'Name des Partners'],
        'Bank Austria' => ['Belegdaten', 'Auftraggebername', 'Zahlungsgrund'],
        'Erste Bank' => ['Partnername', 'Partner IBAN', 'Buchungs-Details'],
    ];
    /** The headers of Migros Bank in its other languages. */
    private const MIGROS = [
        ['Libellé', 'Message', 'Numéro de référence', 'Montant', 'Valeur'],
        ['Testo di registrazione', 'Comunicazione', 'Numero di riferimento', 'Importo', 'Valuta'],
    ];
    private const NAMES = [
        'UBS', 'PostFinance', 'Migros Bank', 'Credit Suisse', 'Raiffeisen', 'Valiant', 'BEKB', 'Neon', 'Zürcher Kantonalbank',
        'Volksbank', 'Sparkasse', 'comdirect', 'Commerzbank', 'ING', 'DKB', 'Postbank', 'Deutsche Bank', 'GLS', 'Consorsbank',
        'BAWAG', 'easybank', 'Erste Bank', 'Bank Austria', 'Oberbank',
    ];

    private const SWISS = ['UBS', 'PostFinance', 'Migros Bank', 'Credit Suisse', 'Valiant', 'BEKB', 'Neon', 'Yuh', 'ZKB', 'Zürcher Kantonalbank', 'Bank Cler / BKB'];

    /** "Raiffeisen" may be Swiss or Austrian; these keep accounts in any currency. */
    private const ANYWHERE = ['Raiffeisen', 'Revolut', 'Wise'];

    /**
     * The currency of the country a bank is in.
     */
    public static function currency(string $bank): ?string
    {
        return match (true) {
            \in_array($bank, self::SWISS, true) => 'CHF',
            \in_array($bank, self::ANYWHERE, true) => null,
            default => 'EUR',
        };
    }

    /**
     * @param list<string> $preamble what the file says above the header
     */
    public static function guess(Columns $columns, array $preamble): ?string
    {
        if (null !== $columns->bank) {
            return $columns->bank;
        }
        $keys = array_map(CsvText::key(...), $columns->headers);
        foreach (self::HEADERS as $bank => $words) {
            if ([] === array_diff(array_map(CsvText::key(...), $words), $keys)) {
                return $bank;
            }
        }
        foreach (self::MIGROS as $words) {
            if ([] === array_diff(array_map(CsvText::key(...), $words), $keys)) {
                return 'Migros Bank';
            }
        }
        // UBS is alone with three numbered descriptions, in every language.
        if (3 === \count(preg_grep('/^(beschreibung|description|descrizione)[123]$/', $keys) ?: [])) {
            return 'UBS';
        }
        foreach (['Avisierungstext', 'Texte de notification', 'Testo di avviso'] as $word) {
            if (\in_array(CsvText::key($word), $keys, true)) {
                return 'PostFinance';
            }
        }
        foreach (self::NAMES as $name) {
            if (preg_match('/(?<!\pL)'.preg_quote($name, '/').'(?!\pL)/u', implode("\n", $preamble))) {
                return $name;
            }
        }

        return null;
    }
}
