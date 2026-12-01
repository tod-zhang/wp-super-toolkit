/**
 * Hover / touch link prefetcher: adds <link rel="prefetch"> for same-origin links the
 * visitor is about to open, so the next page loads from the browser cache.
 */
(function () {
	var done = {}, t;
	function pref(a) {
		if (!a || !a.href || done[a.href]) return;
		if (a.origin !== location.origin || a.pathname === location.pathname || a.href.indexOf('/wp-admin') !== -1 || a.href.indexOf('#') !== -1) return;
		done[a.href] = 1;
		var l = document.createElement('link');
		l.rel = 'prefetch';
		l.href = a.href;
		document.head.appendChild(l);
	}
	document.addEventListener('mouseover', function (e) {
		var a = e.target.closest && e.target.closest('a');
		if (!a) return;
		t = setTimeout(function () { pref(a); }, 65);
	}, { passive: true });
	document.addEventListener('mouseout', function () { clearTimeout(t); }, { passive: true });
	document.addEventListener('touchstart', function (e) {
		var a = e.target.closest && e.target.closest('a');
		if (a) pref(a);
	}, { passive: true });
})();
