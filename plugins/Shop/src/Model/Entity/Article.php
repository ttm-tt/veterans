<?php
namespace Shop\Model\Entity;

use Cake\I18n\FrozenDate;
use Cake\ORM\Entity;
use Cake\ORM\Behavior\Translate\TranslateTrait;
use Cake\ORM\TableRegistry;

/**
 * Article Entity.
 */
class Article extends Entity
{
	use TranslateTrait;
	
    /**
     * Fields that can be mass assigned using newEntity() or patchEntity().
     *
     * @var array
     */
    protected $_accessible = [
        '*' => true,
		'_translations' => true,
        'id' => false,
    ];	

	/**
	 * Virtual fields included in toArray() / JSON.
	 * "price" is calculated by _getPrice() from shop_article_prices.
	 */
	protected $_virtual = ['price'];

	/**
	 * Virtual field "price": the price valid today.
	 *
	 * If the price was already loaded from the database (e.g. via
	 * ArticlesTable::findWithPrice()), use that value. A dirty value
	 * (set by patchEntity() from a form) is ignored and recalculated.
	 */
	protected function _getPrice($price) {
		if ($price !== null && !$this->isDirty('price'))
			return $price;

		return $this->getPriceAt(FrozenDate::today());
	}

	/**
	 * Price valid at the given date.
	 *
	 * A price applies from its start (null = from the beginning) until
	 * a price with a later start takes effect.
	 *
	 * Uses the contained article_prices if loaded, otherwise queries them.
	 *
	 * @param \DateTimeInterface $date
	 * @return string|null Price, or null if no price applies yet
	 */
	public function getPriceAt(\DateTimeInterface $date) {
		$prices = $this->article_prices;

		if ($prices === null) {
			if (empty($this->id))
				return null;

			$prices = TableRegistry::getTableLocator()->get('Shop.ArticlePrices')
					->find()
					->where(['article_id' => $this->id])
					->all();
		}

		$date = FrozenDate::parse($date->format('Y-m-d'));
		$current = null;

		foreach ($prices as $p) {
			// Not yet in effect
			if ($p->start !== null && $p->start->greaterThan($date))
				continue;

			// Keep the one with the latest start (null = earliest)
			if ($current === null ||
				($p->start !== null && ($current->start === null || $p->start->greaterThan($current->start)))) {
				$current = $p;
			}
		}

		return $current ? $current->price : null;
	}
}

