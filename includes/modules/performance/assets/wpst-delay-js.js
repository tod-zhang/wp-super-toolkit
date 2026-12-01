/**
 * Delay JS loader: runs the scripts the page optimizer marked as type="wpstlazyloadscript"
 * on the first user interaction (or after the configured fallback timeout / on idle).
 * Settings come from the data-timeout (ms) and data-idle attributes of this script tag.
 */
(function () {
	var me = document.currentScript,
		timeout = me ? parseInt(me.getAttribute('data-timeout') || '0', 10) : 0,
		useIdle = !!(me && me.getAttribute('data-idle') === '1'),
		loaded = false,
		winLoaded = document.readyState === 'complete',
		ev = ['keydown', 'mousedown', 'mousemove', 'pointerdown', 'touchmove', 'touchstart', 'touchend', 'wheel', 'scroll'],
		queue = [],
		patched = [];
	window.addEventListener('load', function () { winLoaded = true; });
	function fired(t, n) {
		if (n === 'DOMContentLoaded') return document.readyState !== 'loading';
		if (n === 'load' && t === window) return winLoaded;
		return false;
	}
	function patch(t) {
		var orig = t.addEventListener;
		patched.push([t, orig]);
		t.addEventListener = function (n, f, o) {
			if (f && fired(t, n)) { queue.push([t, n, f]); return; }
			return orig.call(this, n, f, o);
		};
	}
	function unpatch() { patched.forEach(function (p) { p[0].addEventListener = p[1]; }); }
	function flush() {
		for (var i = 0; i < queue.length; i++) {
			var q = queue[i];
			try {
				var e = new Event(q[1]);
				if (typeof q[2] === 'function') { q[2].call(q[0], e); } else if (q[2].handleEvent) { q[2].handleEvent(e); }
			} catch (err) { setTimeout(function () { throw err; }); }
		}
		queue = [];
		unpatch();
		window.dispatchEvent(new Event('wpst-scripts-loaded'));
	}
	function trigger(e) {
		if (e && e.type === 'mousemove' && !e.movementX && !e.movementY) return;
		run();
	}
	function run() {
		if (loaded) return;
		loaded = true;
		ev.forEach(function (e) { window.removeEventListener(e, trigger, { passive: true }); });
		patch(document);
		patch(window);
		var list = Array.prototype.slice.call(document.querySelectorAll("script[type='wpstlazyloadscript']"));
		(function next(i) {
			if (i >= list.length) { flush(); return; }
			var old = list[i], s = document.createElement('script');
			Array.prototype.forEach.call(old.attributes, function (a) {
				if (a.name === 'type') return;
				if (a.name === 'data-wpst-type') { s.type = a.value; return; }
				if (a.name === 'data-wpst-src') { s.src = a.value; } else { s.setAttribute(a.name, a.value); }
			});
			if (s.src) {
				s.async = false;
				s.onload = s.onerror = function () { next(i + 1); };
				old.parentNode.replaceChild(s, old);
			} else {
				s.text = old.textContent;
				old.parentNode.replaceChild(s, old);
				next(i + 1);
			}
		})(0);
	}
	ev.forEach(function (e) { window.addEventListener(e, trigger, { passive: true }); });
	if (useIdle) {
		var idle = function () { (window.requestIdleCallback || function (f) { setTimeout(f, 1); })(run, { timeout: 3000 }); };
		if (winLoaded) { idle(); } else { window.addEventListener('load', idle); }
	} else if (timeout > 0) {
		setTimeout(run, timeout);
	}
})();
