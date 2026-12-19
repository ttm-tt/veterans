/**
 * Responsive tables (replaces ttmtable.js), no jQuery required.
 *
 * Usage: <table class="responsive-table"> with <thead> and <tbody>, styles in webroot/css/responsive-table.css
 *
 * - Small screens: rows are shown as blocks, each cell is labelled with its column header
 *   (attribute data-label, set by this script). The first visible cell of a row is the caption.
 *   Cells with class responsive-table-hide are hidden in this view.
 * - Medium screens: th/td.actions are hidden (see onlineentries.css). This script adds a column
 *   with a hamburger button (td.actions-small), which opens a popup with the links of the row's td.actions.
 * - Rows added later to a tbody (e.g. via Ajax) are processed automatically.
 */
(function () {
	'use strict';

	let menu = null;        // currently open actions popup
	let menuAnchor = null;  // button which opened it

	function closeMenu() {
		if (menu) {
			menu.remove();
			menu = null;
			menuAnchor = null;
		}
	}

	function showActionsMenu(button, tr) {
		// Second click on the same button closes the popup
		if (menuAnchor === button) {
			closeMenu();
			return;
		}

		closeMenu();

		menu = document.createElement('div');
		menu.className = 'responsive-table-menu';
		const ul = document.createElement('ul');

		tr.querySelectorAll('td.actions a').forEach(a => {
			// Clone the link incl. onclick, so postLinks still submit their (hidden) form
			const li = document.createElement('li');
			const link = a.cloneNode(true);
			link.addEventListener('click', () => setTimeout(closeMenu, 0));
			li.appendChild(link);
			ul.appendChild(li);
		});

		menu.appendChild(ul);
		document.body.appendChild(menu);
		menuAnchor = button;

		// Below the button, aligned to its right edge, kept within the visible area
		const rect = button.getBoundingClientRect();
		const minX = window.scrollX;
		const maxX = window.scrollX + document.documentElement.clientWidth - menu.offsetWidth - 4;
		menu.style.left = Math.max(minX, Math.min(rect.right + window.scrollX - menu.offsetWidth, maxX)) + 'px';
		menu.style.top = (rect.bottom + window.scrollY) + 'px';
	}

	// Add the hamburger column for the actions
	function initActions(table) {
		const thead = table.tHead;
		if (!thead)
			return;

		const actions = thead.querySelector('th.actions');

		// Nothing to do if there are no actions
		if (!actions)
			return;

		// Header cell only once
		if (!thead.querySelector('th.actions-small')) {
			const th = document.createElement('th');
			th.className = 'actions-small';
			th.innerHTML = actions.innerHTML;
			actions.after(th);
		}

		table.querySelectorAll('tbody tr').forEach(tr => {
			// Ignore rows which were already processed
			if (tr.querySelector('td.actions-small'))
				return;

			const td = document.createElement('td');
			td.className = 'actions-small';

			// Rows without actions get an empty placeholder cell
			if (tr.querySelector('td.actions a')) {
				const button = document.createElement('button');
				button.type = 'button';
				button.className = 'menu-icon dark';
				button.addEventListener('click', ev => {
					ev.preventDefault();
					showActionsMenu(button, tr);
				});
				td.appendChild(button);
			}

			tr.appendChild(td);
		});
	}

	// Set the column header as label of each cell and mark the caption cell
	function initResponsive(table) {
		const labels = [];
		if (table.tHead) {
			table.tHead.querySelectorAll('th').forEach(th => {
				const label = th.textContent.trim();
				for (let i = 0; i < (th.colSpan || 1); i++)
					labels.push(label);
			});
		}

		table.querySelectorAll('tbody tr').forEach(tr => {
			// Ignore rows which were already processed
			if (tr.querySelector('td.responsive-table-caption'))
				return;

			let col = 0;
			let caption = null;

			Array.from(tr.cells).forEach(td => {
				if (labels[col] !== undefined)
					td.setAttribute('data-label', labels[col]);
				col += td.colSpan || 1;

				// First visible cell is the caption (but not cells hidden in the list view)
				if (caption === null
						&& !td.classList.contains('responsive-table-hide')
						&& td.getClientRects().length > 0)
					caption = td;
			});

			if (caption)
				caption.classList.add('responsive-table-caption');
		});
	}

	function initTable(table) {
		initActions(table);
		initResponsive(table);

		// Process rows added later
		const observer = new MutationObserver(mutations => {
			if (mutations.some(m => m.addedNodes.length > 0)) {
				initActions(table);
				initResponsive(table);
			}
		});

		Array.from(table.tBodies).forEach(tbody => observer.observe(tbody, {childList: true}));
	}

	function init() {
		document.querySelectorAll('table.responsive-table').forEach(initTable);

		document.addEventListener('mousedown', ev => {
			if (menu && !menu.contains(ev.target) && !(menuAnchor && menuAnchor.contains(ev.target)))
				closeMenu();
		});
		document.addEventListener('keydown', ev => {
			if (ev.key === 'Escape')
				closeMenu();
		});
		window.addEventListener('resize', closeMenu);
	}

	if (document.readyState === 'loading')
		document.addEventListener('DOMContentLoaded', init);
	else
		init();
})();
