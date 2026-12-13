( function () {
	'use strict';
	const pendingKey = 'mc-reader-email';
	const messages = {
		invalid: 'Код неверный или устарел.',
		limited: 'Слишком много попыток. Попробуйте позже.',
		blocked: 'Доступ к аккаунту ограничен.',
		unavailable: 'Вход не удался. Повторите попытку.',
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
				if ( match[ 1 ] !== 'ok' ) return { mode: 'verify', path: article( pending.path ), error: messages[ match[ 1 ] ] };
			}
		} catch { /* Ignore unmatched returns. */ }
		return {};
	}

	async function requestCode( mode, fields, signal ) {
		const response = await fetch( 'https://hearthpulse.net/api/auth/' + mode, {
			method: 'POST', credentials: 'omit', cache: 'no-store', redirect: 'error',
			headers: { 'Content-Type': 'application/json' }, body: JSON.stringify( fields ), signal,
		} );
		if ( response.status === 401 ) return 'Проверьте почту и пароль.';
		if ( response.status === 409 ) return 'Почта уже занята. Нажмите «Войти».';
		if ( response.status === 429 ) return messages.limited;
		if ( response.status === 400 ) return 'Проверьте данные формы.';
		if ( ! response.ok ) return messages.unavailable;
		const result = await response.json();
		if ( result?.success !== true || result.authenticated || typeof result.email !== 'string'
			|| result.email.toLowerCase() !== fields.email.toLowerCase() ) throw new Error();
		return '';
	}

	function create( panel, actions ) {
		const entry = takeEntry();
		const path = entry.path || '/account/';
		const find = selector => panel.querySelector( selector );
		const intro = find( 'p' );
		const methods = find( '.mc-reader__methods' );
		const divider = find( '.mc-reader__or' );
		const register = find( '[data-reader-register]' );
		const tagline = intro.textContent;
		const failure = find( '[data-social-error]' );
		let form, request;

		async function authorize( postForm, fields, failed ) {
			const controller = new AbortController();
			request = controller;
			const timer = setTimeout( () => controller.abort(), 10000 );
			try {
				const response = await fetch( '/reader-auth/email?returnTo=' + encodeURIComponent( path ), {
					method: 'POST', headers: { 'X-Reader-Email': '1' }, redirect: 'error', signal: controller.signal,
				} );
				const attempt = await response.json();
				if ( request !== controller ) return;
				if ( ! response.ok || ! /^[a-f0-9]{64}$/.test( attempt.intent ) ) throw new Error();
				fields.consent = 'reader-30d';
				for ( const key of [ 'state', 'nonce', 'codeChallenge' ] ) {
					if ( ! /^[A-Za-z0-9_-]{43}$/.test( attempt[ key ] ) ) throw new Error();
					fields[ key ] = attempt[ key ];
				}
				if ( postForm !== methods ) {
					fields.intent = attempt.intent;
					sessionStorage.setItem( pendingKey, JSON.stringify( { id: fields.intent, path, expires: Date.now() + 300000 } ) );
				}
				postForm.addEventListener( 'formdata', e => {
					for ( const [ key, value ] of Object.entries( fields ) ) e.formData.set( key, value );
				}, { once: true } );
				postForm.submit();
			} catch {
				if ( request !== controller ) return;
				request = null;
				failed();
			} finally {
				clearTimeout( timer );
			}
		}

		for ( const button of methods.elements ) button.onclick = () => {
			if ( request ) return;
			methods.inert = true;
			failure.hidden = true;
			void authorize( methods, { method: button.dataset.provider }, () => {
				methods.inert = false;
				failure.hidden = false;
				button.focus();
			} );
		};

		function clear() {
			request?.abort();
			request = null;
			methods.inert = false;
			failure.hidden = true;
			if ( form ) {
				form.reset();
				form.remove();
				form = null;
			}
		}

		function show( mode = entry.mode, address = '', problem = entry.error ) {
			entry.mode = entry.error = undefined;
			clear();
			const registering = mode === 'register', signingIn = mode === 'login';
			const verifying = mode === 'verify';
			find( 'h2' ).textContent = verifying ? 'Проверка почты' : signingIn ? 'Вход' : 'Регистрация';
			intro.textContent = verifying ? 'Введите шестизначный код из письма' : registering ? 'Создайте аккаунт по почте' : tagline;
			methods.hidden = divider.hidden = registering || verifying;
			divider.textContent = mode ? 'или по почте' : 'или';
			register.hidden = Boolean( mode );
			actions.replaceChildren();
			if ( ! verifying ) {
				const login = document.createElement( 'button' );
				login.type = 'button';
				login.className = 'mc-reader__login';
				login.textContent = signingIn ? 'Зарегистрироваться' : 'Войти';
				login.onclick = () => show( signingIn ? 'register' : 'login' );
				actions.append( signingIn ? 'Нет аккаунта?' : 'Уже есть аккаунт?', login );
			}
			if ( ! mode ) return;
			form = find( 'template' ).content.firstElementChild.cloneNode( true );
			const field = selector => form.querySelector( selector );
			const email = field( '[type=email]' ), password = field( '[type=password]' );
			const name = field( '[data-name]' ), country = field( '[data-country]' );
			const code = field( '[name=code]' ), submit = field( '[type=submit]' );
			const alert = field( '[role=alert]' );
			const warn = text => { alert.textContent = text; alert.hidden = ! text; };
			if ( ! registering ) field( '[data-register-fields]' ).remove();
			const reveal = field( '[data-reveal]' );
			function mask( hidden ) {
				password.type = hidden ? 'password' : 'text';
				reveal.setAttribute( 'aria-label', hidden ? 'Показать пароль' : 'Скрыть пароль' );
			}
			reveal.onclick = () => mask( password.type !== 'password' );
			password.minLength = registering ? 8 : 1;
			password.autocomplete = registering ? 'new-password' : 'current-password';
			if ( registering ) password.placeholder = 'Не менее 8 символов';
			code.parentElement.hidden = code.disabled = ! verifying;
			field( '[data-terms]' ).hidden = verifying;
			if ( verifying ) {
				field( '.mc-reader__password' ).remove();
				if ( address ) {
					email.parentElement.remove();
					intro.textContent = 'Введите код из письма на ' + address;
				}
				field( '[data-consent]' ).hidden = false;
				submit.textContent = 'Подтвердить и войти';
			}
			const back = field( '[data-methods]' );
			back.hidden = signingIn;
			back.onclick = () => { show( null ); register.focus(); };
			const existing = field( '[data-code-entry]' );
			existing.onclick = () => show( 'verify' );
			function confirmCode() {
				const label = submit.textContent;
				submit.disabled = true;
				submit.textContent = 'Проверяем…';
				warn( '' );
				void authorize( form, { email: address || email.value.trim(), code: code.value }, () => {
					submit.disabled = false;
					submit.textContent = label;
					warn( messages.unavailable );
				} );
			}

			async function sendCode() {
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
					error = 'Нет ответа. Проверьте почту перед новой попыткой.';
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
				event.preventDefault();
				if ( ! request && ! submit.disabled ) void ( verifying ? confirmCode() : sendCode() );
			} );
			panel.append( form );
			if ( problem ) warn( problem );
			( registering ? name : address ? code : email ).focus();
		}
		register.onclick = () => show( 'register' );
		return { show, clear, active: () => Boolean( form || request ), discard: () => { entry.mode = entry.error = undefined; } };
	}

	window.hsManacostReaderEmail = { create };
}() );
