<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

use App\Payments\Service\Code\Iban;
use App\Payments\Service\Statement\BankText;
use App\Payments\Service\Statement\IbanText;

/**
 * The other party of banks that print it inside the booking text. Only where the text marks it:
 * by a label, by the address that follows, or by standing alone. The whole text stays in the line anyway.
 */
final class PayerText
{
    /** What ends a name after a label. */
    private const END = '(?=\s*(?:Buchungstext|Verwendungszweck|Zahlungsreferenz|Auftraggeberreferenz|Empf(?:ä|ae)ngerreferenz|IBAN |BIC |Kto\/IBAN|BLZ\/BIC|Mandat|Creditor|Mitteilung|Communication|Comunicazion|Referenz|Référence|Riferiment|Ref\.|Kundenreferenz|End-to-End|Zahlungsgrund|Zahlungszweck|Konto-?Nr|Kontonummer|Adresse|Buchungs|Transaktions|Motif|Causale|Scopo|Message|Reference|Text:)|$)';
    private const SENT = '(?:Zahlungsauftrag|E-Banking Auftrag|Dauerauftrag|Belastung|Lastschrift|Verg(?:ü|ue)tung|Einkauf|Zahlung|Paiement|Achat|Ordre permanent|D(?:é|e)bit|Payment|Addebito|Pagamento|Acquisto)';
    private const RECEIVED = '(?:Gutschrift|Zahlungseingang|Eingang|Virement|Versement|Cr(?:é|e)dit|Accredito|Bonifico)';

    /** "Gutschrift QR-Rechnung / Ref.-Nr. 123456," before the address. */
    private const NUMBER = '/^[^\/\n]{3,60}\/ ?(?:\p{L}[\p{L}-]+ )?(?:Ref|Transaktions|Buchungs|Beleg)[.-]*(?:Nr|No|N°)?\.?:? *\d+[,\s]*/iu';

    /** A street as the last part of a name without commas: "Hintere Dorfstrasse 7", "Rue du Lac 7". */
    private const STREET = '(?:(?:(?:Alte|Neue|Obere|Untere|Vordere|Hintere|Mittlere|Kleine|Gro(?:ss|ß)e|Lange|St\.|Sankt) )?'
        .'\p{Lu}[\p{L}\'’.-]*(?:stra(?:ss|ß)e|str\.?|gasse|g(?:ä|ae)ssli|weg|platz|allee|ring|damm|ufer|rain|halde|matte?|acker|feld|wiese|hof|berg|graben|promenade|quai|steig|zeile|wall|markt)'
        .'|(?:Rue|Route|Chemin|Avenue|Av\.|Ch\.|Rte|Place|Quai|Boulevard|Impasse|Via|Viale|Vicolo|Piazza|Corso|Strada|Am|An|Auf|Im|In|Zum|Zur|Unter|Ober) (?:\p{L}[\p{L}\'’.-]* ){0,3}\p{L}[\p{L}\'’.-]*)';

    /**
     * @param list<string> $cells text cells of the row, line breaks included
     */
    public static function name(array $cells, bool $isCredit): ?string
    {
        $labels = $isCredit
            ? '(?:Auftraggeber|Absender|Einzahler|Expéditeur|Donneur d\'ordre|Mittente|Ordinante)'
            : '(?:Zahlungsempf(?:ä|ae)nger|Empf(?:ä|ae)nger|Beg(?:ü|ue)nstigter|Bénéficiaire|Destinataire|Beneficiario|Auftraggeber)';
        $kinds = '(?:'.self::RECEIVED.'|'.self::SENT.')';
        foreach ($cells as $cell) {
            $text = trim((string) preg_replace('/\s+/u', ' ', $cell));
            $text = (string) preg_replace(self::NUMBER, '', $text);
            $address = preg_match('/^([^,;]{3,60})[,;] ?(.+)$/u', $text, $match) && BankText::isKind($match[1]) ? $match[2] : $text;
            $named = (string) preg_replace(self::NUMBER, '', $cell);
            $parts = preg_split('/ {3,}|\n/', $named) ?: [];
            $name = self::match('/(?:^| )'.$labels.': ?(.+?)'.self::END.'/iu', $text)
                // PostFinance prints the sender of a TWINT payment after the phone number.
                ?? self::match('/ TELEFON-NR\. ?\+?[\d ]+ (\D.+?)'.self::END.'/iu', $text)
                // BAWAG and easybank: code, BIC, IBAN, name.
                ?? self::match('/[A-Z]{2}\/\d{9}[| ][A-Z0-9]{8,11} [A-Z]{2}\d{2}[A-Z0-9]{11,30}[| ](.+)$/u', $text)
                ?? self::match('/^(?:Payment from|Zahlung von|Received money from) (.+?)(?=,| RF\d\d|$)/u', trim($text, '"'))
                ?? self::match('/^To (.+)$/u', $isCredit ? '' : $text)
                // "Name, street 1, 8000 town"
                ?? self::match('/^(?:'.$kinds.'\b ?,?)? ?(?!'.$kinds.'\b)([^;:\d]{3,70});(?:[^;]*\d+ ?[a-z]?;)? ?(?:[A-Z]{1,2}-)?\d{4,5} \p{L}/iu', $address)
                ?? self::match('/^(?:'.$kinds.'\b ?,?)? ?(?!'.$kinds.'\b)([^,;:\d]{3,70})[,;](?:[^,;]*\d+ ?[a-z]?[,;])? ?(?:[A-Z]{1,2}-)?\d{4,5} \p{L}/iu', $address)
                ?? ($isCredit ? self::match('/^'.self::RECEIVED.' ((?!TWINT|QR|Auftraggeber|Inland|Ausland|Fremdbank|SEPA)\p{Lu}[\p{L}\'’.-]+(?: \p{Lu}[\p{L}\'’.-]+){1,3})$/u', $text) : null);
            $name ??= self::addressee(trim((string) preg_replace('/\s+/u', ' ', $named)), $named !== $cell);
            if (null === $name && $isCredit && \count($parts) > 1 && str_contains($cell, '   ') && BankText::isKind($parts[0])) {
                // Targobank: kind, name, IBAN and text three blanks apart.
                $name = self::match('/^([^\d:]{3,70})$/u', $parts[1]);
            }
            if (null === $name && substr_count($cell, "\n") >= 2) {
                $name = self::match('/^(?:'.$kinds.' )?([^\d:]{3,70})\n/iu', $cell);
            }
            if (null !== $name) {
                return $name;
            }
        }
        // ZKB: "Gutschrift Auftraggeber" in one column, "Name, town" in the last.
        if (\count($cells) > 1 && preg_match('/^Gutschrift Auftraggeber$/', $cells[0])) {
            return self::match('/^([^,:\d]{3,70}), [^,]+$/u', $cells[\count($cells) - 1]);
        }

        return null;
    }

    /**
     * The name before a whole address without commas. "Gutschrift Anna Muster Dorfstrasse 7 8400 Winterthur".
     *
     * @param bool $isNumbered the kind of booking and its number were in front: even one word is a name then
     */
    private static function addressee(string $text, bool $isNumbered): ?string
    {
        $town = ' ?,? (?:[A-Z]{1,2}-)?\d{4,5} \p{Lu}';
        $kinds = '(?:(?:'.self::RECEIVED.'|'.self::SENT.')\b ?)?';

        return self::match('/^'.$kinds.'((?:\p{L}[\p{L}\'’.()&+-]*,? ){'.($isNumbered ? 1 : 2).',6}?)'.self::STREET.'(?: \d+ ?[a-z]?)?'.$town.'/u', $text)
            // "Muster, Anna, Am Bach 7, 8400 Winterthur"
            ?? self::match('/^'.$kinds.'([^,;:\d]{2,40}, ?[^,;:\d]{2,40}), ?[^,;:\d]{3,40} \d+ ?[a-z]?'.$town.'/u', $text);
    }

    /**
     * A cell that is only a name, or "Name, town".
     */
    public static function alone(string $cell): ?string
    {
        return self::match('/^([^\d,;:]{3,70})(?:, ?(?:\d{4,5} )?\p{L}[^,;:]*)?$/u', $cell);
    }

    /**
     * The only other IBAN of the text. Own accounts must be known, or a customer's own number would
     * look like the payer's; QR-IBANs belong to the one who gets paid.
     *
     * @param list<string>        $cells
     * @param array<string, true> $own
     */
    public static function iban(array $cells, bool $isCredit, array $own): ?string
    {
        $text = implode(' ', $cells);
        $labelled = self::match('/(?:IBAN '.($isCredit ? 'Auftraggeber' : 'Empf(?:ä|ae)nger').'|Kto\/IBAN): ?([A-Z]{2}\d{2}[A-Z0-9 ]+)/u', $text);
        $found = array_values(array_filter(
            IbanText::find($labelled ?? ([] === $own ? '' : $text)),
            static fn (string $iban): bool => !isset($own[$iban]) && !Iban::isQrIban($iban),
        ));

        return null !== $labelled || 1 === \count($found) ? $found[0] ?? null : null;
    }

    private static function match(string $pattern, string $text): ?string
    {
        if (!preg_match($pattern, $text, $match)) {
            return null;
        }
        $name = trim($match[1], " \t\n,;|\"");

        return '' === $name ? null : $name;
    }
}
