<?php /* Copyright (c) 2020 Christoph Theis */ ?>
<?php
use App\Model\Table\GroupsTable;
use App\Model\Table\RegistrationsTable;
use App\Model\Table\TypesTable;

use Cake\Routing\Router;
use Cake\Utility\Hash;
?>

<?php $participant = $registration['participant']; ?>
<?php
	$this->Html->scriptStart(array('block' => true));
?>

function onChange(url, callback) {
	$.post(
		url, 
		$('form').serialize(), 
		function(data) {callback(data);},
		'json'
	);		
}

function onChangeDouble(data) {
	var options = '<option value="">' + <?php echo '"' . __d('user', 'Partner wanted') . '"' ?> + '</option>';

	$.each(data, function(i, s) {
		var id = s.id;
		var value = s.display_name;
		options += '<option value="' + id + '"';
		<?php if (!empty($registration['participant']['double_partner_id'])) { ?>
		if (id == <?php echo $registration['participant']['double_partner_id'] ?>)
			options += ' selected="selected"';
		<?php } ?>
		options += '>' + value + '</option>';
	});

	$('#participant-double-partner-id').html(options);
	$('#participant-double-partner-id').parent().css('display', $('#participant-double-id').val() ? 'flex' : 'none');
}


function onChangeMixed(data) {
	var options = '<option value="">' + <?php echo '"' . __d('user', 'Partner wanted') . '"' ?> + '</option>';

	$.each(data, function(i, s) {
		var id = s.id;
		var value = s.display_name;
		options += '<option value="' + id + '"'
		<?php if (!empty($registration['participant']['mixed_partner_id'])) { ?>
		if (id == <?php echo $registration['participant']['mixed_partner_id'] ?>)
			options += ' selected="selected"';
		<?php } ?>
		options += '>' + value + '</option>';
	});

	$('#participant-mixed-partner-id').html(options);
	$('#participant-mixed-partner-id').parent().css('display', $('#participant-mixed-id').val() ? 'flex' : 'none');
}

$(document).ready(function() {
	// Show / hide para settings
	$('select#person-ptt-class').parent().hide();
	$('select#perspn-wchw').parent().hide();
	
	$('input#person-is-para').change(function() {
		if (this.checked) {
			$('select#person-ptt-class').parent().show();
			$('input#person-ptt-nonpara').parent().show();
		} else {
			$('select#person-ptt-class').parent().hide();
			$('select#person-wchc').parent().hide();
			$('input#person-ptt-nonpara').parent().hide();
		}
	});
	
	$('select#person-ptt-class').change(function() {
		if (!$('input#person-is-para').is(':checked')) {
			$('select#person-wchc').parent().hide();
		} else if (this.value > 5) {
			$('select#person-wchc').parent().hide();
		} else {
			$('select#person-wchc').parent().show();
		}
	});
	
	$('input#person-is-para').trigger('change');
	$('select#person-ptt-class').trigger('change');
});
	
function camelizeName(name) {
	name = name.trim();
	if (name === name.toUpperCase() || name === name.toLowerCase()) {
		name = name.replace(/\w+/g, function(txt){
			return txt.charAt(0).toUpperCase() + txt.substr(1).toLowerCase();
		});
	}
	
	// Special cases
	// TODO
	return name;
}

function _setHint(input, hint) {
	$.each(input, function(index, value) {
		if ($(value).val().length == 0) {
			$(value).val(hint);
			$(value).addClass('hint');
		}
	});

	input.focus(function() {
		if ($(this).hasClass('hint')) {
			$(this).removeClass('hint');
			$(this).val('');
		}
	});

	input.blur(function() {
		if ($(this).val().length == 0) {
			$(this).val(hint);
			$(this).addClass('hint');
		}
	});
}

$(document).ready(function() {
   _setHint($('#person-phone'), 'e.g. +4366412345678');

	// On submit clear the hint
	$('form').submit(function() {
		$('input.hint').val('');
		
		$('#person-phone').val($('#person-phone').val().replace('/ /g', ""));
		
		return true;
	});
	
	// Article units of the order (div.item-unit, one per item):
	// - assigned:   uncheck  -> unassigned
	// - unassigned: check    -> assigned
	// - other:      display only
	// - deleted:    check    -> back to where it came from (data-target)
	// - trash icon (root, INVO only) -> deleted
	// On submit each unit whose box changed is sent as Units[i][oa] / Units[i][box].
	var boxes = {
		assigned:   $('fieldset#items-assigned'),
		unassigned: $('fieldset#items-unassigned'),
		other:      $('fieldset#items-other'),
		deleted:    $('fieldset#items-deleted')
	};
	
	function placeUnit(unit, box) {
		unit.attr('data-box', box);
		
		var cb = unit.find('input[type="checkbox"]');
		cb.prop('checked', box === 'assigned' || box === 'other');
		cb.toggleClass('readonly', box === 'other');
		
		unit.find('a.item-delete').toggle(box !== 'deleted');
		
		if (boxes[box] && boxes[box].length) {
			var from = unit.closest('fieldset');

			boxes[box].append(unit);

			// Show the box, if it was hidden because it was empty
			boxes[box].show();

			// Hide the box the unit came from, if it is empty now
			if (from.length && !from.is(boxes[box]) && from.find('div.item-unit').length === 0)
				from.hide();
		}
	}
	
	$('div.item-unit').each(function() {
		placeUnit($(this), $(this).attr('data-box'));
	});
	
	$(document).on('click', 'div.item-unit input[type="checkbox"]', function() {
		var unit = $(this).closest('div.item-unit');
		var box = unit.attr('data-box');
		
		if (box === 'other')
			return false;
		
		if (box === 'assigned' && !this.checked)
			placeUnit(unit, 'unassigned');
		else if (box === 'unassigned' && this.checked)
			placeUnit(unit, 'assigned');
		else if (box === 'deleted' && this.checked)
			placeUnit(unit, unit.attr('data-target'));
	});
	
	$(document).on('click', 'div.item-unit a.item-delete', function(e) {
		e.preventDefault();
		
		var unit = $(this).closest('div.item-unit');
		
		// Restoring brings it back to where it is now
		unit.attr('data-target', unit.attr('data-box'));
		placeUnit(unit, 'deleted');
	});
	
	$('form').submit(function() {
		var form = $(this);
		var i = 0;
		
		form.find('input.unit-change').remove();
		
		$('div.item-unit').each(function() {
			var unit = $(this);
			if (unit.attr('data-box') === unit.attr('data-initial'))
				return;
			
			form.append($('<input type="hidden" class="unit-change">')
				.attr('name', 'Units[' + i + '][oa]').val(unit.attr('data-oa')));
			form.append($('<input type="hidden" class="unit-change">')
				.attr('name', 'Units[' + i + '][box]').val(unit.attr('data-box')));
			i++;
		});
	});
});

<?php
	$this->Html->scriptEnd();
?>
	

<?php
	$isParticipant = $current_user['group_id'] == GroupsTable::getParticipantId();
	$isTourOperator = $current_user['group_id'] == GroupsTable::getTourOperatorId();
	$mayChangeDOB = 
		!$isParticipant &&
		empty($registration['participant']['double_partner_id']) &&
		empty($registration['participant']['mixed_partner_id'])
	;
?>

<div class="registrations form">
<?php echo $this->Form->create($registration);?>
	<fieldset>
 		<legend><?php echo __d('user', 'Edit Registration'); ?></legend>
	<?php
		echo $this->Form->control('id', array('type' => 'hidden'));
		echo $this->Form->control('tournament_id', array('type' => 'hidden'));

		echo $this->Form->control('person.id', array('type' => 'hidden'));
		echo $this->Form->control('person.user_id', array('type' => 'hidden'));
		// echo $this->Form->control('person.sex', array('type' => 'hidden'));
		// echo $this->Form->control('person.dob', array('type' => 'hidden'));

		echo $this->Form->control('participant.id', array('type' => 'hidden'));

		echo $this->Form->control('participant.cancelled', array('type' => 'hidden'));
		echo $this->Form->control('participant.team_cancelled', array('type' => 'hidden'));

		if ($isParticipant) {
			echo $this->Form->control('person.display_name', array(
				'label' => __d('user', 'Person'), 
				'readonly' => 'readonly'
			));

			echo $this->Form->control('person.first_name', array('type' => 'hidden'));
			echo $this->Form->control('person.last_name', array('type' => 'hidden'));
			echo $this->Form->control('person.nation_id', array('type' => 'hidden'));
		} else {
			// $hasRootPrivileges || $isTourOperator
			echo $this->Form->control('person.display_name', array('type' => 'hidden'));
			echo $this->Form->control('person.first_name', array(
				'label' => __d('user', 'Given Name'), 
				'onBlur' => 'this.value = camelizeName(this.value);'
			));

			echo $this->Form->control('person.last_name', array(
				'label' => __d('user', 'Family Name'), 
				'onBlur' => 'this.value = $.trim(this.value.toUpperCase());'
			));	
			
			echo $this->Form->control('person.nation_id', array(
				'label' => __d('user', 'Association'),
				'options' => $nations,
				'empty' => false
			));
		}
			
		if ($registration['type_id'] == TypesTable::getPlayerId()) {
			// Players may not be changed to something else.
			// That simplifies dealing with changed partners
			echo $this->Form->control('type_id', array('type' => 'hidden'));
			echo $this->Form->control('type.description', array('label' => __d('user', 'Type'), 'readonly' => 'readonly'));
		} else if (false && $this->request->getSession()->check('Types.id') && $registration['type_id'] == $this->request->getSession()->read('Types.id')) {
			// If there is a filter for a type (e.g. media officer) don't change it.
			echo $this->Form->control('type_id', array('type' => 'hidden'));
			echo $this->Form->control('type.description', array('label' => __d('user', 'Type'), 'readonly' => 'readonly'));
		} else if (count($types) <= 1) {
			// If there are no types to choose from
			echo $this->Form->control('type_id', array('type' => 'hidden'));
			echo $this->Form->control('type.description', array('label' => __('Function'), 'readonly' => 'readonly'));
		} else {
			// Let the user select the type
			echo $this->Form->control('type_id', array(
				'label' => __d('user', 'Type'),
				'onchange' => 
					'$(this).val() == ' . TypesTable::getPlayerId() . '? ' .
					'$("#participant").show() : $("#participant").hide(); '
			));
		}

		// Sex
		if ($registration['type_id'] != TypesTable::getPlayerId()) {
			echo $this->Form->control('person.sex', array(
				'type' => 'select', 
				'empty' => false,
				'options' =>array('M' => __d('user', 'Man'), 'F' => __d('user', 'Woman'))
			));						
		} else {
			echo $this->Form->control('person.sex', array('type' => 'hidden'));
			echo $this->Form->control('person.sex', array(
				'type' => 'select', 
				'empty' => __d('user', 'Select gender'),
				'options' =>array('M' => __d('user', 'Man'), 'F' => __d('user', 'Woman')),
				'readonly' => true,
				'id' => false
			));
		}
		
		// DOB
		if ($registration['type_id'] != TypesTable::getPlayerId()) {
			echo $this->Form->control('person.dob', array('type' => 'hidden'));			
		} else if (!$mayChangeDOB) {
			echo $this->Form->control('person.dob', array('type' => 'hidden'));
			echo $this->Form->control('person.dob', array(
				'name' => false,
				'type' => 'text',
				'label' => __d('user', 'Date Born'),
				'readonly' => true,
				// 'value' => $registration['person']['dob']
			));
		} else {
			echo $this->Form->control('person.dob', array(
				'type' => 'date',
				'dateFormat' => 'YMD',
				'separator' => '<span>-</span>',
				'empty' => [
					'year' => __('Year'), 
					'month' => __('Month'), 
					'day' => __('Day')
				],
				'required' => 'required',
				'label' => __('Date Born'),
				'maxYear' => date('Y'),
				'minYear' => date('Y') - 120
			));		
		}

		// PTT
		if (!empty($havePara) || $registration['person']['is_para']) {
			echo $this->Form->control('person.is_para', array(
				'label' => __('Paralympic athlete'),
				'type' => 'checkbox'
			));

			echo $this->Form->control('person.ptt_class', array(
				'label' => 'ITTF paralympic classification', 
				'type' => 'select',
				'options' => 
					[0 => __('Select your ITTF paralympic classification')] +
					[-1 => __('Need ITTF paralympic classification')] +
					Hash::combine(range(1, 10), '{n}', '{n}'),
				'empty' => false,
			));

if (false) {
			echo $this->Form->control('person.wchc', array(
				'label' => __('Wheelchair Required'),
				'type' => 'select',
				'options' => [
					0 => __('Wheel chair not required'),
					1 => __('Wheel chair completely'),
					2 => __('Wheel chair ramp')
				],
				'empty' => false // __('Select when a wheel chair is required')
			));
} else {
			
			echo $this->Form->control('person.wchc', array(
				'type' => 'hidden',
				'value' => 0
			));
}

			echo $this->Form->control('participant.ptt_nonpara', array(
				'type' => 'checkbox',
				'label' => __('Want to participate in able-bodied singles'),
			));
		}

		echo '<div id="participant" style="' . ($registration['type_id'] == TypesTable::getPlayerId() ? 'display:block;' : 'display:none;') . '">';
			if ($hasRootPrivileges)
				echo $this->Form->control('participant.start_no', array('empty' => true));

			echo '<div id="ParticipantSingle" style="padding:0;' . (count($competitions['singles']) ? 'display:block' : 'display:none') . '">';
				if ($isParticipant) {
					echo $this->Form->control('participant.single_id', array(
						'type' => 'hidden'
					));
					echo $this->Form->control('participant.single.description', array(
						'required' => false,
						'readonly' => 'readonly', 
						'label' => __d('user', 'Single')
					));
				} else {
					echo $this->Form->control('participant.single_id', array(
						'div' => 'singles', 
						'empty' => __d('user', 'Not Playing Singles'),
						'options' => $competitions['singles']
					));
				}
			echo '</div>';

			$style = 'display:block';
			if (count($competitions['doubles']) == 0)
				$style = 'display:none';
			else if ($isParticipant && empty($registration['participant']['double_id']))
				$style = 'display:none';
			else if ($isParticipant && $registration['participant']['double_cancelled'] != 0)
				$style = 'display:none';
			
			echo '<div id="ParticipantDouble" style="padding:0;' . $style . '">';
				echo $this->Form->control('participant.double.description', array(
					'required' => false,
					'readonly' => 'readonly', 
					'label' => __d('user', 'Double')
				));

				echo $this->Form->control('participant.double_id', array(
					'div' => 'doubles', 
					'empty' => $isParticipant ? false : __d('user', 'Not Playing Doubles'),
					'options' => $competitions['doubles'],
					'label' => __d('user', 'Double Partner Category'),
					'onchange' => 'onChange("' . Router::url(['action' => 'onChangeDouble'], true) . '", onChangeDouble);'
				));

				if ( !$hasRootPrivileges && $tournament['modify_before'] < date('Y-m-d') && 
					 RegistrationsTable::isDoublePartnerConfirmed($registration)) {
					echo $this->Form->control('participant.double_partner_id', array('div' => false, 'type' => 'hidden'));
					echo $this->Form->control('participant.double_partner.person.display_name', array(
						'div' => array('id' => 'ParticipantDoublePartner'),
						'readonly' => 'readonly',
						'label' => __d('user', 'Double Partner')
					));
				} else {
					echo $this->Form->control('participant.double_partner_id', array(
						'div' => array(
							'id' => 'ParticipantDoublePartner', 
							'style' => (empty($registration['participant']['double_id']) ? '"display:none"' : '"display:block"')
						), 
						'empty' => __d('user', 'Partner wanted'), 
						'options' => $double_partner
					));
				}
				if ($hasRootPrivileges) {
					echo $this->Form->control('participant.double_partner_confirmed', array(
						'type' => 'checkbox',
						'label' => __d('user', 'Partner confirmed')
					));
				}
			echo '</div>';

			$style = 'display:block';
			if (count($competitions['mixed']) == 0)
				$style = 'display:none';
			else if ($isParticipant && empty($registration['participant']['mixed_id']))
				$style = 'display:none';
			else if ($isParticipant && $registration['participant']['mixed_cancelled'] != 0)
				$style = 'display:none';
			
			echo '<div id="ParticipantMixed" style="padding:0;' . $style . '">';
					echo $this->Form->control('participant.mixed.description', array('readonly' => 'readonly', 'label' => __d('user', 'Mixed')));

				echo $this->Form->control('participant.mixed_id', array(
					'div' => 'mixed', 
					'empty' => $isParticipant ? false : __d('user', 'Not Playing Mixed'),
					'options' => $competitions['mixed'],
					'label' => __d('user', 'Mixed Partner Category'),
					'onchange' => 'onChange("' . Router::url(['action' => 'onChangeMixed'], true) . '", onChangeMixed);'
				));

				if (!$hasRootPrivileges && $tournament['modify_before'] < date('Y-m-d') && 
						RegistrationsTable::isMixedPartnerConfirmed($registration)) {
					echo $this->Form->control('participant.mixed_partner_id', array('div' => false, 'type' => 'hidden'));
					echo $this->Form->control('participant.mixed_partner.person.display_name', array(
						'div' => array('id' => 'ParticipantMixedPartner'),
						'readonly' => 'readonly',
						'label' => __d('user', 'Mixed Partner')
					));
				} else {
					echo $this->Form->control('participant.mixed_partner_id', array(
						'div' => array(
							'id' => 'ParticipantMixedPartner', 
							'style' => (empty($registration['participant']['mixed_id']) ? '"display:none"' : '"display:block"')
						), 
						'empty' => __d('user', 'Partner wanted'), 
						'options' => $mixed_partner
					));
				}
				if ($hasRootPrivileges) {
					echo $this->Form->control('participant.mixed_partner_confirmed', array(
						'type' => 'checkbox',
						'label' => __d('user', 'Partner confirmed')
					));
				}
			echo '</div>';

			echo '<div id="ParticipantTeam" style=' . (count($competitions['teams']) ? '"display:block"' : '"display:none"') . '>';
				echo $this->Form->control('participant.team_id', array(
					'div' => 'teams', 
					'empty' => $isParticipant ? false : __d('user', 'Not Playing Teams'),
					'options' => $competitions['teams']
				));
			echo '</div>';
			
			echo $this->Form->control('person.email', array(
				'label' => __d('user', 'Email')
			));
			
			echo $this->Form->control('person.phone', array(
				'label' => __d('user', 'Phone')
			));
			
		echo '</div>';
		
		if ($hasRootPrivileges) {
			echo $this->Form->control('comment', array(
				'type' => 'textarea',				
			));
		} else {
			echo $this->Form->control('comment', ['type' => 'hidden']);
		}
	?>
	</fieldset>
	
	<?php if (!$isParticipant) { ?>
	<?php
		// The articles of the current order, one entry per item (unit), in four
		// boxes. Articles which are not in the order don't show up at all,
		// new articles are not added when editing (OrderUpdate::$allowNewArticles).
		// - assigned:   personal articles of this person, from all orders
		// - unassigned: personal articles without person, which may be assigned
		//               to this person (type_names)
		// - other:      non-personal articles (and personal ones of other people)
		// - deleted:    cancelled articles (root and INVO only)
		// The boxes are changed by JS, changes are sent as "Units" on submit.
		$this->loadHelper('Shop.OrderArticle');
		$this->OrderArticle->prepare($orderRows ?? []);
		
		$pid = $registration['person']['id'];
		$canDelete = $hasRootPrivileges && ($orderStatus ?? null) === 'INVO';
		
		$units = [];
		$i = 0;
		
		foreach ($orderRows ?? [] as $oa) {
			$article = $oa->article;
			$mine = $article->personal && $oa->person_id == $pid;
			$open = $article->personal && empty($oa->person_id) && $article->allowsType($personType ?? null);
			
			// Box where it belongs to if not cancelled
			if ($mine)
				$target = 'assigned';
			else if ($open)
				$target = 'unassigned';
			else if ($article->personal && empty($oa->person_id))
				$target = null;		// not allowed for this person
			else
				$target = 'other';
			
			if (!empty($oa->cancelled)) {
				if (!$canDelete)
					continue;
				$box = 'deleted';
			} else {
				if ($target === null)
					continue;
				$box = $target;
			}
			
			// Assigned / unassigned: the person is clear from the box
			$label = ($box === 'assigned' || $box === 'unassigned') ?
					$oa->description :
					$this->OrderArticle->description($oa);

			// Personal article from another order (see OrderUpdate::_getPersonRows()):
			// show the order, it can only be unassigned, not deleted
			$foreignOrder = $oa->foreign_order ?? null;
			if ($foreignOrder !== null)
				$label .= ' (' . h($foreignOrder) . ')';

			for ($q = 0; $q < $oa->quantity; ++$q) {
				$cbId = 'unit-' . $i++;
				
				// Same grid as the other form fields (config/templates.php):
				// label on the left, then a cell as wide as the text fields
				// with the checkbox and the trash icon (see onlineentries.css).
				// The checkbox has no name, it is not part of the form (see JS).
				// Label: description as stored / from OrderArticleHelper, which
				// escapes the person name already.
				$html = '<div class="grid-x grid-margin-x input checkbox item-unit" ' .
						'data-oa="' . $oa->id . '" ' .
						'data-box="' . $box . '" ' .
						'data-initial="' . $box . '" ' .
						'data-target="' . ($target ?? 'other') . '">';
				$html .= '<label class="cell small-12 medium-3 middle" for="' . $cbId . '">' . $label . '</label>';
				$html .= '<div class="cell small-12 medium-9 large-6 item-unit-control">';
				$html .= '<input type="checkbox" id="' . $cbId . '"' . 
						(($box === 'assigned' || $box === 'other') ? ' checked="checked"' : '') . '>';
				
				// Trash icon (if allowed), right aligned
				if ($canDelete && $foreignOrder === null)
					$html .= '<a href="#" class="item-delete" title="' . h(__('Delete')) . '">&#128465;</a>';
				
				$html .= '</div></div>';
				
				$units[$box][] = $html;
			}
		}
		
		// JS adds the changed units as hidden fields Units[i][oa] / Units[i][box]
		$this->Form->unlockField('Units');
		
		// Empty boxes are hidden, but stay in the page, so JS can show them
		// again when a unit is moved there (e.g. restored).
		$hidden = ' style="display: none;"';
		$hideAssigned = empty($units['assigned']);
		$hideUnassigned = empty($units['unassigned']);
		$hideOther = empty($units['other']);
	?>
	<fieldset id="items-assigned"<?= $hideAssigned ? $hidden : '' ?>>
		<legend><?php echo __d('user', 'Personalized Items (assigned)');?></legend>
		<?= implode('', $units['assigned'] ?? []) ?>
	</fieldset>
	<?php if (!empty($foreignUnassigned)) { ?>
	<fieldset id="items-foreign">
		<legend><?php echo __d('user', 'Personalized Items (from other orders)');?></legend>
		<?php
			// One unassigned unit of the selected order is assigned (split off)
			foreach ($foreignUnassigned as $aid => $fu) {
				echo $this->Form->control('AssignFrom.' . $aid, [
					'type' => 'select',
					'label' => h($fu['article']->name),
					'options' => $fu['orders'],
					'empty' => __d('user', '(none)'),
					'value' => ''
				]);
			}
		?>
	</fieldset>
	<?php } ?>
	<fieldset id="items-unassigned"<?= $hideUnassigned ? $hidden : '' ?>>
		<legend><?php echo __d('user', 'Personalized Items (unassigned)');?></legend>
		<?= implode('', $units['unassigned'] ?? []) ?>
	</fieldset>
	<fieldset id="items-other"<?= $hideOther ? $hidden : '' ?>>
		<legend><?php echo __d('user', 'Other Items');?></legend>
		<?= implode('', $units['other'] ?? []) ?>
	</fieldset>
	<?php if ($canDelete) { ?>
	<fieldset id="items-deleted"<?= empty($units['deleted']) ? $hidden : '' ?>>
		<legend><?php echo __d('user', 'Deleted Items');?></legend>
		<?= implode('', $units['deleted'] ?? []) ?>
	</fieldset>
	<?php } ?>
	<?php } ?>
<?php 
	echo $this->element('savecancel');
	echo $this->Form->end();
?>
</div>

<?php $this->start('action'); ?>
	<ul>
		<?php 
			if ($Acl->check($current_user, 'Registrations/index'))
				echo '<li>' . $this->Html->link(__d('user', 'List Registrations'), array('action' => 'index')) . '</li>';

			if ($Acl->check($current_user, 'Registrations/list_partner_wanted'))
				echo '<li>' . $this->Html->link(__d('user', 'List Partner Wanted'), array('action' => 'list_partner_wanted')) . '</li>';
		?>
	</ul>
<?php $this->end(); ?>
