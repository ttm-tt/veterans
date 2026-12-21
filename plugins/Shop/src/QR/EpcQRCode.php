<?php
declare(strict_types=1);

namespace Shop\QR;

use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode as EndroidQrCode;
use Endroid\QrCode\Writer\PngWriter;
use InvalidArgumentException;

/**
 * EPC QR code ("GiroCode", "Zahlen mit Code") for SEPA credit transfers
 * according to EPC069-12, version 002. Currency is always EUR.
 *
 * Requires endroid/qr-code >= 5 and ext-gd.
 */
class EpcQRCode
{
	public const MAX_PAYLOAD_BYTES = 331;

	/**
	 * EEA countries (EU + IS, LI, NO). The BIC may only be omitted for IBANs from these countries,
	 * for other SEPA countries (e.g. CH, GB, RS, ME, AL, MK, MD) it is mandatory.
	 */
	public const EEA_COUNTRIES = [
		'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU',
		'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
		'IS', 'LI', 'NO',
	];

	/**
	 * Builds the text content of the QR code.
	 *
	 * @param array $account name, iban, bic (optional)
	 * @param float|null $amount Amount in EUR, null to let the payer enter it
	 * @param string $remittance Unstructured remittance information (max. 140 chars)
	 * @throws InvalidArgumentException
	 */
	public static function payload(array $account, ?float $amount, string $remittance = ''): string
	{
		$name = self::clean((string)($account['name'] ?? ''));
		$iban = QRCode::normalizeIban((string)($account['iban'] ?? ''));
		$bic = strtoupper(self::clean((string)($account['bic'] ?? '')));
		$remittance = self::clean($remittance);

		if ($name === '' || mb_strlen($name) > 70) {
			throw new InvalidArgumentException('EPC QR: name must have 1 to 70 characters');
		}
		if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban)) {
			throw new InvalidArgumentException('EPC QR: invalid IBAN');
		}
		if ($bic !== '' && !preg_match('/^[A-Z0-9]{8}([A-Z0-9]{3})?$/', $bic)) {
			throw new InvalidArgumentException('EPC QR: invalid BIC');
		}
		if ($bic === '' && !in_array(substr($iban, 0, 2), self::EEA_COUNTRIES, true)) {
			throw new InvalidArgumentException('EPC QR: BIC is mandatory for IBANs outside the EEA');
		}
		if (mb_strlen($remittance) > 140) {
			throw new InvalidArgumentException('EPC QR: remittance information exceeds 140 characters');
		}
		if ($amount !== null && ($amount < 0.01 || $amount > 999999999.99)) {
			throw new InvalidArgumentException('EPC QR: amount must be between 0.01 and 999999999.99');
		}

		$lines = [
			'BCD',      // Service tag
			'002',      // Version
			'1',        // Character set: UTF-8
			'SCT',      // SEPA Credit Transfer
			$bic,
			$name,
			$iban,
			$amount === null ? '' : 'EUR' . number_format($amount, 2, '.', ''),
			'',         // Purpose code
			'',         // Structured creditor reference
			$remittance,
		];

		// Trailing empty lines may be omitted
		$payload = rtrim(implode("\n", $lines), "\n");

		if (strlen($payload) > self::MAX_PAYLOAD_BYTES) {
			throw new InvalidArgumentException('EPC QR: payload exceeds ' . self::MAX_PAYLOAD_BYTES . ' bytes');
		}

		return $payload;
	}

	/**
	 * Returns the QR code as PNG data URI, usable in <img src="..."> (also with dompdf).
	 *
	 * @throws InvalidArgumentException
	 */
	public static function dataUri(array $account, ?float $amount, string $remittance = '', int $size = 300): string
	{
		$qrCode = new EndroidQrCode(
			data: self::payload($account, $amount, $remittance),
			errorCorrectionLevel: ErrorCorrectionLevel::Medium,
			size: $size,
			margin: 10,
		);

		return (new PngWriter())->write($qrCode)->getDataUri();
	}

	/**
	 * Collapses whitespace incl. line breaks, which would break the line based format.
	 */
	private static function clean(string $value): string
	{
		return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
	}
}
