# Новые патчноуты Blizzard → отдельные сессии T3

Проверка без запуска сессий, записи состояния или установки служб из корня репозитория
под пользователем debian. Нужны Linux с systemd --user, Python 3.11+ со SQLite,
доступ к HTTPS Blizzard, работающий t3-ssh-server и зарегистрированный в нём проект
/srv/projects/wordpress/hs-manacost.ru с доступом к origin/main и настроенным провайдером.

```bash
set -eu
t3=$(readlink -e "/proc/$(systemctl --user show -p MainPID --value t3-ssh-server.service)/exe")
"$t3" thread start --help
python3 ops/patch-news/patch_news.py --t3 "$t3"
python3 -m unittest discover -s tests -p test_patch_news.py
```

Первая команда T3 должна показывать поддержку --worktree и стандартного ввода.
Вторая команда проверяет доступ к проекту через thread list и показывает тройки
[время публикации в мс UTC, ID, версия]. Ответы CLI и содержимое новостей не логируются.

## Установка после согласования

В том же shell из проверенной ревизии запустить один раз. Ссылка закрепляет
текущий исполняемый файл T3. После обновления T3 повторить проверку и обновить
ссылку. Проверить loginctl show-user debian -p Linger для работы без открытого SSH.

```bash
app="$HOME/.local/share/hs-patch-news"
units="$HOME/.config/systemd/user"
install -d -m 700 "$app"
mkdir -p "$units"
install -m 600 ops/patch-news/{patch_news.py,task.md} "$app/"
ln -sfn "$t3" "$app/t3"
install -m 644 ops/patch-news/hs-patch-news.{service,timer} "$units/"
systemctl --user daemon-reload
systemctl --user start hs-patch-news.service
journalctl --user -u hs-patch-news.service -n 10 --no-pager
systemctl --user enable --now hs-patch-news.timer
systemctl --user list-timers hs-patch-news.timer
```

При первом успешном чтении появится baseline established, уже опубликованные
материалы пропускаются. Существующий журнал при переустановке сохраняется.
Проверка раз в пять минут получает первую страницу (12 статей) официального
API страницы https://hearthstone.blizzard.com/en-us/news/. Источник времени —
publish, не время последней правки. Распознаются английские заголовки вида
37.2.2 Patch Notes, включая префикс [Updated 9/29/2026]. Анонсы, заметки о
старте сезона и материалы с одним только тегом patch пропускаются. При смене
формата заголовков сверить вывод проверки с сайтом. После простоя учитываются
только публикации за последние 24 часа, максимум одна за запуск.

При старте T3 получает только шаблон task.md с числовыми ID и версией.
Создаётся отдельное рабочее дерево от origin/main. Успех CLI подтверждает
запуск, готовность работы проверяется в T3. Полномочия агента определяются
настройками проекта, шаблон сам по себе не изолирует процесс. Для подготовки
пакетов нужны ресурсы и библиотеки из ../card-render/README.md. Шаблон
ограничивает работу локальным черновиком, переводом и подготовкой заданий
рендера. Платный Colab, публикация карт и статьи требуют отдельного решения.

## Сбой и остановка

Отключить новые запуски командой
`systemctl --user disable --now hs-patch-news.timer`. Уже начатый запуск
проверить отдельно. При ошибке чтения ленты или проверки T3 повтор произойдёт
при следующем срабатывании. Перенаправления запрещены. При таймауте или
непонятном результате старта повтор блокируется, даже после перезагрузки.

```bash
db="$HOME/.local/state/hs-patch-news/journal.db"
sqlite3 -readonly "$db" 'SELECT article, version, status, thread FROM events ORDER BY rowid DESC LIMIT 20'
```

При unknown остановить таймер и дождаться завершения службы. Найти в T3
заголовок с Blizzard и ID. Если сессия существует, для конкретного article
заменить status на started и записать UUID в thread. Удалять только одну
запись unknown допустимо лишь после подтверждения отсутствия запуска, иначе
образуется дубль. При истёкшем 24-часовом окне материал обработать вручную.
Не удалять базу для повторной отправки. После сверки включить таймер.
Для отката оставить таймер выключенным и сохранить журнал.
