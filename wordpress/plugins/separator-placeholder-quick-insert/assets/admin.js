( function ( $ ) {
	'use strict';

	var L10N = window.SPQI_ADMIN || {};

	function format( template, values ) {
		var i = 0;
		return String( template || '' )
			.replace( /%(\d)\$[ds]/g, function ( _m, n ) { return values[ Number( n ) - 1 ]; } )
			.replace( /%[ds]/g, function () { return values[ i++ ]; } );
	}

	function imagesLabel( n ) {
		var mod = n % 10;
		var mod100 = n % 100;
		if ( 1 === mod && 11 !== mod100 ) { return n + ' изображение'; }
		if ( mod >= 2 && mod <= 4 && ( mod100 < 12 || mod100 > 14 ) ) { return n + ' изображения'; }
		return n + ' изображений';
	}

	function icon( path ) {
		return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="' + path + '"/></svg>';
	}

	$( function () {
		var $list = $( '#spqi-list' );
		var $form = $( '#spqi-set-form' );
		var $status = $( '#spqi-status' );
		var $count = $( '#spqi-count' );
		var dirty = false;
		var frame;

		// ---------- Native dialogs (rename, delete) ----------
		$( '[data-spqi-dialog]' ).on( 'click', function () {
			var dialog = document.getElementById( this.getAttribute( 'data-spqi-dialog' ) );
			if ( ! dialog || typeof dialog.showModal !== 'function' ) { return; }
			var opener = this;
			dialog.showModal();
			var field = dialog.querySelector( 'input[type="text"]' );
			if ( field ) { field.select(); }
			$( dialog ).one( 'close', function () { opener.focus(); } );
		} );
		$( '.spqi-dialog [data-spqi-close]' ).on( 'click', function () {
			this.closest( 'dialog' ).close();
		} );
		$( '.spqi-dialog' ).on( 'click', function ( event ) {
			if ( event.target === this ) { this.close(); }
		} );

		if ( ! $list.length ) { return; }

		// ---------- State ----------
		function tiles() {
			return $list.children( 'li.spqi-tile' );
		}

		function announce( text ) {
			$status.text( text );
		}

		function markDirty( text ) {
			dirty = true;
			$form.addClass( 'is-dirty' );
			announce( text || L10N.dirty );
		}

		function refresh() {
			var $tiles = tiles();
			$count.text( imagesLabel( $tiles.length ) );
			$list.children( '.spqi-empty-state' ).remove();
			if ( ! $tiles.length ) {
				$list.append( $( '<li class="spqi-empty-state">' ).text( L10N.empty ) );
			}
			$tiles.each( function ( index ) {
				$( this ).find( '[data-spqi-move="-1"]' ).prop( 'disabled', 0 === index );
				$( this ).find( '[data-spqi-move="1"]' ).prop( 'disabled', index === $tiles.length - 1 );
			} );
		}

		$form.on( 'input', 'textarea', function () { markDirty(); } );
		$form.on( 'submit', function () { dirty = false; } );
		$( window ).on( 'beforeunload', function ( event ) {
			if ( ! dirty ) { return undefined; }
			event.preventDefault();
			event.returnValue = L10N.leave;
			return L10N.leave;
		} );

		// ---------- Adding from the media library ----------
		function tile( a ) {
			var thumb = a.url;
			if ( a.sizes ) {
				if ( a.sizes.medium && a.sizes.medium.url ) {
					thumb = a.sizes.medium.url;
				} else if ( a.sizes.thumbnail && a.sizes.thumbnail.url ) {
					thumb = a.sizes.thumbnail.url;
				}
			}
			var title = a.title || L10N.untitled;
			var $li = $( '<li class="spqi-tile">' )
				.attr( 'data-id', a.id )
				.attr( 'data-full', a.url )
				.attr( 'data-title', title );
			$( '<button type="button" class="spqi-tile__view">' )
				.attr( 'aria-label', format( L10N.viewAria, [ title ] ) )
				.append( $( '<img alt="" loading="lazy" decoding="async">' ).attr( 'src', thumb ) )
				.appendTo( $li );
			var $tools = $( '<span class="spqi-tile__tools">' ).appendTo( $li );
			$( '<button type="button" class="spqi-tile__tool" data-spqi-move="-1">' )
				.attr( 'aria-label', format( L10N.backAria, [ title ] ) ).html( icon( 'M15 18l-6-6 6-6' ) ).appendTo( $tools );
			$( '<button type="button" class="spqi-tile__tool" data-spqi-move="1">' )
				.attr( 'aria-label', format( L10N.fwdAria, [ title ] ) ).html( icon( 'M9 6l6 6-6 6' ) ).appendTo( $tools );
			$( '<button type="button" class="spqi-tile__tool spqi-tile__remove">' )
				.attr( 'aria-label', format( L10N.removeAria, [ title ] ) ).html( icon( 'M6 6l12 12M18 6L6 18' ) ).appendTo( $tools );
			$( '<input type="hidden" name="ids[]">' ).val( a.id ).appendTo( $li );
			return $li;
		}

		$( '#spqi-add' ).on( 'click', function ( e ) {
			e.preventDefault();
			if ( ! window.wp || ! window.wp.media ) { return; }
			if ( ! frame ) {
				frame = wp.media( {
					title: L10N.pickTitle,
					button: { text: L10N.pickButton },
					library: { type: 'image' },
					multiple: 'add',
				} );
				// Sections are filled from images already in the library: open on «Медиатека», not on upload.
				frame.on( 'open', function () {
					if ( frame.content && 'browse' !== frame.content.mode() ) { frame.content.mode( 'browse' ); }
				} );
				frame.on( 'select', function () {
					var added = 0;
					frame.state().get( 'selection' ).each( function ( att ) {
						var a = att.toJSON();
						if ( $list.children( 'li[data-id="' + Number( a.id ) + '"]' ).length ) { return; }
						$list.append( tile( a ) );
						added++;
					} );
					frame.state().get( 'selection' ).reset();
					refresh();
					if ( added ) { markDirty( format( L10N.added, [ added ] ) ); }
				} );
			}
			frame.open();
		} );

		// ---------- Remove and move ----------
		$list.on( 'click', '.spqi-tile__remove', function ( e ) {
			e.preventDefault();
			var $li = $( this ).closest( 'li' );
			var $next = $li.next( '.spqi-tile' ).length ? $li.next( '.spqi-tile' ) : $li.prev( '.spqi-tile' );
			$li.remove();
			refresh();
			markDirty( L10N.removed );
			( $next.length ? $next.find( '.spqi-tile__remove' ) : $( '#spqi-add' ) ).trigger( 'focus' );
		} );

		$list.on( 'click', '[data-spqi-move]', function ( e ) {
			e.preventDefault();
			var step = Number( this.getAttribute( 'data-spqi-move' ) );
			var $li = $( this ).closest( 'li' );
			var $target = step < 0 ? $li.prev( '.spqi-tile' ) : $li.next( '.spqi-tile' );
			if ( ! $target.length ) { return; }
			if ( step < 0 ) { $li.insertBefore( $target ); } else { $li.insertAfter( $target ); }
			refresh();
			var $same = $li.find( '[data-spqi-move="' + step + '"]' );
			( $same.prop( 'disabled' ) ? $li.find( '[data-spqi-move="' + -step + '"]' ) : $same ).trigger( 'focus' );
			markDirty( format( L10N.moved, [ tiles().index( $li ) + 1, tiles().length ] ) );
		} );

		if ( $.fn.sortable ) {
			$list.sortable( {
				items: '> li.spqi-tile',
				cancel: '.spqi-tile__tools, .spqi-tile__tools *',
				distance: 6,
				tolerance: 'pointer',
				placeholder: 'spqi-tile spqi-tile--placeholder',
				forcePlaceholderSize: true,
				update: function ( _event, ui ) {
					refresh();
					markDirty( format( L10N.moved, [ tiles().index( ui.item ) + 1, tiles().length ] ) );
				},
			} );
		}
		refresh();

		// ---------- Large preview ----------
		var $lb = null;
		var current = -1;
		var lastOpener = null;

		function buildLightbox() {
			$lb = $(
				'<div class="spqi-lightbox" role="dialog" aria-modal="true" tabindex="-1">' +
					'<button type="button" class="spqi-lb-btn spqi-lb-close">' + icon( 'M6 6l12 12M18 6L6 18' ) + '</button>' +
					'<button type="button" class="spqi-lb-btn spqi-lb-prev">' + icon( 'M15 18l-6-6 6-6' ) + '</button>' +
					'<button type="button" class="spqi-lb-btn spqi-lb-next">' + icon( 'M9 6l6 6-6 6' ) + '</button>' +
					'<figure class="spqi-lb-figure">' +
						'<img class="spqi-lb-image" alt="">' +
						'<figcaption class="spqi-lb-caption"></figcaption>' +
					'</figure>' +
				'</div>'
			).appendTo( document.body );
			$lb.find( '.spqi-lb-close' ).attr( 'aria-label', L10N.closeAria ).on( 'click', closeLb );
			$lb.find( '.spqi-lb-prev' ).attr( 'aria-label', L10N.prevAria ).on( 'click', function () { showAt( current - 1 ); } );
			$lb.find( '.spqi-lb-next' ).attr( 'aria-label', L10N.nextAria ).on( 'click', function () { showAt( current + 1 ); } );
			$lb.on( 'click', function ( e ) {
				if ( e.target === $lb[0] ) { closeLb(); }
			} );
		}

		function showAt( idx ) {
			var arr = tiles().toArray();
			if ( ! arr.length ) { closeLb(); return; }
			if ( idx < 0 ) { idx = arr.length - 1; }
			if ( idx >= arr.length ) { idx = 0; }
			current = idx;
			var $li = $( arr[ idx ] );
			var title = $li.attr( 'data-title' ) || '';
			$lb.attr( 'aria-label', title );
			$lb.find( '.spqi-lb-image' ).attr( 'src', $li.attr( 'data-full' ) ).attr( 'alt', title );
			$lb.find( '.spqi-lb-caption' ).text( title + ' · ' + ( idx + 1 ) + ' / ' + arr.length );
			$lb.find( '.spqi-lb-prev, .spqi-lb-next' ).prop( 'hidden', arr.length < 2 );
		}

		function onKey( e ) {
			if ( 'Escape' === e.key ) { e.preventDefault(); closeLb(); }
			else if ( 'ArrowLeft' === e.key ) { showAt( current - 1 ); }
			else if ( 'ArrowRight' === e.key ) { showAt( current + 1 ); }
			else if ( 'Tab' === e.key ) {
				var $f = $lb.find( 'button:visible' );
				var first = $f.get( 0 );
				var last = $f.get( $f.length - 1 );
				if ( e.shiftKey && document.activeElement === first ) { e.preventDefault(); last.focus(); }
				else if ( ! e.shiftKey && document.activeElement === last ) { e.preventDefault(); first.focus(); }
			}
		}

		function openLb( idx, opener ) {
			if ( ! $lb ) { buildLightbox(); }
			lastOpener = opener;
			$lb.addClass( 'is-open' );
			document.addEventListener( 'keydown', onKey );
			showAt( idx );
			$lb.find( '.spqi-lb-close' ).trigger( 'focus' );
		}

		function closeLb() {
			if ( ! $lb ) { return; }
			$lb.removeClass( 'is-open' );
			document.removeEventListener( 'keydown', onKey );
			if ( lastOpener && document.body.contains( lastOpener ) ) { lastOpener.focus(); }
		}

		$list.on( 'click', '.spqi-tile__view', function ( e ) {
			e.preventDefault();
			var idx = tiles().index( $( this ).closest( 'li' ) );
			if ( idx >= 0 ) { openLb( idx, this ); }
		} );
	} );
} )( jQuery );
