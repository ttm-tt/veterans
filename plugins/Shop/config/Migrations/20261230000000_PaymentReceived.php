<?php
use Phinx\Migration\AbstractMigration;

/**
 * Date when the money was received (on the bank account or by the payment provider).
 * invoice_paid is the time when the payment was confirmed in the system.
 * NULL for orders paid before this column was introduced.
 */
class PaymentReceived extends AbstractMigration {
	public function change() {
		$this->table('shop_orders')
				->addColumn('payment_received', 'date', [
					'after' => 'invoice_paid',
					'null' => true,
					'default' => null
				])
				->update()
		;
	}
}
