#!/usr/bin/env python3
"""Build the class pictures of the Arena dropdown (hs-manacost-site-header/classes/<class>.webp).

Each picture is the official hero portrait of the class (Murloc Tidehunter for neutral cards, as the neutral crest of
the card tier list), downloaded once from art.hearthstonejson.com, cropped to a 2:1 band around the face and saved as
a small WebP: 288x144, about twice a desktop tile (150-160 px wide), softened a little so it stays under 6 KB. The files are committed; the site never fetches the
originals. Run it again only to change the art or the size:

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

from PIL import Image, ImageFilter

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "wordpress/mu-plugins/hs-manacost-site-header/classes"
SOURCE = "https://art.hearthstonejson.com/v1/512x/{card}.jpg"
SIZE = (288, 144)
BUDGET = 6 * 1024  # bytes per file
QUALITY = 60
FLOOR = 40  # lowest quality tried; a file still over the budget fails --check

# Tree slug => (card id, top of the 512x256 band in the 512x512 portrait: keeps the face in view).
ART = {
    "deathknight": ("HERO_11", 0),
    "demonhunter": ("HERO_10", 40),
    "druid": ("HERO_06", 70),
    "hunter": ("HERO_05", 15),
    "mage": ("HERO_08", 30),
    "paladin": ("HERO_04", 20),
    "priest": ("HERO_09", 30),
    "rogue": ("HERO_03", 40),
    "shaman": ("HERO_02", 20),
    "warlock": ("HERO_07", 50),
    "warrior": ("HERO_01", 30),
    "neutral": ("EX1_506", 60),
}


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


def encode(image: Image.Image) -> bytes:
    quality = QUALITY
    while True:
        buffer = io.BytesIO()
        image.save(buffer, "WEBP", quality=quality, method=6)
        data = buffer.getvalue()
        if len(data) <= BUDGET or quality <= FLOOR:
            return data
        quality -= 4


def build() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    total = 0
    with tempfile.TemporaryDirectory(prefix="class-art-") as tmp:
        for slug, (card, top) in ART.items():
            band = fetch(card, Path(tmp)).crop((0, top, 512, top + 256))
            data = encode(band.resize(SIZE, Image.LANCZOS).filter(ImageFilter.GaussianBlur(0.5)))
            (OUT / f"{slug}.webp").write_bytes(data)
            total += len(data)
            print(f"{slug:12} {card:8} {len(data):5} bytes")
    print(f"total {total} bytes")
    return check()


def check() -> int:
    problems = []
    for slug in ART:
        path = OUT / f"{slug}.webp"
        if not path.is_file():
            problems.append(f"{path} is missing")
            continue
        with Image.open(path) as image:
            if image.format != "WEBP" or image.size != SIZE:
                problems.append(f"{path}: {image.format} {image.size}")
        if path.stat().st_size > BUDGET:
            problems.append(f"{path}: {path.stat().st_size} bytes > {BUDGET}")
    extra = sorted(p.name for p in OUT.glob("*") if p.stem not in ART)
    problems += [f"unexpected file {name}" for name in extra]
    for problem in problems:
        print(problem, file=sys.stderr)
    return 1 if problems else 0


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("--check", action="store_true", help="verify the committed files only")
    return check() if parser.parse_args().check else build()


if __name__ == "__main__":
    sys.exit(main())
