<?php
namespace Shop\Model\Table;

use Shop\Model\Table\ShopAppModelTable;

use ArrayObject;
use Cake\Event\EventInterface;
use Cake\Http\Session;
use Cake\ORM\TableRegistry;
use Cake\Datasource\EntityInterface;


class OrdersTable extends ShopAppModelTable {
	public function initialize(array $config) : void {
		parent::initialize($config);
		
		$this->setTable('shop_orders');
		
		$this->hasOne('InvoiceAddresses', [
			'className' => 'Shop.OrderAddresses',
			'foreignKey' => 'order_id',
			'conditions' => ['InvoiceAddresses.type' => 'P']
		]);
		
		$this->hasOne('ShipmentAddresses', [
			'className' => 'Shop.OrderAddresses',
			'foreignKey' => 'order_id',
			'conditions' => ['ShipAddresses.type' => 'S']
		]);
		
		$this->hasMany('Shop.OrderArticles', ['foreignKey' => 'order_id']);
		
		$this->hasMany('Shop.OrderPayments', ['foreignKey' => 'order_id']);
		$this->hasMany('Shop.OrderComments', ['foreignKey' => 'order_id']);
		$this->hasMany('Shop.OrderHistories', ['foreignKey' => 'order_id']);


		$this->belongsTo('Users');
		$this->belongsTo('Shop.OrderStatus', ['foreignKey' => 'order_status_id']);
	}
	
	/**
	 * Format invoice_no_prefix / invoice_no_postfix of the order settings.
	 * 
	 * These are strftime formats (e.g. "%Y-"). strftime() is deprecated
	 * since PHP 8.1, so the common conversions are mapped to date().
	 * Other characters are copied literally.
	 */
	public static function formatInvoiceAffix(?string $format, ?int $time = null) : string {
		if (empty($format))
			return '';
		
		$time = $time ?? time();
		
		// strftime => date, %C, %j and %% are handled below
		$map = [
			'%Y' => 'Y', '%y' => 'y',
			'%m' => 'm', '%d' => 'd', '%e' => 'j',
			'%H' => 'H', '%M' => 'i', '%S' => 's'
		];
		
		return preg_replace_callback('/%./', function($m) use ($map, $time) {
			if ($m[0] === '%%')
				return '%';
			if ($m[0] === '%C')
				return sprintf('%02d', intdiv((int) date('Y', $time), 100));
			if ($m[0] === '%j')
				return sprintf('%03d', (int) date('z', $time) + 1);
			if (isset($map[$m[0]]))
				return date($map[$m[0]], $time);
			
			// Unknown conversion: keep it
			return $m[0];
		}, $format);
	}
	
	private $oldData;

	// Remember old values
	public function beforeSave(EventInterface $event, EntityInterface $entity, ArrayObject $options) {
		parent::beforeSave($event, $entity, $options);
		
		if ($entity->isNew())
			$this->oldData = null;
		else 
			$this->oldData = $this->get($entity->id)->toArray();
		
		// Reset the reminder timestamp when the order status changes,
		// unless 'reminded' is explicitly set in the same save
		if (!empty($this->oldData)
				&& $entity->has('order_status_id')
				&& !$entity->isDirty('reminded')
				&& $this->oldData['order_status_id'] != $entity->get('order_status_id')) {
			$entity->set('reminded', null);
		}
	}

	// Save history
	public function afterSave(EventInterface $event, EntityInterface $entity, ArrayObject $options) {
		parent::afterSave($event, $entity, $options);
		
		$oldData = $this->oldData;

		$newData = $this->get($entity->id)->toArray();

		$histories = array();

		$uid = (new Session())->read('Auth.User.id');

		if (empty($oldData)) {
			$h = array();
			$h['order_id'] = $newData['id'];
			$h['user_id'] = $uid;
			$h['field_name'] = 'created';
			$h['old_value'] = null;
			$h['new_value'] = serialize($newData);
			$h['created'] = $newData['modified'];

			$histories[] = $h;
		} else {
			foreach ($newData as $k => $v) {
				if ($oldData[$k] == $newData[$k])
					continue;

				if ($k == 'created')
					continue;
				if ($k == 'modified')
					continue;

				$h = array();
				$h['order_id'] = $newData['id'];
				$h['user_id'] = $uid;
				$h['field_name'] = $k;
				$h['old_value'] = $oldData[$k];
				$h['new_value'] = $newData[$k];
				$h['created'] = $newData['modified'];

				$histories[] = $h;
			}
		}

		if (!empty($histories)) {
			$orderHistories = TableRegistry::get('Shop.OrderHistories');
			$orderHistories->saveMany($orderHistories->newEntities($histories));
		}

		$this->oldData = false;
	}
}
?>
