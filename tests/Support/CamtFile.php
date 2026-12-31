<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * A small camt.053 file as a Swiss bank writes it, for import tests. Generated, never a real one.
 */
final class CamtFile
{
    /** @var list<string> */
    private array $entries = [];

    public function __construct(private readonly string $iban, private readonly string $currency = 'CHF')
    {
    }

    /**
     * @param string $amount e.g. "180.00"
     */
    public function credit(string $day, string $amount, string $payer, string $text = '', ?string $scor = null, ?string $bankId = null, ?string $payerIban = null): self
    {
        return $this->entry('CRDT', $day, $amount, $payer, $text, $scor, $bankId, $payerIban, false);
    }

    public function returned(string $day, string $amount, string $payer, string $text): self
    {
        return $this->entry('DBIT', $day, $amount, $payer, $text, null, null, null, true);
    }

    public function debit(string $day, string $amount, string $payee, string $text): self
    {
        return $this->entry('DBIT', $day, $amount, $payee, $text, null, null, null, false);
    }

    public function xml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt>'
            .'<GrpHdr><MsgId>M1</MsgId><CreDtTm>2026-03-31T06:00:00</CreDtTm></GrpHdr>'
            .'<Stmt><Id>S1</Id><CreDtTm>2026-03-31T06:00:00</CreDtTm><Acct><Id><IBAN>'.$this->iban.'</IBAN></Id><Ccy>'.$this->currency.'</Ccy></Acct>'
            .implode('', $this->entries).'</Stmt></BkToCstmrStmt></Document>';
    }

    private function entry(string $side, string $day, string $amount, string $payer, string $text, ?string $scor, ?string $bankId, ?string $payerIban, bool $isReversal): self
    {
        $x = static fn (string $value): string => htmlspecialchars($value, \ENT_XML1);
        // A return still names who had paid; other money out names who gets it.
        $party = 'CRDT' === $side || $isReversal ? 'Dbtr' : 'Cdtr';
        $money = '<Amt Ccy="'.$this->currency.'">'.$amount.'</Amt>';
        $ids = null === $bankId ? '' : '<AcctSvcrRef>'.$x($bankId).'</AcctSvcrRef>';
        $remittance = ('' === $text ? '' : '<Ustrd>'.$x($text).'</Ustrd>')
            .(null === $scor ? '' : '<Strd><CdtrRefInf><Tp><CdOrPrtry><Cd>SCOR</Cd></CdOrPrtry></Tp><Ref>'.$x($scor).'</Ref></CdtrRefInf></Strd>');
        $this->entries[] = '<Ntry>'.$money.'<CdtDbtInd>'.$side.'</CdtDbtInd>'.($isReversal ? '<RvslInd>true</RvslInd>' : '')
            .'<Sts><Cd>BOOK</Cd></Sts><BookgDt><Dt>'.$day.'</Dt></BookgDt><ValDt><Dt>'.$day.'</Dt></ValDt>'.$ids
            .'<BkTxCd><Domn><Cd>PMNT</Cd><Fmly><Cd>RCDT</Cd><SubFmlyCd>AUTT</SubFmlyCd></Fmly></Domn></BkTxCd>'
            .'<NtryDtls><TxDtls><Refs>'.$ids.'<EndToEndId>NOTPROVIDED</EndToEndId></Refs>'.$money.'<CdtDbtInd>'.$side.'</CdtDbtInd>'
            .'<RltdPties><'.$party.'><Pty><Nm>'.$x($payer).'</Nm></Pty></'.$party.'>'
            .(null === $payerIban ? '' : '<'.$party.'Acct><Id><IBAN>'.$payerIban.'</IBAN></Id></'.$party.'Acct>').'</RltdPties>'
            .('' === $remittance ? '' : '<RmtInf>'.$remittance.'</RmtInf>').'</TxDtls></NtryDtls></Ntry>';

        return $this;
    }
}
