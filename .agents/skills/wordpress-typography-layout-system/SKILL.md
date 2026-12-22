---
name: wordpress-typography-layout-system
description: Define and test fonts, font loading, containers, grids, spacing and vertical rhythm. Use for text and heading changes, readability, layout width, columns, gaps, alignment and layout shift.
---

# Шрифты, отступы, сетка

Новых шрифтов и размеров странице не нужно. Возьмите роль из таблицы и значение из шкалы.

## Шрифты сайта

| Где | Семейство |
|---|---|
| Текст, подписи | `var(--td_default_google_font_1, 'Open Sans', sans-serif)` |
| Заголовки, шапки разделов, кнопки, числа | `var(--td_default_google_font_2, 'Roboto', sans-serif)` |
| Отдельные блоки главной | Merriweather 300 |
| Кабинет и комментарии читателя | свой набор по [DESIGN.md](../../../DESIGN.md) |

- Семейства подключает Newspaper через Google Fonts, WP Rocket хранит их локально. На главной поверх добавлены лёгкие файлы из `wordpress/mu-plugins/manacost-performance-optimizer/fonts`, проверка `tests.test_performance_optimizer_fonts`.
- Прежний `manacost-font-trim` удалён после [поломки шрифтов у гостей](../../../docs/operations/2026-09-07-guest-font-repair.md). Гость и вошедший читатель получают разный HTML, поэтому сравнивайте вычисленный шрифт у обоих и на самом заголовке, а не на его родителе.
- Новый файл шрифта требует лицензии, кириллицы с `Ё` и согласия владельца.

## Шкалы

Значения хранит `config/typography-layout-contract.json`: отступы 4, 8, 12, 16, 24, 32, 48, 64 px, строка статьи 55–75 знаков. В плотных панелях инструментов приняты ещё 13 и 15 px, они записаны в `config/tool-ui-design-contract.json`. Внутри группы отступ меньше, чем между группами. Ширины контейнера в [скилле про экраны](../wordpress-responsive-experience/SKILL.md).

## Порядок

1. Найдите, кто задаёт значение сейчас: `td_011`, шорткод Composer, MU-плагин или встроенный стиль WP Rocket.
2. Измените его у владельца. Роль, которая повторяется на нескольких страницах, живёт в общем компоненте.
3. Проверьте 320 и 1440 px, 200% zoom, заголовок в три строки, кавычки, тире, `Ё`, названия вроде «Un'Goro» и код колоды.
4. Измерьте сдвиг макета с холодным кешем. Готово, когда CLS не выше 0,1, а картинкам и рекламе заранее отведено место.

```bash
python3 .agents/skills/wordpress-typography-layout-system/scripts/validate_visual_system.py config/typography-layout-contract.json
```
