<?php /* Copyright (c) 2026 Christoph Theis */ ?>
<div class="registration form">
<?php echo $this->Form->create(null, array('onsubmit' => 'return confirm("Enter all players with XDBL into mixed?");'));?>
	<fieldset>
		<legend><?php echo __('Enter Players with XDBL into Mixed'); ?></legend>
		<p>
			<?php
				echo __(
					'All players with a not cancelled XDBL in a paid or invoiced order ' .
					'are entered into the mixed of their age category. ' .
					'Players who are or were in mixed are not changed. ' .
					'No mails are sent.'
				);
			?>
		</p>
	</fieldset>

	<?php
		echo $this->element('savecancel', array('save' => __('Enter into Mixed')));
	?>
<?php
	echo $this->Form->end();
?>
</div>

<?php $this->start('action'); ?>
	<ul>
		<li><?php echo $this->Html->link(__('List Registrations'), array('action' => 'index'));?></li>
	</ul>
<?php $this->end(); ?>
