( function () {
	'use strict';
	const api = 'https://hearthpulse.net/api/auth/';
	const pendingKey = 'mc-reader-email';
	const messages = {
		invalid: 'Неверный или устаревший код. Введите почту и код ещё раз.',
		limited: 'Слишком много попыток. Попробуйте позже.',
		blocked: 'Доступ к аккаунту ограничен.',
		unavailable: 'Не удалось подтвердить вход. Попробуйте ещё раз.',
	};

	// Preserve UTF-8 slugs. Reject escaped ASCII delimiters.
	function article( path ) {
		if ( typeof path !== 'string' || path.length > 2048 ) return null;
		const slug = path.replace( /#reader-comments$/, '' );
		if ( /^\/(?:wp-|reader-|account(?:\/|$))/i.test( slug ) || /%(?![89a-f][0-9a-f])/i.test( slug ) ) return null;
		try {
			const decoded = decodeURIComponent( slug );
			if ( /[\s\u0080-\u009f]/.test( decoded ) ) return null;
			return /^\/[a-z0-9_-]+(?:\/[a-z0-9_-]+)*\/?$/i.test( decoded.replace( /[^\x00-\x7f]/g, '_' ) ) ? path : null;
		} catch { return null; }
	}

	// Only tab state may resume a confirmed login.
	function takeEntry() {
		const hash = location.hash;
		if ( ! /^#(?:login|reader-email)=/.test( hash ) ) return {};
		history.replaceState( history.state, '', location.pathname + location.search );
		if ( hash.startsWith( '#login=' ) ) {
			return { mode: 'login', path: article( new URLSearchParams( hash.slice( 1 ) ).get( 'login' ) ) };
		}
		const match = /^#reader-email=(ok|invalid|limited|blocked|unavailable)\.([a-f0-9]{64})$/.exec( hash );
		try {
			const pending = JSON.parse( sessionStorage.getItem( pendingKey ) );
			if ( match && pending?.id === match[ 2 ] && pending.expires > Date.now() ) {
				sessionStorage.removeItem( pendingKey );
				return { mode: match[ 1 ] === 'ok' ? 'resume' : 'verify', path: article( pending.path ), error: messages[ match[ 1 ] ] };
			}
		} catch { /* No matching tab, no automatic navigation. */ }
		return {};
	}

	async function requestCode( mode, fields, signal ) {
		const response = await fetch( api + mode, {
			method: 'POST', credentials: 'omit', cache: 'no-store', redirect: 'error',
			headers: { 'Content-Type': 'application/json' }, body: JSON.stringify( fields ), signal,
		} );
		if ( response.status === 401 ) return 'Проверьте почту и пароль.';
		if ( response.status === 409 ) return 'Аккаунт с такой почтой уже есть. Нажмите «Войти».';
		if ( response.status === 429 ) return messages.limited;
		if ( response.status === 400 ) return 'Проверьте заполненные поля и адрес почты.';
		if ( ! response.ok ) return 'Сервис временно недоступен. Попробуйте позже.';
		const result = await response.json();
		if ( result?.success !== true || result.authenticated || typeof result.email !== 'string'
			|| result.email.toLowerCase() !== fields.email.toLowerCase() ) throw new Error( 'invalid_response' );
		return '';
	}

	function create( panel, actions ) {
		const entry = takeEntry();
		const path = entry.path || '/account/';
		const start = '/reader-auth/start?returnTo=' + encodeURIComponent( path );
		const title = panel.querySelector( 'h2' );
		const intro = panel.querySelector( 'p' );
		const methods = panel.querySelector( '.mc-reader__methods' );
		const divider = panel.querySelector( '.mc-reader__or' );
		const register = panel.querySelector( '[data-reader-register]' );
		const template = panel.querySelector( 'template' );
		const tagline = intro.textContent;
		let form, request;
		for ( const link of methods.querySelectorAll( 'a' ) ) {
			const url = new URL( link.href );
			url.searchParams.set( 'returnTo', path );
			link.href = url.pathname + url.search;
		}

		function clear() {
			request?.abort();
			request = null;
			if ( form ) {
				form.reset();
				form.remove();
				form = null;
			}
		}

		function show( mode = entry.mode, address = '', problem = entry.error ) {
			entry.mode = entry.error = undefined;
			clear();
			if ( mode === 'resume' ) {
				location.replace( start );
				return;
			}
			const registering = mode === 'register';
			const verifying = mode === 'verify';
			title.textContent = verifying ? 'Проверка почты' : mode === 'login' ? 'Вход' : 'Регистрация';
			intro.textContent = verifying ? 'Введите шестизначный код из письма' : registering ? 'Создайте аккаунт по почте' : tagline;
			methods.hidden = divider.hidden = registering || verifying;
			divider.textContent = mode ? 'или по почте' : 'или';
			register.hidden = Boolean( mode );
			actions.replaceChildren();
			if ( ! verifying ) {
				const login = document.createElement( 'button' );
				login.type = 'button';
				login.className = 'mc-reader__login';
				login.textContent = mode === 'login' ? 'Зарегистрироваться' : 'Войти';
				login.addEventListener( 'click', () => show( mode === 'login' ? 'register' : 'login' ) );
				actions.append( mode === 'login' ? 'Нет аккаунта?' : 'Уже есть аккаунт?', login );
			}
			if ( ! mode ) return;
			form = template.content.firstElementChild.cloneNode( true );
			const field = selector => form.querySelector( selector );
			const email = field( '[type=email]' ), password = field( '[type=password]' );
			const name = field( '[data-name]' ), country = field( '[data-country]' );
			const code = field( '[name=code]' ), submit = field( '[type=submit]' );
			const alert = field( '[role=alert]' );
			const warn = text => { alert.textContent = text; alert.hidden = ! text; };
			field( '[data-register-fields]' ).hidden = name.disabled = country.disabled = ! registering;
			field( '.mc-reader__password' ).hidden = password.disabled = verifying;
			const reveal = field( '[data-reveal]' );
			function mask( hidden ) {
				password.type = hidden ? 'password' : 'text';
				reveal.setAttribute( 'aria-label', hidden ? 'Показать пароль' : 'Скрыть пароль' );
			}
			reveal.addEventListener( 'click', () => mask( password.type !== 'password' ) );
			password.minLength = registering ? 8 : 1;
			password.autocomplete = registering ? 'new-password' : 'current-password';
			if ( registering ) password.placeholder = 'Не менее 8 символов';
			code.parentElement.hidden = code.disabled = ! verifying;
			email.value = address;
			email.readOnly = verifying && Boolean( address );
			field( 'small' ).hidden = verifying;
			if ( verifying ) submit.textContent = 'Подтвердить';
			field( '[data-methods]' ).hidden = mode === 'login';
			field( '[data-methods]' ).addEventListener( 'click', () => {
				show( null );
				register.focus();
			} );
			const existing = field( '[data-code-entry]' );
			existing.addEventListener( 'click', () => show( 'verify' ) );
			function confirmCode( event ) {
				// Only email, code and intent are named. HearthPulse sets the HttpOnly cookie.
				try {
					const id = Array.from( crypto.getRandomValues( new Uint8Array( 32 ) ), n => n.toString( 16 ).padStart( 2, '0' ) ).join( '' );
					sessionStorage.setItem( pendingKey, JSON.stringify( { id, path, expires: Date.now() + 300000 } ) );
					field( '[name=intent]' ).value = id;
					submit.disabled = true;
					submit.textContent = 'Проверяем…';
				} catch {
					event.preventDefault();
					warn( 'Разрешите хранение данных сайта в этой вкладке для завершения входа.' );
				}
			}

			async function sendCode( event ) {
				event.preventDefault();
				if ( registering && ( ! name.value.trim() || ! country.value.trim() ) ) {
					warn( 'Укажите имя и страну.' );
					return;
				}
				mask( true );
				reveal.disabled = true;
				const fields = { email: email.value.trim(), password: password.value };
				if ( registering ) Object.assign( fields, { name: name.value.trim(), country: country.value.trim(), newsletterOptIn: false } );
				const controller = new AbortController();
				request = controller;
				const timer = setTimeout( () => controller.abort(), 15000 );
				warn( '' );
				submit.disabled = true;
				submit.textContent = 'Отправляем…';
				let error;
				try {
					error = await requestCode( mode, fields, controller.signal );
				} catch {
					error = 'Не удалось получить ответ. Проверьте почту перед повторной попыткой.';
				} finally {
					clearTimeout( timer );
				}
				if ( request !== controller ) return;
				request = null;
				password.value = '';
				if ( ! error ) return show( 'verify', fields.email );
				warn( error );
				reveal.disabled = false;
				submit.disabled = false;
				submit.textContent = 'Получить код';
				password.focus();
				existing.hidden = false;
			}

			form.addEventListener( 'submit', event => {
				if ( submit.disabled ) return event.preventDefault();
				if ( verifying ) confirmCode( event );
				else void sendCode( event );
			} );
			panel.append( form );
			if ( problem ) warn( problem );
			( registering ? name : email.readOnly ? code : email ).focus();
		}
		register.addEventListener( 'click', () => show( 'register' ) );
		return { show, clear, active: () => Boolean( form ), discard: () => { entry.mode = entry.error = undefined; } };
	}

	window.hsManacostReaderEmail = { create };
}() );
