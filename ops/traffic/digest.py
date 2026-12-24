"""The morning message for the owner and the networks that wait for the owner's decision."""

from collections import Counter, defaultdict
from datetime import timedelta

from .alerts import phones, robots
from .classify import HUMAN
from .networks import CURATED

DAYS = ("понедельник", "вторник", "среду", "четверг", "пятницу", "субботу", "воскресенье")
MONTHS = ("января", "февраля", "марта", "апреля", "мая", "июня", "июля", "августа", "сентября", "октября", "ноября", "декабря")
# One place may arrive under several addresses.
SOURCES = {"прямой заход": "напрямую", "vk": "ВКонтакте", "yandex": "Яндекс", "ya.ru": "Яндекс", "telegram": "Telegram", "t.me": "Telegram", "youtube": "YouTube"}
WEEK, MONTH, CROWD, MORNING = 7, 30, 200, 9


def whole(reports, today, count):
    """The last finished days with logs, or nothing when one of them is missing."""
    days = [reports.get(str(today - timedelta(days=back))) for back in range(1, count + 1)]
    return days if all(d and d["mode"] == "full" and "remote" in d["plausible"] for d in days) else []


def candidates(reports, today):
    """Data-centre networks that brought two hundred robots in a week and not one reader."""
    found, names = defaultdict(Counter), {}
    for report in reversed(whole(reports, today, WEEK)):
        for key, counts in report["plausible"]["remote"]:
            name, number, _ = key.rsplit("|", 2)
            found[number].update(counts)
            names[number] = name
    rows = [[names[k], k, robots(c), c.total() - robots(c)] for k, c in found.items()
            if robots(c) >= CROWD and not c[HUMAN] and k.removeprefix("AS") not in CURATED["refuse"]]
    return sorted(rows, key=lambda row: -row[2])


def idle(reports, today):
    """Refused networks that sent nothing for a month, so their entry can go."""
    seen = [reports.get(str(today - timedelta(days=back)), {}).get("guard") for back in range(1, MONTH + 1)]
    # On a day without a single refused network the rule itself was off.
    works = all(day and any(map(str.isdigit, day["networks"])) for day in seen)
    return [[name, f"AS{asn}"] for asn, name in CURATED["refuse"].items() if works and not any(asn in day["networks"] for day in seen)]


def number(value):
    return f"{value:,.0f}".replace(",", " ")


def change(now, before):
    percent = round(100 * (now / before - 1)) if before else 0
    return f", {percent:+d}% к прошлой неделе".replace("-", "−") if percent else ", как неделю назад" if before else ""


def digest(reports, now, titles):
    """One message a day about the day before, as an item of the warnings list."""
    day = now.date() - timedelta(days=1)
    report, before = reports.get(str(day)), reports.get(str(day - timedelta(days=WEEK)))
    if now.hour < MORNING or not report or not report["final"]:
        return []
    data = report["plausible"]
    live, visitors = data["live"], data["visitors"]
    past = lambda pick: pick(before) if before else 0
    share = lambda r: 100 * robots(r["plausible"]["visitors"]) / max(sum(r["plausible"]["visitors"].values()), 1)
    lines = [f"Живая аудитория hs-manacost.ru за {DAYS[day.weekday()]}, {day.day} {MONTHS[day.month - 1]}", "",
             f"Живых ≈ {number(live['middle'])} (от {number(live['low'])} до {number(live['high'])}){change(live['middle'], past(lambda r: r['plausible']['live']['middle']))}",
             f"С телефонов {number(phones(report))}{change(phones(report), past(phones))}. Роботов там почти нет, это проверка счёта.",
             # Without logs most robots of a day stay unseen, so its share can't be compared.
             f"Роботы и подозрительные: {share(report):.0f}% посетителей" + (f", неделю назад {share(before):.0f}%" if before and before["mode"] == "full" else "")]
    came = Counter()
    for name, counts in data["sources"]:
        came[next((title for part, title in SOURCES.items() if part in name.lower()), name)] += counts.get(HUMAN, 0)
    del came["Остальные"]
    if visitors[HUMAN]:
        lines += ["", "Откуда: " + ", ".join(f"{name} {100 * count / visitors[HUMAN]:.0f}%" for name, count in came.most_common(4) if count)]
    read = [(titles[path], row[0]) for path, row in data.get("articles", ()) if titles.get(path)][:5]
    if read:
        lines += ["", "Что читали:", *(f"{i}. {title} ({number(count)})" for i, (title, count) in enumerate(read, 1))]
    if guard := report.get("guard"):
        total, refused = sum(guard["requests"].values()), sum(guard["refused"].values())
        # A refused reader never reaches the counter, so only the button on the refusal page can tell.
        lines += ["", f"Правила против роботов отклонили запросов: {number(refused)}. Об ошибке с закрытой страницы сообщили: {guard['appeals']}."
                  if refused else f"Правила против роботов записали, не блокируя, запросов: {number(total)}. "
                                  f"Живых посетителей среди них: {guard['clients'][HUMAN]}."]
    if day.weekday() == 6 and (rows := candidates(reports, now.date())):
        lines += ["", "Новые сети для списка отказа, нужно ваше решение:",
                  *(f"{name} ({asn}): {number(count)} роботов за неделю, ни одного живого" + (f", неопределённых {number(unclear)}" if unclear else "")
                    for name, asn, count, unclear in rows[:6])]
    return [{"id": f"{now.date()}:digest", "day": str(day), "kind": "digest", "title": "", "text": "\n".join(lines)}]
