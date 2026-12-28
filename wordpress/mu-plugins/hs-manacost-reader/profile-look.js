(() => {
  'use strict';
  const base = '/wp-content/mu-plugins/hs-manacost-reader/', classArt = '/wp-content/mu-plugins/hs-manacost-category-archive/art/';
  const safe = value => typeof value === 'string' && /^[a-z]+(?:-[a-z]+)*$/.test(value) && value.length < 32 ? value : null;
  const coverUrl = (cover, favoriteClass) => cover ? `${base}covers/${cover}.webp`
    : favoriteClass ? `${classArt}class-${favoriteClass.replace(/-/g, '')}.webp` : `${classArt}heroes-1676.webp`;
  function show(image, source) {
    if (!source) { image.hidden = true; image.removeAttribute('src'); return; }
    if (image.getAttribute('src') === source) return;
    image.onerror = () => { image.hidden = true; };
    image.src = source; image.hidden = false;
  }
  window.hsManacostProfileLook = {
    safe, coverUrl,
    /** Put a cover and a frame on a profile header; without a choice the favourite class decides the art. */
    apply(hero, { cover = null, frame = null, favoriteClass = null } = {}) {
      hero.classList.toggle('is-wide-art', !cover && !favoriteClass);
      hero.classList.toggle('has-frame', Boolean(frame));
      show(hero.querySelector('[data-profile-art]'), coverUrl(cover, favoriteClass));
      show(hero.querySelector('[data-profile-frame]'), frame && `${base}frames/${frame}.svg`);
    },
    clear(hero) {
      hero.classList.remove('is-wide-art', 'has-frame');
      for (const image of hero.querySelectorAll('[data-profile-art],[data-profile-frame]')) show(image, '');
    },
  };
  // A visitor who never signed in sees the public view at once; the account script may still open the owner's.
  const page = document.querySelector('[data-profile-page]');
  if (page && !document.cookie.split('; ').includes('mc_reader_signed_in=1')) page.dataset.profileView = 'public';
})();
