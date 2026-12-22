# Theme API

Документация: [The Theme API](https://forum.tagdiv.com/the-theme-api/).

Классы `td_api_*` дают `add()`, `update()`, `update_key()` и `delete()`. Регистрации лежат в двух файлах

- `wordpress/plugins/td-standard-pack/Newspaper/includes/tdsp_config.php`, большинство блоков и модулей;
- `wordpress/plugins/td-composer/legacy/Newspaper/includes/td_config.php`.

Свою регистрацию держите в MU-плагине с префиксом `hs_`, после проверки, что класс tagDiv существует. Для одного параметра подходит `update_key()`. Имя, база шорткода, класс и путь должны совпадать.

```bash
rg -n "точный_id" wordpress/themes/Newspaper_new wordpress/plugins/td-composer wordpress/plugins/td-standard-pack wordpress/mu-plugins
```

Поиск по коду не доказывает, что ID не сохранён в страницах. Если его нужно убрать, посчитайте такие записи отдельным разрешённым запросом и оставьте старое имя рабочим.
