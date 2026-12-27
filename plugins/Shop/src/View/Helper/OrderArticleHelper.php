<?php
namespace Shop\View\Helper;

use Cake\ORM\TableRegistry;
use Cake\View\Helper;

/**
 * Display text of order articles and cart items: "Description, Variant (Person)"
 *
 * The database (shop_order_articles.description) contains only the plain
 * description of the article. Variant and person are added for display,
 * so e.g. the person can be changed without touching the description.
 *
 * Old orders have the variant already in the description ("Description, Variant"),
 * so the variant is only added if the description does not contain a ",".
 */
class OrderArticleHelper extends Helper {
	// Cache: variant id => description, person id => display_name
	private array $variants = [];
	private array $people = [];

	/**
	 * Load variant descriptions and person names of all items with one
	 * query each. Optional, description() loads missing ones itself.
	 */
	public function prepare(iterable $items) : void {
		$vids = [];
		$pids = [];

		foreach ($items as $item) {
			$vid = (int) ($item['article_variant_id'] ?? 0);
			if ($vid > 0 && !array_key_exists($vid, $this->variants))
				$vids[$vid] = $vid;

			$pid = (int) ($item['person_id'] ?? 0);
			if ($pid > 0 && !array_key_exists($pid, $this->people))
				$pids[$pid] = $pid;
		}

		if (count($vids) > 0) {
			$this->variants += TableRegistry::getTableLocator()->get('Shop.ArticleVariants')
				->find('list', ['keyField' => 'id', 'valueField' => 'description'])
				->where(['ArticleVariants.id IN' => array_values($vids)])
				->toArray();

			// Remember missing ones, so we don't query them again
			$this->variants += array_fill_keys(array_values($vids), null);
		}

		if (count($pids) > 0) {
			$this->people += TableRegistry::getTableLocator()->get('People')
				->find('list', ['keyField' => 'id', 'valueField' => 'display_name'])
				->where(['People.id IN' => array_values($pids)])
				->toArray();

			$this->people += array_fill_keys(array_values($pids), null);
		}
	}

	/**
	 * "Description, Variant (Person)"
	 *
	 * Person: People.display_name for person_id, otherwise person_name 
	 * (cart items of new people).
	 */
	public function description($item) : string {
		$this->prepare([$item]);

		$description = (string) ($item['description'] ?? '');

		$vid = (int) ($item['article_variant_id'] ?? 0);
		if ($vid > 0 && strpos($description, ',') === false) {
			$variant = $this->variants[$vid] ?? null;
			if (!empty($variant))
				$description .= ', ' . $variant;
		}

		$pid = (int) ($item['person_id'] ?? 0);
		$name = $pid > 0 ? ($this->people[$pid] ?? null) : ($item['person_name'] ?? null);

		// Description is printed unescaped, but names are user input
		if (!empty($name))
			$description .= ' (' . h($name) . ')';

		return $description;
	}

	/**
	 * Key to sum up items with the same description, variant, person and price
	 */
	public function key($item) : string {
		return implode('-', [
			$item['description'] ?? '',
			$item['article_variant_id'] ?? '',
			$item['person_id'] ?? '',
			$item['person_uid'] ?? '',
			$item['price'] ?? ''
		]);
	}
}
