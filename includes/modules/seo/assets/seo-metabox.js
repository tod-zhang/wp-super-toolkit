/* SEO meta box: tabs, length counters, search preview, Twitter toggle. */
(function () {
	var box = document.getElementById('wpst-seo');
	if (!box) return;
	box.querySelectorAll('.wpst-seo-tabs button').forEach(function (b) {
		b.addEventListener('click', function () {
			box.querySelectorAll('.wpst-seo-tabs button').forEach(function (x) { x.classList.toggle('is-on', x === b); });
			box.querySelectorAll('.wpst-seo-pane').forEach(function (p) { p.hidden = p.getAttribute('data-pane') !== b.getAttribute('data-pane'); });
		});
	});
	var pvT = document.getElementById('wpst-seo-pv-title'), pvD = document.getElementById('wpst-seo-pv-desc');
	var baseT = pvT.textContent, baseD = pvD.textContent;
	function upd() {
		box.querySelectorAll('.wpst-seo-count').forEach(function (c) {
			var f = document.getElementById(c.getAttribute('data-for')), n = f.value.length, max = +c.getAttribute('data-max');
			c.textContent = n ? n + ' / ' + max : '';
			c.classList.toggle('is-over', n > max);
		});
		var t = document.getElementById('wpst-seo-title').value, d = document.getElementById('wpst-seo-desc').value;
		pvT.textContent = t && t.indexOf('%') < 0 ? t : baseT;
		pvD.textContent = d && d.indexOf('%') < 0 ? d : baseD;
	}
	box.addEventListener('input', upd);
	var same = box.querySelector('[name="wpst_seo_tw_same"]'), tw = box.querySelector('[data-wpst-tw]');
	same.addEventListener('change', function () { tw.hidden = same.checked; });
	upd();
})();
