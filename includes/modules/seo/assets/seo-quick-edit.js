/* Fill the SEO fields of Quick Edit from the hidden column data. */
(function ($) {
	if (typeof inlineEditPost === 'undefined') return;
	var orig = inlineEditPost.edit;
	inlineEditPost.edit = function (id) {
		orig.apply(this, arguments);
		var postId = typeof id === 'object' ? parseInt(this.getId(id), 10) : parseInt(id, 10);
		if (!postId) return;
		var raw = $('#post-' + postId).find('.wpst-seo-raw');
		var row = $('#edit-' + postId);
		row.find('.wpst-seo-qe-title').val(raw.attr('data-title') || '');
		row.find('.wpst-seo-qe-desc').val(raw.attr('data-desc') || '');
		row.find('.wpst-seo-qe-noindex').prop('checked', raw.attr('data-noindex') === '1');
	};
})(jQuery);
