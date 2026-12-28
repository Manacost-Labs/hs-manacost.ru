(() => {
  'use strict';
  const base = '/wp-content/mu-plugins/hs-manacost-reader/', classArt = '/wp-content/mu-plugins/hs-manacost-category-archive/art/';
  // Digest of the frame drawings, the same as in profile-look.php: a test keeps them equal.
  const framesVersion = '9e7dc830';
  const kinds = ['cover', 'frame', 'nick', 'title', 'phrase', 'tone', 'effect'];
  const safe = value => typeof value === 'string' && /^[a-z]+(?:-[a-z]+)*$/.test(value) && value.length < 32 ? value : null;
  const safeCards = value => Array.isArray(value) ? [...new Set(value.filter(id => typeof id === 'string' && /^[A-Za-z0-9_]{2,40}$/.test(id)))].slice(0, 3) : [];
  const coverUrl = (cover, favoriteClass) => cover ? `${base}covers/${cover}.webp`
    : favoriteClass ? `${classArt}class-${favoriteClass.replace(/-/g, '')}.webp` : `${classArt}heroes-1676.webp`;
  const frameUrl = frame => frame ? `${base}frames/${frame}.svg?v=${framesVersion}` : '';
  function show(image, source) {
    if (!source) { image.hidden = true; image.removeAttribute('src'); return; }
    if (image.getAttribute('src') === source) return;
    image.onerror = () => { image.hidden = true; };
    image.src = source; image.hidden = false;
  }
  const mark = (node, name, value) => { if (value) node.setAttribute(name, value); else node.removeAttribute(name); };
  function label(hero, list, key) {
    let labels; try { labels = JSON.parse(hero.dataset[list] || '{}'); } catch { labels = {}; }
    return key && Object.hasOwn(labels, key) ? labels[key] : '';
  }
  function say(node, text) {
    if (node.textContent !== text) node.textContent = text;
    node.hidden = !text;
  }
  const runes = ['ᚠ', 'ᚱ', 'ᛟ', 'ᛉ', 'ᛞ', 'ᚹ'];
  /** A few marks that CSS moves with transform and opacity only. The spread is fixed, so a profile looks the same each time. */
  function effect(node, key, count = 18) {
    if ((node.dataset.effect || '') === (key || '')) return;
    mark(node, 'data-effect', key); node.hidden = !key;
    const part = (index, step) => (index * step) % 1;
    node.replaceChildren(...(key ? Array.from({ length: count }, (_, index) => {
      const item = document.createElement('i'), time = 6 + part(index, 0.618) * 6;
      // Two marks of three stay over the art, away from the text.
      const left = index % 3 ? 45 + part(index, 0.377) * 53 : 2 + part(index, 0.529) * 94;
      item.style.cssText = `--x:${left.toFixed(1)}%;--y:${(6 + part(index, 0.723) * 82).toFixed(1)}%;--s:${(3 + part(index, 0.271) * 3.5).toFixed(1)}px;`
        + `--d:${time.toFixed(1)}s;--w:${(-part(index, 0.841) * time).toFixed(1)}s;--m:${(part(index, 0.467) * 80 - 40).toFixed(0)}px;--g:"${runes[index % runes.length]}"`;
      return item;
    }) : []));
  }
  /** Names and pictures of library cards; an answer without some card means that the library does not have it. */
  async function findCards(query, signal) {
    const response = await fetch(`/wp-json/manacost-reader/v1/favorite-cards?${new URLSearchParams(query)}`, { credentials: 'omit', signal });
    const data = await response.json();
    if (!response.ok || !Array.isArray(data?.items)) throw new Error('cards_unavailable');
    const picture = /^https:\/\/api\.hs-manacost\.ru\/v1\/renders\/\w+\/(?:normal|golden)_(?:256|512)\.webp\?v=[a-f0-9]{12}(?:#frame404)?$/;
    return data.items.filter(card => card && safeCards([card.id]).length && typeof card.name === 'string' && picture.test(card.image) && picture.test(card.full));
  }
  function cardImage(card, alt = card.name) {
    const image = document.createElement('img');
    image.width = 256; image.height = 388; image.loading = 'lazy'; image.decoding = 'async'; image.alt = alt; image.src = card.image;
    return image;
  }
  async function showCards(section, ids) {
    const key = ids.join(',');
    if (!section || (section.dataset.cards || '') === key) return;
    section.dataset.cards = key;
    if (!key) { section.hidden = true; section.querySelector('ul').replaceChildren(); return; }
    // The key stays after a failure too: the header is drawn on every letter of the text form.
    // Empty places keep the page still while the pictures are on their way.
    section.querySelector('ul').replaceChildren(...ids.map(() => document.createElement('li'))); section.hidden = false;
    let cards = [];
    try { cards = await findCards({ ids: key }, AbortSignal.timeout(7000)); } catch { /* The profile is complete without its cards. */ }
    if (section.dataset.cards !== key) return;
    section.querySelector('ul').replaceChildren(...cards.map(card => {
      const item = document.createElement('li'), link = document.createElement('a');
      link.href = card.full; link.dataset.hsLightbox = ''; link.dataset.caption = card.name;
      link.append(cardImage(card)); item.append(link); return item;
    }));
    section.hidden = !cards.length;
  }
  const cardsOf = hero => hero.parentElement.querySelector('[data-profile-cards]');
  window.hsManacostProfileLook = {
    kinds, safe, safeCards, coverUrl, frameUrl, effect, findCards, cardImage,
    /** Any stored or received look with every unknown value dropped. */
    read: value => ({ ...Object.fromEntries(kinds.map(kind => [kind, safe(value?.[kind])])), cards: safeCards(value?.cards) }),
    /** Dress a profile header; without a cover the favourite class decides the art. */
    apply(hero, look = {}) {
      const { cover = null, frame = null, nick = null, title = null, phrase = null, tone = null, favoriteClass = null, cards = [] } = look;
      hero.classList.toggle('is-wide-art', !cover && !favoriteClass);
      hero.classList.toggle('has-frame', Boolean(frame));
      mark(hero, 'data-tone', tone);
      show(hero.querySelector('[data-profile-art]'), coverUrl(cover, favoriteClass));
      const ring = hero.querySelector('[data-profile-frame]');
      show(ring, frameUrl(frame)); mark(ring, 'data-frame', frame);
      mark(hero.querySelector('.mc-profile__name'), 'data-nick', nick);
      say(hero.querySelector('[data-profile-title]'), label(hero, 'titles', title));
      say(hero.querySelector('[data-profile-phrase]'), label(hero, 'phrases', phrase));
      effect(hero.querySelector('[data-profile-effect]'), look.effect);
      void showCards(cardsOf(hero), cards);
    },
    clear(hero) {
      hero.classList.remove('is-wide-art', 'has-frame'); hero.removeAttribute('data-tone');
      for (const image of hero.querySelectorAll('[data-profile-art],[data-profile-frame]')) show(image, '');
      hero.querySelector('.mc-profile__name').removeAttribute('data-nick');
      for (const node of hero.querySelectorAll('[data-profile-title],[data-profile-phrase]')) say(node, '');
      effect(hero.querySelector('[data-profile-effect]'), null);
      void showCards(cardsOf(hero), []);
    },
  };
  // A visitor who never signed in sees the public view at once; the account script may still open the owner's.
  const page = document.querySelector('[data-profile-page]');
  if (page && !document.cookie.split('; ').includes('mc_reader_signed_in=1')) page.dataset.profileView = 'public';
})();
