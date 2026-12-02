/**
 * Category pages without a full reload.
 *
 * - «Показать ещё» appends the next page of the same rubric under the list.
 * - Page numbers swap the list in place and update the address bar, so switching
 *   a page does not reload the Newspaper header, sidebar, ads and counters.
 * - The likely next page is fetched in advance (after load, and when a page number
 *   is hovered, focused or touched), so both actions usually happen at once.
 *
 * Without JavaScript the button stays hidden and the page numbers work as usual.
 * Any failure falls back to the normal navigation.
 */
( function () {
	'use strict';

	var list = document.querySelector( '[data-hs-cat-list]' );
	if ( ! list || ! window.fetch || ! window.DOMParser || ! window.Promise || ! window.history.pushState ) {
		return;
	}
	var LIMIT = 6;
	var cache = {};
	var order = [];
	var pending = '';
	var label = 'Показать ещё';
	var connection = navigator.connection || {};
	var thrifty = !! connection.saveData || /(^|-)2g$/.test( connection.effectiveType || '' );

	function plural( n ) {
		var m10 = n % 10, m100 = n % 100;
		if ( 1 === m10 && 11 !== m100 ) {
			return 'материал';
		}
		return m10 >= 2 && m10 <= 4 && ( m100 < 10 || m100 >= 20 ) ? 'материала' : 'материалов';
	}

	function idle( fn ) {
		( window.requestIdleCallback || function ( cb ) {
			return window.setTimeout( cb, 200 );
		} )( fn, { timeout: 3000 } );
	}

	/** Same-site URL without the hash, or '' for anything we should not handle. */
	function local( href ) {
		var url;
		try {
			url = new window.URL( href, window.location.href );
		} catch ( e ) {
			return '';
		}
		return url.origin === window.location.origin ? url.href.split( '#' )[ 0 ] : '';
	}

	/** Start loading the first thumbnails, so the swapped list does not flash empty frames. */
	function warm( doc ) {
		Array.prototype.slice.call( doc.querySelectorAll( '.hs-cat-row__img' ), 0, 6 ).forEach( function ( source ) {
			var img = new window.Image();
			img.decoding = 'async';
			if ( source.getAttribute( 'sizes' ) ) {
				img.sizes = source.getAttribute( 'sizes' );
			}
			if ( source.getAttribute( 'srcset' ) ) {
				img.srcset = source.getAttribute( 'srcset' );
			}
			img.src = source.getAttribute( 'src' ) || '';
		} );
	}

	function remember( url, request ) {
		var at = order.indexOf( url );
		if ( at > -1 ) {
			order.splice( at, 1 );
		}
		order.push( url );
		cache[ url ] = request;
		while ( order.length > LIMIT ) {
			delete cache[ order.shift() ];
		}
	}

	/** Parsed page of the rubric; one request per URL, failed requests are forgotten. */
	function load( url ) {
		if ( cache[ url ] ) {
			return cache[ url ];
		}
		var request = window.fetch( url, { credentials: 'same-origin', headers: { Accept: 'text/html' } } )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( String( response.status ) );
				}
				return response.text();
			} )
			.then( function ( html ) {
				var doc = new window.DOMParser().parseFromString( html, 'text/html' );
				if ( ! doc.querySelector( '[data-hs-cat-list]' ) ) {
					throw new Error( 'list' );
				}
				warm( doc );
				return doc;
			} );
		remember( url, request );
		request.catch( function () {
			if ( cache[ url ] === request ) {
				delete cache[ url ];
				order.splice( order.indexOf( url ), 1 );
			}
		} );
		return request;
	}

	function loadEarly( href ) {
		var url = local( href );
		if ( url && ! thrifty ) {
			load( url ).catch( function () {} );
		}
	}

	function nextUrl() {
		var button = document.querySelector( '.hs-cat-more__btn' );
		return button ? button.getAttribute( 'data-next' ) || '' : '';
	}

	function loadNextEarly() {
		idle( function () {
			if ( nextUrl() ) {
				loadEarly( nextUrl() );
			}
		} );
	}

	function setStatus( text ) {
		var status = document.querySelector( '.hs-cat-more__status' );
		if ( status ) {
			status.textContent = text;
		}
	}

	function lastMonth() {
		var months = list.querySelectorAll( '.hs-cat-month' );
		return months.length ? months[ months.length - 1 ].getAttribute( 'data-month' ) : '';
	}

	function append( doc ) {
		var month = lastMonth();
		var first = null;
		var added = 0;
		Array.prototype.forEach.call( doc.querySelector( '[data-hs-cat-list]' ).children, function ( node ) {
			if ( ! node.classList.contains( 'hs-cat-row' ) && ! node.classList.contains( 'hs-cat-month' ) ) {
				return;
			}
			if ( node.classList.contains( 'hs-cat-month' ) && node.getAttribute( 'data-month' ) === month ) {
				return;
			}
			var copy = document.importNode( node, true );
			list.appendChild( copy );
			if ( copy.classList.contains( 'hs-cat-row' ) ) {
				added++;
				first = first || copy;
			}
		} );
		return { added: added, first: first };
	}

	/** Replace the button and the page numbers under the list with the ones from doc. */
	function replaceControls( doc ) {
		var anchor = list;
		[ '.hs-cat-more', '.hs-cat-pages' ].forEach( function ( selector ) {
			var current = document.querySelector( selector );
			var next = doc.querySelector( selector );
			if ( current ) {
				current.remove();
			}
			if ( next ) {
				next = document.importNode( next, true );
				anchor.after( next );
				anchor = next;
			}
		} );
		reveal();
	}

	function reveal() {
		var button = document.querySelector( '.hs-cat-more__btn' );
		if ( button ) {
			button.hidden = false;
		}
	}

	function focusFirst( row ) {
		var link = row && row.querySelector( '.hs-cat-row__title a' );
		if ( link ) {
			link.focus( { preventScroll: true } );
		}
	}

	/** Report the virtual page view to Yandex.Metrika, like a normal page load would. */
	function count( url, referer ) {
		Object.keys( window ).forEach( function ( key ) {
			var counter = /^yaCounter\d+$/.test( key ) ? window[ key ] : null;
			if ( counter && 'function' === typeof counter.hit ) {
				try {
					counter.hit( url, { title: document.title, referer: referer } );
				} catch ( e ) {}
			}
		} );
	}

	function show( doc ) {
		var next = document.importNode( doc.querySelector( '[data-hs-cat-list]' ), true );
		list.replaceWith( next );
		list = next;
		replaceControls( doc );
		if ( doc.title ) {
			document.title = doc.title;
		}
		if ( list.getBoundingClientRect().top < 0 ) {
			list.scrollIntoView( { block: 'start' } );
		}
		focusFirst( list.querySelector( '.hs-cat-row' ) );
		loadNextEarly();
	}

	/** Open a page of the rubric in place; push is false when going back or forward. */
	function open( url, push ) {
		var referer = window.location.href;
		pending = url;
		document.documentElement.classList.add( 'hs-cat-loading' );
		return load( url ).then( function ( doc ) {
			if ( pending !== url ) {
				return;
			}
			pending = '';
			document.documentElement.classList.remove( 'hs-cat-loading' );
			if ( push ) {
				window.history.pushState( { hsCat: true }, '', url );
			}
			show( doc );
			count( url, referer );
		} ).catch( function () {
			window.location.assign( url );
		} );
	}

	function more( button ) {
		var url = button.getAttribute( 'data-next' );
		if ( ! url || button.disabled ) {
			return;
		}
		button.disabled = true;
		button.textContent = 'Загружаю…';
		load( url ).then( function ( doc ) {
			var result = append( doc );
			replaceControls( doc );
			setStatus( 'Добавлено ' + result.added + ' ' + plural( result.added ) + '.' );
			focusFirst( result.first );
			loadNextEarly();
		} ).catch( function () {
			button.disabled = false;
			button.textContent = label;
			setStatus( 'Не получилось загрузить. Откройте следующую страницу по номеру ниже.' );
		} );
	}

	function pageLink( target ) {
		var link = target && target.closest ? target.closest( '.hs-cat-pages a.page-numbers' ) : null;
		return link && ! link.target && ! link.hasAttribute( 'download' ) ? link : null;
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '.hs-cat-more__btn' ) : null;
		if ( button ) {
			more( button );
			return;
		}
		var link = pageLink( event.target );
		if ( ! link || event.defaultPrevented || 0 !== event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}
		var url = local( link.href );
		if ( url ) {
			event.preventDefault();
			open( url, true );
		}
	} );

	[ 'pointerover', 'focusin', 'touchstart' ].forEach( function ( type ) {
		document.addEventListener( type, function ( event ) {
			var link = pageLink( event.target );
			if ( link ) {
				loadEarly( link.href );
			}
		}, { passive: true } );
	} );

	window.addEventListener( 'popstate', function ( event ) {
		if ( event.state && event.state.hsCat ) {
			open( window.location.href.split( '#' )[ 0 ], false );
		}
	} );

	try {
		window.history.replaceState( Object.assign( {}, window.history.state, { hsCat: true } ), '' );
	} catch ( e ) {}
	reveal();
	if ( 'complete' === document.readyState ) {
		loadNextEarly();
	} else {
		window.addEventListener( 'load', loadNextEarly );
	}
}() );
