/** Settings tab "Оформление": tabs, choices, phrases around the portrait, card search and the random look. */
(() => {
  'use strict';
  const look = window.hsManacostProfileLook;
  const maxCards = 3;

  function create(panel, { choose }) {
    const $ = selector => panel.querySelector(selector), $$ = selector => [...panel.querySelectorAll(selector)];
    const tabs = $$('[data-reader-look-tab]'), later = $$('[data-reader-look-later]');
    const choices = look.kinds.flatMap(kind => $$(`[data-reader-${kind}]`).map(node => ({ node, kind, key: node.getAttribute(`data-reader-${kind}`) || null })));
    const subscriberNicks = new Set($$('[data-reader-subscriber-nicks] [data-reader-nick]'));
    const samples = $$('[data-reader-nick-sample]'), defaultCover = $('[data-reader-default-cover]'), emotesFrame = $('[data-reader-emotes-frame]');
    const search = $('[data-reader-card-search]'), cardsStatus = $('[data-reader-cards-status]');
    const chosenList = $('[data-reader-cards-chosen]'), foundList = $('[data-reader-cards-found]');
    // `gone` are chosen cards that the library does not have any more: they hold no place.
    const cards = new Map(), gone = new Set(), settled = id => cards.has(id) || gone.has(id);
    let shown = look.read(null), found = [], searchTimer = 0, searchRequest = null, searched = null, subscriber = null;

    function selectTab(name, focus = false) {
      for (const tab of tabs) {
        const on = tab.dataset.readerLookTab === name;
        tab.setAttribute('aria-selected', String(on)); tab.tabIndex = on ? 0 : -1;
        $(`[data-reader-look-panel="${tab.dataset.readerLookTab}"]`).hidden = !on;
        if (on && focus) tab.focus();
      }
      if (name === 'cards' && searched === null) void find('');
    }

    function cardButton(card) {
      const item = document.createElement('li'), button = document.createElement('button');
      button.type = 'button'; button.className = 'mc-reader__card'; button.dataset.readerCard = card.id; button.title = card.name;
      button.append(look.cardImage(card)); item.append(button); return item;
    }

    function drawCards() {
      const focused = document.activeElement?.closest?.('[data-reader-card]');
      const inChosen = focused && chosenList.contains(focused);
      const at = inChosen ? [...chosenList.children].indexOf(focused.parentElement) : -1;
      const own = shown.cards.filter(id => cards.has(id));
      // Three places from the start: a pick never moves the cards below.
      chosenList.replaceChildren(...Array.from({ length: maxCards }, (_, index) => own[index] ? cardButton(cards.get(own[index])) : document.createElement('li')));
      for (const button of $$('[data-reader-card]')) button.setAttribute('aria-pressed', String(shown.cards.includes(button.dataset.readerCard)));
      // A card taken off its row leaves the keyboard on the next one, or on the search.
      if (inChosen) (chosenList.children[Math.max(0, Math.min(at, own.length - 1))].firstElementChild || search).focus({ preventScroll: true });
    }

    async function find(text) {
      searchRequest?.abort(); const request = new AbortController(); searchRequest = request; searched = text;
      const deadline = setTimeout(() => request.abort('timeout'), 7000);
      try {
        const missing = shown.cards.filter(id => !settled(id));
        const [answer, own] = await Promise.all([look.findCards(text ? { q: text } : {}, request.signal), missing.length ? look.findCards({ ids: missing.join(',') }, request.signal) : []]);
        for (const card of [...answer, ...own]) { cards.set(card.id, card); gone.delete(card.id); }
        // A library without a single card is being imported, and says nothing about these.
        if (answer.length || own.length) for (const id of missing) if (!cards.has(id)) gone.add(id);
        found = answer; foundList.replaceChildren(...found.map(cardButton));
        cardsStatus.textContent = found.length ? '' : 'Таких карт нет.';
        drawCards();
      } catch {
        if (searchRequest !== request) return;
        // The next opening of the tab or the next letter tries again.
        searched = null; cardsStatus.textContent = 'Не удалось загрузить карты. Попробуйте ещё раз.';
      } finally { clearTimeout(deadline); }
    }

    function toggleCard(id) {
      const own = shown.cards.filter(card => !gone.has(card));
      if (own.includes(id)) { cardsStatus.textContent = ''; choose({ cards: own.filter(card => card !== id) }); return; }
      if (own.length >= maxCards) { cardsStatus.textContent = 'Уже выбраны три карты. Уберите одну, чтобы добавить эту.'; return; }
      cardsStatus.textContent = ''; choose({ cards: [...own, id] });
    }

    function random() {
      const next = {};
      for (const kind of look.kinds) {
        const open = choices.filter(choice => choice.kind === kind && choice.key && !choice.node.disabled);
        next[kind] = open[Math.floor(Math.random() * open.length)].key;
      }
      choose(next);
    }

    for (const tab of tabs) {
      tab.addEventListener('click', () => selectTab(tab.dataset.readerLookTab));
      tab.addEventListener('keydown', event => {
        const open = tabs.filter(other => !other.hidden), at = open.indexOf(tab);
        const next = { ArrowRight: (at + 1) % open.length, ArrowLeft: (at - 1 + open.length) % open.length, Home: 0, End: open.length - 1 }[event.key];
        if (next === undefined) return;
        event.preventDefault(); selectTab(open[next].dataset.readerLookTab, true);
      });
    }
    for (const { node, kind, key } of choices) node.addEventListener('click', () => choose({ [kind]: key }));
    for (const sample of $$('[data-reader-effect-sample]')) look.effect(sample, sample.dataset.readerEffectSample, 9);
    panel.addEventListener('click', event => {
      const card = event.target.closest('[data-reader-card]');
      if (card) toggleCard(card.dataset.readerCard);
    });
    search.addEventListener('input', () => {
      clearTimeout(searchTimer);
      const text = search.value.trim();
      if (text.length === 1) return;
      searchTimer = setTimeout(() => { if (text !== searched) void find(text); }, 300);
    });
    // Enter would send the text form around the picker.
    search.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); clearTimeout(searchTimer); void find(search.value.trim()); } });
    $('[data-reader-random]').addEventListener('click', random);

    return {
      /** Subscriber name styles open only after the service confirmed the right. */
      setSubscriber(value) {
        subscriber = value;
        for (const node of subscriberNicks) node.disabled = subscriber !== true;
      },
      render(next, { name, favoriteClass, complete }) {
        const cardsChanged = next.cards.join() !== shown.cards.join();
        shown = next;
        for (const node of later) node.hidden = !complete;
        for (const { node, kind, key } of choices) node.setAttribute('aria-pressed', String((next[kind] || null) === key));
        for (const sample of samples) if (sample.textContent !== name) sample.textContent = name;
        defaultCover.src = look.coverUrl(null, favoriteClass); defaultCover.hidden = false;
        const frame = look.frameUrl(next.frame);
        emotesFrame.hidden = !frame;
        if (!frame) emotesFrame.removeAttribute('src'); else if (emotesFrame.getAttribute('src') !== frame) emotesFrame.src = frame;
        if (cardsChanged && searched !== null) { if (next.cards.every(settled)) drawCards(); else void find(searched); }
      },
      clear() {
        searchRequest?.abort(); clearTimeout(searchTimer); searched = null; found = []; cards.clear(); gone.clear(); search.value = ''; cardsStatus.textContent = '';
        chosenList.replaceChildren(); foundList.replaceChildren();
        shown = look.read(null); for (const sample of samples) sample.textContent = '';
        this.setSubscriber(null); selectTab('cover');
      },
    };
  }
  window.hsManacostProfilePicker = { create };
})();
