<?php
declare(strict_types=1);

namespace Shop\QR;

use InvalidArgumentException;
use Sprain\SwissQrBill\DataGroup\Element\AdditionalInformation;
use Sprain\SwissQrBill\DataGroup\Element\CreditorInformation;
use Sprain\SwissQrBill\DataGroup\Element\PaymentAmountInformation;
use Sprain\SwissQrBill\DataGroup\Element\PaymentReference;
use Sprain\SwissQrBill\DataGroup\Element\StructuredAddress;
use Sprain\SwissQrBill\PaymentPart\Output\HtmlOutput\HtmlOutput;
use Sprain\SwissQrBill\QrBill;
use Sprain\SwissQrBill\QrCode\QrCode as SprainQrCode;

/**
 * Swiss QR-bill (CH / LI accounts, CHF or EUR) based on sprain/swiss-qr-bill.
 *
 * Only payments without reference (type NON) are supported, so the account
 * must be a regular IBAN, not a QR-IBAN.
 */
class SwissQRCode
{
	/**
	 * @param array $account name, iban, street, building_no, postal_code, city, country
	 * @param float|null $amount null to let the payer enter it
	 * @param string $currency CHF or EUR
	 * @param string $message Unstructured message (max. 140 chars)
	 * @param array|null $debtor Optional payer address, same keys as $account
	 * @throws InvalidArgumentException
	 */
	public static function create(
		array $account,
		?float $amount,
		string $currency,
		string $message = '',
		?array $debtor = null
	): QrBill {
		$iban = QRCode::normalizeIban((string)($account['iban'] ?? ''));

		if (self::isQrIban($iban)) {
			throw new InvalidArgumentException('Swiss QR-bill: QR-IBAN requires a QR reference, which is not supported');
		}

		$qrBill = QrBill::create();
		$qrBill->setCreditor(self::address($account));
		$qrBill->setCreditorInformation(CreditorInformation::create($iban));
		$qrBill->setPaymentAmountInformation(
			PaymentAmountInformation::create(strtoupper(trim($currency)), $amount)
		);
		$qrBill->setPaymentReference(PaymentReference::create(PaymentReference::TYPE_NON));

		$message = trim(preg_replace('/\s+/u', ' ', $message) ?? '');
		if ($message !== '') {
			$qrBill->setAdditionalInformation(AdditionalInformation::create($message));
		}

		if (!empty($debtor)) {
			$qrBill->setUltimateDebtor(self::address($debtor));
		}

		if (!$qrBill->isValid()) {
			$errors = [];
			foreach ($qrBill->getViolations() as $violation) {
				$errors[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
			}
			throw new InvalidArgumentException('Swiss QR-bill: ' . implode('; ', $errors));
		}

		return $qrBill;
	}

	/**
	 * Complete payment part incl. receipt as HTML (standard layout, A6 landscape).
	 *
	 * @param string $language de, fr, it or en
	 */
	public static function paymentPartHtml(QrBill $qrBill, string $language = 'de'): string
	{
		return (new HtmlOutput($qrBill, $language))->getPaymentPart();
	}

	/**
	 * Only the QR code (with Swiss cross) as PNG data URI.
	 */
	public static function dataUri(QrBill $qrBill): string
	{
		return $qrBill->getQrCode()->getDataUri(SprainQrCode::FILE_FORMAT_PNG);
	}

	/**
	 * QR-IBANs have an institution id (IID, position 5-9) of 30000 - 31999.
	 */
	public static function isQrIban(string $iban): bool
	{
		$iban = QRCode::normalizeIban($iban);
		if (!in_array(substr($iban, 0, 2), ['CH', 'LI'], true)) {
			return false;
		}

		$iid = (int)substr($iban, 4, 5);

		return $iid >= 30000 && $iid <= 31999;
	}

	private static function address(array $data): StructuredAddress
	{
		return StructuredAddress::createWithStreet(
			(string)($data['name'] ?? ''),
			(string)($data['street'] ?? ''),
			($data['building_no'] ?? '') === '' ? null : (string)$data['building_no'],
			(string)($data['postal_code'] ?? ''),
			(string)($data['city'] ?? ''),
			strtoupper((string)($data['country'] ?? ''))
		);
	}
}
