<?php
declare(strict_types=1);

namespace Shop\QR;

/**
 * Entry point for payment QR codes.
 *
 * Decides which standard to use for a bank account and currency:
 * - Swiss QR-bill  : IBAN from CH / LI, currency CHF or EUR
 * - EPC / GiroCode : any other IBAN, currency EUR
 *
 * Account data (array):
 *   name, iban, bic (optional, EPC only),
 *   street, building_no, postal_code, city, country (ISO 3166-1 alpha-2; Swiss QR-bill only)
 */
class QRCode
{
	public const TYPE_EPC = 'epc';
	public const TYPE_SWISS = 'swiss';

	/**
	 * Returns the QR code type for the given IBAN and currency,
	 * or null if no QR code standard is available.
	 */
	public static function detectType(string $iban, string $currency): ?string
	{
		$country = substr(self::normalizeIban($iban), 0, 2);
		$currency = strtoupper(trim($currency));

		if (in_array($country, ['CH', 'LI'], true) && in_array($currency, ['CHF', 'EUR'], true)) {
			return self::TYPE_SWISS;
		}

		if ($currency === 'EUR') {
			return self::TYPE_EPC;
		}

		return null;
	}

	/**
	 * Removes blanks and converts to upper case.
	 */
	public static function normalizeIban(string $iban): string
	{
		return strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
	}
}
