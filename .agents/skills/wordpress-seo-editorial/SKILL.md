---
name: wordpress-seo-editorial
description: "SEO hs-manacost.ru: заголовки и описания страниц, canonical, robots, карты сайта, перенаправления, JSON-LD, OpenGraph, IndexPilot и зеркало hs-manacost.com. Для просьб про SEO, индексацию, позиции, дубли и 301."
---

# SEO сайта

За заголовки, описания, canonical, robots, карты сайта, перенаправления, JSON-LD, `llms.txt` и хлебные крошки отвечает **IndexPilot** (`wordpress/plugins/indexpilot`). AIOSEO и Redirection на production не включены: код и документы с этими именами относятся к прошлому.

## Где менять

| Задача | Место |
|---|---|
| Заголовок и описание одной записи | поля IndexPilot в самой записи (`_indexpilot_title`, `_indexpilot_noindex`) |
| Шаблон для рубрик, меток, типов | опция `indexpilot_settings`; переменные сайта добавляет `indexpilot_register_variables` |
| Страница модуля в коде | фильтры `indexpilot_title`, `indexpilot_description`, `indexpilot_canonical`, `indexpilot_robots`, `indexpilot_schema_graph`, `indexpilot_breadcrumbs`; образец — `wordpress/mu-plugins/hs-matchups/seo.php` |
| Метки и рубрики | `wordpress/mu-plugins/hs-manacost-category-archive/seo.php`, правила в [tag-pages-seo.md](../../../docs/runbooks/tag-pages-seo.md) |
| Старые адреса, вложения, колоды, ленты | `wordpress/mu-plugins/hs-manacost-seo-audit/` |
| Перенаправление одного адреса | правила IndexPilot в базе; массовые — обратимый скрипт в `ops/seo/` |
| Зеркало `.com` | `wordpress/mu-plugins/manacost-domain-mirror.php` |
| `hreflang` и ссылка на английский перевод | `wordpress/mu-plugins/hs-english-edition/`, [english-edition.md](../../../docs/runbooks/english-edition.md) |
| Подсказки редактору, словарь | `hs-indexpilot-editorial`, [indexpilot-editorial.md](../../../docs/runbooks/indexpilot-editorial.md) |

Адреса и поведение доменов: [host-policy.md](references/host-policy.md).

## Порядок

1. Снимите текущий ответ страницы: заголовок, описание, canonical, robots в HTML и в `X-Robots-Tag`, H1, JSON-LD, наличие в карте сайта. Значение в базе проверьте отдельно: страница может быть из кеша.
2. Найдите владельца по таблице. Правьте его, второй источник метаданных не добавляйте.
3. Сохраните смысл статьи. Факты, даты, авторы, оценки и свойства схемы берутся только из видимого текста.
4. Добавьте проверку на изменённое правило и запустите `make seo-regression-test`.
5. После выпуска проверьте тот же адрес на `.ru` и `.com`, холодным и тёплым запросом, затем карту сайта.

Готово, когда на `.ru` ровно один canonical на себя, нужный robots, одна H1 и верный JSON-LD, а `.com` отвечает 200 с `noindex` и canonical на `.ru`.

## Инструменты

```bash
make seo-regression-test                                   # правила без сети
python3 ops/seo/seo-regression-check.py --help             # больше 100 адресов живого сайта, снимок и сравнение
python3 .agents/skills/wordpress-seo-editorial/scripts/audit_seo_hosts.py \
  --target primary=https://hs-manacost.ru/<статья>/ \
  --target mirror=https://hs-manacost.com/<статья>/          # одна статья на двух доменах
```

Последняя команда принимает конечные адреса без параметров и перенаправлений. Чистый результат доказывает разметку, а не позиции и не индексацию: их показывают Search Console и Вебмастер с задержкой в дни.

Массовая правка метаданных в базе идёт по `wordpress-database-migrations`. Образцы с `dry_run|apply|rollback`: `ops/seo/seo-recovery-20261214.php`, `ops/seo/seo-holes-hardening-20261214.php`. Скрипт `ops/seo/social-and-archetypes.php` написан для AIOSEO, которого на сайте нет, и завершается ошибкой.

## Ловушки сайта

- Русские слаги в базе хранятся закодированными; кириллица и латиница в одном слаге дают разные адреса.
- Виртуальная страница модуля получает 404 от Newspaper, если её адрес совпал с существующей записью. Помогает фильтр `pre_handle_404` с приоритетом 20, как в `hs-matchups/page.php`.
- Сортировка, фильтры и `?sort=` закрыты от индекса и ссылаются canonical на чистый адрес. Страницы пагинации рубрик и меток ссылаются на себя.
- Метка с одной записью открыта для поиска: так решил владелец 6 декабря 2026 года. Служебные метки перечислены в `HS_Category_Archive_Seo::SERVICE_TAGS`.
- Пояснительные абзацы «для SEO» на страницах с данными владелец не принимает. Текст для поиска живёт в заголовке и описании.
- `robots.txt` узлы хранят год. Проверяйте его на origin.

## Нужно отдельное решение владельца

Открыть `.com` для индексации, перенаправить `.com` на `.ru`, закрыть или открыть целый раздел, сменить адреса опубликованных страниц.
