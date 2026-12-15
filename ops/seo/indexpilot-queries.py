"""Read a local CSV of «Все запросы» from stdin and shortlist editorial topics."""
import argparse
import csv
import json
import sys

FIELDS = {"Запрос", "Раздел", "Тема", "Класс", "Архетип / тип", "Показы", "Клики", "Что проверить"}


CLASSES = {
    "Жрец": "zhrec", "Маг": "mag", "Шаман": "shaman", "Воин": "voin", "Охотник": "oxotnik",
    "Чернокнижник": "chernoknizhnik", "Разбойник": "razbojnik", "Рыцарь смерти": "death-knight",
    "Паладин": "paladin", "Друид": "druid", "Охотник на демонов": "oxotnik-na-demonov",
}


def topic(row, expanded):
    if row["Что проверить"] in {"Уточнить смысл", "Бренд отдельно", "Чужой бренд", "Отделить от HS"}:
        return None
    if row["Раздел"] == "Поля сражений" and row["Тема"] == "Сборки и стратегии":
        return "bg"
    if expanded and not row["Класс"] and not row["Архетип / тип"]:
        if row["Раздел"] == "Арена" and row["Тема"] in {"Режим и гайды", "Классы и мета", "Карты и драфт"}:
            return "arena"
        if row["Раздел"] == "Вольный" and row["Тема"] in {"Колоды", "Мета"}:
            return "wild"
    if row["Раздел"] != "Колоды без режима" or row["Архетип / тип"]:
        return None
    if row["Тема"] == "Колоды по классам" and (expanded or row["Класс"] == "Жрец"):
        if "rush royale" not in row["Запрос"].casefold():
            return CLASSES.get(row["Класс"])
    if row["Тема"] in {"Подбор колоды", "Топ колод"} and not row["Класс"]:
        return "decks"
    return None


def number(value):
    clean = value.replace("\xa0", "").replace("\u202f", "").replace(" ", "")
    if not clean.isdecimal():
        raise ValueError
    return int(clean)


def report(stream, expanded=False):
    rows = csv.reader(stream, strict=True)
    for _ in range(4):
        header = [cell.strip().lstrip("\ufeff") for cell in next(rows)]
        if FIELDS <= set(header) and all(header.count(field) == 1 for field in FIELDS):
            break
    else:
        raise ValueError
    seen = set()
    groups = {}
    clicks = unassigned = 0
    for cells in rows:
        if not any(cells):
            continue
        if len(cells) != len(header):
            raise ValueError
        row = dict(zip(header, (cell.strip() for cell in cells)))
        query = row["Запрос"].casefold()
        if not query or query in seen or len(seen) >= 100000 or len(query) > 512:
            raise ValueError
        seen.add(query)
        count = number(row["Клики"])
        views = number(row["Показы"])
        clicks += count
        key = topic(row, expanded)
        if not key:
            unassigned += 1
            continue
        group = groups.setdefault(key, dict(clicks=0, impressions=0, queries=[]))
        group["clicks"] += count
        group["impressions"] += views
        group["queries"].append((views, query))
    if not seen:
        raise ValueError
    for group in groups.values():
        group["size"] = len(group["queries"])
        group["queries"] = [q for _, q in sorted(group["queries"], reverse=True)[:10]]
    return dict(rows=len(seen), clicks=clicks, unassigned=unassigned, topics=groups)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--expanded", action="store_true", help="Include all classes, Arena and Wild")
    args = parser.parse_args()
    try:
        print(json.dumps(report(sys.stdin, args.expanded), ensure_ascii=False, indent=2))
    except (ValueError, KeyError, StopIteration, csv.Error):
        sys.exit("Проверьте заголовок, числовые поля и уникальность запросов в CSV «Все запросы».")
