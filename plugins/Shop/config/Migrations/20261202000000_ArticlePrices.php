<?php
use Phinx\Migration\AbstractMigration;

class ArticlePrices extends AbstractMigration {
	public function up() {
		$this->table('shop_article_prices')
			->addColumn('article_id', 'integer', [
				'null' => false
			])
            ->addColumn('price', 'decimal', [
                'default' => '0.00',
                'null' => false,
                'precision' => 15,
                'scale' => 2,
            ])
            ->addColumn('description', 'string', [
                'null' => true,
                'default' => null,
            ])
			->addColumn('start', 'date', [
				'null' => true,
				'default' => null
			])
            ->addColumn('created', 'datetime', [
                'default' => null,
                'null' => true,
            ])
            ->addColumn('modified', 'datetime', [
                'default' => null,
                'null' => true,
            ])
			->create()
		;
        $this->table('shop_article_prices')
            ->addForeignKey(
                'article_id',
                'shop_articles',
                'id',
                [
                    'update' => 'RESTRICT',
                    'delete' => 'CASCADE',
                ]
            )
            ->update();
		
		$this->execute(
				'INSERT INTO shop_article_prices ' .
				'(article_id, price, start, created, modified) ' .
				'SELECT id, price, null, NOW(), NOW() FROM shop_articles '
			);
		
		$this->table('shop_articles')
			->removeColumn('price')
			->update()
		;
	}
	
	public function down() {
		$this->table('shop_articles')
            ->addColumn('price', 'decimal', [
				'after' => 'description',
                'default' => '0.00',
                'null' => false,
                'precision' => 15,
                'scale' => 2,
            ])
			->update()
		;
		
		$this->execute(
				'UPDATE shop_articles SET price = ( ' .
				'  SELECT LAST_VALUE(price) OVER (ORDER BY start) ' .
				'    FROM shop_article_prices ' .
				'   WHERE article_id = shop_articles.id )'
			);
		
        $this->table('shop_article_prices')
            ->dropForeignKey('article_id')
			->update();
		;
		
		$this->table('shop_article_prices')
			->drop()
			->update()
		;
	}
}