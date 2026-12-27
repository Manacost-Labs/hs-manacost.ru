(() => {
  'use strict';
  const root = document.querySelector('[data-mc-public-profile]');
  // /user/<number>/ is the public address; ?reader=<uuid> links from older pages move there.
  const number = /^[1-9][0-9]{0,9}$/.test(root?.dataset.readerNumber || '') ? root.dataset.readerNumber : '';
  const id = number || root?.dataset.readerId;
  if (!root || (!number && !/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(id))) return;
  const defaultAvatar = /^\/wp-content\/mu-plugins\/hs-manacost-reader\/default-avatar\.webp\?ver=[a-f0-9]{12}$/i.test(root.dataset.defaultAvatarUrl || '') ? root.dataset.defaultAvatarUrl : null;
  const $ = selector => root.querySelector(selector);
  const status = $('[data-public-profile-status]'), content = $('[data-public-profile-content]');
  const image = $('[data-public-profile-avatar]');
  const placeholder = $('[data-public-profile-placeholder]');
  const classRow = $('[data-public-profile-class-row]');
  const classCrest = $('[data-public-profile-class-crest]');
  const classIconBase = root.dataset.classIconBase || '';
  const socials = $('[data-public-profile-socials]');
  const socialLinks = [
    { node: $('[data-public-profile-twitch]'), service: 'twitch' },
    { node: $('[data-public-profile-youtube]'), service: 'youtube' },
  ];
  const classes = { 'death-knight': 'Рыцарь смерти', 'demon-hunter': 'Охотник на демонов', druid: 'Друид', hunter: 'Охотник', mage: 'Маг', paladin: 'Паладин', priest: 'Жрец', rogue: 'Разбойник', shaman: 'Шаман', warlock: 'Чернокнижник', warrior: 'Воин' };
  const feed = $('[data-public-profile-feed]'), recentList = $('[data-public-profile-recent]');
  const feedEmpty = $('[data-public-profile-feed-empty]'), countLabel = $('[data-public-profile-comments-label]');
  const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
  // Russian plural: 1 комментарий, 2 комментария, 5 комментариев.
  const plural = (n, forms) => forms[n % 10 === 1 && n % 100 !== 11 ? 0 : n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 10 || n % 100 >= 20) ? 1 : 2];
  const counted = (n, forms) => `${n} ${plural(n, forms)}`;
  // A same-origin article path; WordPress may percent-encode Cyrillic slugs.
  function articlePath(value) {
    if (typeof value !== 'string' || value.length > 2000 || !/^\/(?!\/)[a-z0-9._~!$&'()*+,;=:@%/-]+$/i.test(value)
      || /%2f/i.test(value)) return null;
    try {
      const decoded = decodeURIComponent(value);
      if (/[\\\s?#%\u0000-\u001f\u007f-\u009f\u180e]/.test(decoded) || /\/\.{1,2}(?:\/|$)/.test(decoded)
        || /^\/(?:wp-|reader-|account(?:\/|$))/i.test(decoded)) return null;
      const url = new URL(value, location.origin);
      return url.origin === location.origin && url.pathname === value ? value : null;
    } catch { return null; }
  }
  function shortDate(createdAt) {
    const date = new Date(createdAt);
    if (Number.isNaN(date.getTime())) return '';
    const sameYear = date.getFullYear() === new Date().getFullYear();
    return date.toLocaleDateString('ru-RU', sameYear ? { day: 'numeric', month: 'long' } : { day: 'numeric', month: 'long', year: 'numeric' }).replace(/\s*г\.$/, '');
  }
  const validRecent = item => item && uuid.test(item.id || '') && Number.isSafeInteger(item.postId) && item.postId > 0
    && typeof item.reply === 'boolean' && typeof item.body === 'string' && item.body.length > 0 && Array.from(item.body).length <= 1000
    && typeof item.title === 'string' && item.title.length > 0 && item.title.length <= 1000 && articlePath(item.path) !== null
    && Number.isSafeInteger(item.createdAt) && Number.isSafeInteger(item.reactions) && item.reactions >= 0
    && Number.isSafeInteger(item.replies) && item.replies >= 0;
  function recentItem(item) {
    const node = (tag, className, text) => { const element = document.createElement(tag); if (className) element.className = className; if (text !== undefined) element.textContent = text; return element; };
    const row = node('li', 'mc-public-profile__post');
    const meta = node('p', 'mc-public-profile__post-meta');
    const link = node('a', '', item.title); link.href = `${item.path}#reader-comments`;
    const time = node('time', '', shortDate(item.createdAt)); time.dateTime = new Date(item.createdAt).toISOString();
    meta.append(item.reply ? 'Ответ в статье ' : 'В статье ', link, ' · ', time);
    row.append(meta, node('p', 'mc-public-profile__post-body', item.body));
    const facts = [item.reactions ? counted(item.reactions, ['реакция', 'реакции', 'реакций']) : '', item.replies ? counted(item.replies, ['ответ', 'ответа', 'ответов']) : ''].filter(Boolean);
    if (facts.length) row.append(node('p', 'mc-public-profile__post-facts', facts.join(' · ')));
    return row;
  }
  let controller = null, generation = 0;
  const initials = value => {
    const words = value.trim().split(/\s+/u).filter(Boolean);
    return words.slice(0, 2).map(word => Array.from(word)[0] || '').join('').toLocaleUpperCase('ru-RU') || 'М';
  };
  function safeSocialUrl(value, service) {
    if (value === null || value === undefined) return null;
    if (typeof value !== 'string' || value.length > 200 || /[\u0000-\u001f\u007f]/.test(value)) return null;
    let url; try { url = new URL(value); } catch { return null; }
    if (url.protocol !== 'https:' || url.username || url.password || url.port || url.search || url.hash) return null;
    const host = url.hostname.toLowerCase();
    if (service === 'twitch') {
      if (!/^(?:www\.)?twitch\.tv$/i.test(host)) return null;
      const match = url.pathname.match(/^\/([a-z0-9_]{4,25})\/?$/i);
      return match ? `https://www.twitch.tv/${match[1].toLowerCase()}` : null;
    }
    if (!/^(?:www\.|m\.)?youtube\.com$/i.test(host)) return null;
    const handle = url.pathname.match(/^\/@([a-z0-9_.-]{3,30})$/i);
    if (handle) return `https://www.youtube.com/@${handle[1]}`;
    const channel = url.pathname.match(/^\/channel\/(UC[a-z0-9_-]{22})$/i);
    return channel ? `https://www.youtube.com/channel/${channel[1]}` : null;
  }
  function clear() {
    content.hidden = true; image.hidden = true; image.removeAttribute('src');
    placeholder.textContent = 'М'; placeholder.hidden = false;
    classRow.hidden = true; classCrest.hidden = true; classCrest.removeAttribute('src'); classCrest.alt = '';
    content.dataset.class = ''; content.style.removeProperty('--mc-reader-crest');
    for (const selector of ['[data-public-profile-name]', '[data-public-profile-bio]', '[data-public-profile-class]']) $(selector).textContent = '';
    $('[data-public-profile-paid]').hidden = true;
    $('[data-public-profile-administrator]').hidden = true;
    const numberNode = $('[data-public-profile-number]'), comments = $('[data-public-profile-comments]');
    if (numberNode) numberNode.textContent = '';
    if (comments) comments.textContent = '0';
    socials.hidden = true;
    if (feed) { feed.hidden = true; recentList.replaceChildren(); feedEmpty.hidden = true; }
    if (countLabel) countLabel.textContent = 'комментариев';
    for (const social of socialLinks) { social.node.hidden = true; social.node.removeAttribute('href'); }
  }
  async function load() {
    controller?.abort(); const ticket = ++generation;
    const request = new AbortController(); controller = request;
    const deadline = setTimeout(() => request.abort(), 7000);
    clear(); status.textContent = 'Загружаем профиль…';
    try {
      const response = await fetch(`/reader-api/v1/readers/${id}`, { credentials: 'same-origin', cache: 'no-store', signal: request.signal });
      const data = await response.json(); if (ticket !== generation) return;
      if (response.status === 503) throw new Error('unavailable');
      const profile = data?.profile;
      if (!number && response.ok && profile?.id === id && /^\/user\/[1-9][0-9]{0,9}\/$/.test(profile.profileUrl || '')) {
        location.replace(profile.profileUrl); return;
      }
      if (!response.ok || (number ? String(profile?.number) !== number || profile.profileUrl !== `/user/${number}/`
        : profile?.id !== id || profile.profileUrl !== `/account/?reader=${id}`)
        || typeof profile.name !== 'string' || profile.name.length > 160 || typeof profile.bio !== 'string'
        || Array.from(profile.bio).length > 280 || typeof profile.paidSubscriber !== 'boolean'
        || (profile.administrator !== undefined && typeof profile.administrator !== 'boolean')) throw new Error('not_found');
      $('[data-public-profile-name]').textContent = profile.name;
      if (number) {
        document.title = `${profile.name} — профиль читателя`;
        const numberNode = $('[data-public-profile-number]'), comments = $('[data-public-profile-comments]');
        if (numberNode) numberNode.textContent = `· ID ${number}`;
        if (comments && Number.isSafeInteger(profile.comments) && profile.comments >= 0) {
          comments.textContent = String(profile.comments);
          if (countLabel) countLabel.textContent = plural(profile.comments, ['комментарий', 'комментария', 'комментариев']);
        }
        // The feed is optional: without it (an editorial outage) the profile still shows.
        if (feed && Array.isArray(data.recent) && data.recent.length <= 20) {
          const items = data.recent.filter(validRecent).slice(0, 10);
          recentList.replaceChildren(...items.map(recentItem));
          feedEmpty.hidden = items.length > 0; feed.hidden = false;
        }
      }
      placeholder.textContent = initials(profile.name);
      $('[data-public-profile-bio]').textContent = profile.bio;
      const className = classes[profile.favoriteClass] || '';
      content.dataset.class = className ? profile.favoriteClass : '';
      $('[data-public-profile-class]').textContent = className;
      classRow.hidden = !className;
      if (className && /^\/wp-content\/mu-plugins\/hs-manacost-reader\/class-icons\/$/.test(classIconBase)) {
        classCrest.src = `${classIconBase}${profile.favoriteClass.replace(/-/g, '')}.png`;
        classCrest.alt = `Эмблема класса ${className}`;
        classCrest.hidden = false;
        content.style.setProperty('--mc-reader-crest', `url("${classCrest.src}")`);
      }

      let socialCount = 0;
      for (const social of socialLinks) {
        const href = safeSocialUrl(profile[`${social.service}Url`], social.service);
        social.node.hidden = !href;
        if (href) { social.node.href = href; socialCount += 1; }
        else social.node.removeAttribute('href');
      }
      socials.hidden = socialCount === 0;
      const avatar = typeof profile.avatarVersion === 'string' && /^[A-Za-z0-9_-]{32}$/.test(profile.avatarVersion)
        && profile.avatarUrl === `/reader-api/v1/readers/${id}/avatar?v=${profile.avatarVersion}` ? profile.avatarUrl : defaultAvatar;
      if (avatar) { image.src = avatar; image.hidden = false; placeholder.hidden = true; }
      $('[data-public-profile-paid]').hidden = profile.paidSubscriber !== true;
      $('[data-public-profile-administrator]').hidden = profile.administrator !== true;
      status.textContent = ''; content.hidden = false;
    } catch (error) {
      if (ticket !== generation) return;
      clear(); status.textContent = error.message === 'unavailable' ? 'Сервис профилей временно недоступен. Повторите попытку позже.' : 'Такого профиля нет: возможно, ссылка устарела или профиль скрыт.';
    } finally { clearTimeout(deadline); if (ticket === generation) controller = null; }
  }
  image.addEventListener('error', () => { image.hidden = true; image.removeAttribute('src'); placeholder.hidden = false; });
  addEventListener('pagehide', () => { generation++; controller?.abort(); clear(); });
  addEventListener('pageshow', event => { if (event.persisted) void load(); });
  void load();
})();
