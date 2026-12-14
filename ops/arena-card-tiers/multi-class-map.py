#!/usr/bin/env python3
"""Build the multi-class card map of the Arena card tier list.

The Arena card view gives one `cardClass` per card and `null` for dual-class cards, so the
tier list cannot tell which class pages such a card belongs on. HearthstoneJSON lists every
class of a card in `classes`; this script keeps the cards with two or more classes and writes
them as card id → class slugs (the page slugs: death-knight, demon-hunter, …) to
wordpress/mu-plugins/hs-arena-card-tiers/multi-class.json. The sync reads the map; pages never do.

Run after a new expansion or mini-set:

    python3 ops/arena-card-tiers/multi-class-map.py            # download and write
    python3 ops/arena-card-tiers/multi-class-map.py --file cards.json
    python3 ops/arena-card-tiers/multi-class-map.py --check    # exit 1 when the file is stale
"""

from __future__ import annotations

import argparse
import json
import sys
import urllib.request
from pathlib import Path

SOURCE = "https://api.hearthstonejson.com/v1/latest/enUS/cards.json"
ROOT = Path(__file__).resolve().parents[2]
TARGET = ROOT / "wordpress/mu-plugins/hs-arena-card-tiers/multi-class.json"
SLUGS = {
    "DEATHKNIGHT": "death-knight",
    "DEMONHUNTER": "demon-hunter",
    "DRUID": "druid",
    "HUNTER": "hunter",
    "MAGE": "mage",
    "PALADIN": "paladin",
    "PRIEST": "priest",
    "ROGUE": "rogue",
    "SHAMAN": "shaman",
    "WARLOCK": "warlock",
    "WARRIOR": "warrior",
}


def build(cards: list[dict]) -> dict[str, list[str]]:
    """Card id → sorted class slugs, for cards of two or more known classes."""
    found: dict[str, list[str]] = {}
    for card in cards:
        classes = sorted({SLUGS[name] for name in card.get("classes") or [] if name in SLUGS})
        if len(classes) > 1 and isinstance(card.get("id"), str):
            found[card["id"]] = classes
    return dict(sorted(found.items()))


def render(found: dict[str, list[str]]) -> str:
    lines = [f"  {json.dumps(key)}: {json.dumps(value)}" for key, value in found.items()]
    return "{\n" + ",\n".join(lines) + "\n}\n"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--file", help="saved cards.json instead of downloading it")
    parser.add_argument("--check", action="store_true", help="only compare with the committed map")
    args = parser.parse_args()
    if args.file:
        raw = Path(args.file).read_text(encoding="utf-8")
    else:
        request = urllib.request.Request(SOURCE, headers={"User-Agent": "multi-class-map"})
        with urllib.request.urlopen(request, timeout=60) as response:  # noqa: S310 - fixed https URL
            raw = response.read().decode("utf-8")
    cards = json.loads(raw)
    if not isinstance(cards, list) or len(cards) < 1000:
        print("unexpected card list", file=sys.stderr)
        return 2
    text = render(build(cards))
    if args.check:
        current = TARGET.read_text(encoding="utf-8") if TARGET.exists() else ""
        if current != text:
            print(f"{TARGET.relative_to(ROOT)} is stale; run without --check", file=sys.stderr)
            return 1
        return 0
    TARGET.write_text(text, encoding="utf-8")
    print(f"{len(build(cards))} multi-class cards → {TARGET.relative_to(ROOT)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
