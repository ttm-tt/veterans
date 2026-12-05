<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

class AddFooter extends AbstractMigration {
	public function change() {
		$this->table('shop_settings')
				->addColumn('add_footer', 'text', [
					'after' => 'fax',
					'default' => null,
					'null' => true
				])
				->update()
		;
	}
}
