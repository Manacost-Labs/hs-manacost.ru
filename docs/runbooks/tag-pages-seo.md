# Страницы тегов в поиске

Страницы `/tag/<slug>/` на `hs-manacost.ru` открыты для индексации. Мета-теги выводит IndexPilot (отдельный
плагин, репозиторий `Manacost-Labs/seo`). Сайт добавляет к нему шаблонные переменные и правило для служебных
тегов: `wordpress/mu-plugins/hs-manacost-category-archive/seo.php`. Вид страницы описан в
`hs-manacost-category-archive/archive.php`.

## Что попадает в индекс

| Страница | robots | В карте сайта |
|---|---|---|
| Тег с тремя и более опубликованными записями | `index, follow` | да |
| Тег, у которого меньше трёх записей (порог IndexPilot «тонкий архив») | `noindex, follow` | нет |
| Служебный тег из `HS_Category_Archive_Seo::SERVICE_TAGS` (`home` отбирает записи для блоков главной) | `noindex, follow` | нет |
| `/tag/<slug>/page/N/` | как у первой страницы; canonical указывает на саму страницу, к заголовку добавляется «страница N» | нет |
| `?sort=popular` | `noindex, follow`, canonical указывает на первую страницу | нет |
| Тот же адрес на `hs-manacost.com` и `test.hs-manacost.ru` | всегда `noindex` (зеркало и staging) | нет |

## Настройки IndexPilot

Раздел «IndexPilot → Настройки → Таксономии → Метки». Опция `indexpilot_settings`, ключ `taxonomies.post_tag`:

| Поле | Значение |
|---|---|
| `noindex` | `false` |
| `title` | `%term%{{: %hs_tag_topics%}} %sep% %page% %sep% %sitename%` |
| `description` | `%hs_tag_summary%` |

До 6 декабря 2026 года значения были такими: `noindex: true`, `title: %term% | %sitename%`, описания не было.

Что дают переменные сайта:

- `%hs_tag_topics%` возвращает типы материалов тега по рубрикам его записей, например «гайды, колоды и новости».
  Слово «гайды» дают гайды, Арена, новичкам и гайды Полей сражений. Слово «колоды» дают подборки и
  мета-отчёты, фан-колоды, рубрики классов и «Делаем колоду дешевле». Слово «новости» дают новости, новости
  дополнений и блюпосты. Слово попадает в список, если под ним не меньше двух записей и не меньше десятой
  части записей тега. Слова идут по числу записей. Результат хранится в transient `hs_tag_topics_<id>`
  12 часов; он сбрасывается, когда меняются записи тега.
- `%hs_tag_summary%` — запасное описание для тега без описания в WordPress. Оно собирается из того, что видно
  на странице: «<Тег>: 12 материалов на Манакосте — новости и колоды. Последнее обновление — 1 декабря 2026.»
  Если у тега есть описание в WordPress, переменная пуста. Тогда IndexPilot берёт в meta description это
  описание, обрезанное до 155 символов по границе предложения, и оно же выводится под заголовком страницы.
  С 6 декабря 2026 года редакторские описания есть у всех 88 тегов, поэтому запасной текст увидят только
  новые теги без описания.

Пример заголовка: «Спасители Ульдума: колоды, гайды и новости | Манакост Hearthstone». Если `%hs_tag_topics%`
пуста, двоеточие тоже убирается. `%term%` — имя тега как есть: тег «интервью» с маленькой буквы даст заголовок
«интервью: …», хотя на странице заголовок пишется с большой буквы.

Если плагин сайта выключен, IndexPilot выбрасывает неизвестные переменные. Тогда заголовок будет
«<тег> | Манакост Hearthstone», а описание — общим описанием IndexPilot для разделов.

## Свой текст для тега

Ручные значения в панели IndexPilot на странице редактирования метки важнее шаблонов: SEO-заголовок,
описание, `noindex` и текст над списком. Обычное описание метки в WordPress выводится под заголовком
страницы и используется как meta description.

Текст под списком из панели IndexPilot на новом шаблоне рубрик и тегов не выводится: шаблон не запускает
основной цикл WordPress, а IndexPilot печатает этот текст в `loop_end`.

## Проверка

```bash
P=/var/www/koloda/data/www/hs-manacost.ru
sudo -n -u koloda wp --path=$P eval '$s = get_option("indexpilot_settings"); echo json_encode($s["taxonomies"]["post_tag"] ?? null, JSON_UNESCAPED_UNICODE), "\n";'
python3 .agents/skills/wordpress-seo-editorial/scripts/audit_seo_hosts.py \
  --target primary=https://hs-manacost.ru/tag/spasiteli-ulduma/ \
  --target mirror=https://hs-manacost.com/tag/spasiteli-ulduma/
curl -s https://hs-manacost.ru/sitemap.xml | grep sitemap-tax-post_tag
curl -s https://hs-manacost.ru/sitemap-tax-post_tag-1.xml | grep -c "<loc>"
```

## Откат

Чтобы снова закрыть все теги, достаточно изменить данные; код можно не откатывать:

```bash
sudo -n -u koloda wp --path=$P eval '$s = get_option("indexpilot_settings"); $s["taxonomies"]["post_tag"]["noindex"] = true; update_option("indexpilot_settings", $s);'
```

Затем очистите кэш страниц тегов (WP Rocket и прокси) и карту сайта IndexPilot. Заголовок и описание можно
вернуть через те же поля `title` и `description`.
