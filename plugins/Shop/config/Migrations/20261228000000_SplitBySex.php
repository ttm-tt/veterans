<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

/**
 * Personal articles (e.g. XDBL) whose availability is split by sex:
 * half of "available" for men, the other half for women.
 */
class SplitBySex extends AbstractMigration {
	public function change() {
		$this->table('shop_articles')
				->addColumn('split_by_sex', 'boolean', [
					'after' => 'type_names',
					'default' => 0,
					'null' => false
				])
				->update()
		;
	}
}
