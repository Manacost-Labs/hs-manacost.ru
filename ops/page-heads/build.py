#!/usr/bin/env python3
"""Draw the pictures of the page heads (hs-manacost-category-archive/heads/<key>-960.webp and -1680.webp).

Every page has its own hero, so a reader knows the page by its picture. A head picture is 960x260 CSS pixels: the
band shows its top 190-260 pixels, so the face stands near the top; its left third fades into the navy under the
title (category-archive.css). There are two kinds of pictures:

- `Head([Figure(card, ...)])`, the usual one: the whole art of a card, and its mirror images, blurred, to the sides.
- `Head([...], scene)`: one or more heroes cut out and put before a location card's art. Only for a cut-out that is
  complete. The model often loses a hand, a weapon, a shoulder or a horn, and leaves a halo or pieces of the old
  ground: compare the result with the card at full size, and when in doubt take the whole art.

Light and sparks in the hero's own colour lie over both.

    python3 ops/page-heads/build.py --check                       # names, sizes, weight, no two pages alike
    python3 ops/page-heads/build.py --models DIR [KEY ...]        # draw all heads or the named ones

Drawing needs Pillow with WebP, numpy and onnxruntime, and two models in DIR: `isnet-general-use.onnx` (rembg,
cut-outs) and `realesr-general-x4v3.onnx` (Real-ESRGAN, 4x upscale of the 512px card art). It works on one picture
at a time with two threads and stays under 1 GB; BiRefNet cuts better but takes over 6 GB. Downloads, cut-outs and
upscales are kept in DIR/cache. Source: official card art by Blizzard from art.hearthstonejson.com.

After a release that changes a picture, purge both its addresses without `?ver=`: the London and Novosibirsk edges
ignore the version and keep the old file.
"""

from __future__ import annotations

import argparse
import hashlib
import io
import sys
import urllib.request
from pathlib import Path
from typing import NamedTuple

try:
    import numpy as np
    from PIL import Image, ImageEnhance, ImageFilter
except ImportError:  # --check works without them
    np = Image = None

ROOT = Path(__file__).resolve().parents[2]
FOLDER = ROOT / "wordpress/mu-plugins/hs-manacost-category-archive/heads"
CARD_ART = "https://art.hearthstonejson.com/v1/512x/{card}.jpg"
SIZES = {1680: (455, 120 * 1024), 960: (260, 46 * 1024)}  # width: height and byte budget
WIDTH, HEIGHT = 1680, 455
NAVY = (7, 32, 53)
SHADE = 0.55  # the hero's shadow on the scene
GLOW = 0.42  # the hero's light on the scene


class Figure(NamedTuple):
    card: str
    fx: float  # the face in the art, in units of its longer side
    fy: float
    size: int  # the art's longer side in the picture
    x: int = 1190  # where the face goes in the picture
    y: int = 176
    inset: tuple[float, float] = (0, 0)  # a frame inside the whole art to hide, left and right
    back: bool = False  # a companion further away: a little darker and softer


class Head(NamedTuple):
    figures: list[Figure]  # back to front; the last one is the hero of the page
    scene: str = ""  # location card; '' shows the hero's whole art between its own blurred mirror images
    top: float = 0.5  # which part of the scene to show: 0 its top, 1 its bottom


HEADS = {
    "archetypes": Head([Figure("GIL_692", 0.45, 0.4, 900)]),
    "meta": Head([Figure("HERO_01k", 0.42, 0.38, 640, x=700, y=190, back=True), Figure("BOT_238", 0.51, 0.42, 760, y=230)], "TIME_044t1"),
    "matchups": Head([Figure("HERO_10k", 0.43, 0.36, 760, x=970, y=180), Figure("HERO_11b", 0.4, 0.28, 760, x=1370)], "BE_561"),
    "top-decks": Head([Figure("HERO_06j", 0.51, 0.33, 800, x=1288)]),
    "fun-decks": Head([Figure("JAM_001", 0.31, 0.36, 700)]),
    "vs-radar": Head([Figure("BG27_HERO_801", 0.49, 0.39, 900)]),
    "library": Head([Figure("HERO_08p", 0.43, 0.33, 760)]),
    "library-wild": Head([Figure("LOE_079", 0.48, 0.31, 800)]),
    "library-battlegrounds": Head([Figure("TB_BaconShop_HERO_36", 0.46, 0.5, 460, x=820, y=210, back=True), Figure("DALA_BOSS_99h", 0.46, 0.29, 760)], "WW_359t"),
    "assemble": Head([Figure("BG31_HERO_003", 0.48, 0.47, 660, y=200)]),
    "leaderboards": Head([Figure("HERO_11b", 0.4, 0.28, 600, x=800, y=186, back=True), Figure("HERO_01aa", 0.52, 0.3, 860, x=1270)], "WON_015"),
    "streamers": Head([Figure("ETC_395", 0.38, 0.42, 820, y=164)]),
    "authors": Head([Figure("DAL_566", 0.33, 0.29, 700, x=800, y=186, back=True), Figure("BGDUO31_208", 0.38, 0.31, 800)], "REV_797"),
    "assets": Head([Figure("TOY_703", 0.38, 0.4, 760, y=200)], "TOY_507"),
    "cosmetics": Head([Figure("ETC_420", 0.2, 0.31, 1000)]),
    "patches": Head([Figure("EX1_083", 0.42, 0.34, 900)], "REV_362"),
    "arena": Head([Figure("AT_128", 0.415, 0.37, 900)]),
    "arena-classes": Head([Figure("AT_132", 0.4, 0.25, 1050)]),
    "arena-cards": Head([Figure("AT_122", 0.44, 0.31, 1050)]),
    "arena-legendaries": Head([Figure("LOOT_541", 0.41, 0.31, 1000)]),
    "bg-section": Head([Figure("TB_BaconShop_HERO_34", 0.41, 0.34, 600, x=1545, y=196, back=True), Figure("TB_BaconShopBob", 0.47, 0.32, 860, x=1160)], "WW_359t", 0.6),
    "bg-heroes": Head([Figure("BG20_HERO_102", 0.38, 0.34, 640, x=880, y=190), Figure("TB_BaconShop_HERO_34", 0.41, 0.34, 640, x=1470, y=180), Figure("TB_BaconShop_HERO_36", 0.46, 0.55, 540, x=1170, y=250)], "WW_359t"),
    "bg-games": Head([Figure("BG20_HERO_201", 0.43, 0.34, 800, x=1244)]),
    "bg-strategies": Head([Figure("TB_BaconShopBob_SKIN_AI", 0.5, 0.33, 780)]),
    "bg-timewarp": Head([Figure("BG34_HERO_001", 0.4, 0.33, 900)]),
    "bg-video": Head([Figure("ETC_113", 0.29, 0.34, 900)]),
    "news": Head([Figure("TIME_034", 0.38, 0.33, 1050)]),
    "feed": Head([Figure("GIL_580", 0.35, 0.44, 820, y=230)]),
    "feedback": Head([Figure("DAL_163", 0.48, 0.4, 700, y=196)]),
    "jobs": Head([Figure("VAC_430", 0.29, 0.36, 900, x=1272)], "VAC_425"),
    "partners": Head([Figure("CFM_807", 0.41, 0.32, 900)]),
    "privacy": Head([Figure("DAL_088", 0.37, 0.36, 800)], "JAIL_877"),
    "about": Head([Figure("DALA_BOSS_99h", 0.46, 0.29, 600, x=1535, y=180, back=True), Figure("TB_BaconShopBob_SKIN_O", 0.45, 0.3, 800)], "WW_359t", 0.2),
    "blog": Head([Figure("DAL_566", 0.33, 0.29, 920)], "TOY_512"),
    "deck-articles": Head([Figure("ULD_003", 0.37, 0.3, 840)], "TLC_100t1"),
    "arena-decks": Head([Figure("EX1_399", 0.55, 0.36, 900)]),
    "fun-articles": Head([Figure("LETL_005H_01", 0.41, 0.33, 900)]),
    "wild": Head([Figure("LOE_011", 0.44, 0.24, 900)]),
    "wild-articles": Head([Figure("CFM_621", 0.45, 0.3, 1000)]),
    "search": Head([Figure("BG23_HERO_303", 0.49, 0.36, 760, y=190)]),
    "guides": Head([Figure("HERO_08p", 0.43, 0.33, 620, x=800, y=190, back=True), Figure("HERO_08b", 0.49, 0.27, 860)], "REV_798"),
    "archetypes-wild": Head([Figure("HERO_01w", 0.53, 0.22, 900)]),
    "meta-wild": Head([Figure("CFM_637", 0.38, 0.34, 800)], "VAC_425", 0.2),
    "matchups-wild": Head([Figure("HERO_02g", 0.36, 0.39, 740, x=960, y=180), Figure("HERO_03b", 0.54, 0.3, 720, x=1370)], "REV_750"),
    "bg-guides-heroes": Head([Figure("TB_BaconShopBob_SKIN_F", 0.45, 0.33, 800)], "JAIL_887"),
    "bg-guides-strategies": Head([Figure("TB_BaconShop_HERO_28", 0.45, 0.36, 720)], "TIME_446"),
    "bg-guides": Head([Figure("BG20_HERO_102", 0.38, 0.36, 760)]),
    "vip": Head([Figure("NEW1_030", 0.46, 0.28, 900, inset=(0.085, 0.08))]),
    "meta-game": Head([Figure("EX1_572", 0.45, 0.3, 860, inset=(0, 0.1))]),
    "video": Head([Figure("EX1_116", 0.42, 0.28, 900, inset=(0.12, 0.1))]),
    "history": Head([Figure("EX1_016", 0.45, 0.27, 1000)]),
    "classic": Head([Figure("EX1_562", 0.6, 0.3, 860)]),
    "class-meta": Head([Figure("EX1_563", 0.36, 0.22, 980)]),
    "twist": Head([Figure("FP1_013", 0.47, 0.38, 800)]),
    "duels": Head([Figure("EX1_383", 0.4, 0.36, 1000)]),
    "bluepost": Head([Figure("BGS_041", 0.5, 0.38, 800)]),
    "new-set": Head([Figure("LOOT_357", 0.45, 0.17, 1050)]),
    "anti-guides": Head([Figure("NEW1_040", 0.5, 0.4, 820, inset=(0.09, 0))]),
    "newbies": Head([Figure("KAR_114", 0.37, 0.24, 1050)]),
    "adventure": Head([Figure("LOE_076", 0.49, 0.34, 820)]),
    "cheap": Head([Figure("JAIL_852", 0.41, 0.28, 900)]),
    "analytics": Head([Figure("CS2_023", 0.5, 0.42, 860)]),
    "mercenaries": Head([Figure("HERO_05d", 0.43, 0.34, 820)], "WON_053t7"),
    "arena-articles": Head([Figure("BAR_078", 0.56, 0.3, 1000)]),
    "tavern-brawl": Head([Figure("EX1_014", 0.47, 0.38, 800)]),
    "rubric": Head([Figure("KAR_097", 0.4, 0.22, 1050)], "REV_371"),
    "author": Head([Figure("EX1_100", 0.47, 0.2, 950)], "REV_797"),
    "not-found": Head([Figure("EX1_557", 0.61, 0.33, 900)]),
    "tournament": Head([Figure("AT_090", 0.37, 0.25, 1000)], "WON_053t3"),
    "blackrock": Head([Figure("BRM_028", 0.39, 0.37, 950, inset=(0.155, 0.12))]),
    "naxxramas": Head([Figure("FP1_030", 0.4, 0.43, 800)]),
    "old-pages": Head([Figure("EX1_558", 0.49, 0.4, 700)]),
    "class-deathknight": Head([Figure("HERO_11", 0.4, 0.28, 760)]),
    "class-demonhunter": Head([Figure("HERO_10", 0.5, 0.34, 800)]),
    "class-druid": Head([Figure("HERO_06", 0.54, 0.32, 860)]),
    "class-hunter": Head([Figure("HERO_05", 0.45, 0.33, 800)]),
    "class-mage": Head([Figure("HERO_08", 0.5, 0.32, 820)]),
    "class-paladin": Head([Figure("HERO_04", 0.45, 0.33, 820, x=1232)]),
    "class-priest": Head([Figure("HERO_09", 0.41, 0.28, 840)]),
    "class-rogue": Head([Figure("HERO_03", 0.49, 0.36, 840)]),
    "class-shaman": Head([Figure("HERO_02", 0.39, 0.43, 800, x=1196)]),
    "class-warlock": Head([Figure("HERO_07", 0.46, 0.3, 820)]),
    "class-warrior": Head([Figure("HERO_01", 0.49, 0.42, 820, x=1264)]),
    "decks-deathknight": Head([Figure("HERO_11l", 0.48, 0.32, 860)]),
    "decks-demonhunter": Head([Figure("HERO_10c", 0.46, 0.4, 860)]),
    "decks-druid": Head([Figure("HERO_06d", 0.48, 0.33, 900)]),
    "decks-hunter": Head([Figure("HERO_05c", 0.47, 0.3, 820, x=1248)]),
    "decks-mage": Head([Figure("HERO_08c", 0.49, 0.28, 840)]),
    "decks-paladin": Head([Figure("HERO_04a", 0.51, 0.27, 900)]),
    "decks-priest": Head([Figure("HERO_09a", 0.38, 0.3, 860)]),
    "decks-rogue": Head([Figure("HERO_03b", 0.54, 0.3, 800)]),
    "decks-shaman": Head([Figure("HERO_02c", 0.52, 0.34, 800)]),
    "decks-warlock": Head([Figure("HERO_07b", 0.43, 0.27, 900)]),
    "decks-warrior": Head([Figure("HERO_01a", 0.5, 0.27, 860)]),
    "arena-deathknight": Head([Figure("HERO_11g", 0.47, 0.3, 840)]),
    "arena-demonhunter": Head([Figure("HERO_10f", 0.41, 0.32, 860)]),
    "arena-druid": Head([Figure("HERO_06b", 0.5, 0.3, 860)]),
    "arena-hunter": Head([Figure("HERO_05a", 0.5, 0.29, 840, x=1262)]),
    "arena-mage": Head([Figure("HERO_08a", 0.5, 0.29, 860)]),
    "arena-paladin": Head([Figure("HERO_04d", 0.55, 0.28, 900)]),
    "arena-priest": Head([Figure("HERO_09c", 0.44, 0.34, 820, x=1224)]),
    "arena-rogue": Head([Figure("HERO_03i", 0.45, 0.33, 800)]),
    "arena-shaman": Head([Figure("HERO_02g", 0.36, 0.4, 840)]),
    "arena-warlock": Head([Figure("HERO_07f", 0.31, 0.34, 820)]),
    "arena-warrior": Head([Figure("HERO_01k", 0.42, 0.38, 860)]),
}


def frame(image):
    """The box of the picture inside its square: some card art has flat margins."""
    pixels = np.asarray(image, "int16")

    def flat(line) -> bool:
        middle = np.median(line, 0)
        return (np.abs(line - middle).max(1) < 14).mean() > 0.97 and middle.max() - middle.min() < 12

    height, width, _ = pixels.shape
    left, right, top, bottom = 0, width, 0, height
    while left < width // 3 and flat(pixels[:, left]):
        left += 1
    while right > width * 2 // 3 and flat(pixels[:, right - 1]):
        right -= 1
    while top < height // 3 and flat(pixels[top, left:right]):
        top += 1
    while bottom > height * 2 // 3 and flat(pixels[bottom - 1, left:right]):
        bottom -= 1
    return (left + 2 * (left > 0), top + 2 * (top > 0), right - 2 * (right < width), bottom - 2 * (bottom < height))


class Studio:
    """Downloads, cut-outs and upscales, kept between runs; a model is loaded only when something is missing."""

    def __init__(self, models: Path) -> None:
        self.models, self.cache, self.sessions = models, models / "cache", {}
        self.cache.mkdir(parents=True, exist_ok=True)

    def run(self, model: str, data):
        if model not in self.sessions:
            import onnxruntime

            options = onnxruntime.SessionOptions()
            options.enable_cpu_mem_arena = False
            options.intra_op_num_threads = 2
            self.sessions[model] = onnxruntime.InferenceSession(str(self.models / model), options, providers=["CPUExecutionProvider"])
        session = self.sessions[model]
        return session.run(None, {session.get_inputs()[0].name: data})[0][0]

    def square(self, card: str):
        file = self.cache / f"{card}.jpg"
        if not file.exists():
            request = urllib.request.Request(CARD_ART.format(card=card), headers={"User-Agent": "Mozilla/5.0"})
            with urllib.request.urlopen(request, timeout=30) as response:
                file.write_bytes(response.read())
        return Image.open(file).convert("RGB")

    def art(self, card: str):
        square = self.square(card)
        return square.crop(frame(square))

    def large(self, card: str):
        """The art four times larger; a little of the plain enlargement keeps the brushwork."""
        file = self.cache / f"{card}-x4.png"
        if not file.exists():
            art = self.art(card)
            source, tile, pad = np.asarray(art, "float32").transpose(2, 0, 1) / 255, 128, 12
            _, height, width = source.shape
            result = np.zeros((3, height * 4, width * 4), "float32")
            for y in range(0, height, tile):
                for x in range(0, width, tile):
                    y0, x0, y1, x1 = max(0, y - pad), max(0, x - pad), min(height, y + tile), min(width, x + tile)
                    part = self.run("realesr-general-x4v3.onnx", source[None, :, y0 : min(height, y1 + pad), x0 : min(width, x1 + pad)])
                    result[:, y * 4 : y1 * 4, x * 4 : x1 * 4] = part[:, (y - y0) * 4 : (y1 - y0) * 4, (x - x0) * 4 : (x1 - x0) * 4]
            sharp = Image.fromarray((result.clip(0, 1) * 255 + 0.5).astype("uint8").transpose(1, 2, 0))
            Image.blend(art.resize(sharp.size, Image.LANCZOS), sharp, 0.85).save(file, compress_level=1)
        return Image.open(file).convert("RGB")

    def mask(self, card: str):
        file = self.cache / f"{card}-mask.png"
        if not file.exists():
            art = self.art(card)
            self.figure(art).resize((art.width * 4, art.height * 4), Image.BICUBIC).save(file)
        return Image.open(file).convert("L")

    def figure(self, art):
        """Where the main figure of a picture is: 1024x1024, white on black."""
        data = (np.asarray(art.resize((1024, 1024), Image.LANCZOS), "float32") / 255 - 0.5).transpose(2, 0, 1)[None]
        found = self.run("isnet-general-use.onnx", data)[0]
        found = (found - found.min()) / max(found.max() - found.min(), 1e-6)
        return Image.fromarray((found * 255).astype("uint8"))


def smooth(values):
    values = np.clip(values, 0, 1)
    return values * values * (3 - 2 * values)


def spot(art, figure: Figure) -> tuple[int, int, int, int]:
    """Place and size of a figure's art in the picture."""
    scale = figure.size / max(art.size)
    return (round(figure.x - figure.fx * figure.size), round(figure.y - figure.fy * figure.size), round(art.width * scale), round(art.height * scale))


def mirrors(studio: Studio, hero: Figure):
    """The hero's art at its place, mirrored to both sides and blurred: no seam where the art ends."""
    art = studio.large(hero.card)
    left, top, width, height = spot(art, hero)
    art = art.resize((width, height), Image.LANCZOS)
    art = art.crop((round(width * hero.inset[0]), 0, round(width * (1 - hero.inset[1])), height))
    left += round(width * hero.inset[0])
    columns = np.abs((np.arange(WIDTH) - left + art.width) % (2 * art.width) - art.width).clip(0, art.width - 1)
    rows = (np.arange(HEIGHT) - top).clip(0, height - 1)
    image = Image.fromarray(np.asarray(art)[rows][:, columns]).filter(ImageFilter.GaussianBlur(34))
    return ImageEnhance.Brightness(image).enhance(0.88)


def ground(studio: Studio, head: Head):
    """What lies under the heroes: a scene, darker and bluer than they are, or the blurred sides of the whole art."""
    if not head.scene:
        return mirrors(studio, head.figures[-1])
    image = studio.large(head.scene)
    image = image.crop((24, 24, image.width - 24, image.height - 24))  # some art ends with a light line
    image = image.filter(ImageFilter.GaussianBlur(1.2))
    scale = max(WIDTH / image.width, HEIGHT / image.height)
    image = image.resize((round(image.width * scale), round(image.height * scale)), Image.LANCZOS)
    x = (image.width - WIDTH) // 2
    y = round((image.height - HEIGHT) * head.top)
    image = image.crop((x, y, x + WIDTH, y + HEIGHT))
    image = ImageEnhance.Brightness(image).enhance(0.8)
    return Image.blend(image, Image.new("RGB", image.size, NAVY), 0.16)


def accent(art, opacity):
    """The hero's own light: the mean of the most vivid bright pixels, lifted to full brightness."""
    pixels = np.asarray(art.resize((96, 96)), "float32").reshape(-1, 3)
    weight = np.asarray(opacity.resize((96, 96)), "float32").reshape(-1) / 255
    vivid = (pixels.max(1) - pixels.min(1)) * pixels.max(1) * weight
    chosen = pixels[np.argsort(vivid)[-400:]].mean(0)
    return chosen / max(chosen.max(), 1) * 255


def screen(picture, light):
    base = np.asarray(picture, "float32")
    return Image.fromarray((255 - (255 - base) * (255 - light.clip(0, 255)) / 255).astype("uint8"))


def sparks(key: str, colour, count: int, middle: int, small: bool):
    """Embers around the hero, the same ones at every run."""
    random = np.random.default_rng(int.from_bytes(hashlib.sha256(f"{key}{small}".encode()).digest()[:4], "big"))
    light = np.zeros((HEIGHT, WIDTH), "float32")
    for _ in range(count):
        x, y = random.normal(middle, 330), random.uniform(0, HEIGHT)
        radius = random.uniform(1.4, 3.2) if small else random.uniform(4, 11)
        left, top, reach = int(x), int(y), int(radius * 4) + 1
        if not (reach <= left < WIDTH - reach and reach <= top < HEIGHT - reach):
            continue
        rows, columns = np.mgrid[-reach : reach + 1, -reach : reach + 1]
        light[top - reach : top + reach + 1, left - reach : left + reach + 1] += np.exp(-(rows**2 + columns**2) / (2 * radius**2)) * random.uniform(0.5, 1) * (1 if small else 0.34)
    return light[..., None] * (0.55 * colour + 0.45 * 255)


def cut(studio: Studio, figure: Figure, whole: bool):
    """The figure, or the whole art, at its size in the picture: pixels, opacity and place."""
    art = studio.large(figure.card)
    left, top, *size = spot(art, figure)
    across = np.linspace(0, 1, size[0])[None]
    if whole:
        opacity = smooth((across - figure.inset[0]) / 0.14) * smooth((1 - figure.inset[1] - across) / 0.14)
        opacity = np.repeat(opacity, size[1], 0)
    else:
        opacity = np.clip((np.asarray(studio.mask(figure.card).resize(size, Image.LANCZOS), "float32") / 255 - 0.18) / 0.5, 0, 1)
        # A cloak or a blade that the art itself cuts off ends softly, not at a straight line.
        opacity = opacity * (smooth(across / 0.07) if left > 0 else 1) * (smooth((1 - across) / 0.07) if left + size[0] < WIDTH else 1)
    return art.resize(size, Image.LANCZOS), Image.fromarray((opacity * 255).astype("uint8")), (left, top)


def draw(studio: Studio, key: str):
    head = HEADS[key]
    picture, hero, whole = ground(studio, head), head.figures[-1], not head.scene
    colour = accent(*cut(studio, hero, whole)[:2])
    rows, columns = np.mgrid[0:HEIGHT, 0:WIDTH].astype("float32")
    halo = np.exp(-(((columns - hero.x) / 380) ** 2 + ((rows - hero.y) / 250) ** 2))
    picture = screen(picture, halo[..., None] * colour * GLOW)
    picture = screen(picture, sparks(key, colour, 26, hero.x - 120, False) + sparks(key, colour, 60, hero.x - 120, True))
    for figure in head.figures:
        art, opacity, place = cut(studio, figure, whole)
        if figure.back:
            art = ImageEnhance.Brightness(art.filter(ImageFilter.GaussianBlur(0.8))).enhance(0.8)
        if not whole:
            shadow = Image.new("L", picture.size, 0)
            shadow.paste(opacity, place)
            shadow = shadow.filter(ImageFilter.GaussianBlur(22)).point(lambda value: round(value * SHADE))
            picture.paste(Image.new("RGB", picture.size, (3, 14, 26)), (0, 0), shadow)
        picture.paste(art, place, opacity)
    return screen(picture, sparks(f"{key} front", colour, 16, hero.x, True))


def encode(image, budget: int) -> bytes:
    """The best quality that fits the budget."""
    for quality in range(82, 40, -4):
        buffer = io.BytesIO()
        image.save(buffer, "WEBP", quality=quality, method=6)
        if buffer.tell() <= budget:
            break
    return buffer.getvalue()


def dimensions(data: bytes) -> tuple[int, int]:
    """Size of a lossy WebP without an image library."""
    if data[:4] != b"RIFF" or data[8:16] != b"WEBPVP8 ":
        return (0, 0)
    return (int.from_bytes(data[26:28], "little") & 0x3FFF, int.from_bytes(data[28:30], "little") & 0x3FFF)


def check() -> list[str]:
    errors, seen = [], {}
    for key in HEADS:
        for width, (height, budget) in SIZES.items():
            file = FOLDER / f"{key}-{width}.webp"
            if not file.is_file():
                errors.append(f"{file.name}: missing")
                continue
            data = file.read_bytes()
            if dimensions(data) != (width, height):
                errors.append(f"{file.name}: {dimensions(data)}, expected {(width, height)}")
            if len(data) > budget:
                errors.append(f"{file.name}: {len(data)} bytes, the budget is {budget}")
            twin = seen.setdefault(hashlib.sha256(data).hexdigest(), file.name)
            if twin != file.name:
                errors.append(f"{file.name}: the same picture as {twin}")
    known = {f"{key}-{width}.webp" for key in HEADS for width in SIZES}
    errors += [f"{file.name}: not in HEADS" for file in sorted(FOLDER.glob("*")) if file.name not in known]
    heroes = {}
    for key, head in HEADS.items():
        twin = heroes.setdefault(tuple(figure.card for figure in head.figures), key)
        if twin != key:
            errors.append(f"{key}: the same hero as {twin}")
    return errors


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("keys", nargs="*", help="heads to draw, all by default")
    parser.add_argument("--check", action="store_true")
    parser.add_argument("--models", type=Path, help="folder with the two models")
    options = parser.parse_args()
    if not options.check:
        if Image is None or options.models is None:
            parser.error("drawing needs --models, Pillow, numpy and onnxruntime")
        unknown = set(options.keys) - set(HEADS)
        if unknown:
            parser.error(f"unknown heads: {', '.join(sorted(unknown))}")
        FOLDER.mkdir(exist_ok=True)
        studio = Studio(options.models)
        for key in options.keys or HEADS:
            picture = draw(studio, key)
            for width, (height, budget) in SIZES.items():
                data = encode(picture if width == WIDTH else picture.resize((width, height), Image.LANCZOS), budget)
                (FOLDER / f"{key}-{width}.webp").write_bytes(data)
                print(f"{key}-{width}.webp {len(data)}", flush=True)
    errors = check() if options.check or not options.keys else []
    print("\n".join(errors) or "Page heads: OK")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
