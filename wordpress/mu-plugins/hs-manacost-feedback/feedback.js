/**
 * Feedback page (hs-manacost-feedback): bug / idea switch, attachments (picker, drag and drop, paste), checks and sending.
 * Without this script the page still reads fully; the form stays locked. The server repeats every check.
 */
( function () {
	'use strict';

	var root = document.getElementById( 'mc-feedback' );
	var form = root && root.querySelector( 'form[data-endpoint]' );
	if ( ! form || ! window.FormData || ! window.XMLHttpRequest ) {
		return;
	}

	var MB = 1048576;
	var TYPES = {
		'image/png': 'image',
		'image/jpeg': 'image',
		'image/webp': 'image',
		'image/gif': 'image',
		'video/mp4': 'video',
		'video/quicktime': 'video',
		'video/webm': 'video',
	};
	var TG_RE = /^[A-Za-z0-9_]{5,32}$/;
	var limits = {};
	try {
		limits = JSON.parse( form.getAttribute( 'data-limits' ) || '{}' );
	} catch ( e ) {
		limits = {};
	}
	var maxFiles = limits.files || 5;
	var loadedAt = Date.now();
	var attached = [];
	var ok = root.querySelector( '.mcf-ok' );
	var error = form.querySelector( '.mcf-error' );
	var list = form.querySelector( '[data-slot="files"]' );
	var drop = form.querySelector( '[data-slot="drop"]' );
	var picker = drop.querySelector( 'input[type="file"]' );
	var counter = form.querySelector( '.mcf-cnt' );
	var progress = form.querySelector( '.mcf-progress' );
	var button = form.querySelector( 'button[type="submit"]' );
	var busy = false;

	form.querySelector( 'fieldset[data-enable="js"]' ).disabled = false;

	/* ---------- kind ---------- */

	function setKind( kind ) {
		kind = 'idea' === kind ? 'idea' : 'bug';
		root.setAttribute( 'data-kind', kind );
		root.querySelectorAll( '[data-for]' ).forEach( function ( el ) {
			el.hidden = el.getAttribute( 'data-for' ) !== kind;
		} );
		form.querySelectorAll( '[data-placeholder-' + kind + ']' ).forEach( function ( el ) {
			el.placeholder = el.getAttribute( 'data-placeholder-' + kind );
		} );
		var radio = form.querySelector( 'input[name="kind"][value="' + kind + '"]' );
		if ( radio && ! radio.checked ) {
			radio.checked = true;
		}
	}

	function webLink( value ) {
		try {
			var url = new URL( value );
			return /^https?:$/.test( url.protocol ) && url.host ? url.href : '';
		} catch ( e ) {
			return '';
		}
	}

	function startState() {
		var params = new URLSearchParams( window.location.search );
		setKind( params.get( 'type' ) || 'bug' );
		var from = webLink( params.get( 'from' ) || '' );
		if ( ! from && document.referrer ) {
			var ref = webLink( document.referrer );
			if ( ref && new URL( ref ).host === window.location.host && new URL( ref ).pathname !== window.location.pathname ) {
				from = ref;
			}
		}
		if ( from && ! form.elements.page_url.value ) {
			form.elements.page_url.value = from.slice( 0, 300 );
		}
	}

	form.addEventListener( 'change', function ( event ) {
		if ( 'kind' === event.target.name ) {
			setKind( event.target.value );
		}
	} );

	/* ---------- attachments ---------- */

	function kindOf( file ) {
		if ( TYPES[ file.type ] ) {
			return TYPES[ file.type ];
		}
		return /\.(txt|log)$/i.test( file.name || '' ) ? 'text' : '';
	}

	function size( bytes ) {
		return bytes >= MB ? ( bytes / MB ).toFixed( 1 ).replace( '.', ',' ) + ' МБ' : Math.max( 1, Math.round( bytes / 1024 ) ) + ' КБ';
	}

	function stamp() {
		var d = new Date();
		return [ d.getHours(), d.getMinutes(), d.getSeconds() ].map( function ( n ) {
			return ( n < 10 ? '0' : '' ) + n;
		} ).join( '-' );
	}

	function total() {
		return attached.reduce( function ( sum, item ) {
			return sum + item.file.size;
		}, 0 );
	}

	function add( files, pasted ) {
		var problems = [];
		Array.prototype.forEach.call( files, function ( file ) {
			var kind = kindOf( file );
			var name = pasted && 'image' === kind ? 'Скриншот ' + stamp() + '.' + ( file.type.split( '/' )[ 1 ] || 'png' ) : file.name;
			if ( attached.length >= maxFiles ) {
				problems.push( 'Можно прикрепить не больше ' + maxFiles + ' файлов.' );
			} else if ( ! kind ) {
				problems.push( '«' + name + '» не подходит: можно картинки, видео MP4, MOV, WebM и текст TXT, LOG.' );
			} else if ( file.size > ( limits[ kind ] || 0 ) ) {
				problems.push( '«' + name + '» больше ' + Math.round( limits[ kind ] / MB ) + ' МБ.' );
			} else if ( total() + file.size > ( limits.total || 0 ) ) {
				problems.push( 'Все файлы вместе должны быть не больше ' + Math.round( limits.total / MB ) + ' МБ.' );
			} else if ( ! file.size ) {
				problems.push( '«' + name + '» пустой.' );
			} else {
				attached.push( {
					file: file,
					name: name,
					kind: kind,
					url: 'image' === kind && window.URL ? URL.createObjectURL( file ) : '',
				} );
			}
		} );
		renderFiles();
		if ( problems.length ) {
			showError( problems.filter( function ( text, i ) {
				return problems.indexOf( text ) === i;
			} ).join( ' ' ) );
		} else if ( ! error.hidden && 'files' === error.getAttribute( 'data-field' ) ) {
			error.hidden = true;
		}
	}

	function remove( index ) {
		var item = attached.splice( index, 1 )[ 0 ];
		if ( item && item.url ) {
			URL.revokeObjectURL( item.url );
		}
		renderFiles();
		picker.focus();
	}

	function renderFiles() {
		list.textContent = '';
		attached.forEach( function ( item, index ) {
			var li = document.createElement( 'li' );
			var thumb = document.createElement( item.url ? 'img' : 'span' );
			thumb.className = 'mcf-thumb is-' + item.kind;
			if ( item.url ) {
				thumb.src = item.url;
				thumb.alt = '';
			} else {
				thumb.textContent = 'video' === item.kind ? 'VID' : 'TXT';
			}
			var text = document.createElement( 'span' );
			text.className = 'mcf-file-t';
			var name = document.createElement( 'b' );
			name.textContent = item.name;
			var meta = document.createElement( 'small' );
			meta.textContent = size( item.file.size );
			text.appendChild( name );
			text.appendChild( meta );
			var del = document.createElement( 'button' );
			del.type = 'button';
			del.className = 'mcf-del';
			del.setAttribute( 'aria-label', 'Убрать файл ' + item.name );
			del.textContent = '×';
			del.addEventListener( 'click', function () {
				remove( index );
			} );
			li.appendChild( thumb );
			li.appendChild( text );
			li.appendChild( del );
			list.appendChild( li );
		} );
		drop.classList.toggle( 'is-full', attached.length >= maxFiles );
	}

	picker.addEventListener( 'change', function () {
		add( picker.files, false );
		picker.value = '';
	} );

	[ 'dragenter', 'dragover' ].forEach( function ( type ) {
		drop.addEventListener( type, function ( event ) {
			event.preventDefault();
			drop.classList.add( 'is-over' );
		} );
	} );
	[ 'dragleave', 'drop' ].forEach( function ( type ) {
		drop.addEventListener( type, function () {
			drop.classList.remove( 'is-over' );
		} );
	} );
	drop.addEventListener( 'drop', function ( event ) {
		event.preventDefault();
		if ( event.dataTransfer && event.dataTransfer.files.length ) {
			add( event.dataTransfer.files, false );
		}
	} );

	// A screenshot pasted anywhere on the page is attached; pasted text still goes into the field.
	document.addEventListener( 'paste', function ( event ) {
		var data = event.clipboardData;
		if ( form.hidden || busy || ! data || ! data.files || ! data.files.length ) {
			return;
		}
		if ( ! data.getData( 'text/plain' ) ) {
			event.preventDefault();
		}
		add( data.files, true );
	} );

	/* ---------- checks ---------- */

	function telegram( value ) {
		return value.trim().replace( /^(https?:\/\/)?(www\.)?(t|telegram)\.me\//i, '' ).replace( /\/+$/, '' ).replace( /^@/, '' );
	}

	function showError( text, field ) {
		error.textContent = text;
		error.setAttribute( 'data-field', field || 'files' );
		error.hidden = false;
	}

	function mark( name, bad ) {
		var el = form.elements[ name ];
		if ( el && el.setAttribute ) {
			if ( bad ) {
				el.setAttribute( 'aria-invalid', 'true' );
			} else {
				el.removeAttribute( 'aria-invalid' );
			}
		}
	}

	function check() {
		var bad = [];
		if ( form.elements.title.value.trim().length < 5 ) {
			bad.push( 'title' );
		}
		if ( form.elements.body.value.trim().length < 10 ) {
			bad.push( 'body' );
		}
		var url = form.elements.page_url.value.trim();
		if ( url && ! webLink( url ) ) {
			bad.push( 'page_url' );
		}
		var tg = telegram( form.elements.telegram.value );
		if ( tg && ! TG_RE.test( tg ) ) {
			bad.push( 'telegram' );
		}
		if ( ! form.elements.agree.checked ) {
			bad.push( 'agree' );
		}
		[ 'title', 'body', 'page_url', 'telegram', 'agree' ].forEach( function ( name ) {
			mark( name, -1 !== bad.indexOf( name ) );
		} );
		return bad;
	}

	function explain( bad ) {
		var parts = {
			title: 'заголовок от 5 символов',
			body: 'описание от 10 символов',
			page_url: 'ссылка должна начинаться с https://',
			telegram: 'Telegram — от 5 символов: латиница, цифры, _',
			agree: 'согласие на обработку данных',
		};
		return 'Проверьте поля, отмеченные красным: ' + bad.map( function ( name ) {
			return parts[ name ] || name;
		} ).join( '; ' ) + '.';
	}

	form.addEventListener( 'input', function ( event ) {
		// The counter appears only near the limit.
		if ( 'body' === event.target.name ) {
			counter.textContent = event.target.value.length + ' / 4000';
			counter.hidden = event.target.value.length < 3500;
		}
		if ( 'true' === event.target.getAttribute( 'aria-invalid' ) ) {
			event.target.removeAttribute( 'aria-invalid' );
		}
	} );

	/* ---------- sending ---------- */

	function setBusy( on ) {
		busy = on;
		form.setAttribute( 'aria-busy', on ? 'true' : 'false' );
		button.disabled = on;
		progress.hidden = ! on || ! attached.length;
		progress.firstElementChild.style.width = '0%';
	}

	function payload() {
		var kind = form.elements.kind.value;
		var data = new FormData();
		data.append( 'kind', kind );
		data.append( 'title', form.elements.title.value );
		data.append( 'body', form.elements.body.value );
		data.append( 'page_url', form.elements.page_url.value.trim() );
		data.append( 'telegram', telegram( form.elements.telegram.value ) );
		data.append( 'agree', form.elements.agree.checked ? '1' : '' );
		data.append( 'website', form.elements.website ? form.elements.website.value : '' );
		data.append( 'elapsed', String( Date.now() - loadedAt ) );
		if ( 'bug' === kind && form.elements.with_client.checked ) {
			data.append( 'with_client', '1' );
			data.append( 'screen', window.innerWidth + 'x' + window.innerHeight + '@' + Math.round( ( window.devicePixelRatio || 1 ) * 100 ) / 100 );
		}
		attached.forEach( function ( item ) {
			data.append( 'files[]', item.file, item.name );
		} );
		return data;
	}

	function done() {
		form.hidden = true;
		ok.hidden = false;
		ok.focus();
	}

	function fail( status, body ) {
		var message = body && body.message ? body.message : 'Не удалось отправить. Проверьте соединение и попробуйте ещё раз.';
		var fields = body && body.data && body.data.fields ? body.data.fields : [];
		if ( 413 === status ) {
			message = 'Файлы слишком большие для отправки. Уберите самый большой и попробуйте снова.';
		}
		fields.forEach( function ( name ) {
			mark( name, true );
		} );
		showError( message, fields[ 0 ] || 'server' );
		( form.querySelector( '[aria-invalid="true"]' ) || error ).focus();
	}

	function send( nonce ) {
		var xhr = new XMLHttpRequest();
		xhr.open( 'POST', form.getAttribute( 'data-endpoint' ) );
		xhr.setRequestHeader( 'Accept', 'application/json' );
		if ( nonce ) {
			xhr.setRequestHeader( 'X-WP-Nonce', nonce );
		}
		xhr.upload.addEventListener( 'progress', function ( event ) {
			if ( event.lengthComputable ) {
				progress.firstElementChild.style.width = Math.round( ( event.loaded / event.total ) * 100 ) + '%';
			}
		} );
		xhr.addEventListener( 'load', function () {
			var body = null;
			try {
				body = JSON.parse( xhr.responseText );
			} catch ( e ) {
				body = null;
			}
			// A page cached for a signed-in editor may carry an expired nonce: send again as a guest.
			if ( nonce && 403 === xhr.status && body && 'rest_cookie_invalid_nonce' === body.code ) {
				send( '' );
				return;
			}
			setBusy( false );
			if ( xhr.status >= 200 && xhr.status < 300 ) {
				done();
			} else {
				fail( xhr.status, body );
			}
		} );
		xhr.addEventListener( 'error', function () {
			setBusy( false );
			fail( 0, null );
		} );
		xhr.send( payload() );
	}

	form.addEventListener( 'submit', function ( event ) {
		event.preventDefault();
		if ( busy ) {
			return;
		}
		var bad = check();
		if ( bad.length ) {
			showError( explain( bad ), bad[ 0 ] );
			form.elements[ bad[ 0 ] ].focus();
			return;
		}
		error.hidden = true;
		setBusy( true );
		send( form.getAttribute( 'data-nonce' ) || '' );
	} );

	ok.querySelector( '[data-act="again"]' ).addEventListener( 'click', function () {
		var kind = form.elements.kind.value;
		form.reset();
		attached.forEach( function ( item ) {
			if ( item.url ) {
				URL.revokeObjectURL( item.url );
			}
		} );
		attached = [];
		renderFiles();
		counter.hidden = true;
		setKind( kind );
		loadedAt = Date.now();
		ok.hidden = true;
		form.hidden = false;
		form.elements.title.focus();
	} );

	startState();
} )();
