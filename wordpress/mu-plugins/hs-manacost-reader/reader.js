( function () {
	'use strict';
	const requestTimeoutMs = 7000;
	const favoriteId = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
	const validCursor = value => typeof value === 'string' && ( favoriteId.test( value ) || /^v1\.[A-Za-z0-9_-]{1,128}$/.test( value ) );

	const endpoint = ( root, name, fallback ) => {
		const value = root.dataset[ name ] || fallback;
		try { return value.startsWith( '/' ) && new URL( value, window.location.origin ).origin === window.location.origin ? value : fallback; }
		catch ( error ) { return fallback; }
	};
	const text = ( value ) => typeof value === 'string' ? value : '';

	function allowedProfileUrl( value ) {
		try {
			const url = new URL( value );
			return url.origin === 'https://hearthpulse.net' && ! url.username && ! url.password ? url.href : null;
		} catch ( error ) {
			return null;
		}
	}

	function allowedArticlePath( value ) {
		if ( typeof value !== 'string' || value.length > 2000 || ! /^\/(?!\/)[a-z0-9._~!$&'()*+,;=:@%/-]+$/i.test( value )
			|| /%2f/i.test( value ) ) return null;
		try {
			const decoded = decodeURIComponent( value );
			if ( /[\\\s?#%\u0000-\u001f\u007f-\u009f\u180e]/.test( decoded ) || /\/\.{1,2}(?:\/|$)/.test( decoded )
				|| /^\/(?:wp-|reader-|account(?:\/|$))/i.test( decoded ) ) return null;
			const url = new URL( value, window.location.origin );
			return url.origin === window.location.origin && url.pathname === value ? value : null;
		} catch ( error ) {
			return null;
		}
	}

	function favorite( value ) {
		const path = allowedArticlePath( value?.path );
		if ( ! value || ! favoriteId.test( value.id || '' ) || ! Number.isSafeInteger( value.postId ) || value.postId < 1
			|| typeof value.title !== 'string' || ! value.title.trim() || value.title.length > 1000
			|| ! path || ! Number.isSafeInteger( value.createdAt ) || value.createdAt < 0 ) return null;
		return { id: value.id, postId: value.postId, title: value.title.trim(), path, createdAt: value.createdAt };
	}

	function init( root ) {
		const status = root.querySelector( '[data-reader-status]' );
		const identity = root.querySelector( '[data-reader-identity]' );
		const actions = root.querySelector( '[data-reader-actions]' );
		const guestPanel = root.querySelector( '[data-reader-guest]' );
		let loginFailed = takeLoginFailure();
		const accountMenu = root.querySelector( '[data-reader-account-menu]' );
		const accountActions = root.querySelector( '[data-reader-account-actions]' );
		const administrator = root.querySelector( '[data-reader-administrator]' );
		const paid = root.querySelector( '[data-reader-paid]' );
		const profileOverview = root.querySelector( '[data-reader-profile-overview]' );
		const favoritesPanel = root.querySelector( '[data-reader-favorites]' );
		const favoritesSentinel = root.querySelector( '[data-reader-favorites-sentinel]' );
		const favoritesStatus = root.querySelector( '[data-reader-favorites-status]' );
		const favoritesList = root.querySelector( '[data-reader-favorites-list]' );
		const favoritesMore = root.querySelector( '[data-reader-favorites-more]' );
		const $ = selector => root.querySelector( selector );
		const tabs = [ ...root.querySelectorAll( '[data-reader-tab]' ) ];
		const search = $( '[data-reader-favorites-search]' ), stats = $( '[data-reader-stats]' );
		const activityStatus = $( '[data-reader-activity-status]' ), newReplies = $( '[data-reader-new]' );
		const cards = new Map();
		let activityController = null, activityLoaded = false;
		const email = window.hsManacostReaderEmail.create( guestPanel, actions );
		const logoutEndpoint = endpoint( root, 'logoutEndpoint', '/reader-auth/logout' );
		const meEndpoint = endpoint( root, 'meEndpoint', '/reader-api/v1/bootstrap' );
		const profileEndpoint = endpoint( root, 'profileEndpoint', '/reader-api/v1/profile' );
		const avatarEndpoint = endpoint( root, 'avatarEndpoint', '/reader-api/v1/profile/avatar' );
		let controller = null;
		let generation = 0;
		let logoutInFlight = false;
		let logoutController = null;
		let logoutGeneration = 0;
		let sessionActive = false;
		let currentCsrfToken = '';
		let profileEditor = null;
		let permissionsController = null;
		let favoritesController = null;
		let favoritesRows = [];
		let removedFavoriteIds = new Set();
		let favoritesCursor = null;
		let favoritesLoaded = false;
		let favoritesFailed = false;
		let favoritesOwnerId = '';
		let favoritesConfirmed = false;
		let recoveringProfile = false;
		let pendingFavoritesLoad = false;
		let favoritesObserver = null;
		let favoritesScheduleCancel = null;

		// While the sign-in check runs the cabinet shows a quiet placeholder card, not the message.
		function checking( on ) {
			root.toggleAttribute( 'data-reader-checking', on );
		}

		function clearAdministrator() {
			permissionsController?.abort();
			permissionsController = null;
			if ( administrator ) administrator.hidden = true;
			if ( paid ) paid.hidden = true;
		}

		function cancelDeferredFavoritesLoad() {
			favoritesObserver?.disconnect();
			favoritesObserver = null;
			favoritesScheduleCancel?.();
			favoritesScheduleCancel = null;
		}

		function scheduleFavoritesLoad() {
			if ( ! sessionActive || favoritesLoaded || favoritesController || favoritesScheduleCancel ) return;
			const load = () => {
				favoritesScheduleCancel = null;
				if ( sessionActive && ! favoritesLoaded && ! favoritesController ) void loadFavorites();
			};
			if ( 'requestIdleCallback' in window ) {
				const handle = window.requestIdleCallback( load, { timeout: 750 } );
				favoritesScheduleCancel = () => window.cancelIdleCallback?.( handle );
			} else {
				const handle = window.setTimeout( load, 0 );
				favoritesScheduleCancel = () => window.clearTimeout( handle );
			}
		}

		function revealFavorites() {
			if ( ! favoritesPanel || ! sessionActive || ! favoritesConfirmed ) return;
			favoritesPanel.hidden = false;
			void loadActivity();
			cancelDeferredFavoritesLoad();
			if ( pendingFavoritesLoad ) {
				void loadFavorites();
				return;
			}
			if ( favoritesLoaded || favoritesController ) return;
			if ( ! favoritesSentinel || ! ( 'IntersectionObserver' in window ) ) {
				scheduleFavoritesLoad();
				return;
			}
			favoritesObserver = new IntersectionObserver( entries => {
				if ( ! entries.some( entry => entry.isIntersecting ) ) return;
				favoritesObserver?.disconnect();
				favoritesObserver = null;
				scheduleFavoritesLoad();
			}, { rootMargin: '320px 0px' } );
			favoritesObserver.observe( favoritesSentinel );
		}

		function clearFavorites() {
			removedFavoriteIds = new Set();
			favoritesOwnerId = '';
			clearAccountLists();
		}

		function resetFavoritesPagination() {
			cancelDeferredFavoritesLoad();
			favoritesController?.abort();
			favoritesController = null;
			favoritesCursor = null;
			pendingFavoritesLoad = false;
		}

		function cancelActivityLoad() {
			activityController?.abort();
			activityController = null;
		}

		function clearAccountLists() {
			resetFavoritesPagination();
			favoritesRows = [];
			favoritesLoaded = false;
			favoritesFailed = false;
			favoritesConfirmed = false;
			favoritesList?.replaceChildren();
			if ( favoritesStatus ) favoritesStatus.textContent = '';
			if ( favoritesMore ) {
				favoritesMore.hidden = true;
				favoritesMore.disabled = false;
				favoritesMore.textContent = 'Показать ещё';
			}
			if ( favoritesPanel ) favoritesPanel.hidden = true;
			cancelActivityLoad();
			activityLoaded = false;
			for ( const name of [ 'replies', 'mine' ] ) { $( `[data-reader-${ name }]` )?.replaceChildren(); if ( $( `[data-reader-${ name }-block]` ) ) $( `[data-reader-${ name }-block]` ).hidden = true; }
			if ( activityStatus ) activityStatus.textContent = '';
			for ( const name of [ 'favorites', 'comments', 'reactions' ] ) setCount( name, 0 );
			if ( stats ) stats.hidden = true;
			const numberBadge = $( '[data-reader-public-number]' );
			if ( numberBadge ) { numberBadge.hidden = true; numberBadge.textContent = ''; numberBadge.removeAttribute( 'href' ); }
			if ( search ) search.value = '';
			tabs[ 1 ]?.setAttribute( 'hidden', '' );
			if ( newReplies ) newReplies.hidden = true;
			selectTab( 'favorites' );
		}

		function selectTab( name, focus = false ) {
			for ( const tab of tabs ) {
				const on = tab.dataset.readerTab === name;
				tab.setAttribute( 'aria-selected', String( on ) );
				tab.tabIndex = on ? 0 : -1;
				const panel = $( `[data-reader-panel="${ tab.dataset.readerTab }"]` );
				if ( panel ) panel.hidden = ! on;
				if ( on && focus ) tab.focus();
			}
			$( '[data-reader-search]' )?.toggleAttribute( 'hidden', name !== 'favorites' );
			if ( name === 'comments' && newReplies ) newReplies.hidden = true;
		}

		function setCount( name, value ) {
			const count = $( `[data-reader-count="${ name }"]` ), stat = $( `[data-reader-stat="${ name }"]` );
			if ( count ) count.textContent = value ? String( value ) : '';
			if ( stat ) stat.textContent = String( value || 0 );
		}

		function element( tag, className, value ) {
			const node = document.createElement( tag );
			if ( className ) node.className = className;
			if ( value !== undefined ) node.textContent = value;
			return node;
		}

		// Public covers and sections; a failure leaves plain title cards.
		async function loadCards( ids ) {
			const missing = [ ...new Set( ids ) ].filter( id => ! cards.has( id ) ).slice( 0, 20 );
			if ( ! missing.length ) return;
			for ( const id of missing ) cards.set( id, null );
			try {
				const response = await fetch( `/wp-json/manacost-reader/v1/cards?ids=${ missing.join( ',' ) }`, { credentials: 'omit', headers: { Accept: 'application/json' } } );
				if ( ! response.ok ) return;
				const data = await response.json();
				if ( ! Array.isArray( data?.items ) ) return;
				for ( const item of data.items ) {
					if ( ! missing.includes( item?.postId ) ) continue;
					const local = value => typeof value === 'string' && value.startsWith( window.location.origin + '/' );
					const image = local( item.image ) ? item.image : '';
					const srcset = image && typeof item.srcset === 'string' && item.srcset.split( ',' ).every( part => local( part.trim().split( ' ' )[ 0 ] ) ) ? item.srcset : '';
					cards.set( item.postId, { image, srcset, section: typeof item.section === 'string' ? item.section.slice( 0, 60 ) : '' } );
				}
				// Covers can arrive after a removal or a search. Keep the current links, focus and status.
				for ( const link of favoritesList.querySelectorAll( '[data-reader-card]' ) ) {
					const id = Number( link.dataset.readerCard );
					if ( missing.includes( id ) ) decorateFavorite( link, cards.get( id ) );
				}
			} catch ( error ) { /* Covers are decoration. */ }
		}

		function savedDate( createdAt ) {
			const date = new Date( createdAt );
			if ( ! createdAt || Number.isNaN( date.getTime() ) ) return '';
			const sameYear = date.getFullYear() === new Date().getFullYear();
			return date.toLocaleDateString( 'ru-RU', sameYear ? { day: 'numeric', month: 'short' } : { day: 'numeric', month: 'short', year: 'numeric' } ).replace( /\s*г\.$/, '' );
		}

		function decorateFavorite( article, card ) {
			if ( card?.image ) {
				const image = element( 'img' );
				image.src = card.image; image.alt = ''; image.loading = 'lazy'; image.decoding = 'async';
				if ( card.srcset ) { image.srcset = card.srcset; image.sizes = '(max-width: 560px) 120px, 300px'; }
				article.querySelector( '.mc-reader__favorite-cover' ).append( image );
			}
			if ( card?.section ) {
				const section = element( 'span', 'mc-reader__favorite-section', card.section );
				section.setAttribute( 'aria-hidden', 'true' );
				article.insertBefore( section, article.firstChild );
			}
		}

		function favoriteRow( item ) {
			const row = document.createElement( 'li' );
			row.className = 'mc-reader__favorite';
			row.dataset.favoriteId = item.id;
			const article = document.createElement( 'a' );
			article.className = 'mc-reader__favorite-link';
			article.dataset.readerCard = String( item.postId );
			article.href = item.path;
			article.append( element( 'span', 'mc-reader__favorite-title', item.title ), element( 'span', 'mc-reader__favorite-cover' ) );
			decorateFavorite( article, cards.get( item.postId ) );
			const controls = document.createElement( 'div' );
			controls.className = 'mc-reader__favorite-actions';
			const saved = document.createElement( 'span' );
			saved.className = 'mc-reader__favorite-label';
			saved.textContent = savedDate( item.createdAt ) && `Сохранено ${ savedDate( item.createdAt ) }`;
			saved.hidden = ! saved.textContent;
			const remove = actionButton( 'Убрать', 'mc-reader__favorite-remove mc-ui-button mc-ui-button--text' );
			remove.setAttribute( 'aria-label', `Убрать «${ item.title }» из избранного` );
			remove.addEventListener( 'click', () => { void removeFavorite( item, remove ); } );
			controls.append( saved, remove );
			row.append( article, controls );
			return row;
		}

		function renderFavorites() {
			if ( ! favoritesList ) return;
			// Hide removals without changing the order or metadata of the last server response.
			const visible = favoritesRows.filter( item => ! removedFavoriteIds.has( item.id ) );
			const query = search?.value.trim().toLocaleLowerCase( 'ru-RU' ) || '';
			const shown = query ? visible.filter( item => item.title.toLocaleLowerCase( 'ru-RU' ).includes( query ) ) : visible;
			favoritesList.replaceChildren( ...shown.map( favoriteRow ) );
			if ( favoritesLoaded ) setCount( 'favorites', visible.length + ( favoritesCursor ? '+' : '' ) );
			if ( ! favoritesLoaded || favoritesController || favoritesFailed ) return;
			if ( favoritesStatus ) {
				if ( shown.length ) favoritesStatus.textContent = '';
				else if ( query ) favoritesStatus.textContent = 'Ничего не нашлось среди загруженных закладок.';
				else if ( favoritesCursor ) favoritesStatus.textContent = 'В этой части списка нет доступных статей.';
				else favoritesStatus.textContent = 'Пока пусто. Нажмите «Сохранить» в начале любой статьи, и она появится здесь.';
			}
			if ( favoritesMore ) {
				favoritesMore.hidden = ! favoritesCursor;
				favoritesMore.disabled = false;
				favoritesMore.textContent = 'Показать ещё';
			}
		}

		async function readAccount( url, { signal, isCurrent, maxLength, headers } ) {
			const response = await fetch( url, {
				credentials: 'same-origin', cache: 'no-store', signal,
				headers: { ...headers, Accept: 'application/json', 'X-Reader-Profile': favoritesOwnerId },
			} );
			// A changed or expired session invalidates this view even if the body never arrives.
			if ( ! isCurrent() || rejectAccountResponse( response ) ) return null;
			const body = await response.text();
			if ( signal.aborted || body.length > maxLength ) throw new Error( 'account_unavailable' );
			return { response, data: JSON.parse( body ) };
		}

		function rejectAccountResponse( response ) {
			if ( response.status === 401 ) {
				guest( 'Сессия завершена. Войдите через HearthPulse снова.' );
				return true;
			}
			// A tab can outlive a rollback to a server that ignores X-Reader-Profile.
			// Never apply its data or restart from its rejected cursor.
			if ( ( response.ok || response.status === 400 ) && response.headers.get( 'X-Reader-Profile' ) !== favoritesOwnerId ) {
				showRetry( 'Версия кабинета изменилась. Обновите страницу.', () => window.location.reload(), 'Обновить страницу' );
				return true;
			}
			// Only the first conflict starts an automatic session check.
			if ( response.status !== 409 ) return false;
			if ( recoveringProfile ) {
				showRetry( 'Аккаунт изменился. Обновите вход.' );
			} else {
				clearPrivate();
				void refresh( { recoverProfile: true } );
			}
			return true;
		}

		async function loadFavorites() {
			if ( ! sessionActive || favoritesController || ! favoritesStatus ) return;
			// A focus refresh keeps the form visible, but the cookie may have changed.
			if ( ! favoritesConfirmed ) {
				pendingFavoritesLoad = true;
				return;
			}
			pendingFavoritesLoad = false;
			// The cursor is the next page to read, including on a deferred load or retry.
			const cursor = favoritesCursor;
			const ticket = generation;
			const requestController = new AbortController();
			const isCurrent = () => favoritesController === requestController && sessionActive && ticket === generation;
			favoritesController = requestController;
			favoritesFailed = false;
			if ( favoritesMore ) {
				favoritesMore.disabled = true;
				favoritesMore.textContent = 'Загружаем…';
			}
			if ( ! cursor ) favoritesStatus.textContent = 'Загружаем сохранённые статьи…';
			const deadline = window.setTimeout( () => requestController.abort(), requestTimeoutMs );
			try {
				const query = cursor ? `?cursor=${ encodeURIComponent( cursor ) }` : '';
				const result = await readAccount( `/reader-api/v1/favorites${ query }`, {
					signal: requestController.signal, isCurrent, maxLength: 65536,
					headers: { 'X-Reader-Favorites-Cursor': 'v1' },
				} );
				if ( ! result || ! isCurrent() ) return;
				const { response, data } = result;
				// Retry from the beginning if an old UUID no longer has a row.
				if ( response.status === 400 && data?.error === 'invalid_cursor' ) favoritesCursor = null;
				if ( ! response.ok || ! Array.isArray( data?.items ) || data.items.length > 20 || ( data.nextCursor !== null && ! validCursor( data.nextCursor ) ) ) throw new Error( 'invalid_favorites' );
				const items = data.items.map( favorite ).filter( Boolean );
				if ( items.length !== data.items.length || new Set( items.map( item => item.id ) ).size !== items.length ) throw new Error( 'invalid_favorites' );
				if ( cursor ) {
					const known = new Set( favoritesRows.map( item => item.id ) );
					favoritesRows.push( ...items.filter( item => ! known.has( item.id ) ) );
				} else {
					favoritesRows = items;
				}
				favoritesCursor = data.nextCursor;
				favoritesLoaded = true;
				favoritesController = null;
				renderFavorites();
				void loadCards( items.map( item => item.postId ) );
			} catch ( error ) {
				if ( isCurrent() ) {
					favoritesFailed = true;
					favoritesStatus.textContent = 'Не удалось загрузить избранное. Повторите попытку.';
					if ( favoritesMore ) {
						favoritesMore.hidden = false;
						favoritesMore.disabled = false;
						favoritesMore.textContent = 'Повторить';
					}
				}
			} finally {
				window.clearTimeout( deadline );
				const stale = favoritesController === requestController && sessionActive && ticket !== generation;
				if ( favoritesController === requestController ) favoritesController = null;
				if ( stale && favoritesLoaded ) {
					// A first-page refresh must survive another identity check.
					if ( cursor ) renderFavorites();
					else void loadFavorites();
				}
				if ( stale && ! favoritesLoaded ) queueMicrotask( () => {
					if ( sessionActive && profileOverview && ! profileOverview.hidden && ! favoritesLoaded && ! favoritesController ) revealFavorites();
				} );
			}
		}

		async function removeFavorite( item, button ) {
			if ( ! sessionActive || ! favoritesConfirmed || ! currentCsrfToken ) return;
			if ( removedFavoriteIds.has( item.id ) || ! favoritesRows.includes( item ) ) return;
			const ticket = generation;
			const removed = removedFavoriteIds;
			removed.add( item.id );
			button.disabled = true;
			renderFavorites();
			const requestController = new AbortController();
			const deadline = window.setTimeout( () => requestController.abort(), requestTimeoutMs );
			try {
				const response = await fetch( `/reader-api/v1/favorites/${ item.postId }`, {
					method: 'DELETE', credentials: 'same-origin', cache: 'no-store', signal: requestController.signal,
					headers: { Accept: 'application/json', 'X-Reader-CSRF': currentCsrfToken },
				} );
				if ( removed !== removedFavoriteIds || ! sessionActive ) return;
				if ( response.status === 401 && ticket === generation ) { guest( 'Сессия завершена. Войдите через HearthPulse снова.' ); return; }
				if ( ! response.ok ) throw new Error( 'favorite_remove_failed' );
			} catch ( error ) {
				if ( removed !== removedFavoriteIds || ! sessionActive || ! removed.delete( item.id ) ) return;
				if ( ticket !== generation || ! favoritesConfirmed ) {
					// Supersede any continuation. Only a fresh, owner-confirmed first
					// page can restore the row, even if the reload itself needs a retry.
					favoritesRows = favoritesRows.filter( row => row.id !== item.id );
					resetFavoritesPagination();
					void loadFavorites();
					return;
				}
				// A newer list can have renamed, moved or dropped this bookmark.
				renderFavorites();
				if ( ! favoritesFailed && ! favoritesController ) favoritesStatus.textContent = 'Не удалось убрать статью. Повторите попытку.';
			} finally {
				window.clearTimeout( deadline );
			}
		}

		function activityItem( item, reply ) {
			const row = element( 'li', 'mc-reader__activity-item' );
			const head = element( 'p', 'mc-reader__activity-meta' );
			if ( reply ) head.append( element( 'b', '', item.author.name ), ' ответил(а) · ' );
			const link = element( 'a', '', `«${ item.title }»` );
			link.href = `${ item.path }#reader-comments`;
			head.append( reply ? '' : 'в ', link, ` · ${ savedDate( item.createdAt ) }` );
			row.append( head, element( 'p', 'mc-reader__activity-body', item.body ) );
			if ( ! reply ) {
				const facts = [ item.status === 'pending' ? 'на проверке' : '', item.reactions ? `реакций: ${ item.reactions }` : '', item.replies ? `ответов: ${ item.replies }` : '' ].filter( Boolean );
				if ( facts.length ) row.append( element( 'p', 'mc-reader__activity-facts', facts.join( ' · ' ) ) );
			}
			return row;
		}

		function validActivity( item, reply ) {
			return item && favoriteId.test( item.id || '' ) && Number.isSafeInteger( item.postId ) && typeof item.body === 'string' && item.body.length <= 1000
				&& typeof item.title === 'string' && item.title.length <= 1000 && allowedArticlePath( item.path ) && Number.isSafeInteger( item.createdAt )
				&& ( reply ? typeof item.author?.name === 'string' && item.author.name.length <= 160 : Number.isSafeInteger( item.reactions ) && Number.isSafeInteger( item.replies ) );
		}

		// Optional: older Reader releases answer 404 and the account keeps only bookmarks.
		async function loadActivity() {
			if ( activityLoaded || activityController || ! sessionActive ) return;
			const ticket = generation, requestController = new AbortController();
			const isCurrent = () => activityController === requestController && ticket === generation && sessionActive;
			activityController = requestController;
			const deadline = window.setTimeout( () => requestController.abort(), requestTimeoutMs );
			try {
				const result = await readAccount( '/reader-api/v1/community/activity', {
					signal: requestController.signal, isCurrent, maxLength: 131072,
				} );
				if ( ! result?.response.ok || ! isCurrent() ) return;
				const { data } = result;
				const mine = Array.isArray( data?.comments ) ? data.comments.filter( item => validActivity( item, false ) ) : null;
				const replies = Array.isArray( data?.replies ) ? data.replies.filter( item => validActivity( item, true ) ) : null;
				if ( ! mine || ! replies || ! Number.isSafeInteger( data.totals?.comments ) || ! Number.isSafeInteger( data.totals?.reactions ) ) return;
				activityLoaded = true;
				for ( const [ name, items, reply ] of [ [ 'replies', replies, true ], [ 'mine', mine, false ] ] ) {
					$( `[data-reader-${ name }]` )?.replaceChildren( ...items.map( item => activityItem( item, reply ) ) );
					if ( $( `[data-reader-${ name }-block]` ) ) $( `[data-reader-${ name }-block]` ).hidden = ! items.length;
				}
				if ( activityStatus ) activityStatus.textContent = mine.length ? '' : 'Вы ещё не писали комментариев. Откройте любую статью и начните обсуждение — ответы на ваши комментарии появятся здесь.';
				setCount( 'comments', data.totals.comments );
				setCount( 'reactions', data.totals.reactions );
				tabs[ 1 ]?.removeAttribute( 'hidden' );
				if ( stats ) stats.hidden = false;
				// No stored read state: a reply from the last three days counts as new.
				if ( newReplies ) newReplies.hidden = ! replies.some( item => item.createdAt > Date.now() - 3 * 864e5 );
			} catch ( error ) { /* Bookmarks remain usable without community activity. */ }
			finally {
				window.clearTimeout( deadline );
				if ( activityController === requestController ) activityController = null;
			}
		}

		async function refreshAdministrator() {
			clearAdministrator();
			if ( ! administrator || ! paid || ! sessionActive ) return;
			const ticket = generation, token = currentCsrfToken;
			const permissionRequest = new AbortController();
			const isCurrent = () => permissionsController === permissionRequest && ticket === generation && token === currentCsrfToken && sessionActive;
			permissionsController = permissionRequest;
			const deadline = window.setTimeout( () => permissionRequest.abort(), requestTimeoutMs );
			try {
				const result = await readAccount( '/reader-api/v1/community/me', {
					signal: permissionRequest.signal, isCurrent, maxLength: 1024,
				} );
				if ( ! result?.response.ok || ! isCurrent() ) return;
				const { data } = result;
				if ( ( data?.canModerateComments !== true && data?.canModerateComments !== false )
					|| ( data?.paidSubscriber !== true && data?.paidSubscriber !== false ) ) return;
				administrator.hidden = data.canModerateComments !== true;
				paid.hidden = data.paidSubscriber !== true;
			} catch ( error ) { /* An unavailable role lookup never confers administrator UI. */ }
			finally { window.clearTimeout( deadline ); }
		}

		function clearPrivate() {
			clearAdministrator();
			clearFavorites();
			identity.replaceChildren();
			identity.hidden = true;
			actions.replaceChildren();
			email.clear();
			if ( guestPanel ) guestPanel.hidden = true;
			accountActions.replaceChildren();
			accountMenu.open = false;
			accountMenu.hidden = true;
			profileEditor?.clear();
			currentCsrfToken = '';
			sessionActive = false;
		}

		function link( label, className ) {
			const node = document.createElement( 'a' );
			node.className = className;
			node.textContent = label;
			return node;
		}

		function actionButton( label, className ) {
			const node = document.createElement( 'button' );
			node.type = 'button';
			node.className = className;
			node.textContent = label;
			return node;
		}

		// Failed or expired logins return here as ?login=failed (origin nginx).
		function takeLoginFailure() {
			const url = new URL( window.location.href );
			if ( url.searchParams.get( 'login' ) !== 'failed' ) return false;
			url.searchParams.delete( 'login' );
			window.history.replaceState( window.history.state, '', url.pathname + url.search + url.hash );
			return true;
		}

		function guest( message ) {
			clearPrivate();
			window.hsManacostReaderHint?.( false );
			if ( guestPanel ) guestPanel.hidden = false;
			checking( false );
			status.textContent = loginFailed
				? 'Не получилось завершить вход через HearthPulse. Попробуйте ещё раз.'
				: message;
			loginFailed = false;
			email.show();
		}

		function showRetry( message, retryAction = refresh, label = 'Повторить' ) {
			clearPrivate();
			checking( false );
			status.textContent = message;
			const retry = actionButton( label, 'mc-reader__button mc-reader__button--secondary mc-ui-button mc-ui-button--secondary' );
			retry.addEventListener( 'click', retryAction );
			actions.append( retry );
		}

		function showPreservedRetry( message ) {
			checking( false );
			status.textContent = message;
			if ( actions.querySelector( '[data-reader-refresh-session]' ) ) return;
			const retry = actionButton( 'Обновить вход', 'mc-reader__button mc-reader__button--secondary mc-ui-button mc-ui-button--secondary' );
			retry.dataset.readerRefreshSession = '';
			retry.addEventListener( 'click', () => refresh( { preserveDraft: true } ) );
			actions.append( retry );
		}

		function authenticated( data, refreshOptions = {} ) {
			if ( ! data || ! data.user || typeof data.user.displayName !== 'string' || typeof data.csrfToken !== 'string' || ! data.csrfToken || ! data.profile ) throw new Error( 'invalid_profile' );
			email.discard();
			const wasActive = sessionActive;
			const nextFavoritesOwnerId = typeof data.profile.id === 'string' ? data.profile.id : '';
			if ( ! wasActive ) clearPrivate();
			else if ( favoritesOwnerId !== nextFavoritesOwnerId ) clearFavorites();
			profileEditor.applySession( data.profile, data.csrfToken, {
				preserveDraft: wasActive && refreshOptions.preserveDraft,
				acceptVersion: refreshOptions.acceptVersion,
			} );
			loginFailed = false;
			favoritesOwnerId = nextFavoritesOwnerId;
			currentCsrfToken = data.csrfToken;
			// Every profile is public at /user/<number>/ from the first sign-in.
			const publicNumber = Number.isSafeInteger( data.profile.number ) && data.profile.number > 0 ? data.profile.number : 0;
			const numberMark = $( '[data-reader-public-number]' );
			if ( numberMark ) {
				numberMark.textContent = publicNumber ? `ID ${ publicNumber }` : '';
				numberMark.hidden = ! publicNumber;
				if ( publicNumber ) numberMark.href = `/user/${ publicNumber }/`;
				else numberMark.removeAttribute( 'href' );
			}
			identity.hidden = false;
			actions.replaceChildren();
			accountActions.replaceChildren();
			checking( false );
			status.textContent = '';
			accountMenu.hidden = false;
			const profileHref = allowedProfileUrl( data.profileUrl );
			if ( profileHref ) {
				const profile = link( 'Профиль HearthPulse', 'mc-reader__button mc-reader__button--secondary mc-ui-button mc-ui-button--secondary' );
				profile.href = profileHref;
				profile.target = '_blank';
				profile.rel = 'noopener';
				accountActions.append( profile );
			}
			const logout = actionButton( 'Выйти', 'mc-reader__button mc-reader__button--quiet mc-ui-button mc-ui-button--text' );
			logout.addEventListener( 'click', () => logoutRequest( currentCsrfToken ) );
			accountActions.append( logout );
			sessionActive = true;
			favoritesConfirmed = true;
			if ( profileOverview && ! profileOverview.hidden ) revealFavorites();
			void refreshAdministrator();
		}

		function current( requestController, requestGeneration ) {
			return controller === requestController && generation === requestGeneration && ! requestController.signal.aborted;
		}

		async function logoutRequest( csrfToken ) {
			logoutInFlight = true;
			window.hsManacostReaderBootstrap?.invalidate?.( 'logout' );
			const requestLogoutGeneration = ++logoutGeneration;
			generation += 1;
			if ( controller ) controller.abort();
			controller = null;
			clearPrivate();
			checking( false );
			status.textContent = 'Выходим…';
			logoutController = new AbortController();
			const deadline = window.setTimeout( () => logoutController.abort(), requestTimeoutMs );
			try {
				const response = await fetch( logoutEndpoint, { method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: logoutController.signal, headers: { 'Content-Type': 'application/json', 'X-Reader-CSRF': text( csrfToken ) }, body: '{}' } );
				if ( response.status !== 204 ) throw new Error( 'logout_failed' );
				if ( logoutGeneration !== requestLogoutGeneration ) return;
				guest( 'Вы вышли из кабинета.' );
			} catch ( error ) {
				if ( logoutGeneration === requestLogoutGeneration ) showRetry( 'Не удалось выйти. Повторите попытку.', () => logoutRequest( csrfToken ) );
			} finally {
				window.clearTimeout( deadline );
				if ( logoutGeneration === requestLogoutGeneration ) {
					logoutController = null;
					logoutInFlight = false;
				}
			}
		}

		function identityRetry( preservePrivate, timeout = false ) {
			if ( preservePrivate ) {
				// Keep the draft and outstanding removals for the same owner, but
				// discard the private lists and counts until identity is confirmed.
				clearAccountLists();
				showPreservedRetry( 'Не удалось обновить вход. Изменения в форме сохранены.' );
			} else {
				showRetry( timeout ? 'Проверка входа заняла слишком много времени. Повторите попытку.' : 'Не удалось проверить вход. Повторите попытку.' );
			}
		}

		async function refresh( refreshOptions = {} ) {
			if ( logoutInFlight ) return;
			recoveringProfile = Boolean( refreshOptions.recoverProfile );
			favoritesConfirmed = false;
			// A pending read belongs to the old generation. Keep completed activity for the same owner.
			cancelActivityLoad();
			clearAdministrator();
			if ( controller ) controller.abort();
			const requestController = new AbortController();
			const requestGeneration = ++generation;
			controller = requestController;
			const preservePrivate = sessionActive || profileEditor.isDirty();
			if ( ! preservePrivate ) {
				checking( true );
				status.textContent = 'Проверяем вход…';
				clearPrivate();
			}
			const deadline = window.setTimeout( () => {
				if ( current( requestController, requestGeneration ) ) {
					requestController.abort();
					identityRetry( preservePrivate, true );
				}
			}, requestTimeoutMs );
			try {
				const { response, data } = await ( window.hsManacostReaderBootstrap?.( ! refreshOptions.initial ) ??
					fetch( meEndpoint, { credentials: 'same-origin', cache: 'no-store', signal: requestController.signal, headers: { Accept: 'application/json' } } )
						.then( async response => ( { response, data: await response.json().catch( () => ( {} ) ) } ) ) );
				if ( ! current( requestController, requestGeneration ) ) return;
				if ( response.status === 200 ) authenticated( data, { ...refreshOptions, preserveDraft: preservePrivate } );
				else if ( response.status === 401 ) guest( 'Один аккаунт для Manacost и HearthPulse' );
				else if ( response.status === 503 || response.status === 429 ) identityRetry( preservePrivate );
				else throw new Error( 'identity_failed' );
			} catch ( error ) {
				if ( error.name !== 'AbortError' && current( requestController, requestGeneration ) ) {
					if ( error.message === 'invalid_profile' ) showRetry( 'Сервис вернул некорректные данные профиля. Повторите попытку.' );
					else identityRetry( preservePrivate, error.name === 'TimeoutError' );
				}
			} finally {
				window.clearTimeout( deadline );
			}
		}

		profileEditor = window.hsManacostReaderProfileEditor.create( root, {
			profileEndpoint,
			avatarEndpoint,
			onRefresh: ( options ) => refresh( { ...options, silent: true } ),
			onMutationStart: () => {
				window.hsManacostReaderBootstrap?.invalidate?.( 'profile_mutation' );
				cancelActivityLoad();
				permissionsController?.abort();
				generation += 1;
				if ( controller ) controller.abort();
				controller = null;
			},
			onUnauthorized: () => {
				generation += 1;
				if ( controller ) controller.abort();
				controller = null;
				guest( 'Сессия завершена. Войдите через HearthPulse снова.' );
			},
		} );
		root.querySelector( '[data-reader-open-editor]' )?.addEventListener( 'click', () => {
			cancelDeferredFavoritesLoad();
			if ( favoritesPanel ) favoritesPanel.hidden = true;
		} );
		root.querySelector( '[data-reader-cancel-editor]' )?.addEventListener( 'click', () => {
			// A profile mutation may have interrupted a pending session check.
			if ( sessionActive && ! favoritesConfirmed && ! controller ) void refresh( { preserveDraft: true } );
			else if ( sessionActive ) revealFavorites();
		} );
		favoritesMore?.addEventListener( 'click', () => { void loadFavorites(); } );
		search?.addEventListener( 'input', renderFavorites );
		for ( const tab of tabs ) {
			tab.addEventListener( 'click', () => selectTab( tab.dataset.readerTab ) );
			tab.addEventListener( 'keydown', event => {
				const visible = tabs.filter( item => ! item.hidden ), index = visible.indexOf( tab );
				const next = { ArrowRight: 1, ArrowLeft: -1 }[ event.key ];
				if ( ! next || visible.length < 2 ) return;
				event.preventDefault();
				selectTab( visible[ ( index + next + visible.length ) % visible.length ].dataset.readerTab, true );
			} );
		}
		accountMenu.addEventListener( 'keydown', ( event ) => {
			if ( 'Escape' !== event.key || ! accountMenu.open ) return;
			event.preventDefault();
			accountMenu.open = false;
			accountMenu.querySelector( 'summary' ).focus();
		} );
		const refreshIfActive = () => { if ( ! logoutInFlight && ! profileEditor.isBusy() && ! email.active() ) refresh( { preserveDraft: true, silent: true } ); };
		// BFCache-only pageshow.
		window.addEventListener( 'pageshow', event => { if ( event.persisted ) refreshIfActive(); } );
		window.addEventListener( 'focus', refreshIfActive );
		window.addEventListener( 'pagehide', () => {
			generation += 1;
			if ( controller ) controller.abort();
			logoutGeneration += 1;
			if ( logoutController ) logoutController.abort();
			logoutController = null;
			logoutInFlight = false;
			clearPrivate();
			checking( true );
			status.textContent = 'Проверяем вход…';
		} );
		refresh( { initial: true } );
	}

	document.querySelectorAll( '[data-mc-reader-root]' ).forEach( init );
}() );
