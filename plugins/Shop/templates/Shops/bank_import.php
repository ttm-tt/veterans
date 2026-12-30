<div class="orders form">
	<?php echo $this->Form->create(null, array('url' => array('action' => 'bank_import'), 'type' => 'file')); ?>
	<fieldset>
 		<legend><?php echo __('Import Bank Statement'); ?></legend>
		<p><?php echo __('Orders are set to paid if the invoice number is found and the amount matches exactly. All other bookings are only listed and must be checked manually.'); ?></p>
	<?php
		echo $this->Form->control('File', array(
			'type' => 'file',
			'label' => __('File'),
			'required' => true
		));
	?>
	</fieldset>
	<?php
		echo $this->element('savecancel', array('save' => __('Import')));
		echo $this->Form->end();
	?>
</div>

<?php $this->start('action'); ?>
	<ul>
		<li><?php echo $this->Html->link(__('List Orders'), array('controller' => 'orders', 'action' => 'index'));?></li>
	</ul>
<?php $this->end(); ?>
