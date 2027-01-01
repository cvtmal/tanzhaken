<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement;

use App\Payments\Service\Statement\Csv\CsvText;

/**
 * Words for money that has not arrived: announced, waiting, refused, cancelled or sent back. They stand in a
 * cell of their own, in the name of a column, in a title above the rows, or in the text of the booking.
 */
final class StateText
{
    /** Hardly any payer writes these. */
    private const CLEAR = 'vorgemerkt\w*|vormerkung(?:en)?|vorgem|pendent\w*|pending|pdng|nicht (?:ge|ver)bucht\w*|(?:unver|unge|nichtge|nochnichtge)bucht\w*|unbooked|unposted|uncleared|unsettled'
        .'|not (?:yet )?(?:booked|posted|cleared|settled|executed|received)|non (?:encore )?(?:comptabilis|execut|effectu)\w+|non (?:ancora )?(?:contabilizzat|registrat|eseguit)[oaie]'
        .'|unbestatigt\w*|unconfirmed|nicht (?:definitiv|bestatigt|gutgeschrieben)\w*|not (?:confirmed|credited)|hangig\w*|rjct'
        // Why a bank sent money back.
        .'|konto (?:erloschen|geschlossen|aufgehoben|unbekannt)|(?:account|compte|conto) (?:closed|unknown|cloture|chiuso)|insufficient funds|(?:mangels|ungenugende) deckung|empfanger unbekannt|zuruck an (?:den )?absender|ablehnung'
        .'|wird (?:ver|be)arbeitet|in (?:ver|be)arbeitung|en attente|in (?:attesa|sospeso|elaborazione)|provisorisch\w*|provisoires?|provvisori[oaie]?|provisorio'
        .'|vorab(?:information|ankundigung|avis)\w*|vorankundigung|angekundigt\w*|avisiert\w*|prenotat[oaie]'
        .'|abgelehnt\w*|abgewiesen\w*|zuruck(?:gewiesen|gegeben|gebucht|gerufen|gezogen)\w*|retourniert\w*|storniert\w*|annulliert\w*|widerrufen\w*|fehlgeschlagen\w*|nicht ausgefuhrt\w*'
        .'|rejected|declined|recalled|returned|refunded|reversed|voided|bounced|failed|unsuccessful|cancell?ed|rejete\w*|refusee?s?|annulee?s?|rembourse[es]*|echoue\w*'
        .'|respint[oaie]|rifiutat[oaie]|annullat[oaie]|stornat[oaie]|rimborsat[oaie]|fallit[oaie]';

    /** These mean it only where nothing else is said. */
    private const ALONE = 'offene?[nrs]?|open|prov|wartend\w*|unterwegs|zugesagt|auth|ausstehend\w*|anstehend\w*|bevorstehend\w*|kommende[nrs]?|(?:zu)?kunftig\w*|geplant\w*|terminiert\w*|erwartet\w*|voraussichtlich\w*|reserviert\w*|reservierung(?:en)?'
        .'|reserved|autorisier\w*|authori[sz]\w*|vorschau|preview|entwurfe?|drafts?|unvollstandig\w*|incomplete|geloscht\w*|deleted|gesperrt\w*|blockiert\w*|blocked|(?:on )?hold|held|abgelaufen\w*|verfallen\w*'
        .'|expired|abgebrochen\w*|aborted|processing|in (?:progress|process|transit)|scheduled|upcoming|future|expected|planned|requsted|angefordert\w*|submitted|quud|created|initiated|unpaid|unbezahlt\w*'
        .'|reverted|disputed?|chargeback|recall|en cours|a venir|futur\w*|prevue?s?|planifie\w*|programme\w*|bloqu\w*|expire\w*|in corso|previst[oaie]|pianificat[oaie]|programmat[oaie]|bloccat[oaie]|scadut[oaie]'
        .'|avis|vm|nb|storno|stornierung(?:en)?|ruck(?:ruf|lastschrift|gabe|buchung|weisung)(?:en)?|retouren?|inattesa|insospeso|enattente|encours|inbearbeitung|in(?:wahrung|trattamento)|non registrat[oaie]';

    private const BOOKED = 'gebucht\w*|verbucht\w*|ausgefuhrt\w*|abgeschlossen\w*|erledigt\w*|booked|book|posted|completed?|settled|executed|cleared|comptabilise\w*|execute[es]*|effectue\w*|termine[es]*'
        .'|contabilizzat[oaie]|registrat[oaie]|eseguit[oaie]|completat[oaie]|erfolgreich\w*|successful|succeeded|success|reussie?s?|riuscit[oaie]|ok|okay|done|verarbeitet\w*|processed|definitiv\w*|eingegangen\w*|gutgeschrieben\w*|credited|received';

    /** What a list of bookings is called. */
    private const LISTS = 'umsatze?n?|buchung(?:en)?|transaktion(?:en)?|transactions?|transazion[ei]|(?:zahlungs)?(?:ein|aus)gange?n?|zahlung(?:en)?|auftrage?n?|gutschrift(?:en)?|lastschrift(?:en)?|uberweisung(?:en)?'
        .'|bewegung(?:en)?|posten|payments?|orders?|credits?|debits?|bookings?|entries|transfers?|mouvements?|operations?|paiements?|ordres?|virements?|ecritures?|moviment[oi]|operazion[ei]|ordin[ei]|pagament[oi]|bonific[oi]|accredit[oi]';

    /** Lists of what somebody should pay or will be paid. */
    private const PLANS = 'daurauftrage?|standing orders?|ordres? permanents?|ordin[ei] permanent[ei]|(?:zahlungs)?vorlagen?|(?:payment )?templates?|zahlungsanforderung(?:en)?|(?:payment|money) requsts?|demandes? de paiement'
        .'|richiest[ae] di (?:pagamento|denaro)|zahlungsauftrage?|rechnungen|invoices|factures|fatture|terminuberweisung(?:en)?|prognose|liquiditats\w*|budget';

    private const NO = 'ohne|nicht|not|pas|keine?|exkl|exklusive|excl|excluding|sans|senza|without|nein|no|non|ausgeblendet|hidden|none|aucune?|nessun[oa]?';
    private const YES = 'inkl|inklusive|incl|including|einschliesslich|mit|und|sowie|with|and|avec|et|compris|con|e|ja|yes|oui|si|eingeblendet';

    /**
     * What a cell for the state of the booking says. True: booked; false: not booked (yet), or taken back; null: neither.
     */
    public static function isBooked(string $cell): ?bool
    {
        $words = CsvText::words($cell);

        return match (true) {
            1 === preg_match('/^(?:umsatz |noch |not yet |nicht |not |non |pas )*(?:'.self::CLEAR.'|'.self::ALONE.')(?: |$)|^(?:noch nicht|nicht|not|non|pas) /', $words) => false,
            1 === preg_match('/^(?:umsatz )?(?:'.self::BOOKED.')(?: |$)/', $words) => true,
            default => null,
        };
    }

    /**
     * The whole cell is a name for a state in which the money is not there.
     *
     * @param bool $isClear only with a word that means nothing else
     */
    public static function isOpen(string $cell, bool $isClear = false): bool
    {
        return \strlen($cell) < 60 && 1 === preg_match('/[^\d\s.,:+\-]/', $cell) && 1 === preg_match('/^(?:umsatz |noch )?(?:'.self::CLEAR.($isClear ? '' : '|'.self::ALONE).')(?: umsatze?)?$/', CsvText::words($cell));
    }

    /**
     * The text says somewhere that the money may not be there: a clear word, or "(offen)", or "Avisiert: ..." at its start.
     */
    public static function isDoubtful(string $text): bool
    {
        return 1 === preg_match('/(?:^| )(?:'.self::CLEAR.')(?: |$)/', CsvText::words($text))
            || array_any(self::marked($text), static fn (string $part): bool => self::isOpen($part));
    }

    /**
     * What a line above or between the rows says about the rows below it. False: they are not booked; true: they
     * are; null: nothing. "Gebuchte und vorgemerkte Umsätze" says both.
     *
     * @return array{?bool, bool} the state; true when the rows may be of either
     */
    public static function title(string $line): array
    {
        $parts = preg_split('/\s*[:=;]\s*/', trim($line, " \t:;="), 2) ?: [];
        $words = CsvText::words($parts[0] ?? '');
        $value = CsvText::words($parts[1] ?? '');
        if (mb_strlen($line) > 120 || null !== self::legend($line)) {
            return [null, false];
        }
        if ('' !== $value && !self::names(self::LISTS, $words) && !self::names(self::CLEAR, $words)) {
            // "Status: vorgemerkt", "Ansicht: Vorgemerkte Umsätze"
            if (!preg_match('/stat(?:us|o|ut)|\betat\b|art\b|typ|filter|ansicht|anzeige|auswahl|view|vue|vista|selektion|selection/', $words)) {
                return [null, false];
            }
            $value = (string) preg_replace('/^stat(?:us|o|ut) /', '', $value);
            $words = self::isOpen($value) || self::names(self::BOOKED, $value) ? $value.' umsatze' : $value;
            $value = '';
        }
        if (self::names(self::NO, self::without(self::CLEAR, $words)) || self::names(self::NO, $value) || 1 === preg_match('/^0(?: |$)/', $value)) {
            return [null, false];
        }
        $isPlan = 1 === preg_match('/^(?:\w+ )?(?:'.self::PLANS.')$/', $words);
        $rest = self::without(self::CLEAR.'|'.self::ALONE, $words);
        $isOpen = $isPlan || ($rest !== $words && ('' === $rest || self::names(self::LISTS, $rest)));
        $isBooked = self::names(self::BOOKED, $rest);
        if ($isOpen && ($isBooked || self::names(self::YES, $rest) || self::names(self::YES, $value))) {
            return [null, true];
        }
        if ($isOpen) {
            // "Vorgemerkte Umsätze: 180.00" is a sum, and the list below may have them or not.
            return '' === $value ? [false, false] : [null, true];
        }

        return [$isBooked && self::names(self::LISTS, $rest) || 1 === preg_match('/^(?:\w+ )?(?:'.self::LISTS.')$/', $words) ? true : null, false];
    }

    /**
     * The name of an amount or a day that is only expected: "Betrag (vorgemerkt)", "Geplant am", "Montant dû".
     */
    public static function isOpenColumn(string $header): bool
    {
        return self::names(self::CLEAR.'|'.self::ALONE.'|du|due|fallig\w*|offener', CsvText::words($header));
    }

    /**
     * The name of a column that says why a payment failed.
     */
    public static function isReasonColumn(string $header): bool
    {
        return 1 === preg_match('/^(?:ruckgabe|retouren?|return|reject|fehler|error|ablehnungs?|storno|rucklastschrift) ?(?:grund|reason|code|text|message|meldung)?$/', CsvText::words($header));
    }

    /**
     * "Vorgemerkte Umsätze" and not "vorgemerkt", which may be said of the booking above.
     */
    public static function isOpenList(string $line): bool
    {
        $words = CsvText::words($line);

        return self::names(self::LISTS, $words) && self::names(self::CLEAR, $words);
    }

    /**
     * The sign that a note like "* = vorgemerkt" explains.
     */
    public static function legend(string $line): ?string
    {
        return preg_match('/(?<![^\s"\'(])([*#+°†‡¹²³]{1,3})(?=[\s"\')=:]|$)/u', $line, $match) && self::names(self::CLEAR.'|'.self::ALONE, CsvText::words($line)) ? $match[1] : null;
    }

    /**
     * One of these signs stands at the start or the end of a cell.
     *
     * @param list<string> $cells
     * @param list<string> $signs
     */
    public static function isSigned(array $cells, array $signs): bool
    {
        return array_any($signs, static fn (string $sign): bool => array_any($cells, static fn (string $cell): bool => str_starts_with($cell, $sign) || str_ends_with($cell, $sign)));
    }

    private static function names(string $pattern, string $words): bool
    {
        return 1 === preg_match('/(?:^| )(?:'.$pattern.')(?: |$)/', $words);
    }

    private static function without(string $pattern, string $words): string
    {
        return trim((string) preg_replace('/(?<=^| )(?:noch )?(?:'.$pattern.')(?= |$)/', '', $words));
    }

    /**
     * @return list<string> what stands in brackets, and before a colon at the start
     */
    private static function marked(string $text): array
    {
        preg_match_all('/[(\[]([^)\]]{2,30})[)\]]|^([^:,;]{2,30}):/u', $text, $matches);

        return array_values(array_filter([...$matches[1], ...$matches[2]], static fn (string $part): bool => '' !== $part));
    }
}
