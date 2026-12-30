<?php

namespace Shop\Controller\Component;

use Cake\Controller\Component;
use Cake\ORM\TableRegistry;
use Cake\Utility\Hash;
use Cake\Utility\Text;

use App\Model\Table\TypesTable;
use App\Model\Table\UsersTable;
use Shop\Model\Entity\Article;
use Shop\Model\Table\OrderStatusTable;
use Shop\Model\Table\OrdersTable;


class OrderUpdateComponent extends Component {
	
	public $components = ['MultipleFlash'];
	
	/**
	 * editParticipant(): may an article checked for a person, which is not
	 * an unassigned article of the current order, be added to an INVO order?
	 * Disabled for now: editing shall only assign existing articles.
	 */
	public $allowNewArticles = false;
	
	private $serializeWhitelist = array(
		'first_name',
		'last_name',
		'sex',
		'nation_id',
		'dob',
		'email',
		'phone',
		'type',         // Same as article, could be omitted
		'agb'           // doubtfull, could be omitted
	);
	
	public $Orders = null;
	public $Articles = null;
	public $ArticleVariants = null;
	public $OrderArticles = null;
	public $OrderStatus = null;
	public $OrderSettings = null;
	public $OrderAddresses = null;

	public function initialize(array $config) : void {	
		$this->Orders = TableRegistry::get('Shop.Orders');
		$this->Articles = TableRegistry::get('Shop.Articles');
		$this->ArticleVariants = TableRegistry::get('Shop.ArticleVariants');
		$this->OrderArticles = TableRegistry::get('Shop.OrderArticles');
		$this->OrderStatus = TableRegistry::get('Shop.OrderStatus');
		$this->OrderSettings = TableRegistry::get('Shop.OrderSettings');
		$this->OrderAddresses = TableRegistry::get('Shop.OrderAddresses');
		
		$this->Registrations = TableRegistry::get('Registrations');
		$this->Users = TableRegistry::get('Users');
	}
	
	
	public function addParticipant($rid, $items) {		
		$registration = $this->Registrations->find('all', array(
			'contain' => array('People'),
			'conditions' => array('Registrations.id' => $rid)
		))->first();
		
		if (empty($registration)) {
			$this->MultipleFlash->setFlash(__d('user', 'Unknown registration'), 'error');
			return false;
		}
		
		$tid = $registration['tournament_id'];
		$pid = $registration['person']['id'];
		$uid = $registration['person']['user_id'];
		$type_id = $registration['type_id'];
		$ct = date('Y-m-d H:i:s');

		if ($type_id == TypesTable::getPlayerId())
			$type = 'PLA';
		else if ($type_id == TypesTable::getAccId())
			$type = 'ACC';
		else if ($type_id == TypesTable::getCoachId())
			$type = 'COA';
		else {
			$this->MultipleFlash->setFlash(__d('user', 'Illegal type'), 'error');
			return false;
		}
		
		$registration['person']['type'] = $type;
		
		$user = $this->Users->find('all', array(
			'conditions' => array('Users.id' => $uid)
		))->first();
		
		if (empty($user)) {
			$this->MultipleFlash->setFlash(__d('user', 'Unknown user'), 'error');
			return false;
		}
		
		$invoStatusId = OrderStatusTable::getInvoiceId();
		
		$tmp = $this->Articles->find('all', array(
			'conditions' => array(
				'tournament_id' => $tid
			)
		));
		
		$articles = array();
		
		foreach ($tmp as $a) {
			$articles[$a['name']] = $a;
		}
		
		$order = $this->Orders->find('all', array(
			'conditions' => array(
				'tournament_id' => $tid,
				'user_id' => $uid,
				'order_status_id' => $invoStatusId
			)
		))->first();
		
		if ($order === null) {
			$order = $this->_createNewOrder($tid, $user, $invoStatusId, 'Invoice');
		}
		
		$article = $articles[$type];
		
		$order['order_articles'] = [];
		
		$order['order_articles'][] = $this->OrderArticles->newEntity(array(
			'article_id' => $article['id'],
			'description' => $article['description'],
			'quantity' => 1,
			'price' => $article['price'],
			'total' => $article['price'],
			'detail' => serialize(
				array_intersect_key(
						$registration['person']->toArray(),
						array_flip($this->serializeWhitelist)
				)
			),
			'person_id' => $pid
		));
		
		$order['total'] += $article['price'];
			
		foreach ($items as $name => $value) {
			if (empty($value))
				continue;
			
			$article = $articles[$name];
			
			// Personal articles only for allowed types (type_names)
			if ($article->personal && !$article->allowsType($type))
				continue;
			
			$order['order_articles'][] = $this->OrderArticles->newEntity(array(
				'article_id' => $article['id'],
				'description' => $article['description'],
				'quantity' => 1,
				'price' => $article['price'],
				'total' => $article['price'],
				'person_id' => $pid
			));			

			$order['total'] += $article['price'];
		}
		
		if (!$this->Orders->save($order, array('modified' => $ct))) {
			$this->MultipleFlash->setFlash(__d('user', 'The order could be be stored'), 'error');
			$this->log('Cannot store order', 'error');
			return false;
		}
		
		return true;
	}
	
	
	/**
	 * @param int $rid Registration id
	 * @param array $items Article name => checked (legacy, see $allowNewArticles)
	 * @param array $units Changed article units of the current order of the
	 *        person: list of ['oa' => order article id, 'box' => target], with
	 *        target 'assigned', 'unassigned', 'other' or 'deleted', 
	 *        see edit_participant.php and _applyUnits()
	 */
	public function editParticipant($rid, $items, array $units = []) {
		$registration = $this->Registrations->find('all', array(
			'contain' => array('People'),
			'conditions' => array(
				'Registrations.id' => $rid
			)
		))->first();
		
		if (empty($registration)) {
			$this->MultipleFlash->setFlash(__d('user', 'Unknown registration'), 'error');
			return false;
		}
		
		// Person has no user, which could only mean no order
		if (empty($registration['person']['user_id']))
			return true;
		
		$tid = $this->getController()->getRequest()->getSession()->read('Tournaments.id');
		$pid = $registration['person']['id'];
		$uid = $registration['person']['user_id'];
		$ct = date('Y-m-d H:i:s');
		
		if ($registration['type_id'] == TypesTable::getPlayerId())
			$type = 'PLA';
		else if ($registration['type_id'] == TypesTable::getAccId())
			$type = 'ACC';
		else if ($registration['type_id'] == TypesTable::getCoachId())
			$type = 'COA';
		else
			return true;
		
		// $registration comes from Registrastions table and doesn't contain 'type'
		$registration['person']['type'] = $type;
		
		// Assign / unassign / delete / restore article units first, so the
		// order articles read below are up to date
		if (count($units) > 0 && !$this->_applyUnits($pid, $type, $units))
			return false;
		
		$user = $this->Users->find('all', array(
			'conditions' => array('id' => $uid )
		))->first();
		
		$invoStatusId = OrderStatusTable::getInvoiceId();
		$paidStatusId = OrderStatusTable::getPaidId();
		$incoStatusId = OrderStatusTable::getIncompleteId();

		// Map article name to article
		$tmp = $this->Articles->find('all', array(
			'conditions' => array(
				'tournament_id' => $tid
			)
		));

		$articles = array();
		foreach ($tmp as $t) {
			$articles[$t['name']] = $t;
		}

		// Map order article name to order article
		// Find all orders beloging to them
		// Find an order in state INVO to add new articles, if necessary
		$tmp = $this->OrderArticles->find('all', array(
			'contain' => array('Articles'),
			'conditions' => array(
				'person_id' => $pid,
				'OR' => array(
					'cancelled IS NULL',
					'Articles.name' => $type
				)
			)
		));
		
		$orders = array();
		$invoiceOrder = null;
		
		$orderArticles = array();
		foreach ($tmp as $t) {
			$orderArticles[$t['article']['name']] = $t;
			
			if (!isset($orders[$t['order_id']])) {
				$order = $this->Orders->find('all', array(
					'conditions' => array('id' => $t['order_id'])
				))->first();
				
				$order['order_articles'] = array();
				
				$orders[$t['order_id']] = $order;
				
				if ($order['order_status_id'] == $invoStatusId)
					$invoiceOrder = $order;
			}
		}
		
		reset($orderArticles);				
		
		// Modify person detail in order article, if necessary
		// But don't cancel
		if (isset($orderArticles[$type])) 
			$personArticle = $orderArticles[$type];
		else
			return true;  // Person does not come from an order

		// Don't edit a cancelled and already cancelled person
		if ( !empty($registration['cancelled']) && !empty($personArticle['cancelled']) )
			return true;
		
		if (empty($orders[$personArticle['order_id']]))
			return true; // Should not happen
		
		if (empty($personArticle['detail']))
			return true; // Should not happen
		
		if (empty($invoiceOrder)) {
			// Not found for this person: find for user
			$invoiceOrder = $this->Orders->find('all', array(
				'conditions' => array(
					'user_id' => $uid,
					'order_status_id' => $invoStatusId
				)
			))->first();
		}
		
		if (empty($invoiceOrder)) {
			// Still not found: create a new one
			$invoiceOrder = $this->_createNewOrder($tid, $user, $invoStatusId, 'Invoice');
			
			$invoiceAddress = $this->OrderAddresses->find('all', array(
				'conditions' => array(
					'order_id' => $personArticle['order_id'],
					'type' => 'P'
				)
			))->first();
			
			if (!empty($invoiceAddress)) {
				unset($invoiceAddress['id']);
				unset($invoiceAddress['order_id']);
				
				$invoiceAddress->setNew(true);
				
				$invoiceOrder['invoice_address'] = $invoiceAddress;
			}
		}
		
		if (!isset($invoiceOrder['order_articles']))
			$invoiceOrder['order_articles'] = array();

		$orderPerson = unserialize($personArticle['detail']);

		$personOrderId = $personArticle['order_id'];
		
		$diff = false;
		foreach ($this->serializeWhitelist as $key) {
			if (!isset($registration['person'][$key]))
				continue;
			
			$diff |= $orderPerson[$key] != $registration['person'][$key];
			$orderPerson[$key] = $registration['person'][$key];
		}

		$newArticle = array(
			'id' => $personArticle['id'],
			'detail' => serialize(array_intersect_key(
						$orderPerson,
						array_flip($this->serializeWhitelist)
				)
			)
		);

		// If he is not cancelled but was, correct this
		if (empty($registration['cancelled']) && !empty($personArticle['cancelled'])) {
			if ($orders[$personOrderId]['order_status_id'] == $invoStatusId) {
				// This order is still in state INVO, so no problem
				$newArticle['cancelled'] = null;

				$orders[$personOrderId]['order_articles'][] = $newArticle;
				
				$orders[$personOrderId]['total'] += $personArticle['price'];
			} else if (
					($orders[$personOrderId]['order_status_id'] == $paidStatusId ||
					 $orders[$personOrderId]['order_status_id'] == $incoStatusId) && 
					$personArticle['cancellation_fee'] == $personArticle['total'] && 
					$orders[$personOrderId]['cancellation_discount'] == 0 ) {
				// There was no refund made and the order is still valid, so set back to the original state
				$orders[$personOrderId]['cancellation_fee'] -= $personArticle['cancellation_fee'];
				
				$newArticle['cancelled'] = null;

				$orders[$personOrderId]['order_articles'][] = $newArticle;
				
				$orders[$personOrderId]['total'] += $personArticle['price'];
			} else {
				$orders[$personOrderId]['order_articles'][] = array(
					'id' => $personArticle['id'],
					'person_id' => null,
				);
				
				$invoiceOrder['order_articles'][] = array(
					'article_id' => $personArticle['article_id'],
					'article_variant_id' => $personArticle['article_variant_id'],
					'description' => $personArticle['description'],
					'quantity' => 1,
					'detail' => $newArticle['detail'],
					'person_id' => $personArticle['person_id'],
					'price' => $personArticle['price'],
					'total' => $personArticle['price'],
				);
				
				$invoiceOrder['total'] += $personArticle['price'];
			}
		} else if ($diff) {
			$orders[$personOrderId]['order_articles'][] = $newArticle;
		}

		// Check all articles if they are new (append to invoice) or cancelled
		foreach ($items as $name => $value) {
			$article = $articles[$name];
			if (empty($value)) {
				// Article cancelled; ignore if it was already cancelled, i.e. not in list				
				if (empty($orderArticles[$name]))
					continue;
				
				// Personal article: only unassign it, so it can be assigned to 
				// another person. Cancelling is done via storno only.
				if ($article->personal) {
					if (!$this->_unassign($article['id'], $pid))
						return false;
					
					continue;
				}

				$oldArticle = $orderArticles[$name];
				$articleOrderId = $oldArticle['order_id'];
				
				// Only orders in state INVO can be partially cancelled this way
				if ($orders[$articleOrderId]['order_status_id'] != $invoStatusId)
					return false;

				$orders[$articleOrderId]['order_articles'][] = array(
					'id' => $oldArticle['id'],
					'total' => $oldArticle['total'],
					'cancelled' => $ct
				);
				$orders[$articleOrderId]['total'] -= $oldArticle['total'];
			} else {
				// Article not cancelled; ignore if it was not cancelled, i.e. not in list
				if (!empty($orderArticles[$name]))
					continue;
				
				// Personal article: assign an unassigned one of the current order
				if ($article->personal && $article->allowsType($type)) {
					$assigned = $this->_assignUnassigned($personArticle['order_id'], $article['id'], $pid);
					
					if ($assigned === false)
						return false;
					
					if ($assigned === true)
						continue;
				}
				
				// No new articles (for now)
				if (!$this->allowNewArticles)
					continue;

				// Create a new article with exactly one item
				$newArticle = array(
					'order_id' => $order['id'],
					'article_id' => $article['id'],
					'person_id' => $pid,
					'description' => $article['description'],
					'quantity' => 1,
					'price' => $article['price'],
					'total' => $article['price'],
					'cancelled' => null,
				);

				if (!empty($orderArticles[$name]['id']))
					$newArticle['id'] = $orderArticles[$name]['id'];

				$invoiceOrder['total'] += $newArticle['total'];

				$invoiceOrder['order_articles'][] = $newArticle;
			}
		}
		
		$options = ['modified' => $ct];
		
		foreach ($orders as $oid => $data) {
			if (count($data['order_articles']) === 0)
				continue;
			
			// Update the order articles directly. Patching them via the hasMany
			// association of an order loaded without its order articles creates 
			// new entities with an existing id, so saving the order failed.
			foreach ($data['order_articles'] as $changes) {
				$oa = $this->OrderArticles->get($changes['id']);
				$oa = $this->OrderArticles->patchEntity($oa, $changes);
				
				if (!$this->OrderArticles->save($oa)) {
					$this->MultipleFlash->setFlash(__('Could not update order article'), 'error');
					return false;
				}
			}
			
			// And the totals of the order
			$order = $this->Orders->get($oid);
			$order->total = $data['total'];
			$order->cancellation_fee = $data['cancellation_fee'];
			
			if (!$this->Orders->save($order, $options)) {
				$this->MultipleFlash->setFlash(__('Could not update order'), 'error');
				return false;
			}
		}
		
		if (count($invoiceOrder['order_articles']) !== 0) {
			if (!$this->Orders->save($invoiceOrder, $options))
				return false;
		}

		return true;
	}
	
	
	public function deleteParticipant($pid) {
		$orderItems = $this->OrderArticles->find('all', array(
			'conditions' => array(
				'OrderArticles.person_id' => $pid
			)
		))->toArray();
		
		if (empty($orderItems))
			return true;
		
		$order = $this->Orders->find('all', array(
			'contain' => array('OrderStatus'),
			'conditions' => array(
				'Orders.id' => $orderItems[0]['order_id']
			)
		))->first();
		
		if (empty($order))
			return true;

		if ($order['order_status']['name'] == 'PAID') {
			$this->MultipleFlash->setFlash(__('To apply refunds you shall cancel within order {0} directly', $order['invoice']), 'error');
			return false;			
		}
		
		if ($order['order_status']['name'] != 'INVO') {
			$this->MultipleFlash->setFlash(__('Order is in the wrong state {0} to cancel people', $order['order_status']['description']), 'error');
			return false;
		}
		
		unset($order['order_status']);

		$ct = date('Y-m-d H:i:s');
		
		$order['order_articles'] = array();
		
		foreach ($orderItems as $item) {
			if (!empty($item['cancelled']))
				continue;
			
			$item['cancelled'] = $ct;
			$order['total'] -= $item['total'];
			$order['order_articles'][] = $item;
		}
		
		return $this->Orders->save($order, array('modified' => $ct));		
	}
	
	/**
	 * Assign an unassigned (no person, not cancelled) order article of an
	 * order to a person. If the order article has quantity > 1, one unit is
	 * split off and assigned, the rest stays unassigned.
	 *
	 * The caller has to check that the article is personal and allowed for
	 * the type of the person.
	 *
	 * @return bool|null true if assigned, null if there is none, false on error
	 */
	private function _assignUnassigned($orderId, $articleId, $pid) : ?bool {
		$oa = $this->OrderArticles->find()
			->where([
				'order_id' => $orderId,
				'article_id' => $articleId,
				'person_id IS' => null,
				'cancelled IS' => null,
				'quantity >' => 0
			])
			->order(['id' => 'ASC'])
			->first();
		
		if ($oa === null)
			return null;
		
		if ($oa->quantity > 1) {
			// Split off one unit for the person
			$new = $this->OrderArticles->newEntity([
				'order_id' => $oa->order_id,
				'article_id' => $oa->article_id,
				'article_variant_id' => $oa->article_variant_id,
				'detail' => $oa->detail,
				'description' => $oa->description,
				'person_id' => $pid,
				'quantity' => 1,
				'price' => $oa->price,
				'total' => $oa->price,
				'cancellation_fee' => $oa->cancellation_fee
			]);
			
			$oa->quantity -= 1;
			$oa->total -= $oa->price;
			
			if (!$this->OrderArticles->save($oa) || !$this->OrderArticles->save($new)) {
				$this->MultipleFlash->setFlash(__('Could not assign the article'), 'error');
				return false;
			}
		} else {
			$oa->person_id = $pid;
			
			if (!$this->OrderArticles->save($oa)) {
				$this->MultipleFlash->setFlash(__('Could not assign the article'), 'error');
				return false;
			}
		}
		
		return true;
	}
	
	
	/**
	 * Apply the changed article units of edit_participant.php to the current
	 * order of a person. Each unit is one item (quantity 1) of an order article:
	 * ['oa' => order article id, 'box' => target].
	 *
	 * Targets:
	 * - 'assigned':   personal article, not cancelled, person_id = $pid
	 * - 'unassigned': personal article, not cancelled, person_id = null
	 * - 'other':      not cancelled, person_id unchanged
	 * - 'deleted':    cancelled, person_id unchanged (so it can be restored)
	 *
	 * Deleting and restoring (changing "cancelled") is only allowed for root
	 * in orders in state INVO. Participant articles (PLA, ACC, ...) can't be 
	 * changed here. Order articles with quantity > 1 are split.
	 */
	private function _applyUnits($pid, $type, array $units) : bool {
		$personArticle = $this->_getPersonArticle($pid);

		// Without an own order only personal articles of other orders can be changed
		$orderId = $personArticle->order_id ?? null;
		$order = $orderId === null ? null : $this->Orders->get($orderId);

		$isInvoice = $order !== null && $order->order_status_id == OrderStatusTable::getInvoiceId();
		$isRoot = UsersTable::hasRootPrivileges($this->getController()->_getCurrentUser());
		$ct = date('Y-m-d H:i:s');
		
		// Count units per order article and target
		$groups = [];
		foreach ($units as $u) {
			$oaId = (int) ($u['oa'] ?? 0);
			$box = $u['box'] ?? '';
			
			if ($oaId <= 0 || !in_array($box, ['assigned', 'unassigned', 'other', 'deleted'], true))
				continue;
			
			$groups[$oaId][$box] = ($groups[$oaId][$box] ?? 0) + 1;
		}
		
		$totalDelta = 0.;
		
		foreach ($groups as $oaId => $boxes) {
			foreach ($boxes as $box => $n) {
				// Read again, a previous split may have changed the quantity
				$oa = $this->OrderArticles->find()
					->contain(['Articles'])
					->where(['OrderArticles.id' => $oaId])
					->first();
				
				if ($oa === null || $oa->article->is_participant) {
					$this->MultipleFlash->setFlash(__('Invalid article'), 'error');
					return false;
				}

				// Personal article of the person from another order:
				// it can only be unassigned (see _getPersonRows())
				$foreign = ($orderId === null || $oa->order_id != $orderId);

				if ($foreign && (
						!$oa->article->personal ||
						$oa->person_id != $pid ||
						!empty($oa->cancelled) ||
						!in_array($box, ['assigned', 'unassigned'], true))) {
					$this->MultipleFlash->setFlash(__('Invalid article'), 'error');
					return false;
				}

				$article = $oa->article;
				$changes = [];

				// Delete / restore
				$cancel = ($box === 'deleted');
				if ($cancel !== !empty($oa->cancelled)) {
					if (!$isRoot || !$isInvoice) {
						$this->MultipleFlash->setFlash(__('Articles can only be deleted or restored in invoices'), 'error');
						return false;
					}
					
					$changes['cancelled'] = $cancel ? $ct : null;
				}
				
				// Assign / unassign
				if ($box === 'assigned' || $box === 'unassigned') {
					if (!$article->personal || (!empty($oa->person_id) && $oa->person_id != $pid)) {
						$this->MultipleFlash->setFlash(__('Invalid article'), 'error');
						return false;
					}
					
					if ($box === 'assigned' && !$article->allowsType($type)) {
						$this->MultipleFlash->setFlash(__('{0} cannot be assigned to this person', $article->description), 'error');
						return false;
					}
					
					$changes['person_id'] = ($box === 'assigned') ? $pid : null;
				}
				
				if (count($changes) === 0)
					continue;
				
				$n = min($n, $oa->quantity);
				
				if (!$this->_changeUnits($oa, $n, $changes))
					return false;
				
				if (array_key_exists('cancelled', $changes))
					$totalDelta += ($cancel ? -1 : 1) * $n * $oa->price;
			}
		}
		
		if ($totalDelta != 0. && $order !== null) {
			$order->total += $totalDelta;
			
			if (!$this->Orders->save($order, ['modified' => $ct])) {
				$this->MultipleFlash->setFlash(__('Could not update order'), 'error');
				return false;
			}
		}
		
		return true;
	}
	
	
	/**
	 * Apply $changes to $n units of an order article. If the order article 
	 * has more units, $n units are split off as a new order article.
	 */
	private function _changeUnits($oa, int $n, array $changes) : bool {
		if ($n <= 0)
			return true;
		
		if ($n < $oa->quantity) {
			$new = $this->OrderArticles->newEntity($changes + [
				'order_id' => $oa->order_id,
				'article_id' => $oa->article_id,
				'article_variant_id' => $oa->article_variant_id,
				'detail' => $oa->detail,
				'description' => $oa->description,
				'person_id' => $oa->person_id,
				'quantity' => $n,
				'price' => $oa->price,
				'total' => $n * $oa->price,
				'cancelled' => $oa->cancelled,
				'cancellation_fee' => $oa->cancellation_fee
			]);
			
			$oa->quantity -= $n;
			$oa->total -= $n * $oa->price;
			
			$ok = $this->OrderArticles->save($oa) && $this->OrderArticles->save($new);
		} else {
			$oa = $this->OrderArticles->patchEntity($oa, $changes);
			$ok = (bool) $this->OrderArticles->save($oa);
		}
		
		if (!$ok)
			$this->MultipleFlash->setFlash(__('Could not update order article'), 'error');
		
		return $ok;
	}
	
	
	/**
	 * Order articles of a person for edit_participant, without participant
	 * articles (PLA, ACC, ...), from two sources:
	 * - person: personal articles assigned to the person, from all orders
	 *           (person LEFT JOIN order articles), see _getPersonRows()
	 *           -> boxes assigned / deleted
	 * - order:  the other articles of the current order (the one with the
	 *           participant article): unassigned personal articles, personal
	 *           articles of other people and non-personal articles
	 *           -> boxes unassigned / other / deleted
	 * Cancelled ones are included for the current order only.
	 *
	 * @return array ['rows' => order articles with article, 'status' => OrderStatus.name, 'type' => type of person]
	 */
	private function _getOrderRows($pid) : array {
		$personArticle = $this->_getPersonArticle($pid);

		// Personal articles of the person, from all orders
		$personRows = $this->_getPersonRows($pid, $personArticle->order_id ?? null);

		if ($personArticle === null)
			return ['rows' => $personRows, 'status' => null, 'type' => $this->_getPersonType($pid)];

		$order = $this->Orders->find()
			->contain(['OrderStatus'])
			->where(['Orders.id' => $personArticle->order_id])
			->first();
		
		$rows = $this->OrderArticles->find()
			->contain(['Articles'])
			->where([
				'OrderArticles.order_id' => $personArticle->order_id,
				'OrderArticles.quantity >' => 0,
				'Articles.name NOT IN' => Article::PARTICIPANT_NAMES,
				// Without the personal articles of this person, they are in $personRows
				'OR' => [
					'Articles.personal' => false,
					'OrderArticles.person_id IS' => null,
					'OrderArticles.person_id <>' => $pid
				]
			])
			->order(['Articles.sort_order' => 'ASC', 'OrderArticles.id' => 'ASC'])
			->all()
			->toList();
		
		return [
			'rows' => array_merge($personRows, $rows),
			'status' => $order->order_status->name ?? null,
			'type' => $personArticle->article->name
		];
	}


	/**
	 * Personal order articles assigned to a person, from all orders, e.g. also
	 * XDBL bought later in a separate order. Cancelled ones only from the
	 * current order (they can be restored there by root in INVO only).
	 * For articles of other orders the label of their order is set as
	 * "foreign_order", they can only be unassigned (see _applyUnits()).
	 */
	private function _getPersonRows($pid, $currentOrderId) : array {
		$rows = $this->OrderArticles->find()
			->contain(['Articles', 'Orders'])
			->where([
				'OrderArticles.person_id' => $pid,
				'OrderArticles.quantity >' => 0,
				'Articles.personal' => true,
				'Articles.name NOT IN' => Article::PARTICIPANT_NAMES,
				'OR' => [
					'OrderArticles.cancelled IS' => null,
					'OrderArticles.order_id' => $currentOrderId ?? 0
				]
			])
			->order(['Articles.sort_order' => 'ASC', 'OrderArticles.id' => 'ASC'])
			->all()
			->toList();

		foreach ($rows as $oa) {
			if ($currentOrderId !== null && $oa->order_id == $currentOrderId)
				continue;

			$oa->foreign_order = empty($oa->order->invoice) ? '#' . $oa->order_id : $oa->order->invoice;
			$oa->setDirty('foreign_order', false);
		}

		return $rows;
	}
	
	
	/**
	 * Unassign the (not cancelled) order articles of an article from a person.
	 * The order articles stay as they are, only person_id is cleared.
	 */
	private function _unassign($articleId, $pid) : bool {
		$rows = $this->OrderArticles->find()
			->where([
				'article_id' => $articleId,
				'person_id' => $pid,
				'cancelled IS' => null
			]);
		
		foreach ($rows as $oa) {
			$oa->person_id = null;
			
			if (!$this->OrderArticles->save($oa)) {
				$this->MultipleFlash->setFlash(__('Could not unassign the article'), 'error');
				return false;
			}
		}
		
		return true;
	}
	
	
	/**
	 * The (not cancelled) participant order article (Article::PARTICIPANT_NAMES)
	 * of a person.
	 * Its order is the current order of the person, the article name the type.
	 */
	private function _getPersonArticle($pid) {
		return $this->OrderArticles->find()
			->contain(['Articles'])
			->where([
				'OrderArticles.person_id' => $pid,
				'OrderArticles.cancelled IS' => null,
				'Articles.name IN' => Article::PARTICIPANT_NAMES
			])
			->order(['OrderArticles.id' => 'DESC'])
			->first();
	}
	
	
	/**
	 * Non-personal articles (not cancelled) of the current order of a person,
	 * regardless of person_id: [article_id => quantity]
	 */
	private function _getOrderItems($pid) : array {
		$personArticle = $this->_getPersonArticle($pid);
		
		if ($personArticle === null)
			return [];
		
		$rows = $this->OrderArticles->find()
			->innerJoinWith('Articles', fn($q) => $q->where([
				'Articles.personal' => false,
				'Articles.name NOT IN' => Article::PARTICIPANT_NAMES
			]))
			->where([
				'OrderArticles.order_id' => $personArticle->order_id,
				'OrderArticles.cancelled IS' => null
			]);
		
		$items = [];
		foreach ($rows as $row) {
			$aid = $row->article_id;
			$items[$aid] = ($items[$aid] ?? 0) + $row->quantity;
		}
		
		return $items;
	}
	
	
	/**
	 * Unassigned personal articles of the current order of a person, which
	 * may be assigned to the person (type_names): [article_id => quantity]
	 *
	 * The current order is the one with the (not cancelled) participant
	 * article of the person, whose name is also the type of the person.
	 */
	private function _getUnassignedArticles($pid) : array {
		$personArticle = $this->_getPersonArticle($pid);
		
		if ($personArticle === null)
			return [];
		
		$type = $personArticle->article->name;
		
		$rows = $this->OrderArticles->find()
			->contain(['Articles'])
			->where([
				'OrderArticles.order_id' => $personArticle->order_id,
				'OrderArticles.person_id IS' => null,
				'OrderArticles.cancelled IS' => null,
				'OrderArticles.quantity >' => 0,
				'Articles.personal' => true
			]);
		
		$unassigned = [];
		foreach ($rows as $row) {
			if (!$row->article->allowsType($type))
				continue;
			
			$aid = $row->article_id;
			$unassigned[$aid] = ($unassigned[$aid] ?? 0) + $row->quantity;
		}
		
		return $unassigned;
	}


	/**
	 * Only root may assign personal articles of other orders (for now)
	 */
	private function _mayAssignForeign() : bool {
		return UsersTable::hasRootPrivileges($this->getController()->_getCurrentUser());
	}


	/**
	 * Type of a person (Article::PARTICIPANT_NAMES): name of the participant
	 * article, or, if the person has no order, from the registration
	 */
	private function _getPersonType($pid) : ?string {
		$personArticle = $this->_getPersonArticle($pid);

		if ($personArticle !== null)
			return $personArticle->article->name;

		$tid = $this->getController()->getRequest()->getSession()->read('Tournaments.id');

		$typeId = $this->Registrations->fieldByConditions('type_id', [
			'person_id' => $pid,
			'tournament_id' => $tid
		]);

		if ($typeId == TypesTable::getPlayerId())
			return 'PLA';
		if ($typeId == TypesTable::getAccId())
			return 'ACC';
		if ($typeId == TypesTable::getCoachId())
			return 'COA';

		return null;
	}


	/**
	 * Order states in which unassigned personal articles of other orders
	 * may be assigned
	 */
	private function _getForeignStatusIds() : array {
		return [
			OrderStatusTable::getPaidId(),
			OrderStatusTable::getIncompleteId(),
			OrderStatusTable::getInvoiceId()
		];
	}


	/**
	 * Personal articles the person doesn't have yet, with the other orders
	 * containing unassigned (not cancelled) units of them, e.g. XDBL bought
	 * later in a separate order without a person:
	 * [article_id => ['article' => Article, 'orders' => [order_id => label]]]
	 *
	 * The current order of the person is excluded, its unassigned articles
	 * are shown in the box "unassigned".
	 */
	private function _getForeignUnassigned($pid) : array {
		if (!$this->_mayAssignForeign())
			return [];

		$tid = $this->getController()->getRequest()->getSession()->read('Tournaments.id');
		$type = $this->_getPersonType($pid);
		$personArticle = $this->_getPersonArticle($pid);
		$currentOrderId = $personArticle->order_id ?? 0;

		// Personal articles the person already has
		$have = $this->OrderArticles->find('list', [
				'keyField' => 'article_id',
				'valueField' => 'article_id'
			])
			->where([
				'person_id' => $pid,
				'cancelled IS' => null
			])
			->toArray();

		$rows = $this->OrderArticles->find()
			->contain(['Articles', 'Orders' => ['InvoiceAddresses']])
			->where([
				'Articles.tournament_id' => $tid,
				'Articles.personal' => true,
				'OrderArticles.person_id IS' => null,
				'OrderArticles.cancelled IS' => null,
				'OrderArticles.quantity >' => 0,
				'OrderArticles.order_id <>' => $currentOrderId,
				'Orders.order_status_id IN' => $this->_getForeignStatusIds()
			])
			->order(['Articles.sort_order' => 'ASC', 'Orders.invoice' => 'ASC', 'Orders.id' => 'ASC']);

		$ret = [];
		$counts = [];

		foreach ($rows as $oa) {
			$article = $oa->article;

			if (isset($have[$article->id]) || !$article->allowsType($type))
				continue;

			$aid = $article->id;
			$oid = $oa->order_id;

			if (!isset($ret[$aid]))
				$ret[$aid] = ['article' => $article, 'orders' => []];

			$counts[$aid][$oid] = ($counts[$aid][$oid] ?? 0) + $oa->quantity;

			$order = $oa->order;
			$label = empty($order->invoice) ? '#' . $order->id : $order->invoice;

			$address = $order->invoice_address ?? null;
			if ($address !== null)
				$label .= ' - ' . $address->last_name . ', ' . $address->first_name;

			$ret[$aid]['orders'][$oid] = $label . ' (' . $counts[$aid][$oid] . ')';
		}

		return $ret;
	}


	/**
	 * Assign one unassigned unit of a personal article from another order
	 * to the person, see _getForeignUnassigned() and edit_participant.php.
	 * If the order article has more units, one is split off.
	 *
	 * @param array $assign [article_id => order_id], empty order_id: nothing to do
	 */
	public function assignFromOrders($pid, array $assign) : bool {
		$assign = array_filter($assign);

		if (count($assign) === 0)
			return true;

		if (!$this->_mayAssignForeign()) {
			$this->MultipleFlash->setFlash(__('You are not allowed to do this'), 'error');
			return false;
		}

		// Re-read the possible choices, which also checks article, type,
		// order state and that the person doesn't have the article yet
		$foreign = $this->_getForeignUnassigned($pid);

		foreach ($assign as $aid => $oid) {
			$aid = (int) $aid;
			$oid = (int) $oid;

			if (!isset($foreign[$aid]['orders'][$oid])) {
				$this->MultipleFlash->setFlash(__('Invalid article'), 'error');
				return false;
			}

			$assigned = $this->_assignUnassigned($oid, $aid, $pid);

			if ($assigned === false)
				return false;

			if ($assigned === null) {
				$this->MultipleFlash->setFlash(__('Invalid article'), 'error');
				return false;
			}
		}

		return true;
	}


	public function setVarsForRegistration($pid = null) {
		$tid = $this->getController()->getRequest()->getSession()->read('Tournaments.id');
		
		$orderArticles = array();
		$unassignedArticles = array();
		$orderItems = array();
		
		if ($pid !== null) {
			$tmp = $this->OrderArticles->find('all', array(
				'conditions' => array(
					'OrderArticles.person_id' => $pid,
					'OrderArticles.cancelled IS NULL',
				),
				'fields' => array(
					'OrderArticles.article_id', 
					'sum' => 'SUM(OrderArticles.quantity)'
				),
				'group' => array('article_id')
			))->toArray();
			
			$orderArticles = 
				Hash::combine($tmp, 
						'{n}.article_id', 
						'{n}.sum'
				)
			;
			
			$this->getController()->set('orderarticles', $orderArticles);
			
			$unassignedArticles = $this->_getUnassignedArticles($pid);
			$orderItems = $this->_getOrderItems($pid);
			
			$this->getController()->set('unassignedArticles', $unassignedArticles);
			$this->getController()->set('orderItems', $orderItems);
			
			// Article units of the current order for edit_participant
			$orderRows = $this->_getOrderRows($pid);
			$this->getController()->set('orderRows', $orderRows['rows']);
			$this->getController()->set('orderStatus', $orderRows['status']);
			$this->getController()->set('personType', $orderRows['type']);

			// Unassigned personal articles of other orders (root only)
			$this->getController()->set('foreignUnassigned', $this->_getForeignUnassigned($pid));
		}
		
		// Articles in the order(s) are shown even if not available anymore
		$knownIds = array_values(array_unique(array_merge(
			array_keys($orderArticles),
			array_keys($unassignedArticles),
			array_keys($orderItems),
			[0]
		)));

		$this->getController()->set('articles', $this->Articles->find('all', array(
			'conditions' => array(
				'tournament_id' => $tid,
				'visible' => 1,
				// Two 'OR' keys in one array would override each other
				'AND' => array(
					array('OR' => array(
						'available_from IS NULL',
						'available_from <=' => date('Y-m-d'),
						'Articles.id IN' => $knownIds
					)),
					array('OR' => array(
						'available_until IS NULL',
						'available_until >=' => date('Y-m-d'),
						'Articles.id IN' => $knownIds
					))
				)
			),
			'order' => array('sort_order' => 'ASC')
		)));
		
		// Types.name => Types.id, to map Articles.type_names to the type selection
		$this->getController()->set('typeIds', TableRegistry::getTableLocator()->get('Types')
			->find('list', ['keyField' => 'name', 'valueField' => 'id'])
			->toArray()
		);
	}
	
		// Calculate, which articles will put this order on the waiting list
	public function calculateWaiting() {
		$controller = $this->getController();
		$controller->loadModel('Shop.OrderStatus');
		$controller->loadModel('Shop.OrderArticles');
		$controller->loadModel('Shop.Articles');
		$controller->loadModel('Shop.Allotments');
		$controller->loadModel('Registrations');
		
		$tid = $this->getController()->getRequest()->getSession()->read('Tournaments.id');
		
		$stati = $controller->OrderStatus->find('list', array(
			'fields' => array('name', 'id')
		))->toArray();
		$articles = $controller->Articles->find('list', array(
			'fields' => array('id', 'name'),
			'conditions' => array('Articles.tournament_id' => $tid)
		))->toArray();
		
		$available = $controller->Articles->find('list', array(
			'fields' => array('name', 'available'),
			'conditions' => array('Articles.tournament_id' => $tid)
		))->toArray();
		
		$sold = array();
		$pending = array();
		$allotted = array();
		$waiting = array();
		$cart = array();
		$override = array();
		
		foreach ($articles as $k => $v) {
			$sold[$v] = 0;
			$pending[$v] = 0;
			$allotted[$v] = 0;
			$waiting[$v] = 0;
			$cart[$v] = 0;
			$override[$v] = false;
		}	
		
		$allotments = $controller->Allotments->find('all', array(
			'contain' => ['Articles'],
			'conditions' => [
				'Articles.tournament_id' => $tid
			]
		));
		
		foreach ($allotments as $a) {
			$sum = $controller->OrderArticles->find()
				->contain(['Orders'])
				->where([
					'article_id' => $a['article_id'],
					'Orders.user_id' => $a['user_id'],
					'cancelled IS NULL'
				])
				->select(['count' => 'SUM(quantity)'])
				->group(['Orders.user_id', 'article_id'])
				->first()
			;
			
			if ($sum === null)
				$sum = ['count' => 0];
			
			if ($sum['count'] < $a['allotment']) {
				$allotted[$a['article']['name']] += ($a['allotment'] - $sum['count']);
				
				if ($controller->Auth->user('id') == $a['user_id'])
					$override[$a['article']['name']] = true;
			}
		}
		
		$tmp = $controller->OrderArticles->find('all', array(
			'contain' => array('Orders', 'Articles'),
			'fields' => array('count' => 'SUM(OrderArticles.quantity)', 'Articles.name'),
			'group' => array('Articles.name'),
			'conditions' => array(
				'OrderArticles.cancelled IS NULL',
				'Articles.tournament_id' => $tid,
				'Orders.order_status_id IN' => array($stati['PAID'], $stati['INCO'], $stati['INVO'])
			)
		));
		
		foreach ($tmp as $v) {
			$sold[$v['article']['name']] = (int) $v['count'];
		}
		
		$tmp = $controller->OrderArticles->find('all', array(
			'contain' => array('Orders', 'Articles'),
			'fields' => array('count' => 'SUM(OrderArticles.quantity)', 'Articles.name'),
			'group' => array('Articles.name'),
			'conditions' => array(
				'OrderArticles.cancelled IS NULL',
				'Articles.tournament_id' => $tid,
				'Orders.order_status_id' => $stati['PEND']
			)
		));
		
		foreach ($tmp as $v) {
			$pending[$v['article']['name']] = (int) $v['count'];
		}
		
		$tmp = $controller->OrderArticles->find('all', array(
			'contain' => array('Orders', 'Articles'),
			'fields' => array('count' => 'SUM(OrderArticles.quantity)', 'Articles.name'),
			'group' => array('Articles.name'),
			'conditions' => array(
				'OrderArticles.cancelled IS NULL',
				'Articles.tournament_id' => $tid,
				'Orders.order_status_id' => $stati['WAIT']
			)
		));
		
		foreach ($tmp as $v) {
			$waiting[$v['article']['name']] = $v['count'];
		}
		
		if ( $controller->components()->has('Cart') ) {
			$tmp = $this->getController()->Cart->getItems();
			foreach ($articles as $k => $v) {
				foreach ($tmp as $oa) {
					if ($oa['article_id'] == $k)
						$cart[$v] += $oa['quantity'];
				}
			}
		}
		
		$ret = array();

		foreach ($articles as $name) {
			$ret[$name] =
					!empty($available[$name]) && !$override[$name] &&
					(
						!empty($waiting[$name]) ||
						// With an empty cart: is it full, i.e. would one more exceed it?
						// With items in the cart: does the cart exceed it?
						// So the last available unit can still be ordered.
						($sold[$name] + $pending[$name] + $allotted[$name] + max($cart[$name], 1)) > $available[$name]
					)
			;
		}

		// Personal articles split by sex: half of available for men, the other
		// half for women. Articles without person and allotments count against
		// the total only (see above). Allotments (override) don't override the
		// split, the person is known when an allotment is redeemed.
		$this->splitOverbooked = [];

		$splitArticles = $controller->Articles->find()
			->select(['id', 'name', 'available'])
			->where([
				'Articles.tournament_id' => $tid,
				'Articles.personal' => true,
				'Articles.split_by_sex' => true,
				'Articles.available IS NOT' => null
			])
			->all();

		foreach ($splitArticles as $a) {
			$half = intdiv((int) $a->available, 2);

			$used = $this->_countBySex($a->id, [$stati['PAID'], $stati['INCO'], $stati['INVO'], $stati['PEND']]);
			$wait = $this->_countBySex($a->id, [$stati['WAIT']]);
			$inCart = $this->_countCartBySex($a->id);

			$info = ['full' => [], 'cart' => []];

			foreach (['M', 'F'] as $sex) {
				// This half is already full (or has a waiting list)
				$info['full'][$sex] = $wait[$sex] > 0 || $used[$sex] >= $half;

				// The cart exceeds this half: the order goes to the waiting list
				$info['cart'][$sex] = $inCart[$sex] > 0 &&
					($wait[$sex] > 0 || $used[$sex] + $inCart[$sex] > $half);

				if ($info['cart'][$sex])
					$ret[$a->name] = true;
			}

			$this->splitOverbooked[$a->name] = $info;
		}

		return $ret;
	}

	// Result of the last calculateWaiting() for articles split by sex:
	// [name => ['full' => ['M' => bool, 'F' => bool], 'cart' => ['M' => bool, 'F' => bool]]]
	// full: the half for this sex is full, ordering it will put the order on the waiting list
	// cart: the current cart exceeds the half for this sex
	private $splitOverbooked = [];

	public function getSplitOverbooked() : array {
		return $this->splitOverbooked;
	}

	// Number of (not cancelled) units of an article with a person, by sex of the person
	private function _countBySex(int $articleId, array $statusIds) : array {
		$ret = ['M' => 0, 'F' => 0];

		$rows = $this->getController()->OrderArticles->find()
			->select([
				'sex' => 'People.sex',
				'count' => 'SUM(OrderArticles.quantity)'
			])
			->innerJoinWith('Orders')
			->innerJoin(['People' => 'people'], ['People.id = OrderArticles.person_id'])
			->where([
				'OrderArticles.article_id' => $articleId,
				'OrderArticles.cancelled IS' => null,
				'Orders.order_status_id IN' => $statusIds
			])
			->group(['People.sex'])
			->disableHydration()
			->all();

		foreach ($rows as $r) {
			if (isset($ret[$r['sex']]))
				$ret[$r['sex']] = (int) $r['count'];
		}

		return $ret;
	}

	// Number of units of an article in the cart, by sex of the person
	private function _countCartBySex(int $articleId) : array {
		$ret = ['M' => 0, 'F' => 0];

		$controller = $this->getController();

		if (!$controller->components()->has('Cart'))
			return $ret;

		// Sex of new people in the cart by their uniqid
		$cartSex = [];
		foreach ($controller->Cart->getPeople() as $p) {
			if (!empty($p['uniqid']))
				$cartSex[$p['uniqid']] = $p['sex'] ?? null;
		}

		$people = TableRegistry::getTableLocator()->get('People');

		foreach ($controller->Cart->getItems() as $item) {
			if ($item['article_id'] != $articleId)
				continue;

			$sex = null;

			if (!empty($item['person_id']))
				$sex = $people->find()->select(['sex'])->where(['id' => $item['person_id']])->first()?->sex;
			else if (!empty($item['person_uid']))
				$sex = $cartSex[$item['person_uid']] ?? null;

			if (isset($ret[$sex]))
				$ret[$sex] += (int) $item['quantity'];
		}

		return $ret;
	}

	public function setVarsForOrder($id) {
		$tid = $this->getController()->getRequest()->getSession()->read('Tournaments.id');
		
		$controller = $this->getController();
		
		$controller->loadModel('Shop.Orders');
		$controller->loadModel('Shop.OrderArticles');
		$controller->loadModel('Shop.Articles');
		$controller->loadModel('Shop.Countries');
		$controller->loadModel('People');
		$controller->loadModel('Types');
		$controller->loadModel('Nations');
		$controller->loadModel('Competitions');
		
		$order = $controller->Orders->find('all', array(
			'contain' => array('OrderStatus', 'InvoiceAddresses', 'Users'),
			'conditions' => array('Orders.id' => $id)			
		))->first();
		
		$tid = $order['tournament_id'];
		
		$items = $controller->OrderArticles->find('all', array(
			'contain' => array('Articles'),
			'conditions' => array('order_id' => $id),
			'order' => array('Articles.sort_order')
		));
		
		$articles = $controller->Articles->find('all', array(
			'tournament_id' => $tid
		));
		
		$countries = $controller->Countries->find('list', array('fields' => array('id', 'name')))->toArray();
		
		$people = array();
		foreach ($items as $item) {
			if (empty($item['detail']))
				continue;
			
			$detail = unserialize($item['detail']);	
			
			if (empty($detail))
				continue;

			if (!empty($item['cancelled']))
				$detail['cancelled'] = $item['cancelled'];
			
			// 'type' may be missing
			if (!isset($detail['type']))
				$detail['type'] = $item['article']['name'];

			switch ($detail['type']) {
				case 'PLA' :
				case 'ACC' :
				case 'COA' :
					$people[] = $detail;
					break;
			}
		}
		
		// Find the youngest player here: That player determines the team they will play.
		$teamPerson = null;
		
		foreach ($people as $person) {
			if ($person['type'] != 'PLA')
				continue;
			
			if ($teamPerson == null || $teamPerson['dob'] < $person['dob'])
				$teamPerson = $person;
		}
		
		$controller->loadModel('Shop.ArticleVariants');
		$variants = $controller->ArticleVariants->find('list', array(
			'fields' => array('id', 'name')
		))->toArray();		
		
		$controller->loadModel('Competitions');

		foreach ($people as $k => $v) {
			if ($v['type'] != 'PLA')
				continue;
			
			$types = array('S', 'D', 'X', 'T');
			if (!empty($v['variant_id'])) {
				if (!empty($variants[$v['variant_id']]))
					$types = explode(',', $variants[$v['variant_id']]);
			}
			
			$people[$k]['single_id'] = in_array('S', $types) ? $controller->Competitions->findEventForPerson($v, 'S', $tid) : null;
			$people[$k]['double_id'] = in_array('D', $types) ? $controller->Competitions->findEventForPerson($v, 'D', $tid) : null;
			$people[$k]['mixed_id'] = in_array('X', $types) ? $controller->Competitions->findEventForPerson($v, 'X', $tid) : null;
			$people[$k]['team_id'] = in_array('T', $types) ? $controller->Competitions->findEventForPerson($teamPerson, 'T', $tid) : null;
		}
		
		$types = $controller->Types->find('list', array('fields' => array('id', 'name')))->toArray();
		
		$nations = $controller->Nations->find('list', array('fields' => array('id', 'name')))->toArray();
		
		$tmp = $controller->Competitions->find('all', array(
			'fields' => array('id', 'name', 'type_of'),
			'conditions' => array('tournament_id' => $tid)
		));
		
		$competitions = array();
		foreach ($tmp as $t) {
			$competitions[$t['id']] = $t;
		}
		
		$address = $order->invoice_address;
		if ($address !== null)
		  $address->email = $order->email;
				
		$controller->set('order', $order);
		$controller->set('address', $address);
		$controller->set('items', $items);
		$controller->set('articles', Hash::combine($articles->toArray(), '{n}.id', '{n}'));
		$controller->set('countries', $countries);
		$controller->set('people', $people);
		$controller->set('types', $types);
		$controller->set('nations', $nations);
		$controller->set('competitions', $competitions);
	}
	
	
	private function _createNewOrder($tid, $user, $order_status_id, $payment_method = null) {
		$tmp = $this->OrderSettings->find('all', array(
			'conditions' => array(
				'tournament_id' => $tid
			)
		))->first();

		if (empty($tmp))
			$tmp = array();
		if (empty($tmp))
			$tmp = array(
				'invoice_no_prefix' => '', 
				'invoice_no_postfix' => '', 
				'currency' => 'EUR'
			);

		// strftime formats, like in ShopsController::_storeOrder()
		$invoice_prefix = OrdersTable::formatInvoiceAffix($tmp['invoice_no_prefix']);
		$invoice_postfix = OrdersTable::formatInvoiceAffix($tmp['invoice_no_postfix']);

		$invoice_no = $this->Orders->find()
			->where([
				'tournament_id' => $tid,
				'invoice LIKE' => $invoice_prefix . '%' . $invoice_postfix
			])
			->select(['max' => 'MAX(invoice_no) + 1'])
			->first()
			->get('max')
		;
		
		if ($invoice_no === null)
			$invoice_no = 1;

		$order = $this->Orders->newEntity(array(
			'user_id' => $user['id'],
			'email' => $user['email'],
			'tournament_id' => $tid,
			'order_status_id' => $order_status_id,
			'total' => 0.,
			'language' => 'en',
			'invoice_no' => $invoice_no,
			'invoice' => $invoice_prefix . sprintf("%05d", $invoice_no) . $invoice_postfix,
			'payment_method' => $payment_method,
			'ticket' => md5(Text::uuid()),
			'order_articles' => array()
		));	

		return $order;		
	}
}
