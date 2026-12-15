/* WordPress gives a remembered imgsize priority over the site default. Set only the
 * initial size of a new image in the article body, before the author makes a choice. */
(function (media) {
	'use strict';
	if (!media || !media.editor || !media.controller || !media.controller.Library) return;

	var library = media.controller.Library.prototype;
	var defaults = library.defaultDisplaySettings;
	if (typeof defaults !== 'function') return;

	library.defaultDisplaySettings = function (attachment) {
		var settings = defaults.apply(this, arguments);
		var frame = media.editor.get('content');
		if (frame && frame.states.get('insert') === this && this.isImageAttachment(attachment)) {
			settings.size = 'full';
		}
		return settings;
	};
})(window.wp && window.wp.media);
