<?php
declare(strict_types=1);

namespace Shop\Test\TestCase\BankImport;

use PHPUnit\Framework\TestCase;
use Shop\BankImport\PaymentMatcher;
use Shop\Model\Entity\Order;

class PaymentMatcherTest extends TestCase
{
	private const STATI = ['PEND' => 1, 'PAID' => 2, 'CANC' => 4, 'INVO' => 6, 'INCO' => 10];

	private function order(int $id, string $invoice, string $status = 'PEND', float $total = 120.0, array $more = []): Order
	{
		return new Order($more + [
			'id' => $id,
			'invoice' => $invoice,
			'order_status_id' => self::STATI[$status],
			'total' => $total,
			'discount' => 0.0,
			'cancellation_fee' => 0.0,
			'cancellation_discount' => 0.0,
			'paid' => 0.0,
			'invoice_paid' => null,
			'payment_received' => null,
		]);
	}

	private function entry(string $text, string $amount = '120.00', array $more = []): array
	{
		return $more + [
			'booking_date' => '2026-12-28',
			'amount' => $amount,
			'currency' => 'EUR',
			'name' => 'Max Muster',
			'iban' => '',
			'text' => $text,
			'reference' => '',
			'batch' => false,
		];
	}

	private function matcher(array $orders): PaymentMatcher
	{
		return new PaymentMatcher($orders, self::STATI, 'EUR');
	}

	public function testInvoiceRegex(): void
	{
		$regex = PaymentMatcher::invoiceRegex('2026-00042');

		foreach (['2026-00042', 'Invoice 2026 42', 'RE2026/042', 'x 2026-0042, Muster'] as $text) {
			$this->assertSame(1, preg_match($regex, $text), $text);
		}

		foreach (['2026-00420', '12026-00042', '2026-000421', '00042', 'vom 28.12.2026, 42 EUR'] as $text) {
			$this->assertSame(0, preg_match($regex, $text), $text);
		}

		$regex = PaymentMatcher::invoiceRegex('VET-00042');
		$this->assertSame(1, preg_match($regex, 'vet 42'));
	}

	public function testOk(): void
	{
		$r = $this->matcher([$this->order(1, '2026-00042')])->match($this->entry('Invoice 2026-00042'));

		$this->assertSame(PaymentMatcher::RESULT_OK, $r['result']);
		$this->assertSame(1, $r['order']->id);
	}

	public function testAmountMismatch(): void
	{
		$r = $this->matcher([$this->order(1, '2026-00042')])->match($this->entry('2026-00042', '115.00'));

		$this->assertSame(PaymentMatcher::RESULT_NOK, $r['result']);
		$this->assertSame(PaymentMatcher::REASON_AMOUNT_MISMATCH, $r['reason']);
	}

	public function testDiscountIsConsidered(): void
	{
		$order = $this->order(1, '2026-00042', 'INVO', 120.0, ['discount' => 20.0]);
		$r = $this->matcher([$order])->match($this->entry('2026-00042', '100.00'));

		$this->assertSame(PaymentMatcher::RESULT_OK, $r['result']);
	}

	public function testNoReferenceAndMultiple(): void
	{
		$matcher = $this->matcher([$this->order(1, '2026-00042'), $this->order(2, '2026-00043')]);

		$this->assertSame(PaymentMatcher::REASON_NO_REFERENCE, $matcher->match($this->entry('Startgeld'))['reason']);
		$this->assertSame(PaymentMatcher::REASON_MULTIPLE_INVOICES, $matcher->match($this->entry('2026-00042 2026-00043', '240.00'))['reason']);
	}

	public function testBatchAndCurrency(): void
	{
		$matcher = $this->matcher([$this->order(1, '2026-00042')]);

		$this->assertSame(PaymentMatcher::REASON_BATCH_BOOKING, $matcher->match($this->entry('2026-00042', '120.00', ['batch' => true]))['reason']);
		$this->assertSame(PaymentMatcher::REASON_WRONG_CURRENCY, $matcher->match($this->entry('2026-00042', '120.00', ['currency' => 'CHF']))['reason']);
	}

	public function testInvalidStatus(): void
	{
		$matcher = $this->matcher([$this->order(1, '2026-00042', 'CANC'), $this->order(2, '2026-00043', 'INCO')]);

		$this->assertSame(PaymentMatcher::REASON_INVALID_STATUS, $matcher->match($this->entry('2026-00042'))['reason']);
		$this->assertSame(PaymentMatcher::REASON_INVALID_STATUS, $matcher->match($this->entry('2026-00043'))['reason']);
	}

	public function testSecondPaymentInSameFile(): void
	{
		$matcher = $this->matcher([$this->order(1, '2026-00042')]);

		$this->assertSame(PaymentMatcher::RESULT_OK, $matcher->match($this->entry('2026-00042'))['result']);

		$r = $matcher->match($this->entry('2026-00042'));
		$this->assertSame(PaymentMatcher::RESULT_NOK, $r['result']);
		$this->assertSame(PaymentMatcher::REASON_ALREADY_PAID, $r['reason']);
	}

	public function testAlreadyImported(): void
	{
		$order = $this->order(1, '2026-00042', 'PAID', 120.0, ['paid' => 120.0, 'payment_received' => '2026-12-28']);
		$matcher = $this->matcher([$order]);

		$this->assertSame(PaymentMatcher::RESULT_SKIP, $matcher->match($this->entry('2026-00042'))['result']);
		$this->assertSame(PaymentMatcher::REASON_ALREADY_PAID,
				$matcher->match($this->entry('2026-00042', '120.00', ['booking_date' => '2027-01-05']))['reason']);
	}

	public function testPaidBeforePaymentReceivedExisted(): void
	{
		$order = $this->order(1, '2026-00042', 'PAID', 120.0, ['paid' => 120.0, 'invoice_paid' => '2026-11-10 09:00:00']);
		$matcher = $this->matcher([$order]);

		$this->assertSame(PaymentMatcher::RESULT_SKIP,
				$matcher->match($this->entry('2026-00042', '120.00', ['booking_date' => '2026-11-08']))['result']);
		$this->assertSame(PaymentMatcher::REASON_ALREADY_PAID,
				$matcher->match($this->entry('2026-00042', '120.00', ['booking_date' => '2026-11-20']))['reason']);
	}
}
