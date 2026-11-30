/**
 * Vacancies pages: filters the server-rendered list, counts views and sends applications.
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

	/* ---------- views: the same counter service as articles ---------- */
	function countView() {
		var id = root.getAttribute( 'data-views' );
		if ( ! id || ! window.fetch || ! window.URLSearchParams ) {
			return;
		}
		var body = new URLSearchParams();
		body.set( 'post_id', id );
		window.fetch( '/views/hit?json=1', {
			method: 'POST',
			credentials: 'same-origin',
			keepalive: true,
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).catch( function () {} );
	}

	/* A prerendered page is counted only when the visitor actually opens it. */
	if ( document.prerendering ) {
		document.addEventListener( 'prerenderingchange', countView, { once: true } );
	} else {
		countView();
	}

	/* ---------- application forms ---------- */
	var loadedAt = Date.now();
	var FIELD_NAMES = [ 'name', 'telegram', 'email', 'portfolio', 'about', 'agree' ];

	function markInvalid( el ) {
		( 'checkbox' === el.type ? el.parentNode : el ).classList.add( 'is-bad' );
		el.setAttribute( 'aria-invalid', 'true' );
	}

	function track( vacancy ) {
		if ( 'function' === typeof window.plausible ) {
			window.plausible( 'Job Apply', { props: { vacancy: 'open' === vacancy ? 'open' : 'vacancy' } } );
		}
	}

	qsa( '.mcj-form form' ).forEach( function ( form ) {
		var about = qs( 'textarea', form );
		var counter = qs( '.mcj-cnt', form );
		var error = qs( '.mcj-error', form );
		var fieldset = qs( 'fieldset[data-enable="js"]', form );
		var button = qs( 'button[type="submit"]', form );
		var label = button && qs( 'span', button );
		var sending = false;

		if ( fieldset ) {
			fieldset.disabled = false;
		}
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

		function showError( text, fields ) {
			( fields || [] ).forEach( function ( name ) {
				if ( -1 !== FIELD_NAMES.indexOf( name ) && form.elements[ name ] ) {
					markInvalid( form.elements[ name ] );
				}
			} );
			if ( error ) {
				error.textContent = text || error.getAttribute( 'data-default' );
				error.hidden = false;
			}
			var first = qs( '[aria-invalid="true"]', form );
			if ( first ) {
				first.focus();
			}
		}

		function busy( on ) {
			sending = on;
			form.setAttribute( 'aria-busy', on ? 'true' : 'false' );
			if ( button ) {
				button.disabled = on;
			}
			if ( label ) {
				label.textContent = on ? 'Отправляем…' : 'Отправить отклик';
			}
		}

		function done() {
			var note = qs( '.mcj-ok', form.parentNode );
			form.hidden = true;
			if ( note ) {
				note.hidden = false;
				note.focus();
			}
			track( form.getAttribute( 'data-vacancy' ) );
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			if ( sending ) {
				return;
			}
			var tg = form.elements.telegram;
			if ( tg ) {
				tg.value = tg.value.trim().replace( /^(https?:\/\/)?(www\.)?(t|telegram)\.me\//i, '' ).replace( /^@/, '' ).replace( /\/$/, '' );
			}
			var bad = Array.prototype.filter.call( form.elements, function ( el ) {
				return el.willValidate && ! el.checkValidity();
			} );
			bad.forEach( markInvalid );
			if ( bad.length ) {
				showError( '', [] );
				return;
			}
			if ( error ) {
				error.hidden = true;
			}
			var payload = {
				vacancy: form.getAttribute( 'data-vacancy' ),
				name: form.elements.name.value,
				telegram: form.elements.telegram.value,
				email: form.elements.email.value,
				portfolio: form.elements.portfolio.value,
				about: form.elements.about.value,
				agree: form.elements.agree.checked,
				website: form.elements.website ? form.elements.website.value : '',
				elapsed: Date.now() - loadedAt
			};
			var offline = 'Не удалось отправить: проверьте интернет и попробуйте ещё раз. Введённые данные сохранились.';
			var server = 'Сервер не принял отклик. Попробуйте ещё раз через минуту — введённые данные сохранились.';
			function send( nonce ) {
				var headers = { 'Content-Type': 'application/json' };
				if ( nonce ) {
					headers[ 'X-WP-Nonce' ] = nonce;
				}
				return window.fetch( form.getAttribute( 'data-endpoint' ), {
					method: 'POST',
					credentials: 'same-origin',
					headers: headers,
					body: JSON.stringify( payload )
				} ).then( function ( response ) {
					return response.json().catch( function () {
						return null;
					} ).then( function ( data ) {
						/* An expired nonce in a long-open tab: the endpoint is public, so retry once without it. */
						if ( nonce && data && 'rest_cookie_invalid_nonce' === data.code ) {
							return send( '' );
						}
						busy( false );
						if ( response.ok && data && data.ok ) {
							done();
						} else if ( data && data.message && 0 === String( data.code || '' ).indexOf( 'hs_jobs_' ) ) {
							showError( data.message, data.data && data.data.fields );
						} else {
							/* A proxy, firewall or WordPress error page: the fields are fine. */
							showError( server, [] );
						}
					} );
				} );
			}
			busy( true );
			send( form.getAttribute( 'data-nonce' ) ).catch( function () {
				busy( false );
				showError( offline, [] );
			} );
		} );
	} );
}() );
