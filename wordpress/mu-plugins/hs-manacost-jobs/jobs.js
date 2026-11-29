/**
 * Vacancies pages: filters the server-rendered list and validates application forms.
 * Without this script the list and vacancy pages still read fully; forms stay locked.
 */
( function () {
	'use strict';

	var root = document.getElementById( 'mc-jobs' );
	if ( ! root ) {
		return;
	}

	function qs( selector, scope ) {
		return ( scope || root ).querySelector( selector );
	}

	function qsa( selector, scope ) {
		return Array.prototype.slice.call( ( scope || root ).querySelectorAll( selector ) );
	}

	function scrollToEl( el ) {
		if ( ! el ) {
			return;
		}
		var top = el.getBoundingClientRect().top + window.pageYOffset - 16;
		var reduce = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		window.scrollTo( { top: Math.max( 0, top ), behavior: reduce ? 'auto' : 'smooth' } );
	}

	function toast( text ) {
		var t = qs( '.mcj-toast' );
		if ( ! t ) {
			return;
		}
		t.textContent = text;
		t.classList.add( 'is-on' );
		window.clearTimeout( toast.timer );
		toast.timer = window.setTimeout( function () {
			t.classList.remove( 'is-on' );
		}, 1800 );
	}

	/* ---------- list filtering ---------- */
	var state = { cat: 'all', q: '' };

	function applyFilter() {
		var query = state.q.trim().toLowerCase();
		var shown = 0;
		qsa( '[data-group]' ).forEach( function ( group ) {
			var visible = 0;
			qsa( '.mcj-row', group ).forEach( function ( row ) {
				var ok = ( 'all' === state.cat || row.getAttribute( 'data-cat' ) === state.cat ) &&
					( ! query || ( row.getAttribute( 'data-search' ) || '' ).indexOf( query ) !== -1 );
				row.hidden = ! ok;
				visible += ok ? 1 : 0;
			} );
			group.hidden = 0 === visible;
			shown += visible;
		} );
		var empty = qs( '[data-slot="empty"]' );
		if ( empty ) {
			empty.hidden = shown > 0;
		}
	}

	qsa( '.mcj-chip' ).forEach( function ( chip ) {
		chip.addEventListener( 'click', function () {
			state.cat = chip.getAttribute( 'data-cat' ) || 'all';
			qsa( '.mcj-chip' ).forEach( function ( other ) {
				other.setAttribute( 'aria-pressed', other === chip ? 'true' : 'false' );
			} );
			applyFilter();
		} );
	} );

	var search = qs( '[data-input="q"]' );
	if ( search ) {
		search.addEventListener( 'input', function () {
			state.q = search.value;
			applyFilter();
		} );
	}

	/* ---------- free application ---------- */
	var openBox = qs( '#mcj-open' );

	function showOpenForm( focus ) {
		if ( ! openBox ) {
			return;
		}
		openBox.hidden = false;
		qsa( '[data-act="open-form"][aria-controls]' ).forEach( function ( btn ) {
			btn.setAttribute( 'aria-expanded', 'true' );
		} );
		scrollToEl( openBox );
		var first = qs( 'input', openBox );
		if ( focus && first ) {
			first.focus( { preventScroll: true } );
		}
	}

	if ( openBox && '#mcj-open' === window.location.hash ) {
		showOpenForm( false );
	}

	root.addEventListener( 'click', function ( event ) {
		var el = event.target.closest( '[data-act]' );
		if ( ! el || ! root.contains( el ) ) {
			return;
		}
		var act = el.getAttribute( 'data-act' );
		if ( 'open-form' === act && openBox ) {
			event.preventDefault();
			showOpenForm( true );
		} else if ( 'to-form' === act ) {
			event.preventDefault();
			var form = qs( '[data-slot="form"]' );
			scrollToEl( form );
			var input = form && qs( 'input', form );
			if ( input ) {
				input.focus( { preventScroll: true } );
			}
		} else if ( 'copy' === act ) {
			var url = window.location.href.split( '#' )[ 0 ];
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( url ).then( function () {
					toast( 'Ссылка скопирована' );
				}, function () {
					toast( url );
				} );
			} else {
				toast( url );
			}
		}
	} );

	/* ---------- application forms ---------- */
	function markInvalid( el ) {
		( 'checkbox' === el.type ? el.parentNode : el ).classList.add( 'is-bad' );
		el.setAttribute( 'aria-invalid', 'true' );
	}

	qsa( '.mcj-form form' ).forEach( function ( form ) {
		var about = qs( 'textarea', form );
		var counter = qs( '.mcj-cnt', form );
		var error = qs( '.mcj-error', form );
		qsa( 'fieldset[data-enable="js"]', form ).forEach( function ( fieldset ) {
			fieldset.disabled = false;
		} );
		if ( about && counter ) {
			about.addEventListener( 'input', function () {
				counter.textContent = about.value.length + ' / 800';
			} );
		}
		form.addEventListener( 'input', function ( event ) {
			var el = event.target;
			el.classList.remove( 'is-bad' );
			el.removeAttribute( 'aria-invalid' );
			if ( 'checkbox' === el.type ) {
				el.parentNode.classList.remove( 'is-bad' );
			}
		} );
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var tg = form.elements.telegram;
			if ( tg ) {
				tg.value = tg.value.trim().replace( /^https?:\/\/t\.me\//i, '' ).replace( /^@/, '' );
			}
			var bad = Array.prototype.filter.call( form.elements, function ( el ) {
				return el.willValidate && ! el.checkValidity();
			} );
			bad.forEach( markInvalid );
			if ( error ) {
				error.hidden = 0 === bad.length;
			}
			if ( bad.length ) {
				bad[ 0 ].focus();
				return;
			}
			/* Phase 1: there is no intake endpoint yet, so nothing is sent anywhere. */
			var note = qs( '.mcj-ok', form.parentNode );
			if ( note ) {
				note.hidden = false;
				note.focus();
			}
			form.hidden = true;
		} );
	} );
}() );
