( function () {
	'use strict';

	const avatarTypes = new Set( [ 'image/jpeg', 'image/png', 'image/webp' ] );
	const classNames = new Map( [
		[ 'death-knight', 'Рыцарь смерти' ],
		[ 'demon-hunter', 'Охотник на демонов' ],
		[ 'druid', 'Друид' ],
		[ 'hunter', 'Охотник' ],
		[ 'mage', 'Маг' ],
		[ 'paladin', 'Паладин' ],
		[ 'priest', 'Жрец' ],
		[ 'rogue', 'Разбойник' ],
		[ 'shaman', 'Шаман' ],
		[ 'warlock', 'Чернокнижник' ],
		[ 'warrior', 'Воин' ],
	] );
	const progress = { profile: 'Сохраняем профиль…', avatar: 'Сохраняем аватар…', look: 'Сохраняем оформление…' };
	const successes = { profile: 'Изменения сохранены.', avatar: 'Аватар обновлён.', look: 'Оформление сохранено.' };
	const failures = { profile: 'Проверьте имя, описание, выбранный класс и ссылки.', avatar: 'Не удалось обработать изображение. Выберите другой файл.', look: 'Не удалось сохранить оформление. Выберите другой вариант.' };
	const tooLarge = 'Файл больше 4 МБ. Выберите изображение меньшего размера.';
	const socialHints = { twitch: 'Вставьте ссылку на канал Twitch, например twitch.tv/your_channel.', youtube: 'Вставьте ссылку на канал YouTube, например youtube.com/@your_channel.' };
	const draftKey = 'hs-reader-profile-draft';
	const codepointLength = ( value ) => Array.from( value ).length;
	const look = window.hsManacostProfileLook;
	const hasOwn = ( value, key ) => Object.prototype.hasOwnProperty.call( value, key );
	const sameDraft = ( left, right ) => left.displayName === right.displayName && left.bio === right.bio && left.favoriteClass === right.favoriteClass
		&& left.twitchUrl === right.twitchUrl && left.youtubeUrl === right.youtubeUrl;

	function safeAvatarPath( value, endpoint ) {
		if ( value === null ) return null;
		if ( typeof value !== 'string' ) throw new Error( 'invalid_profile' );
		const url = new URL( value, window.location.origin );
		const allowed = new URL( endpoint, window.location.origin );
		if ( url.origin !== window.location.origin || url.pathname !== allowed.pathname || url.searchParams.size !== 1
			|| ! /^[A-Za-z0-9_-]+$/.test( url.searchParams.get( 'v' ) || '' ) ) throw new Error( 'invalid_profile' );
		return url.pathname + url.search;
	}

	function validProfile( value, avatarEndpoint ) {
		if ( ! value || typeof value !== 'object' || ! /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test( value.id )
			|| typeof value.displayName !== 'string' || codepointLength( value.displayName ) < 2 || codepointLength( value.displayName ) > 40
			|| typeof value.bio !== 'string' || codepointLength( value.bio ) > 280
			|| ( value.favoriteClass !== null && ! classNames.has( value.favoriteClass ) )
			|| ! Number.isSafeInteger( value.version ) || value.version < 1 ) throw new Error( 'invalid_profile' );
		const hasTwitchUrl = hasOwn( value, 'twitchUrl' );
		const hasYoutubeUrl = hasOwn( value, 'youtubeUrl' );
		if ( hasTwitchUrl !== hasYoutubeUrl ) throw new Error( 'invalid_profile' );
		const socialFieldsAvailable = hasTwitchUrl && hasYoutubeUrl;
		return {
			id: value.id,
			displayName: value.displayName,
			bio: value.bio,
			favoriteClass: value.favoriteClass,
			twitchUrl: look.socialUrl( value.twitchUrl, 'twitch' ),
			youtubeUrl: look.socialUrl( value.youtubeUrl, 'youtube' ),
			socialFieldsAvailable,
			version: value.version,
			avatarUrl: safeAvatarPath( value.avatarUrl, avatarEndpoint ),
			// Older services omit the field; an unknown value is simply not highlighted.
			// Without both fields the service cannot store a look yet, so the pickers stay hidden.
			lookAvailable: hasOwn( value, 'cover' ) && hasOwn( value, 'frame' ),
			// A service of the first release stores only these two.
			lookComplete: hasOwn( value, 'nick' ) && Array.isArray( value.cards ),
			look: look.read( value ),
			avatarPreset: typeof value.avatarPreset === 'string' && classNames.has( value.avatarPreset ) ? value.avatarPreset : null,
		};
	}

	function create( root, options ) {
		const defaultAvatar = /^\/wp-content\/mu-plugins\/hs-manacost-reader\/default-avatar\.webp\?ver=[a-f0-9]{12}$/i.test( root.dataset.defaultAvatarUrl || '' ) ? root.dataset.defaultAvatarUrl : null;
		const form = root.querySelector( '[data-reader-profile-editor]' );
		const overview = root.querySelector( '[data-reader-profile-overview]' );
		const hero = root.querySelector( '[data-profile-hero]' );
		const lookPanel = root.querySelector( '[data-reader-look]' );
		const pause = form.querySelector( '[data-reading-paused]' );
		const paused = () => /(?:^|; *)hs_reading_paused=1(?:;|$)/.test( document.cookie );
		const notice = form.querySelector( '[data-reading-status]' );
		const historyPanel = root.querySelector( '[data-reader-panel="history"]' );
		const interests = historyPanel?.querySelector( '[data-reading-interests]' );
		const interestStatus = historyPanel?.querySelector( '[data-interests-status]' );
		let interestRequest, nextInterest;
		const picker = window.hsManacostProfilePicker.create( lookPanel, { choose: chooseLook, hero } );
		const subscriberNicks = new Set( [ ...root.querySelectorAll( '[data-reader-subscriber-nicks] [data-reader-nick]' ) ].map( node => node.dataset.readerNick ) );
		const frameFaces = root.querySelectorAll( '[data-reader-frame-face]' );
		const name = root.querySelector( '[data-reader-display-name]' );
		const bio = root.querySelector( '[data-reader-bio]' );
		const twitch = root.querySelector( '[data-reader-twitch]' );
		const youtube = root.querySelector( '[data-reader-youtube]' );
		const socialHelp = root.querySelector( '[data-reader-social-help]' );
		const favoriteClass = root.querySelector( '[data-reader-favorite-class]' );
		const identity = root.querySelector( '[data-reader-identity]' );
		const authorMarks = [
			{ node: root.querySelector( '[data-reader-twitch-mark]' ), service: 'twitch' },
			{ node: root.querySelector( '[data-reader-youtube-mark]' ), service: 'youtube' },
		];
		const previewClass = root.querySelector( '[data-reader-preview-class]' );
		const classMark = root.querySelector( '[data-reader-class-mark]' );
		const classCrest = root.querySelector( '[data-reader-class-crest]' );
		const classIconBase = root.dataset.classIconBase || '';
		const previewBio = root.querySelector( '[data-reader-preview-bio]' );
		const previewLabel = root.querySelector( '[data-reader-preview-label]' );
		const avatarImage = root.querySelector( '[data-reader-avatar-image]' );
		const avatarPlaceholder = root.querySelector( '[data-reader-avatar-placeholder]' );
		const avatarInput = root.querySelector( '[data-reader-avatar-input]' );
		const removeAvatar = root.querySelector( '[data-reader-remove-avatar]' );
		const presetButtons = [ ...root.querySelectorAll( '[data-reader-avatar-preset]' ) ].filter( button => classNames.has( button.dataset.readerAvatarPreset ) );
		const save = root.querySelector( '[data-reader-save-profile]' );
		const retry = root.querySelector( '[data-reader-retry-profile]' );
		const reloadVersion = root.querySelector( '[data-reader-reload-version]' );
		const editorStatus = root.querySelector( '[data-reader-editor-status]' );
		const nameCount = root.querySelector( '[data-reader-name-count]' );
		const bioCount = root.querySelector( '[data-reader-bio-count]' );
		let serverProfile = null;
		let csrfToken = '';
		let knownVersion = 0;
		let dirty = false;
		let localAvatarUrl = null;
		// The look on screen while it is not saved yet; clicks made during a request land here.
		let localLook = null;
		// Whether the reader may wear the subscribers' name styles; null until the service answered.
		let subscriber = null;
		let mutationController = null;
		let mutationGeneration = 0;
		let retryAction = null;
		let socialFieldsAvailable = false;

		let asked = false;
		// Chrome sends the event but shows no question until the reader has touched the page.
		const askBeforeLeaving = event => { asked = navigator.userActivation?.hasBeenActive ?? true; event.preventDefault(); event.returnValue = ''; };
		function setDirty( next ) {
			dirty = next;
			window[ next ? 'addEventListener' : 'removeEventListener' ]( 'beforeunload', askBeforeLeaving );
		}

		const draft = () => ( {
			displayName: name.value,
			bio: bio.value,
			favoriteClass: favoriteClass.value || null,
			twitchUrl: twitch.value || null,
			youtubeUrl: youtube.value || null,
		} );

		/**
		 * An expired session clears the page, and the sign-in leads away from it. The text waits in this tab
		 * for an hour and returns only to the same profile. Safari on a phone never asks before leaving, so
		 * the text is kept there too; whoever was asked and left has chosen to lose it.
		 */
		function keepDraft( leaving = false ) {
			if ( leaving && asked ) return false;
			try {
				// Nothing new to keep: tell whether an earlier text still waits.
				if ( ! dirty || ! serverProfile ) return Date.now() - JSON.parse( sessionStorage.getItem( draftKey ) )?.at < 36e5;
				sessionStorage.setItem( draftKey, JSON.stringify( { ...draft(), id: serverProfile.id, at: Date.now() } ) );
				return true;
			} catch ( error ) {
				return false;
			}
		}

		function takeDraft( profile ) {
			let kept = null;
			try {
				kept = JSON.parse( sessionStorage.getItem( draftKey ) );
				sessionStorage.removeItem( draftKey );
			} catch ( error ) { /* Without the storage there is nothing to return. */ }
			if ( kept?.id !== profile.id || ! ( Date.now() - kept.at < 36e5 ) ) return null;
			const typed = key => typeof kept[ key ] === 'string' ? kept[ key ] : '';
			return {
				displayName: typed( 'displayName' ),
				bio: typed( 'bio' ),
				favoriteClass: classNames.has( kept.favoriteClass ) ? kept.favoriteClass : null,
				twitchUrl: profile.socialFieldsAvailable ? typed( 'twitchUrl' ) : profile.twitchUrl,
				youtubeUrl: profile.socialFieldsAvailable ? typed( 'youtubeUrl' ) : profile.youtubeUrl,
			};
		}

		function revokeLocalAvatar() {
			if ( localAvatarUrl?.startsWith( 'blob:' ) ) URL.revokeObjectURL( localAvatarUrl );
			localAvatarUrl = null;
		}

		function showEditorStatus( message, mode = '' ) {
			if ( editorStatus.textContent === message && editorStatus.dataset.state === mode ) return;
			editorStatus.textContent = message;
			editorStatus.dataset.state = mode;
		}

		function setRetry( action ) {
			retryAction = action;
			retry.hidden = ! action;
		}

		function syncSocialFields() {
			const unavailable = ! socialFieldsAvailable;
			twitch.disabled = Boolean( mutationController ) || unavailable;
			youtube.disabled = Boolean( mutationController ) || unavailable;
			if ( socialHelp ) socialHelp.textContent = unavailable ? 'Ссылки временно недоступны. Остальные поля можно сохранить.' : '';
		}

		function setBusy( busy, label = '' ) {
			save.disabled = busy;
			avatarInput.disabled = busy;
			removeAvatar.disabled = busy;
			for ( const button of presetButtons ) button.disabled = busy;
			syncSocialFields();
			form.setAttribute( 'aria-busy', String( busy ) );
			if ( busy && label ) showEditorStatus( label );
		}

		function updateCounters() {
			nameCount.textContent = `${ codepointLength( name.value ) } / 40`;
			bioCount.textContent = `${ codepointLength( bio.value ) } / 280`;
		}

		function initials( value ) {
			const words = value.trim().split( /\s+/u ).filter( Boolean );
			return ( words.length > 1 ? [ words[ 0 ][ 0 ], words[ 1 ][ 0 ] ] : Array.from( words[ 0 ] || 'М' ).slice( 0, 2 ) ).join( '' ).toLocaleUpperCase( 'ru-RU' );
		}

		function renderPreview() {
			const current = draft();
			identity.textContent = current.displayName || 'Читатель';
			for ( const mark of authorMarks ) {
				// A malformed draft remains unmarked until fixed.
				const url = look.socialUrl( current[ `${ mark.service }Url` ], mark.service );
				if ( ! mark.node ) continue;
				mark.node.hidden = ! url;
				if ( url ) mark.node.href = url;
				else mark.node.removeAttribute( 'href' );
			}
			const className = classNames.get( current.favoriteClass ) || '';
			previewClass.textContent = className;
			classMark.hidden = ! className;
			classCrest.hidden = ! className || ! classIconBase;
			if ( classCrest.hidden ) classCrest.removeAttribute( 'src' );
			else classCrest.src = `${ classIconBase }${ current.favoriteClass.replace( /-/g, '' ) }.png`;
			previewBio.textContent = current.bio;
			previewBio.hidden = ! current.bio.trim();
			const source = localAvatarUrl || serverProfile?.avatarUrl || defaultAvatar || '';
			avatarPlaceholder.textContent = initials( current.displayName );
			avatarPlaceholder.hidden = Boolean( source );
			for ( const image of [ avatarImage, ...frameFaces ] ) {
				if ( source && image.getAttribute( 'src' ) !== source ) image.src = source;
				if ( ! source ) image.removeAttribute( 'src' );
				image.hidden = ! source;
			}
			const shown = localLook || serverProfile?.look || look.read( null );
			// Without the subscription other readers see a plain name, and so does the owner.
			const nick = subscriber === false && subscriberNicks.has( shown.nick ) ? null : shown.nick;
			look.apply( hero, { ...shown, nick, favoriteClass: current.favoriteClass } );
			lookPanel.hidden = ! serverProfile?.lookAvailable;
			if ( ! lookPanel.hidden ) picker.render( shown, { name: current.displayName || 'Читатель', favoriteClass: current.favoriteClass, complete: serverProfile.lookComplete } );
			previewLabel.hidden = ! dirty;
			removeAvatar.hidden = ! serverProfile?.avatarUrl && ! localAvatarUrl;
			for ( const button of presetButtons ) {
				const chosen = localAvatarUrl ? button.dataset.pending === 'true' : serverProfile?.avatarPreset === button.dataset.readerAvatarPreset;
				button.setAttribute( 'aria-pressed', String( Boolean( chosen ) ) );
			}
			updateCounters();
		}

		function updateDirtyState() {
			setDirty( Boolean( serverProfile ) && ! sameDraft( draft(), serverProfile ) );
			renderPreview();
			if ( dirty ) {
				showEditorStatus( 'Есть несохранённые изменения.' );
			} else if ( editorStatus.dataset.state !== 'success' ) {
				showEditorStatus( '' );
			}
		}

		function fill( profile ) {
			name.value = profile.displayName;
			bio.value = profile.bio;
			favoriteClass.value = profile.favoriteClass || '';
			twitch.value = profile.twitchUrl || '';
			youtube.value = profile.youtubeUrl || '';
		}

		function applySession( rawProfile, nextCsrfToken, sessionOptions = {} ) {
			const profile = validProfile( rawProfile, options.avatarEndpoint );
			if ( typeof nextCsrfToken !== 'string' || ! nextCsrfToken ) throw new Error( 'invalid_profile' );
			if ( profile.id !== serverProfile?.id || csrfToken !== nextCsrfToken ) resetInterests();
			csrfToken = nextCsrfToken;
			if ( interests && ! historyPanel.hidden ) syncInterests( profile.id );
			if ( pause ) pause.checked = paused();
			form.hidden = false;
			overview.hidden = false;
			if ( serverProfile?.id === profile.id && profile.version < knownVersion ) {
				renderPreview();
				return;
			}
			const mayPreserve = sessionOptions.preserveDraft && ( dirty || mutationController ) && serverProfile?.id === profile.id;
			if ( mayPreserve ) {
				socialFieldsAvailable = profile.socialFieldsAvailable;
				if ( sessionOptions.acceptVersion ) {
					serverProfile = profile;
					knownVersion = profile.version;
					revokeLocalAvatar();
					setDirty( ! sameDraft( draft(), serverProfile ) );
					setRetry( null );
					reloadVersion.hidden = true;
					showEditorStatus( dirty ? 'Версия обновлена. Введённый текст сохранён — проверьте его и сохраните снова.' : 'Профиль уже актуален.', 'success' );
				} else if ( ! mutationController ) {
					setRetry( null );
					showEditorStatus( 'Вход обновлён. Несохранённые изменения остались в форме.', 'success' );
				}
				syncSocialFields();
				renderPreview();
				return;
			}
			revokeLocalAvatar();
			serverProfile = profile;
			knownVersion = profile.version;
			socialFieldsAvailable = profile.socialFieldsAvailable;
			const kept = takeDraft( profile );
			fill( kept || profile );
			setDirty( Boolean( kept ) && ! sameDraft( draft(), profile ) );
			setRetry( null );
			reloadVersion.hidden = true;
			showEditorStatus( dirty ? 'Несохранённый текст на месте. Проверьте его и сохраните.' : '', dirty ? 'success' : '' );
			syncSocialFields();
			renderPreview();
		}

		function clear() {
			mutationGeneration += 1;
			if ( mutationController ) mutationController.abort();
			mutationController = null;
			localLook = null;
			revokeLocalAvatar();
			serverProfile = null;
			socialFieldsAvailable = false;
			csrfToken = '';
			resetInterests();
			if ( notice ) notice.textContent = '';
			knownVersion = 0;
			setDirty( false );
			fill( { displayName: '', bio: '', favoriteClass: null, twitchUrl: null, youtubeUrl: null } );
			identity.replaceChildren();
			for ( const mark of authorMarks ) mark.node.hidden = true;
			previewClass.replaceChildren();
			previewBio.replaceChildren();
			for ( const image of [ avatarImage, ...frameFaces ] ) { image.removeAttribute( 'src' ); image.hidden = true; }
			avatarPlaceholder.replaceChildren();
			avatarPlaceholder.hidden = false;
			look.clear( hero );
			subscriber = null;
			picker.clear();
			lookPanel.hidden = true;
			avatarInput.value = '';
			setRetry( null );
			reloadVersion.hidden = true;
			showEditorStatus( '' );
			form.hidden = true;
			overview.hidden = true;
			setBusy( false );
		}

		function handleFailure( response, operation, repeat ) {
			setRetry( null );
			reloadVersion.hidden = true;
			if ( response.status === 401 ) {
				options.onUnauthorized();
				return;
			}
			if ( response.status === 403 ) {
				showEditorStatus( 'Сессия формы устарела. Обновите данные входа и повторите действие.', 'error' );
				setRetry( () => options.onRefresh( { preserveDraft: true } ) );
				return;
			}
			if ( response.status === 409 ) {
				showEditorStatus( 'Профиль изменён в другом окне. Обновите версию — введённый текст останется в форме.', 'error' );
				reloadVersion.hidden = false;
				return;
			}
			if ( response.status === 413 ) showEditorStatus( tooLarge, 'error' );
			else if ( response.status === 400 ) showEditorStatus( failures[ operation ], 'error' );
			else if ( response.status === 429 || response.status === 503 ) showEditorStatus( 'Сервис занят. Повторите попытку чуть позже.', 'error' );
			else if ( response.status >= 500 ) {
				showEditorStatus( 'Ответ сервиса неизвестен. Сначала обновите версию профиля, затем при необходимости сохраните снова.', 'error' );
				setRetry( () => options.onRefresh( { preserveDraft: true, acceptVersion: true } ) );
				return;
			} else showEditorStatus( 'Не удалось сохранить изменения. Повторите попытку.', 'error' );
			setRetry( repeat );
		}

		async function request( { method, endpoint, body, headers, operation, repeat, sentDraft = null, sentLook = null } ) {
			if ( mutationController || ! serverProfile ) return;
			options.onMutationStart();
			const requestController = new AbortController();
			const requestGeneration = ++mutationGeneration;
			mutationController = requestController;
			setRetry( null );
			reloadVersion.hidden = true;
			setBusy( true, progress[ operation ] );
			let deadline = 0;
			try {
				if ( typeof body === 'function' ) {
					body = await body();
					if ( mutationGeneration !== requestGeneration ) return;
					if ( ! body ) {
						showEditorStatus( tooLarge, 'error' );
						return;
					}
					headers = { ...headers, 'Content-Type': body.type };
				}
				// The service itself gives a picture ten seconds and then says so; wait for that answer.
				deadline = window.setTimeout( () => requestController.abort(), operation === 'avatar' ? 12000 : 7000 );
				const response = await fetch( endpoint, { method, credentials: 'same-origin', cache: 'no-store', signal: requestController.signal, headers, body } );
				const data = await response.json().catch( ( error ) => {
					if ( requestController.signal.aborted ) throw error;
					return {};
				} );
				if ( mutationGeneration !== requestGeneration ) return;
				if ( requestController.signal.aborted ) throw new DOMException( 'Request aborted', 'AbortError' );
				if ( response.status !== 200 ) {
					handleFailure( response, operation, repeat );
					return;
				}
				const profile = validProfile( data.profile, options.avatarEndpoint );
				if ( profile.id !== serverProfile.id ) throw new Error( 'invalid_profile' );
				serverProfile = profile;
				knownVersion = profile.version;
				socialFieldsAvailable = profile.socialFieldsAvailable;
				if ( sentLook && localLook === sentLook ) localLook = null;
				syncSocialFields();
				if ( operation === 'profile' && sentDraft && sameDraft( draft(), sentDraft ) ) fill( profile );
				setDirty( ! sameDraft( draft(), serverProfile ) );
				revokeLocalAvatar();
				setRetry( null );
				reloadVersion.hidden = true;
				showEditorStatus( operation === 'profile' && dirty ? 'Сохранено. Новые правки остались в форме.' : successes[ operation ], 'success' );
				for ( const button of presetButtons ) delete button.dataset.pending;
				renderPreview();
				// A look saved right after the text raises the version and voids that sync, so every save repeats it.
				void syncComments( profile.version );
			} catch ( error ) {
				if ( mutationGeneration === requestGeneration && error.name !== 'AbortError' ) {
					showEditorStatus( 'Ответ сервиса неизвестен. Сначала обновите версию профиля, затем при необходимости сохраните снова.', 'error' );
					setRetry( () => options.onRefresh( { preserveDraft: true, acceptVersion: true } ) );
				} else if ( mutationGeneration === requestGeneration ) {
					showEditorStatus( 'Ответ сервиса не получен вовремя. Сначала обновите версию профиля, затем при необходимости сохраните снова.', 'error' );
					setRetry( () => options.onRefresh( { preserveDraft: true, acceptVersion: true } ) );
				}
			} finally {
				window.clearTimeout( deadline );
				if ( mutationGeneration === requestGeneration ) {
					mutationController = null;
					setBusy( false );
					const saved = editorStatus.dataset.state === 'success';
					if ( ! saved ) localLook = null;
					if ( operation !== 'profile' && ! saved ) {
						for ( const button of presetButtons ) delete button.dataset.pending;
						revokeLocalAvatar();
					}
					renderPreview();
					saveLook();
				}
			}
		}

		function validateDraft( value ) {
			name.setCustomValidity( '' );
			bio.setCustomValidity( '' );
			twitch.setCustomValidity( '' );
			youtube.setCustomValidity( '' );
			const displayLength = codepointLength( value.displayName.trim() );
			if ( displayLength < 2 || displayLength > 40 ) name.setCustomValidity( 'Введите имя длиной от 2 до 40 символов.' );
			else if ( ! /[^\p{DI}\p{Z}\p{Cc}\p{Cf}\p{M}\u2800]/u.test( value.displayName ) ) name.setCustomValidity( 'В имени должна быть хотя бы одна видимая буква, цифра или эмодзи.' );
			if ( codepointLength( value.bio.trim() ) > 280 ) bio.setCustomValidity( 'Описание должно быть не длиннее 280 символов.' );
			if ( socialFieldsAvailable ) {
				for ( const [ service, field ] of [ [ 'twitch', twitch ], [ 'youtube', youtube ] ] ) {
					const typed = field.value.trim(), url = look.socialUrl( typed, service );
					if ( typed && ! url ) field.setCustomValidity( socialHints[ service ] );
					// The reader sees the address that will be saved, before the browser checks the field.
					else field.value = value[ `${ service }Url` ] = url;
				}
			} else {
				value.twitchUrl = null;
				value.youtubeUrl = null;
			}
			if ( ! form.reportValidity() ) {
				showEditorStatus( 'Исправьте отмеченные поля.', 'error' );
				return false;
			}
			// Without the outer spaces the form equals the saved profile and has nothing left to save.
			name.value = value.displayName;
			bio.value = value.bio;
			return true;
		}

		function saveProfile() {
			const value = draft();
			value.displayName = value.displayName.trim();
			value.bio = value.bio.trim();
			if ( ! validateDraft( value ) ) return;
			const payload = { version: knownVersion, displayName: value.displayName, bio: value.bio, favoriteClass: value.favoriteClass };
			if ( socialFieldsAvailable ) Object.assign( payload, { twitchUrl: value.twitchUrl, youtubeUrl: value.youtubeUrl } );
			const body = JSON.stringify( payload );
			request( {
				method: 'PATCH', endpoint: options.profileEndpoint, body, operation: 'profile', sentDraft: value,
				headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Reader-CSRF': csrfToken },
				repeat: saveProfile,
			} );
		}

		function uploadAvatar( file ) {
			if ( ! file || ! avatarTypes.has( file.type ) || file.size < 1 ) {
				showEditorStatus( 'Выберите JPEG, PNG или WebP.', 'error' );
				avatarInput.value = '';
				return;
			}
			revokeLocalAvatar();
			const source = localAvatarUrl = URL.createObjectURL( file );
			renderPreview();
			request( {
				method: 'PUT', endpoint: options.avatarEndpoint, body: () => window.hsManacostReaderFitImage?.( file, source, { edge: 1024, weight: 128 * 1024, square: 512 } ) ?? file, operation: 'avatar',
				headers: { Accept: 'application/json', 'X-Reader-CSRF': csrfToken, 'X-Reader-Profile-Version': String( knownVersion ) },
				repeat: () => uploadAvatar( file ),
			} );
			avatarInput.value = '';
		}

		/**
		 * The profile is public: carry a saved change into earlier comments too.
		 * Readers without comments get 404, which needs no message.
		 */
		async function syncComments( version ) {
			try {
				await fetch( '/reader-api/v1/community/profile', {
					method: 'PUT', credentials: 'same-origin', cache: 'no-store',
					headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Reader-CSRF': csrfToken },
					body: JSON.stringify( { profileVersion: version } ),
				} );
			} catch ( error ) { /* Comments keep the previous snapshot until the next save. */ }
		}

		function choosePreset( button ) {
			const preset = button.dataset.readerAvatarPreset;
			if ( mutationController || ! serverProfile || serverProfile.avatarPreset === preset ) return;
			revokeLocalAvatar();
			for ( const other of presetButtons ) delete other.dataset.pending;
			button.dataset.pending = 'true';
			localAvatarUrl = button.querySelector( 'img' )?.getAttribute( 'src' ) || null;
			renderPreview();
			request( {
				method: 'PUT', endpoint: options.avatarEndpoint, body: JSON.stringify( { preset } ), operation: 'avatar',
				headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Reader-CSRF': csrfToken, 'X-Reader-Profile-Version': String( knownVersion ) },
				repeat: () => choosePreset( button ),
			} );
		}

		/** Show the choice at once; a click during another request is saved right after it. */
		function chooseLook( change ) {
			if ( ! serverProfile?.lookAvailable ) return;
			localLook = { ...( localLook || serverProfile.look ), ...change };
			renderPreview();
			if ( ! mutationController ) saveLook();
		}

		function saveLook() {
			if ( ! localLook ) return;
			const sentLook = localLook;
			if ( JSON.stringify( sentLook ) === JSON.stringify( serverProfile.look ) ) {
				localLook = null;
				return;
			}
			const { cover, frame } = sentLook;
			request( {
				sentLook,
				method: 'PATCH', endpoint: options.profileEndpoint, operation: 'look',
				body: JSON.stringify( { version: knownVersion, ...( serverProfile.lookComplete ? sentLook : { cover, frame } ) } ),
				headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Reader-CSRF': csrfToken },
				repeat: () => { localLook = sentLook; renderPreview(); saveLook(); },
			} );
		}

		function deleteAvatar() {
			request( {
				method: 'DELETE', endpoint: options.avatarEndpoint, body: undefined, operation: 'avatar',
				headers: { Accept: 'application/json', 'X-Reader-CSRF': csrfToken, 'X-Reader-Profile-Version': String( knownVersion ) },
				repeat: deleteAvatar,
			} );
		}

		function resetTime( stop ) {
			window.dispatchEvent( new CustomEvent( 'mc-time-reset', { detail: stop } ) );
		}

		function resetInterests() {
			if ( ! interests ) return;
			interestRequest?.abort();
			interestRequest = null;
			nextInterest = undefined;
			interests.textContent = 'Проверить настройку';
			interests.disabled = true;
			interestStatus.textContent = '';
		}

		async function syncInterests( owner, enabled ) {
			if ( ! owner || ! csrfToken || interestRequest ) return;
			const writing = enabled !== undefined;
			const request = new AbortController();
			interestRequest = request;
			const restoreFocus = document.activeElement === interests;
			const headers = { 'X-Reader-Interests': 'v1', 'X-Reader-Profile': owner };
			interests.disabled = true;
			if ( writing ) {
				headers[ 'Content-Type' ] = 'application/json';
				headers[ 'X-Reader-CSRF' ] = csrfToken;
			}
			interestStatus.textContent = writing ? 'Сохраняем настройку…' : 'Проверяем настройку…';
			const timeout = setTimeout( () => request.abort(), 5000 );
			try {
				const response = await fetch( '/reader-api/v1/reading-history', {
					method: writing ? 'PUT' : 'GET', headers, cache: 'no-store', signal: request.signal,
					body: writing ? JSON.stringify( { enabled } ) : undefined,
				} );
				if ( ! response.ok || ( ! writing && response.headers.get( 'X-Reader-Profile' ) !== owner ) ) throw new Error();
				const data = await response.json();
				if ( typeof data?.enabled !== 'boolean' || ( writing && data.enabled !== enabled ) ) throw new Error();
				if ( request !== interestRequest ) return;
				if ( writing ) resetTime( ! enabled );
				nextInterest = ! data.enabled;
				interests.textContent = data.enabled ? 'Отключить отчёт' : 'Включить отчёт';
				interestStatus.textContent = data.enabled ? 'Отчёт включён.' : 'Отчёт отключён.';
			} catch {
				if ( request !== interestRequest ) return;
				nextInterest = undefined;
				interests.textContent = 'Проверить настройку';
				interestStatus.textContent = 'Не удалось подтвердить состояние отчёта. Проверьте настройку ещё раз.';
			} finally {
				clearTimeout( timeout );
				if ( request === interestRequest ) {
					interestRequest = null;
					interests.disabled = false;
					if ( restoreFocus && document.activeElement === document.body ) interests.focus();
				}
			}
		}

		if ( interests ) {
			const load = () => { if ( ! historyPanel.hidden ) syncInterests( serverProfile?.id ); };
			new MutationObserver( load ).observe( historyPanel, { attributeFilter: [ 'hidden' ] } );
			interests.addEventListener( 'click', () => syncInterests( serverProfile?.id, nextInterest ) );
		}

		pause?.addEventListener( 'change', () => {
			document.cookie = 'hs_reading_paused=1; Path=/; Secure; SameSite=Lax; Max-Age=' + ( pause.checked ? 31536000 : 0 );
			resetTime();
			notice.textContent = paused() === pause.checked ? '' : 'Не удалось сохранить настройку.';
			pause.checked = paused();
		} );
		form.querySelector( '[data-reading-clear]' )?.addEventListener( 'click', async ( { currentTarget: button } ) => {
			const token = csrfToken;
			if ( ! token || ! confirm( 'Очистить историю чтения на всех устройствах?' ) ) return;
			button.disabled = true;
			const result = await fetch( '/reader-api/v1/reading-history', {
				method: 'DELETE', headers: { 'X-Reader-CSRF': token }, signal: AbortSignal.timeout( 5000 ),
			} ).catch( () => null );
			button.disabled = false;
			if ( result?.ok ) resetTime();
			if ( token === csrfToken ) notice.textContent = result?.ok ? 'История чтения очищена.' : 'Не удалось очистить историю.';
		} );

		form.addEventListener( 'submit', ( event ) => { event.preventDefault(); saveProfile(); } );
		form.addEventListener( 'input', ( event ) => {
			if ( event.target === name ) name.setCustomValidity( '' );
			if ( event.target === bio ) bio.setCustomValidity( '' );
			if ( event.target === twitch ) twitch.setCustomValidity( '' );
			if ( event.target === youtube ) youtube.setCustomValidity( '' );
			if ( event.target !== avatarInput ) updateDirtyState();
		} );
		avatarInput.addEventListener( 'change', () => uploadAvatar( avatarInput.files?.[ 0 ] ) );
		removeAvatar.addEventListener( 'click', deleteAvatar );
		for ( const button of presetButtons ) button.addEventListener( 'click', () => choosePreset( button ) );
		retry.addEventListener( 'click', () => retryAction?.() );
		reloadVersion.addEventListener( 'click', () => options.onRefresh( { preserveDraft: true, acceptVersion: true } ) );
		avatarImage.addEventListener( 'error', () => {
			avatarImage.hidden = true;
			avatarPlaceholder.hidden = false;
		} );

		return {
			applySession,
			clear,
			keepDraft,
			setSubscriber( value ) {
				subscriber = value;
				picker.setSubscriber( value );
				if ( serverProfile ) renderPreview();
			},
			isBusy: () => Boolean( mutationController ),
			isDirty: () => dirty,
		};
	}

	window.hsManacostReaderProfileEditor = { create };
}() );
