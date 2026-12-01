/**
 * Anti-spam JavaScript check: adds a hidden token field to comment forms on submit.
 * Bots that post without running JavaScript do not send it.
 */
(function () {
	var cfg = window.wpstAntispam || {};
	if (!cfg.t || !cfg.n) return;
	var sel = '#commentform,form[action*="wp-comments-post.php"]';
	function add(f) {
		if (f.querySelector('input[name="' + cfg.n + '"]')) return;
		var i = document.createElement('input');
		i.type = 'hidden';
		i.name = cfg.n;
		i.value = cfg.t.split('').reverse().join('');
		f.appendChild(i);
	}
	function all() { document.querySelectorAll(sel).forEach(add); }
	document.addEventListener('submit', function (e) {
		var f = e.target;
		if (f && f.matches && f.matches(sel)) add(f);
	}, true);
	if (document.readyState !== 'loading') { all(); } else { document.addEventListener('DOMContentLoaded', all); }
})();
