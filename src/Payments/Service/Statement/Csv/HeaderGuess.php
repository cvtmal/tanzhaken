<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

/**
 * The role of a column that no bank we know names like this, by the parts of its name in German, French,
 * Italian and English: "Zahlungsbetrag" is an amount, "Wallet-Saldo nach Transaktion" a balance. What the
 * column really holds is checked against its values later.
 */
final class HeaderGuess
{
    private const PAYER = 'auftraggeb|payer|payeur|sender|zahler\b|pflichtig|ordinante|mittente|donneur|debtor|debiteur|debitor|remitter|expedit|ordonnateur';
    private const PAYEE = 'empfaen?g|empfang|payee|benefi|beguenst|begunst|recipient|destinat|creancier|creditor|glaubiger|glaeubiger';
    private const OTHER = 'partner|gegen|counter|contrepart|contropart|beteiligt|merchant|haendler|handler|commerc|referenzkonto';
    private const CREDIT = 'haben\b|gutschr|\bcredits?\b|\bkredit\b|eingang|eingaenge|einnahm|einzahl|accredit|entrat|entree|\bavere\b|\brecus?\b|received|deposit|incom|zugang|(money|paid|payments?) in\b|encaisse';
    private const DEBIT = 'soll\b|belast|lastschr|\bdebits?\b|ausgang|ausgaeng|ausgab|auszahl|addebit|uscit|sortie|\bdare\b|\bdoit\b|(money|paid|payments?) out\b|spent|withdraw|abgang|abgaeng|expens|depens|abbuch|outgo';
    private const AMOUNT = 'betrag|betraeg|amount|montant|importo|umsatz\b|umsaetz|\bsumme\b|\bsomme\b';

    public static function role(string $header): ?Role
    {
        // A sentence or a value is no name of a column.
        if (\strlen($header) > 45 || preg_match('/\d{3}|[!?]/', $header)) {
            return null;
        }
        $words = self::words($header);
        $has = static fn (string $pattern): bool => 1 === preg_match('/'.$pattern.'/', $words);
        $isDate = $has('datum|\bdates?\b|\bdata\b|tag\b|zeitpunkt|timestamp|datetime|\bbooked\b|\bgebucht\b| (am|at|on)$');
        $isAmount = $has(self::AMOUNT);

        return match (true) {
            '' === $words => null,
            // Beside the amount in the currency of the account stands what it was abroad, and what it cost.
            $has('origin|ursprung|\bsource (curr|amount)|\blocal (curr|amount)|fremdw|foreign|ester[ao]|etrang|exchange|wechselkurs|umrechnung|\bkurs\b|\brates?\b|\bcours\b|cambio') && !$has('descr|text|zweck|name') => Role::Ignored,
            $has('gebuehr|gebuhr|\bfees?\b|entgelt|commission|\bfrais\b|spese\b|\bkosten\b|transaktionskosten|costs?\b|rabatt|discount|steuer|\btax|\bvat\b|mwst|\bust\b|\btva\b|\biva\b|skonto|provision') => Role::Ignored,
            $has('saldo|balance|solde\b|kontostand|(kassen|end)?bestand\b|guthaben') => $has('datum|date|waehrung|wahrung|currency|anfang|initial|opening|vorher|before|verfueg|verfug|available|disponib|kateg') ? Role::Ignored : Role::Balance,
            $isDate => self::date($words),
            !$isAmount && $has('waehrung|wahrung|currency|\bdevise|monnaie|\bdivisa|\bmoneta|\bccy\b') => Role::Currency,
            $has('uhrzeit|zeitzone|\bzeit\b|\btime|heure\b|\bora\b|zone\b|fuseau') => Role::Ignored,
            $has('\b(bic|swift|blz|bankleitzahl|clearing)\b') && !$has('iban') => Role::Ignored,
            $has('\biban|iban\b|konto|\bkto\b|account|\bcompte|\bconti?o?\b') => self::account($words),
            $has('kartennummer|card number|numero? de carte|numero di carta|\bbankname\b') => Role::Ignored,
            $has('stat(us|o|ut|e)\b|\betat\b|zustand') => Role::Status,
            $has('vorzeichen|kennzeichen|richtung|direction|indicator') => Role::Direction,
            !$isAmount && $has('creditor|debitor|debtor|glaeubiger|glaubiger|mandat') && $has('\bid\b|ident|ref|mandat') => Role::Text,
            $has('\b(transa[a-z]*|buchungs?|umsatz|bank|record|txn?|operations?)[a-z]* ?(id|nr|no|nummer|number|referenz|reference|numero)\b|\b(no?|numero|id) (de|di|of)? ?(la )?transa') => Role::BankReference,
            $isAmount, $has(self::CREDIT.'|'.self::DEBIT) => self::amount($words, $isAmount),
            $has(self::PAYER.'|'.self::PAYEE.'|'.self::OTHER.'|name\b|\bnom\b|\bnome\b') => self::party($words),
            $has('art\b|typ[eo]?\b|\bkind\b|vorgang\b') => Role::Type,
            $has('kateg|categ|\blabels?\b|stichwo') => Role::Category,
            $has('text|zweck|beschreib|descr|detail|mitteil|messag|memo|notiz|\bnotes?\b|referen|riferim|libell|motif|causale|comunic|communic|info|betreff|subject|remittance|grund\b|bemerk|comment|narrative|particular') => Role::Text,
            default => null,
        };
    }

    /**
     * Whether the names speak of bills or accounts: a list of invoices or a ledger is no bank statement.
     *
     * @param list<string> $headers
     */
    public static function isBookkeeping(array $headers): bool
    {
        return !array_any($headers, static fn (string $header): bool => false !== stripos($header, 'iban')) && array_any($headers, static fn (string $header): bool => 1 === preg_match(
            '/^(rechnungs? ?(nr|nummer|no|datum|betrag)|rg (nr|datum)|invoice ?(number|no|date|id|amount)?|faellig|faelligkeits?datum|due( date)?|facture|numero de facture|date de facture|fattura|numero fattura|data fattura|zahlbar( bis)?|bezahlt|versendet|rhythmus|intervall|periodizitaet|haeufigkeit|frequenz|frequency|frequence|frequenza|(erste|naechste|letzte) ausfuehrung|next (execution|payment)|offen|open|angefordert am|requested from|account debit|account credit|journal ?(number|date|no|nr)?|belegfeld.*|bu schluessel|kost ?\d|g ?kto|gegenkonto ohne.*)$/',
            self::words($header),
        ));
    }

    private static function date(string $words): Role
    {
        $is = static fn (string $pattern): bool => 1 === preg_match('/'.$pattern.'/', $words);

        return match (true) {
            $is('valuation|evaluat|valutaz|bewert|\b(von|bis|from|to|until|au|al)$|faellig|fallig|\bdue\b|echeance|scaden|erstellt|erfasst|creat|update|geaendert|geburt|birth|sequence|saldo|rechnung|invoice|druck|export|ablauf|expir|gueltig|erstell|erfass|frist|termin') => Role::Ignored,
            $is('valut|wert|valeur|value|valore|interest|settle') => Role::Value,
            $is('buch|book|post|entry|comptab|contab|registr|ausfuehr|ausfuhr|execut|esecuz|complet|erfass|process|effect|clear') => Role::Booking,
            $is('trans|umsatz|auftrag|order|ordine|ordre|kauf|purchas|achat|acquis|abschluss|trade|start|initi|operat|operaz|beleg|einsatz|document') => Role::Trade,
            default => Role::Date,
        };
    }

    private static function account(string $words): Role
    {
        $is = static fn (string $pattern): bool => 1 === preg_match('/'.$pattern.'/', $words);
        $isOther = $is(self::OTHER);
        $isPayer = $is(self::PAYER.'|\b(von|from|de)\b');
        $isPayee = $is(self::PAYEE.'|\b(an|nach|to|vers)\b');

        return match (true) {
            $is('eigen|\bown\b|auftragskonto|wallet|\bmein|\bmy\b') => $is('iban|nummer|number|\bnr\b') ? Role::OwnIban : Role::Ignored,
            $is('name|inhaber|holder|bezeichnung|titulaire|intestat|typ|\bart\b') => $isOther || $isPayer || $isPayee ? self::party($words) : Role::Ignored,
            $isOther, $isPayer && $isPayee => Role::PartyIban,
            $isPayer => Role::PayerIban,
            $isPayee => Role::PayeeIban,
            default => Role::SomeIban,
        };
    }

    private static function amount(string $words, bool $isAmount): Role
    {
        $is = static fn (string $pattern): bool => 1 === preg_match('/'.$pattern.'/', $words);
        $isCredit = $is(self::CREDIT);
        $isDebit = $is(self::DEBIT);

        return match (true) {
            $isAmount && $is('einzel|detail|teil|\bsub|\bsous|individu|singol|parzial') => Role::Detail,
            // An "Umsatz" can also be the text of the booking.
            $is('umsatz') && $is('art\b|typ\b|text|info|kateg') => Role::Text,
            $isCredit && $isDebit => $isAmount ? Role::Amount : Role::Direction,
            $isCredit => Role::Credit,
            $isDebit => Role::Debit,
            default => Role::Amount,
        };
    }

    private static function party(string $words): Role
    {
        $is = static fn (string $pattern): bool => 1 === preg_match('/'.$pattern.'/', $words);
        $isPayer = $is(self::PAYER);
        $isPayee = $is(self::PAYEE);

        return match (true) {
            $is('eigen|\bown\b|wallet|\bmein|\bmy\b|\bbank|datei|file|product|produkt') => Role::Ignored,
            // What is said about somebody is no name.
            $is('referenz(?!konto)|reference|\bid\b|adress|address|mail|strasse|\bort\b|place|city|country|\bland\b|kateg|categ|\bnr\b|nummer|number|text|zweck|ultimate|endg|abweichend') => Role::Text,
            $isPayer === $isPayee => Role::Party,
            $isPayer => Role::Payer,
            default => Role::Payee,
        };
    }

    /**
     * Lower case without accents, one blank between words, "ValutaDate" as two of them.
     */
    private static function words(string $header): string
    {
        $words = (string) preg_replace('/(?<=\p{Ll})(?=\p{Lu})/u', ' ', Currency::strip($header));
        $words = strtr(mb_strtolower($words), [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'à' => 'a', 'â' => 'a', 'á' => 'a', 'é' => 'e', 'è' => 'e',
            'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ì' => 'i', 'ô' => 'o', 'ò' => 'o', 'ù' => 'u', 'û' => 'u', 'ç' => 'c',
        ]);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $words));
    }
}
