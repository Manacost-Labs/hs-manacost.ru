/* Live search for hs-manacost.ru: header dropdown, mobile overlay and mobile menu field share one engine. */
( function () {
	'use strict';

	var config = window.hsSearch || {};
	var endpoint = config.endpoint || '/wp-json/hs-search/v1/suggest';
	var RECENT_KEY = 'hs-search-recent';
	var MIN_LENGTH = 2;
	var DELAY = 130;
	var CACHE_TTL = 120000;
	var responses = new Map();
	var responseExpiry = new WeakMap();
	// The theme's tdAjaxSearch (where it is still on the page) binds keydown/click on the same elements with jQuery.
	// Capture-phase listeners on document run first and stop the event there, so only this script reacts.
	var keyHandlers = new Map();
	var clickHandlers = new Map();
	document.addEventListener( 'keydown', function ( event ) {
		var handler = keyHandlers.get( event.target );
		if ( handler ) {
			event.stopPropagation();
			handler( event );
		}
	}, true );
	document.addEventListener( 'click', function ( event ) {
		var handled = false;
		clickHandlers.forEach( function ( handler, node ) {
			if ( ! handled && node.contains( event.target ) ) {
				handled = true;
				event.stopPropagation();
				handler( event );
			}
		} );
	}, true );
	var uid = 0;
	var SHORTCUTS = [
		[ 'Лента колод', '/hearthstone-top-decks/' ],
		[ 'Новости', '/category/novosti/' ],
		[ 'Гайды', '/category/gajdy-hearthstone/' ],
		[ 'Мета-отчёт недели', '/category/meta-game/' ]
	];

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( undefined !== text ) {
			node.textContent = text;
		}
		return node;
	}

	function readRecent() {
		try {
			var list = JSON.parse( window.localStorage.getItem( RECENT_KEY ) || '[]' );
			return Array.isArray( list ) ? list.filter( function ( item ) { return 'string' === typeof item; } ).slice( 0, 6 ) : [];
		} catch ( e ) {
			return [];
		}
	}

	function remember( query ) {
		query = ( query || '' ).trim();
		if ( query.length < MIN_LENGTH ) {
			return;
		}
		try {
			var list = readRecent().filter( function ( item ) { return item.toLowerCase() !== query.toLowerCase(); } );
			list.unshift( query );
			window.localStorage.setItem( RECENT_KEY, JSON.stringify( list.slice( 0, 6 ) ) );
		} catch ( e ) {}
	}

	function fold( text ) {
		return text.toLowerCase().replace( /ё/g, 'е' );
	}

	// Title with query words marked; built from text nodes only.
	function highlighted( title, query ) {
		var span = el( 'span', 'hss-title' );
		var words = fold( query ).split( /[^0-9a-zа-я]+/i ).filter( function ( word ) { return word.length >= 2; } );
		if ( ! words.length ) {
			span.textContent = title;
			return span;
		}
		var folded = fold( title );
		var marks = [];
		words.forEach( function ( word ) {
			var stem = word.length > 4 ? word.slice( 0, word.length - 1 ) : word;
			var re = new RegExp( '(^|[^0-9a-zа-я])(' + stem.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) + '[0-9a-zа-я]*)', 'gi' );
			var match;
			while ( ( match = re.exec( folded ) ) ) {
				marks.push( [ match.index + match[ 1 ].length, match.index + match[ 1 ].length + match[ 2 ].length ] );
			}
		} );
		marks.sort( function ( a, b ) { return a[ 0 ] - b[ 0 ]; } );
		var position = 0;
		marks.forEach( function ( mark ) {
			if ( mark[ 0 ] < position ) {
				return;
			}
			span.appendChild( document.createTextNode( title.slice( position, mark[ 0 ] ) ) );
			span.appendChild( el( 'mark', '', title.slice( mark[ 0 ], mark[ 1 ] ) ) );
			position = mark[ 1 ];
		} );
		span.appendChild( document.createTextNode( title.slice( position ) ) );
		return span;
	}

	function validItems( items ) {
		return Array.isArray( items ) && items.every( function ( item ) {
			return item && 'string' === typeof item.title && 'string' === typeof item.url;
		} );
	}

	function readyResponse( data, type ) {
		if ( ! data || true !== data.ready || 'string' !== typeof data.q || ( data.used && 'string' !== typeof data.used ) ) {
			return false;
		}
		if ( 'all' !== type ) {
			return validItems( data[ type ] ) && 'boolean' === typeof data.more;
		}
		return data.counts && Number.isInteger( data.counts.posts ) && Number.isInteger( data.counts.decks ) &&
			validItems( data.posts ) && validItems( data.decks ) && ( ! data.sections || validItems( data.sections ) );
	}

	function request( query, type, offset ) {
		var key = type + '|' + offset + '|' + query.toLowerCase();
		var cached = responses.get( key );
		if ( cached && responseExpiry.get( cached ) > Date.now() ) {
			return Promise.resolve( cached );
		}
		var url = endpoint + '?q=' + encodeURIComponent( query ) + '&type=' + type + ( offset > 0 ? '&offset=' + offset : '' );
		return fetch( url, { credentials: 'omit', headers: { Accept: 'application/json' } } ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'search ' + response.status );
			}
			return response.json();
		} ).then( function ( data ) {
			if ( ! readyResponse( data, type ) ) {
				throw new Error( 'search unavailable' );
			}
			if ( responses.size >= 200 ) {
				responses.clear();
			}
			responseExpiry.set( data, Date.now() + CACHE_TTL );
			responses.set( key, data );
			return data;
		} );
	}

	function Surface( input, panelHost, options ) {
		this.input = input;
		this.form = input.form;
		this.host = panelHost;
		this.options = options || {};
		this.id = 'hss-' + ( ++uid );
		this.timer = 0;
		this.serial = 0;
		this.tab = 'all';
		this.data = null;
		this.active = -1;
		this.panel = el( 'div', 'hss' + ( this.options.dark ? ' hss--dark' : '' ) );
		this.panel.id = this.id;
		this.panel.setAttribute( 'role', 'region' );
		this.panel.setAttribute( 'aria-label', 'Результаты поиска' );
		this.panel.hidden = true;
		this.status = el( 'div', 'screen-reader-text' );
		this.status.setAttribute( 'aria-live', 'polite' );
		this.host.textContent = '';
		this.host.appendChild( this.panel );
		this.host.appendChild( this.status );
		input.setAttribute( 'role', 'combobox' );
		input.setAttribute( 'aria-autocomplete', 'list' );
		input.setAttribute( 'aria-expanded', 'false' );
		input.setAttribute( 'aria-controls', this.id );
		input.setAttribute( 'autocomplete', 'off' );
		input.setAttribute( 'enterkeyhint', 'search' );
		if ( ! input.getAttribute( 'placeholder' ) ) {
			input.setAttribute( 'placeholder', 'Колода, класс, новость…' );
		}
		this.bind();
	}

	Surface.prototype.bind = function () {
		var self = this;
		this.input.addEventListener( 'input', function () {
			window.clearTimeout( self.timer );
			self.serial++;
			self.data = null;
			self.panel.textContent = '';
			self.active = -1;
			self.input.removeAttribute( 'aria-activedescendant' );
			self.timer = window.setTimeout( function () { self.run(); }, DELAY );
		} );
		this.input.addEventListener( 'focus', function () {
			if ( ! self.input.value.trim() ) {
				self.renderIdle();
			} else if ( self.data && responseExpiry.get( self.data ) > Date.now() ) {
				self.open();
			} else {
				window.clearTimeout( self.timer );
				self.data = null;
				self.panel.textContent = '';
				self.run();
			}
		} );
		keyHandlers.set( this.input, function ( event ) { self.onKey( event ); } );
		if ( this.form ) {
			this.form.addEventListener( 'submit', function () { remember( self.input.value ); } );
		}
		this.panel.addEventListener( 'click', function ( event ) {
			var link = event.target.closest( 'a' );
			if ( link ) {
				remember( self.input.value );
			}
		} );
	};

	Surface.prototype.open = function () {
		this.panel.hidden = false;
		this.input.setAttribute( 'aria-expanded', 'true' );
	};

	Surface.prototype.close = function () {
		window.clearTimeout( this.timer );
		this.serial++;
		this.panel.classList.remove( 'is-loading' );
		this.panel.hidden = true;
		this.input.setAttribute( 'aria-expanded', 'false' );
		this.input.removeAttribute( 'aria-activedescendant' );
		this.active = -1;
	};

	Surface.prototype.run = function () {
		var self = this;
		var query = this.input.value.trim();
		var serial = ++this.serial;
		if ( query.length < MIN_LENGTH ) {
			this.panel.classList.remove( 'is-loading' );
			this.data = null;
			if ( ! query ) {
				this.renderIdle();
			} else {
				this.close();
			}
			return;
		}
		this.panel.classList.add( 'is-loading' );
		this.status.textContent = 'Ищем…';
		this.open();
		var selected = findClass( query );
		request( selected ? selected.name : query, 'all', 0 ).then( function ( data ) {
			if ( serial !== self.serial ) {
				return;
			}
			self.panel.classList.remove( 'is-loading' );
			self.data = data;
			self.tab = 'all';
			self.render();
		} ).catch( function () {
			if ( serial === self.serial ) {
				self.panel.classList.remove( 'is-loading' );
				self.data = { q: query, unavailable: true };
				self.render();
			}
		} );
	};

	// Reuse the header's translated class names and its current deck routes.
	function findClass( query ) {
		var key = fold( query ).replace( /[ -]/g, '' );
		var links = document.querySelectorAll( '#hs-hdr .hs-hdr__crest[href*="/hearthstone-top-decks/"]' );
		for ( var i = 0; i < links.length; i++ ) {
			var icon = links[ i ].querySelector( '.hs-nav-ico' );
			var match = icon && icon.className.match( /hs-nav-ico--cls-([a-z]+)\b/ );
			var name = links[ i ].textContent.trim();
			if ( match && ( key === match[ 1 ] || key === fold( name ).replace( / /g, '' ) ) ) {
				return { id: match[ 1 ], name: name, url: links[ i ].getAttribute( 'href' ) };
			}
		}
		return null;
	}

	// The article index may have corrected a card or hero name. Preserve the original in catalogues.
	function catalogues( query ) {
		var box = el( 'div', 'hss-chips' );
		var encoded = encodeURIComponent( query );
		var selected = findClass( query );
		var routes = selected ? [
			[ 'Колоды: ' + selected.name, selected.url ],
			[ 'Карты: ' + selected.name, '/library/?class=' + selected.id ]
		] : [
			[ 'Карты', '/library/wild/?q=' + encoded ],
			[ 'Герои БГ', '/battleground/heroes/#q=' + encoded ],
			[ 'Существа БГ', '/library/battlegrounds/minions/?q=' + encoded ]
		];
		routes.forEach( function ( item ) {
			var link = el( 'a', 'hss-chip hss-chip--section', item[ 0 ] );
			link.href = item[ 1 ];
			box.appendChild( link );
		} );
		return box;
	}

	Surface.prototype.renderIdle = function () {
		var self = this;
		var recent = readRecent();
		this.panel.textContent = '';
		if ( recent.length ) {
			this.panel.appendChild( el( 'p', 'hss-caption', 'Недавние запросы' ) );
			var chips = el( 'div', 'hss-chips' );
			recent.forEach( function ( query ) {
				var chip = el( 'button', 'hss-chip', query );
				chip.type = 'button';
				chip.addEventListener( 'click', function () {
					self.input.value = query;
					self.input.focus();
					self.run();
				} );
				chips.appendChild( chip );
			} );
			this.panel.appendChild( chips );
		}
		this.panel.appendChild( el( 'p', 'hss-caption', 'Разделы' ) );
		this.panel.appendChild( this.shortcuts() );
		this.open();
	};

	Surface.prototype.shortcuts = function () {
		var box = el( 'div', 'hss-chips' );
		SHORTCUTS.forEach( function ( item ) {
			var link = el( 'a', 'hss-chip', item[ 0 ] );
			link.href = item[ 1 ];
			box.appendChild( link );
		} );
		return box;
	};

	Surface.prototype.render = function () {
		var data = this.data;
		var self = this;
		var counts = data.counts || {};
		var query = data.used || data.q;
		this.panel.textContent = '';
		this.active = -1;
		this.input.removeAttribute( 'aria-activedescendant' );
		if ( data.used || fold( query ) !== fold( this.input.value.trim() ) ) {
			var note = el( 'p', 'hss-note', 'Показаны результаты по запросу ' );
			note.appendChild( el( 'b', '', '«' + query + '»' ) );
			this.panel.appendChild( note );
		}
		if ( data.sections && data.sections.length ) {
			var sections = el( 'div', 'hss-chips hss-sections' );
			data.sections.forEach( function ( item ) {
				var link = el( 'a', 'hss-chip hss-chip--section' );
				link.href = item.url;
				link.appendChild( el( 'span', '', item.title ) );
				if ( item.label ) {
					link.appendChild( el( 'small', '', item.label ) );
				}
				sections.appendChild( link );
			} );
			this.panel.appendChild( sections );
		}
		var typed = this.input.value.trim();
		if ( ! counts.posts && ! counts.decks ) {
			var message = data.unavailable ? 'Подсказки недоступны. Попробуйте обычный поиск.' : 'Статей и колод не нашли. Проверьте другие разделы.';
			this.panel.appendChild( el( 'p', 'hss-empty', message ) );
			this.panel.appendChild( catalogues( typed ) );
			if ( data.unavailable ) {
				var fallback = el( 'a', 'hss-all', 'Искать на сайте' );
				fallback.href = '/?s=' + encodeURIComponent( typed );
				this.panel.appendChild( fallback );
			}
			this.status.textContent = message;
			this.open();
			return;
		}
		var tabs = el( 'div', 'hss-tabs' );
		tabs.setAttribute( 'role', 'group' );
		tabs.setAttribute( 'aria-label', 'Тип результатов' );
		[ [ 'all', 'Все' ], [ 'posts', 'Статьи' ], [ 'decks', 'Колоды' ] ].forEach( function ( tab ) {
			var count = counts[ tab[ 0 ] ] || 0;
			var button = el( 'button', 'hss-tab', tab[ 1 ] + ' ' );
			button.type = 'button';
			button.setAttribute( 'aria-pressed', String( self.tab === tab[ 0 ] ) );
			if ( 'all' !== tab[ 0 ] ) {
				button.appendChild( el( 'span', 'hss-count', count > 99 ? '99+' : String( count ) ) );
				button.disabled = ! count;
			}
			button.addEventListener( 'click', function () {
				self.tab = tab[ 0 ];
				self.render();
				self.input.focus();
			} );
			tabs.appendChild( button );
		} );
		this.panel.appendChild( tabs );
		this.panel.appendChild( catalogues( typed ) );
		var list = el( 'div', 'hss-list' );
		list.setAttribute( 'role', 'listbox' );
		list.id = this.id + '-list';
		var mixed = 'all' === this.tab;
		( mixed ? [ 'posts', 'decks' ] : [ this.tab ] ).forEach( function ( type ) {
			var items = data[ type ] || [];
			if ( ! items.length ) {
				return;
			}
			if ( mixed ) {
				list.appendChild( el( 'p', 'hss-caption', 'posts' === type ? 'Статьи' : 'Колоды' ) );
				items = items.slice( 0, 2 );
			}
			items.forEach( function ( item ) {
				list.appendChild( self.item( item, query, type ) );
			} );
		} );
		this.list = list;
		this.panel.appendChild( list );
		if ( 'decks' !== this.tab && counts.posts ) {
			var all = el( 'a', 'hss-all', 'Все статьи по «' + query + '»' );
			all.href = data.used ? '/?s=' + encodeURIComponent( data.used ) : data.all_url;
			this.panel.appendChild( all );
		} else if ( ! mixed && counts.decks > ( data.decks || [] ).length ) {
			this.panel.appendChild( this.moreButton() );
		}
		this.status.textContent = 'Статей: ' + ( counts.posts || 0 ) + ', колод: ' + ( counts.decks || 0 );
		this.open();
	};

	Surface.prototype.item = function ( item, query, type ) {
		var link = el( 'a', 'hss-item' + ( 'decks' === type ? ' hss-item--deck' : '' ) );
		link.href = item.url;
		link.id = this.id + '-o' + ( ++uid );
		link.setAttribute( 'role', 'option' );
		var thumb = el( 'span', 'hss-thumb' );
		if ( item.thumb ) {
			var img = el( 'img' );
			img.src = item.thumb;
			img.alt = '';
			img.loading = 'lazy';
			img.decoding = 'async';
			// Many 2015–2020 covers are gone; fall back to the empty tile instead of a broken image.
			img.addEventListener( 'error', function () { img.remove(); } );
			thumb.appendChild( img );
		}
		link.appendChild( thumb );
		var body = el( 'span', 'hss-body' );
		body.appendChild( highlighted( item.title, query ) );
		var meta = [ item.label, item.date ].filter( Boolean ).join( ' · ' );
		if ( meta ) {
			body.appendChild( el( 'span', 'hss-meta', meta ) );
		}
		link.appendChild( body );
		return link;
	};

	Surface.prototype.moreButton = function () {
		var self = this;
		var button = el( 'button', 'hss-more', 'Показать ещё колоды' );
		button.type = 'button';
		button.addEventListener( 'click', function () {
			var serial = self.serial;
			var list = self.list;
			button.disabled = true;
			request( self.data.used || self.data.q, 'decks', list.children.length ).then( function ( data ) {
				if ( serial !== self.serial || list !== self.list ) {
					return;
				}
				( data.decks || [] ).forEach( function ( item ) {
					self.list.appendChild( self.item( item, self.data.used || self.data.q, 'decks' ) );
				} );
				if ( data.more ) {
					button.disabled = false;
				} else {
					button.remove();
				}
			} ).catch( function () {
				button.disabled = false;
			} );
		} );
		return button;
	};

	Surface.prototype.options_ = function () {
		return this.panel.hidden ? [] : Array.prototype.slice.call( this.panel.querySelectorAll( '.hss-item, .hss-chip--section, .hss-all' ) );
	};

	Surface.prototype.onKey = function ( event ) {
		var items = this.options_();
		if ( 'ArrowDown' === event.key || 'ArrowUp' === event.key ) {
			if ( ! items.length ) {
				return;
			}
			event.preventDefault();
			this.active = ( this.active + ( 'ArrowDown' === event.key ? 1 : -1 ) + items.length + 1 ) % ( items.length + 1 );
			items.forEach( function ( item ) { item.classList.remove( 'is-active' ); } );
			if ( this.active === items.length ) {
				this.active = -1;
			}
			if ( this.active >= 0 ) {
				var current = items[ this.active ];
				current.classList.add( 'is-active' );
				current.id = current.id || this.id + '-a' + this.active;
				this.input.setAttribute( 'aria-activedescendant', current.id );
				current.scrollIntoView( { block: 'nearest' } );
			} else {
				this.input.removeAttribute( 'aria-activedescendant' );
			}
		} else if ( 'Enter' === event.key && this.active >= 0 && items[ this.active ] ) {
			event.preventDefault();
			remember( this.input.value );
			window.location.href = items[ this.active ].href;
		} else if ( 'Escape' === event.key ) {
			if ( ! this.panel.hidden ) {
				event.stopPropagation();
				this.close();
			}
			if ( this.options.onEscape ) {
				this.options.onEscape();
			}
		}
	};

	function setupDesktop() {
		var button = document.getElementById( 'td-header-search-button' );
		var input = document.getElementById( 'td-header-search' );
		var results = document.getElementById( 'td-aj-search' );
		var drop = input && input.closest( '.td-drop-down-search' );
		if ( ! button || ! input || ! results || ! drop ) {
			return;
		}
		var surface;
		function show() {
			drop.classList.add( 'td-drop-down-search-open' );
			button.setAttribute( 'aria-expanded', 'true' );
			window.setTimeout( function () { input.focus(); }, 60 );
		}
		function hide() {
			drop.classList.remove( 'td-drop-down-search-open' );
			button.setAttribute( 'aria-expanded', 'false' );
			if ( surface ) {
				surface.close();
			}
		}
		surface = new Surface( input, results, { onEscape: function () { hide(); button.focus(); } } );
		button.setAttribute( 'aria-expanded', 'false' );
		button.setAttribute( 'aria-label', 'Поиск по сайту' );
		clickHandlers.set( button, function ( event ) {
			event.preventDefault();
			if ( drop.classList.contains( 'td-drop-down-search-open' ) ) {
				hide();
			} else {
				show();
			}
		} );
		document.addEventListener( 'click', function ( event ) {
			// The path is fixed at dispatch, so a tab that re-rendered the panel still counts as inside.
			var path = event.composedPath ? event.composedPath() : [ event.target ];
			if ( drop.classList.contains( 'td-drop-down-search-open' ) && -1 === path.indexOf( drop ) && -1 === path.indexOf( button ) ) {
				hide();
			}
		} );
	}

	function setupMobileOverlay() {
		var button = document.getElementById( 'td-header-search-button-mob' );
		var input = document.getElementById( 'td-header-search-mob' );
		var results = document.getElementById( 'td-aj-search-mob' );
		if ( ! input || ! results ) {
			return;
		}
		function close() {
			surface.close();
			document.body.classList.remove( 'td-search-opened' );
		}
		var surface = new Surface( input, results, { dark: true, onEscape: close } );
		if ( button ) {
			clickHandlers.set( button, function ( event ) {
				event.preventDefault();
				document.body.classList.add( 'td-search-opened' );
				input.focus();
			} );
		}
		document.querySelectorAll( '.td-search-close span' ).forEach( function ( closer ) {
			clickHandlers.set( closer, close );
		} );
	}

	function setupMenuField() {
		var input = document.getElementById( 'hs-nav-search-field' );
		if ( ! input || ! input.form ) {
			return;
		}
		var host = el( 'div', 'hss-host' );
		input.form.insertAdjacentElement( 'afterend', host );
		new Surface( input, host, { dark: true } );
	}

	function init() {
		setupDesktop();
		setupMobileOverlay();
		setupMenuField();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
