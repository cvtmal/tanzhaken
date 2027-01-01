<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

/**
 * Words that change what a row means.
 */
final class Words
{
    private const DIRECTIONS = [
        's' => -1, 'soll' => -1, 'd' => -1, 'dr' => -1, 'dbit' => -1, 'debit' => -1, 'belastung' => -1, 'lastschrift' => -1, 'dare' => -1, 'addebito' => -1, 'ausgang' => -1, '-' => -1, 'rc' => -1, 'out' => -1,
        'ausgabe' => -1, 'abgang' => -1, 'abbuchung' => -1, 'auszahlung' => -1, 'ausgehend' => -1, 'zahlungsausgang' => -1, 'gesendet' => -1, 'sent' => -1, 'outgoing' => -1, 'expense' => -1, 'withdrawal' => -1,
        'transferout' => -1, 'moneyout' => -1, 'sortie' => -1, 'uscita' => -1, '▼' => -1, '↓' => -1, '➖' => -1,
        'h' => 1, 'haben' => 1, 'c' => 1, 'cr' => 1, 'crdt' => 1, 'credit' => 1, 'gutschrift' => 1, 'avere' => 1, 'accredito' => 1, 'eingang' => 1, '+' => 1, 'rd' => 1, 'in' => 1,
        'einnahme' => 1, 'zugang' => 1, 'einzahlung' => 1, 'eingehend' => 1, 'zahlungseingang' => 1, 'empfangen' => 1, 'received' => 1, 'incoming' => 1, 'income' => 1, 'deposit' => 1,
        'transferin' => 1, 'moneyin' => 1, 'entree' => 1, 'entrata' => 1, '▲' => 1, '↑' => 1, '➕' => 1,
    ];

    /** 1 for money in, -1 for money out. */
    public static function direction(string $cell): ?int
    {
        return self::DIRECTIONS[$cell] ?? self::DIRECTIONS[CsvText::key($cell)] ?? null;
    }

    public static function isReversedDirection(string $cell): bool
    {
        return \in_array(CsvText::key($cell), ['rc', 'rd'], true);
    }

    /** An answer to "booked?" or "pending?": true for yes, a day or an amount, false for no or nothing, null for anything else. */
    public static function isYes(string $cell): ?bool
    {
        return match (true) {
            '' === $cell, 1 === preg_match('/^(?:-+|0+(?:[.,]0+)?|n|no|nein|non|false|falsch|☐)$/iD', $cell) => false,
            Dates::looksLikeDate($cell), Amounts::looksLikeAmount($cell), 1 === preg_match('/^(?:x|j|y|o|s|ja|yes|oui|si|sì|true|wahr|ok|✓|✔|✗|✘|☑|☒|\*)$/iuD', $cell) => true,
            default => null,
        };
    }

    /** The cell only names an opening or closing balance. */
    public static function isBalance(string $cell): bool
    {
        if ('' === $cell || \strlen($cell) > 60) {
            return false;
        }

        return 1 === preg_match(
            '/^((alter|neuer|letzter|aktueller)?(kontostand|saldo)(vortrag|per|vom|am|in)?|(anfangs|end|schluss|start|eroffnungs|abschluss)(saldo|bestand|kontostand)|solde(initial|final|au|reporte)?|saldo(iniziale|finale|al)|(opening|closing|starting|ending|account)balance|balance(broughtforward|carriedforward)?)(chf|eur)?\d*$/',
            CsvText::key($cell),
        );
    }

    /** The cell names a total or a balance; a payee may be called like this, so only for rows without a date. */
    public static function isSummary(string $cell): bool
    {
        return self::isBalance($cell) || 1 === preg_match(
            '/^(ubertrag|summen?|totale?|umsatztotal|buchungstotal|zwischensumme|gesamt|gesamtsumme|total(der)?(spalten?|belastungen|gutschriften|umsatz|debit|credit|colonnes?|colonne))(chf|eur)?$/',
            CsvText::key($cell),
        );
    }

    /** The bank's name for a booking that can only be money in. */
    public static function saysMoneyIn(string $text): bool
    {
        return 1 === preg_match('/gutschr|eingang|einzahlung|(?<!\pL)(?:credit|income|received|incoming|deposit|re[cç]u|ricevut[oa]|accredit[oi]|accreditamento|einnahme|zugang)(?!\pL)|^(?:zahlung|überweisung|vergütung|payment|money|paiement|virement|pagamento|bonifico) (?:von|from|de|da)(?!\pL)/iu', mb_substr($text, 0, 60));
    }

    /** "Total Anna Müller": the sum of bookings that are in the list as well. */
    public static function startsWithTotal(string $text): bool
    {
        return 1 === preg_match('/^(?:(?:sub|zwischen|tages|monats|gesamt|sous-)?total|(?:zwischen|gesamt)?summe|totale|subtotale)(?!\pL)/iu', $text);
    }

    /** The kind of booking can only be money out. */
    public static function isDebitKind(string $cell): bool
    {
        return 1 === preg_match(
            '/^(belastung|lastschrift|(sepa[ -]?)?(basis|core|elv)?-?lastschrift|kartenzahlung|zahlungsausgang|bezug|bargeldbezug|bargeldauszahlung|entgelt|geb(ü|ue)hr|online-?(ü|ue)berweisung|debit|ausgabe|abgang|abbuchung|auszahlung|(zahlung|verg(ü|ue)tung|(ü|ue)berweisung|(ü|ue)bertrag) an|(payment|sent|transfer|paid) to|(paiement|virement|versement) (à|a)|(pagamento|bonifico) a|ausgehende?r?|outgoing|expense|withdrawal|transfer out|sortie|uscita|card payment|cash withdrawal|d(é|e)bit|paiement carte|retrait|addebito|prelievo)\b/iu',
            $cell,
        );
    }
}
