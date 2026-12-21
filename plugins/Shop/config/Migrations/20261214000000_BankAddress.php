<?php
use Phinx\Migration\AbstractMigration;

class BankAddress extends AbstractMigration {
	public function change() {
		$this->table('shop_settings')
			->addColumn('bank_street', 'string', [
				'after' => 'bank_address',
				'null' => true,
				'default' => null,
				'length' => 64
			])
			->addColumn('bank_building_no', 'string', [
				'after' => 'bank_street',
				'null' => true,
				'default' => null,
				'length' => 16
			])
			->addColumn('bank_city', 'string', [
				'after' => 'bank_building_no',
				'null' => true,
				'default' => null,
				'length' => 64
			])
			->addColumn('bank_zip_code', 'string', [
				'after' => 'bank_city',
				'null' => true,
				'default' => null,
				'length' => 16
			])
			->addColumn('bank_country_id', 'integer', [
				'after' => 'bank_zip_code',
				'null' => true,
				'default' => null,
			])
            ->addIndex(
                [
                    'bank_country_id',
                ]
            )
			->update()
		;
		
		$this->table('shop_settings')
            ->addForeignKey(
                'bank_country_id',
                'shop_countries',
                'id',
                [
                    'update' => 'CASCADE',
                    'delete' => 'RESTRICT',
                ]
            )
			->update()
		;

	}
}
