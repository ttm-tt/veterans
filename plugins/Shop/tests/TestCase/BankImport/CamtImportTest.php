<?php
declare(strict_types=1);

namespace Shop\Test\TestCase\BankImport;

use PHPUnit\Framework\TestCase;
use Shop\BankImport\BankImportException;
use Shop\BankImport\CamtImport;

class CamtImportTest extends TestCase
{
	/**
	 * camt.053 version 2019 (001.08): <Sts><Cd>, <Dbtr><Pty><Nm>
	 */
	private function camt053v08(string $entries, string $iban = 'AT611904300234573201'): string
	{
		return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08">
  <BkToCstmrStmt>
    <GrpHdr><MsgId>1</MsgId><CreDtTm>2026-12-29T08:00:00</CreDtTm></GrpHdr>
    <Stmt>
      <Id>1</Id>
      <Acct><Id><IBAN>$iban</IBAN></Id></Acct>
      $entries
    </Stmt>
  </BkToCstmrStmt>
</Document>
XML;
	}

	private function entryV08(string $amount, string $cdtDbt = 'CRDT', string $status = 'BOOK', string $text = 'Invoice 2026-00042', int $tx = 1): string
	{
		$details = '';
		for ($i = 0; $i < $tx; $i++) {
			$details .= <<<XML
          <TxDtls>
            <Refs><EndToEndId>NOTPROVIDED</EndToEndId></Refs>
            <RltdPties>
              <Dbtr><Pty><Nm>Max Muster</Nm></Pty></Dbtr>
              <DbtrAcct><Id><IBAN>DE89370400440532013000</IBAN></Id></DbtrAcct>
            </RltdPties>
            <RmtInf><Ustrd>$text</Ustrd></RmtInf>
          </TxDtls>
XML;
		}

		return <<<XML
      <Ntry>
        <Amt Ccy="EUR">$amount</Amt>
        <CdtDbtInd>$cdtDbt</CdtDbtInd>
        <Sts><Cd>$status</Cd></Sts>
        <BookgDt><Dt>2026-12-28</Dt></BookgDt>
        <ValDt><Dt>2026-12-28</Dt></ValDt>
        <AcctSvcrRef>REF-$amount</AcctSvcrRef>
        <NtryDtls>
$details
        </NtryDtls>
      </Ntry>
XML;
	}

	public function testParseCredit(): void
	{
		$result = (new CamtImport())->parse($this->camt053v08($this->entryV08('120')));

		$this->assertSame('camt.053.001.08', $result['format']);
		$this->assertSame('AT611904300234573201', $result['account']);
		$this->assertCount(1, $result['entries']);

		$entry = $result['entries'][0];
		$this->assertSame('2026-12-28', $entry['booking_date']);
		$this->assertSame('120.00', $entry['amount']);
		$this->assertSame('EUR', $entry['currency']);
		$this->assertSame('Max Muster', $entry['name']);
		$this->assertSame('DE** **** **** **** **30 00', $entry['iban']);
		$this->assertSame('Invoice 2026-00042', $entry['text']);
		$this->assertSame('REF-120', $entry['reference']);
		$this->assertFalse($entry['batch']);
	}

	public function testSkipDebitsAndPending(): void
	{
		$entries = $this->entryV08('10.00', 'DBIT')
			. $this->entryV08('20.00', 'CRDT', 'PDNG')
			. $this->entryV08('30.00');

		$result = (new CamtImport())->parse($this->camt053v08($entries));

		$this->assertCount(1, $result['entries']);
		$this->assertSame('30.00', $result['entries'][0]['amount']);
	}

	public function testBatchBooking(): void
	{
		$result = (new CamtImport())->parse($this->camt053v08($this->entryV08('240.00', 'CRDT', 'BOOK', 'x', 2)));

		$this->assertTrue($result['entries'][0]['batch']);
	}

	/**
	 * camt.053 version 2009 (001.02): <Sts>BOOK</Sts>, <Dbtr><Nm>, text in AddtlNtryInf
	 */
	public function testParseOldVersion(): void
	{
		$xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02">
  <BkToCstmrStmt>
    <Stmt>
      <Acct><Id><IBAN>AT611904300234573201</IBAN></Id></Acct>
      <Ntry>
        <Amt Ccy="EUR">55.5</Amt>
        <CdtDbtInd>CRDT</CdtDbtInd>
        <Sts>BOOK</Sts>
        <BookgDt><DtTm>2026-11-03T10:15:00</DtTm></BookgDt>
        <NtryDtls><TxDtls>
          <RltdPties><Dbtr><Nm>Erika   Muster</Nm></Dbtr></RltdPties>
        </TxDtls></NtryDtls>
        <AddtlNtryInf>RE 2026/42
 Erika Muster</AddtlNtryInf>
      </Ntry>
    </Stmt>
  </BkToCstmrStmt>
</Document>
XML;

		$entry = (new CamtImport())->parse("\xEF\xBB\xBF" . $xml)['entries'][0];

		$this->assertSame('2026-11-03', $entry['booking_date']);
		$this->assertSame('55.50', $entry['amount']);
		$this->assertSame('Erika Muster', $entry['name']);
		$this->assertSame('', $entry['iban']);
		$this->assertSame('RE 2026/42 Erika Muster', $entry['text']);
	}

	public function testNotCamt(): void
	{
		$this->expectException(BankImportException::class);
		(new CamtImport())->parse('<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.001.001.09"/>');
	}

	public function testInvalidXml(): void
	{
		$this->expectException(BankImportException::class);
		(new CamtImport())->parse('this is not xml');
	}

	public function testDoctypeRefused(): void
	{
		$this->expectException(BankImportException::class);
		(new CamtImport())->parse('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "b">]>'
			. '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"/>');
	}
}
