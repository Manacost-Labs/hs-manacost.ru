#!/usr/bin/env python3
"""Build the pictures of the header menu: class pictures of the Arena dropdown (hs-manacost-site-header/classes/) and
banners of the other dropdowns (hs-manacost-nav-menu/tiles/).

A class picture is the official hero portrait of the class (Murloc Tidehunter for neutral cards, as the neutral crest of
the card tier list): 288x144, about twice a desktop tile (150-160 px wide), at most 6 KB. A banner is the art of a card
that fits its page («Потасовка» for Tavern Brawls, «Инженер-новичок» for beginners): 480x210, at most 18 KB. The art is
downloaded once from art.hearthstonejson.com, cropped around the face, softened a little and saved as WebP. The files are
committed; the site never fetches the originals. Run it again only to change the art or the size:

    python3 ops/site-header/build-class-art.py            # download, crop, write, print sizes
    python3 ops/site-header/build-class-art.py --check    # verify the committed files (size, dimensions, budget)

Needs Pillow with WebP support. Downloads go to a fresh temporary directory and are read as images only.
"""

from __future__ import annotations

import argparse
import io
import sys
import tempfile
import urllib.request
from pathlib import Path
from typing import NamedTuple

from PIL import Image, ImageFilter

ROOT = Path(__file__).resolve().parents[2]
SOURCE = "https://art.hearthstonejson.com/v1/512x/{card}.jpg"
FLOOR = 40  # lowest quality tried; a file still over the budget fails --check


class Art(NamedTuple):
    folder: Path
    size: tuple[int, int]
    quality: int  # tried first
    budget: int  # bytes per file
    kept: frozenset[str]  # pictures of the folder that were made by hand
    crops: dict[str, tuple[str, int, int, int]]  # tree name => card id; left, top and width of the crop in 512x512


CLASSES = Art(ROOT / "wordpress/mu-plugins/hs-manacost-site-header/classes", (288, 144), 60, 6 * 1024, frozenset(), {
    "deathknight": ("HERO_11", 0, 0, 512),
    "demonhunter": ("HERO_10", 0, 40, 512),
    "druid": ("HERO_06", 0, 70, 512),
    "hunter": ("HERO_05", 0, 15, 512),
    "mage": ("HERO_08", 0, 30, 512),
    "paladin": ("HERO_04", 0, 20, 512),
    "priest": ("HERO_09", 0, 30, 512),
    "rogue": ("HERO_03", 0, 40, 512),
    "shaman": ("HERO_02", 0, 20, 512),
    "warlock": ("HERO_07", 0, 50, 512),
    "warrior": ("HERO_01", 0, 30, 512),
    "neutral": ("EX1_506", 0, 60, 512),
})
BANNERS = Art(ROOT / "wordpress/mu-plugins/hs-manacost-nav-menu/tiles", (480, 210), 78, 18 * 1024, frozenset({"games", "heroes", "seasons", "strategies", "timewarp"}), {
    "wild": ("LOE_011", 70, 48, 385),
    "collections": ("LOOT_357", 64, 18, 382),
    "fun-decks": ("OG_134", 68, 120, 372),
    "streamers": ("ETC_080", 74, 50, 378),
    "meta": ("NEW1_030", 62, 60, 395),
    "archetypes": ("EX1_016", 4, 20, 480),
    "library": ("KAR_009", 66, 78, 378),
    "expansions": ("EX1_561", 26, 20, 404),
    "newbies": ("EX1_015", 0, 50, 500),
    "brawls": ("EX1_407", 4, 130, 500),
    "authors": ("LOE_079", 46, 60, 440),
    "guides": ("EX1_100", 36, 40, 424),
})
SETS = (CLASSES, BANNERS)


def fetch(card: str, folder: Path) -> Image.Image:
    url = SOURCE.format(card=card)
    request = urllib.request.Request(url, headers={"User-Agent": "class-art-builder/1"})
    with urllib.request.urlopen(request, timeout=30) as response:  # noqa: S310 - fixed https host
        data = response.read(4 * 1024 * 1024)
    (folder / f"{card}.jpg").write_bytes(data)
    image = Image.open(io.BytesIO(data))
    image.load()
    if image.size != (512, 512):
        raise SystemExit(f"{card}: unexpected size {image.size}")
    return image.convert("RGB")


def encode(image: Image.Image, quality: int, budget: int) -> bytes:
    while True:
        buffer = io.BytesIO()
        image.save(buffer, "WEBP", quality=quality, method=6)
        data = buffer.getvalue()
        if len(data) <= budget or quality <= FLOOR:
            return data
        quality -= 4


def build() -> int:
    total = 0
    with tempfile.TemporaryDirectory(prefix="class-art-") as tmp:
        for art in SETS:
            art.folder.mkdir(parents=True, exist_ok=True)
            for name, (card, left, top, width) in art.crops.items():
                height = round(width * art.size[1] / art.size[0])
                crop = fetch(card, Path(tmp)).crop((left, top, left + width, top + height))
                data = encode(crop.resize(art.size, Image.LANCZOS).filter(ImageFilter.GaussianBlur(0.5)), art.quality, art.budget)
                (art.folder / f"{name}.webp").write_bytes(data)
                total += len(data)
                print(f"{name:12} {card:8} {len(data):5} bytes")
    print(f"total {total} bytes")
    return check()


def check() -> int:
    problems = []
    for art in SETS:
        for name in art.crops:
            path = art.folder / f"{name}.webp"
            if not path.is_file():
                problems.append(f"{path} is missing")
                continue
            with Image.open(path) as image:
                if image.format != "WEBP" or image.size != art.size:
                    problems.append(f"{path}: {image.format} {image.size}")
            if path.stat().st_size > art.budget:
                problems.append(f"{path}: {path.stat().st_size} bytes > {art.budget}")
        expected = {f"{name}.webp" for name in (*art.crops, *art.kept)}
        present = {path.name for path in art.folder.iterdir()}
        problems += [f"unexpected file {name}" for name in sorted(present - expected)]
        problems += [f"{name} is missing" for name in sorted({f"{name}.webp" for name in art.kept} - present)]
    for problem in problems:
        print(problem, file=sys.stderr)
    return 1 if problems else 0


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("--check", action="store_true", help="verify the committed files only")
    return check() if parser.parse_args().check else build()


if __name__ == "__main__":
    sys.exit(main())
