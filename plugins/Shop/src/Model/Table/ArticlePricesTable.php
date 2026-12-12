<?php
namespace Shop\Model\Table;

use Shop\Model\Table\ShopAppModelTable;

use Cake\ORM\RulesChecker;
use Cake\Validation\Validator;

class ArticlePricesTable extends ShopAppModelTable {
	public function initialize(array $config) : void {
		parent::initialize($config);
	
		$this->setTable('shop_article_prices');
		
		$this->belongsTo('Shop.Articles');
	}
	
	// Validation rules
	public function validationDefault(Validator $validator) : Validator {		
		$validator
			->notEmptyString('article_id', __('You must select an article'))
			->notEmptyString('price', __('You must enter the price of the articles'))
			->numeric('price')
		;
		
		return $validator;
	}
	
	
	// Application Rules
	public function buildRules(RulesChecker $rules) : RulesChecker {
		// Only one price per start date (and only one without start).
		// Report at "start" so the error shows in the price table row.
		$rules->add($rules->isUnique(['article_id', 'start']), 'uniqueStart', [
			'errorField' => 'start',
			'message' => __('There is already a price with this start date')
		]);
		
		return $rules;
	}
}
?>
