/* New home page: bookmarks, opened articles, dialogs, phone tabs. The page is complete without it. */
( function ( w, d ) {
	'use strict';

	var root = d.getElementById( 'hs-home' );
	if ( ! root ) {
		return;
	}

	var API = '/reader-api/v1/favorites';
	var signed = /(?:^|;\s*)mc_reader_signed_in=1(?:;|$)/.test( d.cookie );
	// Bookmarks of this browser: { id, url, title } newest first. The account keeps its own list.
	var local = bookmarks();
	var opened = signed ? [] : read( 'hs-home-opened' ).map( Number );
	var readingVersion = 0;
	var favoriteClass = '';
	var missed = all( '[data-hsh-missed] [data-id]' );
	var relatedHidden = false;
	// Bookmarks of the account: article id → when it was added.
	var account = {};
	var toastTimer;

	function all( selector, box ) {
		return Array.prototype.slice.call( ( box || root ).querySelectorAll( selector ) );
	}

	function read( key ) {
		try {
			var value = JSON.parse( w.localStorage.getItem( key ) );
			return Array.isArray( value ) ? value : [];
		} catch ( err ) {
			return [];
		}
	}

	// Read again before every change: another tab may have added its own.
	function bookmarks() {
		return read( 'hs-bookmarks' ).filter( function ( item ) {
			return item && item.id && /^https?:\/\//.test( item.url );
		} );
	}

	function write( key, value ) {
		try {
			w.localStorage.setItem( key, JSON.stringify( value ) );
			return true;
		} catch ( err ) {
			return false;
		}
	}

	function icon( name ) {
		return '<svg class="hsh-i hsh-i--' + name + '" aria-hidden="true" focusable="false"><use href="#hsh-' + name + '"/></svg>';
	}

	function toast( text ) {
		var box = root.querySelector( '[data-hsh-toast]' );
		var dialog = root.querySelector( 'dialog[open]' );
		// An open dialog is above the page, so the message goes inside it.
		( dialog || root ).appendChild( box );
		box.textContent = text;
		w.clearTimeout( toastTimer );
		toastTimer = w.setTimeout( function () {
			box.textContent = '';
		}, 3500 );
	}

	/* Bookmarks. */

	function has( id ) {
		return account[ id ] || local.some( function ( item ) {
			return item.id === id;
		} );
	}

	function paint() {
		all( '[data-hsh-save]' ).forEach( function ( button ) {
			button.setAttribute( 'aria-pressed', has( idOf( button ) ) ? 'true' : 'false' );
		} );
		var count = root.querySelector( '[data-hsh-count]' );
		count.textContent = local.length;
		count.hidden = signed || ! local.length;
	}

	// The account's list this tab has read to the end, or null.
	function known() {
		try {
			return JSON.parse( w.sessionStorage.getItem( 'hs-home-account' ) );
		} catch ( err ) {
			return null;
		}
	}

	function know( list ) {
		try {
			w.sessionStorage.setItem( 'hs-home-account', JSON.stringify( list ) );
		} catch ( err ) {
			// No room or not allowed: the next page reads the list again.
		}
	}

	// The sign-in has ended: only the bookmarks of this browser are left.
	function signedOut() {
		signed = false;
		account = {};
		refreshReading();
		know( null );
	}

	function idOf( node ) {
		return Number( node.closest( '[data-id]' ).getAttribute( 'data-id' ) );
	}

	function request( path, options ) {
		return w.fetch( API + path, Object.assign( { credentials: 'same-origin', cache: 'no-store' }, options ) );
	}

	// One article in the account: the state with its key first, then the change. True: it was so already.
	function change( id, save ) {
		return request( '/' + id ).then( function ( answer ) {
			if ( ! answer.ok ) {
				throw answer.status;
			}
			return answer.json();
		} ).then( function ( state ) {
			if ( state.saved === save ) {
				return true;
			}
			return request( '/' + id, { method: save ? 'PUT' : 'DELETE', headers: { 'X-Reader-CSRF': state.csrfToken } } ).then( function ( answer ) {
				if ( ! answer.ok ) {
					throw answer.status;
				}
			} );
		} );
	}

	function keep( item ) {
		local = [ item ].concat( bookmarks().filter( function ( other ) {
			return other.id !== item.id;
		} ) ).slice( 0, 200 );
		return write( 'hs-bookmarks', local );
	}

	function drop( id ) {
		local = bookmarks().filter( function ( item ) {
			return item.id !== id;
		} );
		write( 'hs-bookmarks', local );
	}

	function toggle( button ) {
		var id = idOf( button );
		var card = button.closest( '[data-id]' );
		var save = ! has( id );
		var item = { id: id, url: card.querySelector( 'a' ).href, title: card.querySelector( '[role="heading"]' ).textContent };
		if ( ! signed ) {
			if ( save && ! keep( item ) ) {
				drop( id );
				toast( 'Браузер не разрешил сохранить закладку' );
			} else if ( ! save ) {
				drop( id );
			}
			if ( save && has( id ) ) {
				toast( 'Добавлено в закладки' );
			}
			paint();
			return;
		}
		if ( button.getAttribute( 'aria-busy' ) === 'true' ) {
			return;
		}
		button.setAttribute( 'aria-busy', 'true' );
		change( id, save ).then( function ( already ) {
			account[ id ] = save ? Date.now() : 0;
			if ( known() ) {
				know( account );
			}
			drop( id );
			toast( save ? ( already ? 'Уже в закладках' : 'Добавлено в закладки' ) : 'Убрано из закладок' );
		} ).catch( function ( status ) {
			if ( status === 401 ) {
				signedOut();
				if ( save || has( id ) ) {
					toggle( button );
				} else {
					toast( 'Вход закончился. Войдите снова, чтобы убрать закладку' );
				}
				return;
			}
			toast( 'Не получилось. Попробуйте ещё раз' );
		} ).then( function () {
			button.removeAttribute( 'aria-busy' );
			paint();
		} );
	}

	// The account's list, newest first: an old bookmark may be anywhere in it. A tab reads it whole once; then the
	// first page is enough while its last bookmark is the one this tab knows. The limit leaves the reader's other
	// requests room under the 120 a minute the service allows.
	function load( cursor, left ) {
		return request( cursor ? '?cursor=' + encodeURIComponent( cursor ) : '', { headers: { 'X-Reader-Favorites-Cursor': 'v1' } } ).then( function ( answer ) {
			if ( answer.status === 401 ) {
				signedOut();
			}
			return answer.ok ? answer.json() : {};
		} ).then( function ( page ) {
			var items = page.items || [];
			var last = items[ items.length - 1 ];
			var old = cursor ? null : known();
			var more = page.nextCursor;
			items.forEach( function ( item ) {
				account[ item.postId ] = item.createdAt || 1;
			} );
			if ( more && old && last && last.createdAt && old[ last.postId ] === last.createdAt ) {
				Object.keys( old ).forEach( function ( id ) {
					if ( old[ id ] < last.createdAt ) {
						account[ id ] = old[ id ];
					}
				} );
				more = null;
			} else if ( more && old ) {
				// The known list is of no use: until this read ends, nothing may pass for a whole one.
				know( null );
			}
			paint();
			if ( more && left ) {
				return load( more, left - 1 );
			}
			if ( page.items ) {
				know( account );
			}
		} );
	}

	// Bookmarks made before signing in move to the account one by one; a refused one stays here.
	function move() {
		return local.slice().reduce( function ( chain, item ) {
			return chain.then( function () {
				return signed ? change( item.id, true ).then( function () {
					account[ item.id ] = Date.now();
					drop( item.id );
				} ).catch( function () {} ) : null;
			} );
		}, Promise.resolve() ).then( paint );
	}

	function listSaved() {
		var box = root.querySelector( '[data-hsh-list]' );
		box.textContent = '';
		local.forEach( function ( item ) {
			var link = d.createElement( 'a' );
			var title = d.createElement( 'strong' );
			link.className = 'hsh-event';
			link.href = item.url;
			title.textContent = item.title;
			link.appendChild( title );
			box.appendChild( link );
		} );
		if ( ! local.length ) {
			box.innerHTML = '<p class="hsh-note">Здесь появятся статьи, которые вы отметите закладкой.</p>';
		}
	}

	/* Opened articles. */

	function isOpened( card ) {
		return opened.indexOf( Number( card.getAttribute( 'data-id' ) ) ) !== -1;
	}

	function markOpened() {
		all( '[data-id]' ).forEach( function ( card ) {
			if ( ! isOpened( card ) ) {
				card.classList.remove( 'is-opened' );
				var mark = card.querySelector( '.hsh-read' );
				if ( mark ) {
					mark.remove();
				}
			} else if ( ! card.classList.contains( 'is-opened' ) ) {
				card.classList.add( 'is-opened' );
				card.querySelector( '.hsh-card__meta, .hsh-lead__meta' ).insertAdjacentHTML( 'beforeend', '<span class="hsh-read" role="img" aria-label="Прочитано">' + icon( 'check' ) + '</span>' );
			}
		} );
	}

	// Match recent reads against public card tags. Never store account history in the browser.
	function interests() {
		if ( ! signed ) {
			return read( 'hs-home-tastes' );
		}
		var tags = {};
		var pool = root.querySelector( '[data-hsh-pool]' );
		all( '[data-tags]' ).concat( pool ? all( '[data-tags]', pool.content ) : [] ).forEach( function ( card ) {
			tags[ idOf( card ) ] = card.dataset.tags.split( ' ' );
		} );
		return opened.reduce( function ( list, id ) {
			return list.concat( tags[ id ] || [] );
		}, favoriteClass ? [ favoriteClass ] : [] ).slice( 0, 24 );
	}

	function fresh() {
		var box = root.querySelector( '[data-hsh-missed]' );
		if ( ! box ) {
			return;
		}
		var tastes = interests();
		var period = Math.floor( Date.now() / 21600000 );
		var groups = {};
		var candidates = [];
		missed.forEach( function ( card ) {
			card.hidden = true;
			if ( isOpened( card ) ) {
				return;
			}
			var tags = card.dataset.tags.split( ' ' );
			var tier = ( card.hasAttribute( 'data-previous-patch' ) ? 2 : 0 ) + ( card.querySelector( '.hsh-vip' ) ? 1 : 0 );
			var key = tier + '-' + tags[ 0 ];
			var group = groups[ key ] || ( groups[ key ] = [] );
			var matches = tastes.filter( function ( tag ) {
				return tags.indexOf( tag ) !== -1;
			} ).length;
			group.push( { card: card, tier: tier, matches: matches, index: group.length } );
		} );
		// Rotate equally relevant guides within a mode, starting in weekly popularity order.
		Object.keys( groups ).forEach( function ( key ) {
			var group = groups[ key ];
			group.forEach( function ( item ) {
				item.order = ( item.index + group.length - period % group.length ) % group.length;
			} );
			group.sort( function ( a, b ) {
				return b.matches - a.matches || a.order - b.order;
			} ).forEach( function ( item, round ) {
				item.round = round;
				candidates.push( item );
			} );
		} );
		candidates.sort( function ( a, b ) {
			return a.tier - b.tier || a.round - b.round || b.matches - a.matches;
		} );
		box.closest( 'section' ).hidden = ! candidates.length;
		candidates.slice( 0, 4 ).reverse().forEach( function ( item ) {
			item.card.hidden = false;
			box.prepend( item.card );
		} );
	}

	function refreshReading() {
		var version = ++readingVersion;
		favoriteClass = '';
		opened = signed ? [] : read( 'hs-home-opened' ).map( Number );
		fresh();
		related();
		markOpened();
		if ( ! signed ) {
			return;
		}
		var controller = new AbortController();
		var timer = w.setTimeout( function () { controller.abort(); }, 5000 );
		w.fetch( '/reader-api/v1/reading-history', {
			credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
		} ).then( function ( response ) {
			return response.ok ? response.json() : null;
		} ).then( function ( data ) {
			if ( version !== readingVersion || ! data || ! Array.isArray( data.postIds ) ) {
				return;
			}
			if ( typeof data.favoriteClass === 'string' ) {
				// Most class rubrics use the Reader key followed by -hearthstone.
				var aliases = {
					'death-knight': 'deathknight-hearthstone',
					'demon-hunter': 'oxotnik-na-demonov',
					priest: 'zhrec',
					warlock: 'lock-hearthstone',
				};
				favoriteClass = aliases[ data.favoriteClass ] || data.favoriteClass + '-hearthstone';
			}
			opened = data.postIds.slice( 0, 100 ).filter( function ( id ) {
				return Number.isSafeInteger( id ) && id > 0;
			} );
			fresh();
			related();
			markOpened();
			paint();
		} ).catch( function () {
			// A temporary failure leaves the public selection available.
		} ).finally( function () { w.clearTimeout( timer ); } );
	}

	// Articles on the subjects this reader opens here most often.
	function related() {
		var box = root.querySelector( '[data-hsh-related]' );
		var pool = root.querySelector( '[data-hsh-pool]' );
		if ( ! box || ! pool ) {
			return;
		}
		var tastes = interests();
		var grid = box.querySelector( '.hsh-grid' );
		grid.replaceChildren();
		box.hidden = true;
		if ( relatedHidden || ! tastes.length ) {
			return;
		}
		var cards = all( '[data-id]', pool.content ).filter( function ( card ) {
			return ! isOpened( card );
		} ).map( function ( card, index ) {
			var tags = card.getAttribute( 'data-tags' ).split( ' ' );
			return { card: card, index: index, score: tastes.filter( function ( tag ) {
				return tags.indexOf( tag ) !== -1;
			} ).length };
		} ).filter( function ( item ) {
			return item.score > 0;
		} ).sort( function ( a, b ) {
			return b.score - a.score || a.index - b.index;
		} ).slice( 0, 4 );
		if ( cards.length < 4 ) {
			return;
		}
		cards.forEach( function ( item ) {
			grid.appendChild( d.importNode( item.card, true ) );
		} );
		box.querySelector( '[data-hsh-related-note]' ).textContent = 'По статьям, которые вы открывали';
		box.hidden = false;
	}

	/* Dialogs and tabs. */

	function open( name ) {
		var dialog = root.querySelector( '[data-hsh-dialog="' + name + '"]' );
		if ( dialog && dialog.showModal ) {
			dialog.showModal();
		}
	}

	function choose( tab, focus ) {
		all( '[role="tab"]' ).forEach( function ( other ) {
			var on = other === tab;
			other.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			other.tabIndex = on ? 0 : -1;
			d.getElementById( other.getAttribute( 'aria-controls' ) ).classList.toggle( 'is-current', on );
		} );
		if ( focus ) {
			tab.focus();
		}
	}

	// The deck feed's own counter; it takes one copy a minute from a reader.
	function counted( deck ) {
		w.fetch( '/wp-admin/admin-ajax.php', {
			method: 'POST',
			credentials: 'same-origin',
			keepalive: true,
			body: new w.URLSearchParams( { action: 'copy_deck_code', post_id: deck, nonce: root.getAttribute( 'data-copies' ) } )
		} ).catch( function () {} );
	}

	function copy( button ) {
		var code = button.getAttribute( 'data-hsh-copy' );
		var done = function () {
			toast( 'Код колоды скопирован' );
			counted( button.getAttribute( 'data-deck' ) );
		};
		var fail = function () {
			var area = d.createElement( 'textarea' );
			area.value = code;
			area.style.cssText = 'position:fixed;top:0;opacity:0';
			d.body.appendChild( area );
			area.select();
			var ok = d.execCommand( 'copy' );
			area.remove();
			button.focus();
			if ( ok ) {
				done();
			} else {
				toast( 'Браузер не разрешил копирование' );
			}
		};
		if ( w.navigator.clipboard ) {
			w.navigator.clipboard.writeText( code ).then( done, fail );
		} else {
			fail();
		}
	}

	function another( button ) {
		var batches = all( '.hsh-grid', button.closest( '.hsh-shelf' ) );
		var now = batches.findIndex( function ( batch ) {
			return ! batch.hidden;
		} );
		batches[ now ].hidden = true;
		batches[ ( now + 1 ) % batches.length ].hidden = false;
	}

	root.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( target.nodeName === 'DIALOG' ) {
			target.close();
			return;
		}
		var node = target.closest( 'a, button' );
		if ( ! node ) {
			return;
		}
		if ( node.hasAttribute( 'data-hsh-save' ) ) {
			toggle( node );
		} else if ( node.hasAttribute( 'data-hsh-copy' ) ) {
			copy( node );
		} else if ( node.hasAttribute( 'data-hsh-open' ) ) {
			open( node.getAttribute( 'data-hsh-open' ) );
		} else if ( node.hasAttribute( 'data-hsh-close' ) ) {
			node.closest( 'dialog' ).close();
		} else if ( node.hasAttribute( 'data-hsh-toggle' ) ) {
			node.setAttribute( 'aria-expanded', node.getAttribute( 'aria-expanded' ) === 'true' ? 'false' : 'true' );
		} else if ( node.hasAttribute( 'data-hsh-next' ) ) {
			another( node );
		} else if ( node.hasAttribute( 'data-hsh-forget' ) ) {
			relatedHidden = true;
			if ( ! signed ) {
				write( 'hs-home-tastes', [] );
			}
			node.closest( '[data-hsh-related]' ).hidden = true;
		} else if ( node.hasAttribute( 'data-hsh-random' ) ) {
			var paths = JSON.parse( node.getAttribute( 'data-hsh-random' ) );
			w.location.href = paths[ Math.floor( Math.random() * paths.length ) ];
		} else if ( node.getAttribute( 'role' ) === 'tab' ) {
			choose( node );
		} else if ( node.hasAttribute( 'data-hsh-saved' ) && ! signed && ! event.ctrlKey && ! event.metaKey ) {
			event.preventDefault();
			listSaved();
			open( 'saved' );
		}
	} );

	// Runs for the middle button as well, before the browser leaves the page.
	function remember( event ) {
		var link = event.target.closest( '[data-id] > a' );
		if ( signed || ! link || event.button > 1 ) {
			return;
		}
		var id = idOf( link );
		var tags = link.parentNode.getAttribute( 'data-tags' );
		opened = [ id ].concat( read( 'hs-home-opened' ).map( Number ).filter( function ( other ) {
			return other !== id;
		} ) ).slice( 0, 200 );
		write( 'hs-home-opened', opened );
		if ( tags ) {
			write( 'hs-home-tastes', tags.split( ' ' ).concat( read( 'hs-home-tastes' ) ).slice( 0, 12 ) );
		}
	}
	root.addEventListener( 'click', remember );
	root.addEventListener( 'auxclick', remember );

	root.addEventListener( 'keydown', function ( event ) {
		var tab = event.target.closest( '[role="tab"]' );
		if ( tab && ( event.key === 'ArrowLeft' || event.key === 'ArrowRight' ) ) {
			event.preventDefault();
			choose( tab.nextElementSibling || tab.previousElementSibling, true );
		}
	} );

	// Back from an article: the page may come from memory with the old marks.
	w.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted ) {
			local = bookmarks();
			signed = /(?:^|;\s*)mc_reader_signed_in=1(?:;|$)/.test( d.cookie );
			refreshReading();
			paint();
		}
	} );

	// A picture that did not come leaves its coloured frame instead of a broken sign.
	function gone( image ) {
		if ( image.nodeName === 'IMG' ) {
			image.style.visibility = 'hidden';
		}
	}
	root.addEventListener( 'error', function ( event ) {
		gone( event.target );
	}, true );
	all( 'img' ).forEach( function ( image ) {
		if ( image.complete && image.currentSrc && ! image.naturalWidth ) {
			gone( image );
		}
	} );

	// Without a search for words the whole address after # would be taken for an anchor.
	if ( ! ( 'fragmentDirective' in d ) ) {
		all( '.hsh-event' ).forEach( function ( link ) {
			link.href = link.href.replace( /:~:.*$/, '' );
		} );
	}

	refreshReading();
	paint();
	if ( signed ) {
		load( '', 49 ).then( move ).catch( function () {} );
	} else if ( known() ) {
		// Signed out elsewhere: this tab forgets the account's list.
		know( null );
	}
}( window, document ) );
