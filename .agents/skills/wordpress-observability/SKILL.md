---
name: wordpress-observability
description: "Состояние hs-manacost.ru по уже работающим проверкам: доступность, 5xx, PHP-FPM, копии, S3, очередь, трафик, оценка сайта. Для вопросов «как сайт», «всё ли работает», отчётов и новых сигналов."
---

# Состояние сайта

Мониторинг уже есть. Сначала прочитайте его результат, потом измеряйте сами. Наблюдение ничего не меняет: кеш, службы и очереди остаются как есть.

## Начните с этого

```bash
.agents/skills/wordpress-observability/scripts/read-only-health.sh            # итог проверок, таймеры, место
.agents/skills/wordpress-observability/scripts/read-only-health.sh --probe    # ещё и запросы к production
```

Скрипт показывает последний итог healthcheck, время и результат служб копирования и S3, свободное место. Строка с ошибкой — отправная точка, а не диагноз.

## Где лежит ответ

| Вопрос | Источник |
|---|---|
| Доступен ли сайт, регионы, DNS, TLS, FPM | `/var/log/hs-manacost-healthcheck.log`, разбор в [availability-monitoring.md](../../../docs/operations/availability-monitoring.md) |
| Откуда 503: WAF или PHP | [wordfence-503-attribution.md](../../../docs/operations/wordfence-503-attribution.md), журнал `/var/www/httpd-logs/hs-manacost.ru.5xx-attribution.log` |
| Всплеск трафика и ботов | [traffic-guard.md](../../../docs/operations/traffic-guard.md) |
| Скорость и ошибки страниц | [site-audit.md](../../../docs/operations/site-audit.md) |
| Посещаемость | [plausible-report.md](../../../docs/operations/plausible-report.md) |
| Копии и восстановление | таймеры `server-backup-*` и `hs-manacost-restore-drill` |
| Картинки в S3 | `hs-manacost-s3-offload`, `hs-manacost-s3-backup`, [README](../../../ops/s3-offload/README.md) |
| Скорость выкладки | [ci-release.md](../../../docs/operations/ci-release.md) |

## Как делать вывод

1. Назовите вопрос, период в UTC и с чем сравниваете.
2. Возьмите готовый сигнал. Собственный запрос нужен, когда сигнала нет или он противоречит жалобе.
3. Сравнивайте одинаковое: тот же адрес, регион, гость или вошедший, холодный или тёплый кеш.
4. Одна метрика показывает место, а не причину. Причину подтверждает второй независимый сигнал.

Готово, когда для каждого утверждения есть число, время и источник, а непроверенные регионы названы.

## Новый сигнал

Сначала посмотрите, нельзя ли расширить `ops/monitoring/hs-manacost-healthcheck.sh` или существующий отчёт. У нового сигнала есть порог, владелец и действие при срабатывании. Установка файлов из `ops/monitoring` на сервер — отдельное поручение, обычная выкладка их не ставит.

В журналы и отчёты не попадают IP, cookies, параметры адресов, тексты форм и ключи.

## Отчёт

Состояние одной строкой, что видит читатель, числа с источником и временем, первый неисправный слой, что сделать дальше, чего проверить не удалось. Если что-то сломано, продолжайте по `wordpress-incident-response`.
