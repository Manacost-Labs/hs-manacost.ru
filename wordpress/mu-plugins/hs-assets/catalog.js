(() => {
    const page = document.querySelector('main.hs-assets');
    if (!page) return;

    const search = page.querySelector('input[type="search"]');
    const count = page.querySelector('output');
    const cards = page.querySelectorAll('a[download]');
    const sections = page.querySelectorAll('section[id^="hs-assets-"]');

    function filterCatalog() {
        const query = search.value.toLowerCase().trim();
        let matches = 0;
        for (const card of cards) {
            card.hidden = !card.querySelector('strong').textContent.toLowerCase().includes(query);
            if (!card.hidden) matches++;
        }
        for (const section of sections) {
            section.hidden = !section.querySelector('a[download]:not([hidden])');
            page.querySelector('nav a[href="#' + section.id + '"]').hidden = section.hidden;
        }
        count.textContent = matches ? matches + ' из ' + cards.length : 'Ничего не найдено. Измените запрос.';
    }

    search.addEventListener('input', filterCatalog);
    filterCatalog();
    page.querySelector('.hs-assets-search').hidden = false;
})();
