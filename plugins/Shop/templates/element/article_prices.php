<?php
/**
 * Editable table of article prices, used by Articles/add and Articles/edit.
 * Shows all existing prices plus one empty row to add a new price.
 *
 * @var \Shop\Model\Entity\Article $article
 */

// When start or price in the last (empty) row gets a value, append a new
// empty row, so several prices can be entered without saving in between.
$this->Html->scriptStart(['block' => true]);
?>
$(function() {
	$('#article-prices-table tbody').on('change input', 'tr:last-child input', function() {
		var $row = $(this).closest('tr');

		// Same criterion as in the controller: start or price filled
		var filled = $row.find('input').filter(function() {
			return /\[(start|price)\]$/.test(this.name) && this.value !== '';
		}).length > 0;

		if (!filled)
			return;

		// Rows are numbered from 0, so the next index is the number of rows
		var idx = $row.parent().children('tr').length;
		var $new = $row.clone();

		$new.find('input').each(function() {
			this.name = this.name.replace(/article_prices\[\d+\]/, 'article_prices[' + idx + ']');
			if (this.id)
				this.id = this.id.replace(/article-prices-\d+-/, 'article-prices-' + idx + '-');
			this.value = '';
		});

		$row.after($new);
	});
});
<?php
$this->Html->scriptEnd();
?>
<table id="article-prices-table" class="unstripped">
	<thead>
		<tr>
			<th></th>
			<th><?=__('Start')?></th>
			<th><?=__('Price')?></th>
			<th><?=__('Description')?></th>
		</tr>
	</thead>
	<tbody>
	<?php
	// article_prices is null for a new article
	$count = count($article->article_prices ?? []);
	$this->Form->templater()->push();
	$this->Form->setTemplates([
		'input' => '<input class="cell small-12 medium-12 large-12" type="{{type}}" name="{{name}}"{{attrs}}/>',
	]);
	for ($idx = 0; $idx < $count + 1; ++$idx) {
		echo '<tr>';
		echo '<td>';
		echo $this->Form->control('article_prices.' . $idx . '.id', [
			'type' => 'hidden'
		]);
		echo '</td>';
		echo '<td>';
		echo $this->Form->control('article_prices.' . $idx . '.start', [
			'div' => false,
			'empty' => true,
			'label' => false
		]);
		echo '</td>';
		echo '<td>';
		echo $this->Form->control('article_prices.' . $idx . '.price', [
			'div' => false,
			'label' => false
		]);
		echo '</td>';
		echo '<td>';
		echo $this->Form->control('article_prices.' . $idx . '.description', [
			'div' => false,
			'empty' => true,
			'label' => false
		]);
		echo '</td>';
		echo '</tr>';
	}

	$this->Form->templater()->pop();
	?>
	</tbody>
</table>
