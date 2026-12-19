/**
 * Column chooser for HTML tables (purely client side, no server requests).
 *
 * Usage:
 *   <table id="orders-table" data-column-chooser="shop.orders">
 *     <tr>
 *       <th data-col="invoice">Invoice</th>
 *       <th data-col="email" data-col-hidden>Email</th>   <!-- hidden by default -->
 *       <th class="actions">Actions</th>                   <!-- no data-col: always visible -->
 *     </tr>
 *     <tr>
 *       <td data-col="invoice">...</td>
 *       <td data-col="email">...</td>
 *       <td class="actions">...</td>
 *     </tr>
 *   </table>
 *
 * Right-clicking a header cell opens a popup listing all columns.
 * The selection is stored in localStorage per table (value of data-column-chooser).
 *
 * Optional attributes on <table> for labels (i18n):
 *   data-label-all="Show all"  data-label-reset="Reset"  data-label-hint="Right click to choose columns"
 * Optional attribute on <th>: data-col-label="..." (if the header text is not suitable)
 */
(function () {
	'use strict';

	const STORAGE_PREFIX = 'columnChooser.';
	let openMenu = null;
	let tableCounter = 0;

	function injectBaseStyle() {
		if (document.getElementById('column-chooser-style'))
			return;

		const style = document.createElement('style');
		style.id = 'column-chooser-style';
		style.textContent =
			'.column-chooser-menu{position:absolute;z-index:10000;background:#fff;color:#000;' +
				'border:1px solid #999;box-shadow:2px 2px 6px rgba(0,0,0,.25);padding:4px 0;' +
				'min-width:160px;font-size:90%;text-align:left;}' +
			// Override global label/input styles of the page (e.g. right-aligned or fixed-width labels)
			'.column-chooser-menu, .column-chooser-menu *{text-align:left !important;}' +
			'.column-chooser-menu label{display:block;float:none;width:auto;padding:2px 12px;margin:0;' +
				'white-space:nowrap;cursor:pointer;font-weight:normal;}' +
			'.column-chooser-menu label:hover,.column-chooser-menu .column-chooser-cmd:hover{background:#e8eef8;}' +
			'.column-chooser-menu input[type="checkbox"]{float:none;width:auto;margin:0 6px 0 0;vertical-align:middle;}' +
			'.column-chooser-menu hr{margin:4px 0;border:0;border-top:1px solid #ccc;}' +
			'.column-chooser-menu .column-chooser-cmd{display:block;padding:2px 12px;cursor:pointer;}' +
			// The "..." header cell opens the chooser with a normal click
			'[data-column-chooser-button]{cursor:pointer;user-select:none;}';
		document.head.appendChild(style);
	}

	function closeMenu() {
		if (openMenu) {
			openMenu.remove();
			openMenu = null;
		}
	}

	class ColumnChooser {
		constructor(table) {
			this.table = table;
			this.storageKey = STORAGE_PREFIX + table.getAttribute('data-column-chooser');

			if (!table.id)
				table.id = 'column-chooser-table-' + (++tableCounter);

			this.columns = Array.from(table.querySelectorAll('th[data-col]')).map(th => ({
				key: th.getAttribute('data-col'),
				label: (th.getAttribute('data-col-label') || th.textContent).trim(),
				defaultVisible: !th.hasAttribute('data-col-hidden')
			}));

			// One <style> element per table: also applies to rows added later
			this.style = document.createElement('style');
			document.head.appendChild(this.style);

			this.visible = this.load();
			this.apply();

			const hint = table.getAttribute('data-label-hint');
			if (hint) {
				table.querySelectorAll('th').forEach(th => {
					if (!th.title)
						th.title = hint;
				});
			}

			table.addEventListener('contextmenu', ev => {
				if (!ev.target.closest('th'))
					return;

				ev.preventDefault();
				this.showMenu(ev.pageX, ev.pageY);
			});

			// Left click on the "..." button cell opens the chooser as well
			table.querySelectorAll('[data-column-chooser-button]').forEach(btn => {
				btn.setAttribute('role', 'button');
				btn.addEventListener('click', ev => {
					ev.preventDefault();
					const rect = btn.getBoundingClientRect();
					this.showMenu(rect.left + window.scrollX, rect.bottom + window.scrollY);
				});
			});
		}

		defaults() {
			const result = {};
			this.columns.forEach(c => result[c.key] = c.defaultVisible);
			return result;
		}

		load() {
			const result = this.defaults();
			try {
				const saved = JSON.parse(localStorage.getItem(this.storageKey) || '{}');
				// Only take known columns; new columns get their default
				this.columns.forEach(c => {
					if (typeof saved[c.key] === 'boolean')
						result[c.key] = saved[c.key];
				});
			} catch (e) {
				// Corrupt entry -> use defaults
			}
			return result;
		}

		save() {
			try {
				localStorage.setItem(this.storageKey, JSON.stringify(this.visible));
			} catch (e) {
				// localStorage not available (e.g. private mode) -> applies to this page only
			}
		}

		apply() {
			const tableSel = '#' + CSS.escape(this.table.id);
			this.style.textContent = this.columns
				.filter(c => !this.visible[c.key])
				.map(c => tableSel + ' [data-col="' + CSS.escape(c.key) + '"]{display:none}')
				.join('\n');
		}

		visibleCount() {
			return this.columns.filter(c => this.visible[c.key]).length;
		}

		setAll(values) {
			this.visible = values;
			this.apply();
			this.save();
		}

		showMenu(pageX, pageY) {
			closeMenu();

			const menu = document.createElement('div');
			menu.className = 'column-chooser-menu';

			this.columns.forEach(c => {
				const label = document.createElement('label');
				const cb = document.createElement('input');
				cb.type = 'checkbox';
				cb.checked = !!this.visible[c.key];
				cb.addEventListener('change', () => {
					// At least one column must remain visible
					if (!cb.checked && this.visibleCount() <= 1) {
						cb.checked = true;
						return;
					}
					this.visible[c.key] = cb.checked;
					this.apply();
					this.save();
				});
				label.appendChild(cb);
				label.appendChild(document.createTextNode(c.label));
				menu.appendChild(label);
			});

			menu.appendChild(document.createElement('hr'));

			const addCommand = (text, action) => {
				const cmd = document.createElement('span');
				cmd.className = 'column-chooser-cmd';
				cmd.textContent = text;
				cmd.addEventListener('click', () => {
					action();
					closeMenu();
				});
				menu.appendChild(cmd);
			};

			addCommand(this.table.getAttribute('data-label-all') || 'Show all', () => {
				const all = {};
				this.columns.forEach(c => all[c.key] = true);
				this.setAll(all);
			});

			addCommand(this.table.getAttribute('data-label-reset') || 'Reset', () => {
				this.setAll(this.defaults());
			});

			document.body.appendChild(menu);

			// Keep the popup within the visible area
			const maxX = window.scrollX + document.documentElement.clientWidth - menu.offsetWidth - 4;
			const maxY = window.scrollY + document.documentElement.clientHeight - menu.offsetHeight - 4;
			menu.style.left = Math.max(window.scrollX, Math.min(pageX, maxX)) + 'px';
			menu.style.top = Math.max(window.scrollY, Math.min(pageY, maxY)) + 'px';

			openMenu = menu;
		}
	}

	function init() {
		injectBaseStyle();
		document.querySelectorAll('table[data-column-chooser]').forEach(t => new ColumnChooser(t));

		document.addEventListener('mousedown', ev => {
			if (openMenu && !openMenu.contains(ev.target))
				closeMenu();
		});
		document.addEventListener('keydown', ev => {
			if (ev.key === 'Escape')
				closeMenu();
		});
		window.addEventListener('resize', closeMenu);
		window.addEventListener('blur', closeMenu);
	}

	if (document.readyState === 'loading')
		document.addEventListener('DOMContentLoaded', init);
	else
		init();
})();
