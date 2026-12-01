# hs-manacost.ru

Приватный репозиторий кода и серверной конфигурации единого проекта Manacost: основного `hs-manacost.ru`, зеркала `hs-manacost.com` и изолированного `test.hs-manacost.ru`.

Integration-тесты WordPress, визуальные regression-тесты, проверяемые восстановления бэкапов и процесс безопасного обновления плагинов описаны в [`docs/operational-safety.md`](docs/operational-safety.md).

## Что хранится в Git

- активная тема `Newspaper_new`;
- собственные и доработанные плагины;
- обязательные MU-плагины;
- публичные служебные файлы из корня сайта;
- актуальные nginx-правила origin-сервера;
- зафиксированные версии WordPress и внешних плагинов;
- безопасный сценарий выкладки на тестовый и production-сайты.

## Что намеренно не хранится

- `wp-config.php`, `.env`, пароли, API-ключи, сертификаты и приватные ключи;
- база данных и персональные данные пользователей;
- `wp-content/uploads`, S3-объекты, кэши, логи и резервные копии;
- WordPress core и сторонние плагины из wordpress.org или коммерческих архивов.

Медиатека является данными, а не исходным кодом. Её резервирование и восстановление должны выполняться отдельно через Object Storage и резервные копии базы.

> Репозиторий должен оставаться приватным: он содержит коммерческую тему Newspaper и внутренний код Manacost.

## Серверы

| Назначение | Домен | Корень |
|---|---|---|
| Тестирование | `test.hs-manacost.ru` | `/var/www/koloda/data/www/test-hs-manacost-wordpress` |
| Production | `hs-manacost.ru` | `/var/www/koloda/data/www/hs-manacost.ru` |
| Production-зеркало | `hs-manacost.com` | тот же WordPress и корень, что у `.ru` |

Текущие версии и перечень внешних зависимостей находятся в [`config/site.json`](config/site.json) и [`config/plugins.json`](config/plugins.json).

## MCP: статьи для ИИ

[`services/articles-mcp/README.md`](services/articles-mcp/README.md) описывает поиск,
чтение полного текста и просмотр архива опубликованных статей через MCP,
установку, подключение клиента и проверку сервиса. Запуск через STDIO проверен;
OAuth Manacost реализован в этом репозитории поверх существующего входа
Hearthpulse. [Настройка OAuth и выпуск](docs/runbooks/mcp-oauth.md). Публичный
`https://hs-manacost.ru/mcp` пока не включён и требует отдельного развёртывания. Для удалённого доступа предусмотрена
проверка действующей административной роли Hearthpulse при каждом запросе.

## Правила для AI

Все AI-агенты обязаны прочитать `AGENTS.md`, выбрать скиллы по `config/ai-skills.json` и применить их до изменения кода. Специальный WordPress/PHP skill закреплён прямо в `.agents/skills/wordpress-plugin-dev`, поэтому его правила не зависят от состояния глобального каталога сервера.

Первым для любой задачи используется проектный skill `hs-manacost-project`. Его read-only команда `.agents/skills/hs-manacost-project/scripts/context-snapshot.sh` выдаёт компактный актуальный контекст без секретов: Git-состояние, домены, версии, активный стек и обязательный маршрут дальнейшей работы. `CLAUDE.md` и `.github/copilot-instructions.md` направляют Claude Code и GitHub Copilot к тем же каноническим правилам.

Базовый quality gate включает тестирование, code review, упрощение, security-проверку и Git-процесс. Для UI автоматически добавляются дизайн, доступность и browser testing; для SEO — техническое SEO и профильные проверки; для производительности — измерения Core Web Vitals до и после изменения. Проектные `wordpress-article-editor` и `wordpress-runtime-stack` отдельно закрепляют безопасную работу с редактором статей и активным стеком WP Rocket/Redis/Cloudflare/Perfmatters/AIOSEO/Wordfence/Redirection.

## Обычный процесс изменений

1. Изменить код в этом репозитории, не в `/var/www`.
2. Запустить `make check`.
3. Сделать commit и push. Успешный `Quality` автоматически выкладывает этот SHA на `test.hs-manacost.ru`; после staging smoke-check `Deploy staging` сам запускает `Promote production` для того же SHA.
4. Проверить интерфейс, публикацию, изображения и поведение тестового сайта и production.
5. Для отката или hotfix задать переменную репозитория `MANACOST_AUTO_PROMOTE=false`, отменить ожидающие runs `Promote production`, дождаться окончания текущих `Deploy staging` и `Promote production`, открыть GitHub Actions → `Promote production`, указать полный SHA проверенного commit, запустить workflow и дождаться его успешного завершения. Автоматические продвижения, прошедшие staging раньше, будут пропущены. Переменную удалить, когда production проверен и `main` исправлен.
6. Pipeline перенесёт тот же SHA, уже проверенный Quality и staging, на общий runtime `.ru`/`.com`, очистит настроенные кэши и проверит origin, Москву и Новосибирск.

Для аварийного ручного процесса сохранён `ops/deploy.sh`: сначала запускать его без `--apply`, чтобы увидеть dry-run.

Перед применением pipeline делает локальную резервную копию изменяемых каталогов. Он не изменяет базу, загрузки, WordPress core и сторонние плагины. Топология origin и прокси зафиксирована в `config/network.json`, а внешняя проверка — в `ops/smoke-check.sh`.

## Первичное развёртывание

1. Установить WordPress версии из `config/site.json` и создать отдельный `wp-config.php` из `config/wp-config.example.php`.
2. Установить сторонние плагины по `config/plugins.json` из официальных или лицензированных источников.
3. Развернуть код этим репозиторием.
4. Восстановить базу и медиатеку отдельным защищённым процессом.
5. Установить nginx-конфигурацию из `ops/nginx`, адаптировав IP, сертификаты и PHP-FPM socket к серверу.
6. Проверить конфигурацию `nginx -t`, затем выполнить функциональную проверку сайта.

Исходная точка репозитория собрана 27 августа 2026 года из текущей рабочей production-копии. Дальнейшие изменения следует делать только через Git.
