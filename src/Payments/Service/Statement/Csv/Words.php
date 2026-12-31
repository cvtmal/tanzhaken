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
        'h' => 1, 'haben' => 1, 'c' => 1, 'cr' => 1, 'crdt' => 1, 'credit' => 1, 'gutschrift' => 1, 'avere' => 1, 'accredito' => 1, 'eingang' => 1, '+' => 1, 'rd' => 1, 'in' => 1,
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

    /** True: booked; false: not booked (yet); null: not a booking status. */
    public static function isBooked(string $cell): ?bool
    {
        $word = CsvText::key($cell);
        if (preg_match('/^(umsatz)?(vorgemerkt|vormerkung|vorgemerkterumsatz|nichtgebucht|nochnichtgebucht|ungebucht|offen|ausstehend|pendent|pending|pdng|provisorisch|provisorio|provisoire|reserviert|reservierung|reserved|autorisiert|authorized|authorised|inbearbeitung|processing|scheduled|geplant|enattente|enattentededcomptabilisation|encours|nonregistrato|insospeso|inattesa|inelaborazione|open|expected|unbooked|abgelehnt|declined|rejected|failed|fehlgeschlagen|reverted|cancelled|canceled|storniert|abgebrochen|refuse|rifiutato|annule|annullato)$/', $word)) {
            return false;
        }
        if (preg_match('/^(umsatz)?(gebucht|gebuchterumsatz|verbucht|ausgefuhrt|booked|book|posted|completed|complete|settled|executed|abgeschlossen|erledigt|comptabilise|execute|effectue|termine|contabilizzato|contabilizzata|registrato|eseguito|completato|cleared)$/', $word)) {
            return true;
        }

        return null;
    }

    /** Says "pending" so clearly that it counts in any column. */
    public static function isPending(string $cell): bool
    {
        return \strlen($cell) < 40 && 1 === preg_match('/^(umsatz)?(vorgemerkt|vorgemerkterumsatz|nichtgebucht|nochnichtgebucht|pending|pdng)$/', CsvText::key($cell));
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

    /** The kind of booking can only be money out. */
    public static function isDebitKind(string $cell): bool
    {
        return 1 === preg_match(
            '/^(belastung|lastschrift|(sepa[ -]?)?(basis|core|elv)?-?lastschrift|kartenzahlung|zahlungsausgang|bezug|bargeldbezug|bargeldauszahlung|entgelt|geb(ü|ue)hr|online-?(ü|ue)berweisung|debit|card payment|cash withdrawal|d(é|e)bit|paiement carte|retrait|addebito|prelievo)\b/iu',
            $cell,
        );
    }
}
