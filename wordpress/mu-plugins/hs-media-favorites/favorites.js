/*
 * Shared media favourites: a star on every library tile (modal and Media Library grid) and an
 * «Избранное» tab next to «Загрузить файлы» / «Библиотека файлов» in the media modal.
 */
(function (wp, _, settings) {
	'use strict';
	if (!wp || !wp.media || !wp.media.view || !settings) return;

	var media = wp.media;
	var labels = settings.labels;
	var TAB = 'hs-favorites';
	var speak = function (text) {
		if (wp.a11y && wp.a11y.speak) wp.a11y.speak(text);
	};

	// Star on every library tile. Core skips selection for clicks on <button>, so the star
	// never selects the file; the tile re-renders on model change and gets a fresh star.
	var Library = media.view.Attachment.Library;
	var render = Library.prototype.render;
	Library.prototype.events = _.extend({}, Library.prototype.events, {
		'click .hs-media-fav': 'hsToggleFavorite'
	});
	Library.prototype.render = function () {
		render.apply(this, arguments);
		if (this.model.get('id') && !this.model.get('uploading')) {
			var on = !!this.model.get('hsFavorite');
			var star = document.createElement('button');
			star.type = 'button';
			star.className = 'hs-media-fav';
			star.setAttribute('aria-pressed', on ? 'true' : 'false');
			star.setAttribute('aria-label', on ? labels.remove : labels.add);
			star.title = on ? labels.remove : labels.add;
			star.innerHTML = '<span class="dashicons dashicons-star-' + (on ? 'filled' : 'empty') + '" aria-hidden="true"></span>';
			(this.el.querySelector('.attachment-preview') || this.el).appendChild(star);
		}
		return this;
	};
	Library.prototype.hsToggleFavorite = function (event) {
		event.preventDefault();
		event.stopPropagation();
		var model = this.model;
		var star = event.currentTarget;
		var next = !model.get('hsFavorite');
		star.disabled = true;
		wp.ajax.post(settings.action, { id: model.get('id'), favorite: next ? 1 : 0, nonce: settings.nonce })
			.done(function (data) {
				model.set('hsFavorite', !!data.favorite);
				speak(data.favorite ? labels.added : labels.removed);
			})
			.fail(function (data) {
				star.disabled = false;
				speak((data && data.message) || labels.error);
				window.alert((data && data.message) || labels.error);
			});
	};

	// «Избранное» tab in every frame with the library router (Add Media, inline image, featured image…).
	var Select = media.view.MediaFrame.Select;
	var bindHandlers = Select.prototype.bindHandlers;
	var browseRouter = Select.prototype.browseRouter;
	Select.prototype.bindHandlers = function () {
		bindHandlers.apply(this, arguments);
		this.on('content:create:' + TAB, this.hsFavoritesContent, this);
	};
	Select.prototype.browseRouter = function (routerView) {
		browseRouter.apply(this, arguments);
		routerView.set(TAB, { text: labels.tab, priority: 60 });
	};
	Select.prototype.hsFavoritesContent = function (contentRegion) {
		var state = this.state();
		var library = state.get('library');
		// Same type/search/order as the library, limited to favourites on the server. A file
		// unstarred here leaves the tab at once; each visit loads a fresh list.
		var props = _.extend({}, library ? library.props.toJSON() : {}, { hsFavorite: true, query: true });
		var collection = new media.model.Attachments(null, {
			props: props,
			filters: {
				hsFavorite: function (attachment) {
					return !!attachment.get('hsFavorite');
				}
			}
		});

		this.$el.removeClass('hide-toolbar');
		contentRegion.view = new media.view.AttachmentsBrowser({
			controller: this,
			collection: collection,
			selection: state.get('selection'),
			model: state,
			sortable: false,
			search: state.get('searchable'),
			filters: state.get('filterable'),
			date: state.get('date'),
			display: state.has('display') ? state.get('display') : state.get('displaySettings'),
			dragInfo: state.get('dragInfo'),
			idealColumnWidth: state.get('idealColumnWidth'),
			suggestedWidth: state.get('suggestedWidth'),
			suggestedHeight: state.get('suggestedHeight'),
			AttachmentView: state.get('AttachmentView')
		});
	};
})(window.wp, window._, window.hsMediaFavorites);
