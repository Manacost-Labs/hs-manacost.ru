# Выпуск, откат, сбой

- Обычный выпуск: `wordpress-release-manager` и [ci-release.md](../../../../docs/operations/ci-release.md). Границы постоянного разрешения записаны в `AGENTS.md`.
- Сбой production: `wordpress-incident-response`.
- Откат кода — новый выпуск с предыдущим проверенным состоянием. Сброс кеша показывает откат, но не заменяет его.
- `git reset --hard`, импорт базы, отключение всех плагинов и удаление папок откатом не считаются.

Отдельного поручения требуют DNS, правила Cloudflare, nginx, загрузчик Wordfence, `object-cache.php` и `advanced-cache.php`, запись в базу, удаление в S3 и ручная выкладка.
