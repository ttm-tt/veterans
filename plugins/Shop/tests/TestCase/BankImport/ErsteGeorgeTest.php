<?php
declare(strict_types=1);

namespace Shop\Test\TestCase\BankImport;

use PHPUnit\Framework\TestCase;
use Shop\BankImport\BankImportException;
use Shop\BankImport\BankImportFactory;
use Shop\BankImport\Csv\ErsteGeorge;

/**
 * Test data is invented, the structure follows a real George export.
 */
class ErsteGeorgeTest extends TestCase
{
	private const HEADER = '"Buchungsdatum","Partnername","Partner IBAN","BIC/SWIFT","Partner Kontonummer","Bankleitzahl",'
		. '"Betrag","Währung","Buchungs-Details","Eigener Kontoname","Eigene IBAN","Empfänger-Überprüfung",'
		. '"Diese IBAN ist registriert auf"';

	private function file(array $lines, bool $utf16 = true): string
	{
		$content = implode("\r\n", array_merge([self::HEADER], $lines)) . "\r\n";

		return $utf16
			? "\xFF\xFE" . mb_convert_encoding($content, 'UTF-16LE', 'UTF-8')
			: "\xEF\xBB\xBF" . $content;
	}

	private function line(string $date, string $name, string $iban, string $amount, string $text, string $currency = 'EUR'): string
	{
		return sprintf('"%s","%s","%s","","","","%s","%s","%s","Girokonto","AT611904300234573201","",""',
			$date, $name, $iban, $amount, $currency, $text);
	}

	public function testParse(): void
	{
		$content = $this->file([
			$this->line('30.12.2026', 'SUPERMARKT 0815', '', '-28,21', 'POS SUPERMARKT'),
			$this->line('28.12.2026', 'Max Müller', 'DE89370400440532013000', '1.234,50', 'Rechnung 2026-00042'),
			'',
			$this->line('27.12.2026', 'Club ""Ping Pong""', '', '120,00', 'RE 2026/43, Spieler A und B'),
		]);

		$result = (new ErsteGeorge())->parse($content);

		$this->assertSame('csv.ErsteGeorge', $result['format']);
		$this->assertNull($result['account']);
		$this->assertCount(2, $result['entries']);

		$entry = $result['entries'][0];
		$this->assertSame('2026-12-28', $entry['booking_date']);
		$this->assertSame('1234.50', $entry['amount']);
		$this->assertSame('EUR', $entry['currency']);
		$this->assertSame('Max Müller', $entry['name']);
		$this->assertSame('DE** **** **** **** **30 00', $entry['iban']);
		$this->assertSame('Rechnung 2026-00042', $entry['text']);
		$this->assertFalse($entry['batch']);

		$entry = $result['entries'][1];
		$this->assertSame('120.00', $entry['amount']);
		$this->assertSame('Club "Ping Pong"', $entry['name']);
		$this->assertSame('', $entry['iban']);
		$this->assertSame('RE 2026/43, Spieler A und B', $entry['text']);
	}

	public function testUtf8WithBom(): void
	{
		$content = $this->file([$this->line('28.12.2026', 'Max Müller', '', '50,00', 'Test')], false);

		$entry = (new ErsteGeorge())->parse($content)['entries'][0];

		$this->assertSame('Max Müller', $entry['name']);
		$this->assertSame('50.00', $entry['amount']);
	}

	public function testWrongFile(): void
	{
		$this->expectException(BankImportException::class);
		$this->expectExceptionMessage('Buchungsdatum');

		(new ErsteGeorge())->parse("\xEF\xBB\xBF\"Datum\";\"Betrag\"\r\n\"01.01.2026\";\"1,00\"\r\n");
	}

	public function testInvalidDate(): void
	{
		$this->expectException(BankImportException::class);
		$this->expectExceptionMessage('Line 2');

		(new ErsteGeorge())->parse($this->file([$this->line('2026-12-28', 'X', '', '10,00', 'Test')]));
	}

	public function testFactory(): void
	{
		$this->assertInstanceOf(ErsteGeorge::class, BankImportFactory::create('csv.ErsteGeorge'));

		$this->expectException(BankImportException::class);
		BankImportFactory::create('csv.DoesNotExist');
	}
}
