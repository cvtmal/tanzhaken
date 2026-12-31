<?php

declare(strict_types=1);

namespace App\Tests\Functional\Payments;

use App\Courses\Entity\Enrollment;
use App\Payments\Entity\BankPayment;
use App\Payments\Entity\BankPaymentStatus;
use App\Payments\Entity\PassRequest;
use App\Payments\Repository\BankPaymentRepository;
use App\Payments\Service\Code\References;
use App\Tests\Factory\PassRequestFactory;
use App\Tests\Functional\Credits\CreditPages;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Helpers for the teacher's payment pages: an invented camt.053 file, an upload through the real
 * form, the stored payments and the flash message. Use in a WebTestCase with `#[ResetDatabase]`
 * and a `$client` that is logged in.
 */
trait PaymentPages
{
    use CreditPages;

    private static function asked(Enrollment $enrollment, int $amount = 18000): PassRequest
    {
        return PassRequestFactory::createOne(['enrollment' => $enrollment, 'amount' => $amount, 'now' => new \DateTimeImmutable('2026-03-02 18:00:00')]);
    }

    private static function reference(PassRequest $request): string
    {
        return References::creditorReference($request->getReferenceNumber());
    }

    /**
     * One entry of a statement. A negative amount is money the bank took back.
     *
     * @return array{string, string, string}
     */
    private static function entry(string $amount, string $payer, string $text): array
    {
        return [$amount, $payer, $text];
    }

    /**
     * @param array{string, string, string} ...$entries
     */
    private static function camt(array ...$entries): string
    {
        $xml = '';
        foreach ($entries as $i => [$amount, $payer, $text]) {
            $isReturn = str_starts_with($amount, '-');
            $party = \sprintf('<Dbtr><Pty><Nm>%s</Nm></Pty></Dbtr>', $payer);
            $xml .= \sprintf(
                '<Ntry><Amt Ccy="CHF">%s</Amt><CdtDbtInd>%s</CdtDbtInd>%s<Sts><Cd>BOOK</Cd></Sts><BookgDt><Dt>2026-03-04</Dt></BookgDt>'
                .'<NtryDtls><TxDtls><Refs><AcctSvcrRef>TEST-%s-%d</AcctSvcrRef></Refs><Amt Ccy="CHF">%1$s</Amt><CdtDbtInd>%2$s</CdtDbtInd>'
                .'<RltdPties>%s</RltdPties><RmtInf><Ustrd>%s</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry>',
                ltrim($amount, '-'), $isReturn ? 'DBIT' : 'CRDT', $isReturn ? '<RvslInd>true</RvslInd>' : '', hash('crc32b', $amount.$payer.$text), $i, $party, $text,
            );
        }

        return '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt>'
            .'<GrpHdr><MsgId>T1</MsgId><CreDtTm>2026-03-04T20:00:00</CreDtTm></GrpHdr><Stmt><Id>S1</Id>'
            .'<Acct><Id><IBAN>CH5800791123000889012</IBAN></Id><Ccy>CHF</Ccy></Acct>'.$xml.'</Stmt></BkToCstmrStmt></Document>';
    }

    /**
     * @param array<string, string> $files name => content
     */
    private function upload(array $files): Crawler
    {
        $form = $this->client->request('GET', '/payments')->selectButton('Read the file')->form();
        $uploads = [];
        foreach ($files as $name => $content) {
            $path = (string) tempnam(sys_get_temp_dir(), 'payments-test');
            file_put_contents($path, $content);
            $uploads[] = new UploadedFile($path, $name, test: true);
        }
        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), ['statement_upload' => ['files' => $uploads]]);
        if (!$this->client->getResponse()->isRedirect()) {
            return $this->client->getCrawler();
        }
        self::assertResponseRedirects('/payments', 303);

        return $this->client->followRedirect();
    }

    private function payment(BankPaymentStatus $status): BankPayment
    {
        $payments = self::getContainer()->get(BankPaymentRepository::class);
        self::assertInstanceOf(BankPaymentRepository::class, $payments);
        $found = $payments->findBy(['status' => $status]);
        self::assertCount(1, $found, 'One payment in the state '.$status->value);

        return $found[0];
    }

    private function toMessage(string $type, string $text): void
    {
        self::assertResponseRedirects('/payments', 303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-region .'.$type, $text);
    }

    private function balance(Enrollment $enrollment): int
    {
        return self::balanceOf($this->client, $this->teacher, $enrollment);
    }
}
