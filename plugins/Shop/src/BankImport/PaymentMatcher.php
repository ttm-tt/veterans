<?php
declare(strict_types=1);

namespace Shop\BankImport;

use DateTimeInterface;

/**
 * Assigns the entries of a bank statement to orders and decides what to do.
 *
 * The matcher does not change anything, it only returns the decision per entry:
 *
 *   [
 *     'entry'  => [...],           // entry as returned by BankImportInterface::parse()
 *     'order'  => Order or null,   // the matched order
 *     'result' => 'OK' | 'NOK' | 'SKIP',
 *     'reason' => null | one of the REASON_* constants,
 *   ]
 *
 * OK:   amount matches exactly, the order shall be set to PAID
 * SKIP: the payment was already imported (or booked manually before payment_received existed)
 * NOK:  something is wrong, the organizer has to check it
 */
class PaymentMatcher
{
	public const RESULT_OK = 'OK';
	public const RESULT_NOK = 'NOK';
	public const RESULT_SKIP = 'SKIP';

	public const REASON_BATCH_BOOKING = 'BATCH_BOOKING';
	public const REASON_NO_REFERENCE = 'NO_REFERENCE';
	public const REASON_MULTIPLE_INVOICES = 'MULTIPLE_INVOICES';
	public const REASON_WRONG_CURRENCY = 'WRONG_CURRENCY';
	public const REASON_AMOUNT_MISMATCH = 'AMOUNT_MISMATCH';
	public const REASON_ALREADY_PAID = 'ALREADY_PAID';
	public const REASON_INVALID_STATUS = 'INVALID_STATUS';

	/** Status names of orders which may be set to PAID */
	public const PAYABLE_STATUS = ['PEND', 'INIT', 'DEL', 'INVO'];

	/** @var array [regex, order] */
	private array $patterns = [];

	/** @var array status id => name */
	private array $statusNames;

	private string $currency;

	/** @var array order id => true, orders set to PAID during this import */
	private array $paidInRun = [];

	/**
	 * @param iterable $orders Orders of the tournament with an invoice number
	 * @param array $stati Status name => id
	 * @param string $currency Currency of the shop
	 */
	public function __construct(iterable $orders, array $stati, string $currency)
	{
		$this->statusNames = array_flip($stati);
		$this->currency = strtoupper($currency);

		foreach ($orders as $order) {
			$regex = self::invoiceRegex((string)$order->invoice);
			if ($regex !== null) {
				$this->patterns[] = [$regex, $order];
			}
		}
	}

	/**
	 * Builds a tolerant regex for an invoice number:
	 * case insensitive, up to 3 separators (blank, - / . _ #) or none between the parts,
	 * leading zeros of numeric parts optional.
	 * E.g. "2026-00042" matches "2026-00042", "2026 42", "RE2026/042",
	 * but not "2026-00420" or "28.12.2026, 42 EUR".
	 * A false match is still caught by the exact comparison of the amount.
	 */
	public static function invoiceRegex(string $invoice): ?string
	{
		$parts = preg_split('/[^0-9A-Za-z]+/', $invoice, -1, PREG_SPLIT_NO_EMPTY);

		if (empty($parts)) {
			return null;
		}

		$parts = array_map(function ($part) {
			if (ctype_digit($part)) {
				$number = ltrim($part, '0');

				return $number === '' ? '0+' : '0*' . $number;
			}

			return preg_quote($part, '/');
		}, $parts);

		return '/(?<![0-9])' . implode('[\s\-\/._#]{0,3}', $parts) . '(?![0-9])/i';
	}

	public function match(array $entry): array
	{
		$result = [
			'entry' => $entry,
			'order' => null,
			'result' => self::RESULT_NOK,
			'reason' => null,
		];

		if (!empty($entry['batch'])) {
			$result['reason'] = self::REASON_BATCH_BOOKING;

			return $result;
		}

		$orders = [];
		foreach ($this->patterns as [$regex, $order]) {
			if (preg_match($regex, (string)$entry['text'])) {
				$orders[$order->id] = $order;
			}
		}

		if (count($orders) === 0) {
			$result['reason'] = self::REASON_NO_REFERENCE;

			return $result;
		}

		if (count($orders) > 1) {
			$result['reason'] = self::REASON_MULTIPLE_INVOICES;

			return $result;
		}

		$order = reset($orders);
		$result['order'] = $order;

		if (strtoupper((string)$entry['currency']) !== $this->currency) {
			$result['reason'] = self::REASON_WRONG_CURRENCY;

			return $result;
		}

		// A second payment for the same order in the same file
		if (isset($this->paidInRun[$order->id])) {
			$result['reason'] = self::REASON_ALREADY_PAID;

			return $result;
		}

		$status = $this->statusNames[$order->order_status_id] ?? null;

		if ($status === 'PAID') {
			if ($this->isAlreadyImported($order, $entry['booking_date'])) {
				$result['result'] = self::RESULT_SKIP;
			} else {
				$result['reason'] = self::REASON_ALREADY_PAID;
			}

			return $result;
		}

		if (!in_array($status, self::PAYABLE_STATUS, true)) {
			$result['reason'] = self::REASON_INVALID_STATUS;

			return $result;
		}

		if (self::toCents($entry['amount']) !== self::toCents($order->outstanding)) {
			$result['reason'] = self::REASON_AMOUNT_MISMATCH;

			return $result;
		}

		$this->paidInRun[$order->id] = true;
		$result['result'] = self::RESULT_OK;

		return $result;
	}

	/**
	 * Orders already PAID:
	 * - with payment_received: the same booking date means the payment was already imported
	 * - without payment_received (paid before the column existed): a booking date not after
	 *   invoice_paid is assumed to be the payment which was booked manually
	 */
	private function isAlreadyImported($order, string $bookingDate): bool
	{
		$received = self::toDate($order->payment_received);

		if ($received !== null) {
			return $received === $bookingDate;
		}

		$invoicePaid = self::toDate($order->invoice_paid);

		return $invoicePaid !== null && $bookingDate <= $invoicePaid;
	}

	public static function toCents($amount): int
	{
		return (int)round((float)$amount * 100);
	}

	private static function toDate($value): ?string
	{
		if ($value instanceof DateTimeInterface) {
			return $value->format('Y-m-d');
		}

		if (empty($value)) {
			return null;
		}

		return substr((string)$value, 0, 10);
	}
}
