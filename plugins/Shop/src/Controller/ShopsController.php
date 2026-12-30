<?php
namespace Shop\Controller;

use App\Model\Table\TypesTable;
use App\Model\Table\GroupsTable;
use App\Model\Table\UsersTable;

use Shop\Model\Entity\Article;
use Shop\Model\Table\OrderStatusTable;
use Shop\Model\Table\OrdersTable;
use Shop\BankImport\BankImportException;
use Shop\BankImport\BankImportFactory;
use Shop\BankImport\PaymentMatcher;
use Shop\QR\QRCode;

use Cake\Mailer\Email;
use CakePdf\Pdf\CakePdf;
use Cake\Core\Configure;
use Cake\Event\EventInterface;
use Cake\Utility\Hash;
use Cake\Utility\Text;
use Cake\I18n\FrozenDate;
use Cake\I18n\FrozenTime;
use Cake\I18n\I18n;

use Cake\ORM\Query\SelectQuery;

use GeoIp2\Database\Reader;

use Psr\Http\Message\UploadedFileInterface;

use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ODS\Options as OdsOptions;
use OpenSpout\Reader\ODS\Reader as OdsReader;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

class ShopsController extends ShopAppController {

	public function initialize() : void {
		parent::initialize();
		
		$this->loadComponent('Shop.Cart');
		$this->loadComponent('WelcomeMail');
		$this->loadComponent('RegistrationUpdate');
		$this->loadComponent('Shop.OrderUpdate');
		
		$this->loadComponent('Wizard.Wizard');
		// TODO: The following as parameter to the above call
		// Named route instead of '/register', so the url contains {ds}
		$this->Wizard->cancelUrl = ['_name' => 'register'];
		$this->Wizard->autoAdvance = false;
		$this->Wizard->steps = array(
			'people', 
			['ITEMS' => ['buy']], 
			'address', 
			'review', 
			array(
				'PEND' => array(
					'payment_selection',
					array(
						'cc' => array('creditcard'),
						'pp' => array('paypal'),
						'bt' => array('banktransfer', 'success')
					),
				),
				'WAIT' => array('waiting_list', 'success')
			)
		);		
	}
	
	public function beforeFilter(EventInterface $event) {
		// Security settings must come before parent::beforeFilter,
		$this->Auth->allow();
		
		// TODO: Remove from ShopsController
		$this->Auth->deny([
			'bank_import',
			'bank_import_download',
			'import',
			'setDelayed',
			'setPaid',
			'setPending'
		]);
		
		if (!Configure::read('debug'))
			$this->Auth->deny(['testPayment']);

		$this->Security->setConfig('unlockedActions', [
			'onAddItem',
			'onRemoveItem',
			'onChangeQuantity',
			'onPrepareCreditcard',
			'onPreparePaypal',
			'onCheckoutPaypal',
			'payment_complete',
			'payment_error',
			'payment_success',
			'testPayment',
			'wizard',
			'add_person',
			'remove_person',
			'count_participants',
			'unsubscribe',
			'pay'
		]);
				
		parent::beforeFilter($event);	
		
		if (!$this->request->getSession()->check('Tournaments.id')) {
			$this->loadModel('Tournaments');
			// Table::field returns the id of the first record
			$this->request->getSession()->write('Tournaments.id', $this->Tournaments->fieldByConditions('id'));
		}
	}
	
	public function beforeRender(EventInterface $event) {
		parent::beforeRender($event);
		
		$this->set('isTest', Configure::read('Shop.test', 0) ? 1 : 0);
	}
	
	
	// Called by the wizard if processing is cancelled
	public function _beforeCancel($expectedStep = null) {
		$this->loadModel('Shop.OrderStatus');
		$this->loadModel('Shop.Orders');

		$oldOrderId = $this->Cart->getOrderId();
		
		if (!empty($oldOrderId)) {
			$order = $this->Orders->get($oldOrderId);
			$status = $order->order_status_id;
			$payment = $order->payment_method;
			if (empty($payment) && $status == OrderStatusTable::getPendingId())
				$this->Orders->save($this->Orders->patchEntity($order, [
					'order_status_id' => OrderStatusTable::getCancelledId()
				]));
		}
		
		$this->Wizard->reset();
		$this->Cart->clear();
		
		return true;
	}
	
	
	public function unsubscribe($email = null) {
		if ($email === null)
			$email = $this->request->getQuery('email');
		
		$this->set('email', $email);
		
		if ($email !== null) {
			$this->loadModel('Users');
			$this->loadModel('People');
			
			$this->Users->updateAll(
					['newsletter' => false],
					['email' => $email]
			);
			$this->People->updateAll(
					['newsletter' => false],
					['email' => $email]
			);
			
			$this->MultipleFlash->setFlash(__('Unsubscribe successful'), 'success');
		}			
	}


	public function wizard($step = null) {
			return $this->Wizard->process($step);
	}


	public function add_person() {
		if ($this->request->getData('cancel') !== null) {
			return $this->redirect(array('action' => 'wizard'));
		} 
		
		$tid = $this->request->getSession()->read('Tournaments.id');
		
		$this->loadModel('Tournaments');
		$tournament = $this->Tournaments->get($tid, ['contain' => ['Organizers']]);
		$enter_before = $tournament->enter_before;
		
		$this->loadModel('Competitions');
		$maxYear = $this->Competitions->fieldByConditions(
			'born', 
			array('tournament_id' => $tid), 
			['order' => ['born' =>  'DESC']]
		);
		
		$this->loadModel('Nations');

		$this->set('nations', $this->Nations->find('list', array(
			'fields' => array('id', 'description'), 
			'conditions' => ['enabled' => 1],
			'order' => ['description' => 'ASC']
		))->toArray());
		
		$this->loadModel('Shop.Articles');
					
		$articleList = Hash::combine($this->Articles->find('all', array(
			'conditions' => [
				'tournament_id' => $tid,
				'name IN' => Article::PARTICIPANT_NAMES
			]
		))->toArray(), '{n}.name', '{n}');
				
		$types = array();
		if (isset($articleList['PLA']))
			$types['PLA'] = __d('user', 'Player');
		if (isset($articleList['ACC']))
			$types['ACC'] = __d('user', 'Accompanying Person');
		if (isset($articleList['COA']))
			$types['COA'] = __d('user', 'Coach');
		

		// Calculate what is overbooked
		$waiting = $this->_calculateWaiting();
		
		// We need also the count
		$this->loadModel('Shop.OrderArticles');
		
		$waitingCount = Hash::combine($this->OrderArticles->find('all', array(
			'contain' => array('Orders', 'Articles'),
			'fields' => array('count' => 'SUM(OrderArticles.quantity)', 'Articles.name'),
			'group' => array('Articles.name'),
			'conditions' => array(
				'OrderArticles.cancelled IS NULL',
				'Articles.tournament_id' => $tid,
				'Orders.order_status_id' => OrderStatusTable::getWaitingListId()
			)
		))->toArray(), '{n}.article.name', '{n}.count');
		
		// Make sure we have an entry for PLA and ACC
		$waitingCount += ['PLA' => 0, 'ACC' => 0, 'COA' => 0];
		
		if (!UsersTable::hasRootPrivileges($this->_user)) {
			if ($articleList['PLA'] ?? null) {
				$available_from = $articleList['PLA']->available_from ?: null;
				$available_until = $articleList['PLA']->available_until ?: null;
				
				if ($enter_before && $enter_before < date('Y-m-d')) {
					unset($types['PLA']);
					$waiting['PLA'] = 0;

					$this->MultipleFlash->setFlash(
						__d('user', 'You cannot register players after registration closed for players on {0}', $enter_before->format('jS F Y')), 'info'
					);
				} else if ($available_from && $available_from > date('Y-m-d')) {
					unset($types['PLA']);
					$waiting['PLA'] = 0;

					if ($available_from > date('Y-m-d', strtotime('+4 weeks')))
						$this->MultipleFlash->setFlash(
							__d('user', 
								"You cannot register players at the moment. Registration will open soon. Please visit <a href=\"{0}\" target=\"_blank\">{0}</a> for more information.", $tournament->organizer->url), 'info'
						);
					else 
						$this->MultipleFlash->setFlash(
							__d('user', 'You cannot register players before registration opens for players on {0}', $available_from->format('jS F Y')), 'info'
						);
				} else if ($available_until && $available_until < date('Y-m-d')) {
					unset($types['PLA']);
					$waiting['PLA'] = 0;

					$this->MultipleFlash->setFlash(
						__d('user', 'You cannot register players after registration closed for players on {0}', $available_until->format('jS F Y')), 'info'
					);
				}
			}
			
			if ($articleList['ACC'] ?? null) {
				$available_from = $articleList['ACC']->available_from ?: null;
				$available_until = $articleList['ACC']->available_until ?: null;
				
				if ($enter_before && $enter_before < date('Y-m-d')) {
					unset($types['ACC']);
					$waiting['ACC'] = 0;

					$this->MultipleFlash->setFlash(
						__d('user', 'You cannot register accompanying people after registration closed for accompanying people on {0}', $enter_before->format('jS F Y')), 'info'
					);
				} else if ($available_from && $available_from > date('Y-m-d')) {
					unset($types['ACC']);
					$waiting['ACC'] = 0;

					if ($available_from > date('Y-m-d', strtotime('+4 weeks')))
						$this->MultipleFlash->setFlash(
							__d('user', 
								"You cannot register accompanying people at the moment. Registration will open soon. Please visit <a href=\"{0}\" target=\"_blank\">{0}</a> for more information.", $tournament->organizer->url), 'info'
						);
					else 
						$this->MultipleFlash->setFlash(
							__d('user', 'You cannot register accompanying people before registration opens for accompanying people on {0}', $available_from->format('jS F Y')), 'info'
						);
				} else if ($available_until && $available_until < date('Y-m-d')) {
					unset($types['ACC']);
					$waiting['ACC'] = 0;

					$this->MultipleFlash->setFlash(
						__d('user', 'You cannot register accompanying people after registration closed for accompanying people on {0}', $available_until->format('jS F Y')), 'info'
					);
				}
			}
			
			if ($articleList['COA'] ?? null) {
				$available_from = $articleList['COA']->available_from ?: null;
				$available_until = $articleList['COA']->available_until ?: null;
				
				if ($enter_before && $enter_before < date('Y-m-d')) {
					unset($types['COA']);
					$waiting['COA'] = 0;

					$this->MultipleFlash->setFlash(
						__d('user', 'You cannot register coaches after registration closed for coaches on {0}', $enter_before->format('jS F Y')), 'info'
					);
				} else if ($available_from && $available_from > date('Y-m-d')) {
					unset($types['COA']);
					$waiting['COA'] = 0;

					if ($available_from > date('Y-m-d', strtotime('+4 weeks')))
						$this->MultipleFlash->setFlash(
							__d('user', 
								"You cannot register coaches at the moment. Registration will open soon. Please visit <a href=\"{0}\" target=\"_blank\">{0}</a> for more information.", $tournament->organizer->url), 'info'
						);
					else 
						$this->MultipleFlash->setFlash(
							__d('user', 'You cannot register coaches before registration opens for coaches on {0}', $available_from->format('jS F Y')), 'info'
						);
				} else if ($available_until && $available_until < date('Y-m-d')) {
					unset($types['COA']);
					$waiting['COA'] = 0;

					$this->MultipleFlash->setFlash(
						__d('user', 'You cannot register coaches after registration closed for coaches on {0}', $available_until->format('jS F Y')), 'info'
					);
				}
			}
		}		
		
		// If players are no longer available $waiting['PLA'] will be empty		
		if (isset($types['PLA']) && $waiting['PLA'] && !empty($articleList['PLA']['waitinglist_limit_enabled'])) {
			$playerArticle = $articleList['PLA'];
			if ($playerArticle['waitinglist_limit_enabled'] && $waitingCount['PLA'] >= $playerArticle['waitinglist_limit_max']) {
				$this->MultipleFlash->setFlash(
					__d('user', 'The registration for players has been closed'), 'warning'
				);
				
				unset($types['PLA']);
			}
		} 
		
		if (isset($types['PLA']) && $waiting['PLA']) {
			$this->MultipleFlash->setFlash(
				__d('user', 'Players are already sold out and adding more will put your registration on the waiting list'), 'warning'
			);
		}
		
		// Dto. for ACC, but we don't evaluate a limit here
		if (isset($types['ACC']) && $waiting['ACC'] && !empty($articleList['ACC']['waitinglist_limit_enabled'])) {
			$accArticle = $articleList['ACC'];
			if ($accArticle['waitinglist_limit_enabled'] && $waitingCount['ACC'] >= $accArticle['waitinglist_limit_max']) {
				$this->MultipleFlash->setFlash(
					__d('user', 'The registration for accompanying persons has been closed'), 'warning'
				);
				
				unset($types['ACC']);
			}
		} 
		
		if (isset($types['ACC']) && !empty($waiting['ACC'])) {
			$this->MultipleFlash->setFlash(
				__d('user', 'Accompanying persons are already sold out and adding more will put your registration on the waiting list'), 'warning'
			);
		}
		
		// Dto. for COA, but we don't evaluate a limit here
		if (isset($types['COA']) && $waiting['COA'] && !empty($articleList['COA']['waitinglist_limit_enabled'])) {
			$coaArticle = $articleList['COA'];
			if ($coaArticle['waitinglist_limit_enabled'] && $waitingCount['COA'] >= $coaArticle['waitinglist_limit_max']) {
				$this->MultipleFlash->setFlash(
					__d('user', 'The registration for accompanying persons has been closed'), 'warning'
				);
				
				unset($types['COA']);
			}
		} 
		
		if (isset($types['COA']) && !empty($waiting['COA'])) {
			$this->MultipleFlash->setFlash(
				__d('user', 'Coaches are already sold out and adding more will put your registration on the waiting list'), 'warning'
			);
		}
		
		$this->set('types', $types);
		
		$this->set('waiting', $waiting);

		if ($maxYear > 0)
			$this->set('maxYear', $maxYear);

		// Set variants
		$variants = array();
		$this->loadModel('Shop.ArticleVariants');
		$variants['PLA'] = $this->ArticleVariants->find('list', array(
			'keyField' => 'id', 
			'valueField' =>	'description',
			'groupField' =>	'variant_type',
			'contain' => array('Articles'),
			'conditions' => array(
				'ArticleVariants.visible' => true,
				'Articles.name' => 'PLA',
				'Articles.tournament_id' => $tid
			),
			'order' => array('ArticleVariants.sort_order' => 'ASC'),
			'fields' => array(
				'ArticleVariants.id',
				'ArticleVariants.description',
				'ArticleVariants.variant_type'
			)
		))->toArray();

		$variants['ACC'] = $this->ArticleVariants->find('list', array(
			'keyField' => 'id', 
			'valueField' =>	'description',
			'groupField' =>	'variant_type',
			'contain' => array('Articles'),
			'conditions' => array(
				'ArticleVariants.visible' => true,
				'Articles.name' => 'ACC',
				'Articles.tournament_id' => $tid
			),
			'order' => array('ArticleVariants.sort_order' => 'ASC'),
			'fields' => array(
				'ArticleVariants.id',
				'ArticleVariants.description',
				'ArticleVariants.variant_type'
			)
		))->toArray();

		$variants['COA'] = $this->ArticleVariants->find('list', array(
			'keyField' => 'id', 
			'valueField' =>	'description',
			'groupField' =>	'variant_type',
			'contain' => array('Articles'),
			'conditions' => array(
				'ArticleVariants.visible' => true,
				'Articles.name' => 'COA',
				'Articles.tournament_id' => $tid
			),
			'order' => array('ArticleVariants.sort_order' => 'ASC'),
			'fields' => array(
				'ArticleVariants.id',
				'ArticleVariants.description',
				'ArticleVariants.variant_type'
			)
		))->toArray();

		$this->set('variants', $variants);
		
		$cc = '';
		
		// $this->set('countryCode', geoip_country_code_by_name($_SERVER['REMOTE_ADDR']));
		if (file_exists('/usr/local/share/GeoIP/GeoLite2-Country.mmdb'))
			$reader = new Reader('/usr/local/share/GeoIP/GeoLite2-Country.mmdb');
		else if (file_exists('/usr/share/GeoIP/GeoLite2-Country.mmdb'))
			$reader = new Reader('/usr/share/GeoIP/GeoLite2-Country.mmdb');
		else
			$reader = null;
		if ($reader)
		{
			try {
				$cc = $reader->country($_SERVER['REMOTE_ADDR'])->country->isoCode;
				$reader->close();
			} catch (\Exception $ex) {

			}
		}
		
		$this->set('countryCode', $cc);

		$this->loadModel('Shop.Countries');
		$this->set('countryCodes', $this->Countries->find('list', array(
			'fields' => array('id', 'iso_code_2'),
			'order' => array('iso_code_2' => 'ASC')
		))->toArray());
		
		if ($this->request->is(['put', 'post'])) {
			$person = $this->request->getData();
		
			// We don't need Submit, _Token
			unset($person['Submit']);
			unset($person['_Token']);

			if ( empty($person['first_name']) || empty($person['last_name']) ||
				 empty($person['sex']) || empty($person['nation_id']) ) {
				$this->MultipleFlash->setFlash(__d('user', 'You must fill out all required fields'), 'error');
				return;
			}
			
			if (is_array($person['dob'])) {
				$person['dob'] = 
						$person['dob']['year'] . '-' . $person['dob']['month'] . '-' . $person['dob']['day'];
			}
				
			if ($person['type'] == 'PLA') {
				if (empty($person['dob']) || $person['dob'] === '---') {
					$this->MultipleFlash->setFlash(__d('user', 'You must enter the date of birth for players'), 'error');
					return;
				}
				
				if (strtotime($person['dob']) === false) {
					$this->MultipleFlash->setFlash(__d('user', 'The date of birth is not valid'), 'error');
					return;					
				}
				
				if ($maxYear > 0 && date('Y', strtotime($person['dob'])) > $maxYear) {
					$this->MultipleFlash->setFlash(sprintf(__d('user', 'You must be born in %d or earlier'), $maxYear), 'error');
					// return $this->redirect(array('action' => 'wizard'));
					return;
				}
				
				if (date('Y') - date('Y', strtotime($person['dob'])) > 140) {
					$this->MultipleFlash->setFlash(__d('user', 'Wrong birthday given'), 'error');
					// return $this->redirect(array('action' => 'wizard'));
					return;
				}
				
				// Check para settings
				if (($person['is_para'] ?? 0) == 0) {
					$person['ptt_class'] = 0;
					$person['wchc'] = 0;
					$person['ptt_nonpara'] = 0;
				}
				
				if ($person['ptt_class'] > 10) {
					$person['ptt_class'] = 10;
					$person['wchc'] = 0;
				} else if ($person['ptt_class'] > 5) {
					$person['wchc'] = 0;
				} else if ($person['ptt_class'] > 0) {
					if ($person['wchc'] == 0) {
						// $this->MultipleFlash->setFlash(__('You must select the wheel chair requirement'));
						// return;
					}
				} else {
					$person['ptt_class'] = 0;
					$person['wchc'] = 0;
					$person['ptt_nonpara'] = 0;
				}
			} else {
				// Not player, reset some fields
				unset($person['dob']);
				unset($person['ptt_class']);
				unset($person['wchc']);
				unset($person['ptt_nonpara']);
			}
			
			$person['phone'] = str_replace(" ()./", "", $person['phone']);
			
			if ( (!empty($person['email']) || !empty($person['phone'])) && !$person['privacy'] ) {
				$this->MultipleFlash->setFlash(__d('user', 'You must agree to the privacy policy when entering an email address or a phone number'), 'error');
				// return $this->redirect(array('action' => 'wizard'));
				return;
			}
			
			if ($person['type'] != 'PLA') {
				$person['dob'] = null;
			}
			
			$naName = $this->Nations->fieldByConditions('name', ['id' => $person['nation_id']]);
			
			// Add discount for para players, if no other is set
			if (($person['ptt_class'] ?? 0) > 0 && empty($person['variant_id'])) {
				// Nation-specific para variant
				$person['variant_id'] = 
						$this->ArticleVariants->fieldByConditions('id', [
								'article_id' => $articleList[$person['type']]['id'],
								'variant_type' => 'Para',
								'name' => 'PARA-' . $naName
							])
				;
				
				// General para variant
				if ($person['variant_id'] === null)
					$person['variant_id'] = 
							$this->ArticleVariants->fieldByConditions('id', [
									'article_id' => $articleList[$person['type']]['id'],
									'variant_type' => 'Para',
									'name' => 'PARA'
								])
					;
			}
			
			// Add discount for nationality, if no other is set
			if (empty($person['variant_id'])) {
				$person['variant_id'] = 
						$this->ArticleVariants->fieldByConditions('id', [
								// XXX How can a PLA, ACC, or COA type selectable
								// but not in article list?
								'article_id' => $articleList[$person['type']]['id'] ?? 0, 
								'variant_type' => 'Nationality',
								'name' => $naName
							])
				;
			}
			
			if (!empty($person['phone'])) {
				if (!preg_match('/\+[0-9]+$/ui', $person['phone'])) {
					$this->MultipleFlash->setFlash(__d('user', 'The phone number is invalid'), 'error');
					// return $this->redirect(array('action' => 'wizard'));				
					return;
				}
			}
			
			if (!empty($person['email'])) {
				if (!filter_var($person['email'], FILTER_VALIDATE_EMAIL)) {
					$this->MultipleFlash->setFlash(__d('user', 'The email address has an invalid format'), 'error');					
					// return $this->redirect(array('action' => 'wizard'));				
					return;
				}
			}
			
			// Give person a nique id so we can refer to it later
			$person['uniqid'] = uniqid();
				
			$this->Cart->addPerson($person);

			return $this->redirect(array('action' => 'wizard', 'people'));	
		}
		
		$this->loadModel('Competitions');
		$havePara = $this->Competitions->find()
				->where([
					'tournament_id' => $tid,
					'ptt_class > 0'
				]) 
				->count()
			> 0;
		
		$this->set('havePara', $havePara);
	}


	public function remove_person($idx = null) {
		if ($idx !== null) {
			$this->Cart->removePerson($idx);
		}

		return $this->redirect(array('action' => 'wizard', 'people'));
	}


	public function _preparePeople() {
		$this->loadModel('Tournaments');
		$this->loadModel('Competitions');
		$this->loadModel('Nations');
		$this->loadModel('Types');
		$this->loadModel('Users');
		$this->loadModel('Shop.Articles');
		
		if (!$this->request->getSession()->read('Tournaments.id')) {
			$this->MultipleFlash->setFlash(
				__('No tournaments defined yet'), 'error'
			);
			
			return $this->redirect('/');
		}
				
		$tid = $this->request->getSession()->read('Tournaments.id');

		$tournament = $this->Tournaments->get($tid, ['contain' => ['Organizers']]);		
		$enter_before = $tournament->enter_before;	
			
		$articleList = Hash::combine($this->Articles->find('all', array(
			'conditions' => [
				'tournament_id' => $tid,
				'name IN' => Article::PARTICIPANT_NAMES
			]
		))->toArray(), '{n}.name', '{n}');
				
		$available_from = $this->Articles->fieldByConditions('available_from', [
			'tournament_id' => $tid,
			'name' => 'PLA'
		]);
		
		$available_until = $this->Articles->fieldByConditions('available_until', [
			'tournament_id' => $tid,
			'name' => 'PLA'
		]);
		
		if (!UsersTable::hasRootPrivileges($this->_user)) {
			$open_from = $this->_shopSettings['open_from'];
			$open_until = $this->_shopSettings['open_until'];
			if ( !empty($open_from) && $open_from > date('Y-m-d') ) {
				if ($open_from > date('Y-m-d', strtotime('+4 weeks')))
					$this->MultipleFlash->setFlash(
						__d('user', 
							"You cannot register people at the moment. Registration will open soon. Please visit <a href=\"{0}\" target=\"_blank\">{0}</a> for more information.", $tournament->organizer->url), 'info'
					);
				else 
					$this->MultipleFlash->setFlash(
						__d('user', 'You cannot register people before registration opens on {0}', $open_from->format('jS F Y')), 'info'
					);
				
				return $this->redirect('/');				
			} else if ( !empty($open_until) && $open_until < date('Y-m-d') ) {
				$this->MultipleFlash->setFlash(
					__d('user', 'You cannot register people after registration closed on {0}', $open_until->format('jS F Y')), 'info'
				);
				
				return $this->redirect('/');				
			} 
			
			if ($articleList['PLA'] ?? null) {
				$available_from = $articleList['PLA']->available_from ?: null;
				$available_until = $articleList['PLA']->available_until ?: null;

				if ($enter_before && $enter_before < date('Y-m-d')) {
					$this->MultipleFlash->setFlash(
					__d('user', 'You cannot register players after registration closed for players on {0}', 
							$enter_before->format('jS F Y')), 'info'
					);
				} else if ($available_from && $available_from > date('Y-m-d')) {
					if ($available_from > date('Y-m-d', strtotime('+4 weeks')))
						$this->MultipleFlash->setFlash(
							__d('user', 
								"You cannot register players at the moment. " .
								"Registration will open soon. " .
								"Please visit <a href=\"{0}\" target=\"_blank\">{0}</a> " .
								"for more information.", $tournament->organizer->url), 'info'
						);
					else 
						$this->MultipleFlash->setFlash(
							__d('user', 'You cannot register players before registration opens for players on {0}',
								$available_from->format('jS F Y')), 'info'
						);
				} else if ($available_until && $available_until < date('Y-m-d')) {
					$this->MultipleFlash->setFlash(
					__d('user', 'You cannot register players after registration closed for players on {0}', 
							$available_until->format('jS F Y')), 'info'
					);
				}
			}
			
			if ($articleList['ACC'] ?? null) {
				$available_from = $articleList['ACC']->available_from ?: null;
				$available_until = $articleList['ACC']->available_until ?: null;

				if ($enter_before && $enter_before < date('Y-m-d')) {
					$this->MultipleFlash->setFlash(
					__d('user', 'You cannot register accompanying people after registration closed for accompanying people on {0}', 
							$enter_before->format('jS F Y')), 'info'
					);
				} else if ($available_from && $available_from > date('Y-m-d')) {
					if ($available_from > date('Y-m-d', strtotime('+4 weeks')))
						$this->MultipleFlash->setFlash(
							__d('user', 
								"You cannot register accompanying people at the moment. " .
								"Registration will open soon. " .
								"Please visit <a href=\"{0}\" target=\"_blank\">{0}</a> " .
								"for more information.", $tournament->organizer->url), 'info'
						);
					else 
						$this->MultipleFlash->setFlash(
							__d('user', 'You cannot register accompanying people before registration opens for accompanying people on {0}',
								$available_from->format('jS F Y')), 'info'
						);
				} else if ($available_until && $available_until < date('Y-m-d')) {
					$this->MultipleFlash->setFlash(
					__d('user', 'You cannot register accompanying people after registration closed for accompanying people on {0}', 
							$available_until->format('jS F Y')), 'info'
					);
				}
			}
			
			if ($articleList['COA'] ?? null) {
				$available_from = $articleList['COA']->available_from ?: null;
				$available_until = $articleList['COA']->available_until ?: null;

				if ($enter_before && $enter_before < date('Y-m-d')) {
					$this->MultipleFlash->setFlash(
					__d('user', 'You cannot register coaches after registration closed for coaches on {0}', 
							$enter_before->format('jS F Y')), 'info'
					);
				} else if ($available_from && $available_from > date('Y-m-d')) {
					if ($available_from > date('Y-m-d', strtotime('+4 weeks')))
						$this->MultipleFlash->setFlash(
							__d('user', 
								"You cannot register coaches at the moment. " .
								"Registration will open soon. " .
								"Please visit <a href=\"{0}\" target=\"_blank\">{0}</a> " .
								"for more information.", $tournament->organizer->url), 'info'
						);
					else 
						$this->MultipleFlash->setFlash(
							__d('user', 'You cannot register coaches before registration opens for coaches on {0}',
								$available_from->format('jS F Y')), 'info'
						);
				} else if ($available_until && $available_until < date('Y-m-d')) {
					$this->MultipleFlash->setFlash(
					__d('user', 'You cannot register coaches after registration closed for coaches on {0}', 
							$available_until->format('jS F Y')), 'info'
					);
				}
			}
		}

		$tmp = $this->Competitions->find('all', array(
			'fields' => array('id', 'name', 'type_of'),
			'conditions' => array('tournament_id' => $tid)
		));
		
		$competitions = array();
		foreach ($tmp as $t) {
			$competitions[$t['id']] = $t;
		}
		
		$this->set('competitions', $competitions);
		
		$people = $this->Cart->getPeople();
		
		// Find the youngest player here: That player determines the team they will play.
		$teamPerson = null;
		
		foreach ($people as $person) {
			if ($person['type'] != 'PLA')
				continue;
			
			if ($teamPerson == null || $teamPerson['dob'] < $person['dob'])
				$teamPerson = $person;
		}
		
		$this->loadModel('Shop.ArticleVariants');
		$variants = $this->ArticleVariants->find('list', array(
			'fields' => array('id', 'name')
		))->toArray();		

		foreach ($people as $k => $v) {
			if ($v['type'] != 'PLA')
				continue;
			
			$types = array('S', 'D', 'X', 'T');
			if (!empty($v['variant_id'])) {
				if (!empty($variants[$v['variant_id']]))
					$types = explode(',', $variants[$v['variant_id']]);
			}
			
			$people[$k]['single_id'] = in_array('S', $types) ? $this->_selectEvent($v, $tid, 'S') : null;
			$people[$k]['double_id'] = in_array('D', $types) ? $this->_selectEvent($v, $tid, 'D') : null;
			$people[$k]['mixed_id'] = in_array('X', $types) ? $this->_selectEvent($v, $tid, 'X') : null;
			$people[$k]['team_id'] = in_array('T', $types) ? $this->_selectEvent($teamPerson, $tid, 'T') : null;
		}
		
		$this->set('people', $people);
		$this->set('nations', $this->Nations->find('list', array(
			'fields' => array('id', 'description')
		))->toArray());
	}


	public function _processPeople() {
		$this->loadModel('Shop.Articles');
		$items = 
				$this->Articles->find()
					->where(['visible' => true])
		;
		
		// If no items are available (and never were), skip buy
		if ($items->count() === 0) {
			if (count($this->Cart->getPeople() ?? []	) == 0) {
				$this->MultipleFlash->setFlash(__d('user', 'You have to register people'), 'error');
				return false;
			}
			$this->Wizard->branch('ITEMS', true);
		}
				
		return true;
	}
	
	public function _prepareBuy() {
		$tid = $this->request->getSession()->read('Tournaments.id');

		$this->loadModel('Shop.OrderStatus');
		
		// Hide all variants which are sold-out
		// unfortunately 'having' does not work (as expected), so:
		// first, create a query with variant_id, available, sold (sum), and debug info
		// then, loop over the result and add all variant_ids sold-out to an array
		// later we use this arraay to exclude sold-out variants from the option list
		$this->loadModel('Shop.OrderArticles');
		$sold = $this->OrderArticles->find()
				->select([
					'article_variant_id', 'sold' => 'SUM(quantity)', 
					'ArticleVariants.name', 'ArticleVariants.available'
				])
				->contain([
					'Orders' => fn(SelectQuery $q) => $q->where(['tournament_id' => $tid]),
					'Articles',
					'ArticleVariants' => fn(SelectQuery $q) => $q->where([
						'ArticleVariants.available IS NOT NULL',
					])
				])
				->where([
					// 'Orders.order_status_id' => OrderStatusTable::getPaidId(),
					'Orders.order_status_id IN' => [
						OrderStatusTable::getPaidId(),
						OrderStatusTable::getIncompleteId(),
						OrderStatusTable::getInvoiceId()
					],
					'cancelled IS NULL',
					'article_variant_id IS NOT NULL'
				])
				->group(['article_variant_id'])
				->having(['sold >=' => 'ArticleVariants.available'])
		;

		// having should exclude all sold-out variants, but it does not ...
		$soldout = [0];
		foreach($sold as $s) {
			if ($s->sold >= $s->article_variant->available)
				$soldout[] = $s->article_variant_id;
		}
		
		$this->loadModel('Shop.Articles');
		$articles = $this->Articles->find()
			->contain('ArticleVariants', function(SelectQuery $q) use ($soldout) {
					return $q
						->where([
							'ArticleVariants.visible' => true,
							'OR' => array(
								'ArticleVariants.available_from IS NULL',
								'ArticleVariants.available_from <=' => date('Y-m-d')
							),
							'OR' => array(
								'ArticleVariants.available_until IS NULL',
								'ArticleVariants.available_until >=' => date('Y-m-d')
							),
							'ArticleVariants.id NOT IN' => $soldout
						])
						->order(['ArticleVariants.sort_order' => 'ASC'])
					;}
				)
			->where([
				'tournament_id' => $this->request->getSession()->read('Tournaments.id'),
				'visible' => true,
				'OR' => array(
					'available_from IS NULL',
					'available_from <=' => date('Y-m-d')
				),
				'OR' => array(
					'available_until IS NULL',
					'available_until >=' => date('Y-m-d')
				)
			])
			->order(['sort_order' => 'ASC'])
		;
		
		// Count sold items
		$this->loadModel('Shop.OrderArticles');
		$tmp = $this->OrderArticles->find('all', array(
			'fields' => array('Articles.id', 'sold' => 'SUM(OrderArticles.quantity)'),
			'contain' => array(
				'Articles', 'Orders'
			),
			'group' => array('Articles.id'),
			'conditions' => array(
				'Articles.tournament_id' => $tid,
				'Articles.available IS NOT NULL',
				'OrderArticles.cancelled IS NULL',
				'Orders.order_status_id IN' => [
					OrderStatusTable::getPaidId(),
					OrderStatusTable::getIncompleteId(),
					OrderStatusTable::getInvoiceId()
				]
			)
		));
			
		$sold = Hash::combine($tmp->toArray(), '{n}.Articles.id', '{n}.sold');

		$this->set('articles', Hash::combine($articles->toArray(), '{n}.id', '{n}'));
		
		$this->set('sold', $sold);

		// Personal articles split by sex: warn if the half for men / women is full
		$this->_calculateWaiting();
		$this->_flashSplitOverbooked('full');

		$items = $this->Cart->getItems();

		$this->set('items', $items);	
		
		$people = $this->Cart->getPeople();
		
		$this->set('people', $people);
		
		// People already in the database, for personal articles
		$this->set('dbPeople', $this->_getUserPeople());
	}


	// People in the database the logged in user may select for personal
	// articles: created by the user and registered (not cancelled) for this 
	// tournament. 
	// Returns [id => ['display_name' => ..., 'type' => Types.name]]
	private function _getUserPeople() : array {
		if (empty($this->_user))
			return [];
		
		$tid = $this->request->getSession()->read('Tournaments.id');
		
		$this->loadModel('People');
		
		$rows = $this->People->find()
			->select([
				'id' => 'People.id', 
				'display_name' => 'People.display_name', 
				'type' => 'Types.name'
			])
			->innerJoinWith('Registrations', fn($q) => $q->where([
				'Registrations.tournament_id' => $tid,
				'Registrations.cancelled IS' => null
			]))
			->innerJoinWith('Registrations.Types')
			->where(['People.user_id' => $this->_user['id']])
			->order(['People.display_name' => 'ASC'])
			->disableHydration()
			->all();
		
		// Keyed by id, so multiple registrations don't matter
		$people = [];
		foreach ($rows as $r) {
			$people[(int) $r['id']] = [
				'display_name' => $r['display_name'],
				'type' => $r['type']
			];
		}
		
		return $people;
	}


	public function _processBuy() {		
		$this->loadModel('Shop.Articles');
		$items = 
				$this->Articles->find()
					->where(['visible' => true])
		;
		
		$people = $this->Cart->getPeople();
		$items = $this->Cart->getItems();
		
		if (count($people) === 0 && count($items) === 0) {
				$this->MultipleFlash->setFlash(__d('user', 'You have to register people or buy something'), 'error');
			return false;
		}
		
		return true;
	}


	// Called b	y "buy.ctp" when an Item is added
	public function onAddItem($key = null, $variant = null) {
		$data = $this->request->getData();
		
		if ($key === null && isset($data['key']))
			$key = $data['key'];
		
		// null may be transfered as 'none'
		if ($key === 'none')
			$key = null;
		
		// key is a required field
		if ($key === null)
			return;
		
		// Get variant id from data if not explicitly given
		if ($variant === null && isset($data['variant']))
			$variant = $data['variant'];

		if ($variant === 'none' || strlen($variant) === 0)
			$variant = null;
		
		if ($variant === null) {
			$this->loadModel('Shop.Articles');
			$newArticle = $this->Articles->find('all', array(
				// Price is calculated from the contained prices
				'contain' => array(
					'ArticlePrices'
				),
				'conditions' => array(
					'Articles.id' => $key
				)
			))->first();
		} else {
			$this->loadModel('Shop.Articles');
			$newArticle = $this->Articles->find('all', array(
				'contain' => array(
					// Price is calculated from the contained prices
					'ArticlePrices',
					'ArticleVariants' => array(
						'conditions' => array(
							'ArticleVariants.id' => $variant
						)
					)
				),
				'conditions' => array(
					'Articles.id' => $key
				)
			))->first();
		}

		// Personal articles: the (new) person in the cart, identified by its uniqid
		$personUid = $data['person_uid'] ?? null;
		if ($personUid === '' || $personUid === 'none')
			$personUid = null;

		// Personal articles: a person in the database. 
		// Only people the logged in user may select.
		$personId = $data['person_id'] ?? null;
		if ($personId === '' || $personId === 'none')
			$personId = null;
		
		// Type of the selected person, null if not found
		$personType = null;
		
		if ($personId !== null) {
			$personId = (int) $personId;
			$personType = $this->_getUserPeople()[$personId]['type'] ?? null;
			
			if ($personType === null)
				$personId = null;
		} else if ($personUid !== null) {
			foreach ($this->Cart->getPeople() as $p) {
				if (($p['uniqid'] ?? null) === $personUid)
					$personType = $p['type'] ?? null;
			}
		}
		
		// Personal articles: only for allowed person types (type_names)
		if (!$newArticle->personal || $newArticle->allowsType($personType))
			$this->Cart->addArticle($newArticle->toArray(), $personUid, $personId);

		$items = $this->Cart->getItems();

		$this->autoRender = false;
		$this->set('json_object', $items);
		$this->render('json');
	}


	public function onChangeQuantity($key = null, $quantity = null) {
		$data = $this->request->getData();
		
		if ($key === null)
			$key = $data['key'];
		if ($quantity === null)
			$quantity = $data['quantity'];

		if (intval($quantity) <= 0)
			$this->Cart->removeArticle($key);
		else 
			$this->Cart->setQuantity($key, $quantity);

		$items = $this->Cart->getItems();

		$this->autoRender = false;

		$this->set('json_object', $items);
		$this->render('json');
	}


	public function onRemoveItem($key = null) {
		$data = $this->request->getData();
		
		if ($key === null)
			$key = $data['key'];

		// null may be transfered as 'none';
		if ($key === 'none')
			$key = null;
		
		if ($key != null)
			$this->Cart->removeArticle($key);

		$items = $this->Cart->getItems();

		$this->autoRender = false;

		$this->set('json_object', $items);
		$this->render('json');
	}


	public function _prepareAddress() {
		$this->loadModel('Shop.Countries');

		$address = $this->Cart->getAddress();

		// Logged in user: take the billing address of the last order
		if (empty($address) && !empty($this->_user))
			$address = $this->_getUserAddress();

		// Prefill the form, which takes its values from the request data
		if (!empty($address) && empty($this->request->getData()))
			$this->request = $this->request->withParsedBody($address);

		$this->set('countries', $this->Countries->find('list', array(
			'fields' => array('id', 'name'),
			'order' => ['name' => 'ASC']
		))->toArray());
		
		$cc = '';
		
		// $this->set('countryCode', geoip_country_code_by_name($_SERVER['REMOTE_ADDR']));
		if (file_exists('/usr/local/share/GeoIP/GeoLite2-Country.mmdb'))
			$reader = new Reader('/usr/local/share/GeoIP/GeoLite2-Country.mmdb');
		else if (file_exists('/usr/share/GeoIP/GeoLite2-Country.mmdb'))
			$reader = new Reader('/usr/share/GeoIP/GeoLite2-Country.mmdb');
		else
			$reader = null;
		if ($reader)
		{
			try {
				$cc = $reader->country($_SERVER['REMOTE_ADDR'])->country->isoCode;
				$reader->close();
			} catch (\Exception $ex) {

			}
		}
		
		$this->set('address', $address);		
		$this->set('countryCode', $cc);
		$this->set('countryCodes', $this->Countries->find('list', array(
			'fields' => array('id', 'iso_code_2'),
			'order' => array('iso_code_2' => 'ASC')
		))->toArray());		
	}


	// Billing address of the last order of any user with the email address
	// of the logged in user (email is not unique), and that email address
	private function _getUserAddress() : array {
		$this->loadModel('Shop.Orders');
		
		$email = $this->_user['email'] ?: $this->_user['username'];
		
		// Inner joins: only orders of a user with that email which have
		// a billing address
		$order = $this->Orders->find()
			->innerJoinWith('Users', fn($q) => $q->where(['Users.email' => $email]))
			->contain(['InvoiceAddresses' => ['joinType' => 'INNER']])
			->order(['Orders.id' => 'DESC'])
			->first();
		
		$address = [];
		
		if (!empty($order->invoice_address)) {
			// All fields except those belonging to the old record
			$address = array_diff_key(
				$order->invoice_address->toArray(), 
				array_flip(['id', 'order_id', 'created', 'modified'])
			);
		}
		
		$address['email'] = $email;
		
		return $address;
	}


	public function _processAddress() {
		$data = $this->request->getData();
		
		if (empty($data['first_name'])) {
			$this->MultipleFlash->setFlash(__d('user', 'Given name cannot be empty'), 'error');
			return false;
		}
		
		if (empty($data['last_name'])) {
			$this->MultipleFlash->setFlash(__d('user', 'Family name cannot be empty'), 'error');
			return false;
		}
		
		if (empty($data['street'])) {
			$this->MultipleFlash->setFlash(__d('user', 'Street name cannot be empty'), 'error');
			return false;
		}
		
		if (empty($data['zip_code'])) {
			$this->MultipleFlash->setFlash(__d('user', 'Zip code cannot be empty'), 'error');
			return false;
		}
		
		if (empty($data['city'])) {
			$this->MultipleFlash->setFlash(__d('user', 'City cannot be empty'), 'error');
			return false;
		}
		
		if (empty($data['country_id'])) {
			$this->MultipleFlash->setFlash(__d('user', 'Country cannot be empty'), 'error');
			return false;
		}
		
		if (empty($data['email'])) {
			$this->MultipleFlash->setFlash(__d('user', 'Email address cannot be empty'), 'error');
			return false;
		}

		$address = $data;
		
		// We don't need Submit, _Token
		unset($address['Submit']);
		unset($address['_Token']);
		
		$this->Cart->setAddress($address);
		return true;
	}


	public function _prepareReview() {
		$tid = $this->request->getSession()->read('Tournaments.id');
		
		$this->set('people', $this->Cart->getPeople());
		$this->set('items', $this->Cart->getItems());
		$this->set('address', $this->Cart->getAddress());

		$this->loadModel('Shop.Countries');
		$this->set('countries', $this->Countries->find('list', array('fields' => array('id', 'name')))->toArray());
		
		$this->loadModel('Types');
		$this->set('types', $this->Types->find('list', array('fields' => array('name', 'description')))->toArray());
		
		$this->loadModel('Nations');
		$this->set('nations', $this->Nations->find('list', array('fields' => array('id', 'description')))->toArray());		
		
		$this->loadModel('Shop.Articles');
		$this->set('articles', Hash::combine($this->Articles->find('all', array(
			'tournament_id' => $tid
		))->toArray(), '{n}.id', '{n}'));
	}


	public function _processReview() {
		$data = $this->request->getData();
		
		if (!$data['agb']) {
			$this->MultipleFlash->setFlash(__d('user', 'You must agree to the terms and conditions'), 'error');
			return false;
		}
		
		$tid = $this->request->getSession()->read('Tournaments.id');
		
		$this->loadModel('Shop.Articles');
		$articles = $this->Articles->find('list', array(
			'fields' => array('id', 'name'),
			'conditions' => array('tournament_id' => $tid)
		))->toArray();
		
		// Based on if we are doing a waitig list or a real order, branch.
		// Once one branch was selected we would always got there, even if we decide
		// otherwise later. So skip all branches ...
		$this->Wizard->branch('WAIT', true);
		$this->Wizard->branch('PEND', true);
		
		$waiting = $this->_calculateWaiting();
		$waitingList = false;
		
		$tmp = $this->Cart->getItems();
		foreach ($tmp as $t) {
			$name = $articles[$t['article_id']];
			if (empty($waiting[$name]))
				continue;
			
			$waitingList |= $waiting[$name];

		}

		// Tell why, if it is because of an article split by sex
		if ($waitingList)
			$this->_flashSplitOverbooked('cart');

		if ($waitingList)
			$this->Wizard->branch('WAIT');
		else
			$this->Wizard->branch('PEND');
				
		return true;
	}
	
	public function _prepareWaitingList() {
		
	}
	
	public function _processWaitingList() {
		$statusId = OrderStatusTable::getWaitingListId();
		
		$orderId = $this->_storeOrder($statusId);
		if (empty($orderId)) {
			// TODO: Fehlermeldung
			return false;
		}
		
		$this->request->getSession()->write('Orders.id', $orderId);
		
		return true;
	}
	
	public function _preparePaymentSelection() {
		$this->set('payment_method', $this->Cart->getPaymentMethod());
		
		// Default logos
		/*
		 * Icon: http://www.m-worx.net/kostenlose-shop-icons-fur-ec-oder-lastschrift-und-uberweisung/
		 */
		$invoiceLogo = 'moneyorder.png';
		
		/*
		 * Icon: http://www.infomerchant.net/creditcardprocessing/credit_card_images.html
		 */		
		$creditcardLogo = 'creditcard.png';
		
		if ($this->_getPayment()->getPaymentLogo() !== null)
			$creditcardLogo = $this->_getPayment()->getPaymentLogo();
		
		$paypalLogo = 'paypal.png';
		
		$this->set('paymentLogos', array(
			'bt' => $invoiceLogo, 
			'cc' => $creditcardLogo,
			'pp' => $paypalLogo
		));
		
	}
	
	public function _processPaymentSelection() {
		$data = $this->request->getData();
		
		$this->Cart->setPaymentMethod($data['PaymentSelection']['payment_method']);

		// Once the first branch (bt) was selected we would always go there,
		// even if we later choose another branch. So:
		// skip all payment branches ...
		$this->Wizard->branch('bt', true);
		$this->Wizard->branch('cc', true);
		$this->Wizard->branch('pp', true);
		
		// ... and then branch to where we want to go
		$this->Wizard->branch($this->Cart->getPaymentMethod());
		
		return true;
	}


	public function _prepareBanktransfer() {
		
	}
	
	
	public function _processBanktransfer() {
		$orderId = $this->_storeOrder();
		if (empty($orderId)) {
			// TODO: Fehlermeldung
			return false;
		}
		
		$this->request->getSession()->write('Orders.id', $orderId);
		
		return true;
	}
	
	
	public function _prepareSuccess() {
		$this->Wizard->reset();
		$this->Cart->clear();
				
		$order_id = $this->request->getSession()->read('Orders.id');
		$this->_setVarsForOrder($order_id);
		
		$this->_sendConfirmationMail($order_id);		
	}


	public function _prepareCreditcard() {
		$this->autoRender = false;
		
		$amount = $this->Cart->getTotal();
		
		$payment = $this->_getPayment();
		$payment->prepare($amount);
	}
	
	
	public function _processCreditCard() {
		$this->autoRender = false;
		
		$payment = $this->_getPayment();
		$payment->process();
		
	}
	
	public function onPrepareCreditcard() {
		if (!$this->request->is('ajax'))
			return;
		
		$this->autoRender = false;		

		$initStatusId = OrderStatusTable::getInitiateId();
		
		$this->loadModel('Shop.Orders');
		
		if ($this->request->getData('ticket') !== null)
			$orderId = $this->Orders->fieldByConditions('id', ['ticket' => $this->request->getData('ticket')]);
		else
			$orderId = $this->_storeOrder($initStatusId, Configure::read('Shop.payment'));
		
		if (empty($orderId)) {
			// TODO: Fehlermeldung
			return;
		}
		
		$payment = $this->_getPayment();
		$payment->confirm($orderId);
		
		// Don't reset Wizard or clear cart:
		// In case the payment fails the user can go back and try again
	}
	
	
	public function _preparePaypal() {
		$this->autoRender = false;
		
		$amount = $this->Cart->getTotal();
		
		$payment = $this->_getPayment();
		$payment->prepare($amount);
	}
	
	
	public function _processPaypal() {
		$this->autoRender = false;
		
		$payment = $this->_getPayment();
		$payment->process();		
	}
	
	
	public function onPreparePaypal() {
		if (!$this->request->is('ajax'))
			return;
		
		$this->autoRender = false;		

		$initStatusId = OrderStatusTable::getInitiateId();
		
		$this->loadModel('Shop.Orders');
		
		if ($this->request->getData('ticket') !== null)
			$orderId = $this->Orders->fieldByConditions('id', ['ticket' => $this->request->getData('ticket')]);
		else
			$orderId = $this->_storeOrder($initStatusId, Configure::read('Shop.payment'));
		
		if (empty($orderId)) {
			// TODO: Fehlermeldung
			return;
		}
		
		$payment = $this->_getPayment();
		$payment->confirm($orderId);
		
		// Don't reset Wizard or clear cart:
		// In case the payment fails the user can go back and try again
	}
	
	
	// Called when transaction was not successful
	// IPayment: silent_error
	public function payment_error() {
		$this->autoRender = false;
		
		$payment = $this->_getPayment();
		$payment->error($this->request);
	}


	// Called when transaction was successful
	// Redirect client to success page
	public function payment_complete() {		
		$this->autoRender = false;
		
		$payment = $this->_getPayment();
		$payment->completed($this->request);
	}
	
	public function testPayment() {
		$this->Wizard->reset();
		$this->Cart->clear();
		
		// Add one player
		$this->loadModel('Nations');
		
		$this->Cart->addPerson(array(
			'type' => 'PLA',
			'first_name' => 'Christoph',
			'last_name' => 'Theis',
			'sex' => 'M',
			'nation_id' => $this->Nations->fieldByConditions('id', ['name' => 'GER']),
			'dob' => '1962-06-24',			
		));

		// Add random items
		$this->loadModel('Shop.Articles');
		$article = $this->Articles->find('all', array(
			'conditions' => array(
				'tournament_id' => $this->request->getSession()->read('Tournaments.id'),
				'visible' => 1
			)
		))->first();
		
		if (!empty($article))
			$this->Cart->addArticle($article->toArray());
		
		$this->loadModel('Shop.Countries');
		
		$this->Cart->setAddress(array(
			'type' => 'P',
			'title' => 'Mr',
			'first_name' => 'Christoph',
			'last_name' => 'Theis',
			'street' => 'St. Antonistr. 7',
			'zip_code' => '7000',
			'city' => 'Eisenstadt',
			'country_id' => $this->Countries->fieldByConditions('id', ['iso_code_3' => 'AUT']),
			'email' => 'theis@gmx.at'
		));
		
		$this->set('test', true);
		$this->_getPayment()->prepare($this->Cart->getTotal());
	}
	
	public function test($id = null) {
/*		
		$this->_setupVars($id);
		$this->_sendConfirmationMail($id);
		$this->render('success');* 
 */
/*		
		$html=
			'<html>' .
				'<head>' .
					'<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>' .
					'<style>' .
						'html{padding:-30px;}' .
						'body { font-family: "dejavu sans"; }' .
					'</style>' .
				'</head>' .
				'<body>';
		$html.='ı İ Ş ş ç Ç ö Ö ü Ü ğ Ğ ÿ þ ð ê ß ã Ù Ñ È »  ¿ İsa Şahintürk';
		$html.='</body></html>';
		
		// dompdf has problems with large lists
		ini_set('xdebug.max_nesting_level', -1);
		
		$cakepdf = new CakePdf();
		$pdf = $cakepdf->output($html);
		
		$this->response = $this->response->withType('application/pdf');
		$this->response->body($pdf);
		$this->response->download('test.pdf');
		
		$this->autoRender = false;
		return $this->response;
 */
		$this->render('Shops/Payment/nestpay');
	}
	
	
	private function _sendConfirmationMail($id) {
		$this->_setVarsForOrder($id);

		// Set default values for reminder and waiting list
		if ($this->viewBuilder()->getVar('reminder') === null)
			$this->set('reminder', false);
		if ($this->viewBuilder()->getVar('processWaitingList') === null)
			$this->set('processWaitingList', false);
		if ($this->viewBuilder()->getVar('until') === null)
			$this->set('until', date('Y-m-d', strtotime('+7 days')));
		
		$this->loadModel('Tournaments');
		$this->loadModel('Users');
		$this->loadModel('Shop.Orders');
		$this->loadModel('Shop.OrderSettings');
		
		// $this->set('reminder', $reminder);
		
		$tid = $this->request->getSession()->read('Tournaments.id');
		
		$tournament = $this->Tournaments->find('all', array(
			'conditions' => array('Tournaments.id' => $tid)
		))->first();
		$this->set('tournament', $tournament);
		
		$order = $this->Orders->get($id);
		
		$invoice = $order['invoice'];
		$orderDate = $order['created'];
		if (empty($orderDate))
			$orderDate = date('Y-m-d H:i:s');

		// Detect language
		$lang = $order['language'] ?? 'eng';
		
		$oldLang = I18n::getLocale();
		I18n::setLocale($lang);
		
		// dompdf has problems with large lists
		ini_set('xdebug.max_nesting_level', -1);
		
		// And increase the max memory size
		ini_set('memory_limit', '1024M');
		
		// And give lot of time
		set_time_limit(0);
		
		$tname = $tournament['name'];
		
		$replyTo = $this->OrderSettings->fieldByConditions('email', array('tournament_id' => $tid));
		$to = $this->Orders->fieldByConditions('email', array('id' => $id));
		$bcc = $this->Users->fieldByConditions('email', array('username' => 'theis'));
		
		// Send Mail
		$email = new Email('default');
		if (!empty($replyTo))
			$email->setReplyTo($replyTo);

		$email
			->viewBuilder()->setTemplate('Shop.order', 'default');

		$email
			->setEmailFormat('both')
			->addHeaders(array(
				'X-Tournament' => $tournament['name'],
				'X-Type' => 'Order',
				'X-' . $tournament['name'] . '-Type' => 'Order'
			))
			->setTo($to)
			->setBcc($bcc)
			->setSubject(__d('user', '[{0}] Your registration {1} from {2}', $tname, $invoice, date('Y-m-d', strtotime($orderDate))))
			->setViewVars($this->viewBuilder()->getVars())
		;
		
		$wantReceipt = 
				$order['order_status_id'] === OrderStatusTable::getPendingId() ||
				$order['order_status_id'] === OrderStatusTable::getPaidId() ||
				$order['order_status_id'] === OrderStatusTable::getIncompleteId() ||
				$order['order_status_id'] === OrderStatusTable::getInvoiceId()
		;
			
		if ($wantReceipt) {
			// Receipt as Attachment
			$cakepdf = new CakePdf();
			$cakepdf->template('Shop.receipt');
			$cakepdf->viewVars($this->viewBuilder()->getVars());
			$pdf = $cakepdf->output();
		
			$email->setAttachments(array(
				'receipt.pdf' => array(
					'data' => $pdf,
					'mimetype' => 'application/pdf'
				)
			));
		}

		
		if (!empty($replyTo))
			$email->addBcc($replyTo);
		
		// free.fr returns 550 Spam detected
		if (false && strpos($to, '@free.fr') > 0)
			$email->addBcc('nospam@nospam.proxad.net');
		
		$email->send();		
		
		if (!empty($oldLang))
			I18n::setLocale($oldLang);
	}
	
	
	private function _sendVoucherMail($id) {
		$tid = $this->request->getSession()->read('Tournaments.id');
		
		$this->_setVarsForOrder($id);
		
		$this->loadModel('Tournaments');
		$this->loadModel('Registrations');
		$this->loadModel('Shop.Orders');
		$this->loadModel('Shop.OrderArticles');
		$this->loadModel('Shop.OrderSettings');
		
		// Replace people with real people
		$pids = $this->OrderArticles->find('all', array(
			'conditions' => array(
				'order_id' => $id,
				'person_id IS NOT NULL'
			),
			'fields' => array('person_id' => 'DISTINCT(person_id)', 'order_id')
		));
		$registrations = $this->Registrations->find('all', array(
			'contain' => ['People'],
			'conditions' => array(
				'Registrations.tournament_id' => $tid,
				'People.id IN' => Hash::extract($pids->toArray() + [0], '{n}.person_id') + [0]
			)
		));
		
		$this->set('registrations', $registrations);
		
		$tournament = $this->Tournaments->find('all', array(
			'conditions' => array('Tournaments.id' => $tid)
		))->first();
		$this->set('tournament', $tournament);
		
		$order = $this->Orders->find('all', array(
			'conditions' => array('Orders.id' => $id)
		))->first();
		
		$invoice = $order['invoice'];
		
		$lang = $order['language'];
		if (empty($lang))
			$lang = 'eng';
		
		$oldLang = I18n::getLocale();
		I18n::setLocale($lang);
	
		// dompdf has problems with large lists
		ini_set('xdebug.max_nesting_level', -1);
		
		// And increase the max memory size
		ini_set('memory_limit', '1024M');
		
		// And give lot of time
		set_time_limit(60);
		
		// Voucher as Attachment
		$cakepdf = new CakePdf();
		$cakepdf->template('Shop.voucher');
		$cakepdf->viewVars($this->viewBuilder()->getVars());
		$pdf = $cakepdf->output();
		
		$replyTo = $this->OrderSettings->fieldByConditions('email', array('tournament_id' => $tid));
		$tname = $tournament['name'];
		$to = $order['email'];
		
		$this->loadModel('Users');
		$bcc = $this->Users->fieldByConditions('email', array('username' => 'theis'));
		
		// Send Mail
		$email = new Email('default');
		
		if (!empty($replyTo))
			$email->setReplyTo($replyTo);
		
		$email
			->viewBuilder()->setTemplate('Shop.voucher', 'default');
		
		$email
			->setEmailFormat('both')
			->addHeaders(array(
				'X-Tournament' => $tournament['name'],
				'X-Type' => 'Voucher',
				'X-' . $tournament['name'] . '-Type' => 'Voucher'
			))
			->setTo($to)
			->setBcc($bcc)
			->setSubject(__d('user', '[{0}] Your voucher for your registration {1} from {2}', $tname, $invoice, date('Y-m-d', strtotime($order['created']))))
			->setViewVars($this->viewBuilder()->getVars())
			->setAttachments(array(
				'voucher.pdf' => array(
					'data' => $pdf,
					'mimetype' => 'application/pdf'
				)
			))
		;
		
		if (!empty($replyTo))
			$email->addBcc($replyTo);
		
		$email->send();	
		
		if (!empty($oldLang))
			I18n::setLocale($oldLang);
	}
	
	public function viewVoucher($id) {
		$this->_voucher($id, false);
	}
	
	public function sendVoucher($id = null) {
		if (empty($id)) {
			$this->loadModel('Shop.OrderArticles');
			$ids = $this->OrderArticles->find('list', array(
				'fields' => array(
					'order_id', 'id'
				),
				'contain' => array(
					'Orders', 'Articles'
				),
				'conditions' => array(
					'Orders.order_status_id IN' => [
						OrderStatusTable::getPaidId(),
						OrderStatusTable::getIncompleteId()
					],
					'Articles.visible' => true
				),
				'order' => array('OrderArticles.id' => 'ASC')
			))->toArray();

			foreach (array_keys($ids) as $oid) {
				$this->_voucher($oid, true);
			}
			$this->MultipleFlash->setFlash(__('{0} Mails have been sent', count($ids)), 'info');
		} else {
			$this->_voucher($id, true);
			$this->MultipleFlash->setFlash(__('Mail has been sent'), 'info');
		}

		return $this->redirect($this->referer());		
	}
	
	private function _voucher($id, $mail = false) {
		if (empty($id)) {
			$this->MultipleFlash->setFlash(__('Invalid order id given', 'error'));
			return;
		}
		
		$tid = $this->request->getSession()->read('Tournaments.id');
		
		$this->_setVarsForOrder($id);
		
		// Replace people with real people
		$this->loadModel('Registrations');
		$this->loadModel('Shop.OrderArticles');
		$pids = $this->OrderArticles->find('all', array(
			'conditions' => array(
				'OrderArticles.person_id IS NOT NULL',
				'OrderArticles.order_id' => $id
			),
			'fields' => array('person_id' => 'DISTINCT(OrderArticles.person_id)', 'OrderArticles.id')
		));
		
		$count = $pids->count();
		$arr = $pids->toArray();

		$registrations = $this->Registrations->find('all', array(
			'contain' => ['People'],
			'conditions' => array(
				'Registrations.tournament_id' => $tid,
				'People.id IN' => Hash::extract($pids->toArray(), '{n}.person_id') + [0]
			)
		));
		
		$this->set('registrations', $registrations);
		
		if ($mail) {
			$this->_sendVoucherMail($id);
			return;
		}
		
		$this->autoRender = false;
		
		// dompdf has problems with large lists
		ini_set('xdebug.max_nesting_level', -1);
		
		if (true) {
			if ($this->request->getParam('_ext') !== false)
				$this->render('/pdf/voucher', 'default');		
			else
				$this->render('/pdf/voucher', 'default');		
	
		} else {
			// Configure::write('debug', 0);
			$this->response = $this->response->withType('application/pdf');
			$this->pdfConfig = array(
				'fullbase' => true,
				'filename' => 'voucher.pdf',
				'download' => true			
			); 

			$this->render('/pdf/voucher', 'default');		
		}
	}
	
	public function viewInvoice($id) {
		$this->_invoice($id, false);
	}
	
	public function sendInvoice($id) {
		$this->_invoice($id, true);		
	}
	
	public function send_reminder($ids = false) {
		if ($this->request->getData('cancel') !== null) {
			return $this->redirect(array('controller' => 'orders', 'action' => 'index'));
		}

		if (!$this->request->getSession()->check('Tournaments.id')) {
			$this->MultipleFlash->setFlash(__('You must select a tournament first'), 'error');
			return $this->redirect(array('controller' => 'tournaments', 'action' => 'index'));
		}
		
		$this->set('ids', $ids);
		
		if ($this->request->is('get'))
			return;
		
		if (empty($ids)) {
			$tid = $this->request->getSession()->read('Tournaments.id');
			$date = date('Y-m-d 00:00:00', strtotime('-15 days'));
			
			if ($this->request->getData('date')) {
				$date = $this->request->getData('date');
				if ($date && is_array($date))
					$date = new FrozenDate($date['year'] . '-' . $date['month'] . '-' . $date['day']);
			}
			
			$this->loadModel('Shop.Orders');
			$this->loadModel('Shop.OrderArticles');
			
			$conditions = [
				'Orders.tournament_id' => $tid,
				'Orders.order_status_id' => OrderStatusTable::getPendingId(),
				'Orders.created <' => $date				
			];
			
			// Filter by Country
			if ($this->request->getSession()->check('Shop.InvoiceAddresses.country_id'))
				$conditions['InvoiceAddresses.country_id'] = $this->request->getSession()->read('Shop.InvoiceAddresses.country_id');
			
			// Filter by Article
			if ($this->request->getSession()->check('Shop.Articles.id')) {
				$conditions['Orders.id IN'] = 
						$this->OrderArticles->find()
							->select('order_id')
							->distinct()
							->where(['article_id IN' => explode(',', $this->request->getSession()->read('Shop.Articles.id'))])
				;
			}
		
			$tmp = $this->Orders->find('all', array(
				'fields' => array('Orders.id'),
				'contain' => array('InvoiceAddresses'),
				'conditions' => $conditions
			));
			
			$ids = Hash::extract($tmp->toArray(), '{n}.id');
			
			$this->MultipleFlash->setFlash(__('Send reminders to registrations older than {0}', $date), 'info');
		}

		if (!is_array($ids))
			$ids = array($ids);
		
		$this->set('reminder', $this->request->getData('reminder'));
		
		$until = date('Y-m-d', strtotime('+7 days'));
		if ($this->request->getData('until')) {
			$until = $this->request->getData('until');
			// $until was an array and should be a string now
			if (is_array($until))
				$until = $until['year'] . '-' . $until['month'] . '-' . $until['day'];
		}
		
		$this->set('until', $until);
			
		foreach ($ids as $id) {
			// Restart timer
			set_time_limit(60);
			
			$this->_setVarsForOrder($id);	
			$this->_sendConfirmationMail($id);
			
			// Remember when the last reminder was sent
			// (Shop.Orders is loaded by _sendConfirmationMail)
			$order = $this->Orders->get($id);
			$order->reminded = FrozenTime::now();
			$this->Orders->save($order);
		}
		
		$this->MultipleFlash->setFlash(__('{0} reminders sent', count($ids)), 'info');
		
		// TODO: return to referer, but that seems to be the configuration page
		if (count($ids) === 1)
			return $this->redirect(['controller' => 'orders', 'action' => 'view', $ids[0]]);
		else
			return $this->redirect(['controller' => 'orders', 'action' => 'index']);
	}
	
	private function _invoice($id, $mail = false) {
		if (empty($id)) {
			$this->MultipleFlash->setFlash(__('Invalid order id given', 'error'));
			return;
		}
		
		$this->_setVarsForOrder($id);
		
		if ($mail) {
			$this->_sendConfirmationMail($id);
			$this->MultipleFlash->setFlash(__('Mail has been sent'), 'info');
			return $this->redirect($this->referer());
		}
		
		$this->autoRender = false;
		
		// dompdf has problems with large lists
		ini_set('xdebug.max_nesting_level', -1);
		
		if (true) {
			if ($this->request->getParam('_ext') !== false)
				$this->render('/pdf/receipt', 'default');		
			else
				$this->render('/pdf/receipt', 'pdf/default');		
				
		} else {
			$this->response = $this->response->withType('application/pdf');
			$this->viewBuilder()->setClassName('CakePdf.Pdf');
			$this->viewBuilder()->setOptions(array('pdfConfig' => [
				'fullbase' => true,
				'filename' => 'invoice.pdf',
				'download' => true			
			])); 
			
			$this->render('/pdf/receipt', 'default');		
		}
	}
	
	private function _setVarsForOrder($id) {
		$this->OrderUpdate->setVarsForOrder($id);
	}
	
	
	// Registration was successful
	public function _success($id) {
		if (empty($id)) {
			$this->MultipleFlash->setFlash(__d('user', 'The order was not found'), 'error');
			return $this->redirect(['_name' => 'register']);
		}
		
		// Reset wizard and clear shopping cart
		$this->Wizard->reset();
		$this->Cart->clear();
		
		$this->_setVarsForOrder($id);
		
		$this->autoRender = false;
		
		$this->render('success', 'default');
	}
	
	
	// Registration was not successful
	public function _failure($id, $msg) {
		$this->MultipleFlash->setFlash($msg, 'error');
		
		$this->autoRender = false;
		
		// $this->set('msg', $msg);
		// $this->render('failure', 'default');
		return $this->Wizard->redirect('payment_selection');
	}
	
	
	public function receipt($ticket = null) {	
		if ($ticket === null)
			$ticket = $this->request->getQuery('ticket');
		
		if ($ticket === null) {
			$this->MultipleFlash->setFlash(__('Invalid receipt id given', 'error'));
			return;
		}
		
		$this->loadModel('Shop.Orders');
		
		$id = $this->Orders->fieldByConditions('id', array('ticket' => $ticket));
		if (empty($id)) {
			$this->MultipleFlash->setFlash(__('Invalid receipt id given', 'error'));
			return;
		}
		
		$this->_setVarsForOrder($id);
		
		$this->autoRender = false;
		
		// Configure::write('debug', 0);
		$this->response = $this->response->withType('application/pdf');
		$this->viewBuilder()->setClassName('CakePdf.Pdf');
		$this->viewBuilder()->setOptions(array('pdfConfig' => [
			'fullbase' => true,
			'filename' => 'invoice.pdf',
			'download' => true			
		])); 
		
		$this->render('/pdf/receipt', 'default');		
	}
	
	
	public function pay($ticket = null) {
		if ($this->request->getData('cancel') !== null) {
			return $this->redirect(array('plugin' => false, 'controller' => 'Users', 'action' => 'login'));
		}		
		
		if ($ticket === null)
			$ticket = $this->request->getQuery('ticket');
		
		if ($ticket === null) {
			$this->MultipleFlash->setFlash(__d('user', 'Invalid registration', 'error'));
			return $this->redirect(array('plugin' => false, 'controller' => 'Users', 'action' => 'login'));
		}
		
		$this->loadModel('Shop.Orders');
		
		$order = $this->Orders->find('all', array('conditions' => array('ticket' => $ticket)))->first();
		if (empty($order)) {
			$this->MultipleFlash->setFlash(__d('user', 'Invalid registration', 'error'));
			return $this->redirect(array('plugin' => false, 'controller' => 'Users', 'action' => 'login'));
		}
		
		if ($order['order_status_id'] == OrderStatusTable::getPaidId()) {
			$this->MultipleFlash->setFlash(__d('user', 'The registration was already paid for'), 'error');
			return $this->redirect(array('plugin' => false, 'controller' => 'Users', 'action' => 'login'));			
		}
		
		if (!in_array($order['order_status_id'], [
				OrderStatusTable::getPendingId(),
				OrderStatusTable::getIncompleteId(),
				OrderStatusTable::getDelayedId(),
				OrderStatusTable::getInvoiceId()
			])) {
			$this->MultipleFlash->setFlash(__d('user', 'You cannot pay for this registration at this moment'), 'error');
			return $this->redirect(array('plugin' => false, 'controller' => 'Users', 'action' => 'login'));						
		}

		$payment = $this->_getPayment();
		
		$this->_setVarsForOrder($order->id);
		
		$this->set('amount', $order->outstanding);
		$this->set('paymentName', $payment->getPaymentName());
		$this->set('submitUrl', $payment->getSubmitUrl());
		$this->set('ticket', $ticket);
		if ($payment->getPaymentName() == 'Paypal')
			$this->set('paypalUrl', $payment->getScriptUrl());
		
	}
	
	
	// Set order to "pays later"
	public function setDelayed($id = null) {
		if (!$id) {
			$this->MultipleFlash->setFlash(__('Invalid order'), 'error');
			return $this->redirect($this->referer());
		} 
		
		$this->loadModel('Shop.Orders');
		$this->loadModel('Shop.OrderStatus');
		$stati = $this->OrderStatus->find('list', array('fields' => array('name', 'id')))->toArray();

		$order = $this->Orders->get($id);

		$statusId = $order->order_status_id;

		if ($statusId == $stati['PEND']) {
			$order->order_status_id = $stati['DEL'];
			$this->Orders->save($order);

			$this->MultipleFlash->setFlash(__('Order set to "Payment delayed"'), 'success');
		} else {
			$this->MultipleFlash->setFlash(__('Invalid order status'), 'error');				
		}

		return $this->redirect($this->referer());
	}
	
	
	public function	process_waiting_list() {
		$tid = $this->request->getSession()->read('Tournaments.id');
		$this->loadModel('Shop.Orders');
		
		$conditions = [
			'tournament_id' => $tid,
			'order_status_id' => OrderStatusTable::getWaitingListId()
		];
		
		if ($this->request->getSession()->check('Shop.InvoiceAddresses.country_id'))
			$conditions['InvoiceAddresses.country_id'] = $this->request->getSession()->read('Shop.InvoiceAddresses.country_id');
		
		// Filter by Article
		if ($this->request->getSession()->check('Shop.Articles.id')) {
			$conditions['Orders.id IN'] = 
					$this->OrderArticles->find()
						->select('order_id')
						->distinct()
						->where(['article_id IN' => explode(',', $this->request->getSession()->read('Shop.Articles.id'))])
			;
		}
		
		$orders = $this->Orders->find('all', [
			'order' => array('Orders.created' => 'ASC'),
			'limit' => 50,
			'conditions' => $conditions,
			'contain' => [
				'InvoiceAddresses'				
			]
		]);
		
		$count = 0;
		
		foreach ($orders as $order) {
			++$count;
			$order->order_status_id = OrderStatusTable::getPendingId();
			$order->accepted = date('Y-m-d H:i:s');
			$this->Orders->save($order);

			$this->set('processWaitingList', true);
			$this->_sendConfirmationMail($order->id);
		}
		
		$this->MultipleFlash->setFlash(__('{0} orders from waiting list set to pending', $count), 'info');
		
		return $this->redirect($this->referer());
	}
	
	
	public function setPending($id = null) {
		if (!$id) {
			$this->MultipleFlash->setFlash(__('Invalid order'), 'error');
			return $this->redirect($this->referer());
		} 
		
		$this->loadModel('Shop.Orders');
		$this->loadModel('Shop.OrderStatus');
		$stati = $this->OrderStatus->find('list', array('fields' => array('name', 'id')))->toArray();

		$order = $this->Orders->get($id);

		$statusId = $order->order_status_id;

		if ($statusId == $stati['ERR']) {
			$order->order_status_id = $stati['PEND'];
			$this->Orders->save($order);

			// $this->_sendConfirmationMail($id);

			$this->MultipleFlash->setFlash(__('Order reset to "Pending" and invoice sent'), 'success');
		} else if ($statusId == $stati['FRD']) {
			$order->order_status_id = $stati['PEND'];
			$this->Orders->save($order);

			// $this->_sendConfirmationMail($id);

			$this->MultipleFlash->setFlash(__('Order reset to "Pending" and invoice sent'), 'success');
		} else if ($statusId == $stati['DEL']) {
			$order->order_status_id = $stati['PEND'];
			$this->Orders->save($order);

			$this->MultipleFlash->setFlash(__('Order reset to "Pending"'), 'success');			
		} else if ($statusId == $stati['INIT']) {
			$order->order_status_id = $stati['PEND'];
			$this->Orders->save($order);

			// $this->_sendConfirmationMail($id);

			$this->MultipleFlash->setFlash(__('Order reset to "Pending" and invoice sent'), 'success');
		} else if ($statusId == $stati['WAIT']) {
			$order->order_status_id = $stati['PEND'];
			$order->accepted = date('Y-m-d H:i:s');
			$this->Orders->save($order);

			$this->set('processWaitingList', true);
			$this->_sendConfirmationMail($id);

			$this->MultipleFlash->setFlash(__('Order set to "Pending" and invoice sent'), 'success');
		} else {
			$this->MultipleFlash->setFlash(__('Invalid order status'), 'error');				
		}

		return $this->redirect($this->referer());
	}
	
	
	public function setPaid($id = null) {
		if ($this->request->getData('cancel') !== null) {
			return $this->redirect(array('controller' => 'Orders', 'action' => 'index'));
		}		
		
		if (!$id) {
			$this->MultipleFlash->setFlash(__('Invalid order'), 'error');
			return $this->redirect($this->referer());
		} 
		
		if (!$this->request->getSession()->check('Tournaments.id')) {
			$this->MultipleFlash->setFlash(__('You must select a tournament first'), 'error');
			return $this->redirect($this->referer());
		}

		$this->loadModel('Shop.Orders');
		$this->loadModel('Shop.OrderStatus');
		$stati = $this->OrderStatus->find('list', array('fields' => array('name', 'id')))->toArray();

		// Allow for discount and change of status
		$order = $this->Orders->get($id, array(
			'contain' => array('OrderComments' => array('Users'))
		));
				
		$this->set('order', $order);

		$order_status_id = $order->order_status_id;
		
		if ($this->request->is(['get'])) {
			if ($order_status_id === $stati['INVO']) {
				$this->set('stati', $this->OrderStatus->find('list', array(
					'fields' => array('id', 'description'),
					'conditions' => array(
						'OR' => array(
							array('id' => $order_status_id),
							array('name' => 'PAID')							
						)
					)
				))->toArray());
				
				$this->render('payment_received');
				return;
			}
			
			if ( $order_status_id !== $stati['PEND'] &&
				 $order_status_id !== $stati['INIT'] &&
				 $order_status_id !== $stati['DEL']  &&
				 $order_status_id !== $stati['FRD'] ) {
				$this->MultipleFlash->setFlash(__('Invalid order status'), 'error');
				return $this->redirect($this->referer());
			}
			
			$total = $order->total;
			$order = $this->Orders->patchEntity($order, array(
				'id' => $id,
				'order_status_id' => $stati['PAID'],
				'paid' => $total,
				'invoice_paid' => date('Y-m-d H:i:s'),
				'payment_received' => $order->payment_received ?? date('Y-m-d')
			));

			if ($this->_saveCart($order)) {
				$this->MultipleFlash->setFlash(__('Order updated'), 'info');
			} else {
				$this->MultipleFlash->setFlash(__('Could not save cart'), 'error');
			}
			
			return $this->redirect($this->referer());
		} else {
			if ($order_status_id !== $stati['INVO']) {
				$this->MultipleFlash(__('Invalid order status'), 'warning');
				return $this->redirect(array('action' => 'index'));
			}
			
			$data = $this->request->getData();
			
			$order = $this->Orders->patchEntity($order, array(
				'id' => $data['id'],
				'discount' => $data['discount'],
				'paid' => $data['paid'],
				'order_status_id' => $order_status_id,  // replace by the choosen ID below
				'order_comments' => $data['order_comments']
			));
			
			if (!empty($data['order_status_id'])) {
				$order['order_status_id'] = $data['order_status_id'];
			}
					
			$count = count($order['order_comments']);

			if ($count > 0) {
				if (!empty($order['order_comments'][$count-1]['comment']) && empty($order['order_comments'][$count-1]['id']))
					$order['order_comments'][$count-1]['user_id'] = $this->_user->id;
				else
					unset($order['order_comments'][$count-1]);
			}
			
			$this->set('order', $order);

			if ($order['order_status_id'] == $stati['PAID']) {
				$ct = date('Y-m-d H:i:s');
				if (empty($order['invoice_paid']))
					$order['invoice_paid'] = $ct;
				if (empty($order['payment_received']))
					$order['payment_received'] = date('Y-m-d');
			}

			if ($this->Orders->save($order)) {
				$this->MultipleFlash->setFlash(__('Order updated'), 'info');
				return $this->redirect(array('controller' => 'Orders', 'action' => 'index'));
			} else {
				$this->MultipleFlash->setFlash(__('Could not update order'), 'error');
				return $this->redirect(array('controller' => 'Orders', 'action' => 'index'));
			}			
		}
	}
	
	
	public function setInvoice($id = null) {
		if ($this->request->getData('cancel') !== null)
			return $this->redirect($this->referer());
		
		if (!$id) {
			$this->MultipleFlash->setFlash(__('Invalid order'), 'error');
			return $this->redirect($this->referer());
		} 
		
		if (!$this->request->getSession()->check('Tournaments.id')) {
			$this->MultipleFlash->setFlash(__('You must select a tournament first'), 'error');
			return $this->redirect($this->referer());
		}

		$this->loadModel('Shop.Orders');
		$this->loadModel('Shop.OrderStatus');
		$stati = $this->OrderStatus->find('list', array('fields' => array('name', 'id')))->toArray();

		// Allow for discount and change of status
		$order = $this->Orders->get($id, array(
			'contain' => array('OrderComments' => array('Users'))
		));
				
		$this->set('order', $order);

		$order_status_id = $order->order_status_id;
		
		if ( $order_status_id !== $stati['WAIT'] &&
			 $order_status_id !== $stati['PEND'] &&
			 $order_status_id !== $stati['DEL'] ) {
			$this->MultipleFlash->setFlash(__('Invalid order status'), 'error');
			return $this->redirect($this->referer());
		}

		$order = $this->Orders->patchEntity($order, array(
			'order_status_id' => $stati['INVO']
		));

		if ($this->_saveCart($order)) {
			$this->MultipleFlash->setFlash(__('Order converted to invoice'), 'info');
		} else {
			$this->MultipleFlash->setFlash(__('Could not save cart'), 'error');
		}

		return $this->redirect($this->referer());
	}
	
	
	public function setIncomplete($id = null) {
		if ($this->request->getData('cancel') !== null)
			return $this->redirect($this->referer());
		
		if (!$id) {
			$this->MultipleFlash->setFlash(__('Invalid order'), 'error');
			return $this->redirect($this->referer());
		} 
		
		if (!$this->request->getSession()->check('Tournaments.id')) {
			$this->MultipleFlash->setFlash(__('You must select a tournament first'), 'error');
			return $this->redirect($this->referer());
		}

		$this->loadModel('Shop.Orders');
		$this->loadModel('Shop.OrderStatus');
		$stati = $this->OrderStatus->find('list', array('fields' => array('name', 'id')))->toArray();

		// Allow for discount and change of status
		$order = $this->Orders->get($id, array(
			'contain' => array('OrderComments' => array('Users'))
		));
				
		$this->set('order', $order);

		$order_status_id = $order->order_status_id;
		
		if ( $order_status_id !== $stati['WAIT'] &&
			 $order_status_id !== $stati['PEND'] &&
			 $order_status_id !== $stati['DEL'] ) {
			$this->MultipleFlash->setFlash(__('Invalid order status'), 'error');
			return $this->redirect($this->referer());
		}

		$order = $this->Orders->patchEntity($order, array(	
			'order_status_id' => $stati['INCO']
		));

		if ($this->_saveCart($order)) {
			$this->MultipleFlash->setFlash(__('Order converted to incomplete'), 'info');
		} else {
			$this->MultipleFlash->setFlash(__('Could not save cart'), 'error');
		}

		return $this->redirect($this->referer());
	}
	
	
	// Callback from ipayment when the payment was successful
	public function payment_success() {
		$this->autoRender = false;
		
		$payment = $this->_getPayment();
		$payment->success($this->request);
	}
	
	// Called from payment engine when payment was successful
	// $amount: amount received, null for the total (payment providers)
	// $paymentReceived: date (Y-m-d) when the money was received, null for today
	public function _onSuccess($orderId, $status = 'PAID', $amount = null, $paymentReceived = null) {
		$this->loadModel('Shop.OrderStatus');
		
		$stati = $this->OrderStatus->find('list', array(
			'fields' => array('name', 'id')
		))->toArray();
		
		$this->loadModel('Shop.Orders');
		
		$order = $this->Orders->get($orderId);
		$oldOrderStatusId = $order->order_status_id;
		$order->order_status_id = $stati[$status];
		$order->invoice_paid = date('Y-m-d H:i:s');
		$order->paid = ($amount === null ? $order->total : $order->paid + $amount);
		
		if ($status === 'PAID')
			$order->payment_received = $paymentReceived ?? date('Y-m-d');
		
		if (!$this->Orders->save($order))
			return false;
		
		// Save people and items, if not done yet (e.g. Invoice)
		if ( $status === 'PAID' && !in_array($oldOrderStatusId, [
				$stati['PAID'], $stati['INVO'] ]) ) {
			$this->_saveCart($order);
		}			
		
		$this->_sendConfirmationMail($orderId);	
		
		return true;
	}
	
	// Called from payment engine when payment was not successful
	public function _onError($orderId, $err) {
		$this->loadModel('Shop.OrderStatus');
		
		$stati = $this->OrderStatus->find('list', array(
			'fields' => array('name', 'id')
		))->toArray();
		
		$code = (empty($stati[$err]) ? $stati['ERR'] : $stati[$err]);

		$this->loadModel('Shop.Orders');
		$order = $this->Orders->get($orderId);
		
		// Keep status pending if it is already in that state and new state is ERR
		if ( $code == $stati['ERR'] && in_array($order->order_status_id, [
				$stati['PEND'], $stati['INVO'], $stati['DEL']
			]) ) {
			; // Nothing
		} else {
			$order->order_status_id = $code;
		}
		
		$this->Orders->save($order);
	}
	
	
	// Persist order data. No records are created for people or user yet.
	private function _storeOrder($order_status_id = null, $payment_method = null) {
		// Store order in database as 'Pending'
		$this->loadModel('Shop.Orders');
		$this->loadModel('Shop.OrderAddresses');
		$this->loadModel('Shop.OrderStatus');
		$this->loadModel('Shop.OrderArticles');
		$this->loadModel('Shop.OrderSettings');
		$this->loadModel('Users');
		$this->loadModel('Tournaments');
		
		$people = array('PLA' => array(), 'ACC' => array(), 'COA' => array());

		foreach ($this->Cart->getPeople() as $person) {
			$people[$person['type']][] = $person;
		}
		
		$tid = $this->request->getSession()->read('Tournaments.id');
		$stati = $this->OrderStatus->find('list', array('fields' => array('name', 'id')))->toArray();
		
		
		$oldOrderId = $this->Cart->getOrderId();
		if (!empty($oldOrderId)) {
			$oldStatusId = $this->Orders->fieldByConditions('order_status_id', ['id' => $oldOrderId]);
			
			if ($oldStatusId == $stati['INIT']) {
				$oldOrder = $this->Orders->get($oldOrderId);
				$oldOrder->order_status_id = $stati['CANC'];
				$this->Orders->save($oldOrder);				
			}
		}

		$this->Cart->setOrderId(null);
		
		$address = $this->Cart->getAddress();
		
		if (empty($address) || empty($address['email'])) {
			file_put_contents('/tmp/xxxnoaddress-' . time(), print_r($this->Cart, true));
		}		
		
		$invoice_prefix = OrdersTable::formatInvoiceAffix($this->_shopSettings['invoice_no_prefix']);
		$invoice_postfix = OrdersTable::formatInvoiceAffix($this->_shopSettings['invoice_no_postfix']);

		$invoice_no = $this->Orders->find()
				->select(['invoice_no' => 'MAX(invoice_no)'])
				->where([
					'tournament_id' => $tid,
					'invoice LIKE' => $invoice_prefix . '%' . $invoice_postfix
				])
				->first()
				->invoice_no
		;
		if ($invoice_no === null)
			$invoice_no = 1;
		else
			$invoice_no += 1;
		
		$data = array(
			'email' => $address['email'],
			'tournament_id' => $tid,
			'order_status_id' => empty($order_status_id) ? $stati['PEND'] : $order_status_id,
			'total' => 0,
			'invoice_no' => $invoice_no,
			'invoice' => $invoice_prefix . sprintf("%05d", $invoice_no) . $invoice_postfix,
			'ticket' => md5(Text::uuid()),
			'language' => $this->_getLanguage()				
		);
		
		if (!empty($payment_method))
			$data['payment_method'] = $payment_method;
		
		$data['invoice_address'] = $address;

		$data['order_articles'] = array();

		foreach ($this->Cart->getItems() as $item) {
			// Personal articles: one order article for one person.
			// Either the person is already in the database (person_id), or 
			// it is a new one (person_uid). The latter has no id yet,
			// so keep the uid in detail until _saveCart() has created
			// the person and can set person_id.
			if (!empty($item['person_id']) || !empty($item['person_uid'])) {
				$data['order_articles'][] = array(
					'article_id' => $item['article_id'],
					'article_variant_id' => $item['article_variant_id'],
					'person_id' => empty($item['person_id']) ? null : $item['person_id'],
					'detail' => empty($item['person_uid']) ? null : serialize(['person_uid' => $item['person_uid']]),
					'description' => $item['description'],
					'quantity' => 1,
					'price' => $item['price'],
					'total' => $item['price'],
				);

				$data['total'] += $item['price'];

				continue;
			}

			$detail = null;

			switch ($item['name']) {
				case 'PLA' :
					$detail = $people['PLA'];
					break;

				case 'ACC' :
					$detail = $people['ACC'];
					break;

				case 'COA' :
					$detail = $people['COA'];
					break;
			}
			
			// Filter detail
			if (!empty($detail)) {
				foreach ($detail as $k => $d) {
					if (
							empty($item['article_variant_id']) &&
							empty($d['variant_id']) )
						continue;

					if (
							$item['article_variant_id'] == 
							$d['variant_id'])
						continue;

					unset($detail[$k]);
				}

				// Reset array keys
				$detail = array_values($detail);
			}
			
			if ($detail === null) {
				$data['order_articles'][] = array(
					'article_id' => $item['article_id'],
					'article_variant_id' => $item['article_variant_id'],
					'detail' => null,
					'description' => $item['description'],
					'quantity' => $item['quantity'],
					'price' => $item['price'],
					'total' => $item['total'],
				);				
			} else {
				foreach ($detail as $d) {
					$data['order_articles'][] = array(
						'article_id' => $item['article_id'],
						'article_variant_id' => $item['article_variant_id'],
						'detail' => serialize($d),
						'description' => $item['description'],
						'quantity' => 1,
						'price' => $item['price'],
						'total' => $item['price'],
					);
				}
			}

			$data['total'] += $item['total'];
		}
		
		$order = $this->Orders->newEntity($data);
		
		if (count($order['order_articles']) == 0)
			file_put_contents('/tmp/xxxemptyorder-' . time() , print_r([
					'Cart' => $this->Cart->getItems(), 
					'Data' => $data, 'Order' => $order
				], true)
			);	

		try {
			if (!$this->Orders->save($order)) {
				file_put_contents('/tmp/xxxfailedorder-' . time() , print_r($order, true));	

				// TODO: Fehlermeldung
				return false;
			}
		} catch (\Exception $ex) {
			file_put_contents('/tmp/xxxfailedorder-' . time() , print_r(['Exception' => $ex, 'Order' => $order], true));	

			// TODO: Fehlermeldung
			return false;			
		}

		
		$this->Cart->setOrderId($order->id);
		
		return $order->id;
	}
	
	
	public function saveCart($id) {		
		$this->loadModel('Shop.Orders');
		$order = $this->Orders->get($id);
		
		$this->_saveCart($order);
		
		return $this->redirect(array('controller' => 'orders', 'action' => 'index'));
	}
	
	
	// Persist User and People (Person, Registration, Participant) of what is in the cart
	private function _saveCart($order) {
		// Read order from database: we might not have the cart anymore
		
		$this->loadModel('Users');
		$this->loadModel('People');
		$this->loadModel('Tournaments');
		$this->loadModel('Registrations');
		$this->loadModel('Shop.Orders');
		$this->loadModel('Shop.Articles');
		$this->loadModel('Shop.OrderArticles');
		$this->loadModel('Shop.ArticleVariants');
		$this->loadModel('Languages');
				
		$id = $order->id;
		
		$orderArticles = $this->OrderArticles->find('all', [
			'conditions' => ['order_id' => $id]
		]);
		
		$tid = $order['tournament_id'];
		
		$uid = $this->Users->fieldByConditions('id', array('username' => $order['email']));
		$sendWelcomeMail = empty($uid);
		
		$sendVoucher = ($order->order_status_id === OrderStatusTable::getPaidId());
		
		// Start transaction. The model argument is a dummy, hopefully ...
		$db = $this->Orders->getConnection();
		$db->begin();
		
		if (empty($uid)) {
			$prefix_people = $this->Users->find()
					->select(['prefix_people' => 'MAX(prefix_people)'])
					->first()
					->prefix_people;
			
			if (empty($prefix_people) || $prefix_people == 0)
				$prefix_people = 10100;

			$prefix_people += 1;
			
			$user = $this->Users->newEntity(array(
				'username' => $order['email'],
				'password' => '', 
				'email' => $order['email'],
				'group_id' => GroupsTable::getParticipantId(),
				'enabled' => true,
				'tournament_id' => $tid,
				'language_id' => $this->Languages->fieldByConditions('id', array('name' => $order['language'])),
				'prefix_people' => $prefix_people
			));
			
			if (empty($user['language_id']))
				unset($user['language_id']);

			// Return error if we can't create the user
			if (!$this->Users->save($user)) {
				// TODO: Fehlermeldung
				$this->log('Cannot save user', 'error');
				$this->log(print_r($user), 'error');
				
				$db->rollback();
				return;
			}

			$uid = $user->id;
		}
		
		if (empty($uid)) {
			$this->log('No user id', 'error');
			$db->rollback();
			return false;
		}
		
		$order['user_id'] = $uid;
		
		if (!$this->Orders->save($order)) {
			$this->log('Cannot update order', 'error');
			$db->rollback();
			return false;
		}
		
		$allArticles = $this->Articles->find('list', array(
			'fields' => array('name', 'id'),
			'conditions' => array('tournament_id' => $tid)
		))->toArray();

		$registrations = array();
		
		foreach ($orderArticles as $article) {
			if (!empty($article['cancelled']))
				continue;
			
			if ( !empty($allArticles['PLA']) && $article['article_id'] == $allArticles['PLA'] ) {
				$p = unserialize($article['detail']);
				
				if (isset($p['ptt_class']) && !is_numeric($p['ptt_class']))
					unset($p['ptt_class']);
				if (isset($p['wchc']) && !is_numeric($p['wchc']))
					unset($p['wchc']);
					
				$registration = array('person' => $p);
				$registration['person']['user_id'] = $uid;
				$registration['type_id'] = TypesTable::getPlayerId();
				$registration['OrderArticle'] = $article;
				if (!empty($article['person_id'])) {					
					$registration['person']['id'] = $article['person_id'];
					$registration['person_id'] = $article['person_id'];
				}

				$registrations[] = $registration;
			} else if ( !empty($allArticles['ACC']) && $article['article_id'] == $allArticles['ACC'] ) {
				$a = unserialize($article['detail']);
				
				if (isset($a['ptt_class']) && !is_numeric($a['ptt_class']))
					unset($a['ptt_class']);
				if (isset($a['wchc']) && !is_numeric($a['wchc']))
					unset($a['wchc']);
					
				$registration = array('person' => $a);
				$registration['person']['user_id'] = $uid;
				$registration['type_id'] = TypesTable::getAccId();
				$registration['OrderArticle'] = $article;
				if (!empty($article['person_id'])) {					
					$registration['person']['id'] = $article['person_id'];
					$registration['person_id'] = $article['person_id'];
				}

				$registrations[] = $registration;
			} else if ( !empty($allArticles['COA']) && $article['article_id'] == $allArticles['COA'] ) {
				$a = unserialize($article['detail']);
				
				if (isset($a['ptt_class']) && !is_numeric($a['ptt_class']))
					unset($a['ptt_class']);
				if (isset($a['wchc']) && !is_numeric($a['wchc']))
					unset($a['wchc']);
					
				$registration = array('person' => $a);
				$registration['person']['user_id'] = $uid;
				$registration['type_id'] = TypesTable::getCoachId();
				$registration['OrderArticle'] = $article;
				if (!empty($article['person_id'])) {					
					$registration['person']['id'] = $article['person_id'];
					$registration['person_id'] = $article['person_id'];
				}

				$registrations[] = $registration;
			}
		}
		
		$variants = $this->ArticleVariants->find('list', array(
			'fields' => array('id', 'name'),
			'conditions' => ['variant_type' => 'Events']
		))->toArray();		

		// uniqid of new people => their person_id, for personal articles
		$pidByUid = array();

		foreach ($registrations as $registration) {
			$events = array('S', 'D', 'X', 'T');
			if ( !empty($registration['person']['variant_id']) && 
				 !empty($variants[$registration['person']['variant_id']]) )
				$events = explode(',', $variants[$registration['person']['variant_id']]);
				
			$article = $registration['OrderArticle'];
			
			$rid = $this->RegistrationUpdate->addParticipant($registration, $events);
			if (empty($rid)) {
				$db->rollback();
				return false;
			}
			
			$pid = $this->Registrations->fieldByConditions('person_id', array('id' => $rid));
			$oa = $this->OrderArticles->get($registration['OrderArticle']['id']);
			$oa->person_id = $pid;
			if (!$this->OrderArticles->save($oa)) {
				$this->log('Cannot update OrderArticle.person_id', 'error');
				$this->log(print_r($oa->getErrors(), true));
				
				$db->rollback();
				return false;
			}

			if (!empty($registration['person']['uniqid']))
				$pidByUid[$registration['person']['uniqid']] = $pid;
		}

		// Personal articles of new people: now that the people exist,
		// replace the temporary person_uid by the person_id
		$personalArticles = $this->OrderArticles->find('all', [
			'conditions' => [
				'order_id' => $id,
				'person_id IS' => null,
				'detail IS NOT' => null
			]
		]);

		foreach ($personalArticles as $oa) {
			$detail = unserialize($oa->detail);
			$puid = is_array($detail) ? ($detail['person_uid'] ?? null) : null;

			if ($puid === null || !isset($pidByUid[$puid]))
				continue;

			$oa->person_id = $pidByUid[$puid];
			$oa->detail = null;

			if (!$this->OrderArticles->save($oa)) {
				$this->log('Cannot update OrderArticle.person_id of personal article', 'error');
				$this->log(print_r($oa->getErrors(), true));

				$db->rollback();
				return false;
			}
		}
					
		if (!$db->commit()) {
			$this->log('Cannot commit', 'error');
			return false;
		}
		
		if ($this->Tournaments->fieldByConditions('enter_after', array('id' => $tid)) <= date('Y-m-d')) {
			if ($sendVoucher)
				$this->_sendVoucherMail($id);
			
			if ($sendWelcomeMail) {				
				// Set language based on order
				$lang = $order['language'];
				if (empty($lang))
					$lang = 'eng';

				$oldLang = I18n::getLocale();
				I18n::setLocale($lang);
		
				$this->WelcomeMail->sendWelcomeMail($uid);
				
				if (!empty($oldLang))
					I18n::setLocale($oldLang);
			}
		}
		
		return true;
	}
	
	
	// Choose an appropriate event for $person according to age category
	function _selectEvent($person, $tid, $type) {
		return $this->RegistrationUpdate->_selectEvent($person, $type, $tid);
	}
	
	/**
	 * Import a bank statement (format configured in Shop.BankImport) and set
	 * orders to PAID where the amount matches exactly. Everything else is only
	 * reported and must be resolved by the organizer.
	 * The uploaded file is not stored.
	 */
	public function bank_import() {
		if ($this->request->getData('cancel') !== null) {
			return $this->redirect(array('controller' => 'orders', 'action' => 'index'));
		}
		
		if (!BankImportFactory::isEnabled()) {
			$this->MultipleFlash->setFlash(__('Bank import is not configured'), 'error');
			return $this->redirect(array('controller' => 'orders', 'action' => 'index'));
		}
		
		if (!$this->request->getSession()->check('Tournaments.id')) {
			$this->MultipleFlash->setFlash(__('You must select a tournament first'), 'error');
			return $this->redirect(array('controller' => 'orders', 'action' => 'index'));
		}
		
		if (!$this->request->is(['post', 'put']))
			return;
		
		$file = $this->request->getData('File');
		if (!($file instanceof UploadedFileInterface) || $file->getError() !== UPLOAD_ERR_OK) {
			$this->MultipleFlash->setFlash(__('Could not upload file'), 'error');
			return;
		}
		
		try {
			$importer = BankImportFactory::create();
			$statement = $importer->parse((string) $file->getStream());
		} catch (BankImportException $ex) {
			$this->MultipleFlash->setFlash(__('Could not read bank statement: {0}', $ex->getMessage()), 'error');
			return;
		}
		
		// The statement must be from the account of the shop
		$shopIban = QRCode::normalizeIban((string) ($this->_shopSettings['iban'] ?? ''));
		if (!empty($statement['account']) && $shopIban !== '' && $statement['account'] !== $shopIban) {
			$this->MultipleFlash->setFlash(__('The bank statement is not from the account of the shop'), 'error');
			return;
		}
		
		$tid = $this->request->getSession()->read('Tournaments.id');
		
		$this->loadModel('Shop.Orders');
		$this->loadModel('Shop.OrderStatus');
		$this->loadModel('Shop.OrderPayments');
		$this->OrderPayments->setTable('shop_order_payment_details');
		
		$stati = $this->OrderStatus->find('list', array('fields' => array('name', 'id')))->toArray();
		$statusNames = array_flip($stati);
		
		$orders = $this->Orders->find()
			->where([
				'Orders.tournament_id' => $tid,
				'Orders.invoice IS NOT' => null,
				'Orders.invoice !=' => ''
			])
			->all()
		;
		
		$matcher = new PaymentMatcher($orders, $stati, (string) ($this->_shopSettings['currency'] ?? 'EUR'));
		
		$results = [];
		$count = [PaymentMatcher::RESULT_OK => 0, PaymentMatcher::RESULT_NOK => 0, PaymentMatcher::RESULT_SKIP => 0];
		
		foreach ($statement['entries'] as $entry) {
			// Restart execution timer, setting an order to PAID registers players and sends mails
			set_time_limit(60);
			
			$result = $matcher->match($entry);
			$order = $result['order'];
			
			$result['status_before'] = $order ? ($statusNames[$order->order_status_id] ?? '') : '';
			$result['status_after'] = $result['status_before'];
			
			if ($result['result'] === PaymentMatcher::RESULT_OK) {
				$this->OrderPayments->save($this->OrderPayments->newEntity([
					'order_id' => $order->id,
					'payment' => 'banktransfer',
					'value' => json_encode([
						'source' => $statement['format'],
						'importer' => $importer->getName(),
						'file' => $file->getClientFilename(),
						'entry' => $entry
					])
				]));
				
				if ($this->_onSuccess($order->id, 'PAID', (float) $entry['amount'], $entry['booking_date'])) {
					$result['status_after'] = 'PAID';
				} else {
					$result['result'] = PaymentMatcher::RESULT_NOK;
					$result['reason'] = 'ERROR';
				}
			}
			
			$count[$result['result']]++;
			$results[] = $result;
		}
		
		// Keep the result in the session for the download of the result file.
		// The data is not stored on the server otherwise.
		$rows = [];
		foreach ($results as $result) {
			$entry = $result['entry'];
			$order = $result['order'];
			
			$rows[] = [
				'booking_date' => $entry['booking_date'],
				'amount' => $entry['amount'],
				'currency' => $entry['currency'],
				'name' => $entry['name'],
				'iban' => $entry['iban'],
				'text' => $entry['text'],
				'invoice' => $order ? $order->invoice : '',
				'order_id' => $order ? $order->id : '',
				'outstanding' => $order ? number_format($order->outstanding, 2, '.', '') : '',
				'status_before' => $result['status_before'],
				'status_after' => $result['status_after'],
				'result' => $result['result'],
				'reason' => $result['reason'] ?? '',
			];
		}
		
		$this->request->getSession()->write('Shop.BankImport.result', [
			'file' => $file->getClientFilename(),
			'created' => date('Y-m-d H:i:s'),
			'rows' => $rows
		]);
		
		$this->set('results', $results);
		$this->set('count', $count);
		$this->set('format', $statement['format']);
		
		$this->MultipleFlash->setFlash(
			__('Bank statement imported: {0} paid, {1} to check, {2} skipped', 
					$count[PaymentMatcher::RESULT_OK], $count[PaymentMatcher::RESULT_NOK], $count[PaymentMatcher::RESULT_SKIP]),
			$count[PaymentMatcher::RESULT_NOK] > 0 ? 'warning' : 'success'
		);
		
		$this->render('bank_import_result');
	}
	
	/**
	 * Download the result of the last bank import as CSV (bank_import_download.csv)
	 */
	public function bank_import_download() {
		$result = $this->request->getSession()->read('Shop.BankImport.result');
		
		if (empty($result)) {
			$this->MultipleFlash->setFlash(__('No bank import result available'), 'error');
			return $this->redirect(array('action' => 'bank_import'));
		}
		
		$this->set('rows', $result['rows']);
		
		$this->response = $this->response->withDownload(
				'bank-import-' . date('Ymd-His', strtotime($result['created'])) . '.csv'
		);
	}
	
	public function import() {
		if ($this->request->getData('cancel') !== null) {
			return $this->redirect(array('controller' => 'orders', 'action' => 'index'));
			
		} 
		
		if ($this->request->is(['post', 'put'])) {
			$data = $this->request->getData();
			$type = null;
	
			switch ($data['File']->getClientMediaType()) {
				case 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' :
					$type = 'xlsx';
					break;
				
				case 'text/csv' :
					$type = 'csv';
					break;
				
				case 'application/vnd.oasis.opendocument.spreadsheet' :
					$type = 'ods';
					break;
				
				default :
					// CSV files may be sent as 'vnd.ms-excel'
					if (strpos($data['File']->getClientFilename(), '.csv') > 0) {
						$type = 'csv';
						break;
					}
					
					$this->MultipleFlash->setFlash(__('Unknown mime type {0}', $data['File']->getClientMediaType()), 'error');
					return $this->redirect(['action' => 'index']);
			}
			
			switch ($type) {
				case 'xlsx' :
					$options = new XlsxOptions();
					$options->SHOULD_FORMAT_DATES = false;
					$reader = new XlsxReader($options);
					break;
				
				case 'ods' :
					$options = new OdsOptions();
					$options->SHOULD_FORMAT_DATES = false;
					$reader = new OdsReader($options);
					break;
				
				default :
					$options = new CsvOptions();
					$options->ENCODING = 'UTF-8';
					$reader = new CsvReader($options);
					break;
			}
			
			$file = $this->_openFile($data['File'], 'rb');
			$reader->open(stream_get_meta_data($file)['uri']);
			$sheet = null;
			foreach ($reader->getSheetIterator() as $sheet)
				break;

			$this->_doImport($sheet, $data['Order']['email']);

			$reader->close();
			fclose($file);
			
			return $this->redirect(array('controller' => 'orders', 'action' => 'index'));
		}		
	}
	
	private function _doImport($sheet, $email) {
		$this->loadModel('Shop.Orders');
		$this->loadModel('Shop.Articles');
		$this->loadModel('Shop.OrderStatus');
		$this->loadModel('Shop.OrderArticles');
		$this->loadModel('Users');
		$this->loadModel('Nations');
		$this->loadModel('Tournaments');
				
		$tid = $this->request->getSession()->read('Tournaments.id');
		$stati = $this->OrderStatus->find('list', array('fields' => array('name', 'id')))->toArray();
		$nations = $this->Nations->find('list', array('fields' => array('name', 'id')))->toArray();
		
		$articles = array();
		$articles['PLA'] = $this->Articles->find()
			->where([
				'tournament_id' => $tid,
				'name' => 'PLA'
			])
			->first()
		;
		
		$articles['ACC'] = $this->Articles->find()
			->where([
				'tournament_id' => $tid,
				'name' => 'ACC'
			])
			->first()
		;
		
		$articles['COA'] = $this->Articles->find()
			->where([
				'tournament_id' => $tid,
				'name' => 'COA'
			])
			->first()
		;
		
/*		
		$articles['GALA'] = $this->Articles->find()
			->where([
				'tournament_id' => $tid,
				'name' => 'GALA'
			])
			->first()
		;
 */
		
		// Skip first line
		// fgets($file);
		
		$invoice_prefix = OrdersTable::formatInvoiceAffix($this->_shopSettings['invoice_no_prefix']);
		$invoice_postfix = OrdersTable::formatInvoiceAffix($this->_shopSettings['invoice_no_postfix']);

		$invoice_no = $this->Orders->find()
				->select(['invoice_no' => 'MAX(invoice_no)'])
				->where([
					'tournament_id' => $tid,
					'invoice LIKE' => $invoice_prefix . '%' . $invoice_postfix
				])
				->first()
				->invoice_no
		;
		if ($invoice_no === null)
			$invoice_no = 1;
		else
			$invoice_no += 1;

		$order = array(
			'email' => $email,
			'user_id' => $this->Users->findByConditions('id', ['email' => $email]),
			'tournament_id' => $tid,
			'total' => 0,
			'invoice_no' => $invoice_no,
			'invoice' => $invoice_prefix . sprintf("%05d", $invoice_no) . $invoice_postfix,
			'ticket' => md5(Text::uuid()),
			'language' => 'eng',
			'order_status_id' => $stati['PEND'],
			'order_articles' => array()
		);

		$people = array('PLA' => array(), 'ACC' => array(), 'COA' => array());
		
		$count = array(
			'GALA' => 0,			
		);
		
		$line = 0;
				
		foreach ($sheet->getRowIterator() as $row) {
			// Restart execution timer
			set_time_limit(60);

			// Count lines
			$line++;
				
			if ($row->getNumCells() < 14)
				continue;

			list(
					$surname,
					$firstname,
					$country,
					$type,
					$sex,
					$singles,
					$doubles,
					$double_partner,
					$double_partner_assoc,
					,
					,
					$player_phone,
					$player_email,
					$birth
			) = $row->toArray();
			
			// Check for comment
			if (str_starts_with($surname, '#'))
				continue;
			
			// Check for empty line
			if (empty($type))
				continue;
			
			// Correct some common mistakes
			$sex = strtoupper($sex);
			if ($sex === 'W')
				$sex = 'F';
			
			$country = strtoupper(trim($country));
			if ($country === 'CH')
				$country = 'SUI';
			
			if ($birth instanceof \DateTimeInterface) {
				$birth = $birth->format('Y-m-d');
			} 
			
			if (strpos($birth, '.') !== false) {
				$tmp = explode('.', $birth);
				$birth = sprintf('%04d-%02d-%02d', $tmp[2], $tmp[1], $tmp[0]);
			}
			
			if (!empty($birth) && strpos($birth, '-') === false)
				$birth .= '-00-00';
			
			$detail = array(
				'last_name' => mb_convert_case($surname, MB_CASE_UPPER, "UTF-8"),
				'first_name' => implode('-', array_map(function($a) {return mb_convert_case($a, MB_CASE_TITLE, "UTF-8");}, explode('-', mb_strtolower($firstname)))),
				'sex' => $sex,
				'nation_id' => $nations[$country]
			);
			
			if (!empty($birth))
				$detail['dob'] = $birth;
			else
				$detail['dob'] = null;
			
			if ($type === 'PLA') {
				if (empty($birth)) {
					$this->MultipleFlash->setFlash('Missing dob for ' . $surname . ', ' . $firstname, 'error');
					continue;
				}
				
				if (!empty($player_email))
					$detail['email'] = $player_email;
				
				if (!empty($player_phone))
					$detail['phone'] = $player_phone;
				
				$detail['type'] = 'PLA';
				
				$people['PLA'][] = $detail;
				
			} else if ($type === 'ACC') {				
				$detail['type'] = 'ACC';
				
				$people['ACC'][] = $detail;				
			} else if ($type === 'COA') {				
				$detail['type'] = 'COA';
				
				$people['COA'][] = $detail;				
			} 
		}
		
		if (count($people['PLA']) > 0) {
			foreach ($people['PLA'] as $p) {
				$order['order_articles'][] = array(
					'article_id' => $articles['PLA']['id'],
					'description' => $articles['PLA']['description'],
					'price' => $articles['PLA']['price'],
					'total' => $articles['PLA']['price'],
					'quantity' => 1,
					'detail' => serialize($p)
				);

				$order['total'] +=  $articles['PLA']['price'];
			}
		}

		if (count($people['ACC']) > 0) {
			foreach ($people['ACC'] as $a) {
				$order['order_articles'][] = array(
					'article_id' => $articles['ACC']['id'],
					'description' => $articles['ACC']['description'],
					'price' => $articles['ACC']['price'],
					'total' =>  $articles['ACC']['price'],
					'quantity' => 1,
					'detail' => serialize($a)
				);				

				$order['total'] += $articles['ACC']['price'];
			}
		}

		if (count($people['COA']) > 0) {
			foreach ($people['COA'] as $a) {
				$order['order_articles'][] = array(
					'article_id' => $articles['COA']['id'],
					'description' => $articles['COA']['description'],
					'price' => $articles['COA']['price'],
					'total' =>  $articles['COA']['price'],
					'quantity' => 1,
					'detail' => serialize($a)
				);				

				$order['total'] += $articles['COA']['price'];
			}
		}
		
		if ($count['GALA'] > 0) {
			$num = $count['GALA'];
			
			$order['order_articles'][] = array(
				'article_id' => $articles['GALA']['id'],
				'description' => $articles['GALA']['description'],
				'price' => $articles['GALA']['price'],
				'total' => $num * $articles['GALA']['price'],
				'quantity' => $num,
				'detail' => null
			);				

			$order['total'] += $num * $articles['GALA']['price'];
		}
				
		if ($order['total'] > 0) {
			if (!$this->Orders->save($this->Orders->newEntity($order))) {
				// TODO: Fehlermeldung
				return false;
			}	
		}
		
		return true;
	}
	
	
	// Calculate, which articles will put this order on the waiting list
	private function _calculateWaiting() {
		return $this->OrderUpdate->calculateWaiting();
	}

	// Messages for personal articles split by sex, based on the last _calculateWaiting()
	// $what: 'full' - the half for men / women is full (before ordering)
	//        'cart' - the cart exceeds the half, the order goes to the waiting list
	private function _flashSplitOverbooked(string $what) {
		$overbooked = $this->OrderUpdate->getSplitOverbooked();

		if (empty($overbooked))
			return;

		$this->loadModel('Shop.Articles');
		$descriptions = $this->Articles->find('list', array(
			'keyField' => 'name',
			'valueField' => 'description',
			'conditions' => array(
				'tournament_id' => $this->request->getSession()->read('Tournaments.id'),
				'name IN' => array_keys($overbooked)
			)
		))->toArray();

		foreach ($overbooked as $name => $info) {
			$description = $descriptions[$name] ?? $name;

			if ($what === 'full') {
				if ($info['full']['M'])
					$this->MultipleFlash->setFlash(__d('user',
						'{0} is overbooked for men, ordering it for a man will put your registration on the waiting list',
						$description), 'warning');

				if ($info['full']['F'])
					$this->MultipleFlash->setFlash(__d('user',
						'{0} is overbooked for women, ordering it for a woman will put your registration on the waiting list',
						$description), 'warning');
			} else if ($what === 'cart') {
				if ($info['cart']['M'])
					$this->MultipleFlash->setFlash(__d('user',
						'{0} is overbooked for men, your registration will be put on the waiting list',
						$description), 'warning');

				if ($info['cart']['F'])
					$this->MultipleFlash->setFlash(__d('user',
						'{0} is overbooked for women, your registration will be put on the waiting list',
						$description), 'warning');
			}
		}
	}
	
	// Count participants grouped by type
	public function count_participants() {
		if (!$this->request->is(['post', 'get'])) {
			// No POST, return empty body
			$this->autoRender = false;
			echo '';
			return;
		}
		
		$tid = $this->request->getSession()->read('Tournaments.id');
		
		// $this->autoRender = false;
		$this->RequestHandler->renderAs($this, 'json');
		
		$this->loadModel('Shop.Articles');
		$articles = $this->Articles->find('list', array(
			'fields' => ['id', 'name'],
			'conditions' => ['tournament_id' => $tid]
		))->toArray();
		
		$counts = array();
		
		foreach ($articles as $id => $name)
			$counts[$name] = ['paid' => 0, 'pend' => 0, 'allotted' => 0, 'wait' => 0];
		
		$this->loadModel('Shop.OrderArticles');
		$this->loadModel('Shop.Allotments');
		
		$query = $this->OrderArticles->find();
		
		$paid = $query
			->select([
				'sum' => $query->func()->sum('OrderArticles.quantity'),
				'name' => 'Articles.name'
			])
			->contain(['Articles', 'Orders'])
			->where([
				'Orders.tournament_id' => $tid,
				'OrderArticles.cancelled IS NULL',
				'Orders.order_status_id IN' => [
					OrderStatusTable::getPaidId(),
					OrderStatusTable::getInvoiceId()
				]
			])
			->group('name')
			->toArray();
		
		foreach ($paid as $p)
			$counts[$p['name']]['paid'] = $p['sum'] ?? 0;
	
		$query = $this->OrderArticles->find();
		
		$pend = $query
			->select([
				'sum' => $query->func()->sum('OrderArticles.quantity'),
				'name' => 'Articles.name'
			])
			->contain(['Articles', 'Orders'])
			->where([
				'Orders.tournament_id' => $tid,
				'OrderArticles.cancelled IS NULL',
				'Orders.order_status_id IN' => [
					OrderStatusTable::getPendingId(),
					OrderStatusTable::getDelayedId()
				]
			])
			->group('name')
			->toArray();
		
		foreach ($pend as $p)
			$counts[$p['name']]['pend'] = $p['sum'] ?? 0;
				
		$query = $this->OrderArticles->find();
		
		$wait = $query
			->select([
				'sum' => $query->func()->sum('OrderArticles.quantity'),
				'name' => 'Articles.name'
			])
			->contain(['Articles', 'Orders'])
			->where([
				'Orders.tournament_id' => $tid,
				'OrderArticles.cancelled IS NULL',
				'Orders.order_status_id IN' => [
					OrderStatusTable::getWaitingListId()
				]
			])
			->group('name')
			->toArray();
		
		foreach ($wait as $w)
			$counts[$w['name']]['wait'] = $w['sum'] ?? 0;
				
		$allotments = $this->Allotments->find('all', array(
			'contain' => ['Articles'],
			'conditions' => [
				'tournament_id' => $tid
			]
		));
		
		foreach ($allotments as $a) {
			$sum = $this->OrderArticles->find()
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
			
			if ($sum !== null && $sum['count'] < $a['allotment']) {
				$counts[$a['article']['name']]['allotted'] += ($a['allotment'] - $sum['count']);
			}
		}
		
		$this->set('counts', $counts);
		$this->set('_serialize', 'counts');
	}	
	
	
	public function article_image($id) {
		$this->autoRender = false;
		
		$this->loadModel('Shop.Articles');
		$article = $this->Articles->get($id);
		
		if ($article->article_image === null)
			return $this->response->withStatus (404);
		
		return $this->response
			->withType('jpeg')
			// laminas/laminas-diactoros comes with cakephp
			->withBody(new \Laminas\Diactoros\Stream($article->article_image))
		;		
	}
}
