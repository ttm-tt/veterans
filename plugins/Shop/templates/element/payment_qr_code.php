<?php
/**
 * Payment QR code for bank transfers.
 *
 * Renders an EPC QR code (GiroCode) for EUR payments or the Swiss QR-bill
 * payment part for CH / LI accounts. Renders nothing if no code is possible.
 *
 * Usage:
 *   echo $this->element('Shop.payment_qr_code', [
 *       'amount' => 125.50,             // float|null, null = payer enters amount
 *       'currency' => 'EUR',            // EUR or CHF
 *       'reference' => 'Invoice 2026-0815',
 *       'debtor' => null,               // optional (Swiss QR-bill only): name, street, building_no, postal_code, city, country
 *       'language' => 'de',             // Swiss QR-bill: de, fr, it, en
 *   ]);
 */

use Cake\Log\Log;
use Shop\QR\EpcQRCode;
use Shop\QR\QRCode;
use Shop\QR\SwissQRCode;

if (empty($shopSettings) || empty($shopSettings['iban'])) {
	return;
}

$amount = isset($amount) && $amount !== '' ? (float)$amount : null;
$currency = $currency ?? ($shopSettings['currency'] ?? 'EUR');
$reference = $reference ?? '';
$debtor = $debtor ?? null;
$language = $language ?? 'de';

// Account holder and its address (the address is needed for the Swiss QR-bill only).
// building_no, zip_code and shop_country (country_id) will come with the rework of the shop settings,
// until then they may be missing. As fallback the country is taken from the IBAN.
$account = [
	'name' => $shopSettings['account_holder'] ?? $shopSettings['name'] ?? '',
	'iban' => $shopSettings['iban'],
	'bic' => $shopSettings['bic'] ?? '',
	'bank_name' => $shopSettings['bank_name'] ?? '',
	'street' => $shopSettings['street'] ?? '',
	'building_no' => $shopSettings['building_no'] ?? '',
	'postal_code' => $shopSettings['zip_code'] ?? '',
	'city' => $shopSettings['city'] ?? '',
	'country' => $shopSettings['shop_country']['iso_code_2'] 
		?? substr(QRCode::normalizeIban($shopSettings['iban']), 0, 2), // ISO 3166-1 alpha-2, e.g. AT, CH
];

if ($amount !== null && $amount <= 0) {
	return;
}

try {
	switch (QRCode::detectType($account['iban'], $currency)) {
		case QRCode::TYPE_SWISS:
			$qrBill = SwissQRCode::create($account, $amount, $currency, $reference, $debtor);
			$html = SwissQRCode::paymentPartHtml($qrBill, $language);
			break;

		case QRCode::TYPE_EPC:
			$dataUri = EpcQRCode::dataUri($account, $amount, $reference);
			break;

		default:
			return;
	}
} catch (\Throwable $e) {
	Log::warning('Payment QR code: ' . $e->getMessage());

	return;
}
?>

<?php if (!empty($html)) : ?>
<div class="payment-qr-code payment-qr-code-swiss">
	<?= $html ?>
</div>
<?php elseif (!empty($dataUri)) : ?>
<div class="payment-qr-code payment-qr-code-epc">
	<img src="<?= h($dataUri) ?>" alt="<?= h(__d('user', 'QR code for bank transfer')) ?>" style="width: 3.5cm; height: 3.5cm;">
	<div><?= __d('user', 'Scan with your banking app') ?></div>
</div>
<?php endif; ?>
