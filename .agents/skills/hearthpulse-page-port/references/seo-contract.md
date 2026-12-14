# SEO-контракт перенесённой страницы

Общая политика хостов — в `wordpress-seo-editorial` (`references/host-policy.md`). Здесь — что обязательно для каждой новой страницы.

## Метаданные

- **Title** 30–65 символов: запрос игрока + уточнение + `| Манакост`. Месяц/год — только если страница действительно обновляется (тогда собирать из даты снимка, не хардкодить). Пример: «Мета Hearthstone: лучшие колоды и винрейты, декабрь 2026 | Манакост».
- **Description** 70–170 символов, конкретно: что сравнивается, какие фильтры, как часто обновляется. Без обещаний, которых нет на странице.
- **H1** ровно один, совпадает по смыслу с title без бренда.
- **Canonical** всегда `https://hs-manacost.ru<PATH>` (и на зеркале `.com`). Параметры фильтров не создают собственных canonical.
- **Robots**: основная страница с данными — `index, follow, max-image-preview:large`; пустой снимок, выключатель, страницы фильтров (`?format=`, `?class=`, сортировки) — `noindex, follow`; `.com` — `noindex, follow` (делает `manacost-domain-mirror.php`); staging — `noindex, nofollow, noarchive`.
- Фильтры нужно задавать для **обоих** SEO-плагинов: IndexPilot (`indexpilot_title`, `indexpilot_description`, `indexpilot_canonical`, `indexpilot_schema_graph`, `indexpilot_robots`) на production и AIOSEO (`aioseo_*`) на staging, плюс `pre_get_document_title` и `wp_robots` (после 999). IndexPilot считает виртуальную страницу главной: OG/Twitter поправить в буфере `wp_head`, как `hs-assemble/seo.php`.
- **OG-картинка** 1200×630 или баннер раздела из `hs-expansions/band/*-1400.webp`; `og:url` = canonical.

## Структурированные данные

Только то, что видно на странице:

- `BreadcrumbList`: Главная → раздел меню → страница (относительные пути в видимых крошках, абсолютные `.ru` в схеме).
- `CollectionPage` + `ItemList` для списков (колоды, архетипы, герои, карты) — элементы первого экрана, без ссылок на noindex-фильтры.
- Детальная страница карты/героя: `WebPage` + `about` с названием; без `Product`, `Review`, `AggregateRating`, `FAQPage` без видимых вопросов.
- `dateModified` = дата снимка данных.

## Контент для поиска

- Вводный абзац 40–80 слов под H1: что показывает страница, для какого формата, как обновляется. Пишется заново.
- Подписи к таблицам и графикам, пояснения терминов (винрейт, выборка, ранг) — кратко, по-русски.
- Внутренние ссылки: на соседние разделы (мета ↔ архетипы ↔ колоды ↔ матчапы), на гайды по архетипам из рубрик сайта, с детальных страниц — обратно в список. Ссылки на HearthPulse запрещены.
- Детальные страницы получают уникальные title/description из данных (название карты/архетипа, класс, формат) и попадают в свой sitemap только при наличии данных.

## Проверка

- `scripts/audit_port_page.py` на `.ru` (`--host primary`), `.com` (`--host mirror`) и staging (`--host staging`).
- `python3 .agents/skills/wordpress-seo-editorial/scripts/audit_seo_hosts.py --target primary=… --target mirror=…`.
- После выпуска: страница в sitemap (если детальная — в своём), `url_to_postid` на production, ответ 200 из Москвы и Новосибирска.
