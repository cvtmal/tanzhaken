<?php

declare(strict_types=1);

namespace App\Tests\Unit\Payments\Statement;

use App\Payments\Exception\UnreadableStatement;
use App\Payments\Service\Statement\ParsedStatement;
use App\Payments\Service\Statement\StatementLine;
use App\Payments\Service\Statement\StatementReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CamtTest extends TestCase
{
    private const ACCOUNT = 'CH2908999100200300401';
    private const PAYER = 'CH7308999700000000011';

    public function test_a_batch_is_split_into_its_payments(): void
    {
        $statement = $this->read(self::statement(self::entry('300.00', 'CRDT', self::batch(2)
            .self::details('100.00', 'Anna Muster', 'RF18TH')
            .self::details('200.00', 'Eva Huber', 'RF19TH'))));

        self::assertSame('camt.053.001.08', $statement->format);
        self::assertSame(self::ACCOUNT, $statement->accountIban);
        self::assertSame([10000, 20000], $this->amounts($statement));
        [$first, $second] = $statement->lines;
        self::assertSame('Anna Muster', $first->payerName);
        self::assertSame(self::PAYER, $first->payerIban);
        self::assertSame(['RF18TH'], $first->references);
        self::assertSame('Salsa Montag RF18TH Info', $first->text);
        self::assertSame('BANK-1', $first->bankReference);
        self::assertSame('Eva Huber', $second->payerName);
        self::assertSame('2026-03-05T00:00:00+00:00', $first->bookedOn->format('c'));
        self::assertFalse($first->isReversal);
    }

    public function test_details_that_do_not_add_up_make_the_entry_unreadable(): void
    {
        $statement = $this->read(self::statement(
            self::entry('300.00', 'CRDT', self::details('100.00', 'A', 'R1').self::details('100.00', 'B', 'R2'))
            .self::entry('50.00', 'CRDT', self::details('50.00', 'C', 'R3')),
        ));

        self::assertSame([5000], $this->amounts($statement));
        self::assertSame(1, $statement->unreadable);
    }

    public function test_a_batch_with_only_some_of_its_payments_is_unreadable(): void
    {
        $statement = $this->read(self::statement(self::entry('300.00', 'CRDT', self::batch(3).self::details('100.00', 'A', 'R1'))));

        self::assertSame([], $statement->lines);
        self::assertSame(1, $statement->unreadable);
    }

    public function test_money_out_of_which_only_some_payments_are_listed_is_one_line(): void
    {
        $details = '<TxDtls><RltdPties><Cdtr><Nm>Vermieter</Nm></Cdtr></RltdPties></TxDtls>';
        $statement = $this->read(self::statement(self::entry('300.00', 'DBIT', self::batch(3).$details)));
        self::assertSame([-30000], $this->amounts($statement));
        self::assertNull($statement->lines[0]->payerName);

        // Money in would hide somebody's payment.
        $in = $this->read(self::statement(self::entry('300.00', 'CRDT', self::batch(3).$details)));
        self::assertSame([], $in->lines);
        self::assertSame(1, $in->unreadable);
    }

    public function test_an_amount_of_zero_for_the_only_payment_is_not_given(): void
    {
        $statement = $this->read(self::statement(self::entry('300.00', 'CRDT', self::details('0', 'Anna', 'R1'))));
        self::assertSame([30000], $this->amounts($statement));
        self::assertSame('Anna', $statement->lines[0]->payerName);

        $two = $this->read(self::statement(self::entry('300.00', 'CRDT', self::details('0', 'A', 'R1').self::details('200.00', 'B', 'R2'))));
        self::assertSame([], $two->lines);
        self::assertSame(1, $two->unreadable);
    }

    public function test_an_entry_without_any_date_is_unreadable(): void
    {
        $entry = (string) preg_replace('~<BookgDt>.*</ValDt>~', '', self::entry('300.00', 'CRDT'));
        $statement = $this->read(self::statement($entry));

        self::assertSame([], $statement->lines);
        self::assertSame(1, $statement->unreadable);
    }

    public function test_the_banks_words_for_a_return_are_understood_without_a_code(): void
    {
        $entry = static fn (string $sign, string $text): string => str_replace('Info', $text, self::entry('95.00', $sign));
        $statement = $this->read(self::statement(
            $entry('DBIT', 'RÜCKLEITUNG RF18 Konto geschlossen').$entry('DBIT', 'Miete').$entry('CRDT', 'GUTSCHRIFT Storno Kurs'),
        ));

        self::assertSame([true, false, false], array_map(static fn (StatementLine $l): bool => $l->isReversal, $statement->lines));
    }

    public function test_only_the_account_of_the_statement_is_its_own(): void
    {
        $return = str_replace('<CdtDbtInd>CRDT</CdtDbtInd><RltdPties>', '<CdtDbtInd>DBIT</CdtDbtInd><RltdPties>', self::details('95.00', 'Anna', 'R1'));
        $file = self::statement(self::entry('95.00', 'DBIT', $return, extra: '<RvslInd>true</RvslInd>'));
        self::assertSame(self::ACCOUNT, $this->read($file)->accountIban);

        $number = str_replace('<Acct><Id><IBAN>'.self::ACCOUNT.'</IBAN></Id></Acct>', '<Acct><Id><Othr><Id>123</Id></Othr></Id></Acct><RltdAcct><Id><IBAN>'.self::PAYER.'</IBAN></Id></RltdAcct>', $file);
        $statement = $this->read($number);
        self::assertNull($statement->accountIban);
        self::assertSame([-9500], $this->amounts($statement));
        self::assertSame(self::PAYER, $statement->lines[0]->payerIban);
    }

    public function test_details_without_amounts_stay_one_line_with_everything_readable(): void
    {
        $details = '<TxDtls><RltdPties><Dbtr><Nm>Anna</Nm></Dbtr></RltdPties><RmtInf><Ustrd>Salsa</Ustrd></RmtInf></TxDtls>'
            .'<TxDtls><RltdPties><Dbtr><Nm>Eva</Nm></Dbtr></RltdPties><RmtInf><Strd><CdtrRefInf><Ref>RF9</Ref></CdtrRefInf></Strd></RmtInf></TxDtls>';
        $statement = $this->read(self::statement(self::entry('300.00', 'CRDT', $details)));

        self::assertSame([30000], $this->amounts($statement));
        self::assertSame('Anna Salsa Eva RF9 Info', $statement->lines[0]->text);
        self::assertNull($statement->lines[0]->payerName);
        self::assertSame(['RF9'], $statement->lines[0]->references);
    }

    public function test_charges_taken_off_explain_a_smaller_entry(): void
    {
        $charges = '<Chrgs><Rcrd><Amt Ccy="CHF">1.00</Amt><CdtDbtInd>DBIT</CdtDbtInd><ChrgInclInd>true</ChrgInclInd></Rcrd></Chrgs>';
        $statement = $this->read(self::statement(
            self::entry('299.00', 'CRDT', self::details('100.00', 'A', 'R1').self::details('200.00', 'B', 'R2'), extra: $charges),
        ));

        self::assertSame([10000, 20000], $this->amounts($statement));
    }

    public function test_an_exchanged_payment_has_the_amount_booked_on_the_account(): void
    {
        $details = '<TxDtls><AmtDtls><InstdAmt><Amt Ccy="EUR">100.00</Amt></InstdAmt></AmtDtls></TxDtls>';
        $statement = $this->read(self::statement(self::entry('94.35', 'CRDT', $details)));

        self::assertSame([9435], $this->amounts($statement));
        self::assertSame('CHF', $statement->lines[0]->currency);
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function statuses(): iterable
    {
        yield 'text' => ['BOOK', 1, 0];
        yield 'code' => ['<Cd>BOOK</Cd>', 1, 0];
        yield 'pending text' => ['PDNG', 0, 0];
        yield 'pending code' => ['<Cd>PDNG</Cd>', 0, 0];
        yield 'information' => ['<Cd>INFO</Cd>', 0, 0];
        yield 'none' => ['', 0, 1];
    }

    #[DataProvider('statuses')]
    public function test_only_booked_entries_are_read(string $status, int $lines, int $unreadable): void
    {
        $statement = $this->read(self::statement(self::entry('10.00', 'CRDT', status: $status)));

        self::assertCount($lines, $statement->lines);
        self::assertSame($unreadable, $statement->unreadable);
    }

    #[TestWith(['150,00'])]
    #[TestWith(['1.5E2'])]
    #[TestWith(['-150.00'])]
    #[TestWith(['150.005'])]
    #[TestWith([''])]
    public function test_an_amount_that_is_no_xml_decimal_is_unreadable(string $amount): void
    {
        $statement = $this->read(self::statement(self::entry($amount, 'CRDT')));

        self::assertSame([], $statement->lines);
        self::assertSame(1, $statement->unreadable);
    }

    public function test_money_out_names_the_creditor_and_a_reversal_is_flagged(): void
    {
        $parties = '<TxDtls><RltdPties><Dbtr><Pty><Nm>Tanz Lehrer</Nm></Pty></Dbtr><Cdtr><Pty><Nm>Vermieter</Nm></Pty></Cdtr></RltdPties></TxDtls>';
        $statement = $this->read(self::statement(
            self::entry('900.00', 'DBIT', $parties)
            .self::entry('900.00', 'CRDT', $parties, extra: '<RvslInd>true</RvslInd>'),
        ));

        self::assertSame([-90000, 90000], $this->amounts($statement));
        self::assertSame(['Vermieter', 'Vermieter'], array_map(static fn (StatementLine $l): ?string => $l->payerName, $statement->lines));
        self::assertSame([false, true], array_map(static fn (StatementLine $l): bool => $l->isReversal, $statement->lines));
    }

    public function test_the_direction_of_the_details_wins_over_the_entry(): void
    {
        $detail = static fn (string $amount, string $sign): string => "<TxDtls><Amt Ccy=\"CHF\">$amount</Amt><CdtDbtInd>$sign</CdtDbtInd></TxDtls>";
        $statement = $this->read(self::statement(self::entry('100.00', 'CRDT', $detail('150.00', 'CRDT').$detail('50.00', 'DBIT'))));

        self::assertSame([15000, -5000], $this->amounts($statement));
    }

    public function test_a_returned_payment_is_a_reversal(): void
    {
        $statement = $this->read(self::statement(self::entry('10.00', 'CRDT', '<TxDtls><RtrInf><Rsn><Cd>AC04</Cd></Rsn></RtrInf></TxDtls>')));

        self::assertTrue($statement->lines[0]->isReversal);
    }

    public function test_prefix_version_and_message_type_do_not_matter(): void
    {
        $xml = self::statement(self::entry('10.00', 'CRDT'));
        $xml = (string) preg_replace('~<(/?)(?=[A-Z])~', '<$1n0:', $xml);
        $xml = str_replace(['xmlns=', 'camt.053.001.08', 'BkToCstmrStmt', 'Stmt>'], ['xmlns:n0=', 'camt.054.001.13', 'BkToCstmrDbtCdtNtfctn', 'Ntfctn>'], $xml);
        $statement = $this->read($xml);

        self::assertSame('camt.054.001.13', $statement->format);
        self::assertSame([1000], $this->amounts($statement));
    }

    public function test_utf_16_and_a_leading_empty_line_are_read(): void
    {
        $xml = self::statement(self::entry('10.00', 'CRDT', self::details('10.00', 'Zoë Müller', 'R')));

        self::assertSame('Zoë Müller', $this->read("\r\n".$xml)->lines[0]->payerName);
        $utf16 = "\xFF\xFE".mb_convert_encoding(str_replace('UTF-8', 'UTF-16', $xml), 'UTF-16LE', 'UTF-8');
        self::assertSame('Zoë Müller', $this->read($utf16)->lines[0]->payerName);
    }

    public function test_a_booking_with_a_note_that_it_is_open_is_marked(): void
    {
        $entry = self::entry('180.00', 'CRDT');
        foreach (['Vorgemerkte Gutschrift' => true, 'Gutschrift avisiert' => true, 'Paiement en attente' => true, 'Gutschrift QR-Rechnung' => false] as $note => $isDoubtful) {
            $line = $this->read(self::statement(str_replace('<AddtlNtryInf>Info', "<AddtlNtryInf>$note", $entry)))->lines[0];
            self::assertSame($isDoubtful, $line->isDoubtful, $note);
        }
    }

    public function test_several_accounts_in_one_file_have_no_single_account(): void
    {
        $xml = self::statement(self::entry('10.00', 'CRDT'));
        $second = str_replace([self::ACCOUNT, '10.00'], [self::PAYER, '20.00'], self::between($xml, '<Stmt>', '</Stmt>'));
        $statement = $this->read(str_replace('</Stmt>', '</Stmt>'.$second, $xml));

        self::assertNull($statement->accountIban);
        self::assertSame([1000, 2000], $this->amounts($statement));
    }

    public function test_a_zip_with_the_same_day_as_053_and_054_counts_each_payment_once(): void
    {
        $entry = self::entry('300.00', 'CRDT', self::details('150.00', 'A', 'R1').self::details('150.00', 'A', 'R1'));
        $statement = self::statement($entry);
        $notification = str_replace(['camt.053', 'BkToCstmrStmt', 'Stmt>'], ['camt.054', 'BkToCstmrDbtCdtNtfctn', 'Ntfctn>'], $statement);
        $other = self::statement(str_replace('2026-03-05', '2026-03-06', self::entry('20.00', 'CRDT')));

        $parsed = $this->read(self::zip([
            '053.xml' => $statement, 'sub/054.XML' => $notification, 'other.xml' => $other,
            'readme.txt' => 'Hello', '__MACOSX/._053.xml' => "\0\1", 'pain.xml' => '<Document><CstmrPmtStsRpt/></Document>',
        ]));

        self::assertSame([15000, 15000, 2000], $this->amounts($parsed));
        self::assertSame('camt.053.001.08, camt.054.001.08', $parsed->format);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refused(): iterable
    {
        $xml = self::statement(self::entry('10.00', 'CRDT'));
        $entities = '<!DOCTYPE Document [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;"><!ENTITY c "&b;&b;&b;&b;&b;&b;&b;&b;">]>';

        yield 'external entity' => [
            str_replace(['?>', 'Salsa'], ['?><!DOCTYPE Document [<!ENTITY x SYSTEM "file:///etc/passwd">]>', '&x;'], $xml), UnreadableStatement::BROKEN,
        ];
        yield 'billion laughs' => [str_replace(['?>', 'Salsa'], ['?>'.$entities, '&c;'], $xml), UnreadableStatement::BROKEN];
        yield 'doctype in UTF-16' => [
            "\xFF\xFE".mb_convert_encoding(str_replace(['UTF-8', '?>'], ['UTF-16', '?>'.$entities], $xml), 'UTF-16LE', 'UTF-8'), UnreadableStatement::BROKEN,
        ];
        yield 'truncated' => [substr($xml, 0, -60), UnreadableStatement::BROKEN];
        yield 'truncated in the first entry' => [substr($xml, 0, (int) strpos($xml, 'CRDT')), UnreadableStatement::BROKEN];
        yield 'another XML' => ['<?xml version="1.0"?><html><body>Hello</body></html>', UnreadableStatement::UNKNOWN_FORMAT];
        yield 'payment order' => ['<Document><CstmrCdtTrfInitn><Stmt/></CstmrCdtTrfInitn></Document>', UnreadableStatement::UNKNOWN_FORMAT];
        yield 'zip without a statement' => [self::zip(['a.txt' => 'x', '[Content_Types].xml' => '<Types/>']), UnreadableStatement::UNKNOWN_FORMAT];
        yield 'zip with a broken statement' => [self::zip(['a.xml' => $xml, 'b.xml' => substr($xml, 0, -60)]), UnreadableStatement::BROKEN];
        yield 'broken zip' => [substr(self::zip(['a.xml' => $xml]), 0, 200), UnreadableStatement::BROKEN];
        yield 'zip bomb' => [self::zip(['a.xml' => '<a>'.str_repeat(' ', 30_000_000)]), UnreadableStatement::TOO_LARGE];
        yield 'too large' => [str_repeat(' ', StatementReader::MAX_BYTES + 1), UnreadableStatement::TOO_LARGE];
        yield 'empty' => ['', UnreadableStatement::EMPTY];
        yield 'only spaces' => ["\u{FEFF} \r\n\t", UnreadableStatement::EMPTY];
    }

    #[DataProvider('refused')]
    public function test_a_file_that_is_no_statement_is_refused(string $bytes, string $reason): void
    {
        try {
            $this->read($bytes);
            self::fail('The file was read.');
        } catch (UnreadableStatement $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function test_a_file_of_20_megabytes_is_streamed(): void
    {
        $details = str_repeat(self::details('1.00', 'Anna Muster', 'RF18TH'), 6000);
        $entries = str_repeat(self::entry('6000.00', 'CRDT', $details), 8);
        $xml = self::statement($entries);
        self::assertGreaterThan(20_000_000, \strlen($xml));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $started = hrtime(true);
        $statement = $this->read($xml);

        self::assertCount(48_000, $statement->lines);
        self::assertLessThan(150_000_000, memory_get_peak_usage() - $before);
        self::assertLessThan(20, (hrtime(true) - $started) / 1e9);
    }

    public function test_a_small_zip_cannot_keep_the_reader_busy(): void
    {
        // Two statements with 5,000 payments of one day and amount each, every one with another text.
        $files = [];
        foreach (['a', 'b'] as $file) {
            $entries = '';
            for ($i = 0; $i < 5000; ++$i) {
                $entries .= self::entry('1.00', 'CRDT', self::details('1.00', $file.$i, 'R'.$file.$i));
            }
            $files[$file.'.xml'] = self::statement($entries);
        }

        try {
            $this->read(self::zip($files));
            self::fail('The file was read.');
        } catch (UnreadableStatement $e) {
            self::assertSame(UnreadableStatement::TOO_LARGE, $e->reason);
        }
    }

    public function test_an_uploaded_zip_is_not_left_behind_when_memory_runs_out(): void
    {
        $dir = sys_get_temp_dir().'/statement-test-'.bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir.'/upload.zip', self::zip(['a.xml' => '<a>'.str_repeat(' ', 20_000_000)]));
        $code = 'require $argv[1]; (new App\Payments\Service\Statement\StatementReader())->read(file_get_contents($argv[2]));';
        $command = [\PHP_BINARY, '-d', 'memory_limit=16M', '-d', 'sys_temp_dir='.$dir, '-r', $code, \dirname(__DIR__, 4).'/vendor/autoload.php', $dir.'/upload.zip'];

        exec(implode(' ', array_map(escapeshellarg(...), $command)).' 2>&1', $output, $exit);
        $left = array_map(basename(...), glob($dir.'/*') ?: []);
        array_map(unlink(...), glob($dir.'/*') ?: []);
        rmdir($dir);

        self::assertSame(255, $exit);
        self::assertStringContainsString('Allowed memory size', implode('', $output));
        self::assertSame(['upload.zip'], $left);
    }

    public function test_more_bookings_than_the_limit_are_refused(): void
    {
        $entry = '<Ntry><Amt Ccy="CHF">1.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>2026-03-05</Dt></BookgDt></Ntry>';
        self::assertCount(1, $this->read(self::statement($entry))->lines);

        try {
            $this->read(self::statement(str_repeat($entry, StatementReader::MAX_LINES + 1)));
            self::fail('The file was read.');
        } catch (UnreadableStatement $e) {
            self::assertSame(UnreadableStatement::TOO_LARGE, $e->reason);
        }
    }

    private function read(string $bytes): ParsedStatement
    {
        return (new StatementReader())->read($bytes);
    }

    /**
     * @return list<int>
     */
    private function amounts(ParsedStatement $statement): array
    {
        return array_map(static fn (StatementLine $line): int => $line->amount, $statement->lines);
    }

    private static function statement(string $entries): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt>'
            .'<GrpHdr><MsgId>M1</MsgId></GrpHdr><Stmt><Id>S1</Id><Acct><Id><IBAN>'.self::ACCOUNT.'</IBAN></Id></Acct>'
            .$entries.'</Stmt></BkToCstmrStmt></Document>';
    }

    private static function entry(string $amount, string $sign, string $details = '', string $status = '<Cd>BOOK</Cd>', string $extra = ''): string
    {
        return "<Ntry><Amt Ccy=\"CHF\">$amount</Amt><CdtDbtInd>$sign</CdtDbtInd>$extra<Sts>$status</Sts>"
            .'<BookgDt><Dt>2026-03-05</Dt></BookgDt><ValDt><Dt>2026-03-04</Dt></ValDt><AcctSvcrRef>BANK-1</AcctSvcrRef>'
            ."<NtryDtls>$details</NtryDtls><AddtlNtryInf>Info</AddtlNtryInf></Ntry>";
    }

    private static function batch(int $count): string
    {
        return "<Btch><NbOfTxs>$count</NbOfTxs></Btch>";
    }

    private static function details(string $amount, string $name, string $reference): string
    {
        return "<TxDtls><Refs><EndToEndId>NOTPROVIDED</EndToEndId></Refs><Amt Ccy=\"CHF\">$amount</Amt><CdtDbtInd>CRDT</CdtDbtInd><RltdPties><Dbtr><Pty><Nm>$name</Nm></Pty></Dbtr>"
            .'<DbtrAcct><Id><IBAN>'.self::PAYER.'</IBAN></Id></DbtrAcct><CdtrAcct><Id><IBAN>'.self::ACCOUNT.'</IBAN></Id></CdtrAcct></RltdPties>'
            ."<RmtInf><Ustrd>Salsa</Ustrd><Ustrd>Montag</Ustrd><Strd><CdtrRefInf><Ref>$reference</Ref></CdtrRefInf></Strd></RmtInf></TxDtls>";
    }

    private static function between(string $text, string $start, string $end): string
    {
        $from = (int) strpos($text, $start);

        return substr($text, $from, (int) strpos($text, $end) + \strlen($end) - $from);
    }

    /**
     * @param array<string, string> $files
     */
    private static function zip(array $files): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}
