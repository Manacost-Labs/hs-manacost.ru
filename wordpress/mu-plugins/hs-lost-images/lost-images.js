/* hs-lost-images: printed inline at the top of <head> by hs-lost-images.php, which explains the rules. */
( function ( doc ) {
	'use strict';
	const uploads = location.origin + '/wp-content/uploads/';
	const ads = 'a[href*="/ad-go/"], [data-hs-ad], .site-opening-note, .code-block';
	const lists = '.td-module-thumb, .hs-cat-row__thumb, .hs-sf-thumb, .hs-article-card';
	const texts = '.td-post-content, .td-page-content';
	const wrappers = ':is(a, p, strong, b, em, u, font, center, h1, h2, h3, h4, h5, h6, ul, ol, li, table, thead, tbody, tr, td, th, figure, picture, .wp-caption, .gallery-item, .gallery-icon, .su-custom-gallery, .su-custom-gallery-slide, .su-carousel-slide, .su-slider-slide, :is(div, span, i):not([class]), .su-table, .su-note, .su-note-inner, .hs-table-scroll):not([id]:not([id^="attachment_"]), [name])';
	const blanks = 'br, wbr, col, colgroup, source, noscript, script, style, .su-custom-gallery-title, .su-carousel-slide-title, .su-slider-slide-title, .su-clear, .hs-lost';
	const sliders = '.td-gallery, .su-slider, .su-carousel';
	const panels = '.su-spoiler-content, .su-box-content, .su-tabs-pane, .sue-content-slide';
	const answers = new Map();
	performance.setResourceTimingBufferSize( 2000 );

	function isGone( url ) {
		const { responseStatus, initiatorType } = performance.getEntriesByName( url, 'resource' ).pop() || {};
		if ( ! url.startsWith( uploads ) ) {
			return Promise.resolve( 'img' === initiatorType && [ 404, 410 ].includes( responseStatus ) );
		}
		if ( undefined !== responseStatus ) {
			return Promise.resolve( 404 === responseStatus );
		}
		if ( ! answers.has( url ) ) {
			answers.set( url, fetch( url, { method: 'HEAD', mode: 'same-origin' } ).then(
				( response ) => 404 === response.status,
				() => {
					answers.delete( url );
					return false;
				}
			) );
		}
		return answers.get( url );
	}

	function show( img, src ) {
		( img.closest( 'picture' ) || img ).querySelectorAll( 'source' ).forEach( ( source ) => source.remove() );
		img.removeAttribute( 'srcset' );
		img.removeAttribute( 'sizes' );
		img.src = src;
	}

	function standIn( img, look ) {
		const [ width, height ] = [ 'width', 'height' ].map( ( side ) => parseInt( img.getAttribute( side ), 10 ) || img[ side ] || 1 );
		img.classList.add( look );
		show( img, `data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 ${ width } ${ height }'/%3E` );
	}

	function isBlank( node ) {
		if ( 1 !== node.nodeType ) {
			return 3 !== node.nodeType || '' === node.data.trim();
		}
		if ( node.matches( 'figcaption, .wp-caption-text' ) ) {
			return ! /[.!?…]["»)]*$|:\/\/|.{60}/s.test( node.textContent.trim() );
		}
		return node.matches( blanks )
			|| ( node.matches( wrappers ) && [ ...node.childNodes ].every( isBlank ) )
			|| ( node.matches( sliders ) && [ ...node.querySelectorAll( 'img' ) ].every( ( img ) => img.matches( '.hs-lost' ) ) );
	}

	function hide( img, root ) {
		let top = img;
		const climb = ( box ) => {
			for ( ; box !== root && isBlank( box ); box = box.parentElement ) {
				// Keep table columns aligned.
				if ( ! box.matches( 'td, th' ) && ! ( box.matches( 'tr' ) && box.closest( 'table' ).querySelector( '[rowspan]' ) ) ) {
					top = box;
					top.classList.add( 'hs-lost' );
				}
			}
		};
		img.classList.add( 'hs-lost' );
		climb( img.parentElement );
		img.closest( '.hs-caption-over' )?.classList.remove( 'hs-caption-over' );
		const slider = img.closest( sliders );
		if ( slider ) {
			// Only check other local slides.
			slider.querySelectorAll( 'img[data-lazy-src][src^="data:"]' ).forEach( ( other ) => {
				const link = doc.createElement( 'a' );
				link.href = other.dataset.lazySrc;
				if ( link.href.startsWith( uploads ) ) {
					other.src = link.href;
				}
			} );
			climb( slider );
			if ( slider.matches( '.hs-lost' ) ) {
				// A zero-width gallery loops forever on arrow keys.
				window.jQuery?.( slider ).find( '.td-doubleSlider-1, .td-doubleSlider-2' ).iosSlider?.( 'destroy' );
			}
		}
		const panel = top.parentElement;
		let note;
		if ( panel.matches( panels ) && [ ...panel.childNodes ].every( isBlank ) ) {
			note = doc.createElement( 'p' );
			note.className = 'hs-lost-note';
			note.textContent = 'Картинка не сохранилась';
			panel.append( note );
		}
		img.addEventListener( 'load', () => {
			for ( let box = img; box && box !== root; box = box.parentElement ) {
				box.classList.remove( 'hs-lost' );
			}
			note?.remove();
		}, { once: true } );
	}

	function settle( img, url ) {
		const root = img.closest( texts );
		if ( ! url.startsWith( uploads ) ) {
			if ( root && img.src === url && ! img.srcset && ! img.closest( 'picture,' + lists ) ) {
				hide( img, root );
			}
			return;
		}
		const next = /^http/.test( img.src ) && img.src !== url ? img.src : url.replace( /-\d+x\d+(?=\.\w+$)/, '' );
		if ( next !== url ) {
			if ( next.startsWith( uploads ) ) {
				show( img, next );
			}
		} else if ( img.closest( '.td-post-featured-image' ) ) {
			standIn( img, 'hs-lost-cover' );
		} else if ( img.closest( lists ) ) {
			standIn( img, 'hs-lost-thumb' );
		} else if ( root ) {
			hide( img, root );
		}
	}

	doc.addEventListener( 'DOMContentLoaded', () => {
		doc.querySelectorAll( 'img.hs-lost:not([src])' ).forEach( ( img ) => {
			const root = img.closest( texts );
			if ( root && ! img.closest( ads ) ) {
				hide( img, root );
			}
		} );
	} );

	doc.addEventListener( 'error', ( event ) => {
		const img = event.target;
		const url = img && 'IMG' === img.tagName ? img.currentSrc || img.src : '';
		const external = /^https?:/.test( url ) && ! url.startsWith( location.origin + '/' );
		if ( ( ! external && ! url.startsWith( uploads ) ) || img.closest( ads ) ) {
			return;
		}
		// Let components substitute their own images first.
		setTimeout( () => isGone( url ).then( ( gone ) => {
			if ( gone && img.isConnected && img.complete && ! img.naturalWidth && url === ( img.currentSrc || img.src ) ) {
				settle( img, url );
			}
		} ) );
	}, true );
}( document ) );
