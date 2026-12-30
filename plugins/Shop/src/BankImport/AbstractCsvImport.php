<?php
declare(strict_types=1);

namespace Shop\BankImport;

use DateTime;

/**
 * Base class for bank specific CSV exports.
 *
 * A subclass in Shop\BankImport\Csv only defines the format, e.g.
 *
 *   class MyBank extends AbstractCsvImport {
 *       protected string $encoding = 'UTF-8';
 *       protected string $delimiter = ';';
 *       protected string $dateFormat = 'd.m.Y';
 *       protected string $decimalSeparator = ',';
 *       protected string $thousandsSeparator = '.';
 *       protected array $columns = [
 *           'booking_date' => 'Buchungsdatum',
 *           'amount' => 'Betrag',
 *           'currency' => 'Währung',          // or set $currency
 *           'name' => 'Name',                 // optional
 *           'iban' => 'IBAN',                 // optional
 *           'text' => ['Verwendungszweck', 'Zahlungsreferenz'], // one or more columns
 *       ];
 *   }
 *
 * Columns are found by the name in the header line, not by position.
 * Only credits (positive amounts) are returned. Override isCredit(), parseAmount()
 * or filterRow() for special cases.
 * CSV files don't tell the account, so 'account' is always null.
 */
abstract class AbstractCsvImport extends AbstractBankImport
{
	/** Encoding of the file if it has no BOM, a BOM always takes precedence */
	protected string $encoding = 'UTF-8';

	protected string $delimiter = ';';

	protected string $enclosure = '"';

	/** Lines before the header line */
	protected int $skipLines = 0;

	/** Format for DateTime::createFromFormat() */
	protected string $dateFormat = 'd.m.Y';

	protected string $decimalSeparator = ',';

	protected string $thousandsSeparator = '.';

	/** Fixed currency if the file has no currency column */
	protected ?string $currency = null;

	/** Field => column name (or list of column names for 'text') */
	protected array $columns = [];

	public function getName(): string
	{
		$class = static::class;

		return 'csv.' . substr($class, (int)strrpos($class, '\\') + 1);
	}

	public function parse(string $content): array
	{
		$fp = fopen('php://temp', 'w+b');
		fwrite($fp, $this->toUtf8($content));
		rewind($fp);

		try {
			for ($i = 0; $i < $this->skipLines; $i++) {
				if (fgets($fp) === false) {
					throw new BankImportException('The file has no header line');
				}
			}

			$header = $this->readRow($fp);
			if ($header === null) {
				throw new BankImportException('The file has no header line');
			}

			$index = $this->mapColumns($header);

			$entries = [];
			$line = $this->skipLines + 1;

			while (($row = $this->readRow($fp)) !== null) {
				$line++;

				// Empty line
				if (count($row) === 1 && trim((string)$row[0]) === '') {
					continue;
				}

				$values = [];
				foreach ($index as $field => $columns) {
					$values[$field] = array_map(fn($i) => trim((string)($row[$i] ?? '')), $columns);
				}

				if (!$this->filterRow($values, $row)) {
					continue;
				}

				try {
					$entry = $this->parseRow($values);
				} catch (BankImportException $ex) {
					throw new BankImportException('Line ' . $line . ': ' . $ex->getMessage());
				}

				if ($entry !== null) {
					$entries[] = $entry;
				}
			}
		} finally {
			fclose($fp);
		}

		return [
			'format' => $this->getName(),
			'account' => null,
			'entries' => $entries,
		];
	}

	/**
	 * Return false to skip a row (e.g. pending bookings).
	 *
	 * @param array $values Field => list of values
	 * @param array $row The complete row
	 */
	protected function filterRow(array $values, array $row): bool
	{
		return true;
	}

	/**
	 * True if the row is a credit (incoming payment).
	 *
	 * @param array $values Field => list of values
	 * @param string $amount Normalized amount ("-12.50")
	 */
	protected function isCredit(array $values, string $amount): bool
	{
		return $amount[0] !== '-' && PaymentMatcher::toCents($amount) > 0;
	}

	/**
	 * Converts an amount like "1.234,56" or "-28,21" to "1234.56" / "-28.21"
	 */
	protected function parseAmount(string $amount): string
	{
		// Blanks incl. non breaking blanks, sometimes used as thousands separator
		$amount = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $amount) ?? '';

		if ($this->thousandsSeparator !== '') {
			$amount = str_replace($this->thousandsSeparator, '', $amount);
		}

		$amount = str_replace($this->decimalSeparator, '.', $amount);
		$amount = ltrim($amount, '+');

		return self::normalizeAmount($amount);
	}

	protected function parseDate(string $date): string
	{
		$dt = DateTime::createFromFormat('!' . $this->dateFormat, $date);
		$errors = DateTime::getLastErrors();

		if ($dt === false || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
			throw new BankImportException('Invalid date: ' . $date);
		}

		return $dt->format('Y-m-d');
	}

	private function parseRow(array $values): ?array
	{
		$amount = $this->parseAmount($values['amount'][0]);

		if (!$this->isCredit($values, $amount)) {
			return null;
		}

		$texts = array_values(array_unique(array_filter(array_map([self::class, 'cleanText'], $values['text']))));

		return [
			'booking_date' => $this->parseDate($values['booking_date'][0]),
			'amount' => $amount,
			'currency' => strtoupper($this->currency ?? $values['currency'][0]),
			'name' => self::cleanText($values['name'][0] ?? ''),
			'iban' => self::maskIban($values['iban'][0] ?? ''),
			'text' => implode(' ', $texts),
			'reference' => '',
			'batch' => false,
		];
	}

	/**
	 * @return array Field => list of column indices
	 * @throws BankImportException If a column is missing
	 */
	private function mapColumns(array $header): array
	{
		$header = array_map(fn($name) => mb_strtolower(trim((string)$name)), $header);

		$required = ['booking_date', 'amount', 'text'];
		if ($this->currency === null) {
			$required[] = 'currency';
		}

		$index = [];
		foreach ($this->columns as $field => $names) {
			foreach ((array)$names as $name) {
				$i = array_search(mb_strtolower($name), $header, true);

				if ($i === false) {
					throw new BankImportException(sprintf(
						'Column "%s" not found, is this an export in format %s?', $name, $this->getName()
					));
				}

				$index[$field][] = $i;
			}
		}

		foreach ($required as $field) {
			if (empty($index[$field])) {
				throw new BankImportException('No column defined for ' . $field);
			}
		}

		return $index;
	}

	private function readRow($fp): ?array
	{
		// No escape character, a backslash is a normal character
		$row = fgetcsv($fp, null, $this->delimiter, $this->enclosure, '');

		return $row === false ? null : $row;
	}

	/**
	 * Converts the content to UTF-8, a BOM determines the encoding
	 */
	private function toUtf8(string $content): string
	{
		$encoding = $this->encoding;

		if (str_starts_with($content, "\xEF\xBB\xBF")) {
			$encoding = 'UTF-8';
			$content = substr($content, 3);
		} elseif (str_starts_with($content, "\xFF\xFE")) {
			$encoding = 'UTF-16LE';
			$content = substr($content, 2);
		} elseif (str_starts_with($content, "\xFE\xFF")) {
			$encoding = 'UTF-16BE';
			$content = substr($content, 2);
		}

		if (strtoupper($encoding) !== 'UTF-8') {
			$content = mb_convert_encoding($content, 'UTF-8', $encoding);
		}

		if (!mb_check_encoding($content, 'UTF-8')) {
			throw new BankImportException('The file is not encoded in ' . $encoding);
		}

		return $content;
	}
}
