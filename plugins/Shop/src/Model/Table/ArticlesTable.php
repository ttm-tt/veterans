<?php
namespace Shop\Model\Table;

use Shop\Model\Table\ShopAppModelTable;
use Cake\I18n\FrozenDate;
use Cake\ORM\Query;
use Cake\Validation\Validator;

class ArticlesTable extends ShopAppModelTable {
	public function initialize(array $config) : void {
		parent::initialize($config);
	
		$this->setTable('shop_articles');
		
		$this->belongsTo('Tournaments');
		$this->hasMany('Shop.ArticlePrices', [
			'foreignKey' => 'article_id',
			'order' => ['ArticlePrices.start' => 'ASC'],
			'saveStrategy' => 'replace'

			
		]);
		$this->hasMany('Shop.ArticleVariants', [
			'foreignKey' => 'article_id',
			'order' => ['ArticleVariants.sort_order' => 'ASC']
		]);
		$this->hasMany('Shop.OrderArticles', [
			'foreignKey' => 'article_id'
		]);
		$this->hasMany('Shop.Allotments', [
			'foreignKey'=> 'article_id'
		]);
		
		$this->addBehavior('Translate', [
			'fields' => ['description', 'article_description'],
			'allowEmptyTranslations' => false,
			'defaultLocale' => 'en'
		]);
	}
	
	public function validationDefault(Validator $validator) : Validator {
		
		// Validate combination last_name and first_name is unique
		// TODO: Better put that into a application rule
		$validator
			->notBlank('name')
			->notBlank('description')
		;
		
		return $validator;
	}

	/**
	 * Adds the price valid at a date (default: today) as field "price",
	 * calculated by a correlated subquery on ArticlePrices.
	 *
	 * Usage: $this->Articles->find('withPrice')
	 *        $this->Articles->find('withPrice', ['date' => $someDate])
	 *
	 * A price applies from its start (null = from the beginning) until
	 * a price with a later start takes effect. NULL sorts last with DESC,
	 * so a price without start only wins if there is no other one.
	 */
	public function findWithPrice(Query $query, array $options) : Query {
		$date = $options['date'] ?? FrozenDate::today();
		$alias = $this->getAlias();

		$current = $this->ArticlePrices->find()
			->select(['ArticlePrices.price'])
			->where(function ($exp) use ($alias, $date) {
				// $exp->or() returns a new expression, so add() it explicitly
				return $exp
					->equalFields('ArticlePrices.article_id', $alias . '.id')
					->add($exp->or([
						'ArticlePrices.start IS' => null,
						'ArticlePrices.start <=' => $date
					]));
			})
			->order(['ArticlePrices.start' => 'DESC'])
			->limit(1);

		return $query
			->select(['price' => $current])
			->enableAutoFields(true);
	}
}
?>
