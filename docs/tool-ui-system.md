# Готовые компоненты сайта Manacost

Реестр того, из чего уже собраны страницы. Новая страница или блок — это данные и компоновка поверх этих компонентов. Свой вариант появляется, когда нужного сценария нет ни в одной строке, и тогда его добавляют сюда.

Поиск по задаче вернёт исходники, состояния, переменные и примеры из [quality-guard.json](../config/quality-guard.json).

```sh
context-economy --project . design-context --config config/quality-guard.json 'переключатель режима фильтры плитки колод'
```

## Страница

| Нужно | Берём | Живой образец |
| --- | --- | --- |
| Страница с данными по своему адресу | Каркас [hs-matchups](../wordpress/mu-plugins/hs-matchups/): `page.php` маршрут и ассеты, `data.php` снимок, `render.php` разметка, `seo.php` метаданные, `sync.php` импорт, `template.php` шапка и подвал темы. Полный список хуков в [чертеже модуля](../.agents/skills/hearthpulse-page-port/references/module-blueprint.md) | `/matchups/`, `/meta/` |
| Виртуальная страница без записи WordPress | Трейт [HS_Virtual_Page_Query](../wordpress/mu-plugins/common-virtual-page/query.php) обрабатывает основной запрос по `QUERY_VAR`. Для фиксированного адреса с необязательным слешем используйте [HS_Virtual_Page_Route](../wordpress/mu-plugins/common-virtual-page/route.php). Составной маршрут сопоставляет сама страница. Для коррекции социальных тегов внутри буфера IndexPilot подключите [HS_Virtual_Page_Head](../wordpress/mu-plugins/common-virtual-page/head.php). Условие запуска и содержимое тегов остаются в `seo.php` страницы | `/matchups/`, `/battleground/games/` |
| Шапка страницы со статистикой | [HS_Section_Masthead::tier_list_head()](../wordpress/mu-plugins/common-virtual-page/masthead.php) принимает заголовок, крошки, изображения по ширине и строки статистики. Дату данных всегда даёт `HS_Section_Masthead::updated()`: «обновлено 28 декабря, 09:00». Второй аргумент `true` пишет «устаревшие данные от …»: это единственная отметка старых данных, отдельной плашки над списком нет. Картинку страницы по ключу отдаёт `head_images()`, предзагрузку `preload()`. Стили подключает `enqueue_style()`, размеры задаёт класс `hs-tool-head` в [tools.css](../wordpress/mu-plugins/hs-soft-nav/tools.css). Шапка стоит перед `<main>`: правила страницы с ID иначе перекрасят её ссылки | Все страницы Арены, `/battleground/heroes/`, `/battleground/timewarp/`, `/library/`, `/standard/assemble/` |
| Ссылки на соседние разделы внизу страницы | [HS_Section_Links::html()](../wordpress/mu-plugins/common-virtual-page/links.php): заголовок и пары «адрес, подпись». `HS_Section_Links::category()` добавляет рубрику, пока она существует. Блок стоит после `<main>`, если у страницы есть свои правила для `nav` | `/meta/`, `/matchups/`, `/battleground/heroes/`, Арена |
| Шапка раздела с артом, крошками и заголовком | Класс разметки наследует `HS_Archetypes_Render_Parts` и вызывает `masthead()`. Стиль ставит `HS_Category_Archive::enqueue_style()`, картинку отдаёт `HS_Category_Archive::art()` по ключу страницы, порядок в [описании картинок](runbooks/page-heads.md) | `/meta/`, `/matchups/`, `/archetypes/` |
| Обычная страница WordPress с текстом в шапке раздела | Запись в закрытом списке [pages.php](../wordpress/mu-plugins/hs-text-pages/pages.php) по адресу страницы: арт, строка под заголовком, факты, ссылки. У старой страницы ещё год, раздел, который её заменил, и `body => clean`: показ без старых цветов, форм, потерянных картинок и ссылок. Текст в базе не меняется | `/o-nas/`, `/jobs/`, `/feedback/`, `/reklama-na-sajte/`, `/pravila-turnira/` |
| Список статей, рубрика, тег, хаб раздела | `HS_Category_Archive_View`, `HS_Category_Archive_Hubs` в [hs-manacost-category-archive](../wordpress/mu-plugins/hs-manacost-category-archive/) | `/category/novosti/`, `/category/polya-srazhenij/` |
| Главная страница | [hs-new-home](../wordpress/mu-plugins/hs-new-home/): обложки, карточки статей, колода дня, панели сезона. Вид утверждён макетом владельца и действует только здесь, порядок в [описании](runbooks/new-home.md) | `/glavnaya/` |
| Шапка статьи на обложке | [mc-cover-hero](../wordpress/mu-plugins/mc-cover-hero/): вид утверждён макетом владельца и действует только в статьях. Выключена, пока владелец не скажет, порядок в [описании](runbooks/cover-hero.md) | Любая статья с `?mc_hero=1`, видит редактор |
| Правая колонка статей, рубрик и поиска | [hs-sidebar](../wordpress/mu-plugins/hs-sidebar/): последние статьи, герои Полей сражений или колода дня, VIP-блок. VIP-блок отдельно: `HS_Sidebar::vip()`, порядок в [описании](runbooks/sidebar.md) | Любая статья, `/lenta-sajta-hearthstone/` |
| Ролик о новинках: полоска вместо Telegram, окно в углу, плеер | [hs-site-trailer](../wordpress/mu-plugins/hs-site-trailer/): временный модуль с датой окончания, порядок в [описании](runbooks/site-trailer.md). Для нового ролика меняют файлы, части и дату здесь, второй плеер не нужен | Любая страница до 13 января 2027 |
| Пункт меню, знак раздела, метка «НОВОЕ» | Одна запись в [tree.php](../wordpress/mu-plugins/hs-manacost-site-header/tree.php), порядок в [описании шапки](runbooks/site-header.md) | Верхнее меню и меню телефона |

«Дополнения» и партии Полей сражений держат собственные копии шапки (`hs-exp-band`, `hs-bgg-head`). Они старше общей. Копировать их не нужно.

## Управление

| Нужно | Берём | Живой образец |
| --- | --- | --- |
| Стандарт, Вольный, Поля сражений | [HS_Tool_Controls::modes](../wordpress/mu-plugins/hs-soft-nav/controls.php). Лента колод использует тот же спрайт и панель для нативных радиокнопок | `/meta/`, `/matchups/`, `/archetypes/`, `/library/` |
| Панель выбора страницы с данными: формат, ранг, поиск, списки, гербы, вид. Одна рамка, все поля одной высоты | [HS_Tool_Controls::bar()](../wordpress/mu-plugins/hs-soft-nav/controls.php): GET-форма `data-hs-soft` отправляется сама при смене списка и по Enter, адрес и история меняются без перезагрузки. Кнопка «Показать» видна только без JavaScript. На телефоне длинные ряды ссылок уступают место спискам: `hs-bar__wide` прячет ряд, `hs-bar__phone` показывает список с тем же выбором, `hs-bar__second` ставит поле во вторую строку. Редкие списки собирает `HS_Tool_Controls::more()`: на широком экране они стоят отдельной строкой, на телефоне сложены под кнопку «Ещё фильтры» | `/meta/`, `/matchups/`, `/cosmetics/`, `/leaderboards/`, `/streamers/`, `/fun-decks/` |
| Та же рамка там, где поля ведёт свой скрипт страницы | Последний раздел [tools.css](../wordpress/mu-plugins/hs-soft-nav/tools.css): ряд ссылок и поля составляют одну рамку цветов `--hs-filter-*`, внутри ряды без своих рамок. В библиотеке рамка собрана из частей, потому что форма остаётся на экране при прокрутке | `/battleground/heroes/`, `/battleground/timewarp/`, `/arena/card-tier-list/`, `/arena/legendary-groups/`, `/library/` |
| Панель ленты колод, которую отправляет свой скрипт | [trait-form.php](../wordpress/plugins/wp-manacost-decks_old/components/feed/trait-form.php): одна рамка, в ней формат, гербы классов, поиск, место в Легенде и сортировка. Период, архетип, игрок, источник, стиль и пороги сложены под «Ещё фильтры», число на кнопке показывает включённые. «Сбросить» видна, только когда есть что сбрасывать | `/hearthstone-top-decks/` |
| Длинный список порциями | Первая порция в разметке, остальные группы в `<template>`, кнопка ведёт на `?page=N` и без JavaScript открывает ту же порцию | `/arena/legendary-groups/` |
| Ровные ряды карточек | Последняя карточка не остаётся одна в ряду: число колонок зависит от числа карточек. Проверяет [even-rows.mjs](../tests/support/even-rows.mjs) | `/standard/assemble/`, `/arena/legendary-groups/` |
| Класс гербами | `HS_Tool_Controls::crests()`: название в подсказке и для диктора, пустой класс бледнеет | `/meta/`, `/matchups/`, `/cosmetics/`, `/fun-decks/` |
| Ранг, период, порог, класс | `HS_Tool_Controls::filter()` и `HS_Tool_Controls::nav()`. Выбор остаётся в адресе. Для класса передайте готовую экранированную разметку герба | `/archetypes/` |
| Смена выборки без перезагрузки | `HS_Soft_Nav::region()` вокруг изменяемой части и `HS_Soft_Nav::dependency()` у скрипта страницы, порядок в [soft-nav](runbooks/soft-nav.md) | `/arena/card-tier-list/` |
| Цвета, отступы, фокус и движение | [tools.css](../wordpress/mu-plugins/hs-soft-nav/tools.css). Светлая и тёмная темы. Матчапы отмечают выбор сразу без дублирующей полосы | Все страницы выше |

## Карты, колоды, архетипы

| Нужно | Берём | Живой образец |
| --- | --- | --- |
| Карта строкой: мана, название, арт, копии | [HS_Card_Tile::html](../wordpress/mu-plugins/hs-card-tile/tile.php) в `ul.hs-alg-tiles` и `HS_Card_Tile::enqueue()`. Высота 28 px, на сенсорном экране 32 px, узкая строка допускает две строки текста. Проценты и доли ставьте рядом с плиткой | `/arena/legendary-groups/` |
| Состав колоды | `hs_deck_tiles()` в [deck.php](../wordpress/mu-plugins/hs-card-tile/deck.php) | Сборки на странице архетипа |
| Иллюстрации и подписи фильтров карт | [HS_Card_Renders::url()](../wordpress/mu-plugins/common-card-data/renders.php) читает локальные индексы библиотеки. [HS_Card_Image::attributes()](../wordpress/mu-plugins/common-card-data/image.php) задаёт переход на резервную картинку для библиотеки и партий ПС. [HS_Card_Taxonomy](../wordpress/mu-plugins/common-card-data/taxonomy.php) хранит названия классов и типов существ для фильтров | `/library/`, `/patches/37.2.2/` |
| Список колод с выбором вида | Фильтр `hs_decks_embed` (`posts`, `rows`, `wrap`, `view`) и `hs_deck_view_switch()`. Везде одни и те же три вида: «Картинки» (открыты по умолчанию), «Плитки» и «Список». Кнопки и общий выбор `localStorage['hs-decks-view-v3']` ведёт `hs-decks-front.js`, странице достаточно события `hs:view` на контейнере. Картинки грузит `hs-deck-picture.js`: он напечатан сразу после колод и не ждёт остальных скриптов, адрес первой картинки браузер узнаёт по `preload`. До прихода её место держит пергамент нужных пропорций. В «Плитках» результаты и кнопка кода стоят над картами, в «Списке» на телефоне карты переносятся на новые строки. Строка с `played_html` показывает, когда сыграна колода. Неполная колода сохраняет обложку | `/hearthstone-top-decks/`, `/archetypes/` |
| Колода игрока Легенды: место, игрок, результат, код | [trait-legend-card.php](../wordpress/plugins/wp-manacost-decks_old/components/cards/trait-legend-card.php), вид записан в [контракте](../config/top-legend-design-contract.json), данные и дозаполнение мест в [описании](runbooks/top-decks.md). Медаль с цифрами `legend-place` берёт цифры шрифтом `HS Digits` из `hs-bg-games` | `/hearthstone-top-decks/` |
| Арт с подписью на тёмном затемнении | `HS_Tool_Controls::cover()`. Не пришла картинка — встаёт запасная, затем тёмно-синий фон | `/fun-decks/`, `/streamers/`, `/cosmetics/`, `/avtory/` |
| Арт класса из обликов героев | Фильтр `hs_class_hero_art` (картинка, класс, ключ): для одного ключа арт всегда один | `/streamers/` |
| Архетип в таблице | `HS_Archetypes_Render_Parts::thumb()` рисует арт с гербом, ссылку даёт `HS_Archetypes_Page::detail_path()`. Арт есть всегда: ключевая карта архетипа, карта его сборок из ленты, арт базового архетипа, герой класса. Один герб остаётся, только когда неизвестен сам класс | `/meta/`, `/matchups/` |
| Архетип плиткой с ярусом | Вид «Тир-лист» в [meta.css](../wordpress/mu-plugins/hs-meta/meta.css): арт сверху, название в две строки, числа на одной линии. Крупный арт даёт `thumb()` с размером `HS_Archetypes_Assets::TILE` | `/meta/` |
| Герб класса | `HS_Archetypes_Render_Parts::crest_url()`. В меню и таблицах с десятками гербов спрайт [class-crests.webp](../wordpress/mu-plugins/hs-manacost-nav-menu/class-crests.webp) с его таблицей позиций | `/meta/` |
| Проценты, разница, тысячи, склонения | `pct()`, `signed()`, `number()`, `plural()` и цвет `tone()` в `HS_Archetypes_Render_Parts` | `/archetypes/` |
| Тир-лист строками: ярус, арт класса, цифры в колонках, подробности под строкой | [HS_Arena_Class_Tiers_List](../wordpress/mu-plugins/hs-arena-class-tiers/list.php): строка это `<details>`, заголовки колонок меняют порядок, на телефоне в строке одна цифра и общий переключатель. Вид записан в [контракте](../config/arena-class-tiers-design-contract.json) | `/arena/class-tier-list/` |
| Графики | Серверный SVG в `HS_Arena_Class_Tiers_Charts`: полоса от отметки 50%, линия в строке, график по дням. Линии печатаются один раз, графики берут их через `<use>` | `/arena/class-tier-list/` |

## Картинки и статьи

| Нужно | Берём | Живой образец |
| --- | --- | --- |
| Открыть картинку крупно | Атрибут `data-hs-lightbox` на ссылке. Вне записей включите просмотр фильтром `hs_manacost_lightbox_should_enqueue`, порядок в [описании](content-lightbox.md) | `/archetypes/` |
| Скачивание изображения карты | [versions.js](../wordpress/mu-plugins/hs-card-library/versions.js) и [library.css](../wordpress/mu-plugins/hs-card-library/library.css). Кнопка в углу сетки и на странице карты по разрешению Reader `canDownloadCards`. Доступные версии сохраняются в PNG с исходными размерами и прозрачностью | `/library/` |
| Карта при наведении | Класс `hs-card-tooltip` с `data-image`. На своей странице подключите ассеты `hs-tooltip`, как [библиотека](../wordpress/mu-plugins/hs-card-library/page.php) | `/library/` |
| Реклама раздела в статье | Окно «Баннер раздела», [hs-page-promos](runbooks/page-promos.md) | Любая статья с баннером |
| Карточка статьи, изменение карты, галерея, картинка в тексте | [article-cards](runbooks/article-cards.md), [card-changes](runbooks/card-changes.md), [api-gallery](runbooks/api-gallery.md), [article-images](runbooks/article-images.md) | Меню «Вставить» в редакторе |
| Блок внутри статьи: таблица, вкладки, спойлер, шаги, список, врезка с кнопкой, цитата, автор, разделитель | Разметка `hs-article-component` с классами `hs-v-*` из [components.css](../wordpress/mu-plugins/hs-article-cards/components.css). Свой шорткод подключает её через `HS_Article_Cards_Render::component_assets()`, порядок в [article-cards](runbooks/article-cards.md) | Кнопка «Компонент Manacost» в редакторе |
| Место, пока содержимое грузится | Картинкам в тексте и миниатюрам ничего не нужно: [hs-smooth-loading](../wordpress/mu-plugins/hs-smooth-loading.php) держит на их месте серую заготовку того же размера, затем картинка проявляется. Блок со своими данными рисует очертания себя тоном `--hs-skeleton` и движением `hs-skeleton-pulse`, а вставленный скриптом появляется через `hs-appear`. Высота заготовки равна высоте готового блока, слова для диктора остаются. Большой картинке карты в инструменте сервер печатает `data-hs-skeleton="card"`. Порядок в [описании](runbooks/public-page-speed.md#loading-states) | Картинки любой статьи, комментарии |
| Ответ сервера не пришёл | `window.hsLoadFailed(элемент, адрес)` из [failed.js](../wordpress/mu-plugins/hs-smooth-loading/failed.js) пишет под элементом «Не удалось загрузить. Повторить», `hsLoadFailed.clear(элемент)` убирает строку. Старое содержимое остаётся на месте и не бледнеет | Лента колод, колоды Арены, блок под статьёй |
| Картинка в статье вставлена по адресу | Ничего не делать: [hs-image-sizes](../wordpress/mu-plugins/hs-image-sizes.php) сам измерит файл и напечатает ширину и высоту | Старые гайды |
| Файл картинки потерян | Ничего не делать: [hs-lost-images](../wordpress/mu-plugins/hs-lost-images.php) прячет её в тексте вместе с опустевшей галереей или рамкой, на месте обложки ставит арт рубрик, в списке тёмно-синюю плашку | `/otbor-na-blizzson-den-pervyj/` |
| Широкая таблица в статье | Обычная `<table>`: на телефоне [manacost-mobile-layout](../wordpress/mu-plugins/manacost-mobile-layout.php) сам кладёт её в прокручиваемую рамку `hs-table-scroll`. Таблицу с текстом рядом (`align`, `float`) он не трогает | Статья со сравнительной таблицей |
| Заголовок раздела в статье | `<h2 class="hs-article-component hs-v-section">Название</h2>`, подраздел тем же классом на `h3` | «Компонент Manacost → Заголовок раздела» |
| Кнопка в статье | `<div class="hs-article-component hs-v-button"><a href="…">Текст</a></div>`, тёмно-синяя с `data-tone="navy"`. В тёмной теме обе золотые | «Компонент Manacost → Кнопка» |
| Колоды строками в статье | `[hs_deck_group ids="1,2" view="list"]` рисует вид «Список» ленты: карты, винрейт, копирование кода. Одна колода с картинкой ставится через `[hs_deck id="1"]` | Галерея шорткодов |
| Золотая кнопка с припиской в шапке | `hs-cat-head__btn` и `hs-cat-head__note` в шапке раздела | Шапка VIP-раздела |
| Знаки Twitch, YouTube, Boosty | `hs_reader_platform_icon()` | Профиль читателя |
| Оформление профиля: рамка, ник, звание, фраза, эффект, любимые карты | Списки в [profile-look.php](../wordpress/mu-plugins/hs-manacost-reader/profile-look.php), вид имени по `data-nick` в [ui.css](../wordpress/mu-plugins/hs-manacost-reader/ui.css) | Вкладка «Настройки» в `/account/` |
| Реакции на статью или комментарий | Класс `mc-emoji` и ряды в [reactions.css](../wordpress/mu-plugins/hs-manacost-reader/reactions.css), поведение в [reactions.js](../wordpress/mu-plugins/hs-manacost-reader/reactions.js), картинки одной лентой в `emoji-<hash>.webp` | Конец статьи и комментарии |
| Значок администратора, автора или VIP | Класс `mc-comments__role` в [comments.css](../wordpress/mu-plugins/hs-manacost-reader/comments.css) и `mc-profile__role` в [profile.css](../wordpress/mu-plugins/hs-manacost-reader/profile.css), рисунки в `roles/` | Комментарии и шапка профиля |
| Кабинет, профиль, комментарии | [DESIGN.md](../DESIGN.md) и `.mc-reader-ui` | `/account/` |
| Экран админки | [Шаблоны админки](admin-ui-pattern-library.md) | «Настройки → Сервисы сайта» |

Линия секции (3px, первые 56px золотые, дальше синяя) и плоская кнопка в тексте статьи берутся из таблицы выше. Страница инструмента берёт заголовок с короткой справкой справа из `HS_Tool_Controls::section()`, другая страница вне статьи подключает те же классы вызовом `HS_Article_Cards_Render::component_assets()` вместо своей копии.

Для форматов ключами служат `standard`, `wild`, `bg`. При замене исходной графики выполните `node ops/build-tool-sprite.mjs` после установки зависимостей `services/reader`. Порядок входов и позиции в CSS должны совпасть. В форме ленты сохранены исходные значения `standart` и `volnyj`. Индекс кнопки в DOM не определяет её значок.

## Подключение управления

Обычный плагин может подключать общие компоненты через хуки WordPress. [Радар VS](../wordpress/plugins/hs-parses-graphs-wp/hs-parses-graphs-wp.php) вызывает `hs_enqueue_section_style` до вывода страницы и `hs_render_section_head` с заголовком, ключом арта и хлебными крошками. Фильтр `hs_tool_class_list` принимает уже экранированные пункты списка и подпись навигации. Без общих компонентов сохраняются исходный шаблон и обычные ссылки.

В модуле используйте `require_once __DIR__ . '/../hs-soft-nav/controls.php';`. Существующие инструменты автоматически подключают стили. Новому инструменту с зарегистрированным собственным стилем доступен `do_action( 'hs_enqueue_tool_controls', $handle )` после постановки своего стиля в очередь. Корень новой группы получает класс `hs-tools`. Пример для панели с переходом по ссылкам

```php
$choices = HS_Tool_Controls::modes( $urls_by_mode, $active );
$panel   = HS_Tool_Controls::nav( 'format', 'Формат', $choices );
$panel  .= HS_Tool_Controls::filter( 'rank', 'Ранг', $labels_and_urls, $rank );
```

В `$urls_by_mode` передайте доступные ключи и их URL в порядке показа. Пустая ссылка допустима у активного текста. Для галереи с прямыми дочерними ссылками передайте третий аргумент `true` и задайте контейнеру `data-hs-modes`. В тесной колонке оберните такую группу в `.hs-mode-strip`, чтобы значки встали над подписями. В `$labels_and_urls` каждому значению сопоставьте пару из подписи и URL. Метка текущего значения и подписи должны оставаться доступными с клавиатуры. Мета сохраняет фильтры, матчапы при смене формата сбрасывают колоду, ранг и страницы. Переход назад восстанавливает прежнее состояние.

## Плотность и движение

- Выбирайте число колонок по ширине самого контейнера. Начинайте с `repeat(auto-fit, minmax(min(100%, var(--tile-min)), 1fr))` с минимумом, измеренным по реальному содержимому. Проверяйте один результат, неполную строку, длинную кириллицу и колонку с рекламой. Избегайте пустых колонок и фиксированной высоты ради выравнивания.
- Объединяйте короткие фильтры в строку с переносом. У вторичных параметров сохраняйте доступную сводку. Не занимайте первый экран повторным заголовком, описанием очевидных действий или декоративной статистикой.
- Для обычного выбора используйте `--hs-motion-control` и `--hs-motion-ease`. Для смены содержимого действует переход навигации. В режиме уменьшенного движения переключайте состояние сразу. Проверяйте клавиатуру, видимый фокус, касание и 200% zoom. Не скрывайте переполнение всей страницы.
- Отдельно проверяйте ожидание, отсутствие данных, ошибку и повтор. После изменения фильтра возвращайте фокус, не теряя адрес, сортировку и прокрутку. Документ сохраняет один основной заголовок и действующий каноникал.

## Проверка и расширение

Локальный каталог воспроизводит компоненты настоящими PHP-функциями и стилями. Запуск из корня без WordPress и без внешних запросов

```sh
mkdir -p .artifacts
php tests/fixtures/tool-ui.php --catalog > .artifacts/tool-ui.html
python3 -B -m unittest tests.test_tool_ui tests.test_soft_nav
```

Добавляя потребителя, включите его в проверку общей реализации и его браузерный сценарий. Проверьте 320, 390, 768, 1024, 1440 px, промежуточную ширину, увеличение текста, две темы и режим без JS. Сверьте число загрузок спрайта, длительные задачи и CLS. Изменение общего компонента требует проверки всех использующих его разделов.

Дальнейшие группы для переноса по мере проверки их сценариев — выбор класса в формах лент, MMR и периоды Полей сражений, сортировка, пагинация и состояния выдачи. У снимка забега Арены нет состава колоды, поэтому для него остаётся доступным просмотр снимка и голосование. Журнал, профиль читателя и обсуждения сохраняют собственные правила для текста и персонализации.
