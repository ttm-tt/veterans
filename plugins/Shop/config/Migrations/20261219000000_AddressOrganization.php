<?php
use Phinx\Migration\AbstractMigration;

/**
 * Order addresses of organizations (title 'Org'):
 * name of the organization, VAT ID and an optional customer reference
 * (e.g. purchase order no.) to be printed on the invoice.
 */
class AddressOrganization extends AbstractMigration {
	public function change() {
		$this->table('shop_order_addresses')
			->addColumn('organization', 'string', [
				'after' => 'last_name',
				'null' => true,
				'default' => null,
				'length' => 128
			])
			->addColumn('vat', 'string', [
				'after' => 'organization',
				'null' => true,
				'default' => null,
				'length' => 32
			])
			->addColumn('customer_reference', 'string', [
				'after' => 'vat',
				'null' => true,
				'default' => null,
				'length' => 64
			])
			->update()
		;
	}
}
