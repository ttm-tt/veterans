<?php
declare(strict_types=1);

namespace Shop\BankImport;

/**
 * Common helpers for bank statement parsers.
 */
abstract class AbstractBankImport implements BankImportInterface
{
	/**
	 * Masks an IBAN, only the country code and the last 4 characters remain readable,
	 * e.g. "AT611904300234573201" => "AT** **** **** **** 3201".
	 * There is no need to store the full IBAN of the payer (GDPR, data minimisation).
	 */
	public static function maskIban(?string $iban): string
	{
		$iban = strtoupper(preg_replace('/\s+/', '', (string)$iban) ?? '');
		$len = strlen($iban);

		if ($len === 0) {
			return '';
		}

		if ($len <= 6) {
			return str_repeat('*', $len);
		}

		$masked = substr($iban, 0, 2) . str_repeat('*', $len - 6) . substr($iban, -4);

		return trim(chunk_split($masked, 4, ' '));
	}

	/**
	 * Normalizes an amount to a string with 2 decimals, e.g. "120" => "120.00".
	 * The amount must already use '.' as decimal separator.
	 */
	public static function normalizeAmount(string $amount): string
	{
		$amount = trim($amount);

		if (!preg_match('/^-?[0-9]+(\.[0-9]+)?$/', $amount)) {
			throw new BankImportException('Invalid amount: ' . $amount);
		}

		// Amounts in bank statements have at most 2 decimals for EUR
		return number_format(round((float)$amount, 2), 2, '.', '');
	}

	/**
	 * Collapses whitespace incl. line breaks and tabs.
	 */
	public static function cleanText(?string $text): string
	{
		return trim(preg_replace('/\s+/u', ' ', (string)$text) ?? '');
	}
}
