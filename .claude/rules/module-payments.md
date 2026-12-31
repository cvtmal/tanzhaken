---
paths:
  - "src/Payments/**"
  - "tests/**/Payments/**"
  - "templates/payments/**"
  - "translations/payments+intl-icu.en.yaml"
---

# Module `Payments`

- **Purpose:** a student whose pass has run out sees a payment code (Swiss QR-bill or EPC GiroCode) for the next one; the teacher uploads the bank's statement file and the payments credit the passes. The teacher spends almost no time on renewals and chases nobody.
- **May depend on:** Credits, Courses, Students, Account, Shared. Used by CheckIn (code after a check-in) and Dashboard (count of payments to check).
- **Tables:** `payment_profile`, `course_pass_price`, `pass_request`, `statement_import`, `bank_payment`.
- **Templates:** `templates/payments/**` (`public/` is the student's page). **Translation domain:** `payments` (`public:` is the student's page).

## Principles

- **A wrong credit is worse than a question.** What is not certain goes to "Please check"; nobody loosens a rule of the matcher to save the teacher a tap.
- **Off until set up.** Without an enabled `PaymentProfile` students see nothing of this module.
- **Never stored:** the uploaded file, its name (the name of a refused file is in the session until the next page), and every line that has nothing to do with a pass (only counted). **Stored:** payments that credited a pass, need the teacher, or would have credited one had the bank not taken them back (`BankPayment`, with payer and text; also after "Not for a pass"), counts per upload (`StatementImport`). The audit trail holds only the last four digits of the teacher's IBAN.
- Money is an integer in cents with a currency. A pass request keeps the price it was made with.

## How a payment finds its pass

- `PassRequest` = one asked-for pass of one enrollment; at most one open (`open_marker`, unique). Its 12 random digits are in the reference of the code, so the reference alone says who paid for what.
- `Service\Matching\PaymentMatcher` is pure (no database, no clock); its docblock is the specification. In short: (1) our reference with valid check digits and the exact amount, unless the text names another student; (2) our reference with one mistake, plus the name and the amount of the same open request; (3) without a reference only for a seat whose code was shown, or whose pass was used up, when the payment was made, by the full name of one student or an account that has paid for this seat, and only when every word of the text is understood; (4) one transfer for several named students whose passes add up to it. Any evidence for somebody else, another amount, a second payment or a pass added by hand → review with a `ReviewReason`. No evidence for a pass → ignored.
- An unknown word in a text is evidence against a match (a child we do not know, another purpose). `Matching\Words` holds the words we do know; add one only if it cannot be a name.
- Words are compared without accents ("ue" = "u"), names with them (`Words::spelled()`): Baur is not Bauer.
- `Matching\Returns` runs before the matcher: money that came and went back pays for nothing. In one upload both halves are put aside without a question; a return of a credited payment is always a question, also when only its text or our reference tells what it is.
- `Matching\SeenLines` recognises a payment in any other export of the bank (shorter id, address after the name). It never drops the second of two equal lines of one file. A line that may be known, with another day, is never credited, only asked.
- `StatementImports::importAll()` takes the files of one upload; each is one transaction, read completely or not at all. Importing it again changes nothing: unique (`teacher`, `fingerprint`, `occurrence`).
- `PassCredit` is the only place where a bank payment becomes a grant, through `CreditLedger`; the balance stays with `Balances`.

## Locking

- Every import, decision and undo takes `TeacherLock::acquire()` first in its transaction and reads the state again behind it: two tabs or two taps never credit twice. The second one gets `InvalidPaymentAction::ALREADY_DECIDED`.
- `settleByHand()` has no such state to look at: the confirm page sends the balance it showed, and another balance adds nothing. The undo page sends `PaymentReview::state()` in the same way.
- `offerFor()` takes the lock only when it has to create a request, and looks at the balance again behind it.

## The student's link

- `/p/{token}` stays while the pass is unpaid and ends 30 days after it was paid or settled (`PassRenewals::LINK_DAYS`): the one neutral 404. A replaced request ends with the one that was paid in its place.

## Audit

- `CreditLedger` only records `credit_grant.created`. Where the pass came from is told by `bank_payment.credited` (`PassCredit`, one per pass, with the grant and the `MatchBasis`) and `credit_grant.paid_another_way` (`settleByHand()`).

## Teacher pages

- Routes: `payments_index`, `payments_upload`; `payments_link(_create)`, `payments_settle(_save)` under `/payments/passes/{enrollmentId}`; `payments_choose|credit|added|dismiss|undo(_save)` under `/payments/received/{id}`; `payments_settings`, `payments_course_prices`, `payments_switch_off(_save)`. Plain POST buttons use the CSRF id `payments`; forms use `submit`.
- Everything works without JavaScript; confirm steps are pages. `assets/js/payment-link.js` only copies a link in place or opens the phone's share sheet.
- A new `ReviewReason`, `MatchBasis`, `InvalidPaymentAction` or `UnreadableStatement` constant needs its text: `review.reason.*`, `credited.basis.*`, `payments.refused.*`, `payments.import.error.*`.
- `Form\SettingsData` must refuse whatever `Service\Code\PaymentCodes` cannot make a code of: accounts in CH, LI, DE, AT only; DE and AT in EUR only; Latin letters in holder, postal code and town.
- `Form\Price` refuses an amount that could be read in two ways ("1,800") and anything above 5000.
- PHP's `upload_max_filesize` (2 MB by default) applies before `UploadType::MAX_SIZE` (5 MB); `public/.user.ini` raises it under PHP-FPM only.

## Measure

- `bin/console app:payments:figures` prints how many renewals are paid within 7 days of the code and how many payments are credited without the teacher, over all teachers. Counts only.

## Tests

- `tests/Integration/Payments/PaymentSimulationTest`: made-up schools whose truth is known, through real files; no pass may go wrong. Run it with many worlds (see its docblock) after every change of the matching, and read what it asks and ignores.
- `tests/Unit/Payments` (matcher, codes, reader, price), `tests/Functional/Payments` (`PaymentPages`: an invented camt.053 file, upload through the form). Factories: `PaymentProfileFactory`, `PassRequestFactory`; demo data: `foundry:load-fixtures renewals --append`.
- The repository is public: only invented names, the published example IBANs of `PaymentProfileFactory`, and never a real statement file.
