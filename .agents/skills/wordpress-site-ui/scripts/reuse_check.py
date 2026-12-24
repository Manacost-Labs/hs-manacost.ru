#!/usr/bin/env python3
"""Подсказки о повторах готовых компонентов и отклонённых владельцем приёмах в добавленных строках."""
from __future__ import annotations

import argparse
import re
import subprocess
import sys
from pathlib import Path

PUBLIC = re.compile(r"^wordpress/(?:mu-plugins|plugins/(?:manacost-|hs-|wp-manacost-))[^\0]*\.(?:css|js|php)$")
SKIPPED = re.compile(r"(?:^|/)(?:admin|editor|patterns|critical-)[^/]*$|/admin/|\.min\.|hs-editor|hs-admin|hs-manacost-reader/")

# Имя, расширения, выражение, владелец (его файлы не проверяются), совет.
RULES = (
    ("шапка", "css", r"\.[\w-]*(?:-band|-masthead|__crumbs)\b[^{};]*\{", "hs-manacost-category-archive/",
     "Шапка раздела уже есть: HS_Archetypes_Render_Parts::masthead()"),
    ("плитка карты", "css", r"\.hs-alg-tile\b[^{};]*\{", "hs-card-tile/",
     "Вид плитки меняется в hs-card-tile/tile.css, цифры ставятся рядом с ней"),
    ("плитка карты", "php", r"art\.hearthstonejson\.com/v1/tiles", "hs-card-tile/",
     "Карту строкой выводит HS_Card_Tile::html()"),
    ("таблетка", "css", r"border-radius:\s*(?:9{2,}|1\d\d|50v)", "",
     "Таблетки и чипы владелец отклоняет. Для полосы данных это допустимо"),
    ("крупная тень", "css", r"box-shadow:[^;]*\s\d+px\s(?:2[4-9]|[3-9]\d)px", "",
     "Карточки и кнопки без крупной тени. Для всплывающего окна это допустимо"),
    ("перезагрузка", "js", r"location\.reload\(", "hs-soft-nav/",
     "Выбор меняет часть страницы через hs-soft-nav"),
    ("стрелка", "css", r"content:\s*[\"'](?:[→›»▸▶❯]|\\(?:2192|203a|25b8|276f))", "",
     "Стрелки-символы владелец отклоняет"),
    ("шрифт", "css", r"@font-face", "",
     "Страницы наследуют локальный шрифт темы"),
    ("числа", "php", r"function\s+(?:plural|pct|signed)\s*\(", "hs-archetypes/",
     "Склонения, проценты и разницу считает HS_Archetypes_Render_Parts"),
)


def findings(path: str, line: str) -> list[tuple[str, str]]:
    """Сработавшие правила для одной добавленной строки публичного файла."""
    if not PUBLIC.match(path) or SKIPPED.search(path.removeprefix("wordpress/")):
        return []
    suffix = path.rsplit(".", 1)[-1]
    return [(name, advice) for name, kind, pattern, owner, advice in RULES
            if kind == suffix and not (owner and owner in path) and re.search(pattern, line)]


def added_lines(diff: str):
    """Файл, номер и текст каждой добавленной строки unified diff."""
    path, number = "", 0
    for line in diff.splitlines():
        if line.startswith("+++ "):
            path = line[6:] if line.startswith("+++ b/") else ""
        elif line.startswith("@@"):
            number = int(re.search(r"\+(\d+)", line).group(1)) - 1
        elif line.startswith("+"):
            number += 1
            yield path, number, line[1:]


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base", default="origin/main", help="с чем сравнивать рабочую копию")
    parser.add_argument("--head", help="проверить готовый коммит вместо рабочей копии")
    args = parser.parse_args()
    root = Path(subprocess.check_output(["git", "rev-parse", "--show-toplevel"], text=True).strip())
    git = ["git", "-C", str(root), "-c", "core.quotepath=off"]
    base = subprocess.check_output([*git, "merge-base", args.base, args.head or "HEAD"], text=True).strip()
    revisions = [base, args.head] if args.head else [base]
    lines = list(added_lines(subprocess.check_output([*git, "diff", "-U0", "--no-ext-diff", *revisions, "--"], text=True)))
    if not args.head:
        new = subprocess.check_output([*git, "ls-files", "--others", "--exclude-standard", "--", "wordpress"], text=True)
        for name in filter(PUBLIC.match, new.splitlines()):
            text = (root / name).read_text(encoding="utf-8", errors="replace")
            lines += [(name, number, line) for number, line in enumerate(text.splitlines(), 1)]
    css = sum(1 for path, _, line in lines if path.endswith(".css") and PUBLIC.match(path) and line.strip())
    count = 0
    for path, number, line in lines:
        for name, advice in findings(path, line):
            count += 1
            print(f"{path}:{number}: {name}. {advice}")
    print(f"Новых строк публичного CSS {css}, подсказок {count}. Каждую исправьте или объясните в отчёте.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
