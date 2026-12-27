<?php
/*
 * Cart = array(
		'People' => array(
			[0] => person
			...
		),
		'Items' => array(
			[0] => item
			...
		)
	)
 */
namespace Shop\Controller\Component;

use Cake\Controller\Component;
use Cake\Event\Event;
use Cake\ORM\TableRegistry;

class CartComponent extends Component {
	public $components = array('Wizard.Wizard');

	private $cart = null;

	// Called after Controller::beforeFilter.
	// Thus, session variable Tournament.id should be set
	public function startup(Event $event) {
		$this->cart = $this->Wizard->read('cart');
		if ($this->cart === null) {
			$this->cart = array(
				'People' => array(),
				'Items' => array(),
				'Address' => array(),
				'PaymentMethod' => null,
				'order_id' => null
			);

			$this->Wizard->save('cart', $this->cart);
		}
	}


	// Called after render
	public function afterFilter(Event $event) {
		$this->Wizard->save('cart', $this->cart);
	}
	
	
	// Clear shopping cart
	public function clear() {
		$this->Wizard->delete('cart');
		
		// Reinitialize cart
		$this->cart = array(
			'People' => array(),
			'Items' => array(),
			'Address' => array(),
			'PaymentMethod' => null,
			'order_id' => null
		);
	}


	public function getPeople(string | array $type = null) : array {
		if ($type === null || $type === '' || $type === [])
			return $this->cart['People'];
		else if (is_string($type)) {
			$ret = [];
			foreach ($this->cart['People'] as $p) {
				if ($p['type'] === $type)
					$ret[] = $p;
			}
			
			return $ret;
		} else if (is_array($type)) {
			$ret = [];
			foreach ($type as $t) {
				foreach ($this->cart['People'] as $p) {
					if ($p['type'] === $t)
						$ret[] = $p;
				}
			}
			
			return $ret;
		}
		
		return [];
	}


	public function addPerson($person) {
		$this->getController()->loadModel('Shop.Articles');
		$this->getController()->loadModel('Shop.ArticleVariants');

		$article = $this->getController()->Articles->find('all', array(
			// Price is calculated from the contained prices
			'contain' => array(
				'ArticlePrices'
			),
			'conditions' => array(
				'tournament_id' => $this->getController()->getRequest()->getSession()->read('Tournaments.id'),
				'name' => $person['type'] ?? ''  // XXX How can this be null?
			)
		))->first();

		if (empty($article))
			return;
		
		if (!empty($person['variant_id'])) {			
			$variant = $this->getController()->ArticleVariants->find('all', array(
				'conditions' => array('ArticleVariants.id' => $person['variant_id'])
			))->first();
			
			if (!empty($variant)) {
				$article['article_variants'] = array(
					$variant
				);
			}
		}

		$this->cart['People'][] = $person;

		$this->addArticle($article->toArray());
	}


	public function removePerson($idx) {
		if ($idx >= count($this->cart['People']))
			return;
		
		$this->getController()->loadModel('Shop.Articles');

		$article = $this->getController()->Articles->find('all', array(
			'conditions' => array(
				'tournament_id' => $this->getController()->getRequest()->getSession()->read('Tournaments.id'),
				'name' => $this->cart['People'][$idx]['type']
			)
		))->first();

		// Remove personal articles of this person
		$uid = $this->cart['People'][$idx]['uniqid'] ?? null;
		if (!empty($uid)) {
			foreach ($this->cart['Items'] as $k => $item) {
				if (($item['person_uid'] ?? null) === $uid)
					unset($this->cart['Items'][$k]);
			}
		}

		// Update people details
		unset($this->cart['People'][$idx]);
		$this->cart['People'] = array_values($this->cart['People']);
		
		$key = $article['id'];
		
		$this->removeArticle($key);
	}
	
	
	public function getItems() {
		return $this->cart['Items'];
	}


	/**
	 * Add an article to the cart.
	 *
	 * Personal articles (personal == true) belong to exactly one person:
	 * either a new person in the cart ($personUid, the person's uniqid)
	 * or a person already in the database ($personId). Only the key carries
	 * a prefix ('u' / 'p'), the fields person_uid / person_id hold the
	 * plain values. A personal article can be added only once per person.
	 *
	 * @return bool false if the article could not be added
	 */
	public function addArticle($newArticle, ?string $personUid = null, ?int $personId = null) : bool {
		// key is a combination of article id and options
		$article_id = $newArticle['id'];
		$variant_id = null;

		$key = '' . $newArticle['id'];
		
		// Only the plain description is stored (shop_order_articles.description).
		// Variant and person are added for display only, see OrderArticleHelper.
		$description = $newArticle['description'];
		$displayDescription = $description;

		if (!empty($newArticle['article_variants'])) {
			$key .= 'v' . $newArticle['article_variants'][0]['id'];
			$variant_id = $newArticle['article_variants'][0]['id'];
			
			// "Description, Variant 1, Variant 2"
			foreach ($newArticle['article_variants'] as $v)
				$displayDescription .= ', ' . $v['description'];
		}

		$personal = !empty($newArticle['personal']);
		$personName = null;

		if ($personal) {
			// Exactly one of person_uid and person_id
			if (empty($personUid) === empty($personId))
				return false;

			if (!empty($personUid)) {
				$person = $this->_findPersonByUid($personUid);
				if ($person === null)
					return false;

				$key .= 'u' . $personUid;
				
				// Same as People.display_name: "Last, First"
				$personName = 
					$person['display_name'] ?? 
					(($person['last_name'] ?? '') . ', ' . ($person['first_name'] ?? ''))
				;
			} else {
				// Person in the database. The caller has to check that the 
				// person may be selected (belongs to the user)
				$personName = TableRegistry::getTableLocator()->get('People')
						->find()
						->select(['display_name'])
						->where(['id' => $personId])
						->first()
						?->display_name;
				
				if ($personName === null)
					return false;

				$key .= 'p' . $personId;
			}

			$personName = trim($personName, " ,");

			// "Description, Variant (Person)", names are user input
			if ($personName !== '')
				$displayDescription .= ' (' . h($personName) . ')';
		} else {
			$personUid = null;
			$personId = null;
		}

		// Personal articles only once per person
		if ($personal && isset($this->cart['Items'][$key]))
			return true;

		if (!isset($this->cart['Items'][$key])) {
			$price = $newArticle['price'];
			
			if (!empty($variant_id)) {
				$this->getController()->loadModel('Shop.ArticleVariants');
				$variant = $this->getController()->ArticleVariants->find('all', array(
					'conditions' => array('ArticleVariants.id' => $variant_id)
				))->first();
				
				if (!empty($variant)) {
					$price += $variant['price'];
				}
			}
			
			$this->cart['Items'][$key] = 
				array(
					'article_id' => $article_id,
					'article_variant_id' => $variant_id,
					'person_uid' => $personUid,
					'person_id' => $personId,
					'person_name' => $personName,
					'key' => $key,
					'quantity' => 0,
					'description' => $description,
					'display_description' => $displayDescription,
					'price' => $price,
					'total' => 0,
					'cancellation_fee' => 0
				) + $newArticle
			;
		}

		$this->setQuantity($key, $this->cart['Items'][$key]['quantity'] + 1);

		return true;
	}


	// Find a (new) person in the cart by its uniqid
	private function _findPersonByUid(string $uid) : ?array {
		foreach ($this->cart['People'] as $p) {
			if (($p['uniqid'] ?? null) === $uid)
				return $p;
		}

		return null;
	}


	public function removeArticle($key) {
		if (!isset($this->cart['Items'][$key]))
			return;
		
		$quantity = $this->cart['Items'][$key]['quantity'];
		
		if ($quantity == 1) {
			unset($this->cart['Items'][$key]);
		} else {
			$this->setQuantity($key, $quantity - 1);
		}

		$this->Wizard->save('cart', $this->cart);
	}


	public function setQuantity($key, $quantity) {
		if (isset($this->cart['Items'][$key])) {
			$item = $this->cart['Items'][$key];

			// Personal articles: one per person
			if (!empty($item['person_uid']) || !empty($item['person_id']))
				$quantity = min($quantity, 1);

			$this->cart['Items'][$key]['quantity'] = $quantity;

			$this->_calculatePrice($key);

			$this->Wizard->save('cart', $this->cart);
		}
	}


	private function _calculatePrice($key) {
		$quantity = $this->cart['Items'][$key]['quantity'];

		$this->cart['Items'][$key]['total'] = $this->cart['Items'][$key]['price'] * $quantity;
	}


	public function setAddress($address) {
		$this->cart['Address'] = $address;

		$this->Wizard->save('cart', $this->cart);
	}


	public function getAddress() {
		return $this->cart['Address'];
	}


	public function getTotal() {
		$total = 0;

		foreach ($this->cart['Items'] as $item) {
			$total += $item['total'];
		}

		return $total;
	}
	
	public function setPaymentMethod($method) {
		$this->cart['PaymentMethod'] = $method;
		
		$this->Wizard->save('cart', $this->cart);
	}
	
	public function getPaymentMethod() {
		return $this->cart['PaymentMethod'];
	}
	
	public function getOrderId() {
		return $this->cart['order_id'];
	}
	
	public function setOrderId($id = null) {
		$this->cart['order_id'] = $id;
	}
}
