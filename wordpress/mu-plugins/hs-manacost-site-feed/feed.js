/**
 * «Лента сайта»: relative day names, «Новое» since the previous visit, compact view,
 * and in-place filters, pages and «Загрузить ещё». Every link also works without this script.
 */
( () => {
	'use strict';
	const root = document.getElementById( 'hs-site-feed' );
	if ( ! root || ! window.fetch || ! window.DOMParser ) {
		return;
	}

	const SEEN = 'hsSiteFeedSeen';
	const PREVIOUS = 'hsSiteFeedPrevious';
	const VIEW = 'hsSiteFeedView';
	const read = ( store, key ) => {
		try {
			return window[ store ].getItem( key );
		} catch ( error ) {
			return null;
		}
	};
	const write = ( store, key, value ) => {
		try {
			window[ store ].setItem( key, value );
		} catch ( error ) {
			// Private mode: the page works without memory.
		}
	};

	// Days are counted in Moscow time, like the dates printed by the server.
	const dayKey = ( date ) => new Intl.DateTimeFormat( 'en-CA', { timeZone: 'Europe/Moscow', year: 'numeric', month: '2-digit', day: '2-digit' } ).format( date );
	const relabel = ( scope ) => {
		const today = dayKey( new Date() );
		const yesterday = dayKey( new Date( Date.now() - 86400000 ) );
		scope.querySelectorAll( '.hs-sf-when[data-day]' ).forEach( ( node ) => {
			const name = node.dataset.day === today ? 'Сегодня' : node.dataset.day === yesterday ? 'Вчера' : '';
			if ( ! name || node.dataset.relabeled ) {
				return;
			}
			const heading = node.closest( '.hs-sf-day' );
			const second = heading ? heading.querySelector( 'span' ) : null;
			if ( second ) {
				second.textContent = node.textContent;
			}
			node.textContent = name;
			node.dataset.relabeled = '1';
		} );
	};

	// The previous visit is fixed for the whole browser session, so reloads keep the marks.
	let previous = Number( read( 'sessionStorage', PREVIOUS ) );
	if ( null === read( 'sessionStorage', PREVIOUS ) ) {
		previous = Number( read( 'localStorage', SEEN ) ) || 0;
		write( 'sessionStorage', PREVIOUS, String( previous ) );
	}
	const markNew = ( scope ) => {
		if ( ! previous ) {
			return;
		}
		scope.querySelectorAll( '[data-ts]' ).forEach( ( item ) => {
			if ( Number( item.dataset.ts ) <= previous || item.querySelector( '.hs-sf-lb--new' ) ) {
				return;
			}
			item.querySelectorAll( '.hs-sf-labels' ).forEach( ( box ) => {
				const label = document.createElement( 'span' );
				label.className = 'hs-sf-lb hs-sf-lb--new';
				label.textContent = 'Новое';
				box.prepend( label );
			} );
		} );
	};
	const remember = () => write( 'localStorage', SEEN, String( Math.floor( Date.now() / 1000 ) ) );
	const prepare = ( scope ) => {
		relabel( scope );
		markNew( scope );
	};

	let view = 'compact' === read( 'localStorage', VIEW ) ? 'compact' : 'full';
	const applyView = () => {
		root.classList.toggle( 'hs-sf-compact', 'compact' === view );
		const switcher = root.querySelector( '[data-feed-views]' );
		if ( switcher ) {
			switcher.hidden = false;
			switcher.querySelectorAll( 'button[data-view]' ).forEach( ( button ) => {
				button.setAttribute( 'aria-pressed', String( button.dataset.view === view ) );
			} );
		}
	};

	const fetchFeed = async ( url, controller ) => {
		const timer = setTimeout( () => controller.abort(), 10000 );
		try {
			const response = await fetch( url, { credentials: 'same-origin', signal: controller.signal, headers: { Accept: 'text/html' } } );
			if ( ! response.ok && 404 !== response.status ) {
				throw new Error( 'feed_' + response.status );
			}
			const page = new DOMParser().parseFromString( await response.text(), 'text/html' );
			const main = page.querySelector( '#hs-site-feed [data-feed-main]' );
			if ( ! main ) {
				throw new Error( 'feed_markup' );
			}
			return { main, latest: page.querySelector( '#hs-site-feed .hs-sf-latest' ) };
		} finally {
			clearTimeout( timer );
		}
	};

	// One navigation at a time: a newer click cancels the previous request and any pending «Загрузить ещё».
	let request = 0;
	let active = null;
	let rendered = window.location.pathname + window.location.search;
	const show = async ( url, push, scroll ) => {
		const current = root.querySelector( '[data-feed-main]' );
		const focused = document.activeElement && current.contains( document.activeElement ) ? document.activeElement.getAttribute( 'href' ) : null;
		const ticket = ++request;
		if ( active ) {
			active.abort();
		}
		const controller = new AbortController();
		active = controller;
		current.setAttribute( 'aria-busy', 'true' );
		try {
			const next = await fetchFeed( url.href, controller );
			if ( ticket !== request ) {
				return;
			}
			const before = current.getBoundingClientRect().top;
			const latest = root.querySelector( '.hs-sf-latest' );
			if ( next.latest && ! latest ) {
				root.prepend( next.latest );
				prepare( next.latest );
			} else if ( ! next.latest && latest ) {
				latest.remove();
			}
			prepare( next.main );
			current.replaceWith( next.main );
			applyView();
			rendered = url.pathname + url.search;
			if ( push ) {
				window.history.pushState( { hsSiteFeed: true }, '', url.href );
			}
			if ( scroll ) {
				if ( next.main.getBoundingClientRect().top < 0 ) {
					next.main.scrollIntoView( { block: 'start' } );
				}
			} else {
				// Keep the tabs where the reader clicked them when the block above appears or disappears.
				window.scrollBy( 0, next.main.getBoundingClientRect().top - before );
			}
			const target = ( focused && Array.from( next.main.querySelectorAll( 'a[href]' ) ).find( ( link ) => link.getAttribute( 'href' ) === focused ) ) || next.main.querySelector( 'h1' );
			if ( target ) {
				if ( 'H1' === target.tagName ) {
					target.setAttribute( 'tabindex', '-1' );
				}
				target.focus( { preventScroll: true } );
			}
		} catch ( error ) {
			if ( ticket === request ) {
				window.location.assign( url.href );
			}
		} finally {
			if ( ticket === request ) {
				active = null;
			}
		}
	};

	const more = async ( link, url ) => {
		if ( link.getAttribute( 'aria-busy' ) ) {
			return;
		}
		const ticket = request;
		link.setAttribute( 'aria-busy', 'true' );
		link.textContent = 'Загружаем…';
		try {
			const next = await fetchFeed( url.href, new AbortController() );
			if ( ticket !== request || ! link.isConnected ) {
				return;
			}
			const rows = root.querySelector( '[data-feed-rows]' );
			const incoming = next.main.querySelector( '[data-feed-rows]' );
			const seen = new Set( Array.from( rows.querySelectorAll( '[data-id]' ) ).map( ( row ) => row.dataset.id ) );
			const days = rows.querySelectorAll( '.hs-sf-day' );
			let lastDay = days.length ? days[ days.length - 1 ].dataset.day : '';
			let heading = null;
			// Rows already shown (posts published meanwhile shift the offset) are skipped, with their empty headings.
			Array.from( incoming.children ).forEach( ( node ) => {
				if ( node.classList.contains( 'hs-sf-day' ) ) {
					heading = node;
					return;
				}
				if ( node.dataset.id && seen.has( node.dataset.id ) ) {
					return;
				}
				if ( heading && heading.dataset.day !== lastDay ) {
					rows.append( heading );
					lastDay = heading.dataset.day;
				}
				heading = null;
				rows.append( node );
			} );
			prepare( rows );
			const nextMore = next.main.querySelector( '[data-feed-more]' );
			if ( nextMore ) {
				link.replaceWith( nextMore );
			} else {
				link.remove();
			}
			const pager = root.querySelector( '.hs-sf-pager' );
			const nextPager = next.main.querySelector( '.hs-sf-pager' );
			if ( pager && nextPager ) {
				pager.replaceWith( nextPager );
			}
		} catch ( error ) {
			if ( ticket === request && link.isConnected ) {
				window.location.assign( url.href );
			}
		}
	};

	root.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( 'button[data-view]' );
		if ( button ) {
			view = 'compact' === button.dataset.view ? 'compact' : 'full';
			write( 'localStorage', VIEW, view );
			applyView();
			return;
		}
		const link = event.target.closest( 'a[data-feed-nav], a[data-feed-more]' );
		if ( ! link || event.defaultPrevented || 0 !== event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}
		const url = new URL( link.href, window.location.href );
		if ( url.origin !== window.location.origin || url.pathname !== window.location.pathname ) {
			return;
		}
		event.preventDefault();
		if ( link.hasAttribute( 'data-feed-more' ) ) {
			more( link, url );
		} else {
			show( url, true, ! link.closest( '.hs-sf-filters, .hs-sf-classes' ) );
		}
	} );
	window.addEventListener( 'popstate', () => {
		// Hash-only history entries keep the rows that are already on screen.
		if ( window.location.pathname + window.location.search !== rendered ) {
			show( new URL( window.location.href ), false, false );
		}
	} );

	prepare( root );
	applyView();
	// A prerendered page has not been seen yet.
	if ( document.prerendering ) {
		document.addEventListener( 'prerenderingchange', remember, { once: true } );
	} else {
		remember();
	}
} )();
