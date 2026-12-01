(function () {
	'use strict';

	if (typeof window.WPSTAdmin === 'undefined') {
		return;
	}

	const cfg = window.WPSTAdmin;
	let cmInstance = null;
	let stopBulkImg = false;

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	function toast(msg, isError) {
		const el = document.getElementById('wpst-toast');
		if (!el) return;
		el.textContent = msg;
		el.className = 'wpst-toast' + (isError ? ' is-error' : '');
		el.hidden = false;
		clearTimeout(el._timer);
		el._timer = setTimeout(function () {
			el.hidden = true;
		}, isError ? 6000 : 3500);
	}

	async function restCall(path, method, body) {
		const opts = {
			method: method || 'GET',
			headers: {
				'X-WP-Nonce': cfg.restNonce,
				'Content-Type': 'application/json'
			},
			credentials: 'same-origin'
		};
		if (body !== undefined) {
			opts.body = JSON.stringify(body);
		}
		const res = await fetch(cfg.restBase + path, opts);
		const data = await res.json();
		if (!res.ok) {
			throw new Error(data.message || '请求失败');
		}
		return data;
	}

	async function ajaxCall(action, payload) {
		const fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', cfg.ajaxNonce);
		Object.keys(payload || {}).forEach(function (k) {
			fd.append(k, payload[k]);
		});
		const res = await fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
		const json = await res.json();
		if (!json.success) {
			throw new Error((json.data && json.data.message) || '操作失败');
		}
		return json.data;
	}

	function escapeHtml(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
		});
	}

	const ICONS = {
		edit: '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
		trash: '<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/>'
	};

	function icon(name) {
		return '<svg class="wpst-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' + (ICONS[name] || '') + '</svg>';
	}

	function switchHtml(cls, id, checked, label, extra) {
		return '<label class="wpst-switch"><input type="checkbox" class="' + cls + '" data-id="' + escapeHtml(id) + '"' +
			(checked ? ' checked' : '') + ' aria-label="' + escapeHtml(label) + '"' + (extra || '') +
			' /><span class="wpst-switch-track" aria-hidden="true"></span></label>';
	}

	async function withBusy(btn, fn) {
		if (btn) {
			btn.disabled = true;
			btn.classList.add('is-busy');
		}
		try {
			return await fn();
		} finally {
			if (btn) {
				btn.disabled = false;
				btn.classList.remove('is-busy');
			}
		}
	}

	/* ------------------------------------------------------------------
	 * 1. In-page section tabs (performance page)
	 * ------------------------------------------------------------------ */

	document.querySelectorAll('.wpst-tabs[data-wpst-panes]').forEach(function (nav) {
		const group = nav.getAttribute('data-wpst-panes');
		const buttons = nav.querySelectorAll('.wpst-tab[data-pane]');

		function show(name, updateHash) {
			let found = false;
			buttons.forEach(function (b) {
				const on = b.getAttribute('data-pane') === name;
				b.classList.toggle('is-active', on);
				b.setAttribute('aria-current', on ? 'true' : 'false');
				if (on) found = true;
			});
			if (!found) return;
			document.querySelectorAll('.wpst-pane[data-pane-group="' + group + '"]').forEach(function (p) {
				p.hidden = p.getAttribute('data-pane') !== name;
			});
			if (updateHash && !nav.hasAttribute('data-wpst-nohash') && history.replaceState) {
				history.replaceState(null, '', '#' + name);
			}
		}

		buttons.forEach(function (b) {
			b.addEventListener('click', function () { show(b.getAttribute('data-pane'), true); });
		});

		const fromHash = (location.hash || '').replace('#', '');
		if (fromHash && !nav.hasAttribute('data-wpst-nohash')) show(fromHash, false);
	});

	/* ------------------------------------------------------------------
	 * Styled select controls. Every <select class="wpst-input"> on the
	 * plugin screen is enhanced in place: short choices in a settings row
	 * become a segmented control, everything else a custom dropdown. The
	 * native <select> stays in the form (hidden) and remains the source of
	 * truth, so serialization, show-when rules, reset and code that sets
	 * `.value` directly keep working unchanged.
	 * ------------------------------------------------------------------ */

	(function enhanceSelects() {
		const valueDesc = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value');
		const indexDesc = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'selectedIndex');
		const chevron = '<svg viewBox="0 0 20 20" width="16" height="16" aria-hidden="true"><path d="M5.5 7.5 10 12l4.5-4.5" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>';
		const check = '<svg viewBox="0 0 20 20" width="16" height="16" aria-hidden="true"><path d="m4.5 10.5 3.5 3.5 7.5-8" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/></svg>';
		const renderers = [];
		let uid = 0;
		let open = null;

		function optText(o) {
			return (o.textContent || '').replace(/\s+/g, ' ').trim();
		}

		function labelFor(sel) {
			if (!sel.id) return null;
			const label = document.querySelector('label[for="' + sel.id + '"]');
			if (label && !label.id) label.id = 'wpst-lbl-' + (++uid);
			return label;
		}

		function choose(sel, value) {
			if (valueDesc.get.call(sel) === value) return;
			valueDesc.set.call(sel, value);
			sel.dispatchEvent(new Event('input', { bubbles: true }));
			sel.dispatchEvent(new Event('change', { bubbles: true }));
		}

		function watch(sel, render) {
			Object.defineProperty(sel, 'value', {
				configurable: true,
				get: function () { return valueDesc.get.call(this); },
				set: function (v) { valueDesc.set.call(this, v); render(); }
			});
			Object.defineProperty(sel, 'selectedIndex', {
				configurable: true,
				get: function () { return indexDesc.get.call(this); },
				set: function (v) { indexDesc.set.call(this, v); render(); }
			});
			sel.addEventListener('change', render);
			renderers.push(render);
		}

		function useSegments(sel) {
			const parent = sel.parentElement;
			if (!parent || !(parent.classList.contains('wpst-row') || parent.classList.contains('wpst-row-control'))) return false;
			if (sel.querySelector('optgroup') || sel.options.length < 2 || sel.options.length > 3) return false;
			let total = 0;
			Array.prototype.forEach.call(sel.options, function (o) { total += optText(o).length; });
			return total <= 14;
		}

		function buildSegments(sel, label) {
			const group = document.createElement('div');
			group.className = 'wpst-seg';
			group.setAttribute('role', 'radiogroup');
			if (label) group.setAttribute('aria-labelledby', label.id);

			const buttons = Array.prototype.map.call(sel.options, function (o) {
				const b = document.createElement('button');
				b.type = 'button';
				b.className = 'wpst-seg-opt';
				b.setAttribute('role', 'radio');
				b.textContent = optText(o);
				b.addEventListener('click', function () { choose(sel, o.value); });
				group.appendChild(b);
				return b;
			});

			group.addEventListener('keydown', function (e) {
				const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key];
				if (!step) return;
				e.preventDefault();
				const n = buttons.length;
				const next = (indexDesc.get.call(sel) + step + n) % n;
				choose(sel, sel.options[next].value);
				buttons[next].focus();
			});

			function render() {
				const idx = indexDesc.get.call(sel);
				buttons.forEach(function (b, i) {
					const on = i === idx;
					b.classList.toggle('is-active', on);
					b.setAttribute('aria-checked', on ? 'true' : 'false');
					b.tabIndex = on || (idx < 0 && i === 0) ? 0 : -1;
					b.disabled = sel.disabled;
				});
			}

			if (label) label.addEventListener('click', function (e) {
				e.preventDefault();
				(buttons[indexDesc.get.call(sel)] || buttons[0]).focus();
			});
			watch(sel, render);
			render();
			return group;
		}

		function closeMenu(focusBtn) {
			if (!open) return;
			const o = open;
			open = null;
			o.menu.remove();
			o.btn.setAttribute('aria-expanded', 'false');
			o.btn.removeAttribute('aria-activedescendant');
			o.wrap.classList.remove('is-open');
			if (focusBtn) o.btn.focus();
		}

		function placeMenu() {
			if (!open) return;
			const r = open.btn.getBoundingClientRect();
			const m = open.menu;
			m.style.minWidth = r.width + 'px';
			m.style.left = Math.max(8, Math.min(r.left, window.innerWidth - m.offsetWidth - 8)) + 'px';
			const below = window.innerHeight - r.bottom - 8;
			const h = m.offsetHeight;
			if (h > below && r.top - 8 > below) {
				m.style.top = Math.max(8, r.top - 6 - h) + 'px';
				m.classList.add('is-up');
			} else {
				m.style.top = (r.bottom + 6) + 'px';
				m.classList.remove('is-up');
			}
		}

		function setActive(i) {
			if (!open) return;
			const items = open.items;
			if (!items.length) return;
			open.active = Math.max(0, Math.min(items.length - 1, i));
			items.forEach(function (li, k) { li.classList.toggle('is-active', k === open.active); });
			const li = items[open.active];
			open.btn.setAttribute('aria-activedescendant', li.id);
			li.scrollIntoView({ block: 'nearest' });
		}

		function openMenu(sel, wrap, btn) {
			closeMenu(false);
			const menu = document.createElement('ul');
			menu.className = 'wpst-dd-menu';
			menu.id = 'wpst-dd-menu-' + (++uid);
			menu.setAttribute('role', 'listbox');
			menu.tabIndex = -1;
			const lbl = btn.getAttribute('aria-labelledby');
			if (lbl) menu.setAttribute('aria-labelledby', lbl.split(' ')[0]);

			const items = [];
			const current = indexDesc.get.call(sel);
			Array.prototype.forEach.call(sel.children, function (node) {
				const opts = node.tagName === 'OPTGROUP' ? node.children : [node];
				if (node.tagName === 'OPTGROUP') {
					const g = document.createElement('li');
					g.className = 'wpst-dd-group';
					g.setAttribute('role', 'presentation');
					g.textContent = node.label;
					menu.appendChild(g);
				}
				Array.prototype.forEach.call(opts, function (o) {
					if (o.tagName !== 'OPTION') return;
					const li = document.createElement('li');
					li.className = 'wpst-dd-opt';
					li.id = menu.id + '-' + items.length;
					li.setAttribute('role', 'option');
					const on = o.index === current;
					li.setAttribute('aria-selected', on ? 'true' : 'false');
					if (on) li.classList.add('is-selected');
					if (o.disabled) li.setAttribute('aria-disabled', 'true');
					li.innerHTML = '<span class="wpst-dd-text"></span><span class="wpst-dd-check">' + check + '</span>';
					li.firstChild.textContent = optText(o);
					li._value = o.value;
					li.addEventListener('mousedown', function (e) { e.preventDefault(); });
					li.addEventListener('mousemove', function () { setActive(items.indexOf(li)); });
					li.addEventListener('click', function () {
						if (o.disabled) return;
						choose(sel, o.value);
						closeMenu(true);
					});
					menu.appendChild(li);
					items.push(li);
				});
			});

			document.body.appendChild(menu);
			open = { sel: sel, wrap: wrap, btn: btn, menu: menu, items: items, active: -1 };
			btn.setAttribute('aria-expanded', 'true');
			btn.setAttribute('aria-controls', menu.id);
			wrap.classList.add('is-open');
			placeMenu();
			setActive(Math.max(0, items.findIndex(function (li) { return li.classList.contains('is-selected'); })));
		}

		function buildDropdown(sel, label) {
			const wrap = document.createElement('div');
			wrap.className = 'wpst-dd';
			const btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'wpst-input wpst-dd-btn';
			btn.setAttribute('aria-haspopup', 'listbox');
			btn.setAttribute('aria-expanded', 'false');
			btn.innerHTML = '<span class="wpst-dd-value"></span><span class="wpst-dd-chevron">' + chevron + '</span>';
			const valueEl = btn.firstChild;
			valueEl.id = 'wpst-dd-val-' + (++uid);
			btn.setAttribute('aria-labelledby', (label ? label.id + ' ' : '') + valueEl.id);
			wrap.appendChild(btn);

			btn.addEventListener('click', function () {
				if (open && open.btn === btn) closeMenu(false);
				else openMenu(sel, wrap, btn);
			});

			btn.addEventListener('keydown', function (e) {
				const isOpen = open && open.btn === btn;
				if (!isOpen) {
					if (['ArrowDown', 'ArrowUp', 'Enter', ' '].indexOf(e.key) !== -1) {
						e.preventDefault();
						openMenu(sel, wrap, btn);
					}
					return;
				}
				const map = { ArrowDown: open.active + 1, ArrowUp: open.active - 1, Home: 0, End: open.items.length - 1, PageDown: open.active + 8, PageUp: open.active - 8 };
				if (e.key in map) {
					e.preventDefault();
					setActive(map[e.key]);
				} else if (e.key === 'Enter' || e.key === ' ') {
					e.preventDefault();
					const li = open.items[open.active];
					if (li && li.getAttribute('aria-disabled') !== 'true') choose(sel, li._value);
					closeMenu(true);
				} else if (e.key === 'Escape') {
					e.preventDefault();
					e.stopPropagation();
					closeMenu(true);
				} else if (e.key === 'Tab') {
					closeMenu(false);
				} else if (e.key.length === 1 && /\S/.test(e.key)) {
					const k = e.key.toLowerCase();
					const n = open.items.length;
					for (let i = 1; i <= n; i++) {
						const j = (open.active + i) % n;
						if ((open.items[j].textContent || '').trim().toLowerCase().indexOf(k) === 0) { setActive(j); break; }
					}
				}
			});

			btn.addEventListener('blur', function () {
				setTimeout(function () {
					if (open && open.btn === btn && document.activeElement !== btn) closeMenu(false);
				}, 0);
			});

			function render() {
				const o = sel.options[indexDesc.get.call(sel)];
				valueEl.textContent = o ? optText(o) : '';
				btn.disabled = sel.disabled;
			}

			if (label) label.addEventListener('click', function (e) {
				e.preventDefault();
				btn.focus();
			});
			watch(sel, render);
			render();
			return wrap;
		}

		document.querySelectorAll('.wpst-app select.wpst-input:not([multiple]):not([data-wpst-native])').forEach(function (sel) {
			const label = labelFor(sel);
			const ui = useSegments(sel) ? buildSegments(sel, label) : buildDropdown(sel, label);
			sel.classList.add('wpst-select-native');
			sel.tabIndex = -1;
			sel.setAttribute('aria-hidden', 'true');
			sel.parentNode.insertBefore(ui, sel);
			ui.appendChild(sel);
			const form = sel.form;
			if (form && !form._wpstSelectReset) {
				form._wpstSelectReset = true;
				form.addEventListener('reset', function () {
					setTimeout(function () { renderers.forEach(function (r) { r(); }); }, 0);
				});
			}
		});

		document.addEventListener('mousedown', function (e) {
			if (open && !open.menu.contains(e.target) && !open.btn.contains(e.target)) closeMenu(false);
		});
		window.addEventListener('resize', function () { closeMenu(false); });
		window.addEventListener('scroll', function (e) {
			if (open && !open.menu.contains(e.target)) placeMenu();
		}, true);
	})();

	/* ------------------------------------------------------------------
	 * 2. Dependent sub-options: [data-wpst-depends="field"] shows only when
	 *    the checkbox named `field` in the same form is on.
	 * ------------------------------------------------------------------ */

	function syncDepends(form) {
		form.querySelectorAll('[data-wpst-depends]').forEach(function (block) {
			const ctrl = form.querySelector('input[type="checkbox"][name="' + block.getAttribute('data-wpst-depends') + '"]');
			if (ctrl) block.hidden = !ctrl.checked;
		});
		form.querySelectorAll('[data-wpst-show-when]').forEach(function (el) {
			const rule = (el.getAttribute('data-wpst-show-when') || '').split('=');
			const ctrl = form.querySelector('[name="' + rule[0] + '"]');
			if (ctrl) el.hidden = ctrl.value !== rule[1];
		});
	}

	/* ------------------------------------------------------------------
	 * 3. Settings forms + floating save bar.
	 * ------------------------------------------------------------------ */

	function serializeForm(form) {
		const data = {};
		Array.prototype.forEach.call(form.elements, function (el) {
			if (!el.name || el.disabled) return;
			if (el.type === 'checkbox') {
				data[el.name] = el.checked;
			} else if (el.type === 'number') {
				data[el.name] = parseInt(el.value || '0', 10);
			} else {
				data[el.name] = el.value;
			}
		});
		return data;
	}

	const settingsForms = Array.prototype.slice.call(document.querySelectorAll('.wpst-settings-form'));
	const snapshots = new Map();
	const saveBar = document.getElementById('wpst-savebar');
	const saveBarText = document.getElementById('wpst-savebar-text');
	const saveBtn = document.getElementById('wpst-savebar-save');
	const discardBtn = document.getElementById('wpst-savebar-discard');

	function changedKeys(form) {
		const now = serializeForm(form);
		const base = snapshots.get(form) || {};
		return Object.keys(now).filter(function (k) { return now[k] !== base[k]; });
	}

	function refreshSaveBar() {
		if (!saveBar) return;
		let count = 0;
		settingsForms.forEach(function (f) { count += changedKeys(f).length; });
		saveBar.hidden = count === 0;
		if (saveBarText) saveBarText.textContent = '有 ' + count + ' 项更改尚未保存';
	}

	async function saveForms(forms) {
		const dirty = forms.filter(function (f) { return changedKeys(f).length > 0; });
		if (!dirty.length) {
			toast('没有需要保存的更改');
			return;
		}
		await withBusy(saveBtn, async function () {
			try {
				let msg = '';
				for (const form of dirty) {
					const data = serializeForm(form);
					const out = await ajaxCall('wpst_save_settings', { group: form.getAttribute('data-group'), data: JSON.stringify(data) });
					snapshots.set(form, data);
					msg = out.message || msg;
				}
				toast(msg || '设置已保存');
			} catch (err) {
				toast(err.message, true);
			}
		});
		refreshSaveBar();
	}

	settingsForms.forEach(function (form) {
		snapshots.set(form, serializeForm(form));
		syncDepends(form);
		form.addEventListener('input', refreshSaveBar);
		form.addEventListener('change', function () {
			syncDepends(form);
			refreshSaveBar();
		});
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			saveForms(settingsForms);
		});
	});

	if (saveBtn) saveBtn.addEventListener('click', function () { saveForms(settingsForms); });
	if (discardBtn) {
		discardBtn.addEventListener('click', function () {
			settingsForms.forEach(function (f) {
				f.reset();
				syncDepends(f);
			});
			refreshSaveBar();
		});
	}

	window.addEventListener('beforeunload', function (e) {
		if (saveBar && !saveBar.hidden) {
			e.preventDefault();
			e.returnValue = '';
		}
	});

	/* ------------------------------------------------------------------
	 * 4. Module switches (overview grid + per-page module cards): save instantly.
	 * ------------------------------------------------------------------ */

	function badgeHtml(text, tone) {
		return '<span class="wpst-badge is-' + tone + '">' + escapeHtml(text) + '</span>';
	}

	document.querySelectorAll('.wpst-modules-form').forEach(function (modulesForm) {
		modulesForm.addEventListener('submit', function (e) { e.preventDefault(); });
		modulesForm.addEventListener('change', async function (e) {
			const input = e.target;
			if (!input || input.type !== 'checkbox') return;
			const card = input.closest('.wpst-module');
			const title = card ? (card.querySelector('.wpst-module-text strong') || {}).textContent : (input.getAttribute('aria-label') || '');
			input.disabled = true;
			try {
				const data = {};
				modulesForm.querySelectorAll('input[type="checkbox"][name]').forEach(function (cb) { data[cb.name] = cb.checked; });
				await ajaxCall('wpst_save_settings', { group: 'modules', data: JSON.stringify(data) });
				if (card) {
					card.classList.toggle('is-on', input.checked);
					const st = card.querySelector('.wpst-module-state');
					if (st) st.textContent = input.checked ? '已启用' : '已停用';
				}
				if (modulesForm.classList.contains('wpst-module-card')) {
					modulesForm.classList.toggle('is-on', input.checked);
					const b = modulesForm.querySelector('.wpst-module-badge');
					if (b) b.innerHTML = badgeHtml(input.checked ? '运行中' : '未启用', input.checked ? 'success' : 'neutral');
				}
				const headBadge = document.querySelector('[data-wpst-module-badge="' + input.name + '"]');
				if (headBadge) headBadge.innerHTML = badgeHtml(input.checked ? '运行中' : '模块未启用', input.checked ? 'success' : 'neutral');
				document.querySelectorAll('.wpst-nav-dot[data-modules]').forEach(function (dot) {
					const keys = (dot.getAttribute('data-modules') || '').split(',').filter(Boolean);
					if (!keys.some(function (k) { return k in data; })) return;
					const on = keys.some(function (k) {
						if (k in data) return data[k];
						const other = document.querySelector('.wpst-modules-form input[name="' + k + '"]');
						return other ? other.checked : dot.classList.contains('is-on');
					});
					dot.classList.toggle('is-on', on);
					dot.title = on ? '已启用' : '已停用';
				});
				toast((input.checked ? '已启用' : '已停用') + (title ? '「' + title.replace(/^启用/, '') + '」' : '模块') + '，刷新页面后完全生效');
			} catch (err) {
				input.checked = !input.checked;
				toast(err.message, true);
			} finally {
				input.disabled = false;
			}
		});
	});

	/* wpst-github-only:start */
	/* ------------------------------------------------------------------
	 * 5. Code Snippets
	 * ------------------------------------------------------------------ */

	const SCOPES = {
		'global': { type: 'php', label: 'PHP · 全局' },
		'front-end': { type: 'php', label: 'PHP · 前端' },
		'admin': { type: 'php', label: 'PHP · 后台' },
		'single-use': { type: 'php', label: 'PHP · 单次' },
		'content': { type: 'html', label: 'HTML · 短代码' },
		'head-content': { type: 'html', label: 'HTML · 页头' },
		'footer-content': { type: 'html', label: 'HTML · 页脚' },
		'site-css': { type: 'css', label: 'CSS · 前端' },
		'admin-css': { type: 'css', label: 'CSS · 后台' },
		'site-head-js': { type: 'js', label: 'JS · 页头' },
		'site-footer-js': { type: 'js', label: 'JS · 页脚' }
	};

	let snippetItems = [];
	let snippetFilter = 'all';
	let snippetQuery = '';

	function scopeInfo(scope) {
		return SCOPES[scope] || { type: 'php', label: scope || 'global' };
	}

	function renderSnippets() {
		const tbody = document.querySelector('#wpst-snippets-table tbody');
		if (!tbody) return;

		const counts = { all: snippetItems.length, php: 0, html: 0, css: 0, js: 0 };
		snippetItems.forEach(function (s) { counts[scopeInfo(s.scope).type]++; });
		document.querySelectorAll('#wpst-snippet-filters .wpst-chip').forEach(function (chip) {
			const f = chip.getAttribute('data-filter');
			const base = chip.getAttribute('data-label') || chip.textContent.trim();
			chip.setAttribute('data-label', base);
			chip.innerHTML = escapeHtml(base) + ' <span class="wpst-count">' + (counts[f] || 0) + '</span>';
		});

		const summary = document.getElementById('wpst-snippets-summary');
		if (summary) {
			const active = snippetItems.filter(function (s) { return s.active; }).length;
			summary.textContent = '共 ' + snippetItems.length + ' 个片段，' + active + ' 个运行中。PHP 片段出错时会自动停用。';
		}

		if (!snippetItems.length) {
			tbody.innerHTML = '<tr><td colspan="5" class="wpst-empty">还没有代码片段，点击右上角「新建片段」开始。</td></tr>';
			return;
		}

		const q = snippetQuery.toLowerCase();
		const rows = snippetItems.filter(function (s) {
			if (snippetFilter !== 'all' && scopeInfo(s.scope).type !== snippetFilter) return false;
			if (!q) return true;
			const hay = [s.name, s.description, Array.isArray(s.tags) ? s.tags.join(' ') : s.tags].join(' ').toLowerCase();
			return hay.indexOf(q) !== -1;
		});

		if (!rows.length) {
			tbody.innerHTML = '<tr><td colspan="5" class="wpst-empty">没有符合条件的片段。</td></tr>';
			return;
		}

		tbody.innerHTML = rows.map(function (s) {
			const sc = scopeInfo(s.scope);
			const name = s.name || '(未命名)';
			return '<tr>' +
				'<td class="col-switch">' + switchHtml('wpst-sn-toggle', s.id, !!s.active, '启用 ' + name) + '</td>' +
				'<td><div class="wpst-cell-name"><strong>' + escapeHtml(name) + '</strong>' +
					(s.description ? '<span>' + escapeHtml(s.description) + '</span>' : '') + '</div></td>' +
				'<td><span class="wpst-scope is-' + sc.type + '">' + escapeHtml(sc.label) + '</span></td>' +
				'<td>' + escapeHtml(s.priority) + '</td>' +
				'<td class="col-actions">' +
					'<button type="button" class="wpst-icon-btn wpst-sn-edit" data-id="' + escapeHtml(s.id) + '" aria-label="编辑 ' + escapeHtml(name) + '">' + icon('edit') + '</button>' +
					'<button type="button" class="wpst-icon-btn is-danger wpst-sn-del" data-id="' + escapeHtml(s.id) + '" aria-label="删除 ' + escapeHtml(name) + '">' + icon('trash') + '</button>' +
				'</td></tr>';
		}).join('');
	}

	async function loadSnippets() {
		const tbody = document.querySelector('#wpst-snippets-table tbody');
		if (!tbody) return;
		try {
			const items = await restCall('code-snippets/v1/snippets');
			snippetItems = Array.isArray(items) ? items : [];
			renderSnippets();
		} catch (err) {
			tbody.innerHTML = '<tr><td colspan="5" class="wpst-empty">' + escapeHtml(err.message) + '</td></tr>';
		}
	}

	const drawer = document.getElementById('wpst-snippet-editor-card');

	function closeSnippetEditor() {
		if (!drawer) return;
		drawer.hidden = true;
		document.body.classList.remove('wpst-drawer-open');
	}

	function openSnippetEditor(s) {
		if (!drawer) return;
		drawer.hidden = false;
		document.body.classList.add('wpst-drawer-open');
		document.getElementById('wpst-snippet-editor-title').textContent = s ? ('编辑代码片段 #' + s.id) : '新建代码片段';
		document.getElementById('wpst-snippet-id').value = s ? s.id : 0;
		document.getElementById('wpst-snippet-name').value = s ? (s.name || '') : '';
		document.getElementById('wpst-snippet-scope').value = s ? (s.scope || 'global') : 'global';
		document.getElementById('wpst-snippet-priority').value = s ? (s.priority || 10) : 10;
		document.getElementById('wpst-snippet-tags').value = s && Array.isArray(s.tags) ? s.tags.join(', ') : (s && s.tags ? s.tags : '');
		document.getElementById('wpst-snippet-desc').value = s ? (s.description || '') : '';
		document.getElementById('wpst-snippet-active').checked = s ? !!s.active : false;

		const textarea = document.getElementById('wpst-snippet-code');
		textarea.value = s ? (s.code || '') : '';
		if (window.wp && wp.codeEditor && cfg.codeMirror && !cmInstance) {
			cmInstance = wp.codeEditor.initialize(textarea, cfg.codeMirror);
		}
		if (cmInstance && cmInstance.codemirror) {
			cmInstance.codemirror.setValue(textarea.value);
			setTimeout(function () { cmInstance.codemirror.refresh(); }, 30);
		}
		setTimeout(function () { document.getElementById('wpst-snippet-name').focus(); }, 40);
	}

	if (cfg.activeTab === 'snippets') {
		loadSnippets();

		const btnNew = document.getElementById('wpst-snippet-new');
		if (btnNew) btnNew.addEventListener('click', function () { openSnippetEditor(null); });

		['wpst-snippet-cancel', 'wpst-snippet-close'].forEach(function (id) {
			const b = document.getElementById(id);
			if (b) b.addEventListener('click', closeSnippetEditor);
		});
		if (drawer) {
			drawer.addEventListener('click', function (e) {
				if (e.target && e.target.getAttribute('data-close')) closeSnippetEditor();
			});
			drawer.addEventListener('keydown', function (e) {
				if (e.key === 'Escape') closeSnippetEditor();
			});
		}

		const search = document.getElementById('wpst-snippet-search');
		if (search) {
			search.addEventListener('input', function () {
				snippetQuery = search.value.trim();
				renderSnippets();
			});
		}

		document.querySelectorAll('#wpst-snippet-filters .wpst-chip').forEach(function (chip) {
			chip.addEventListener('click', function () {
				snippetFilter = chip.getAttribute('data-filter');
				document.querySelectorAll('#wpst-snippet-filters .wpst-chip').forEach(function (c) {
					const on = c === chip;
					c.classList.toggle('is-active', on);
					c.setAttribute('aria-pressed', on ? 'true' : 'false');
				});
				renderSnippets();
			});
		});

		const form = document.getElementById('wpst-snippet-form');
		if (form) {
			form.addEventListener('submit', async function (e) {
				e.preventDefault();
				const id = parseInt(document.getElementById('wpst-snippet-id').value || '0', 10);
				const code = (cmInstance && cmInstance.codemirror)
					? cmInstance.codemirror.getValue()
					: document.getElementById('wpst-snippet-code').value;
				const payload = {
					name: document.getElementById('wpst-snippet-name').value,
					scope: document.getElementById('wpst-snippet-scope').value,
					priority: parseInt(document.getElementById('wpst-snippet-priority').value || '10', 10),
					tags: document.getElementById('wpst-snippet-tags').value,
					description: document.getElementById('wpst-snippet-desc').value,
					code: code,
					active: document.getElementById('wpst-snippet-active').checked
				};
				const submitBtn = form.querySelector('button[type="submit"]');
				await withBusy(submitBtn, async function () {
					try {
						if (id > 0) {
							await restCall('code-snippets/v1/snippets/' + id, 'PUT', payload);
						} else {
							await restCall('code-snippets/v1/snippets', 'POST', payload);
						}
						toast('代码片段已保存');
						closeSnippetEditor();
						loadSnippets();
					} catch (err) {
						toast(err.message, true);
					}
				});
			});
		}

		const table = document.getElementById('wpst-snippets-table');
		if (table) {
			table.addEventListener('change', async function (e) {
				const t = e.target;
				if (!t.classList || !t.classList.contains('wpst-sn-toggle')) return;
				const id = t.getAttribute('data-id');
				const on = t.checked;
				t.disabled = true;
				try {
					await restCall('code-snippets/v1/snippets/' + id + '/' + (on ? 'activate' : 'deactivate'), 'POST');
					snippetItems.forEach(function (s) { if (String(s.id) === String(id)) s.active = on; });
					toast(on ? '片段已启用' : '片段已停用');
					renderSnippets();
				} catch (err) {
					t.checked = !on;
					t.disabled = false;
					toast(err.message, true);
				}
			});

			table.addEventListener('click', async function (e) {
				const t = e.target.closest ? e.target.closest('button[data-id]') : null;
				if (!t) return;
				const id = t.getAttribute('data-id');
				try {
					if (t.classList.contains('wpst-sn-edit')) {
						const item = await restCall('code-snippets/v1/snippets/' + id);
						openSnippetEditor(item);
					} else if (t.classList.contains('wpst-sn-del')) {
						if (!confirm('确认删除代码片段 #' + id + '？此操作不可撤销。')) return;
						await restCall('code-snippets/v1/snippets/' + id, 'DELETE');
						toast('已删除');
						loadSnippets();
					}
				} catch (err) {
					toast(err.message, true);
				}
			});
		}

		// Import a Code Snippets JSON export (array, or { snippets: [...] }).
		const impBtn = document.getElementById('wpst-snippet-import-btn');
		const impFile = document.getElementById('wpst-snippet-import-file');
		if (impBtn && impFile) {
			impBtn.addEventListener('click', function () { impFile.click(); });
			impFile.addEventListener('change', async function () {
				const file = impFile.files && impFile.files[0];
				if (!file) return;
				await withBusy(impBtn, async function () {
					try {
						const parsed = JSON.parse(await file.text());
						const list = Array.isArray(parsed) ? parsed : (parsed && Array.isArray(parsed.snippets) ? parsed.snippets : []);
						if (!list.length) throw new Error('文件中没有可导入的代码片段');
						let ok = 0;
						for (const s of list) {
							await restCall('code-snippets/v1/snippets', 'POST', {
								name: s.name || '',
								description: s.desc || s.description || '',
								code: s.code || '',
								scope: s.scope || 'global',
								priority: parseInt(s.priority || '10', 10),
								tags: Array.isArray(s.tags) ? s.tags.join(', ') : (s.tags || ''),
								active: false
							});
							ok++;
						}
						toast('已导入 ' + ok + ' 个片段（默认停用，请检查后再启用）');
						loadSnippets();
					} catch (err) {
						toast(err.message || '导入失败', true);
					} finally {
						impFile.value = '';
					}
				});
			});
		}
	}

	/* wpst-github-only:end */

	/* ------------------------------------------------------------------
	 * 6. Redirection
	 * ------------------------------------------------------------------ */

	let redirItems = [];

	async function loadRedirects() {
		const tbody = document.querySelector('#wpst-redir-table tbody');
		if (!tbody) return;
		try {
			const res = await restCall('redirection/v1/redirect?per_page=100');
			redirItems = res.items || [];
			if (!redirItems.length) {
				tbody.innerHTML = '<tr><td colspan="6" class="wpst-empty">还没有重定向规则，用上方表单添加第一条。</td></tr>';
				return;
			}
			tbody.innerHTML = redirItems.map(function (r) {
				const target = (r.action_data && r.action_data.url) ? r.action_data.url : '';
				return '<tr>' +
					'<td class="col-switch">' + switchHtml('wpst-rd-toggle', r.id, !!r.enabled, '启用 ' + r.url) + '</td>' +
					'<td><code>' + escapeHtml(r.url) + '</code>' + (r.regex ? ' <span class="wpst-badge is-purple">正则</span>' : '') + '</td>' +
					'<td><code>' + escapeHtml(target) + '</code></td>' +
					'<td><span class="wpst-badge">' + escapeHtml(r.action_code) + '</span></td>' +
					'<td>' + escapeHtml(r.hits) + '</td>' +
					'<td class="col-actions">' +
						'<button type="button" class="wpst-icon-btn wpst-rd-edit" data-id="' + escapeHtml(r.id) + '" aria-label="编辑规则">' + icon('edit') + '</button>' +
						'<button type="button" class="wpst-icon-btn is-danger wpst-rd-del" data-id="' + escapeHtml(r.id) + '" aria-label="删除规则">' + icon('trash') + '</button>' +
					'</td></tr>';
			}).join('');
		} catch (err) {
			tbody.innerHTML = '<tr><td colspan="6" class="wpst-empty">' + escapeHtml(err.message) + '</td></tr>';
		}
	}

	async function loadRedirSub(sub) {
		try {
			if (sub === 'rules') return loadRedirects();
			if (sub === 'groups') {
				const res = await restCall('redirection/v1/group');
				const tb = document.querySelector('#wpst-groups-table tbody');
				tb.innerHTML = (res.items || []).map(function (g) {
					return '<tr><td>' + escapeHtml(g.id) + '</td><td>' + escapeHtml(g.name) + '</td><td>' + escapeHtml(g.moduleName) + '</td><td>' + escapeHtml(g.redirects) + '</td><td>' +
						(g.enabled ? '<span class="wpst-badge is-success">启用</span>' : '<span class="wpst-badge">停用</span>') + '</td></tr>';
				}).join('') || '<tr><td colspan="5" class="wpst-empty">暂无分组。</td></tr>';
			} else if (sub === 'logs') {
				const res = await restCall('redirection/v1/log?per_page=50');
				const tb = document.querySelector('#wpst-logs-table tbody');
				tb.innerHTML = (res.items || []).map(function (l) {
					return '<tr><td>' + escapeHtml(l.created) + '</td><td><code>' + escapeHtml(l.url) + '</code></td><td><code>' + escapeHtml(l.sent_to) + '</code></td><td>' + escapeHtml(l.http_code) + '</td><td>' + escapeHtml(l.ip) + '</td></tr>';
				}).join('') || '<tr><td colspan="5" class="wpst-empty">暂无日志。</td></tr>';
			} else if (sub === '404') {
				const res = await restCall('redirection/v1/404?per_page=50');
				const tb = document.querySelector('#wpst-404-table tbody');
				tb.innerHTML = (res.items || []).map(function (l) {
					return '<tr><td>' + escapeHtml(l.created) + '</td><td><code>' + escapeHtml(l.url) + '</code></td><td>' + escapeHtml(l.referrer) + '</td><td>' + escapeHtml(l.ip) + '</td>' +
						'<td class="col-actions"><button type="button" class="wpst-btn is-small wpst-404-to-redir" data-url="' + escapeHtml(l.url) + '">添加重定向</button></td></tr>';
				}).join('') || '<tr><td colspan="5" class="wpst-empty">暂无 404 记录。</td></tr>';
			}
		} catch (err) {
			toast(err.message, true);
		}
	}

	function showRedirSub(sub) {
		document.querySelectorAll('#wpst-redir-subtabs .wpst-tab').forEach(function (b) {
			const on = b.getAttribute('data-sub') === sub;
			b.classList.toggle('is-active', on);
			b.setAttribute('aria-current', on ? 'true' : 'false');
		});
		document.querySelectorAll('.wpst-redir-pane').forEach(function (p) {
			p.hidden = p.getAttribute('data-pane') !== sub;
		});
		loadRedirSub(sub);
	}

	function resetRedirForm() {
		const f = document.getElementById('wpst-redir-form');
		if (!f) return;
		f.reset();
		document.getElementById('wpst-redir-id').value = '0';
		document.getElementById('wpst-redir-reset').hidden = true;
		document.getElementById('wpst-redir-submit').lastChild.textContent = '添加';
		const title = document.getElementById('wpst-redir-form-title');
		if (title) title.textContent = '添加重定向';
	}

	if (cfg.activeTab === 'redirection') {
		loadRedirects();
		document.querySelectorAll('#wpst-redir-subtabs .wpst-tab').forEach(function (btn) {
			btn.addEventListener('click', function () { showRedirSub(btn.getAttribute('data-sub')); });
		});

		const rForm = document.getElementById('wpst-redir-form');
		if (rForm) {
			rForm.addEventListener('submit', async function (e) {
				e.preventDefault();
				const id = parseInt(document.getElementById('wpst-redir-id').value || '0', 10);
				const regex = document.getElementById('wpst-redir-regex').checked;
				const payload = {
					url: document.getElementById('wpst-redir-url').value,
					action_data: { url: document.getElementById('wpst-redir-target').value },
					action_type: 'url',
					action_code: parseInt(document.getElementById('wpst-redir-code').value, 10),
					match_type: 'url',
					regex: regex,
					match_data: {
						source: {
							flag_query: document.getElementById('wpst-redir-query').value,
							flag_regex: regex
						}
					}
				};
				await withBusy(document.getElementById('wpst-redir-submit'), async function () {
					try {
						if (id > 0) {
							await restCall('redirection/v1/redirect/' + id, 'POST', payload);
							toast('规则已更新');
						} else {
							await restCall('redirection/v1/redirect', 'POST', payload);
							toast('已添加重定向规则');
						}
						resetRedirForm();
						loadRedirects();
					} catch (err) {
						toast(err.message, true);
					}
				});
			});
		}

		const resetBtn = document.getElementById('wpst-redir-reset');
		if (resetBtn) resetBtn.addEventListener('click', resetRedirForm);

		const rTable = document.getElementById('wpst-redir-table');
		if (rTable) {
			rTable.addEventListener('change', async function (e) {
				const t = e.target;
				if (!t.classList || !t.classList.contains('wpst-rd-toggle')) return;
				const id = parseInt(t.getAttribute('data-id') || '0', 10);
				const on = t.checked;
				t.disabled = true;
				try {
					await restCall('redirection/v1/bulk/redirect/' + (on ? 'enable' : 'disable'), 'POST', { items: [id] });
					toast(on ? '规则已启用' : '规则已停用');
				} catch (err) {
					t.checked = !on;
					toast(err.message, true);
				} finally {
					t.disabled = false;
				}
			});

			rTable.addEventListener('click', async function (e) {
				const t = e.target.closest ? e.target.closest('button[data-id]') : null;
				if (!t) return;
				const id = parseInt(t.getAttribute('data-id') || '0', 10);
				if (t.classList.contains('wpst-rd-edit')) {
					const r = redirItems.find(function (x) { return Number(x.id) === id; });
					if (!r) return;
					document.getElementById('wpst-redir-id').value = String(id);
					document.getElementById('wpst-redir-url').value = r.url || '';
					document.getElementById('wpst-redir-target').value = (r.action_data && r.action_data.url) || '';
					document.getElementById('wpst-redir-code').value = String(r.action_code || 301);
					const flags = (r.match_data && r.match_data.source) || {};
					document.getElementById('wpst-redir-query').value = flags.flag_query || 'exact';
					document.getElementById('wpst-redir-regex').checked = !!r.regex;
					document.getElementById('wpst-redir-reset').hidden = false;
					document.getElementById('wpst-redir-submit').lastChild.textContent = '保存修改';
					const title = document.getElementById('wpst-redir-form-title');
					if (title) title.textContent = '编辑重定向 #' + id;
					document.getElementById('wpst-redir-url').focus();
					rForm.scrollIntoView({ behavior: 'smooth', block: 'center' });
				} else if (t.classList.contains('wpst-rd-del')) {
					if (!confirm('确认删除这条重定向规则？')) return;
					try {
						await restCall('redirection/v1/bulk/redirect/delete', 'POST', { items: [id] });
						toast('已删除');
						loadRedirects();
					} catch (err) {
						toast(err.message, true);
					}
				}
			});
		}

		const clearLogs = document.getElementById('wpst-clear-redir-logs');
		if (clearLogs) {
			clearLogs.addEventListener('click', async function () {
				if (!confirm('确认清空全部重定向日志？')) return;
				await withBusy(clearLogs, async function () {
					try {
						await restCall('redirection/v1/bulk/log/delete', 'POST', { global: true });
						toast('日志已清空');
						loadRedirSub('logs');
					} catch (err) {
						toast(err.message, true);
					}
				});
			});
		}

		const clear404 = document.getElementById('wpst-clear-404-logs');
		if (clear404) {
			clear404.addEventListener('click', async function () {
				if (!confirm('确认清空全部 404 记录？')) return;
				await withBusy(clear404, async function () {
					try {
						await restCall('redirection/v1/bulk/404/delete', 'POST', { global: true });
						toast('404 记录已清空');
						loadRedirSub('404');
					} catch (err) {
						toast(err.message, true);
					}
				});
			});
		}

		const t404 = document.getElementById('wpst-404-table');
		if (t404) {
			t404.addEventListener('click', function (e) {
				const t = e.target.closest ? e.target.closest('.wpst-404-to-redir') : null;
				if (!t) return;
				resetRedirForm();
				showRedirSub('rules');
				document.getElementById('wpst-redir-url').value = t.getAttribute('data-url') || '';
				document.getElementById('wpst-redir-target').focus();
			});
		}

		document.querySelectorAll('.wpst-redir-export').forEach(function (btn) {
			btn.addEventListener('click', async function () {
				try {
					const fmt = btn.getAttribute('data-format');
					const res = await restCall('redirection/v1/export/all/' + fmt);
					document.getElementById('wpst-redir-io-text').value = res.data || '';
					toast('已导出 ' + fmt.toUpperCase());
				} catch (err) {
					toast(err.message, true);
				}
			});
		});

		const impBtn = document.getElementById('wpst-redir-import-btn');
		if (impBtn) {
			impBtn.addEventListener('click', async function () {
				await withBusy(impBtn, async function () {
					try {
						const content = document.getElementById('wpst-redir-io-text').value;
						const res = await restCall('redirection/v1/import/file/1', 'POST', { content: content });
						toast('成功导入 ' + res.imported + ' 条规则');
					} catch (err) {
						toast(err.message, true);
					}
				});
			});
		}
	}

	/* ------------------------------------------------------------------
	 * 7. Bulk auto featured image backfill
	 * ------------------------------------------------------------------ */

	function sleep(ms) {
		return new Promise(function (r) { setTimeout(r, ms); });
	}

	function formatBytes(n) {
		n = Number(n) || 0;
		const units = ['B', 'KB', 'MB', 'GB', 'TB'];
		let i = 0;
		while (n >= 1024 && i < units.length - 1) {
			n /= 1024;
			i++;
		}
		return (i === 0 ? n : n.toFixed(n >= 100 ? 0 : 1)) + ' ' + units[i];
	}

	/**
	 * Drive a server-side bulk job: the server keeps working via WP-Cron, the page just
	 * nudges it forward and shows progress. Reloading the page resumes the display.
	 */
	async function pollBulkJob(action, firstOp, render, shouldStop) {
		let res = await ajaxCall(action, { op: firstOp });
		let wasRunning = !!res.running;
		render(res);
		while (res.running && !(shouldStop && shouldStop())) {
			// The step itself works for several seconds; a short pause avoids hammering when the cron worker holds the lock.
			await sleep(1500);
			if (shouldStop && shouldStop()) break;
			res = await ajaxCall(action, { op: 'step' });
			render(res);
		}
		return { res: res, wasRunning: wasRunning };
	}

	const bulkThumbBtn = document.getElementById('wpst-run-bulk-featured');
	if (bulkThumbBtn) {
		const prog = document.getElementById('wpst-featured-progress');
		const bar = prog.querySelector('.wpst-progress-bar');
		const log = document.getElementById('wpst-featured-log');
		const countEl = document.getElementById('wpst-missing-thumb-count');
		const skippedBox = document.getElementById('wpst-featured-skipped');

		const renderSkipped = function (st) {
			const items = st.skipped_items || [];
			if (!skippedBox) return;
			if (!items.length) {
				skippedBox.hidden = true;
				skippedBox.innerHTML = '';
				return;
			}
			skippedBox.innerHTML = '<p>以下文章正文没有图片，或图片不在媒体库中（外链图片需开启「下载外部图片」，也可设置一张兜底默认图片）：</p><ul>' +
				items.map(function (it) {
					const t = escapeHtml(it.title);
					return '<li>' + (it.edit ? '<a href="' + escapeHtml(it.edit) + '" target="_blank" rel="noopener">' + t + '</a>' : t) + '</li>';
				}).join('') + '</ul>' +
				(st.skipped > items.length ? '<p>…另有 ' + (st.skipped - items.length) + ' 篇未列出</p>' : '');
			skippedBox.hidden = false;
		};

		const renderThumb = function (st) {
			countEl.textContent = String(st.missing);
			const total = Number(st.total) || 0;
			const checked = Math.max(0, total - (Number(st.remaining) || 0));
			if (st.running) {
				prog.hidden = false;
				const pct = total > 0 ? Math.round((checked / total) * 100) : 100;
				bar.style.width = Math.max(5, Math.min(100, pct)) + '%';
				log.textContent = '后台处理中：已检查 ' + checked + ' / ' + total + ' 篇，补全 ' + st.updated + ' 篇，找不到可用图片 ' + st.skipped + ' 篇…';
			} else if (st.finished) {
				prog.hidden = false;
				bar.style.width = '100%';
				log.textContent = '上次运行完成：补全 ' + st.updated + ' 篇' + (st.skipped ? '，' + st.skipped + ' 篇正文里找不到可用图片，已跳过' : '') + '。';
			}
			renderSkipped(st);
		};

		const runThumb = async function (firstOp) {
			await withBusy(bulkThumbBtn, async function () {
				try {
					const out = await pollBulkJob('wpst_bulk_featured', firstOp, renderThumb);
					const st = out.res;
					if (out.wasRunning && !st.running) {
						toast('批量补全完成：补全 ' + st.updated + ' 篇' + (st.skipped ? '，跳过 ' + st.skipped + ' 篇' : ''));
					}
				} catch (err) {
					toast(err.message, true);
				}
			});
		};

		bulkThumbBtn.addEventListener('click', function () {
			runThumb('start');
		});
		// Resume progress (or show last summary) after navigating away / reloading.
		runThumb('status');
	}

	/* ------------------------------------------------------------------
	 * 8. Bulk image optimizer & Media Library buttons
	 * ------------------------------------------------------------------ */

	const bulkImgBtn = document.getElementById('wpst-run-bulk-images');
	const stopImgBtn = document.getElementById('wpst-stop-bulk-images');
	if (bulkImgBtn) {
		const prog = document.getElementById('wpst-img-progress');
		const bar = prog.querySelector('.wpst-progress-bar');
		const log = document.getElementById('wpst-img-bulk-log');

		const renderImg = function (res) {
			const st = res.stats || {};
			document.getElementById('wpst-img-total').textContent = String(st.total_images || 0);
			document.getElementById('wpst-img-done').textContent = String(st.optimized_images || 0);
			document.getElementById('wpst-img-pending').textContent = String(st.pending_images || 0);
			const savedEl = document.getElementById('wpst-img-saved');
			if (savedEl) savedEl.textContent = formatBytes(st.saved_bytes);
			prog.hidden = false;
			const pct = st.total_images > 0 ? Math.round(((st.optimized_images + (st.failed_images || 0)) / st.total_images) * 100) : 100;
			bar.style.width = pct + '%';
			let line = (res.running ? '后台优化中：' : '') + '已完成 ' + (st.optimized_images || 0) + ' / ' + (st.total_images || 0) + ' 张图片（平均节省 ' + (st.percent_saved || 0) + '%）';
			if (st.failed_images) line += '，' + st.failed_images + ' 张失败（可在媒体库重试）';
			log.textContent = line;
		};

		const runImg = async function (firstOp) {
			stopBulkImg = false;
			bulkImgBtn.disabled = true;
			if (stopImgBtn) stopImgBtn.hidden = false;
			try {
				const out = await pollBulkJob('wpst_bulk_optimize_images', firstOp, renderImg, function () { return stopBulkImg; });
				if (stopBulkImg) {
					toast('已暂停批量优化');
				} else if (!out.res.running) {
					toast('媒体库图片已全部优化完成');
				}
			} catch (err) {
				toast(err.message, true);
			} finally {
				bulkImgBtn.disabled = false;
				if (stopImgBtn) stopImgBtn.hidden = true;
			}
		};

		bulkImgBtn.addEventListener('click', function () {
			runImg('start');
		});
		if (bulkImgBtn.getAttribute('data-running') === '1') {
			runImg('status');
		}
	}
	if (stopImgBtn) {
		stopImgBtn.addEventListener('click', async function () {
			stopBulkImg = true;
			stopImgBtn.disabled = true;
			try {
				await ajaxCall('wpst_bulk_optimize_images', { op: 'stop' });
			} catch (err) {
				toast(err.message, true);
			} finally {
				stopImgBtn.disabled = false;
			}
		});
	}

	// Media Library inline single-image buttons.
	document.addEventListener('click', async function (e) {
		const t = e.target;
		if (t.classList && t.classList.contains('wpst-opt-single-img')) {
			t.disabled = true;
			t.textContent = '优化中...';
			try {
				const res = await ajaxCall('wpst_single_optimize_image', { id: t.getAttribute('data-id') });
				t.outerHTML = '<strong>已节省 ' + res.percent_saved + '%</strong>';
			} catch (err) {
				t.disabled = false;
				t.textContent = '重试优化';
			}
		} else if (t.classList && t.classList.contains('wpst-restore-img')) {
			t.disabled = true;
			try {
				await ajaxCall('wpst_restore_image', { id: t.getAttribute('data-id') });
				location.reload();
			} catch (err) {
				t.disabled = false;
			}
		}
	});

	/* ------------------------------------------------------------------
	 * 9. Page cache & database cleaner actions
	 * ------------------------------------------------------------------ */

	document.querySelectorAll('.wpst-cache-btn').forEach(function (btn) {
		btn.addEventListener('click', async function () {
			const ask = btn.getAttribute('data-confirm');
			if (ask && !window.confirm(ask)) return;
			const payload = { cache_action: btn.getAttribute('data-act') };
			const tokenId = btn.getAttribute('data-token-input');
			if (tokenId) {
				const input = document.getElementById(tokenId);
				payload.token = input ? input.value.trim() : '';
			}
			await withBusy(btn, async function () {
				try {
					const res = await ajaxCall('wpst_cache_action', payload);
					toast(res.message || '操作已完成');
					if (res.reload) setTimeout(function () { window.location.reload(); }, 2500);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	});

	const dbBtn = document.getElementById('wpst-run-db-clean');
	if (dbBtn) {
		dbBtn.addEventListener('click', async function () {
			const targets = [];
			document.querySelectorAll('#wpst-db-cleaner-box input[type="checkbox"]:checked').forEach(function (cb) {
				targets.push(cb.value);
			});
			if (!targets.length) {
				toast('请至少勾选一项要清理的数据', true);
				return;
			}
			if (!confirm('清理后无法恢复，确认立即清理所选数据？')) return;
			await withBusy(dbBtn, async function () {
				try {
					const res = await ajaxCall('wpst_db_clean', { targets: JSON.stringify(targets) });
					const counts = res.counts || {};
					document.querySelectorAll('#wpst-db-cleaner-box .wpst-db-item').forEach(function (item) {
						const cb = item.querySelector('input');
						const num = item.querySelector('strong');
						if (cb && num && Object.prototype.hasOwnProperty.call(counts, cb.value)) {
							num.textContent = String(counts[cb.value]);
						}
					});
					toast(res.message || '数据库清理完成');
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}

	/* wpst-github-only:start */
	/* ------------------------------------------------------------------
	 * 10. Check GitHub Releases for a newer plugin version
	 * ------------------------------------------------------------------ */

	const ghCheckBtn = document.getElementById('wpst-check-gh-update');
	const ghRunBtn = document.getElementById('wpst-run-gh-update');
	const ghStatusEl = document.getElementById('wpst-gh-update-status');
	function ghShowError(message, pluginsUrl) {
		if (!ghStatusEl) return;
		ghStatusEl.textContent = message + ' ';
		if (pluginsUrl) {
			const a = document.createElement('a');
			a.href = pluginsUrl;
			a.textContent = '去「插件」页面更新';
			ghStatusEl.appendChild(a);
		}
	}
	if (ghCheckBtn) {
		ghCheckBtn.addEventListener('click', async function () {
			if (ghStatusEl) ghStatusEl.textContent = '正在检查 GitHub 最新版本…';
			if (ghRunBtn) ghRunBtn.hidden = true;
			await withBusy(ghCheckBtn, async function () {
				try {
					const res = await ajaxCall('wpst_check_github_update', {});
					if (ghStatusEl) ghStatusEl.textContent = res.message || '';
					if (ghRunBtn && res.can_update) {
						ghRunBtn.textContent = '立即更新到 v' + res.latest_version;
						ghRunBtn.hidden = false;
					} else if (res.has_update && cfg.pluginsUrl) {
						ghShowError(res.message || '', cfg.pluginsUrl);
					}
					toast(res.message || '检查完成');
				} catch (err) {
					if (ghStatusEl) ghStatusEl.textContent = err.message;
					toast(err.message, true);
				}
			});
		});
	}
	if (ghRunBtn) {
		ghRunBtn.addEventListener('click', async function () {
			if (ghStatusEl) ghStatusEl.textContent = '正在下载并安装新版本，请勿关闭页面…';
			ghCheckBtn && (ghCheckBtn.disabled = true);
			await withBusy(ghRunBtn, async function () {
				try {
					const fd = new FormData();
					fd.append('action', 'wpst_update_self');
					fd.append('nonce', cfg.ajaxNonce);
					const resp = await fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
					let json = null;
					try { json = await resp.json(); } catch (e) { json = null; }
					if (!json) {
						throw Object.assign(new Error('更新请求没有返回结果（HTTP ' + resp.status + '），新版本可能已装好，请刷新页面确认。'), { pluginsUrl: cfg.pluginsUrl });
					}
					if (!json.success) {
						const d = json.data || {};
						throw Object.assign(new Error(d.message || '更新失败'), { pluginsUrl: d.plugins_url || cfg.pluginsUrl });
					}
					if (ghStatusEl) ghStatusEl.textContent = json.data.message || '更新完成，正在刷新…';
					toast(json.data.message || '更新完成');
					ghRunBtn.hidden = true;
					setTimeout(function () { window.location.reload(); }, 1200);
				} catch (err) {
					ghShowError(err.message, err.pluginsUrl || cfg.pluginsUrl);
					toast(err.message, true);
				} finally {
					ghCheckBtn && (ghCheckBtn.disabled = false);
				}
			});
		});
	}

	/* wpst-github-only:end */

	/* ------------------------------------------------------------------
	 * 11. Security: unlock every locked IP
	 * ------------------------------------------------------------------ */

	const unlockBtn = document.getElementById('wpst-sec-unlock-all');
	if (unlockBtn) {
		unlockBtn.addEventListener('click', async function () {
			await withBusy(unlockBtn, async function () {
				try {
					const res = await ajaxCall('wpst_security_action', { op: 'unlock_all' });
					const countEl = document.getElementById('wpst-sec-lock-count');
					const listEl = document.getElementById('wpst-sec-lock-list');
					if (countEl) countEl.textContent = '0';
					if (listEl) listEl.textContent = '目前没有被封锁的 IP。';
					toast(res.message || '已全部解锁');
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}
	const seoImport = document.getElementById('wpst-seo-import');
	if (seoImport) {
		seoImport.addEventListener('click', async function () {
			await withBusy(seoImport, async function () {
				try {
					const res = await ajaxCall('wpst_seo_action', { op: 'import' });
					toast(res.message || '已导入');
					if (res.reload) setTimeout(function () { window.location.reload(); }, 800);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}

	/* SEO: separator picker, template variables and search-result preview. */
	/* Local SEO branches: repeater rows kept in sync with the hidden local_branches field (JSON). */
	const branchList = document.querySelector('[data-wpst-branches]');
	const branchData = document.querySelector('textarea[name="local_branches"]');
	const branchTpl = document.getElementById('wpst-branch-tpl');
	if (branchList && branchData && branchTpl) {
		const branchForm = branchData.form;
		const readBranches = function () {
			const rows = [];
			branchList.querySelectorAll('.wpst-branch').forEach(function (row, i) {
				const item = {};
				row.querySelectorAll('[data-branch-field]').forEach(function (el) {
					const v = el.value.trim();
					if (v) item[el.getAttribute('data-branch-field')] = v;
				});
				const title = row.querySelector('.wpst-branch-title');
				if (title) title.textContent = item.name || ('分店 ' + (i + 1));
				if (Object.keys(item).length) rows.push(item);
			});
			return rows;
		};
		const writeBranches = function () {
			const rows = readBranches();
			branchData.value = rows.length ? JSON.stringify(rows) : '';
		};
		const addBranch = function (item) {
			const row = branchTpl.content.firstElementChild.cloneNode(true);
			row.querySelectorAll('[data-branch-field]').forEach(function (el) {
				el.value = (item && item[el.getAttribute('data-branch-field')]) || '';
			});
			branchList.appendChild(row);
			return row;
		};
		const renderBranches = function () {
			branchList.innerHTML = '';
			let list = [];
			try { list = JSON.parse(branchData.value || '[]'); } catch (e) { list = []; }
			(Array.isArray(list) ? list : []).forEach(addBranch);
			readBranches(); // titles only: leave the saved value untouched so the form is not marked as changed.
		};
		branchList.addEventListener('input', writeBranches);
		branchList.addEventListener('click', function (e) {
			const btn = e.target.closest('[data-wpst-branch-remove]');
			if (!btn) return;
			btn.closest('.wpst-branch').remove();
			writeBranches();
			branchData.dispatchEvent(new Event('input', { bubbles: true }));
		});
		const addBtn = document.querySelector('[data-wpst-branch-add]');
		if (addBtn) {
			addBtn.addEventListener('click', function () {
				const row = addBranch(null);
				writeBranches();
				const first = row.querySelector('input');
				if (first) first.focus();
			});
		}
		if (branchForm) {
			branchForm.addEventListener('reset', function () { setTimeout(renderBranches, 0); });
		}
		renderBranches();
	}

	const seoForm = document.querySelector('.wpst-settings-form[data-group="seo"]');
	if (seoForm) {
		const sepInput = seoForm.querySelector('input[name="separator"]');
		const sepPreview = seoForm.querySelector('.wpst-sep-preview');
		const tplCard = seoForm.querySelector('.wpst-tpl-card');
		// Fallback only if the page carries no sample at all (the server always sends one).
		const sample = { '%title%': '示例文章标题', '%currentyear%': String(new Date().getFullYear()) };
		const sep = function () { return sepInput ? sepInput.value : '-'; };
		// Each pane carries a random real page of its type from this site; the sample above is only the fallback.
		const paneSample = function (pane) {
			if (!pane.wpstSample) {
				let data = null;
				try { data = JSON.parse(pane.getAttribute('data-sample') || 'null'); } catch (e) { data = null; }
				pane.wpstSample = data && data.vars ? data : false;
			}
			return pane.wpstSample || null;
		};
		const render = function (tpl, real) {
			const vals = Object.assign({}, real ? real.vars : sample, {
				'%sep%': sep(),
				'%sitename%': tplCard ? tplCard.getAttribute('data-sitename') : '',
				'%sitedesc%': tplCard ? tplCard.getAttribute('data-sitedesc') : ''
			});
			const out = String(tpl || '')
				.replace(/%[a-z_]+(?:\([^)%]*\))?%/gi, function (m) { return Object.prototype.hasOwnProperty.call(vals, m) ? vals[m] : ''; })
				.replace(/\s+/g, ' ')
				.trim();
			return cleanSep(out, vals['%sep%']);
		};
		// Same as WPST_SEO::clean_text(): drop separators left dangling or doubled by empty variables.
		const cleanSep = function (text, s) {
			if (!s) return text;
			const q = s.replace(/[.*+?^${}()|[\]\\\/]/g, '\\$&');
			return text
				.replace(new RegExp('^(?:' + q + '\\s*)+|(?:\\s*' + q + ')+$', 'g'), '')
				.replace(new RegExp('(' + q + ')(?:\\s*' + q + ')+', 'g'), '$1')
				.trim();
		};
		const syncSep = function () {
			seoForm.querySelectorAll('.wpst-sep-opt').forEach(function (b) {
				const on = b.getAttribute('data-sep') === sep();
				b.classList.toggle('is-active', on);
				b.setAttribute('aria-pressed', on ? 'true' : 'false');
			});
			const postPane = seoForm.querySelector('.wpst-tpl-pane[data-pane="tpl-pt_post"]');
			const postSample = postPane ? paneSample(postPane) : null;
			const sepTitle = postSample && postSample.vars['%title%'] ? postSample.vars['%title%'] : sample['%title%'];
			if (sepPreview) sepPreview.textContent = sepTitle + ' ' + sep() + ' ' + (sepPreview.getAttribute('data-site') || '');
		};
		const syncPreview = function (pane) {
			const t = pane.querySelector('.wpst-tpl-title');
			const d = pane.querySelector('.wpst-tpl-desc');
			const real = paneSample(pane);
			const title = render(t ? t.value : '', real);
			const count = pane.querySelector('.wpst-tpl-count');
			if (count) count.textContent = '预览约 ' + title.length + ' 字';
			const key = (pane.getAttribute('data-pane') || '').replace('tpl-', '');
			const host = tplCard ? tplCard.getAttribute('data-home') : '';
			const source = pane.querySelector('.wpst-serp-source');
			if (real && real.sample) {
				pane.querySelector('.wpst-serp-url').textContent = real.url || host;
				if (source) { source.removeAttribute('data-for'); source.textContent = '站内还没有这类内容，以下是示例'; }
			} else if (real) {
				pane.querySelector('.wpst-serp-url').textContent = real.url || host;
				if (source && source.getAttribute('data-for') !== real.link + '|' + real.label) {
					source.setAttribute('data-for', real.link + '|' + real.label);
					source.innerHTML = '随机取自本站：' + (real.link && key !== '404'
						? '<a href="' + escapeHtml(real.link) + '" target="_blank" rel="noopener">' + escapeHtml(real.label) + '</a>'
						: escapeHtml(real.label));
				}
			} else {
				pane.querySelector('.wpst-serp-url').textContent = host;
				if (source) { source.removeAttribute('data-for'); source.textContent = '示例'; }
			}
			pane.querySelector('.wpst-serp-title').textContent = title || '（标题为空）';
			const desc = d ? render(d.value, real) : '';
			const descEl = pane.querySelector('.wpst-serp-desc');
			descEl.textContent = desc || '描述为空时，搜索引擎会从页面正文里自动摘取。';
			descEl.classList.toggle('is-empty', !desc);
			const hint = pane.querySelector('.wpst-serp-hint');
			if (hint) {
				const usesDesc = /%sitedesc%/i.test((t ? t.value : '') + ' ' + (d ? d.value : ''));
				hint.hidden = !(usesDesc && tplCard && !tplCard.getAttribute('data-sitedesc'));
			}
		};
		const syncAll = function () {
			syncSep();
			seoForm.querySelectorAll('.wpst-tpl-pane').forEach(syncPreview);
		};

		seoForm.querySelectorAll('.wpst-sep-opt').forEach(function (b) {
			b.addEventListener('click', function () {
				if (!sepInput) return;
				sepInput.value = b.getAttribute('data-sep');
				sepInput.dispatchEvent(new Event('input', { bubbles: true }));
				sepInput.dispatchEvent(new Event('change', { bubbles: true }));
			});
		});

		seoForm.querySelectorAll('.wpst-tpl-pane').forEach(function (pane) {
			let target = pane.querySelector('.wpst-tpl-title');
			pane.querySelectorAll('.wpst-tpl-title, .wpst-tpl-desc').forEach(function (f) {
				f.addEventListener('focus', function () { target = f; });
			});
			pane.querySelectorAll('.wpst-var').forEach(function (chip) {
				chip.addEventListener('click', function () {
					if (!target) return;
					const v = chip.getAttribute('data-var');
					const start = typeof target.selectionStart === 'number' ? target.selectionStart : target.value.length;
					const end = typeof target.selectionEnd === 'number' ? target.selectionEnd : start;
					const before = target.value.slice(0, start);
					const pad = before && !/\s$/.test(before) ? ' ' : '';
					target.value = before + pad + v + target.value.slice(end);
					const pos = start + pad.length + v.length;
					target.focus();
					try { target.setSelectionRange(pos, pos); } catch (e) { /* not a text field */ }
					target.dispatchEvent(new Event('input', { bubbles: true }));
				});
			});
		});

		seoForm.querySelectorAll('[data-wpst-serp-shuffle]').forEach(function (btn) {
			const pane = btn.closest('.wpst-tpl-pane');
			const first = paneSample(pane);
			if (!first || first.sample) btn.hidden = true;
			btn.addEventListener('click', async function () {
				await withBusy(btn, async function () {
					try {
						const key = (pane.getAttribute('data-pane') || '').replace('tpl-', '');
						const res = await ajaxCall('wpst_seo_action', { op: 'preview_sample', key: key });
						if (res.sample && res.sample.vars) {
							pane.wpstSample = res.sample;
							syncAll();
						}
					} catch (e) { /* keep the current sample */ }
				});
			});
		});

		seoForm.addEventListener('input', syncAll);
		seoForm.addEventListener('change', syncAll);
		seoForm.addEventListener('reset', function () { setTimeout(syncAll, 0); });
		syncAll();
	}

	const seoCompare = document.getElementById('wpst-seo-compare');
	const seoResult = document.getElementById('wpst-seo-compare-result');
	if (seoCompare && seoResult) {
		seoCompare.addEventListener('click', async function () {
			await withBusy(seoCompare, async function () {
				try {
					const res = await ajaxCall('wpst_seo_action', { op: 'compare' });
					const rows = res.rows || [];
					const badge = document.getElementById('wpst-seo-compare-badge');
					let html = '';
					if (!rows.length) {
						html += '<p class="wpst-log">没有找到已发布的文章。</p>';
						if (badge) badge.innerHTML = '';
					} else {
						const same = rows.filter(function (r) { return r.same; }).length;
						if (badge) badge.innerHTML = badgeHtml(same + ' / ' + rows.length + ' 一致', same === rows.length ? 'success' : 'warning');
						html += '<div class="wpst-table-wrap"><table class="wpst-table wpst-compare"><thead><tr><th>文章</th><th>现在网页上</th><th>本模块输出</th><th>结果</th></tr></thead><tbody>';
						rows.forEach(function (r) {
							const state = !r.fetched ? badgeHtml('无法抓取', 'neutral') : (r.same ? badgeHtml('一致', 'success') : badgeHtml('不同', 'warning'));
							html += '<tr class="' + (r.fetched && !r.same ? 'is-diff' : '') + '"><td><a class="wpst-link" target="_blank" rel="noopener" href="' + escapeHtml(r.url) + '">' + escapeHtml(r.post) + '</a></td>'
								+ '<td><strong>' + escapeHtml(r.live_title) + '</strong><small>' + escapeHtml(r.live_desc) + '</small></td>'
								+ '<td><strong>' + escapeHtml(r.our_title) + '</strong><small>' + escapeHtml(r.our_desc) + '</small></td>'
								+ '<td>' + state + '</td></tr>';
						});
						html += '</tbody></table></div>';
					}
					const vars = Object.keys(res.unsupported || {});
					if (vars.length) {
						html += '<div class="wpst-alert is-warning" role="status"><span>以下变量本模块不支持，输出时会被去掉：'
							+ vars.map(function (v) { return '<code>' + escapeHtml(v) + '</code>（' + res.unsupported[v] + ' 处）'; }).join('，') + '</span></div>';
					} else {
						html += '<p class="wpst-log">✓ 没有发现不支持的变量。</p>';
					}
					const blocks = res.blocks || {};
					const blockNames = Object.keys(blocks);
					if (blockNames.length) {
						html += '<div class="wpst-alert is-warning" role="status"><span>以下文章用了 Rank Math 的区块或短代码。停用 Rank Math 后，这些区块的样式、交互或结构化数据可能失效，内容本身会保留，请逐一检查：<br>'
							+ blockNames.map(function (n) {
								const b = blocks[n];
								return '<strong>' + escapeHtml(n) + '</strong>（' + b.count + ' 篇）：' + b.posts.map(function (p) { return escapeHtml(p.title || ('#' + p.id)); }).join('、');
							}).join('<br>') + '</span></div>';
					} else {
						html += '<p class="wpst-log">✓ 没有文章使用 Rank Math 区块或短代码。</p>';
					}
					seoResult.innerHTML = html;
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}
	const htLoad = document.getElementById('wpst-htaccess-load');
	const htSave = document.getElementById('wpst-htaccess-save');
	const htText = document.getElementById('wpst-htaccess-content');
	const htConfirm = document.getElementById('wpst-htaccess-confirm');
	const htBackups = document.getElementById('wpst-htaccess-backups');
	if (htLoad && htSave && htText && htConfirm && htBackups) {
		let htEditable = false;
		const syncSave = function () { htSave.disabled = !(htEditable && htConfirm.checked); };
		const renderState = function (state) {
			htText.value = state.content || '';
			htEditable = !!state.editable && !!state.writable;
			htText.readOnly = !htEditable;
			syncSave();
			const list = state.backups || [];
			let html = '';
			if (!state.exists) html += '<p>网站根目录还没有 .htaccess 文件，保存后会新建。</p>';
			if (!state.writable) html += '<p>.htaccess 不可写，只能查看。</p>';
			html += list.length ? '<p><strong>备份</strong></p>' : '<p>还没有备份。</p>';
			list.forEach(function (b) {
				const when = new Date(b.time * 1000).toLocaleString();
				html += '<div class="wpst-backup-row"><span>' + escapeHtml(when) + ' · ' + escapeHtml(String(b.size)) + ' B</span>'
					+ (htEditable ? '<button type="button" class="wpst-btn is-ghost" data-backup="' + escapeHtml(b.name) + '">恢复这份</button>' : '') + '</div>';
			});
			htBackups.innerHTML = html;
		};
		htConfirm.addEventListener('change', syncSave);
		htLoad.addEventListener('click', async function () {
			await withBusy(htLoad, async function () {
				try {
					renderState(await ajaxCall('wpst_seo_action', { op: 'htaccess_get' }));
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
		htSave.addEventListener('click', async function () {
			await withBusy(htSave, async function () {
				try {
					const res = await ajaxCall('wpst_seo_action', { op: 'htaccess_save', confirm: htConfirm.checked ? 'true' : '', content: htText.value });
					toast(res.message || '已保存');
					if (res.state) renderState(res.state);
				} catch (err) {
					toast(err.message, true);
					try { renderState(await ajaxCall('wpst_seo_action', { op: 'htaccess_get' })); } catch (e) { /* keep editor as is */ }
				}
			});
		});
		htBackups.addEventListener('click', async function (e) {
			const btn = e.target.closest('[data-backup]');
			if (!btn) return;
			if (!htConfirm.checked) {
				toast('请先勾选「我了解修改 .htaccess 的风险」', true);
				return;
			}
			await withBusy(btn, async function () {
				try {
					const res = await ajaxCall('wpst_seo_action', { op: 'htaccess_restore', confirm: 'true', backup: btn.getAttribute('data-backup') });
					toast(res.message || '已恢复');
					if (res.state) renderState(res.state);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}
	const seoRedirects = document.getElementById('wpst-seo-import-redirects');
	if (seoRedirects) {
		seoRedirects.addEventListener('click', async function () {
			await withBusy(seoRedirects, async function () {
				try {
					const res = await ajaxCall('wpst_seo_action', { op: 'import_redirects' });
					toast(res.message || '已导入');
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}
	const seoExport = document.getElementById('wpst-seo-export');
	if (seoExport) {
		seoExport.addEventListener('click', async function () {
			await withBusy(seoExport, async function () {
				try {
					const res = await ajaxCall('wpst_seo_action', { op: 'export' });
					const blob = new Blob([res.json], { type: 'application/json' });
					const a = document.createElement('a');
					a.href = URL.createObjectURL(blob);
					a.download = res.filename || 'wpst-seo-settings.json';
					document.body.appendChild(a);
					a.click();
					setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}
	const seoImportFile = document.getElementById('wpst-seo-import-file');
	if (seoImportFile) {
		seoImportFile.addEventListener('change', async function () {
			const file = seoImportFile.files && seoImportFile.files[0];
			if (!file) return;
			try {
				const text = await file.text();
				const res = await ajaxCall('wpst_seo_action', { op: 'import_settings', json: text });
				toast(res.message || '已导入');
				if (res.reload) setTimeout(function () { window.location.reload(); }, 800);
			} catch (err) {
				toast(err.message, true);
			}
			seoImportFile.value = '';
		});
	}
})();
