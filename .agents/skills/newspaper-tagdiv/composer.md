# tagDiv Composer

Документация: [Composer](https://forum.tagdiv.com/tagdiv-composer-tutorial/), [Website Manager](https://forum.tagdiv.com/tagdiv-composer-website-manager/).

- В Composer собрана главная и часть старых страниц. Страницу, сделанную в Composer, правят только в нём.
- Сохранение идёт через `wordpress/plugins/td-composer/includes/tdc_ajax.php`. Перед правкой страницы сохраните её без изменений в CI и сравните статус, ревизию и хеш разметки. Отличие до вашей правки означает, что Composer нормализует содержимое сам.
- Разметку Composer в базе не меняют поиском и заменой, там вложенные закодированные параметры.
- У блока есть три режима вывода: редактор, публичная страница, телефон. Проверьте те, которые задеваете.
- Регистрацию и вывод ищите сразу в `td-composer`, `td-standard-pack`, теме и MU-плагинах, один ID встречается в нескольких местах.
