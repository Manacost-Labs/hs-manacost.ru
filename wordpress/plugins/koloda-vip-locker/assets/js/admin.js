/**
 * VIP admin screens: confirmations, copy buttons, code details dialog, API secret field
 * and the banner picker. No dependencies; every page works without it except the dialog
 * and the copy/generate helpers.
 */
( function () {
	'use strict';

	var live = document.getElementById( 'svl-live' );

	function announce( text ) {
		if ( ! live ) {
			return;
		}
		live.textContent = '';
		window.setTimeout( function () {
			live.textContent = text;
		}, 50 );
	}

	// Destructive forms ask before submitting.
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		var message = form && form.getAttribute ? form.getAttribute( 'data-svl-confirm' ) : '';
		if ( message && ! window.confirm( message ) ) {
			event.preventDefault();
		}
	} );

	// Copy the value of a field (link, new links, generated secret).
	function copyField( field ) {
		var text = field.value;
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text );
		}
		return new Promise( function ( resolve, reject ) {
			field.focus();
			field.select();
			try {
				if ( document.execCommand( 'copy' ) ) {
					resolve();
					return;
				}
			} catch ( error ) {
				// Fall through to the manual hint.
			}
			reject( new Error( 'copy' ) );
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-svl-copy-target]' );
		if ( ! button ) {
			return;
		}
		var field = document.getElementById( button.getAttribute( 'data-svl-copy-target' ) );
		if ( ! field ) {
			return;
		}
		if ( '' === field.value ) {
			announce( button.getAttribute( 'data-svl-copy-empty' ) || 'Копировать нечего: поле пустое.' );
			return;
		}
		var label = button.textContent;
		copyField( field ).then( function () {
			button.textContent = 'Скопировано';
			announce( 'Скопировано в буфер обмена.' );
			window.setTimeout( function () {
				button.textContent = label;
			}, 2000 );
		}, function () {
			field.focus();
			field.select();
			announce( 'Не удалось скопировать автоматически. Текст выделен — нажмите Ctrl+C.' );
		} );
	} );

	// Details of a code: the server renders each code into a <template>; one dialog shows it.
	var dialog = document.getElementById( 'svl-code-dialog' );
	var opener = null;

	function closeDialog() {
		if ( dialog && dialog.open ) {
			dialog.close();
		}
	}

	if ( dialog && typeof dialog.showModal === 'function' ) {
		var body = dialog.querySelector( '[data-svl-dialog-body]' );
		var title = document.getElementById( 'svl-code-dialog-title' );

		document.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-svl-dialog]' );
			if ( ! button ) {
				return;
			}
			var template = document.getElementById( button.getAttribute( 'data-svl-dialog' ) );
			if ( ! template ) {
				return;
			}
			opener = button;
			title.textContent = button.getAttribute( 'data-svl-title' ) || '';
			body.replaceChildren( template.content.cloneNode( true ) );
			dialog.showModal();
			body.scrollTop = 0;
		} );

		dialog.addEventListener( 'click', function ( event ) {
			if ( event.target === dialog || event.target.closest( '[data-svl-dialog-close]' ) ) {
				closeDialog();
			}
		} );

		dialog.addEventListener( 'close', function () {
			body.replaceChildren();
			if ( opener ) {
				opener.focus();
				opener = null;
			}
		} );
	}

	// API secret: show/hide what was typed or generated here, and generate a new one locally.
	document.addEventListener( 'click', function ( event ) {
		var toggle = event.target.closest( '[data-svl-secret-toggle]' );
		if ( toggle ) {
			var field = document.getElementById( toggle.getAttribute( 'data-svl-secret-toggle' ) );
			if ( field ) {
				setSecretVisible( field, toggle, field.type === 'password' );
			}
			return;
		}
		var generate = event.target.closest( '[data-svl-secret-generate]' );
		if ( ! generate || ! window.crypto || ! window.crypto.getRandomValues ) {
			return;
		}
		var input = document.getElementById( generate.getAttribute( 'data-svl-secret-generate' ) );
		if ( ! input ) {
			return;
		}
		var bytes = new Uint8Array( 32 );
		window.crypto.getRandomValues( bytes );
		input.value = Array.prototype.map.call( bytes, function ( byte ) {
			return ( '0' + byte.toString( 16 ) ).slice( -2 );
		} ).join( '' );
		var pair = document.querySelector( '[data-svl-secret-toggle="' + input.id + '"]' );
		setSecretVisible( input, pair, true );
		input.focus();
		input.select();
		announce( 'Новый секрет создан. Скопируйте его в настройки бота и сохраните эту форму.' );
	} );

	function setSecretVisible( field, toggle, visible ) {
		field.type = visible ? 'text' : 'password';
		if ( toggle ) {
			toggle.setAttribute( 'aria-pressed', visible ? 'true' : 'false' );
			toggle.textContent = visible ? 'Скрыть' : 'Показать';
		}
	}

	// Banner field: pick from the media library, clear, live preview.
	function setPreview( id, url ) {
		var box = document.querySelector( '[data-svl-media-preview="' + id + '"]' );
		if ( ! box ) {
			return;
		}
		box.replaceChildren();
		if ( url ) {
			var image = document.createElement( 'img' );
			image.src = url;
			image.alt = '';
			box.appendChild( image );
		}
	}

	var frames = {};
	document.addEventListener( 'click', function ( event ) {
		var pick = event.target.closest( '[data-svl-media-pick]' );
		var clear = event.target.closest( '[data-svl-media-clear]' );
		if ( clear ) {
			var target = document.getElementById( clear.getAttribute( 'data-svl-media-clear' ) );
			if ( target ) {
				target.value = '';
				setPreview( target.id, '' );
				target.focus();
			}
			return;
		}
		if ( ! pick || ! window.wp || ! window.wp.media ) {
			return;
		}
		var id = pick.getAttribute( 'data-svl-media-pick' );
		var input = document.getElementById( id );
		if ( ! input ) {
			return;
		}
		if ( ! frames[ id ] ) {
			frames[ id ] = window.wp.media( {
				title: 'Выбрать баннер',
				button: { text: 'Использовать' },
				library: { type: 'image' },
				multiple: false,
			} );
			frames[ id ].on( 'select', function () {
				var attachment = frames[ id ].state().get( 'selection' ).first().toJSON();
				var url = attachment.sizes && attachment.sizes.large ? attachment.sizes.large.url : attachment.url;
				input.value = url;
				setPreview( id, url );
			} );
		}
		frames[ id ].open();
	} );

	document.addEventListener( 'change', function ( event ) {
		var input = event.target;
		if ( input && input.hasAttribute && input.hasAttribute( 'data-svl-media-input' ) ) {
			setPreview( input.id, input.value.trim() );
		}
	} );
}() );
