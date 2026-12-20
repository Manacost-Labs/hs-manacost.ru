# Правила работы с hs-manacost.ru

Этот репозиторий — единственный источник кода и конфигурации для одного проекта:

- `hs-manacost.ru` — основной production-домен и SEO-каноникал;
- `hs-manacost.com` — зеркало того же production WordPress, базы и медиатеки;
- Изолированный WordPress поднимается на время CI. Постоянный `test.hs-manacost.ru` выведен из эксплуатации. Его БД и файлы сохраняются и не используются в CI.
- В старых примерах и контрактах staging означает одноразовую тестовую среду. Имя тестового домена допускается только как локальная фикстура без публичного запроса.

## Обязательный процесс для AI-агентов

1. Работайте в Git-репозитории `/srv/projects/wordpress/hs-manacost.ru` или его выделенном worktree. Прочитайте этот файл, выполните `git status --short`, зафиксируйте базовый SHA и сохраните чужие изменения. При наличии `.codegraph/` начните поиск с `codegraph explore`. Диагностика и ревью остаются read-only.
2. Для изменений используйте короткую ветку от согласованного базового коммита. Назначьте одного владельца интеграции. Независимые части можно вести параллельно в разных worktree без пересечения записываемых файлов. Проверяйте каждую итерацию ближайшим тестом, перед исправлением воспроизведите ошибку.
3. На собранном кандидате один раз выполните полный набор обязательных проверок ниже. Проверьте staged diff и секреты. Только в пределах разрешения задачи делайте атомарный commit, push в ветку и PR. Независимые проверки и обязательные ревью запускайте параллельно на одном точном SHA без дублирования тяжёлых запусков. Соблюдайте общую очередь Make. При новом SHA повторите проверки и ревью для нового кандидата.
4. **Постановка в очередь слияний и слияние в `main` требуют явного разрешения на production для данного проекта и изменения.** Разрешение на PR этого права не даёт. По маршруту `release` автоматически ставьте разрешённый PR в настроенную очередь только после успешных обязательных проверок, включая `quality-ready`, и ревью текущего SHA. Привяжите операцию к проверенному SHA. Не обходите защиту ветки и не отправляйте изменения напрямую в `main`.
5. Для `merge_group` нужен собственный успешный `quality-ready` на совместном дереве. После слияния успешный Quality на push в `main` автоматически запускает `Promote production` для того же SHA. Следите за текущим запуском без дублирования. Проверьте выложенный SHA, основной домен, зеркало, origin, московский и новосибирский прокси.
6. Для согласованных паузы, ручного отката или hotfix соблюдайте [порядок выпуска](docs/operations/ci-release.md) с `MANACOST_AUTO_PROMOTE=false`, отменой ожидающих запусков и завершением активного. Немедленно перенесите минимальное аварийное исправление из runtime в исходники и проведите его через разрешённый процесс.

## Обязательные AI-скиллы

Начните с `hs-manacost-project` и выполните `.agents/skills/hs-manacost-project/scripts/context-snapshot.sh [--code] [маршрут ...]`. Без аргументов выводится базовый контекст. Для изменений кода и конфигурации добавьте `--code`, для WordPress сначала укажите `wordpress`, затем профильный маршрут. При изменении кода зафиксируйте поведение тестом или воспроизводимой проверкой. [Карта задач](.agents/skills/hs-manacost-project/references/task-routing.md) поясняет выбор. Объединяйте только затронутые маршруты, каждый скилл загружайте один раз. До изменения назовите выбранные скиллы и полностью прочитайте их `SKILL.md`.

Точный реестр и маршрутизация находятся в `config/ai-skills.json`. Канонические проектные копии скиллов лежат в `.agents/skills`; синхронизированные копии для Claude Code и Codex лежат в `.claude/skills` и `.codex/skills`. Нельзя менять только одну копию: после изменения канонического скилла выполнить `./ops/sync-ai-skills.sh`.

Для внешнего скилла из реестра ищите `<имя>/SKILL.md` сначала в `~/.agents/skills`, затем в `/opt/ai-agent-resources/skills`. Сохраняйте префиксы `agent-` и `web-quality-`, поскольку под коротким именем может быть установлена другая версия. В командах и ссылках официальных WordPress-скиллов заменяйте начальное `skills/` на `.agents/skills/` при запуске из корня проекта.

Для нетривиального повторного использования кода сначала выполните локальный
`context-economy retrieve` по явно выбранным исходникам; расширяйте область
по доказанному пробелу, а OpenRouter включайте явно. Команды, проектный набор
проверочных запросов и порядок учёта принятых задач находятся в
`docs/runbooks/quality-guard.md`. Для задачи, включённой в пилот, запускайте
счётчик до подготовки и записывайте итог только после проверок.

Официальные WordPress-скиллы зафиксированы на конкретном commit `WordPress/agent-skills`. Они сейчас ориентированы на WordPress 7.0+, а проект работает на WordPress 6.9.7, поэтому version-sensitive API обязательно сверять с установленным core и исходниками проекта.

### Проверки по типу задачи

Для всех задач применяется `baseline_for_project_tasks`. При изменении кода или конфигурации добавьте `baseline_for_code_changes`. До редактирования и на итоговом diff запустите `wordpress-change-impact`, добавьте все требуемые им проверки и навыки. Неизвестный first-party путь требует ручной классификации и правила владения. Проверьте корректность, поддержку, ввод, права, nonce, escaping, секреты и границы данных. Упростите код в рамках задачи. Для first-party WordPress-кода выполните `make code-quality` (WPCS, PHPCompatibilityWP, PHPStan).

При изменении Newspaper/tagDiv используйте `newspaper-tagdiv` вместе с `wordpress-clean-code`. До прямой правки родительской темы или `td-*` найдите поддерживаемые точки расширения и запустите `.agents/skills/newspaper-tagdiv/scripts/audit_newspaper_change.py`. Для интерфейса проверяйте реальные сценарии с клавиатурой, touch и масштабированием. Нельзя отключать zoom, скрывать функции, отключать autosave, revisions, S3 или защиту ради прохождения тестов.

| Задача | Минимальные доказательства |
|---|---|
| Админ-панель, настройки, dashboard, таблицы и формы | Роли и capability, nonce/REST permissions, create/edit/filter/paginate/error/delete, keyboard, 320/768/1024/1440 px |
| Производительность wp-admin (`wordpress-admin-performance`), редактора, list table, media, AJAX/REST | Не менее 5 замеров до/после, одинаковые роль/данные/cache state, TTFB/interactive/SQL/memory/long tasks, функциональные и mobile checks |
| Редактор статей, TinyMCE/Gutenberg, autosave, revisions, media и shortcodes | Draft/autosave/revision/preview/publish, no-op `post_content`, роли, keyboard/mobile, S3 и frontend rendering |
| WP Rocket, Redis, Cloudflare/proxy cache, Perfmatters, AIOSEO, Wordfence, Redirection и обновления плагинов | Владеющий слой, targeted purge, cold/warm, anonymous/authenticated, CI, origin и оба RU-прокси, rollback. Не начинать диагностику с purge-all или Redis flush. |
| Интерфейс, тема, CSS/JS, адаптивность (`wordpress-responsive-experience`) | Functional parity, 320/390/768/1024/1440 px и промежуточные ширины, 200% zoom, touch/keyboard, real-content states, отсутствие горизонтального скролла/белых полос. Для `wordpress-typography-layout-system` проверить computed styles гостя и пользователя, `manacost-font-trim`, загрузку шрифтов и CLS. |
| Перенос страницы HearthPulse (мета, архетипы, матчапы, карты, тир-листы, библиотека ПС, косметика) в раздел hs-manacost.ru | `port_status.py` без ошибок, данные через `Manacost_Koloda_API` и cron-снимок, шапка/подвал темы, `audit_port_page.py` PASS в CI, `.ru` и `.com`, integration и браузер 320–1440 px |
| SEO, шаблоны страниц, мета и индексация | Каноникал только на `.ru`; `.com` остаётся noindex-зеркалом; изолированные фикстуры остаются noindex |
| Реклама, Playerok, Plausible и просмотры статей | Актуальный баннер на origin/Москва/Новосибирск, один tracker/pageview, CI без analytics, активная проверка только на одноразовой статье в CI. Пассивная проверка не создаёт событий в production. |
| Допуск материала к публикации, планированию или повторному выпуску (`wordpress-editorial-publish-gate`) | Полный evidence-манифест со статусом `READY`, CI-сценарий и rollback revision/commit |
| Приватность, согласия и персональные данные (`wordpress-privacy-consent`) | Карта данных, consent accept/refuse, retention/export/delete, redacted third-party requests |
| Доступность frontend, редактора и wp-admin (`wordpress-accessibility`) | Keyboard path, focus, axe/manual checks, 320/768/1024/1440 px, 200% zoom, no horizontal page scroll |
| Редизайн, дизайн-система и крупное изменение шаблонов | Для `wordpress-redesign-system` до реализации нужны аудит, 2–3 направления, выбор пользователя и валидный design contract. Проверить responsive и typography contracts, реальные состояния, visual, доступность, скорость и откат |
| Внешние API, Telegram, webhook, OAuth, S3 и embeds (`wordpress-external-integrations`) | Contract, timeout/401/429/5xx/duplicate/disable/recovery tests, безопасные повторы, идемпотентность, обезличенные логи, наблюдаемость, безопасная деградация и выключатель без секрета в Git |
| Производительность и кэширование | Измерение до/после, отсутствие регрессии LCP/INP/CLS, проверка origin и обоих RU-прокси |
| Полный аудит пользовательского качества | Реальный браузер и приоритизированный список измеримых проблем |
| Ошибка или production-инцидент | Воспроизведение → локализация → минимальный fix → regression test → smoke-check |
| Pipeline, nginx, deployment, Cloudflare и прокси | Изолированный CI первым, backup/rollback, `nginx -t`, проверка `.ru`, `.com`, origin, Москвы и Новосибирска |
| Изображения, одинаковые имена, WebP/AVIF, S3 и восстановление media | SHA256/MIME/dimensions, неизменный source image, sidecar, S3, modern/legacy Accept и оба RU-прокси. Не заменять оригинал оптимизированной версией. |
| Миграция БД или массовое изменение контента | Dry-run/count, idempotence, verified restore, bounded batch, CI и rollback |
| Выпуск, promotion или rollback | Разрешение, ревью и проверки SHA из PR, проверка группы, совпадение SHA main Quality и production, региональная проверка |
| Наблюдаемость и health-отчёт | Измеряемый интервал, cold/warm, cron/S3/backup/capacity, origin и регионы |
| Целостность опубликованного контента | Stored/rendered content, links/shortcodes/media/views, canonical/robots по хостам |

SEO-скиллы не имеют права превращать зеркало `.com` в конкурирующий индексируемый сайт. Performance-скиллы не имеют права отключать безопасность, корректность счётчиков, персонализацию или очистку кэша ради синтетического результата. Design-скиллы не имеют права ухудшать доступность или скорость.

## Границы данных и безопасности

- Не коммитить `.env`, `wp-config.php`, пароли, токены, cookies, сертификаты, приватные ключи, дампы БД, медиатеку, логи, кэши и резервные копии.
- Не копировать в Git содержимое S3/Object Storage и `wp-content/uploads`.
- В `config/wordpress-plugins.json` и `wordpress/plugins` хранятся только regular plugins со статусом `active` на production. Неактивные плагины не индексируются; MU-плагины версионируются отдельно в `wordpress/mu-plugins`, runtime drop-ins не коммитятся.
- Настройки, лицензионные ключи и runtime-состояние плагинов не входят в репозиторий. Плагины нельзя обновлять вместе с несвязанной задачей; commercial/tagDiv-пакеты нельзя публиковать вне приватного репозитория.
- Не выводить секреты в команды, CI-логи, issues, pull requests или документацию.
- Nginx-конфиги в `ops/nginx` являются версионированной конфигурацией. Их применение требует отдельной проверки `nginx -t`; обычный WordPress deployment их автоматически не заменяет.
- Прокси не получают отдельную копию WordPress: они обслуживают тот же origin. Pipeline очищает настроенные кэши и проверяет каждый edge отдельно.

## Обязательные проверки

После подготовки индекса проверьте итоговый кандидат двумя командами.

```bash
make check
/home/debian/server/tools/ai-quality/bin/ai-security-check staged
```

В CI выполните `./ops/smoke-check.sh ci`. После разрешённого выпуска проверьте результат `./ops/smoke-check.sh production` для выложенного SHA.

Для ручного deployment сначала использовать dry-run из `ops/deploy.sh`. Не обходить GitHub pipeline для обычных production-релизов.

## Контракты, integration и эксплуатационная безопасность

- При изменении post meta, options, shortcodes, AJAX/REST endpoints, cron hooks или capabilities выполнить `make contracts`, проверить diff `config/wordpress-contracts.json` и добавить поведенческий тест скрытой зависимости.
- При изменении публикации, редактора, media/S3, каноникалов, просмотров или cache purge обязательно выполнить `make integration`.
- При изменении Newspaper, CSS, frontend или `wp-admin` выполнить `make visual`; новые эталоны принимать только после ручного просмотра и генерировать в зафиксированном Playwright-контейнере.
- Обновляется только один regular plugin за изменение. Commercial и tagDiv/Newspaper обновляются вручную, сначала на изолированном стенде CI; production auto-update запрещён.
- Бэкап нельзя считать успешным только по exit code копирования: требуется свежий успешный restore-drill БД и независимой S3-копии. Production БД никогда не является целью тестового восстановления.
