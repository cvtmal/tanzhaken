<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Csv;

/**
 * What banks call their columns in German, French, Italian and English.
 */
final class HeaderWords
{
    /** @var array<string, list<string>> by the name of the role */
    private const WORDS = [
        'Booking' => ['Execution date', 'Date d\'exécution', 'Data di esecuzione', 'Ausführungsdatum',
            'Buchungstag', 'Buchungsdatum', 'Buchung', 'Buch.-Datum', 'Buchungstag/Datum', 'Datum Buchung', 'Gebucht am', 'Verbuchungsdatum',
            'Booked At', 'Booking Date', 'Booking', 'Completed Date', 'Posting Date', 'Date booked', 'Entry date',
            'Date de comptabilisation', 'Date comptable', 'Date d\'écriture', 'Date de l\'écriture', 'Date d\'opération', 'Date de l\'opération',
            'Date opération', 'Date de passation', 'Date de réservation', 'Comptabilisation', 'Date de comptabilité',
            'Data contabile', 'Data di contabilizzazione', 'Data registrazione', 'Data di registrazione', 'Data operazione', 'Data dell\'operazione',
            'Data di contabilità', 'Contabilizzazione',
        ],
        'Date' => ['Datum', 'Date', 'Data'],
        'Value' => [
            'Valuta', 'Valutadatum', 'Valuta Datum', 'Valuta Date', 'Wertstellung', 'Wertstellungsdatum', 'Wertstellungstag', 'Wert', 'Wertdatum',
            'Wertstellung (Valuta)', 'Value date', 'Value', 'Valeur', 'Date de valeur', 'Date valeur', 'Data valuta', 'Data di valuta', 'Data valore',
        ],
        'Trade' => ['Data dell\'ordine', 'Order date',
            'Abschlussdatum', 'Abschluss', 'Trade date', 'Date de transaction', 'Date de la transaction', 'Date de conclusion', 'Started Date', 'Transaktionsdatum',
            'Transaction date', 'Data di transazione', 'Data transazione', 'Data della transazione', 'Kaufdatum', 'Belegdatum', 'Data di chiusura', 'Auftragsdatum',
        ],
        'Amount' => [
            'Betrag', 'Umsatz', 'Umsatzbetrag', 'Buchungsbetrag', 'Amount', 'Montant', 'Importo', 'Credit/Debit Amount', 'Gutschrift/Belastung', 'Belastung/Gutschrift',
            'Gutschrift/Lastschrift', 'Lastschrift/Gutschrift', 'Betrag in Kontowährung', 'Betrag (Kontowährung)', 'Transaction amount', 'Transaktionsbetrag',
            'Amount in account currency', 'Montant de la transaction', 'Montant crédit/débit', 'Montant de l\'opération', 'Importo movimento', 'Kontobewegung', 'Crédit/Débit', 'Débit/Crédit',
            'Importo della transazione', 'Importo operazione', 'Accredito/Addebito', 'Addebito/Accredito', 'Betrag netto',
        ],
        'Credit' => ['Importo di accredito', 'Montant crédité',
            'Gutschrift', 'Gutschriften', 'Gutschriftsbetrag', 'Haben', 'Betrag Haben', 'Haben-Betrag', 'Eingang', 'Eingänge', 'Einnahme', 'Einnahmen', 'Einzahlung', 'Einzahlungen', 'Zugang',
            'Credit', 'Credits', 'Credit amount', 'Money in', 'Paid in', 'Deposit', 'Deposits', 'Crédit', 'Crédits', 'Montant crédit', 'Montant au crédit', 'Avoir', 'Entrées',
            'Accredito', 'Accrediti', 'Accreditamento', 'Avere', 'Entrate', 'Entrata', 'Importo accredito', 'Bonifico in entrata',
        ],
        'Debit' => ['Importo di addebito', 'Montant débité',
            'Belastung', 'Belastungen', 'Belastungsbetrag', 'Lastschrift', 'Lastschriften', 'Soll', 'Betrag Soll', 'Soll-Betrag', 'Ausgang', 'Ausgänge', 'Ausgabe', 'Ausgaben', 'Auszahlung',
            'Auszahlungen', 'Abgang', 'Debit', 'Debits', 'Debit amount', 'Money out', 'Paid out', 'Withdrawal', 'Withdrawals', 'Débit', 'Débits', 'Montant débit', 'Montant au débit',
            'Doit', 'Sorties', 'Addebito', 'Addebiti', 'Debito', 'Dare', 'Uscite', 'Uscita', 'Importo addebito',
        ],
        'Detail' => [
            'Einzelbetrag', 'Betrag Einzelzahlung', 'Einzelzahlung', 'Betrag Detail', 'Detailbetrag', 'Teilbetrag', 'Betrag Einzelbuchung', 'Individual amount', 'Detail amount', 'Amount details', 'Sub-amount', 'Subamount', 'Single amount',
            'Sous-montant', 'Montant détail', 'Montant détails', 'Montant du détail', 'Montant individuel', 'Importo dettaglio', 'Importo dettagli', 'Importo parziale', 'Importo singolo', 'Importo individuale',
        ],
        'Direction' => [
            'S/H', 'SH', 'H/S', 'Soll/Haben', 'Haben/Soll', 'Soll-/Haben-Kennung', 'Soll/Haben-Kennzeichen', 'Soll-Haben-Kennzeichen', 'SH-Kennzeichen', 'Kennzeichen', 'CR/DR', 'DR/CR', 'D/C', 'C/D', 'DC', 'CD',
            'Credit/Debit', 'Debit/Credit', 'Credit Debit Indicator', 'CdtDbtInd', 'Vorzeichen', 'Sens', 'Segno', 'Dare/Avere', 'Buchungskennzeichen',
        ],
        'Currency' => ['Mon.', 'Monn.', 'Debit currency', 'Credit currency', 'Curr.',
            'Währung', 'Whg', 'Whg.', 'Whrg', 'Whrg.', 'Währungscode', 'Kontowährung', 'WKZ', 'Currency', 'Currency code', 'Account currency', 'CCY', 'Devise', 'Monnaie', 'Monn.', 'Divisa', 'Moneta',
            'Währung Betrag', 'Transaction currency', 'Valuta (Währung)',
        ],
        'Balance' => [
            'Saldo', 'Saldo in', 'Kontostand', 'Kontosaldo', 'Buchungssaldo', 'Neuer Saldo', 'Laufender Saldo', 'Saldo nach Buchung', 'Saldo nach Umsatz', 'Balance', 'Running Balance', 'Account balance', 'Solde', 'Solde après opération',
            'Saldo contabile', 'Saldo progressivo', 'Zwischensaldo', 'Balance after transaction', 'Saldo nach Transaktion',
        ],
        'Party' => ['Name Auftraggeber / Begünstigter', 'Name Begünstigter / Auftraggeber',
            'Begünstigter/Zahlungspflichtiger', 'Begünstigter / Auftraggeber', 'Auftraggeber / Begünstigter', 'Auftraggeber/Empfänger', 'Auftraggeber/in / Empfänger/in', 'Empfänger/Auftraggeber', 'Sender / Empfänger', 'Empfänger / Sender',
            'Name Zahlungsbeteiligter', 'Zahlungsbeteiligter', 'Empfänger/Zahlungspflichtiger', 'Auftraggeber/Zahlungsempfänger', 'Zahlungspflichtiger/Empfänger', 'Zahlungspflichtiger/Zahlungsempfänger', 'Partnername', 'Partner Name', 'Partner', 'Zahlungspartner', 'Geschäftspartner', 'Transaktionspartner',
            'Gegenpartei', 'Gegenkonto Name', 'Name Gegenkonto', 'Name des Partners', 'Kontrahent', 'Name', 'Counterparty', 'Counterparty name', 'Beneficiary / Originator', 'Payer/Payee', 'Payee/Payer',
            'Payee', 'Contrepartie', 'Nom de la contrepartie', 'Nom', 'Controparte', 'Nome controparte', 'Empfänger 1', 'Empfänger 2', 'Donneur d\'ordre / Bénéficiaire', 'Bénéficiaire / Donneur d\'ordre', 'Ordinante/Beneficiario', 'Beneficiario/Ordinante',
        ],
        'Payer' => [
            'Auftraggeber', 'Auftraggebername', 'Name Auftraggeber', 'Zahlungspflichtiger', 'Zahlungspflichtige', 'Name Zahlungspflichtiger', 'Einzahler', 'Zahler', 'Absender', 'Payer', 'Payer Name', 'Sender', 'Debtor', 'Debtor name', 'Donneur d\'ordre', 'Débiteur', 'Expéditeur',
            'Payeur', 'Ordinante', 'Debitore', 'Pagatore', 'Mittente',
        ],
        'Payee' => [
            'Empfänger', 'Empfängername', 'Name Empfänger', 'Zahlungsempfänger', 'Zahlungsempfängerin', 'Begünstigter', 'Payee Name', 'Recipient', 'Beneficiary', 'Creditor', 'Creditor name', 'Bénéficiaire', 'Destinataire', 'Créancier', 'Beneficiario',
            'Destinatario', 'Creditore',
        ],
        'PartyIban' => ['Kontoverbindung des Partners', 'Konto / Bank',
            'Kontonummer/IBAN', 'IBAN/Kontonummer', 'IBAN / Konto-Nr.', 'IBAN Zahlungsbeteiligter', 'Partner IBAN', 'IBAN Partner', 'IBAN des Partners', 'Gegenkonto', 'Gegenkonto IBAN', 'IBAN Gegenkonto', 'IBAN Gegenpartei', 'Gegenpartei IBAN', 'Counterparty IBAN', 'Counterparty account',
            'IBAN contrepartie', 'IBAN de la contrepartie', 'IBAN controparte', 'Kontonummer Gegenkonto',
        ],
        'PayerIban' => ['Auftraggeber IBAN/Kto.Nr.', 'Auftraggeber IBAN', 'IBAN Auftraggeber', 'IBAN Zahlungspflichtiger', 'Payer IBAN', 'Debtor IBAN', 'Payer Account Number', 'IBAN donneur d\'ordre', 'IBAN du donneur d\'ordre', 'IBAN ordinante', 'Auftraggeberkonto'],
        'PayeeIban' => ['Empfänger IBAN/Kto.Nr.', 'Empfänger IBAN', 'IBAN Empfänger', 'IBAN Zahlungsempfänger', 'IBAN Begünstigter', 'Empfängerkonto', 'Payee IBAN', 'Creditor IBAN', 'Payee Account Number', 'IBAN bénéficiaire', 'IBAN du bénéficiaire', 'IBAN beneficiario'],
        'SomeIban' => ['IBAN', 'Kontonummer', 'Konto', 'Konto-Nr.', 'Kontonr.', 'Account number', 'Account', 'Compte', 'Numéro de compte', 'N° de compte', 'Conto', 'Numero di conto', 'Numero conto'],
        'OwnIban' => ['Auftragskonto', 'IBAN Auftragskonto', 'IBAN Kontoinhaber', 'IBAN Auftraggeberkonto', 'Eigene IBAN', 'Own IBAN', 'Konto IBAN', 'IBAN Konto', 'Account IBAN'],
        'BankReference' => [
            'Transaktions-Nr.', 'Transaktionsnummer', 'Transaktionsnr.', 'Transaktions-ID', 'Transaktionsreferenz', 'Buchungsreferenz', 'Buchungsnummer', 'Buchungs-ID', 'Buchungs-Nr.', 'ZKB-Referenz', 'Bankreferenz', 'Referenz Bank', 'Umsatz-ID', 'Transaktionscode',
            'Archivierungsreferenz', 'Transaction no.', 'Transaction number', 'Transaction ID', 'TransactionID', 'TransferWise ID', 'Bank reference', 'N° de transaction', 'No de transaction', 'Numéro de transaction', 'Référence ZKB', 'Référence bancaire', 'Numero di transazione', 'N. di transazione',
            'N. transazione', 'Riferimento ZKB', 'ZKB reference', 'Riferimento banca', 'ID',
        ],
        'Status' => ['Status', 'State', 'Info', 'Buchungsstatus', 'Umsatzstatus', 'Statut', 'État', 'Stato', 'Booking status'],
        'Type' => ['Type of transaction', 'Tipo di ordine', 'Auftragsart', 'Activity type', 'Transaction Details Type', 'Buchungstext', 'Umsatzart', 'Umsatztyp', 'Vorgang', 'Bewegungstyp', 'Buchungsart', 'Transaktionsart', 'Transaktionstyp', 'Transaction type', 'Type', 'Typ', 'Tipo', 'Type de mouvement', 'Type de transaction', 'Tipo di movimento', 'Tipo di transazione'],
        'Text' => ['Notification text', 'Testo di contabilizzazione', 'Testo di registrazione', 'Numero di ordine', 'Numero di riferimento', 'Footnotes', 'Notes de bas de page', 'Note a piè di pagina', 'Payment Details', 'Buchungs-Info', 'Umsatztext', 'Activity name', 'Transactions', 'Mitteilung / Referenz', 'Zusatzinfos Buchung', 'Zusatzinfos Transaktion', 'Senderreferenz', 'Endschuldner', 'Name des ultimate Partners', 'Auftraggeberreferenz', 'Eigene Referenz',
            'Verwendungszweck', 'Zahlungszweck', 'Zahlungsgrund', 'Zahlungsreferenz', 'Mitteilung', 'Mitteilungen', 'Avisierungstext', 'Text', 'Beschreibung', 'Beschreibung1', 'Beschreibung2', 'Beschreibung3', 'Description', 'Description1', 'Description2', 'Description3',
            'Vorgang/Verwendungszweck', 'Buchungs-Details', 'Buchungsdetails', 'Details', 'Bemerkung', 'Notiz', 'Interne Notiz', 'Kundenreferenz', 'Kundenreferenz (End-to-End)', 'Referenznummer', 'Referenz', 'Mandatsreferenz', 'Gläubiger-ID', 'Sammlerreferenz',
            'Payment Reference', 'Reference', 'Message', 'Subject', 'Texte de notification', 'Texte comptable', 'Libellé', 'Communication', 'Communications', 'Motif du paiement', 'Texte', 'Référence', 'Testo di avviso', 'Testo', 'Descrizione', 'Causale', 'Comunicazione', 'Comunicazioni', 'Riferimento', 'Fussnoten',
        ],
        'Category' => ['Kategorie', 'Unterkategorie', 'Hauptkategorie', 'Category', 'Subcategory', 'Categoria', 'Catégorie', 'Label', 'Tag', 'Tags', 'Etichetta', 'Stichwörter'],
        'Ignored' => ['Ora dell\'operazione', 'Orario', 'Umsatzzeit', 'Auszugsnummer', 'Partner BIC', 'Original Auftragsbetrag', 'Entgeltinformationen', 'Valutasaldo', 'Buchungszeitpunkt', 'Date Time', 'Exchange To Amount', 'Fees/Commission', 'Quantity', 'Price per unit', 'Buy/Sell', 'Asset', 'Card number', 'Eigener Kontoname', 'Auftraggeber BIC/BLZ', 'Empfänger BIC/BLZ', 'Name des ultimate Auftraggebers',
            'Abschlusszeit', 'Uhrzeit', 'Zeit', 'Zeitzone', 'Trade time', 'Time', 'Heure', 'Heure de transaction', 'Heure de conclusion', 'Ora', 'Ora di chiusura',
            'Lastschrift Ursprungsbetrag', 'Auslagenersatz Rücklastschrift', 'Fremde Gebühren', 'Gebühr', 'Gebühren', 'Fee', 'Total fees', 'Anzahl der Aufträge', 'Anzahl der Schecks', 'Umsatz geteilt',
            'Original amount', 'Amount (Foreign Currency)', 'Type Foreign Currency', 'Original currency', 'Exchange rate', 'Exchange From', 'Exchange To', 'Wechselkurs', 'Kurs', 'Devisenkurs', 'Umrechnungskurs', 'Taux de change', 'Tasso di cambio',
            'Devisenkurs zum Originalbetrag in Abrechnungswährung', 'Betrag Originalwährung', 'Originalbetrag', 'Originalwährung', 'Betrag in Fremdwährung', 'Fremdwährung', 'Montant original', 'Importo originale',
            'BIC', 'BIC (SWIFT-Code)', 'BIC/SWIFT', 'SWIFT', 'BIC / BLZ', 'BLZ', 'Bankleitzahl', 'BIC (SWIFT-Code) Zahlungsbeteiligter', 'Auftraggeber BLZ', 'Empfänger BLZ',
            'Bezeichnung Auftragskonto', 'BIC Auftragskonto', 'Bankname Auftragskonto', 'Bankleitzahl Auftraggeberkonto', 'Account Name', 'Own Account Name', 'Kontoname', 'Kontoinhaber', 'Bewertungsdatum', 'Bankbeziehung', 'Portfolio', 'Produkt', 'Product', 'Datum von', 'Datum bis',
        ],
    ];

    /** @var array<string, Role|null> */
    private static array $seen = [];

    /** @var array<string, Role>|null */
    private static ?array $roles = null;

    /**
     * The role of a header cell; null for a word no bank we know uses.
     */
    public static function role(string $cell): ?Role
    {
        // Every booking is looked at as if it were a header: remember the last words, not all of them.
        if (!\array_key_exists($cell, self::$seen)) {
            self::$seen = \count(self::$seen) > 500 ? [] : self::$seen;
            self::$seen[$cell] = self::find($cell);
        }

        return self::$seen[$cell];
    }

    private static function find(string $cell): ?Role
    {
        $roles = self::$roles ??= self::build();

        $key = CsvText::key(Currency::strip($cell));

        // GLS and others spread the purpose over up to 14 columns.
        return $roles[$key] ?? $roles[CsvText::key($cell)] ?? (preg_match('/^(vwz|verwendungszweck)\d+$/', $key) ? Role::Text : null);
    }

    /**
     * @return array<string, Role>
     */
    private static function build(): array
    {
        $roles = [];
        foreach (self::WORDS as $name => $words) {
            $role = \constant(Role::class.'::'.$name);
            foreach ($words as $word) {
                $roles[CsvText::key($word)] ??= $role;
            }
        }

        return $roles;
    }
}
