/**
 * YouTube facade: replaces the lightweight thumbnail placeholder with the real
 * (privacy-enhanced youtube-nocookie.com) player only when the visitor clicks it.
 */
(function () {
	document.addEventListener('click', function (e) {
		var box = e.target.closest && e.target.closest('.wpst-yt-facade');
		if (!box) return;
		var f = document.createElement('iframe');
		f.src = box.getAttribute('data-src');
		f.setAttribute('frameborder', '0');
		f.setAttribute('allow', 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture');
		f.setAttribute('allowfullscreen', '1');
		f.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;border:0;';
		box.innerHTML = '';
		box.appendChild(f);
	});
})();
