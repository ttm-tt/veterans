<?php 
	use Shop\Model\Table\OrderAddressesTable;

	if ($address === null) 
		return;
	
	// Some fields are needed because they are concatenated and must exist
	$tmp  = (is_object($address) ? $address->toArray() : $address) + [
		'title' => null,
		'first_name' => '',
		'last_name' => '&nbsp;',
		'zip_code' => '',
		'city' => '&nbsp;',
		'country_id' => null
	];
	
	$isOrganization = $tmp['title'] === OrderAddressesTable::TITLE_ORGANIZATION;
	
	$titles = [
		'Mr' => __d('user', 'Mr'),
		'Mrs' => __d('user', 'Mrs'),
		'Prv' => __d('user', 'Private'),
		OrderAddressesTable::TITLE_ORGANIZATION => __d('user', 'Organization'),
	];
	
	$name = trim($tmp['first_name'] . ' ' . $tmp['last_name']);
?>	
<dl>
	<dt><?php echo __d('user', 'Title');?></dt>
	<dd><?php echo $titles[$tmp['title']] ?? $tmp['title'] ?? '&nbsp;';?></dd>
	<?php if ($isOrganization) : ?>
	<dt><?php echo __d('user', 'Organization');?></dt>
	<dd><?php echo h($tmp['organization'] ?? '') ?: '&nbsp;';?></dd>
	<?php if (!empty($tmp['vat'])) : ?>
	<dt><?php echo __d('user', 'VAT number');?></dt>
	<dd><?php echo h($tmp['vat']);?></dd>
	<?php endif; ?>
	<?php if (!empty($tmp['customer_reference'])) : ?>
	<dt><?php echo __d('user', 'Your reference');?></dt>
	<dd><?php echo h($tmp['customer_reference']);?></dd>
	<?php endif; ?>
	<dt><?php echo __d('user', 'Contact person');?></dt>
	<dd><?php echo $name !== '' ? $name : '&nbsp;';?></dd>
	<?php else : ?>
	<dt><?php echo __d('user', 'Name');?></dt>
	<dd><?php echo $tmp['first_name'] . ' ' . $tmp['last_name'];?></dd>
	<?php endif; ?>
	<dt><?php echo __d('user', 'Street');?></dt>
	<dd><?php echo $tmp['street'] ?? '&nbsp;';?></dd>
	<dt><?php echo __d('user', 'City');?></dt>
	<dd><?php echo $tmp['zip_code'] . ' ' . $tmp['city'];?></dd>
	<dt><?php echo __d('user', 'Country');?></dt>
	<dd><?php echo $countries[$tmp['country_id']] ?? '&nbsp;';?></dd>
	<dt></dt>
	<dd><?php echo $tmp['footer'] ?? '&nbsp;';?></dd>
	<dt><?php echo __d('user', 'Email');?></dt>
	<dd><?php echo $tmp['email'] ?? '&nbsp;';?></dd>
	<dt><?php echo __d('user', 'Phone');?></dt>
	<dd><?php echo $tmp['phone'] ?? '&nbsp;';?></dd>
</dl>
