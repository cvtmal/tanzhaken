<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement;

/**
 * What banks in Switzerland, Germany, Austria and around call an incoming payment: "GUTSCHR. UEBERWEISUNG",
 * "SEPA-Dauerauftragsgutschrift", "Virement reçu". It says nothing about what the money is for.
 */
final class BankText
{
    /** One German word of such parts, spelled like isWord() wants it; no name and no purpose is made of them. */
    private const COMPOUND = '/^(?:sepa|echtzeit|instant|daurauftrags?|uberweisungs?|uberw|ubertrags?|zahlungs?|vergutungs?|gutschrifts?|eingangs?|eingehende?|giro|konto|bank|online|internet'
        .'|euro|inlands?|auslands?|fremd|sammler?|sammel|einzel|bar|bargeld|eil|blitz|geld|post|scheck|haben|termin|sofort|twint|qr|e)*'
        .'(?:gutsch(?:r(?:i(?:f(?:t(?:en)?)?)?)?)?|uberw(?:eisung(?:en)?)?|ubertrag|zahlung(?:en)?|e?ingang|e?inzahlung(?:en)?|vergutung(?:en)?|daurauftr(?:ag)?|auftrag|buchung)$/';

    private const WORDS = [
        'sepa', 'echtzeit', 'instant', 'inst', 'inland', 'ausland', 'euro', 'online', 'mobile', 'ebanking', 'banking', 'efinance', 'finance', 'twint', 'via', 'credit', 'transfer', 'transfers',
        'payment', 'payments', 'received', 'incoming', 'standing', 'order', 'deposit', 'paiement', 'virement', 'virements', 'versement', 'recu', 'entrant', 'instantane', 'permanent',
        'permanente', 'ordre', 'ordine', 'bonifico', 'bonifici', 'accredito', 'pagamento', 'ricevuto', 'entrata', 'istantaneo', 'giroconto', 'credito', 'eingegangene', 'eingegangen', 'eingehende',
        'empfangen', 'erhalten', 'fremdbank', 'kontoubertrag',
    ];

    /** Only where nothing else is written: people are called like that, or write it about something else. */
    private const BESIDE = [
        'gut', 'geld', 'bank', 'banqu', 'banca', 'post', 'postfinance', 'schalter', 'e', 'd', 'qr', 'aus', 'auf', 'von', 'vom', 'per', 'mit', 'ihr', 'ihre', 'zu', 'gunsten', 'konto', 'your', 'account',
        'from', 'to', 'en', 'de', 'du', 'votre', 'faveur', 'avis', 'a', 'vostro', 'favore', 'di', 'da', 'in', 'app', 'p2p', 'auftraggeber', 'eu', 'ch', 'at', 'direct', 'und', 'art', 'text', 'trf', 'ntrf', 'ct',
    ];

    /**
     * @param string $word lower case, without accents, "ü" and "ue" as "u"
     */
    public static function isWord(string $word): bool
    {
        return \in_array($word, self::WORDS, true) || 1 === preg_match(self::COMPOUND, $word);
    }

    /**
     * Whether this is only the bank's name for the kind of booking. Anything else in it, a name, a
     * reference, "Lohn" or "Storno", is worth reading.
     */
    public static function isKind(string $text): bool
    {
        $folded = \Normalizer::normalize(mb_strtolower(self::withoutQrBill($text)), \Normalizer::FORM_D);
        $folded = strtr((string) preg_replace('/\p{Mn}+/u', '', false === $folded ? $text : $folded), ['ae' => 'a', 'oe' => 'o', 'ue' => 'u']);
        $words = preg_split('/[^\p{L}\p{N}]+/u', $folded, -1, \PREG_SPLIT_NO_EMPTY) ?: [];

        return array_any($words, self::isWord(...))
            && array_all($words, static fn (string $word): bool => self::isWord($word) || \in_array($word, self::BESIDE, true) || 1 === preg_match('/^\d{1,3}$/', $word));
    }

    /**
     * "Gutschrift QR-Rechnung" speaks of the way it was paid, "Rechnung 17" of something else.
     */
    public static function withoutQrBill(string $text): string
    {
        return (string) preg_replace('/(?<!\pL)QR[ -]?(?:Rechnung(?:en)?|Einzahlungsschein|bill|facture|fattura)(?!\pL)/iu', ' QR ', $text);
    }
}
