"""Warnings for the owner. They only inform: nothing here limits, blocks or unblocks a visitor.

Every threshold is a margin over what the previous days really looked like, plus
a floor that keeps a quiet night from raising an alarm.
"""

from datetime import timedelta
from statistics import median

from .classify import AUTOMATED, CLASSES, HUMAN, SUSPICIOUS, VERIFIED

ROBOTS = (AUTOMATED, SUSPICIOUS)
PAST, ENOUGH = 14, 4
# Out of 170 days four fell below this share of the same weekday in the month before.
PHONES = 0.55


def spread(values):
    """The usual value and how far an ordinary day strays from it."""
    middle = median(values)
    return middle, 1.4826 * median(abs(v - middle) for v in values)


def high(values):
    return sorted(values)[int(0.95 * (len(values) - 1))]


def robots(counts):
    return sum(counts.get(name, 0) for name in ROBOTS)


def bounce(report, name=None):
    data = report["plausible"]
    names = [name] if name else CLASSES
    visits = sum(data["visits"][n] for n in names)
    return (100 * sum(data["bounces"][n] for n in names) / visits if visits else 0), visits


def phones(report):
    """Visitors with a phone, whatever their class: robots there are one in five hundred."""
    return sum(dict(report["plausible"]["devices"]).get("Mobile", {}).values())


def table(rows):
    return {name: counts for name, counts in rows if name != "Остальные"}


def evaluate(reports, now, rules=None):
    today, hour = str(now.date()), now.hour
    yesterday = str(now.date() - timedelta(days=1))
    past = [reports[d] for d in sorted(reports) if d < today and reports[d]["mode"] == "full"][-PAST:]
    if today not in reports or len(past) < ENOUGH:
        return []
    current, found = reports[today], []

    def warn(kind, name, title, text):
        found.append({"id": f"{today}:{kind}:{name}", "day": today, "kind": kind, "title": title, "text": text})

    # Just after midnight the last full hour belongs to yesterday.
    recent, last, span = (current, hour - 1, f"С {hour - 1}:00 до {hour}:00 МСК") if hour else (
        reports.get(yesterday), 23, "Вчера с 23:00 до 24:00 МСК")
    if recent and recent["mode"] == "full":
        for kind, source, floor, noun in (
                ("visitors", lambda r: r["plausible"]["hours"], 150, "посетителей"),
                ("requests", lambda r: r.get("http", {}).get("hours"), 4000, "запросов страниц")):
            series = [sum(source(r)[n][h] for n in ROBOTS) for r in past if source(r) for h in range(24)]
            value = sum(source(recent)[n][last] for n in ROBOTS) if source(recent) else 0
            limit = max(floor, 1.5 * high(series)) if series else floor
            if value > limit:
                warn("automation", kind, "Рост автоматизированного трафика",
                     f"{span} {value} {noun} от роботов и подозрительных. Обычный потолок часа {high(series)}.")

    if "on" in ((rules or {}).get(name) for name in ("networks", "catalog", "headers")) and "guard" in current:
        guard = current["guard"]
        people, search, appeals = guard["refused"][HUMAN], guard.get("trusted", 0), guard["appeals"]
        if people or search or appeals:
            warn("guard", "networks", "Правило отказа задело не робота",
                 f"За сегодня об ошибке сообщили с закрытой страницы: {appeals}. Отказано живым посетителям: {people}, настоящим роботам поиска и ответов ИИ: {search}. "
                 "Если отказано роботам, сначала обновите списки командой ops.traffic.guard и перезагрузите nginx: их адреса меняются. Если не помогло, отключите "
                 "правило networks, catalog или headers в /etc/nginx/hs-traffic/mode.conf и перезагрузите nginx. Какое сработало, видно в hs-manacost.ru.guard.log.")
    http = current.get("http", {})
    refused, search = http.get("status", {}).get("429", {}).get(HUMAN, 0), http.get("searchLimited", 0)
    if "on" in ((rules or {}).get("pages"), (rules or {}).get("filters")) and max(refused, search) > 10:
        warn("guard", "limits", "Лимиты задевают людей или поисковики",
             f"За сегодня отказы 429 получили живые посетители: {refused}, настоящие роботы поиска и ответов ИИ: {search}. Граница 10. "
             "Отключите правила pages и filters в /etc/nginx/hs-traffic/mode.conf и перезагрузите nginx.")

    same = [reports.get(str(now.date() - timedelta(days=1 + 7 * week))) for week in range(5)]
    if hour >= 6 and all(same):
        value, usual = phones(same[0]), median(map(phones, same[1:]))
        if usual >= 500 and value < PHONES * usual:
            warn("phones", yesterday, "Посетителей с телефонов стало заметно меньше",
                 f"За {yesterday} их {value}, обычно в этот день недели {usual:.0f}. Роботов с телефонов почти нет, "
                 "поэтому проверьте, не закрывает ли сайт людей новое правило или сбой.")

    pages = [{**table(r["plausible"]["pagesRobots"]), **table(r["plausible"]["pagesHuman"])} for r in past[-7:]]
    for name, counts in {**table(current["plausible"]["pagesRobots"]), **table(current["plausible"]["pagesHuman"])}.items():
        value = sum(counts.values())
        usual = median(sum(p.get(name, {}).values()) for p in pages)
        share = 100 * robots(counts) / max(value, 1)
        # A fresh article grows from nothing thanks to its readers. That is news, not an anomaly.
        if name != "/" and value >= 400 and value >= 5 * max(usual, 60) and (usual >= 60 or share >= 25):
            before = f"обычно {usual:.0f}" if usual else "раньше не входила в самые открываемые"
            warn("page", name, "Аномальный рост одной страницы",
                 f"{name}: {value} просмотров за сегодня, {before}. Роботы и подозрительные {share:.0f}%.")

    for kind, source, floor, noun in (("visitors", "plausible", 400, "посетителей"), ("requests", "http", 15000, "запросов страниц")):
        before = [table(r[source]["networks"]) for r in past[-7:] if source in r]
        for name, counts in table(current.get(source, {}).get("networks", [])).items():
            label, number, sort = name.rsplit("|", 2)
            value, usual = robots(counts), max((robots(b.get(name, {})) for b in before), default=0)
            if sort in ("hosting", "proxy") and value >= floor and value >= 2.5 * usual:
                warn("network", f"{kind}:{number}", "Массовые запросы из одной сети",
                     f"{label} ({number}): {value} {noun} за сегодня. Раньше не больше {usual} в день.")

    if hour >= 12:
        for name, label, floor in ((None, "всех посетителей", 12), (HUMAN, "живых посетителей", 5)):
            value, visits = bounce(current, name)
            middle, usual = spread([bounce(r, name)[0] for r in past])
            if visits >= 1500 and abs(value - middle) > max(floor, 4 * usual):
                warn("bounce", name or "all", "Резкое изменение отказов",
                     f"Доля отказов {label} сегодня {value:.0f}%, обычно {middle:.0f}%.")

    beyond = current.get("http", {}).get("beyond", 0)
    if beyond or current.get("quality", {}).get("trackerCut"):
        warn("flood", "requests", "Запросов больше, чем служба разбирает",
             f"{beyond} запросов за сегодня посчитаны без разбора и показаны как неопределённые."
             if beyond else "Событий счётчика за сегодня больше 300 000. У последних посетителей не определена сеть.")

    ratio = lambda r: r["plausible"]["live"]["middle"] / r["metrica"]["people"]["users"]
    known = [r for r in past if r.get("metrica", {}).get("people", {}).get("users", 0) >= 500]
    if hour >= 6 and len(known) > ENOUGH and known[-1]["day"] == yesterday:
        value, usual = ratio(known[-1]), median(map(ratio, known[:-1]))
        if abs(value / usual - 1) > 0.25:
            warn("systems", yesterday, "Plausible и Метрика разошлись",
                 f"За {yesterday} живых по Plausible в {value:.2f} раза от Метрики, обычно в {usual:.2f}. "
                 "Проверьте, что оба счётчика загружаются.")

    loads = [sum(r["load"]["hours"][n][h] for n in (*ROBOTS, VERIFIED)) for r in past if "load" in r for h in range(24)]
    if recent and len(loads) >= 24 * ENOUGH and "load" in recent:
        value = sum(recent["load"]["hours"][n][last] for n in (*ROBOTS, VERIFIED))
        if value > max(900, 1.5 * high(loads)):
            warn("load", "php", "Рост нагрузки от автоматизации",
                 f"{span} роботы и подозрительные заняли PHP на {value} с. Обычный потолок часа {high(loads)} с.")
    return found
