/* hs-lost-images: printed inline at the top of <head> by hs-lost-images.php, which explains the rules. */
( function ( doc ) {
	'use strict';
	const uploads = location.origin + '/wp-content/uploads/';
	const ads = 'a[href*="/ad-go/"], [data-hs-ad], .site-opening-note, .code-block';
	const lists = '.td-module-thumb, .hs-cat-row__thumb, .hs-sf-thumb, .hs-article-card';
	const texts = '.td-post-content, .td-page-content';
	const wrappers = ':is(a, p, strong, b, em, u, font, center, h1, h2, h3, h4, h5, h6, ul, ol, li, table, thead, tbody, tr, td, th, :is(div, span, i):not([class]), .su-table, .su-note, .su-note-inner, .hs-table-scroll):not([id], [name], [rowspan])';
	const blanks = 'br, wbr, col, colgroup, noscript, script, style, .hs-lost';
	const panels = '.su-spoiler-content, .su-box-content, .su-tabs-pane, .sue-content-slide';
	const answers = new Map();

	// Only an answer «there is no such file» counts: a dropped connection or a busy server gives the picture back later.
	function isGone( url ) {
		if ( ! answers.has( url ) ) {
			const entry = performance.getEntriesByName( url ).pop();
			answers.set( url, entry && entry.responseStatus
				? Promise.resolve( 404 === entry.responseStatus )
				: fetch( url, { method: 'HEAD' } ).then( ( response ) => 404 === response.status, () => false ) );
		}
		return answers.get( url );
	}

	function show( img, src ) {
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
		return node.matches( blanks ) || ( node.matches( wrappers ) && [ ...node.childNodes ].every( isBlank ) );
	}

	function hide( img, root ) {
		const figure = img.closest( 'figure, .wp-caption' );
		let top = figure && root.contains( figure ) && 1 === figure.querySelectorAll( 'img' ).length ? figure : img;
		top.classList.add( 'hs-lost' );
		for ( let box = top.parentElement; box !== root && isBlank( box ); box = box.parentElement ) {
			// A cell alone would pull the rest of its row aside.
			if ( ! box.matches( 'td, th' ) ) {
				top = box;
				top.classList.add( 'hs-lost' );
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
		const next = img.srcset && img.src && img.src !== url ? img.src : url.replace( /-\d+x\d+(?=\.\w+$)/, '' );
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
