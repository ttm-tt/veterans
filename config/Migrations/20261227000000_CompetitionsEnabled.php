<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

class CompetitionsEnabled extends AbstractMigration {
	public function change() {
		$this->table('competitions')
				->addColumn('enabled', 'boolean', [
					'after' => 'optin',
					'default' => 1,
					'null' => false
				])
				->update()
		;
	}
}
