/* hs-lost-images: printed inline at the top of <head> by hs-lost-images.php, which explains the rules. */
( function ( doc ) {
	'use strict';
	const uploads = location.origin + '/wp-content/uploads/';
	const ads = 'a[href*="/ad-go/"], [data-hs-ad], .site-opening-note, .code-block';
	const lists = '.td-module-thumb, .hs-cat-row__thumb, .hs-sf-thumb, .hs-article-card';
	const texts = '.td-post-content, .td-page-content';
	// A wrapper with an id is the target of a link. WordPress gives every caption an id of its own: «attachment_123».
	const wrappers = ':is(a, p, strong, b, em, u, font, center, h1, h2, h3, h4, h5, h6, ul, ol, li, table, thead, tbody, tr, td, th, figure, picture, .wp-caption, .gallery-item, .gallery-icon, .su-custom-gallery, .su-custom-gallery-slide, .su-carousel-slide, .su-slider-slide, :is(div, span, i):not([class]), .su-table, .su-note, .su-note-inner, .hs-table-scroll):not([id]:not([id^="attachment_"]), [name])';
	const blanks = 'br, wbr, col, colgroup, source, noscript, script, style, .su-custom-gallery-title, .su-carousel-slide-title, .su-slider-slide-title, .su-clear, .hs-lost';
	const sliders = '.td-gallery, .su-slider, .su-carousel';
	const panels = '.su-spoiler-content, .su-box-content, .su-tabs-pane, .sue-content-slide';
	const answers = new Map();
	// By default a browser stops after 250 records, and an old one would answer for a later request of the same file.
	performance.setResourceTimingBufferSize( 2000 );

	// Only an answer «there is no such file» counts: a dropped connection or a busy server gives the picture back later.
	function isGone( url ) {
		// The status is 0 when there was no answer at all; Safari has no such field.
		const { responseStatus } = performance.getEntriesByName( url ).pop() || {};
		if ( undefined !== responseStatus ) {
			return Promise.resolve( 404 === responseStatus );
		}
		if ( ! answers.has( url ) ) {
			answers.set( url, fetch( url, { method: 'HEAD' } ).then(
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
		// A <source> outranks src: left in place, it would ask for the lost file again and again.
		( img.closest( 'picture' ) || img ).querySelectorAll( 'source' ).forEach( ( source ) => source.remove() );
		img.removeAttribute( 'srcset' );
		img.removeAttribute( 'sizes' );
		img.src = src;
	}

	// An empty picture of the same shape; its look is the background in the stylesheet.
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
			// The name of a picture says nothing without it. A sentence, an address, a long text or the code of a deck does.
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
				// A cell alone would pull the rest of its row aside, a row beside a tall cell the rows below it.
				if ( ! box.matches( 'td, th' ) && ! ( box.matches( 'tr' ) && box.closest( 'table' ).querySelector( '[rowspan]' ) ) ) {
					top = box;
					top.classList.add( 'hs-lost' );
				}
			}
		};
		img.classList.add( 'hs-lost' );
		climb( img.parentElement );
		// A caption that stays was drawn over the picture, white.
		img.closest( '.hs-caption-over' )?.classList.remove( 'hs-caption-over' );
		const slider = img.closest( sliders );
		if ( slider ) {
			// The other slides wait to be turned to: ask for them now to learn whether the slider has anything to show.
			slider.querySelectorAll( 'img[data-lazy-src][src^="data:"]' ).forEach( ( other ) => {
				other.src = other.dataset.lazySrc;
			} );
			climb( slider );
			if ( slider.matches( '.hs-lost' ) ) {
				// The theme's gallery still answers to ← and →, and without a width it never stops counting.
				window.jQuery?.( slider ).find( '.td-doubleSlider-1, .td-doubleSlider-2' ).iosSlider?.( 'destroy' );
			}
		}
		const panel = top.parentElement;
		if ( panel.matches( panels ) && [ ...panel.childNodes ].every( isBlank ) ) {
			const note = doc.createElement( 'p' );
			note.className = 'hs-lost-note';
			note.textContent = 'Картинка не сохранилась';
			panel.append( note );
		}
	}

	function settle( img, url ) {
		const root = img.closest( texts );
		// Another file of the same picture: the one in src, then the original of a lost thumbnail.
		const next = /^http/.test( img.src ) && img.src !== url ? img.src : url.replace( /-\d+x\d+(?=\.\w+$)/, '' );
		if ( next !== url ) {
			show( img, next );
		} else if ( img.closest( '.td-post-featured-image' ) ) {
			standIn( img, 'hs-lost-cover' );
		} else if ( img.closest( lists ) ) {
			standIn( img, 'hs-lost-thumb' );
		} else if ( root ) {
			hide( img, root );
		}
	}

	doc.addEventListener( 'error', ( event ) => {
		const img = event.target;
		const url = img && 'IMG' === img.tagName ? img.currentSrc || img.src : '';
		if ( ! url.startsWith( uploads ) || img.closest( ads ) ) {
			return;
		}
		// A card tile has its own substitute and hears of the failure after this listener: look again when it is done.
		setTimeout( () => isGone( url ).then( ( gone ) => {
			if ( gone && img.isConnected && url === ( img.currentSrc || img.src ) ) {
				settle( img, url );
			}
		} ) );
	}, true );
}( document ) );
