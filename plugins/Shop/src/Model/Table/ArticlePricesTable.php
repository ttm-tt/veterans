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
		// Allotment must be unique
		$rules->add($rules->isUnique(['article_id', 'start']));
		
		return $rules;
	}
}
?>
