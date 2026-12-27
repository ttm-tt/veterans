<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

/**
 * Add order status "Refund Pending"
 */

class PersonalArticles extends AbstractMigration {
	public function change() {
		$this->table('shop_articles')
				// ->removeColumn('roletype')
				->addColumn('personal', 'boolean', [
					'after' => 'available',
					'default' => 0,
					'null' => false
				])
				->addColumn('type_names', 'string', [
					'after' => 'personal',
					'default' => null,
					'null' => true,
					'length' => 64
				])
				->update()
		;
	}
}
