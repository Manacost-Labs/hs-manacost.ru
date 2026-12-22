# CSS темы

Документация: [Composer](https://forum.tagdiv.com/tagdiv-composer-tutorial/), [шрифты](https://forum.tagdiv.com/font-customization/).

- Стиль лежит в своём MU-плагине и начинается с корневого класса или id компонента.
- Тема сильнее, чем кажется. `ul li, ol li` получают отступ 21px и высоту строки 24px, `.tagdiv-type ul li` в тексте ещё 10px снизу, `p` свой шрифт. Остальные ловушки в [главном скилле фронтенда](../wordpress-shared-tool-ui/SKILL.md).
- Три общих файла темы заменены на критический CSS с отложенной загрузкой (`manacost-shared-theme-styles.php`). После их правки запустите `ops/performance/build-critical-theme-css.mjs`.
- WP Rocket и Perfmatters отдают уменьшенные копии. Проверяйте вычисленный стиль на странице, а не исходный файл.
- Состояния, которые появляются после действия, выпадают из «использованного CSS». Добавьте свой файл в `rocket_rucss_external_exclusions`.
