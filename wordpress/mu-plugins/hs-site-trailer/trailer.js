/* Trailer of the site's new features: the window in the corner and the player (trailer.php, state.js). */
(function (w, d) {
	'use strict';

	var trailer = w.hsTrailer;
	if (!trailer) {
		return;
	}

	// The window comes on this many pages, then only the strip is left.
	var PAGES = 5;
	// The silent cut plays this many times and stops, so nothing moves beside the text for long.
	var PLAYS = 3;
	var WAIT = 2500;
	// The page may wait for slow ads much longer.
	var LATEST = 8000;
	// The last seconds only show the logo.
	var END = 50;
	// Start of each part in seconds, its name, and where its button leads.
	var PARTS = [
		[4, 'Аккаунт', 'Завести аккаунт', '/account/'],
		[12, 'Образ', 'Настроить профиль', '/account/'],
		[22, 'Реакции', 'Выбрать статью', '/lenta-sajta-hearthstone/'],
		[26, 'Комментарии', 'Выбрать статью', '/lenta-sajta-hearthstone/'],
		[32, 'Главная', 'Открыть новую главную', '/glavnaya/'],
		[38, 'Карты', 'Открыть библиотеку карт', '/library/'],
		[44, 'Архетипы', 'Открыть архетипы', '/archetypes/']
	];
	var CLOSE = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M19 6.4 17.6 5 12 10.6 6.4 5 5 6.4l5.6 5.6L5 17.6 6.4 19l5.6-5.6 5.6 5.6 1.4-1.4-5.6-5.6z"/></svg>';

	var phone = w.matchMedia('(max-width: 767px) and (orientation: portrait)');
	var low = w.matchMedia('(max-height: 500px) and (orientation: landscape)');
	var still = w.matchMedia('(prefers-reduced-motion: reduce)');
	var signedIn = -1 !== d.cookie.split('; ').indexOf('mc_reader_signed_in=1');
	var root = d.documentElement;
	var styles = null;
	var mini = null;
	var dialog = null;
	var film, parts, go, trouble;
	var part = null;
	var watched = false;

	/** Counts openings and choices in the site's own Plausible; nothing about the reader. */
	function tell(action, detail) {
		if ('function' === typeof w.plausible) {
			w.plausible('trailer', { interactive: false, props: { action: action, detail: detail } });
		}
	}

	/** The stylesheet comes only to readers who see the window or the player. */
	function styled() {
		styles = styles || new Promise(function (resolve, reject) {
			var link = d.createElement('link');
			link.rel = 'stylesheet';
			link.href = trailer.style;
			link.onload = resolve;
			link.onerror = reject;
			d.head.append(link);
		});
		return styles;
	}

	function source(kind) {
		return trailer[kind][phone.matches ? 'tall' : 'wide'];
	}

	function play(video) {
		var started = video.play();
		return started || Promise.resolve();
	}

	function ignore() {}

	/** The button that was pressed is gone: the keyboard goes on from the strip under the menu, whichever is there. */
	function settle() {
		d.querySelectorAll('.hs-trailer-strip__open, .manacost-telegram-news a').forEach(function (link) {
			if (link.getClientRects().length) {
				link.focus({ preventScroll: true });
			}
		});
	}

	/* ---------- Window in the corner ---------- */

	function removeMini() {
		if (mini) {
			mini.remove();
			mini = null;
		}
	}

	function showMini() {
		var pages = Number(trailer.state()) + 1;
		// NaN after 'strip' or 'done', also when another tab made the choice meanwhile. Without storage the pages
		// cannot be counted, and the strip alone invites.
		if (!(pages <= PAGES) || mini || (dialog && dialog.open) || !trailer.save(pages < PAGES ? String(pages) : 'strip')) {
			return;
		}
		var picture = source('loop');
		mini = d.createElement('aside');
		mini.id = 'hs-trailer-mini';
		mini.setAttribute('aria-label', 'Ролик о новинках сайта');
		mini.innerHTML = '<button class="hs-trailer-mini__open" type="button" data-hs-trailer="open" aria-label="Смотреть ролик «Манакост обновился», 55 секунд">'
			+ '<video muted playsinline disablepictureinpicture tabindex="-1" aria-hidden="true"></video>'
			+ '<span class="hs-trailer-mini__title" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M8 5v14l11-7z"/></svg><i></i><i></i></span></button>'
			+ '<button class="hs-trailer-mini__close" type="button" data-hs-trailer="close" aria-label="Закрыть">' + CLOSE + '</button>';
		var video = mini.querySelector('video');
		video.muted = true;
		video.poster = picture.poster;
		if (!still.matches && !(w.navigator.connection && w.navigator.connection.saveData)) {
			var plays = 1;
			video.addEventListener('ended', function () {
				if (plays < PLAYS) {
					plays += 1;
					play(video).catch(ignore);
				}
			});
			video.src = picture.src;
			// Battery saving may forbid it: the picture stays.
			play(video).catch(ignore);
		}
		d.body.append(mini);
	}

	/** The choice made in another tab, or on the page the reader comes back from, holds here too. */
	function agree() {
		if (isNaN(trailer.state())) {
			removeMini();
		}
	}

	/** Not over an open window of the page, on a phone turned on its side, nor on a page nobody looks at yet. */
	function offer() {
		w.setTimeout(function () {
			if (d.hidden || d.prerendering || low.matches || d.querySelector('dialog[open]')) {
				offer();
			} else {
				styled().then(showMini, ignore);
			}
		}, WAIT);
	}

	/* ---------- Player ---------- */

	function build() {
		dialog = d.createElement('dialog');
		dialog.id = 'hs-trailer';
		dialog.setAttribute('aria-label', 'Новинки сайта');
		dialog.innerHTML = '<div class="hs-trailer__stage"><video controls playsinline></video>'
			+ '<div class="hs-trailer__trouble" role="alert" hidden><p>Ролик не загрузился.</p><button type="button" data-hs-trailer="retry">Попробовать ещё раз</button></div></div>'
			+ '<div class="hs-trailer__bar"><div class="hs-trailer__parts" role="group" aria-label="Перейти к новинке"></div><a class="hs-trailer__go"></a></div>'
			+ '<button class="hs-trailer__close" type="button" data-hs-trailer="close" aria-label="Закрыть">' + CLOSE + '</button>';
		film = dialog.querySelector('video');
		go = dialog.querySelector('.hs-trailer__go');
		trouble = dialog.querySelector('.hs-trailer__trouble');
		parts = PARTS.map(function (item, index) {
			var button = d.createElement('button');
			button.type = 'button';
			button.textContent = item[1];
			button.addEventListener('click', function () {
				film.currentTime = item[0];
				play(film).catch(ignore);
				mark(index);
			});
			return button;
		});
		dialog.querySelector('.hs-trailer__parts').append.apply(dialog.querySelector('.hs-trailer__parts'), parts);
		film.addEventListener('timeupdate', follow);
		film.addEventListener('error', function () {
			// Closing the player drops the address, which is no trouble.
			trouble.hidden = !film.getAttribute('src');
		});
		film.addEventListener('playing', function () {
			trouble.hidden = true;
		});
		go.addEventListener('click', function () {
			// The next page belongs to the feature.
			trailer.save('strip');
			tell('go', go.getAttribute('href'));
		});
		dialog.addEventListener('click', function (event) {
			if (event.target === dialog) {
				dialog.close();
			}
		});
		dialog.addEventListener('close', closed);
		d.body.append(dialog);
	}

	/** Marks the part on screen and points the button to it; the opening and the end invite to sign up. */
	function mark(index) {
		if (index === part) {
			return;
		}
		part = index;
		parts.forEach(function (button, at) {
			if (at === index) {
				button.setAttribute('aria-current', 'true');
			} else {
				button.removeAttribute('aria-current');
			}
		});
		var item = PARTS[Math.max(index, 0)];
		go.textContent = signedIn && item === PARTS[0] ? 'Открыть кабинет' : item[2];
		go.href = item[3];
		// The menu switch keeps this choice of the home page (hs-new-home/switch.js).
		if ('/glavnaya/' === item[3]) {
			go.setAttribute('data-hs-home', 'new');
		} else {
			go.removeAttribute('data-hs-home');
		}
	}

	function follow() {
		var time = film.currentTime;
		var index = -1;
		if (time < END) {
			PARTS.forEach(function (item, at) {
				if (time >= item[0]) {
					index = at;
				}
			});
		} else if (!watched) {
			watched = true;
			trailer.save('done');
			tell('watched', '');
		}
		mark(index);
	}

	function start() {
		play(film).catch(function (error) {
			// A browser that allows only silent playback; the reader turns the sound on in the player.
			if ('NotAllowedError' === error.name && !film.muted) {
				film.muted = true;
				play(film).catch(ignore);
			}
		});
	}

	function open(from) {
		var picture = source('film');
		if (!dialog) {
			build();
		}
		removeMini();
		mark(-1);
		trouble.hidden = true;
		film.poster = picture.poster;
		film.src = picture.src;
		// Safari plays sound only when asked right in the tap, before the styles arrive.
		start();
		styled().then(function () {
			if (!dialog.open) {
				// The window may have been waiting for the same styles, the film may have run ahead of the picture.
				removeMini();
				if (film.currentTime > 0.5) {
					film.currentTime = 0;
				}
				dialog.showModal();
				root.classList.add('hs-trailer-open');
				tell('open', from);
			}
		}, function () {
			w.location.assign(picture.src);
		});
	}

	function closed() {
		film.pause();
		film.removeAttribute('src');
		film.load();
		root.classList.remove('hs-trailer-open');
		if (!watched) {
			trailer.save('strip');
		}
		settle();
	}

	/* ---------- Buttons ---------- */

	d.addEventListener('click', function (event) {
		var control = event.target.closest && event.target.closest('[data-hs-trailer]');
		if (!control || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey) {
			return;
		}
		event.preventDefault();
		var inWindow = Boolean(mini && mini.contains(control));
		switch (control.getAttribute('data-hs-trailer')) {
			case 'open':
				open(inWindow ? 'window' : 'strip');
				break;
			case 'close':
				if (inWindow) {
					removeMini();
					trailer.save('strip');
					settle();
					tell('hide', 'window');
				} else {
					dialog.close();
				}
				break;
			case 'hide':
				removeMini();
				trailer.save('done');
				settle();
				tell('hide', 'strip');
				break;
			case 'retry':
				trouble.hidden = true;
				film.load();
				start();
				break;
		}
	});

	w.addEventListener('storage', function (event) {
		// Without a name the whole storage was cleared.
		if (!event.key || trailer.key === event.key) {
			agree();
		}
	});
	w.addEventListener('pageshow', agree);

	if (!trailer.quiet && Number(trailer.state()) < PAGES) {
		var offered = false;
		var begin = function () {
			if (!offered) {
				offered = true;
				offer();
			}
		};
		if ('complete' === d.readyState) {
			begin();
		} else {
			w.addEventListener('load', begin, { once: true });
			w.setTimeout(begin, LATEST);
		}
	}
}(window, document));
