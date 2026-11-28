(function () {
	'use strict';

	if (typeof window.WPSTAdmin === 'undefined') {
		return;
	}

	const cfg = window.WPSTAdmin;
	let cmInstance = null;
	let stopBulkImg = false;

	function toast(msg, isError) {
		const el = document.getElementById('wpst-toast');
		if (!el) return;
		el.textContent = msg;
		el.className = 'wpst-toast' + (isError ? ' is-error' : '');
		el.style.display = 'inline-block';
		clearTimeout(el._timer);
		el._timer = setTimeout(function () {
			el.style.display = 'none';
		}, 3500);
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
		return String(s || '').replace(/[&<>"']/g, function (c) {
			return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
		});
	}

	// 1. Generic settings forms saver.
	document.querySelectorAll('.wpst-settings-form').forEach(function (form) {
		form.addEventListener('submit', async function (e) {
			e.preventDefault();
			const group = form.getAttribute('data-group');
			const data = {};
			form.querySelectorAll('input, select, textarea').forEach(function (el) {
				if (!el.name) return;
				if (el.type === 'checkbox') {
					data[el.name] = el.checked;
				} else if (el.type === 'number') {
					data[el.name] = parseInt(el.value || '0', 10);
				} else {
					data[el.name] = el.value;
				}
			});
			try {
				const out = await ajaxCall('wpst_save_settings', { group: group, data: JSON.stringify(data) });
				toast(out.message || '已保存');
			} catch (err) {
				toast(err.message, true);
			}
		});
	});

	// 2. Code Snippets Manager UI.
	async function loadSnippets() {
		const tbody = document.querySelector('#wpst-snippets-table tbody');
		if (!tbody) return;
		try {
			const items = await restCall('code-snippets/v1/snippets');
			if (!items.length) {
				tbody.innerHTML = '<tr><td colspan="6">暂无代码片段，点击右上角「新建代码片段」开始。</td></tr>';
				return;
			}
			tbody.innerHTML = items.map(function (s) {
				const badge = s.active
					? '<span class="wpst-badge wpst-badge-on">已启用</span>'
					: '<span class="wpst-badge wpst-badge-off">未启用</span>';
				return '<tr>' +
					'<td>' + s.id + '</td>' +
					'<td><strong>' + escapeHtml(s.name || '(未命名)') + '</strong><br><small style="color:#646970;">' + escapeHtml(s.description || '') + '</small></td>' +
					'<td><code>' + escapeHtml(s.scope) + '</code></td>' +
					'<td>' + s.priority + '</td>' +
					'<td>' + badge + '</td>' +
					'<td>' +
						'<button type="button" class="button button-small wpst-sn-toggle" data-id="' + s.id + '" data-active="' + (s.active ? '1' : '0') + '">' + (s.active ? '停用' : '启用') + '</button> ' +
						'<button type="button" class="button button-small wpst-sn-edit" data-id="' + s.id + '">编辑</button> ' +
						'<button type="button" class="button button-small wpst-sn-del" data-id="' + s.id + '">删除</button>' +
					'</td></tr>';
			}).join('');
		} catch (err) {
			tbody.innerHTML = '<tr><td colspan="6">' + escapeHtml(err.message) + '</td></tr>';
		}
	}

	function openSnippetEditor(s) {
		const card = document.getElementById('wpst-snippet-editor-card');
		if (!card) return;
		card.style.display = 'block';
		document.getElementById('wpst-snippet-editor-title').textContent = s ? ('编辑代码片段 #' + s.id) : '新建代码片段';
		document.getElementById('wpst-snippet-id').value = s ? s.id : 0;
		document.getElementById('wpst-snippet-name').value = s ? (s.name || '') : '';
		document.getElementById('wpst-snippet-scope').value = s ? (s.scope || 'global') : 'global';
		document.getElementById('wpst-snippet-priority').value = s ? (s.priority || 10) : 10;
		document.getElementById('wpst-snippet-tags').value = s && Array.isArray(s.tags) ? s.tags.join(', ') : '';
		document.getElementById('wpst-snippet-desc').value = s ? (s.description || '') : '';
		document.getElementById('wpst-snippet-active').checked = s ? !!s.active : false;

		const textarea = document.getElementById('wpst-snippet-code');
		textarea.value = s ? (s.code || '') : '';
		if (window.wp && wp.codeEditor && cfg.codeMirror && !cmInstance) {
			cmInstance = wp.codeEditor.initialize(textarea, cfg.codeMirror);
		}
		if (cmInstance && cmInstance.codemirror) {
			cmInstance.codemirror.setValue(textarea.value);
		}
		card.scrollIntoView({ behavior: 'smooth' });
	}

	if (cfg.activeTab === 'snippets') {
		loadSnippets();
		const btnNew = document.getElementById('wpst-snippet-new');
		if (btnNew) btnNew.addEventListener('click', function () { openSnippetEditor(null); });
		const btnCancel = document.getElementById('wpst-snippet-cancel');
		if (btnCancel) btnCancel.addEventListener('click', function () { document.getElementById('wpst-snippet-editor-card').style.display = 'none'; });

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
				try {
					if (id > 0) {
						await restCall('code-snippets/v1/snippets/' + id, 'PUT', payload);
					} else {
						await restCall('code-snippets/v1/snippets', 'POST', payload);
					}
					toast('代码片段已保存');
					document.getElementById('wpst-snippet-editor-card').style.display = 'none';
					loadSnippets();
				} catch (err) {
					toast(err.message, true);
				}
			});
		}

		const table = document.getElementById('wpst-snippets-table');
		if (table) {
			table.addEventListener('click', async function (e) {
				const t = e.target;
				const id = t.getAttribute && t.getAttribute('data-id');
				if (!id) return;
				try {
					if (t.classList.contains('wpst-sn-toggle')) {
						const active = t.getAttribute('data-active') === '1';
						await restCall('code-snippets/v1/snippets/' + id + '/' + (active ? 'deactivate' : 'activate'), 'POST');
						toast(active ? '已停用' : '已启用');
						loadSnippets();
					} else if (t.classList.contains('wpst-sn-edit')) {
						const item = await restCall('code-snippets/v1/snippets/' + id);
						openSnippetEditor(item);
					} else if (t.classList.contains('wpst-sn-del')) {
						if (!confirm('确认删除代码片段 #' + id + '？')) return;
						await restCall('code-snippets/v1/snippets/' + id, 'DELETE');
						toast('已删除');
						loadSnippets();
					}
				} catch (err) {
					toast(err.message, true);
				}
			});
		}
	}

	// 3. Redirection Manager UI.
	async function loadRedirects() {
		const tbody = document.querySelector('#wpst-redir-table tbody');
		if (!tbody) return;
		try {
			const res = await restCall('redirection/v1/redirect?per_page=100');
			const items = res.items || [];
			if (!items.length) {
				tbody.innerHTML = '<tr><td colspan="7">暂无重定向规则。</td></tr>';
				return;
			}
			tbody.innerHTML = items.map(function (r) {
				const target = (r.action_data && r.action_data.url) ? r.action_data.url : '';
				const badge = r.enabled
					? '<span class="wpst-badge wpst-badge-on">启用</span>'
					: '<span class="wpst-badge wpst-badge-off">停用</span>';
				return '<tr>' +
					'<td>' + r.id + '</td>' +
					'<td><code>' + escapeHtml(r.url) + '</code>' + (r.regex ? ' <span class="wpst-badge wpst-badge-off">正则</span>' : '') + '</td>' +
					'<td><code>' + escapeHtml(target) + '</code></td>' +
					'<td>' + r.action_code + '</td>' +
					'<td>' + r.hits + '</td>' +
					'<td>' + badge + '</td>' +
					'<td>' +
						'<button type="button" class="button button-small wpst-rd-toggle" data-id="' + r.id + '" data-en="' + (r.enabled ? '1' : '0') + '">' + (r.enabled ? '停用' : '启用') + '</button> ' +
						'<button type="button" class="button button-small wpst-rd-del" data-id="' + r.id + '">删除</button>' +
					'</td></tr>';
			}).join('');
		} catch (err) {
			tbody.innerHTML = '<tr><td colspan="7">' + escapeHtml(err.message) + '</td></tr>';
		}
	}

	async function loadRedirSub(sub) {
		if (sub === 'rules') return loadRedirects();
		if (sub === 'groups') {
			const res = await restCall('redirection/v1/group');
			const tb = document.querySelector('#wpst-groups-table tbody');
			tb.innerHTML = (res.items || []).map(function (g) {
				return '<tr><td>' + g.id + '</td><td>' + escapeHtml(g.name) + '</td><td>' + escapeHtml(g.moduleName) + '</td><td>' + g.redirects + '</td><td>' + (g.enabled ? '启用' : '停用') + '</td></tr>';
			}).join('');
		} else if (sub === 'logs') {
			const res = await restCall('redirection/v1/log?per_page=50');
			const tb = document.querySelector('#wpst-logs-table tbody');
			tb.innerHTML = (res.items || []).map(function (l) {
				return '<tr><td>' + escapeHtml(l.created) + '</td><td><code>' + escapeHtml(l.url) + '</code></td><td><code>' + escapeHtml(l.sent_to) + '</code></td><td>' + escapeHtml(l.http_code) + '</td><td>' + escapeHtml(l.ip) + '</td></tr>';
			}).join('') || '<tr><td colspan="5">暂无日志。</td></tr>';
		} else if (sub === '404') {
			const res = await restCall('redirection/v1/404?per_page=50');
			const tb = document.querySelector('#wpst-404-table tbody');
			tb.innerHTML = (res.items || []).map(function (l) {
				return '<tr><td>' + escapeHtml(l.created) + '</td><td><code>' + escapeHtml(l.url) + '</code></td><td>' + escapeHtml(l.referrer) + '</td><td>' + escapeHtml(l.ip) + '</td><td><button type="button" class="button button-small wpst-404-to-redir" data-url="' + escapeHtml(l.url) + '">添加重定向</button></td></tr>';
			}).join('') || '<tr><td colspan="5">暂无 404 记录。</td></tr>';
		}
	}

	if (cfg.activeTab === 'redirection') {
		loadRedirects();
		document.querySelectorAll('#wpst-redir-subtabs button').forEach(function (btn) {
			btn.addEventListener('click', function () {
				const sub = btn.getAttribute('data-sub');
				document.querySelectorAll('#wpst-redir-subtabs button').forEach(function (b) { b.classList.remove('button-primary'); });
				btn.classList.add('button-primary');
				document.querySelectorAll('.wpst-redir-pane').forEach(function (p) {
					p.style.display = p.getAttribute('data-pane') === sub ? 'block' : 'none';
				});
				loadRedirSub(sub);
			});
		});

		const rForm = document.getElementById('wpst-redir-form');
		if (rForm) {
			rForm.addEventListener('submit', async function (e) {
				e.preventDefault();
				const payload = {
					url: document.getElementById('wpst-redir-url').value,
					action_data: { url: document.getElementById('wpst-redir-target').value },
					action_type: 'url',
					action_code: parseInt(document.getElementById('wpst-redir-code').value, 10),
					match_type: 'url',
					regex: document.getElementById('wpst-redir-regex').checked,
					match_data: {
						source: {
							flag_query: document.getElementById('wpst-redir-query').value,
							flag_regex: document.getElementById('wpst-redir-regex').checked
						}
					}
				};
				try {
					await restCall('redirection/v1/redirect', 'POST', payload);
					toast('已添加重定向规则');
					rForm.reset();
					loadRedirects();
				} catch (err) {
					toast(err.message, true);
				}
			});
		}

		const rTable = document.getElementById('wpst-redir-table');
		if (rTable) {
			rTable.addEventListener('click', async function (e) {
				const t = e.target;
				const id = parseInt(t.getAttribute && t.getAttribute('data-id') || '0', 10);
				if (!id) return;
				try {
					if (t.classList.contains('wpst-rd-toggle')) {
						const en = t.getAttribute('data-en') === '1';
						await restCall('redirection/v1/bulk/redirect/' + (en ? 'disable' : 'enable'), 'POST', { items: [id] });
						toast(en ? '已停用' : '已启用');
						loadRedirects();
					} else if (t.classList.contains('wpst-rd-del')) {
						await restCall('redirection/v1/bulk/redirect/delete', 'POST', { items: [id] });
						toast('已删除');
						loadRedirects();
					}
				} catch (err) {
					toast(err.message, true);
				}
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
				try {
					const content = document.getElementById('wpst-redir-io-text').value;
					const res = await restCall('redirection/v1/import/file/1', 'POST', { content: content });
					toast('成功导入 ' + res.imported + ' 条规则');
				} catch (err) {
					toast(err.message, true);
				}
			});
		}
	}

	// 4. Bulk Auto Featured Image Backfill.
	const bulkThumbBtn = document.getElementById('wpst-run-bulk-featured');
	if (bulkThumbBtn) {
		bulkThumbBtn.addEventListener('click', async function () {
			bulkThumbBtn.disabled = true;
			const prog = document.getElementById('wpst-featured-progress');
			const bar = prog.querySelector('.wpst-progress-bar');
			const log = document.getElementById('wpst-featured-log');
			prog.style.display = 'block';
			let totalUpdated = 0;
			try {
				while (true) {
					const res = await ajaxCall('wpst_bulk_featured', {});
					totalUpdated += res.updated;
					document.getElementById('wpst-missing-thumb-count').textContent = String(res.remaining);
					log.textContent = '本批处理 ' + res.processed + ' 篇，累计成功补全 ' + totalUpdated + ' 篇，剩余 ' + res.remaining + ' 篇...';
					if (res.processed === 0 || res.remaining === 0) {
						bar.style.width = '100%';
						break;
					}
					bar.style.width = '65%';
				}
				toast('批量补全完成，共设置 ' + totalUpdated + ' 篇特色图片');
			} catch (err) {
				toast(err.message, true);
			} finally {
				bulkThumbBtn.disabled = false;
			}
		});
	}

	// 5. Bulk Image Optimizer & Media Library buttons.
	const bulkImgBtn = document.getElementById('wpst-run-bulk-images');
	const stopImgBtn = document.getElementById('wpst-stop-bulk-images');
	if (bulkImgBtn) {
		bulkImgBtn.addEventListener('click', async function () {
			stopBulkImg = false;
			bulkImgBtn.disabled = true;
			if (stopImgBtn) stopImgBtn.style.display = 'inline-block';
			const prog = document.getElementById('wpst-img-progress');
			const bar = prog.querySelector('.wpst-progress-bar');
			const log = document.getElementById('wpst-img-bulk-log');
			prog.style.display = 'block';

			try {
				while (!stopBulkImg) {
					const res = await ajaxCall('wpst_bulk_optimize_images', {});
					const st = res.stats || {};
					document.getElementById('wpst-img-done').textContent = String(st.optimized_images || 0);
					document.getElementById('wpst-img-pending').textContent = String(st.pending_images || 0);
					const pct = st.total_images > 0 ? Math.round((st.optimized_images / st.total_images) * 100) : 100;
					bar.style.width = pct + '%';
					log.textContent = '已完成 ' + (st.optimized_images || 0) + ' / ' + (st.total_images || 0) + ' 张图片（平均节省 ' + (st.percent_saved || 0) + '%）' + (st.failed_images ? '，' + st.failed_images + ' 张失败（可在媒体库重试）' : '');
					if (!res.processed || !st.pending_images) {
						break;
					}
				}
				toast(stopBulkImg ? '已暂停批量优化' : '媒体库全部图片优化完成！');
			} catch (err) {
				toast(err.message, true);
			} finally {
				bulkImgBtn.disabled = false;
				if (stopImgBtn) stopImgBtn.style.display = 'none';
			}
		});
	}
	if (stopImgBtn) {
		stopImgBtn.addEventListener('click', function () { stopBulkImg = true; });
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

	// 6. Performance Cache & DB Cleaner actions.
	document.querySelectorAll('.wpst-cache-btn').forEach(function (btn) {
		btn.addEventListener('click', async function () {
			btn.disabled = true;
			try {
				const res = await ajaxCall('wpst_cache_action', { cache_action: btn.getAttribute('data-act') });
				toast(res.message || '操作已完成');
			} catch (err) {
				toast(err.message, true);
			} finally {
				btn.disabled = false;
			}
		});
	});

	const dbBtn = document.getElementById('wpst-run-db-clean');
	if (dbBtn) {
		dbBtn.addEventListener('click', async function () {
			const targets = [];
			document.querySelectorAll('#wpst-db-cleaner-box input[type="checkbox"]:checked').forEach(function (cb) {
				targets.push(cb.value);
			});
			dbBtn.disabled = true;
			try {
				const res = await ajaxCall('wpst_db_clean', { targets: JSON.stringify(targets) });
				toast(res.message || '数据库清理完成');
				location.reload();
			} catch (err) {
				toast(err.message, true);
			} finally {
				dbBtn.disabled = false;
			}
		});
	}

	// 7. Import legacy Rank Math redirections into Redirection module.
	const rmImpBtn = document.getElementById('wpst-import-rm-redirects');
	if (rmImpBtn) {
		rmImpBtn.addEventListener('click', async function () {
			rmImpBtn.disabled = true;
			try {
				const res = await ajaxCall('wpst_import_rm_redirects', {});
				toast(res.message || ('导入成功：' + res.imported + ' 条'));
			} catch (err) {
				toast(err.message, true);
			} finally {
				rmImpBtn.disabled = false;
			}
		});
	}

	// 8. Check GitHub Releases for newer plugin version.
	const ghCheckBtn = document.getElementById('wpst-check-gh-update');
	if (ghCheckBtn) {
		ghCheckBtn.addEventListener('click', async function () {
			ghCheckBtn.disabled = true;
			const statusEl = document.getElementById('wpst-gh-update-status');
			if (statusEl) statusEl.textContent = '正在连接 GitHub API 检查最新 Release...';
			try {
				const res = await ajaxCall('wpst_check_github_update', {});
				if (statusEl) statusEl.textContent = res.message || '';
				toast(res.message || '检查完成');
			} catch (err) {
				if (statusEl) statusEl.textContent = err.message;
				toast(err.message, true);
			} finally {
				ghCheckBtn.disabled = false;
			}
		});
	}
})();
