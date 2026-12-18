<?php
use Phinx\Migration\AbstractMigration;

class OrderReminded extends AbstractMigration {
	public function change() {
		$this->table('shop_orders')
				->addColumn('reminded', 'datetime', [
					'after' => 'accepted',
					'null' => true,
					'default' => null
				])
				->update()
		;
	}
}
