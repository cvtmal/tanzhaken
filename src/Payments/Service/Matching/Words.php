<?php

declare(strict_types=1);

namespace App\Payments\Service\Matching;

use App\Payments\Service\Statement\BankText;

/**
 * Names and texts as comparable words: lower case, no accents, and one spelling for "ü", "ue" and "u"
 * (banks print all three). The lists below are spelled like that too: "neu" is "neue", "steur" is "Steuer".
 */
final class Words
{
    /**
     * What people write when they pay for lessons.
     */
    private const PASS = [
        'abo', 'abonnement', 'abonnements', 'abos', 'zehnerkarte', 'zehnerabo', 'karte', 'pass', 'lektion', 'lektionen', 'stunden',
        'tanzstunden', 'kurs', 'tanzkurs', 'tanzen', 'tanz', 'dance', 'lessons', 'lesson', 'classes', 'course', 'cours', 'carnet',
        'lecons', 'corso', 'lezioni', 'abbonamento', 'zehner', 'block', 'zehnerblock', '10er', '10x', 'unterricht', 'kursgebuhr',
        'kursgebuhren', '10erabo', '10erkarte', '10erblock', '10erpass', 'karten', 'tanzkarte', 'tanzkarten', 'tanzabo', 'tanzabos', 'tanzpass', 'tanzstunde',
        'tanzunterricht', 'tanzlektionen', 'zehnerkarten', 'zehnerabos', 'zehnerpass', '10erkarten', '10erabos', 'kurskarte', 'kursabo', 'kurspass', 'kurskosten', 'kursgeld',
        'kursbeitrag', 'tanzkursgebuhr',
    ];

    /** The same put together: "Kursblock", "Zehnerkarten", "Tanzkursabo", "Kursverlangerung". */
    private const PASS_COMPOUND = '/^(?:10er|zehner|10|kurs|tanz|tanzkurs|unterrichts?|lektionen|lektions|stunden|abo)?(?:tanz|kurs|abo)?'
        .'(?:abos?|abonnements?|abonement|karten?|block|blocks|blocke|blocken|blockli|pass|passe|kurse?|lektion(?:en)?|unterricht|stunden?'
        .'|(?:kurs|tanz|unterrichts?|lektions|abo)(?:gebuhr(?:en)?|kosten|geld|beitrag|beitrage|verlangerung|erneurung|paket|serie|guthaben))$/';

    /**
     * Words that say the money is for something else, or for more than one pass.
     */
    private const OTHER_PURPOSE = [
        'workshop', 'workshops', 'miete', 'mietanteil', 'raummiete', 'saalmiete', 'rent', 'loyer', 'affitto', 'untermiete', 'nebenkosten',
        'kaution', 'depot', 'ruckzahlung', 'ruckerstattung', 'erstattung', 'refund', 'remboursement', 'rimborso', 'storno', 'gutschein',
        'voucher', 'geschenk', 'gift', 'cadeau', 'geburtstag', 'hochzeit', 'party', 'ball', 'show', 'auftritt', 'gage', 'honorar',
        'rechnung', 'invoice', 'facture', 'fattura', 'privatstunde', 'privatstunden', 'privatlektion', 'privatlektionen', 'einzelstunde',
        'einzelstunden', 'einzellektion', 'probelektion', 'probestunde', 'schnupperstunde', 'schuhe', 'shirt', 'tshirt', 'kleid', 'kostum',
        'ticket', 'tickets', 'eintritt', 'reise', 'camp', 'festival', 'weekend', 'wochenende', 'ferien', 'spende', 'donation', 'darlehen',
        'aushilfe', 'lohn', 'gehalt', 'salar', 'salary', 'rente', 'steur', 'versicherung', 'anzahlung', 'teilzahlung', 'rate', 'rest', 'restbetrag',
        'halfte', 'schulden', 'essen', 'dinner', 'lunch', 'benzin', 'fahrt', 'fahrgemeinschaft', 'taxi', 'hotel', 'musik', 'video', 'foto',
        'fotos', 'buch', 'mitgliederbeitrag', 'mitgliedsbeitrag', 'jahresbeitrag', 'verein', 'nachzahlung', 'intensivkurs', 'sonderkurs',
        'crashkurs', 'bootcamp', 'retreat', 'choreo', 'choreografie', 'firma', 'team', 'gruppe',
    ];

    /**
     * Banks' own words and small talk: they say nothing about the purpose.
     */
    private const NEUTRAL = [
        'notprovided', 'notavailable', 'gutschrift', 'daurauftrag', 'uberweisung', 'uberweisungsgutschrift', 'zahlung', 'zahlungseingang',
        'eingang', 'sepa', 'credit', 'transfer', 'payment', 'paiement', 'virement', 'versement', 'bonifico', 'accredito', 'pagamento',
        'vergutung', 'einzahlung', 'uberweisungsgutschr', 'echtzeit', 'echtzeituberweisung', 'instant', 'iban', 'bic', 'svwz', 'eref', 'kref',
        'mref', 'abwa', 'abwe', 'end', 'ref', 'referenz', 'reference', 'referenznummer', 'mitteilung', 'mitteilungen', 'verwendungszweck',
        'zahlungszweck', 'auftraggeber', 'absender', 'online', 'banking', 'mobile', 'ebanking', 'twint', 'von', 'vom', 'fur', 'for', 'pour',
        'per', 'der', 'die', 'das', 'den', 'dem', 'und', 'and', 'mit', 'bei', 'bis', 'ein', 'eine', 'einen', 'mein', 'meine', 'mon', 'the',
        'danke', 'dankeschon', 'vielen', 'dank', 'besten', 'merci', 'thanks', 'thank', 'you', 'grazie', 'liebe', 'lieber', 'lieben', 'gruss',
        'grusse', 'hallo', 'nachste', 'nachster', 'nachstes', 'neu', 'neus', 'neur', 'next', 'new', 'nouveau', 'nouvel', 'nuovo',
        'verlangerung', 'erneurung', 'renewal', 'renouvellement', 'rinnovo', 'zehn', 'ten', 'dix', 'dieci', 'mal', 'januar', 'janner', 'februar', 'marz',
        'april', 'mai', 'juni', 'juli', 'august', 'september', 'oktober', 'november', 'dezember', 'chf', 'eur', 'euro', 'franken',
        'absender', 'referenzen', 'sammelgutschrift', 'inland', 'ausland', 'fremdbank', 'auftrag', 'zahlungsauftrag', 'konto', 'betrag', 'kunde', 'herr', 'frau',
        'familie', 'fam', 'bitte', 'zum', 'zur', 'les', 'des', 'con', 'avec', 'del', 'della', 'mfg', 'freundliche', 'freundlichen', 'herzliche', 'herzlichen', 'viele',
        'schone', 'schonen', 'weitere', 'weiter', 'weitern', 'nochmals', 'nochmal', 'wieder', 'folge', 'verlangern', 'erneurn', 'erneut', 'kosten', 'spesen', 'gebuhren', 'frais', 'transaktion', 'transaktions', 'sonstiges', 'sonstige', 'kto', 'blz', 'girokonto', 'valuta', 'nachricht',
        'message', 'motif', 'causale', 'communication', 'comunicazione', 'remarqu', 'qrr', 'scor', 'zweck', 'grund', 'details',
    ];

    /** What banks write before a part of the text: "Zahlungsgrund:", "Kundenreferenz:", "Transaktionsnr.". */
    private const LABEL = '/^(?:zahlungs?|kunden?|auftrags?|buchungs?|transaktions?|mandats?|beleg|uberweisungs?|verwendungs?|konto|bank|auftraggeber|empfanger)'
        .'(?:referenz(?:en)?|ref|nr|nummer|text|grund|zweck|id|details?|datum|art|angaben?|information(?:en)?|info)$/';

    /**
     * Two letters that are words, as of() folds them ("rue" is "ru"). Any other pair may be a name: Jo, Bo, Al.
     */
    private const SHORT = [
        'ab', 'ag', 'am', 'an', 'at', 'da', 'de', 'di', 'do', 'du', 'en', 'er', 'es', 'et', 'id', 'il', 'im', 'in', 'is', 'ja', 'kw', 'la', 'le', 'lg', 'my', 'nr', 'of', 'ok',
        'on', 'qr', 'ru', 'sa', 'so', 'st', 'to', 'um', 'un', 'vg', 'we', 'zu',
    ];

    private const ACCENTS = ['ß' => 'ss', 'ø' => 'o', 'ł' => 'l', 'đ' => 'd', 'ð' => 'd', 'þ' => 'th', 'æ' => 'a', 'œ' => 'o', 'ı' => 'i'];

    /**
     * @return list<string>
     */
    public static function of(?string $text): array
    {
        $text = mb_strtolower($text ?? '');
        $text = strtr($text, self::ACCENTS);
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
        $text = (string) preg_replace('/\p{Mn}+/u', '', false === $decomposed ? $text : $decomposed);
        $text = strtr($text, ['ae' => 'a', 'oe' => 'o', 'ue' => 'u']);

        return preg_split('/[^\p{L}\p{N}]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The same words as of(), but "ü" is "ue": "Bauer" is not "Baur", and "Kühn" is not "Kuhn".
     *
     * @return list<string>
     */
    public static function spelled(?string $text): array
    {
        return self::split(strtr(self::compose($text), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue']));
    }

    /**
     * How a bank may write one word of a name, as spelled() reads it: "Müller" is also "Mueller" and "Muller".
     *
     * @return list<string>
     */
    public static function spellings(string $word): array
    {
        return array_values(array_unique([...self::spelled($word), ...self::split(self::compose($word))]));
    }

    /**
     * Whether every word of $needle is among the words of $haystack; false for an empty needle.
     *
     * @param list<string> $needle
     * @param list<string> $haystack
     */
    public static function contains(array $haystack, array $needle): bool
    {
        return [] !== $needle && [] === array_diff($needle, $haystack);
    }

    /**
     * Whether the word says nothing about a person or a purpose we do not know: small talk, words about
     * passes, numbers and ids.
     */
    public static function isKnown(string $word): bool
    {
        if (1 === preg_match('/\d/', $word)) {
            return true;
        }
        $words = match (mb_strlen($word)) {
            1 => ['a', 'd', 'e', 'l', 'o', 'u', 'x', 'y'],
            2 => self::SHORT,
            default => [...self::PASS, ...self::NEUTRAL],
        };

        return \in_array($word, $words, true) || (mb_strlen($word) > 2 && (self::isOfAPass($word) || BankText::isWord($word) || 1 === preg_match(self::LABEL, $word)));
    }

    /**
     * A word of every day: as a first name ("April", "Juli") or a family name ("Pass", "Ball") it proves nothing.
     */
    public static function isCommon(string $word): bool
    {
        return self::isOfAPass($word) || self::isNeutral($word) || \in_array($word, self::OTHER_PURPOSE, true);
    }

    private static function isOfAPass(string $word): bool
    {
        return \in_array($word, self::PASS, true) || 1 === preg_match(self::PASS_COMPOUND, $word);
    }

    private static function isNeutral(string $word): bool
    {
        return \in_array($word, self::NEUTRAL, true) || BankText::isWord($word) || 1 === preg_match(self::LABEL, $word);
    }

    /**
     * @param list<string> $words
     *
     * @return list<string> without small talk, words about passes, numbers and anything below three letters
     */
    public static function special(array $words): array
    {
        return array_values(array_filter($words, static fn (string $word): bool => mb_strlen($word) > 2
            && !self::isOfAPass($word) && !self::isNeutral($word) && 1 !== preg_match('/^\d+$/', $word)));
    }

    /**
     * @param list<string> $words
     *
     * @return list<string> without small talk, the bank's words, numbers and ids: to compare two texts
     */
    public static function meaning(array $words): array
    {
        return array_values(array_filter($words, static fn (string $word): bool => mb_strlen($word) > 1
            && (1 !== preg_match('/\d/', $word) || self::isOfAPass($word))
            && !self::isNeutral($word) && !\in_array($word, self::SHORT, true)));
    }

    /**
     * @param list<string> $words
     */
    public static function speakOfAPass(array $words): bool
    {
        return array_any($words, self::isOfAPass(...));
    }

    /**
     * @param list<string> $words
     */
    public static function speakOfSomethingElse(array $words): bool
    {
        return [] !== array_intersect($words, self::OTHER_PURPOSE);
    }

    /**
     * "3 Lektionen" and "2 x Abo" are not one pass of ten lessons, whatever the amount.
     */
    public static function countSomethingElse(string $text, int $lessons): bool
    {
        preg_match_all(
            '/(?<![\d.,:\/-])(\d{1,3})\s*(x|mal|abos?|karten|er(?=\P{L}|abo|karte|block|pass|kurs)|lektion|lesson|stunde|lecon|lezion|class|cours)/iu',
            self::compose($text), $matches, \PREG_SET_ORDER,
        );
        foreach ($matches as [, $number, $unit]) {
            $isOnePass = 1 === (int) $number && \in_array($unit, ['x', 'mal', 'abo'], true);
            if ((int) $number !== $lessons && !$isOnePass) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text without ids and the postal addresses that banks print after a payer's name.
     */
    public static function withoutAddress(string $text): string
    {
        return (string) preg_replace([
            // "Lindenweg 4, 3999 Musterlingen"
            '/[\p{L}.\'’-]+ \d{1,4} ?[a-z]?[,; ]+(?:[A-Z]{1,2}[- ])?\d{4,5} (?:(?:St|Ste|Sankt|Bad|La|Le|San|Santa)\.?[ -])?\p{L}[\p{L}.\'’-]*(?: (?:[A-Z]{2}|\d{1,2})\b)?/u',
            '/\b[A-Z]{6}[A-Z0-9]{2}XXX\b/',
            '/(?<!\S)(?=\S*\d)\S{12,}/u',
        ], ' ', BankText::withoutQrBill($text));
    }

    /**
     * Lower case, without accents except the two dots of the umlauts.
     */
    private static function compose(?string $text): string
    {
        $text = strtr(mb_strtolower($text ?? ''), self::ACCENTS);
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
        $text = (string) preg_replace('/(?!\x{308})\p{Mn}+/u', '', false === $decomposed ? $text : $decomposed);
        $composed = \Normalizer::normalize($text, \Normalizer::FORM_C);

        return false === $composed ? $text : $composed;
    }

    /**
     * @return list<string>
     */
    private static function split(string $text): array
    {
        $text = strtr($text, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ë' => 'e', 'ï' => 'i', 'ÿ' => 'y']);

        return preg_split('/[^\p{L}\p{N}]+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
