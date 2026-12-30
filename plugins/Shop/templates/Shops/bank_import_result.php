<?php
use Shop\BankImport\PaymentMatcher;

$reasons = [
	PaymentMatcher::REASON_BATCH_BOOKING => __('Batch booking, cannot be assigned'),
	PaymentMatcher::REASON_NO_REFERENCE => __('No invoice number found'),
	PaymentMatcher::REASON_MULTIPLE_INVOICES => __('More than one invoice number found'),
	PaymentMatcher::REASON_WRONG_CURRENCY => __('Wrong currency'),
	PaymentMatcher::REASON_AMOUNT_MISMATCH => __('Amount does not match'),
	PaymentMatcher::REASON_ALREADY_PAID => __('Order is already paid'),
	PaymentMatcher::REASON_INVALID_STATUS => __('Invalid order status'),
	'ERROR' => __('Could not update order'),
];
?>
<div class="orders index">
	<h2><?php echo __('Bank Statement Import'); ?></h2>
	<p>
		<?php echo h($format); ?>:
		<?php echo __('{0} paid, {1} to check, {2} skipped', 
				$count[PaymentMatcher::RESULT_OK], $count[PaymentMatcher::RESULT_NOK], $count[PaymentMatcher::RESULT_SKIP]); ?>
	</p>
	<table>
		<tr>
			<th><?php echo __('Booking Date'); ?></th>
			<th class="number"><?php echo __('Amount'); ?></th>
			<th><?php echo __('Currency'); ?></th>
			<th><?php echo __('Name'); ?></th>
			<th><?php echo __('IBAN'); ?></th>
			<th><?php echo __('Text'); ?></th>
			<th><?php echo __('Invoice'); ?></th>
			<th class="number"><?php echo __('Outstanding'); ?></th>
			<th><?php echo __('Status'); ?></th>
			<th><?php echo __('Result'); ?></th>
			<th><?php echo __('Reason'); ?></th>
		</tr>
		<?php foreach ($results as $r) : ?>
		<?php 
			$entry = $r['entry']; 
			$order = $r['order']; 
		?>
		<tr class="<?php echo 'bank-import-' . strtolower($r['result']); ?>">
			<td><?php echo h($entry['booking_date']); ?></td>
			<td class="number"><?php echo h($entry['amount']); ?></td>
			<td><?php echo h($entry['currency']); ?></td>
			<td><?php echo h($entry['name']); ?></td>
			<td><?php echo h($entry['iban']); ?></td>
			<td><?php echo h($entry['text']); ?></td>
			<td><?php 
				if ($order)
					echo $this->Html->link($order->invoice, array('controller' => 'orders', 'action' => 'view', $order->id));
			?></td>
			<td class="number"><?php 
				// Outstanding before the import, the entity is not changed by the import
				if ($order)
					echo h(number_format($order->outstanding, 2, '.', ''));
			?></td>
			<td><?php 
				echo h($r['status_before']);
				if ($r['status_after'] !== $r['status_before'])
					echo ' &rarr; ' . h($r['status_after']);
			?></td>
			<td><?php echo h($r['result']); ?></td>
			<td><?php echo h($r['reason'] === null ? '' : ($reasons[$r['reason']] ?? $r['reason'])); ?></td>
		</tr>
		<?php endforeach; ?>
	</table>
</div>

<?php $this->start('action'); ?>
	<ul>
		<li><?php echo $this->Html->link(__('Download Result'), array('action' => 'bank_import_download.csv'));?></li>
		<li><?php echo $this->Html->link(__('Import Bank Statement'), array('action' => 'bank_import'));?></li>
		<li><?php echo $this->Html->link(__('List Orders'), array('controller' => 'orders', 'action' => 'index'));?></li>
	</ul>
<?php $this->end(); ?>
