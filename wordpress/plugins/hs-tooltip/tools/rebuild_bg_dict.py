"""Локальный rebuild hs_bgs_dictionary.json — зеркало логики
hs_smart_tooltip_rebuild_bgs_dictionary() из основного плагина.

Используется когда WP-Cron / админ-кнопка недоступны (dev-окружение).
"""

from __future__ import annotations

import json
import os
import re
import shutil
import sys
import urllib.request
from pathlib import Path

API_URL = "https://api.hearthstonejson.com/v1/latest/ruRU/cards.json"
BLIZZARD_BG_HEROES_URL = "https://hearthstone.blizzard.com/ru-ru/api/cards?locale=ru_RU&gameMode=battlegrounds&type=hero&pageSize=100&page={page}"
ART_BASE = "https://art.hearthstonejson.com/v1/bgs/latest/ruRU/256x/"
RENDER_BASE = "https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/"
SQUARE_ART_BASE = "https://art.hearthstonejson.com/v1/256x/"
CLOUDFRONT_RE = re.compile(r"^https://d15f34w2p8l1cc\.cloudfront\.net/hearthstone/[a-f0-9]{64}\.(?:png|webp|jpe?g)$")

KEEP_TYPES = {
    "MINION",
    "HERO",
    "SPELL",
    "BATTLEGROUND_SPELL",
    "BATTLEGROUND_ANOMALY",
    "BATTLEGROUND_TRINKET",
    "BATTLEGROUND_QUEST_REWARD",
}

TECH_TO_RARITY = {
    1: "common",
    2: "common",
    3: "rare",
    4: "rare",
    5: "epic",
    6: "legendary",
    7: "legendary",
}


def fetch_blizzard_bg_heroes() -> dict[int, str]:
    heroes: dict[int, str] = {}
    for page in range(1, 11):
        try:
            req = urllib.request.Request(
                BLIZZARD_BG_HEROES_URL.format(page=page),
                headers={"User-Agent": "HS-Smart-Tooltip-rebuild/1.0", "Accept": "application/json"},
            )
            with urllib.request.urlopen(req, timeout=15) as resp:
                if resp.status != 200:
                    return {}
                data = json.load(resp)
            if not isinstance(data, dict) or not isinstance(data.get("cards"), list):
                return {}
            for card in data["cards"]:
                if not isinstance(card, dict) or not isinstance(card.get("id"), int):
                    continue
                bg = card.get("battlegrounds") if isinstance(card.get("battlegrounds"), dict) else {}
                candidates = (bg.get("image"), card.get("image"))
                url = next((c for c in candidates if isinstance(c, str) and CLOUDFRONT_RE.match(c)), "")
                if url:
                    heroes[card["id"]] = url
            page_count = int(data.get("pageCount") or 1)
        except Exception:
            return {}
        if page >= page_count:
            break
    return heroes


def bg_card_image(cid: str, card_type: str, dbf_id: int, blizzard_heroes: dict[int, str]) -> str:
    if card_type == "HERO":
        if dbf_id > 0 and dbf_id in blizzard_heroes:
            return blizzard_heroes[dbf_id]
        return SQUARE_ART_BASE + cid + ".webp"
    if cid.lower().startswith("tb_baconups_"):
        return RENDER_BASE + cid + ".png"
    return ART_BASE + cid + ".png"


def main() -> int:
    plugin_dir = Path(__file__).resolve().parent.parent
    out = plugin_dir / "hs_bgs_dictionary.json"
    bak = plugin_dir / "hs_bgs_dictionary.bak.json"
    tmp = plugin_dir / "hs_bgs_dictionary.json.tmp"

    print(f"Fetching {API_URL} ...")
    req = urllib.request.Request(
        API_URL, headers={"User-Agent": "HS-Smart-Tooltip-rebuild/1.0"}
    )
    with urllib.request.urlopen(req, timeout=120) as resp:
        if resp.status != 200:
            print(f"HTTP {resp.status}", file=sys.stderr)
            return 2
        cards = json.load(resp)
    print(f"  got {len(cards)} cards")
    blizzard_heroes = fetch_blizzard_bg_heroes()
    print(f"  got {len(blizzard_heroes)} Blizzard BG hero portraits")

    by_id: dict[str, dict] = {}
    for c in cards:
        if not isinstance(c, dict):
            continue
        if c.get("set") != "BATTLEGROUNDS":
            continue
        t = c.get("type") or ""
        if t not in KEEP_TYPES:
            continue
        cid = c.get("id") or ""
        name = c.get("name") or ""
        if not cid or not name:
            continue
        tech = int(c.get("techLevel") or 0)
        dbf_id = int(c.get("dbfId") or 0)
        rarity = TECH_TO_RARITY.get(tech, "common")
        by_id[cid] = {
            "img": bg_card_image(cid, t, dbf_id, blizzard_heroes),
            "rarity": rarity,
            "name": name,
            "type": t,
            "techLevel": tech,
        }

    for cid, entry in by_id.items():
        if entry.get("type") == "HERO":
            continue
        skin_pos = cid.find("_SKIN_")
        if skin_pos != -1:
            skin_base = cid[:skin_pos]
            if skin_base in by_id and by_id[skin_base].get("img"):
                entry["img"] = by_id[skin_base]["img"]
                continue
        if cid.endswith("_G"):
            base = cid[:-2]
            if base in by_id and by_id[base].get("img"):
                entry["img"] = by_id[base]["img"]

    if not by_id:
        print("no BG cards", file=sys.stderr)
        return 3

    print(f"BG cards after filter: {len(by_id)}")

    if out.exists():
        try:
            with out.open("r", encoding="utf-8") as f:
                prev = json.load(f)
            prev_count = len(prev.get("by_id", {})) if isinstance(prev, dict) else 0
        except Exception:
            prev_count = 0
        if prev_count > 0 and len(by_id) < int(prev_count * 0.5):
            print(
                f"health-check failed: {len(by_id)} < 50% of previous {prev_count}",
                file=sys.stderr,
            )
            return 4
        shutil.copyfile(out, bak)
        print(f"backup -> {bak.name}")

    with tmp.open("w", encoding="utf-8") as f:
        json.dump({"by_id": by_id}, f, ensure_ascii=False, separators=(",", ":"))
    os.replace(tmp, out)
    print(f"wrote {out.name} ({out.stat().st_size:,} bytes, {len(by_id)} cards)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
