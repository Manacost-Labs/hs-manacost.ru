---
name: wordpress-responsive-experience
description: Adapt and test interfaces from 320 to 1440 px without losing content or behavior. Use for the mobile version, breakpoints, navigation, cards, ads, embeds, overflow, touch targets and zoom.
---

# Телефон и компьютер

Одна страница для всех экранов. На телефоне меняются порядок, плотность и число колонок, а содержимое, действия, реклама и просмотры остаются. Разметка с сервера одна, отдельной мобильной темы на сайте нет.

## Геометрия сайта

| Ширина окна | Контейнер Newspaper |
|---|---|
| от 1141 px | 1068 px |
| 1019–1140 px | 980 px |
| 768–1018 px | 740 px |
| до 767 px | вся ширина с полями 20 px |

- Число колонок считает сам контейнер: `repeat(auto-fit, minmax(min(100%, var(--tile-min)), 1fr))`. Медиазапрос добавляется там, где ломается содержимое.
- Области нажатия от 44 px. Утверждённые исключения: плитка карты 32 px на сенсорном экране, смена вида колод 36 px на компьютере.
- Широкая таблица, код колоды и встроенное видео прокручиваются внутри своей обёртки.
- Общие мобильные поправки темы лежат в `manacost-mobile-layout`, компонент хранит свои рядом с собой.

## Порядок

1. Снимите страницу до правки скриптом из [главного скилла фронтенда](../wordpress-shared-tool-ui/SKILL.md).
2. Исправьте причину: ширину элемента, `min-width: 0` у колонки сетки, перенос подписи. `overflow-x: hidden` на странице прячет дефект вместе с содержимым.
3. Проверьте 320, 390, 768, 1024, 1440 px и обе стороны границ 767/768, 1018/1019, 1140/1141. Готово, когда на каждой ширине этот вызов в консоли пуст

   ```js
   ( () => {
     const clipped = ( el ) => el.parentElement && el.parentElement !== document.body && ( getComputedStyle( el.parentElement ).overflowX !== 'visible' || clipped( el.parentElement ) );
     return [ ...document.querySelectorAll( 'body *' ) ].filter( ( el ) => el.checkVisibility( { visibilityProperty: true } ) && el.getBoundingClientRect().right > document.documentElement.clientWidth + 1 && ! clipped( el ) ).map( ( el ) => el.className || el.tagName );
   } )()
   ```

4. Проверьте на настоящем содержимом: самый длинный русский заголовок, одну карточку в последнем ряду, пустую выдачу, картинку, которая не загрузилась, рекламу и её отсутствие, 200% zoom, альбомную ориентацию, панель администратора сверху.
5. Для новой общей страницы дополните проход `responsive overflow sweep` в `tests/visual/wordpress.spec.ts`.

Правила совместимости двух видов хранит `config/responsive-experience-contract.json`. Меняете ширины или состав — обновите его и проверьте

```bash
python3 .agents/skills/wordpress-responsive-experience/scripts/validate_responsive_contract.py config/responsive-experience-contract.json
```
