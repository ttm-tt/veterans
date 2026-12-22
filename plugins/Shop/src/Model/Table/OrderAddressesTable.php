<?php
namespace Shop\Model\Table;

use ArrayObject;
use Cake\Event\EventInterface;
use Shop\Model\Table\ShopAppModelTable;
use Cake\Validation\Validator;


class OrderAddressesTable extends ShopAppModelTable {
	// Title of addresses of organizations (companies, clubs, federations, ...)
	public const TITLE_ORGANIZATION = 'Org';

	public function initialize(array $config) : void {
		parent::initialize($config);
		
		$this->setTable('shop_order_addresses');
		
		$this->belongsTo('Shop.Countries', ['foreignKey' => 'country_id']);
		
	}
	
	
	public function beforeMarshal(EventInterface $event, ArrayObject $data, ArrayObject $options) {
		parent::beforeMarshal($event, $data, $options);

		// Organization fields are only meaningful for organizations.
		// Clear them otherwise, e.g. if the user switched the title after entering them.
		if (isset($data['title']) && $data['title'] !== self::TITLE_ORGANIZATION) {
			$data['organization'] = null;
			$data['vat'] = null;
			$data['customer_reference'] = null;
		}

		// For organizations the contact person is optional, but first_name and
		// last_name are NOT NULL without default: store an empty string instead.
		if (($data['title'] ?? null) === self::TITLE_ORGANIZATION) {
			$data['first_name'] = $data['first_name'] ?? '';
			$data['last_name'] = $data['last_name'] ?? '';
		}
	}
	
	
	public function validationDefault(Validator $validator) : Validator {
		$isOrganization = function($context) {
			return ($context['data']['title'] ?? null) === self::TITLE_ORGANIZATION;
		};
		
		$isNotOrganization = function($context) use ($isOrganization) {
			return !$isOrganization($context);
		};
		
		$validator
			// ->notBlank('first_name')
			// For organizations the name is that of an (optional) contact person.
			// Note: a conditional notBlank() alone is not enough. Without allowEmpty*() the
			// Validator rejects an empty value before any rule runs (with the notBlank message).
			// beforeMarshal() sets last_name = '' for organizations and organization = null otherwise.
			->allowEmptyString('last_name', null, $isOrganization)
			->notBlank('last_name', null, $isNotOrganization)
			->notBlank('city')
			->notBlank('country_id', __('You must select a country'))
			
			->requirePresence('organization', $isOrganization, __d('user', 'Please enter the name of the organization'))
			->allowEmptyString('organization', null, $isNotOrganization)
			->notBlank('organization', __d('user', 'Please enter the name of the organization'), $isOrganization)
			->maxLength('organization', 128)
			
			->allowEmptyString('vat')
			->maxLength('vat', 32)
			->regex('vat', '/^[A-Za-z0-9 .\-]+$/', __d('user', 'The VAT number may only contain letters and digits'))
			
			->allowEmptyString('customer_reference')
			->maxLength('customer_reference', 64)
		;
				
		return $validator;
	}
}
?>
