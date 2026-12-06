( function () {
	'use strict';

	var cfg  = window.SPQI_CLASSIC || {};
	var i18n = cfg.i18n || {};
	var cache = null;
	var fetching = null;

	function loadItems() {
		if ( cache ) { return Promise.resolve( cache ); }
		if ( fetching ) { return fetching; }
		if ( window.wp && window.wp.apiFetch ) {
			fetching = wp.apiFetch( { path: '/spqi/v1/items' } );
		} else {
			fetching = fetch( cfg.restUrl, {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce },
			} ).then( function ( r ) { return r.json(); } );
		}
		fetching = fetching.then( function ( data ) {
			cache = normalize( data );
			return cache;
		} ).catch( function () {
			cache = normalize( null );
			return cache;
		} );
		return fetching;
	}

	// Built-in tabs first, then the sections added in Tools → Разделители и заглушки.
	function normalize( data ) {
		data = data || {};
		if ( Array.isArray( data.sections ) && data.sections.length ) {
			return data.sections.map( function ( section ) {
				return {
					key: String( section.key ),
					label: String( section.label || section.key ),
					description: String( section.description || '' ),
					items: Array.isArray( section.items ) ? section.items : [],
				};
			} );
		}
		var descriptions = data.descriptions || {};
		return [ 'separators', 'placeholders', 'misc', 'preview' ].map( function ( key ) {
			return {
				key: key,
				label: i18n[ key ] || key,
				description: descriptions[ key ] || '',
				items: Array.isArray( data[ key ] ) ? data[ key ] : [],
			};
		} );
	}

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( k ) {
				if ( k === 'className' ) { node.className = attrs[k]; }
				else if ( k === 'onClick' ) { node.addEventListener( 'click', attrs[k] ); }
				else if ( k === 'text' ) { node.textContent = attrs[k]; }
				else { node.setAttribute( k, attrs[k] ); }
			} );
		}
		( children || [] ).forEach( function ( c ) {
			if ( c == null ) { return; }
			node.appendChild( typeof c === 'string' ? document.createTextNode( c ) : c );
		} );
		return node;
	}

	function buildGrid( items, onPick ) {
		if ( ! items || ! items.length ) {
			return el( 'div', { className: 'spqi-c-empty' }, [ i18n.empty || '' ] );
		}
		var grid = el( 'div', { className: 'spqi-c-grid' } );
		items.forEach( function ( it ) {
			var img = el( 'img', { src: it.thumb, alt: it.alt || '', loading: 'lazy' } );
			var btn = el( 'button', {
				type: 'button',
				className: 'spqi-c-tile',
				title: it.title || '',
				'aria-label': it.alt || it.title || '',
				onClick: function () { onPick( it ); },
			}, [ img ] );
			grid.appendChild( btn );
		} );
		return grid;
	}

	function openPicker( editor ) {
		var overlay = el( 'div', { className: 'spqi-c-overlay', role: 'dialog', 'aria-modal': 'true', 'aria-label': i18n.title || '' } );
		var modal   = el( 'div', { className: 'spqi-c-modal' } );

		var header = el( 'div', { className: 'spqi-c-header' }, [
			el( 'h2', { className: 'spqi-c-title', text: i18n.title || '' } ),
			el( 'button', {
				type: 'button',
				className: 'spqi-c-close',
				'aria-label': i18n.close || 'Close',
				onClick: function () { close(); },
			}, [ '×' ] ),
		] );

		var tabs = el( 'div', { className: 'spqi-c-tabs', role: 'tablist', 'aria-label': i18n.title || '' } );
		var body = el( 'div', { className: 'spqi-c-body', role: 'tabpanel', id: 'spqi-c-panel', tabindex: '0' }, [
			el( 'div', { className: 'spqi-c-loading', text: i18n.loading || '' } ),
		] );

		function pick( item ) {
			var html = '<img src="' + escapeAttr( item.url ) + '" alt="' + escapeAttr( item.alt || '' ) + '" class="wp-image-' + parseInt( item.id, 10 ) + '" />';
			if ( editor && editor.insertContent ) {
				editor.insertContent( html );
			}
			close();
		}

		function tabButtons() {
			return Array.prototype.slice.call( tabs.querySelectorAll( '.spqi-c-tab' ) );
		}

		function setTab( section, focus ) {
			tabButtons().forEach( function ( b ) {
				var on = b.getAttribute( 'data-tab' ) === section.key;
				b.classList.toggle( 'is-active', on );
				b.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				b.setAttribute( 'tabindex', on ? '0' : '-1' );
				if ( on ) {
					body.setAttribute( 'aria-labelledby', b.id );
					if ( focus ) { b.focus(); }
				}
			} );
			body.innerHTML = '';
			if ( section.description ) {
				body.appendChild( el( 'p', { className: 'spqi-c-desc', text: section.description } ) );
			}
			body.appendChild( buildGrid( section.items, pick ) );
		}

		tabs.addEventListener( 'keydown', function ( e ) {
			var list = tabButtons();
			var index = list.indexOf( document.activeElement );
			if ( index < 0 ) { return; }
			var next = -1;
			if ( 'ArrowRight' === e.key ) { next = ( index + 1 ) % list.length; }
			else if ( 'ArrowLeft' === e.key ) { next = ( index - 1 + list.length ) % list.length; }
			else if ( 'Home' === e.key ) { next = 0; }
			else if ( 'End' === e.key ) { next = list.length - 1; }
			if ( next < 0 ) { return; }
			e.preventDefault();
			list[ next ].click();
			list[ next ].focus();
		} );

		loadItems().then( function ( sections ) {
			sections.forEach( function ( section, idx ) {
				tabs.appendChild( el( 'button', {
					type: 'button',
					className: 'spqi-c-tab',
					role: 'tab',
					id: 'spqi-c-tab-' + section.key,
					'data-tab': section.key,
					'aria-controls': 'spqi-c-panel',
					'aria-selected': 0 === idx ? 'true' : 'false',
					tabindex: 0 === idx ? '0' : '-1',
					text: section.label,
					onClick: function () { setTab( section, false ); },
				} ) );
			} );
			if ( sections.length ) { setTab( sections[0], true ); }
		} );

		modal.appendChild( header );
		modal.appendChild( tabs );
		modal.appendChild( body );
		overlay.appendChild( modal );
		document.body.appendChild( overlay );

		function onKey( e ) { if ( 27 === e.keyCode ) { close(); } }
		function onOverlayClick( e ) { if ( e.target === overlay ) { close(); } }

		function close() {
			document.removeEventListener( 'keydown', onKey );
			overlay.removeEventListener( 'click', onOverlayClick );
			if ( overlay.parentNode ) { overlay.parentNode.removeChild( overlay ); }
			if ( editor && typeof editor.focus === 'function' ) { editor.focus(); }
		}

		document.addEventListener( 'keydown', onKey );
		overlay.addEventListener( 'click', onOverlayClick );
	}

	function escapeAttr( s ) {
		return String( s )
			.replace( /&/g, '&amp;' )
			.replace( /"/g, '&quot;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	}

	window.SPQI = window.SPQI || {};
	window.SPQI.openPicker = openPicker;
} )();
