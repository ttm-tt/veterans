<?php
declare(strict_types=1);

use Migrations\AbstractMigration;

/**
 * Add order status "Refund Pending"
 */

class Allotments extends AbstractMigration {
	public function change() {
		$this->table('shop_allotments')
			->addColumn('article_id', 'integer', [
				'null' => false
			])
			->addColumn('user_id', 'integer', [
				'null' => false
			])
			->addColumn('allotment', 'integer', [
				'null' => false,
				'default' => 0
			])
            ->addColumn('created', 'datetime', [
                'default' => null,
                'null' => true,
            ])
            ->addColumn('modified', 'datetime', [
                'default' => null,
                'null' => true,
            ])
            ->addIndex(
                [
                    'article_id',
                ]
            )
            ->addIndex(
                [
                    'user_id',
                ]
            )
			->create()
		;
        $this->table('shop_allotments')
            ->addForeignKey(
                'article_id',
                'shop_articles',
                'id',
                [
                    'update' => 'RESTRICT',
                    'delete' => 'CASCADE',
                ]
            )
            ->addForeignKey(
                'user_id',
                'users',
                'id',
                [
                    'update' => 'RESTRICT',
                    'delete' => 'CASCADE',
                ]
            )
            ->update();
	}
 }
