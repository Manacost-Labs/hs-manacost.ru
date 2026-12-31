#!/usr/bin/env python3
"""Build the picture tiles of the header menu (hs-manacost-site-header/figures/).

A tile has two pictures: `<name>-scene.webp`, the ground, and `<name>.webp`, the hero alone on a transparent ground,
taller than the tile by POP, so that horns or a crown stand over its edge. Both are drawn at twice the size of a
desktop tile (245x134). Card art is square, too narrow for a tile, so such a hero stands in the scene of another card,
a location; a banner is wide enough and keeps its own scene with the hero painted over. The hero is cut out with
ops/site-header/figures/<name>.png (white is the hero; made once with BiRefNet, then cleaned by hand). Sources are
official art: card art from art.hearthstonejson.com, hero skins from the reader banners of this repository.

    python3 ops/site-header/build-tile-figures.py            # draw, write, print sizes
    python3 ops/site-header/build-tile-figures.py --check    # verify the committed files (size, dimensions, budget)

Drawing needs Pillow with WebP support and numpy, `--check` neither. To change a hero: a new source and mask, then
`scale`, `left`, `top` and a scene, and a look at the open menu.
"""

from __future__ import annotations

import argparse
import io
import sys
import urllib.request
from pathlib import Path
from typing import NamedTuple

try:
    import numpy as np
    from PIL import Image, ImageEnhance, ImageFilter, ImageOps
except ImportError:  # --check works without them
    np = Image = None

ROOT = Path(__file__).resolve().parents[2]
MASKS = ROOT / "ops/site-header/figures"
BANNERS = ROOT / "wordpress/mu-plugins/hs-manacost-reader/banners"
FOLDER = ROOT / "wordpress/mu-plugins/hs-manacost-site-header/figures"
CARD_ART = "https://art.hearthstonejson.com/v1/512x/{card}.jpg"
SCENE = (490, 268)
POP = 60  # how far the hero's picture reaches over the tile, in picture pixels
HERO = (SCENE[0], SCENE[1] + POP)
SCENE_BUDGET, HERO_BUDGET = 24 * 1024, 34 * 1024
GLOW = 0.5  # strength of the scene's light behind the hero
SHADE = 0.6  # and of the hero's shadow on a scene of its own


class Scene(NamedTuple):
    source: str
    left: int  # crop in source pixels; its height follows from the tile's shape
    top: int
    width: int
    flip: bool = False


class Figure(NamedTuple):
    source: str  # a file of BANNERS, or `card:<id>`
    scale: float  # picture pixels per source pixel
    left: int  # where the source's left edge stands in the picture
    top: int  # where its top edge stands, counted from the top of the hero's picture
    scene: Scene | None = None  # None: the hero's own art, wide enough only in a banner
    light: float = 1.0  # brightness of the hero, for one as dark as the menu around the tile
    flip: bool = False  # mirrored: art that cuts the hero off on its left side


FIGURES = {
    "meta": Figure("sinestra-c6e00852.webp", 0.57, -363, 9),
    "archetypes": Figure("metal-king-c6e00852.webp", 0.6, -403, -1, Scene("card:TTN_090", 8, 70, 496)),
    "library": Figure("card:KAR_009", 0.67, 183, 12, Scene("card:REV_371", 0, 130, 512)),
    "expansions": Figure("card:BE_017", 0.96, 112, -8, Scene("card:CATA_584", 0, 75, 512, True), 1.18),
    "wild": Figure("card:WW_0700", 0.7, 165, -4, Scene("card:WW_001t11", 0, 140, 512)),
    "collections": Figure("card:HERO_03be", 0.7, 133, -4, Scene("card:VAC_923t", 0, 100, 512), 1.0, True),
    "fun": Figure("card:BOT_914", 0.8, 100, -10, Scene("card:TOY_359", 12, 70, 490)),
    "streamers": Figure("card:BG25_HERO_105", 0.75, 139, -50, Scene("card:JAM_009", 0, 100, 512)),
    "strategies": Figure("card:LOE_077", 0.7, 175, -16, Scene("card:TLC_100t1", 0, 100, 512)),
    "games": Figure("card:TB_BaconShop_HERO_17", 0.68, 150, -10, Scene("card:BE_561", 0, 100, 512)),
    "heroes": Figure("card:TB_BaconShop_HERO_10", 0.66, 153, -4, Scene("card:REV_602", 0, 110, 512)),
    "timewarp": Figure("card:WON_041", 0.85, 110, -62, Scene("card:TIME_436t2", 0, 90, 512)),
    "newbies": Figure("card:EX1_015", 0.75, 107, -14, Scene("card:TIME_044t1", 0, 110, 512), 1.0, True),
    "brawls": Figure("card:WW_423", 0.95, 90, -34, Scene("card:WW_359t", 16, 80, 480)),
    "authors": Figure("card:HERO_06af", 0.68, 150, -2, Scene("card:VAC_334", 0, 90, 512)),
    "guides": Figure("card:EX1_100", 0.72, 130, -24, Scene("card:WON_053t6", 0, 110, 512)),
}


def source(name: str) -> Image.Image:
    if not name.startswith("card:"):
        return Image.open(BANNERS / name).convert("RGB")
    request = urllib.request.Request(CARD_ART.format(card=name[5:]), headers={"User-Agent": "tile-figure-builder/1"})
    with urllib.request.urlopen(request, timeout=30) as response:  # noqa: S310 - fixed https host
        return Image.open(io.BytesIO(response.read(4 * 1024 * 1024))).convert("RGB")


def picture(array) -> Image.Image:
    return Image.fromarray(np.clip(array + 0.5, 0, 255).astype("uint8"))


def blur(plane, radius: float):
    """Gaussian blur of a float plane (Pillow blurs bytes only)."""
    reach = int(radius * 3)
    kernel = np.exp(-(np.arange(-reach, reach + 1) ** 2) / (2 * radius * radius))
    kernel /= kernel.sum()
    for axis in (0, 1):
        padded = np.pad(plane, [(reach, reach) if axis == i else (0, 0) for i in (0, 1)], "edge")
        plane = np.apply_along_axis(np.convolve, axis, padded, kernel, "valid")
    return plane


def spread(art, weight, radius: float):
    """Blur that counts only the weighted pixels: carries colour from where weight is 1 into where it is 0."""
    total = blur(weight, radius)
    return np.stack([blur(art[..., i] * weight, radius) for i in range(3)], -1) / np.maximum(total, 1e-4)[..., None], total


def cut_hero(art, mask, figure: Figure, size: tuple[int, int], place: tuple[int, int]) -> Image.Image:
    """The hero alone; its edge pixels take the colour of its inside, so no scene shows through on the dark menu."""
    inside, total = spread(art, (mask > 0.97).astype("float32"), 2.5)
    known = np.clip(total * 4, 0, 1)[..., None] * (mask < 0.97)[..., None]
    clean = picture(inside * known + art * (1 - known)).resize(size, Image.LANCZOS)
    clean = ImageEnhance.Brightness(clean.filter(ImageFilter.UnsharpMask(1.2, 45, 2))).enhance(figure.light)
    hero = Image.new("RGBA", HERO)
    hero.paste(clean, place, picture(mask * 255).resize(size, Image.LANCZOS))
    return hero


def without_hero(art, mask):
    """The art with the hero painted over by what surrounds it, from far to near."""
    grown = np.asarray(picture(mask * 255).filter(ImageFilter.MaxFilter(9)), "float32") / 255
    filled = spread(art, 1 - grown, 90)[0]
    for radius in (40, 18, 8):
        near, total = spread(art, 1 - grown, radius)
        trust = np.clip(total * 3, 0, 1)[..., None]
        filled = near * trust + filled * (1 - trust)
    return art * (1 - grown[..., None]) + filled * grown[..., None]


def draw_scene(figure: Figure, art, mask, size: tuple[int, int], place: tuple[int, int]) -> Image.Image:
    """The tile's ground: a sharp piece of its own art, or the source itself with the hero painted over."""
    if not figure.scene:
        return picture(without_hero(art, mask)).resize(size, Image.LANCZOS).crop((-place[0], POP - place[1], SCENE[0] - place[0], POP - place[1] + SCENE[1]))
    name, left, top, width, flip = figure.scene
    crop = source(name).crop((left, top, left + width, top + round(width * SCENE[1] / SCENE[0])))
    scene = (ImageOps.mirror(crop) if flip else crop).resize(SCENE, Image.LANCZOS).filter(ImageFilter.UnsharpMask(1.2, 40, 2))
    # A soft shadow parts the hero from a ground as rich as itself.
    shade = Image.new("L", HERO)
    shade.paste(picture(mask * 255).resize(size, Image.LANCZOS), place)
    shade = shade.filter(ImageFilter.GaussianBlur(16)).crop((0, POP, *HERO)).point(lambda value: round(value * SHADE))
    return Image.composite(Image.new("RGB", SCENE), scene, shade)


def draw(name: str, figure: Figure) -> tuple[Image.Image, Image.Image]:
    art, mask = source(figure.source), Image.open(MASKS / f"{name}.png").convert("L")
    if art.size != mask.size:
        raise SystemExit(f"{name}: art {art.size}, mask {mask.size}")
    if figure.flip:
        art, mask = ImageOps.mirror(art), ImageOps.mirror(mask)
    art, mask = np.asarray(art, "float32"), np.asarray(mask, "float32") / 255
    size, place = (round(art.shape[1] * figure.scale), round(art.shape[0] * figure.scale)), (figure.left, figure.top)
    scene, hero = draw_scene(figure, art, mask, size, place), cut_hero(art, mask, figure, size, place)

    # A faint light of the scene behind the hero: dark horns would be lost on the dark menu above the tile.
    colour = scene.crop((SCENE[0] // 2, 0, SCENE[0], 40)).resize((1, 1), Image.BOX).getpixel((0, 0))
    glow = Image.new("RGBA", HERO, tuple(min(255, round(c * 1.25)) for c in colour))
    glow.putalpha(hero.getchannel("A").filter(ImageFilter.GaussianBlur(9)).point(lambda value: round(value * GLOW)))
    return scene, Image.alpha_composite(glow, hero)


def encode(image: Image.Image, budget: int) -> bytes:
    for quality in range(80, 40, -3):
        buffer = io.BytesIO()
        image.save(buffer, "WEBP", quality=quality, alpha_quality=90, method=6)
        if buffer.tell() <= budget:
            break
    return buffer.getvalue()


def build() -> int:
    FOLDER.mkdir(parents=True, exist_ok=True)
    for name, figure in FIGURES.items():
        scene, hero = draw(name, figure)
        for file, data in ((f"{name}-scene.webp", encode(scene, SCENE_BUDGET)), (f"{name}.webp", encode(hero, HERO_BUDGET))):
            (FOLDER / file).write_bytes(data)
            print(f"{file:24} {len(data):6} bytes")
    return check()


def webp(data: bytes) -> tuple[tuple[int, int], bool] | None:
    """Size and transparency of a WebP picture as this script writes it: plain lossy, or extended with alpha."""
    if data[:4] != b"RIFF" or data[8:12] != b"WEBP":
        return None
    if data[12:16] == b"VP8X":
        return (1 + int.from_bytes(data[24:27], "little"), 1 + int.from_bytes(data[27:30], "little")), bool(data[20] & 0x10)
    if data[12:16] == b"VP8 ":
        return (int.from_bytes(data[26:28], "little") & 0x3FFF, int.from_bytes(data[28:30], "little") & 0x3FFF), False
    return None


def check() -> int:
    expected = {f"{name}-scene.webp": (SCENE, False, SCENE_BUDGET) for name in FIGURES}
    expected |= {f"{name}.webp": (HERO, True, HERO_BUDGET) for name in FIGURES}
    present = {path.name: path.read_bytes() for path in FOLDER.iterdir()} if FOLDER.is_dir() else {}
    problems = [f"unexpected file {file}" for file in sorted(set(present) - set(expected))]
    for file, (size, alpha, budget) in expected.items():
        if file not in present:
            problems.append(f"{file} is missing")
            continue
        data = present[file]
        if webp(data) != (size, alpha):
            problems.append(f"{file}: {webp(data)}, not {(size, alpha)}")
        if len(data) > budget:
            problems.append(f"{file}: {len(data)} bytes > {budget}")
    for problem in problems:
        print(problem, file=sys.stderr)
    return 1 if problems else 0


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("--check", action="store_true", help="verify the committed files only")
    if parser.parse_args().check:
        return check()
    if Image is None:
        raise SystemExit("Drawing needs Pillow and numpy")
    return build()


if __name__ == "__main__":
    sys.exit(main())
