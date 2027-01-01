#!/usr/bin/env python3
"""Draw the pictures of the page heads (hs-manacost-category-archive/heads/<key>-960.webp and -1680.webp).

Every page has its own hero, so a reader knows the page by its picture. A head picture is 960x260 CSS pixels: the
band shows its top 190-260 pixels, so the face stands near the top; its left side goes dark under the title
(category-archive.css). To the right edge stands the whole art of a card: nothing is cut out of it, because a mask
loses hands, hats and weapons. Behind it, sharp, lies the art of a location in the colour of the hero's art.

The locations of the class pages are also saved by themselves, without a colour and a hero (locations/<class>-<n>.webp):
the browser puts them behind the card of an archetype or a streamer (places.py).

    python3 ops/page-heads/build.py --check                       # names, sizes, weight, no two pages alike
    python3 ops/page-heads/build.py --models DIR [KEY ...]        # draw everything or the named heads

Drawing needs Pillow with WebP, numpy and onnxruntime, and a model in DIR: `realesr-general-x4v3.onnx` (Real-ESRGAN,
4x upscale of the 512px card art). It works on one picture at a time with two threads and stays under 1 GB. Downloads
and upscales are kept in DIR/cache. Source: official card art by Blizzard from art.hearthstonejson.com.

After a release that changes a picture, purge both its addresses without `?ver=`: the London and Novosibirsk edges
ignore the version and keep the old file.
"""

from __future__ import annotations

import argparse
import colorsys
import hashlib
import io
import sys
import urllib.request
from pathlib import Path
from typing import NamedTuple

try:
    import numpy as np
    from PIL import Image
except ImportError:  # --check works without them
    np = Image = None

ROOT = Path(__file__).resolve().parents[2]
ARCHIVE = ROOT / "wordpress/mu-plugins/hs-manacost-category-archive"
FOLDER, LOCATIONS = ARCHIVE / "heads", ARCHIVE / "locations"
CARD_ART = "https://art.hearthstonejson.com/v1/512x/{card}.jpg"
SIZES = {1680: (455, 120 * 1024), 960: (260, 46 * 1024)}  # width: height and byte budget
WIDTH, HEIGHT = 1680, 455
BAND = (1746, 336, 36 * 1024)  # a location by itself: the size of a head, 1.5 times larger, and the byte budget
CLASS_PAGES = ("class-", "decks-", "arena-")  # a class has three pages, so three locations
LARGEST = 1040  # a larger art loses its sharpness and the hero's hands
LUMA = np and np.array([0.3, 0.59, 0.11], "float32")
DEPTH, LIGHT = 0.21, 0.24  # brightness of a location's colour and of its picture, 0-1
DETAIL = 0.85  # how much of the location's picture shows through its colour


class Figure(NamedTuple):
    card: str
    fx: float  # the face in the art, in units of its longer side
    fy: float
    size: int  # the art's longer side in the picture; the last art grows until it reaches the right edge
    x: int = 1190  # where the face goes in the picture
    y: int = 176
    inset: tuple[float, float] = (0, 0)  # a frame inside the art to hide, left and right


class Head(NamedTuple):
    figures: list[Figure]  # left to right; the last one is the hero of the page
    scene: str  # location card
    top: float = 0.5  # which part of the scene to show: 0 its top, 1 its bottom
    hue: int | None = None  # colour of the scene, 0-359, where the art's own one does not suit


HEADS = {
    "archetypes": Head([Figure("GIL_692", 0.45, 0.4, 900)], "CATA_584", hue=218),
    "meta": Head([Figure("BOT_238", 0.51, 0.42, 760, y=230)], "TIME_044t1", hue=282),
    "matchups": Head([Figure("HERO_10k", 0.43, 0.36, 760, x=860, y=180), Figure("HERO_11b", 0.4, 0.28, 760, x=1370)], "BE_561"),
    "top-decks": Head([Figure("HERO_06j", 0.51, 0.33, 800, x=1288)], "CATA_492"),
    "fun-decks": Head([Figure("JAM_001", 0.31, 0.36, 700)], "JAM_009"),
    "vs-radar": Head([Figure("BG27_HERO_801", 0.49, 0.39, 900, inset=(0, 0.06))], "TIME_436"),
    "library": Head([Figure("HERO_08p", 0.43, 0.33, 760)], "REV_371"),
    "library-wild": Head([Figure("LOE_079", 0.48, 0.31, 800)], "REV_794"),
    "library-battlegrounds": Head([Figure("TB_BaconShop_HERO_36", 0.46, 0.5, 460, x=820, y=210), Figure("DALA_BOSS_99h", 0.46, 0.29, 760)], "WW_359t", hue=275),
    "assemble": Head([Figure("BG31_HERO_003", 0.48, 0.47, 660, y=200)], "TIME_044t2", hue=200),
    "leaderboards": Head([Figure("HERO_11b", 0.4, 0.28, 600, x=800, y=186), Figure("HERO_01aa", 0.52, 0.3, 860, x=1270)], "WON_015", hue=192),
    "streamers": Head([Figure("ETC_395", 0.38, 0.42, 820, y=164)], "BE_251"),
    "authors": Head([Figure("DAL_566", 0.33, 0.29, 700, x=800, y=186), Figure("BGDUO31_208", 0.38, 0.31, 800)], "REV_797"),
    "assets": Head([Figure("TOY_703", 0.38, 0.4, 760, y=200, inset=(0, 0.01))], "TOY_507"),
    "cosmetics": Head([Figure("ETC_420", 0.2, 0.31, 1000)], "VAC_334", hue=300),
    "patches": Head([Figure("EX1_083", 0.42, 0.34, 900, inset=(0, 0.07))], "REV_362"),
    "arena": Head([Figure("AT_128", 0.415, 0.37, 900)], "WON_015", 0.3),
    "arena-classes": Head([Figure("AT_132", 0.4, 0.25, 1050)], "WON_053t3"),
    "arena-cards": Head([Figure("AT_122", 0.44, 0.31, 1050)], "WON_053t5"),
    "arena-legendaries": Head([Figure("LOOT_541", 0.41, 0.31, 1000)], "JAIL_987"),
    "bg-section": Head([Figure("TB_BaconShopBob", 0.47, 0.32, 860, x=1160)], "WW_359t", 0.6),
    "bg-heroes": Head([Figure("TB_BaconShop_HERO_36", 0.46, 0.55, 860, y=230)], "WW_359t"),
    "bg-games": Head([Figure("BG20_HERO_201", 0.43, 0.34, 800, x=1244)], "JAIL_511"),
    "bg-strategies": Head([Figure("TB_BaconShopBob_SKIN_AI", 0.5, 0.33, 780, inset=(0, 0.02))], "TIME_211t1"),
    "bg-timewarp": Head([Figure("BG34_HERO_001", 0.4, 0.33, 900)], "VAC_522", hue=255),
    "bg-video": Head([Figure("ETC_113", 0.29, 0.34, 900)], "VAC_522"),
    "news": Head([Figure("TIME_034", 0.38, 0.33, 1050)], "WON_053t6", hue=275),
    "feed": Head([Figure("GIL_580", 0.35, 0.44, 820, y=230, inset=(0, 0.05))], "WW_001t11"),
    "feedback": Head([Figure("DAL_163", 0.48, 0.4, 700, y=196, inset=(0, 0.04))], "TIME_211t2", 0.25),
    "jobs": Head([Figure("VAC_430", 0.29, 0.36, 900, x=1272)], "VAC_425"),
    "partners": Head([Figure("CFM_807", 0.41, 0.32, 900)], "JAIL_987", 0.7, hue=262),
    "privacy": Head([Figure("DAL_088", 0.37, 0.36, 800)], "JAIL_877", hue=205),
    "about": Head([Figure("TB_BaconShopBob_SKIN_O", 0.45, 0.3, 800)], "WW_359t", 0.2),
    "blog": Head([Figure("DAL_566", 0.33, 0.29, 920)], "TOY_512"),
    "deck-articles": Head([Figure("ULD_003", 0.37, 0.3, 840)], "TLC_100t1"),
    "arena-decks": Head([Figure("EX1_399", 0.55, 0.36, 900, inset=(0, 0.07))], "NX2_036", hue=215),
    "fun-articles": Head([Figure("LETL_005H_01", 0.41, 0.33, 900)], "TOY_850"),
    "wild": Head([Figure("LOE_011", 0.44, 0.24, 900)], "TLC_100t2"),
    "wild-articles": Head([Figure("CFM_621", 0.45, 0.3, 1000)], "CATA_527"),
    "search": Head([Figure("BG23_HERO_303", 0.49, 0.36, 760, y=190)], "REV_290"),
    "guides": Head([Figure("HERO_08p", 0.43, 0.33, 620, x=800, y=190), Figure("HERO_08b", 0.49, 0.27, 860)], "REV_798"),
    "archetypes-wild": Head([Figure("HERO_01w", 0.53, 0.22, 900)], "TIME_446"),
    "meta-wild": Head([Figure("CFM_637", 0.38, 0.34, 800)], "VAC_425", 0.2),
    "matchups-wild": Head([Figure("HERO_02g", 0.36, 0.39, 740, x=800, y=180), Figure("HERO_03b", 0.54, 0.3, 720, x=1370)], "REV_750"),
    "bg-guides-heroes": Head([Figure("TB_BaconShopBob_SKIN_F", 0.45, 0.33, 800)], "JAIL_887"),
    "bg-guides-strategies": Head([Figure("TB_BaconShop_HERO_28", 0.45, 0.36, 720, inset=(0, 0.09))], "TIME_446"),
    "bg-guides": Head([Figure("BG20_HERO_102", 0.38, 0.36, 760)], "WW_359t", 0.8),
    "vip": Head([Figure("NEW1_030", 0.46, 0.28, 900, inset=(0.085, 0.08))], "REV_794"),
    "meta-game": Head([Figure("EX1_572", 0.45, 0.3, 860, inset=(0, 0.1))], "JAIL_877"),
    "video": Head([Figure("EX1_116", 0.42, 0.28, 900, inset=(0.12, 0.1))], "REV_362"),
    "history": Head([Figure("EX1_016", 0.45, 0.27, 1000)], "REV_290"),
    "classic": Head([Figure("EX1_562", 0.6, 0.3, 860)], "REV_362"),
    "class-meta": Head([Figure("EX1_563", 0.36, 0.22, 980)], "TIME_211t1"),
    "twist": Head([Figure("FP1_013", 0.47, 0.38, 800, inset=(0, 0.04))], "TIME_446", hue=255),
    "duels": Head([Figure("EX1_383", 0.4, 0.36, 1000)], "FIR_907", hue=215),
    "bluepost": Head([Figure("BGS_041", 0.5, 0.38, 800)], "TIME_810t2"),
    "new-set": Head([Figure("LOOT_357", 0.45, 0.17, 1050)], "TLC_100t1"),
    "anti-guides": Head([Figure("NEW1_040", 0.5, 0.4, 820, inset=(0.09, 0))], "TTN_465"),
    "newbies": Head([Figure("KAR_114", 0.37, 0.24, 1050)], "CATA_301"),
    "adventure": Head([Figure("LOE_076", 0.49, 0.34, 820)], "TLC_100t3"),
    "cheap": Head([Figure("JAIL_852", 0.41, 0.28, 900, inset=(0, 0.01))], "DEEP_019"),
    "analytics": Head([Figure("CS2_023", 0.5, 0.42, 860)], "VAC_425"),
    "mercenaries": Head([Figure("HERO_05d", 0.43, 0.34, 820)], "WON_053t7"),
    "arena-articles": Head([Figure("BAR_078", 0.56, 0.3, 1000)], "WON_053t4"),
    "tavern-brawl": Head([Figure("EX1_014", 0.47, 0.38, 800)], "TLC_100t2"),
    "rubric": Head([Figure("KAR_097", 0.4, 0.22, 1050)], "REV_371", hue=260),
    "author": Head([Figure("EX1_100", 0.47, 0.2, 950)], "REV_797"),
    "not-found": Head([Figure("EX1_557", 0.61, 0.33, 900)], "VAC_923t"),
    "tournament": Head([Figure("AT_090", 0.37, 0.25, 1000)], "WON_053t3"),
    "blackrock": Head([Figure("BRM_028", 0.39, 0.37, 950, inset=(0.155, 0.12))], "REV_362"),
    "naxxramas": Head([Figure("FP1_030", 0.4, 0.43, 800)], "NX2_036"),
    "old-pages": Head([Figure("EX1_558", 0.49, 0.4, 700)], "REV_794"),
    "class-deathknight": Head([Figure("HERO_11", 0.4, 0.28, 760)], "NX2_036"),
    "class-demonhunter": Head([Figure("HERO_10", 0.5, 0.34, 800)], "VAC_923t"),
    "class-druid": Head([Figure("HERO_06", 0.54, 0.32, 860)], "TIME_211t2"),
    "class-hunter": Head([Figure("HERO_05", 0.45, 0.33, 800)], "EDR_454"),
    "class-mage": Head([Figure("HERO_08", 0.5, 0.32, 820)], "REV_750", hue=218),
    "class-paladin": Head([Figure("HERO_04", 0.45, 0.33, 820, x=1232)], "TTN_465", hue=42),
    "class-priest": Head([Figure("HERO_09", 0.41, 0.28, 840)], "WON_103", hue=272),
    "class-rogue": Head([Figure("HERO_03", 0.49, 0.36, 840)], "REV_602"),
    "class-shaman": Head([Figure("HERO_02", 0.39, 0.43, 800, x=1196)], "DEEP_019"),
    "class-warlock": Head([Figure("HERO_07", 0.46, 0.3, 820)], "JAIL_987"),
    "class-warrior": Head([Figure("HERO_01", 0.49, 0.42, 820, x=1264)], "REV_797"),
    "decks-deathknight": Head([Figure("HERO_11l", 0.48, 0.32, 860)], "TTN_090"),
    "decks-demonhunter": Head([Figure("HERO_10c", 0.46, 0.4, 860)], "TLC_449"),
    "decks-druid": Head([Figure("HERO_06d", 0.48, 0.33, 900)], "TOY_507"),
    "decks-hunter": Head([Figure("HERO_05c", 0.47, 0.3, 820, x=1248)], "EDR_520"),
    "decks-mage": Head([Figure("HERO_08c", 0.49, 0.28, 840)], "FIR_907"),
    "decks-paladin": Head([Figure("HERO_04a", 0.51, 0.27, 900)], "REV_794"),
    "decks-priest": Head([Figure("HERO_09a", 0.38, 0.3, 860)], "TIME_211t1"),
    "decks-rogue": Head([Figure("HERO_03b", 0.54, 0.3, 800)], "VAC_929", hue=205),
    "decks-shaman": Head([Figure("HERO_02c", 0.52, 0.34, 800)], "VAC_425"),
    "decks-warlock": Head([Figure("HERO_07b", 0.43, 0.27, 900)], "CATA_492"),
    "decks-warrior": Head([Figure("HERO_01a", 0.5, 0.27, 860)], "REV_362"),
    "arena-deathknight": Head([Figure("HERO_11g", 0.47, 0.3, 840)], "REV_333"),
    "arena-demonhunter": Head([Figure("HERO_10f", 0.41, 0.32, 860)], "GDB_136t"),
    "arena-druid": Head([Figure("HERO_06b", 0.5, 0.3, 860)], "CATA_584"),
    "arena-hunter": Head([Figure("HERO_05a", 0.5, 0.29, 840, x=1262)], "CATA_301"),
    "arena-mage": Head([Figure("HERO_08a", 0.5, 0.29, 860)], "TIME_810"),
    "arena-paladin": Head([Figure("HERO_04d", 0.55, 0.28, 900)], "BE_251"),
    "arena-priest": Head([Figure("HERO_09c", 0.44, 0.34, 820, x=1224)], "TIME_436t2", hue=228),
    "arena-rogue": Head([Figure("HERO_03i", 0.45, 0.33, 800)], "VAC_517"),
    "arena-shaman": Head([Figure("HERO_02g", 0.36, 0.4, 840)], "CATA_477"),
    "arena-warlock": Head([Figure("HERO_07f", 0.31, 0.34, 820)], "MEND_044"),
    "arena-warrior": Head([Figure("HERO_01k", 0.42, 0.38, 860)], "WON_053t3", hue=178),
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
    """Downloads and upscales, kept between runs; a model is loaded only when something is missing."""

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

    def figure(self, art):
        """Where the main figure of a picture is: 1024x1024, white on black."""
        data = (np.asarray(art.resize((1024, 1024), Image.LANCZOS), "float32") / 255 - 0.5).transpose(2, 0, 1)[None]
        found = self.run("isnet-general-use.onnx", data)[0]
        found = (found - found.min()) / max(found.max() - found.min(), 1e-6)
        return Image.fromarray((found * 255).astype("uint8"))


def tint(art, hue: int | None = None) -> tuple[int, int, int]:
    """The colour of the location behind an art: the main hue of the art's left side, which comes out of it.
    A grey art gets a grey location; every colour is equally dark, so the white title reads on all of them."""
    pixels = np.asarray(art.resize((96, 64)).convert("HSV"), "float32") / 255
    vivid = pixels[..., 1] * np.sqrt(pixels[..., 2]) * np.linspace(2.4, -0.4, 96).clip(0)
    hues = np.bincount((pixels[..., 0] * 36).astype(int).ravel() % 36, vivid.ravel(), 36)
    main = (np.roll(hues, 1) + 2 * hues + np.roll(hues, -1)).argmax() / 36 + 1 / 72
    colour = np.array(colorsys.hsv_to_rgb(main if hue is None else hue / 360, min(0.74, 0.3 + 0.9 * vivid.mean()), 1))
    return tuple(int(value) for value in (colour * DEPTH / (colour @ LUMA) * 255).clip(0, 255).round())


def location(studio: Studio, card: str, top: float, size: tuple[int, int]):
    """The brightness of a location card's art, 0-1; equally dark for all locations."""
    image = studio.large(card)
    image = image.crop((24, 24, image.width - 24, image.height - 24))  # some art ends with a light line
    scale = max(size[0] / image.width, size[1] / image.height)
    image = image.resize((round(image.width * scale), round(image.height * scale)), Image.LANCZOS)
    x, y = (image.width - size[0]) // 2, round((image.height - size[1]) * top)
    light = np.asarray(image.crop((x, y, x + size[0], y + size[1])), "float32") / 255 @ LUMA
    light **= 1.2
    return (light * min(2, LIGHT / light.mean())).clip(0, 1)


def coloured(light, colour):
    """A location in one colour, as `mix-blend-mode: luminosity` does it in category-archive.css."""
    colour = np.array(colour, "float32") / 255
    picture = colour + (light - colour @ LUMA)[..., None]
    low, high = picture.min(2, keepdims=True), picture.max(2, keepdims=True)
    light = light[..., None]
    picture = np.where(low < 0, light + (picture - light) * light / np.maximum(light - low, 1e-6), picture)
    picture = np.where(high > 1, light + (picture - light) * (1 - light) / np.maximum(high - light, 1e-6), picture)
    return Image.fromarray(((colour + (picture - colour) * DETAIL).clip(0, 1) * 255 + 0.5).astype("uint8"))


def smooth(values):
    values = np.clip(values, 0, 1)
    return values * values * (3 - 2 * values)


def spot(art, figure: Figure, last: bool) -> tuple[int, int, int, int]:
    """Place and size of an art in the picture: always over its whole height, the last one up to the right edge."""
    across = art.width / max(art.size)
    size, end = figure.size, across * (1 - figure.inset[1])
    if last:
        size = min(LARGEST, max(size, (WIDTH - figure.x) / (end - figure.fx)))
    left = figure.x - figure.fx * size
    if last:
        left = max(left, WIDTH - end * size)
    height = art.height / max(art.size) * size
    top = max(HEIGHT - height, min(0, figure.y - figure.fy * size))
    return round(left), round(top), round(across * size), round(height)


def draw(studio: Studio, key: str):
    head, arts = HEADS[key], []
    for figure in head.figures:
        art = studio.large(figure.card)
        left, top, *size = spot(art, figure, figure is head.figures[-1])
        arts.append((figure, art.resize(size, Image.LANCZOS), left, top))
    figure, art, left, top = arts[-1]
    shown = art.crop((round(figure.inset[0] * art.width), -top, min(art.width, WIDTH - left), HEIGHT - top))
    picture = coloured(location(studio, head.scene, head.top, (WIDTH, HEIGHT)), tint(shown, head.hue))
    for figure, art, left, top in arts:
        across = np.linspace(0, 1, art.width)
        face = figure.fx * max(art.size) / art.width
        # The art comes out of the location at its left side, before the face.
        opacity = smooth((across - figure.inset[0]) / min(0.36, max(0.12, face - figure.inset[0] - 0.1)))
        if figure is not head.figures[-1]:
            opacity *= smooth((1 - figure.inset[1] - across) / 0.36)
        opacity = Image.fromarray(np.repeat((opacity * 255).astype("uint8")[None], art.height, 0))
        picture.paste(art, (left, top), opacity)
    return picture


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


def class_locations() -> dict[str, Head]:
    """<class>-<n> => the class page whose location it is."""
    classes = [key.removeprefix(CLASS_PAGES[0]) for key in HEADS if key.startswith(CLASS_PAGES[0]) and f"decks-{key.removeprefix('class-')}" in HEADS]
    return {f"{name}-{number}": HEADS[page + name] for name in classes for number, page in enumerate(CLASS_PAGES)}


def check() -> list[str]:
    errors, seen = [], {}
    expected = {FOLDER / f"{key}-{width}.webp": ((width, height), budget) for key in HEADS for width, (height, budget) in SIZES.items()}
    expected |= {LOCATIONS / f"{name}.webp": (BAND[:2], BAND[2]) for name in class_locations()}
    for file, (size, budget) in expected.items():
        if not file.is_file():
            errors.append(f"{file.name}: missing")
            continue
        data = file.read_bytes()
        if dimensions(data) != size:
            errors.append(f"{file.name}: {dimensions(data)}, expected {size}")
        if len(data) > budget:
            errors.append(f"{file.name}: {len(data)} bytes, the budget is {budget}")
        twin = seen.setdefault(hashlib.sha256(data).hexdigest(), file.name)
        if twin != file.name:
            errors.append(f"{file.name}: the same picture as {twin}")
    errors += [f"{file.name}: not in HEADS" for folder in (FOLDER, LOCATIONS) for file in sorted(folder.glob("*")) if file not in expected]
    heroes = {}
    for key, head in HEADS.items():
        twin = heroes.setdefault(tuple(figure.card for figure in head.figures), key)
        if twin != key:
            errors.append(f"{key}: the same hero as {twin}")
    return errors


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("keys", nargs="*", help="heads to draw; all heads and locations by default")
    parser.add_argument("--check", action="store_true")
    parser.add_argument("--models", type=Path, help="folder with the model")
    options = parser.parse_args()
    if not options.check:
        if Image is None or options.models is None:
            parser.error("drawing needs --models, Pillow, numpy and onnxruntime")
        unknown = set(options.keys) - set(HEADS)
        if unknown:
            parser.error(f"unknown heads: {', '.join(sorted(unknown))}")
        studio = Studio(options.models)
        for folder in (FOLDER, LOCATIONS):
            folder.mkdir(exist_ok=True)
        for key in options.keys or HEADS:
            picture = draw(studio, key)
            for width, (height, budget) in SIZES.items():
                data = encode(picture if width == WIDTH else picture.resize((width, height), Image.LANCZOS), budget)
                (FOLDER / f"{key}-{width}.webp").write_bytes(data)
                print(f"{key}-{width}.webp {len(data)}", flush=True)
        drawn = [HEADS[key] for key in options.keys or HEADS]
        for name, head in class_locations().items():
            if head not in drawn:
                continue
            light = location(studio, head.scene, head.top, BAND[:2])
            data = encode(Image.fromarray((light * 255 + 0.5).astype("uint8")), BAND[2])
            (LOCATIONS / f"{name}.webp").write_bytes(data)
            print(f"{name}.webp {len(data)}", flush=True)
    errors = check() if options.check or not options.keys else []
    print("\n".join(errors) or "Page heads: OK")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
