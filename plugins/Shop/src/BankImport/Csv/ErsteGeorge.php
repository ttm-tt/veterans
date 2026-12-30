<?php
declare(strict_types=1);

namespace Shop\BankImport\Csv;

use Shop\BankImport\AbstractCsvImport;

/**
 * CSV export of George (Erste Bank und Sparkassen, Austria).
 *
 * UTF-16LE with BOM, comma separated, all fields quoted.
 * Header: "Buchungsdatum","Partnername","Partner IBAN","BIC/SWIFT","Partner Kontonummer",
 *         "Bankleitzahl","Betrag","Währung","Buchungs-Details","Eigener Kontoname","Eigene IBAN",
 *         "Empfänger-Überprüfung","Diese IBAN ist registriert auf"
 * Date "30.12.2026", amount "9.999,99", debits with "-".
 *
 * app_local.php: 'Shop' => ['BankImport' => 'csv.ErsteGeorge']
 */
class ErsteGeorge extends AbstractCsvImport
{
	protected string $encoding = 'UTF-16LE';

	protected string $delimiter = ',';

	protected string $dateFormat = 'd.m.Y';

	protected string $decimalSeparator = ',';

	protected string $thousandsSeparator = '.';

	protected array $columns = [
		'booking_date' => 'Buchungsdatum',
		'amount' => 'Betrag',
		'currency' => 'Währung',
		'name' => 'Partnername',
		'iban' => 'Partner IBAN',
		'text' => 'Buchungs-Details',
	];
}
