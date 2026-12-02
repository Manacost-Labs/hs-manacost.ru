/**
 * «Лента сайта»: relative day names, «Новое» since the previous visit, compact view,
 * and smooth in-place tabs, crests and pages. The latest articles above stay put.
 * Every link also works without this script.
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
	const calm = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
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

	// The tab underline slides to the chosen tab.
	const tabs = root.querySelector( '[data-feed-tabs]' );
	let bar = null;
	const placeBar = () => {
		if ( ! tabs ) {
			return;
		}
		if ( ! bar ) {
			bar = document.createElement( 'span' );
			bar.className = 'hs-sf-filters__bar';
			bar.setAttribute( 'aria-hidden', 'true' );
			tabs.append( bar );
			tabs.classList.add( 'hs-sf-filters--js' );
		}
		const current = tabs.querySelector( 'a[aria-current]' );
		if ( ! current ) {
			bar.style.opacity = '0';
			return;
		}
		bar.style.opacity = '1';
		bar.style.width = current.offsetWidth + 'px';
		bar.style.transform = 'translate(' + current.offsetLeft + 'px,' + ( current.offsetTop + current.offsetHeight - 2 ) + 'px)';
	};
	// On phones the tabs scroll sideways: bring the chosen one into view (only when it changes).
	const revealTab = () => {
		const current = tabs ? tabs.querySelector( 'a[aria-current]' ) : null;
		if ( ! current || tabs.scrollWidth <= tabs.clientWidth ) {
			return;
		}
		const left = current.offsetLeft - 16;
		if ( left < tabs.scrollLeft || current.offsetLeft + current.offsetWidth > tabs.scrollLeft + tabs.clientWidth ) {
			tabs.scrollTo( { left: Math.max( 0, left ), behavior: calm ? 'auto' : 'smooth' } );
		}
	};
	const markTab = ( href ) => {
		if ( ! tabs ) {
			return;
		}
		tabs.querySelectorAll( 'a[data-feed-nav]' ).forEach( ( link ) => {
			if ( link.getAttribute( 'href' ) === href ) {
				link.setAttribute( 'aria-current', 'page' );
			} else {
				link.removeAttribute( 'aria-current' );
			}
		} );
		placeBar();
		revealTab();
	};

	const fetchFeed = async ( url, controller ) => {
		const timer = setTimeout( () => controller.abort(), 10000 );
		try {
			const response = await fetch( url, { credentials: 'same-origin', signal: controller.signal, headers: { Accept: 'text/html' } } );
			if ( ! response.ok && 404 !== response.status ) {
				throw new Error( 'feed_' + response.status );
			}
			const page = new DOMParser().parseFromString( await response.text(), 'text/html' );
			const list = page.querySelector( '#hs-site-feed [data-feed-list]' );
			if ( ! list ) {
				throw new Error( 'feed_markup' );
			}
			const tab = page.querySelector( '#hs-site-feed [data-feed-tabs] a[aria-current]' );
			return {
				list,
				tab: tab ? tab.getAttribute( 'href' ) : null,
				latest: page.querySelector( '#hs-site-feed .hs-sf-latest' ),
				picker: page.querySelector( '#hs-site-feed [data-feed-picker]' ),
			};
		} finally {
			clearTimeout( timer );
		}
	};

	const heading = () => root.querySelector( '.hs-sf-bt--feed' );
	const idsOf = ( scope ) => ( scope ? Array.from( scope.querySelectorAll( '[data-id]' ) ).map( ( node ) => node.dataset.id ).join( ',' ) : '' );
	const scrollToFeed = () => {
		const target = heading();
		if ( target && target.getBoundingClientRect().top < 0 ) {
			window.scrollTo( { top: target.getBoundingClientRect().top + window.scrollY - 16, behavior: calm ? 'auto' : 'smooth' } );
		}
	};

	// One change at a time: a newer click cancels the previous request.
	let request = 0;
	let active = null;
	let settling = null;
	let rendered = window.location.pathname + window.location.search;
	const show = async ( url, options ) => {
		if ( settling ) {
			settling();
		}
		const list = root.querySelector( '[data-feed-list]' );
		const ticket = ++request;
		if ( active ) {
			active.abort();
		}
		const controller = new AbortController();
		active = controller;
		if ( options.tab ) {
			markTab( options.tab );
		}
		if ( options.page ) {
			scrollToFeed();
		}
		// Hold the height so the page does not jump while the next rows load.
		list.style.minHeight = list.offsetHeight + 'px';
		list.setAttribute( 'aria-busy', 'true' );
		try {
			const next = await fetchFeed( url.href, controller );
			if ( ticket !== request ) {
				return;
			}
			const fresh = next.list;
			prepare( fresh );
			fresh.style.minHeight = list.style.minHeight;
			list.replaceWith( fresh );
			// A cached page may show an older top block: lists leave out the current newest posts, so keep both in step.
			const latest = root.querySelector( '.hs-sf-latest' );
			if ( latest && next.latest && idsOf( latest ) !== idsOf( next.latest ) ) {
				prepare( next.latest );
				latest.replaceWith( next.latest );
			}
			applyView();
			markTab( next.tab );
			// The «Все рубрики» button names the chosen category, so it follows the list.
			const picker = root.querySelector( '[data-feed-picker]' );
			if ( picker && next.picker ) {
				picker.replaceWith( next.picker );
				if ( options.picker ) {
					next.picker.querySelector( 'summary' ).focus( { preventScroll: true } );
				}
			}
			rendered = url.pathname + url.search;
			if ( options.push ) {
				window.history.pushState( { hsSiteFeed: true }, '', url.href );
			}
			let timer = 0;
			const settle = () => {
				clearTimeout( timer );
				fresh.classList.remove( 'hs-sf-list--in' );
				fresh.style.minHeight = '';
				if ( settling === settle ) {
					settling = null;
				}
			};
			settling = settle;
			if ( calm ) {
				settle();
			} else {
				fresh.classList.add( 'hs-sf-list--in' );
				fresh.addEventListener( 'animationend', ( event ) => {
					if ( event.target === fresh ) {
						settle();
					}
				} );
				timer = setTimeout( settle, 600 );
			}
			// A crest or page link was replaced with the list: keep keyboard focus nearby.
			if ( options.focus && ! options.picker ) {
				const links = Array.from( fresh.querySelectorAll( 'a[href]' ) );
				const head = heading();
				const target = links.find( ( link ) => link.getAttribute( 'href' ) === options.focus.href )
					|| ( options.focus.label && links.find( ( link ) => link.getAttribute( 'aria-label' ) === options.focus.label ) )
					|| ( head ? head.querySelector( 'h1' ) : null );
				if ( target ) {
					if ( 'H1' === target.tagName ) {
						target.setAttribute( 'tabindex', '-1' );
					}
					target.focus( { preventScroll: true } );
				}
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

	root.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( 'button[data-view]' );
		if ( button ) {
			view = 'compact' === button.dataset.view ? 'compact' : 'full';
			write( 'localStorage', VIEW, view );
			applyView();
			return;
		}
		const link = event.target.closest( 'a[data-feed-nav]' );
		if ( ! link || event.defaultPrevented || 0 !== event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}
		const url = new URL( link.href, window.location.href );
		// Markup from an older cached page has no swappable list: let the link navigate.
		if ( url.origin !== window.location.origin || url.pathname !== window.location.pathname || ! root.querySelector( '[data-feed-list]' ) ) {
			return;
		}
		event.preventDefault();
		const picker = link.closest( '[data-feed-picker]' );
		if ( picker ) {
			picker.open = false;
		}
		if ( url.pathname + url.search === rendered && ! active ) {
			return;
		}
		const inTabs = Boolean( link.closest( '[data-feed-tabs]' ) );
		const inPager = Boolean( link.closest( '.hs-sf-pager' ) );
		show( url, {
			push: true,
			tab: inTabs ? link.getAttribute( 'href' ) : null,
			page: inPager,
			picker: Boolean( picker ),
			focus: inTabs ? null : { href: link.getAttribute( 'href' ), label: link.getAttribute( 'aria-label' ) },
		} );
	} );
	// The category list closes on a click elsewhere and on Escape, like a native select.
	document.addEventListener( 'click', ( event ) => {
		const picker = root.querySelector( '[data-feed-picker][open]' );
		if ( picker && ! picker.contains( event.target ) ) {
			picker.open = false;
		}
	} );
	document.addEventListener( 'keydown', ( event ) => {
		const picker = root.querySelector( '[data-feed-picker][open]' );
		if ( picker && 'Escape' === event.key ) {
			picker.open = false;
			picker.querySelector( 'summary' ).focus();
		}
	} );
	window.addEventListener( 'popstate', () => {
		// Hash-only history entries keep the rows that are already on screen.
		if ( window.location.pathname + window.location.search !== rendered && root.querySelector( '[data-feed-list]' ) ) {
			show( new URL( window.location.href ), { push: false, tab: null, page: false, picker: false, focus: null } );
		}
	} );
	// Re-measure the underline when tab widths change: resize, late fonts or styles.
	let frame = 0;
	const remeasure = () => {
		if ( ! frame ) {
			frame = window.requestAnimationFrame( () => {
				frame = 0;
				placeBar();
			} );
		}
	};
	window.addEventListener( 'resize', remeasure );
	if ( tabs && window.ResizeObserver ) {
		new window.ResizeObserver( remeasure ).observe( tabs );
	}
	if ( document.fonts && document.fonts.ready ) {
		document.fonts.ready.then( remeasure );
	}

	prepare( root );
	applyView();
	placeBar();
	// Enable the sliding animation only after the first placement.
	window.requestAnimationFrame( () => {
		if ( tabs ) {
			tabs.classList.add( 'hs-sf-filters--ready' );
		}
	} );
	// A prerendered page has not been seen yet.
	if ( document.prerendering ) {
		document.addEventListener( 'prerenderingchange', remember, { once: true } );
	} else {
		remember();
	}
} )();
