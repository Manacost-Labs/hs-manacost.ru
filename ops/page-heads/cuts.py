#!/usr/bin/env python3
"""Cut the heroes of one-card pages out of their art (hs-manacost-category-archive/heroes/ and scenes/).

An archetype page shows its signature card, a streamer page a hero skin. There are hundreds of them, and new ones
come every month, so these heads are put together in the browser: the 512px art the page already has, the mask
heroes/<card>.webp over it, and behind them an empty scene of the class, scenes/<class>-<0..2>.webp. places.php says
where the head of the figure is in the square art (x, y) and the colour of its light. The page draws them with
HS_Section_Masthead::hero_art() and .hs-cat-head__hero.

A spell, a landscape or a swarm has no figure to cut out: it is listed in OWN or falls under COVER, gets no mask,
keeps its own ground and fades into the scene. So does a card newer than the last run.

    python3 ops/page-heads/cuts.py --check                    # names, sizes, weight, places
    python3 ops/page-heads/cuts.py --models DIR               # cut the cards of the live site that have no place yet
    python3 ops/page-heads/cuts.py --models DIR CARD ...      # cut the named cards again
    python3 ops/page-heads/cuts.py --models DIR --scenes      # draw the scenes again

Needs the same packages and models as build.py; about 1.5 seconds and 2 GB of memory for a card.
"""

from __future__ import annotations

import argparse
import io
import re
import sys
import urllib.request
from pathlib import Path

from build import FOLDER, HEADS, Figure, Image, Studio, accent, dimensions, encode, frame, ground, np, smooth

HEROES = FOLDER.parent / "heroes"
SCENES = FOLDER.parent / "scenes"
PLACES = HEROES / "places.php"
SITE = "https://hs-manacost.ru"
LISTS = ("/archetypes/", "/archetypes/wild/")  # they name the signature card of every archetype
SIGNATURE = r"/hs-archetypes/art/([A-Za-z0-9_]+)-128\.webp"
SKIN = r"/v1/512x/([A-Za-z0-9_]+)\.webp"
CLASSES = sorted(key.removeprefix("decks-") for key in HEADS if key.startswith("decks-"))
KINDS = ("class-", "decks-", "arena-")  # scene number => prefix of the page whose scene it is
SIDE, MASK_BYTES = 256, 10 * 1024
SCENE, SCENE_BYTES = (960, 260), 40 * 1024
COVER, TALL = 0.1, 0.4  # a smaller or lower figure is not a hero
MIDDLE = 0.17  # where the art of a card without a figure starts

# The cut-out missed the subject or tore it: the art keeps its own ground. Card => top of the part to show.
OWN = {
    **dict.fromkeys(
        (
            "BE_998 CATA_140 CATA_190h CATA_303 CATA_306 CORE_AT_123 CORE_BT_187 CORE_CATA_001 CORE_EDR_003 CS2_091 "
            "DEEP_005 DMF_534 EDR_456 EDR_531 END_009 ETC_338 JAIL_125 JAIL_881 RLK_843 SW_405 TOY_605 TTN_811 ULD_291 "
            "UNG_028 VAC_507 WC_006 WON_012 WORK_013 WW_026 WW_411 WW_811"
        ).split(),
        MIDDLE,
    ),
    "HERO_02bu": 0.08,
    "HERO_07bc": 0.3,
    "HERO_08al": 0.14,
    "HERO_11f": 0.08,
    "HERO_11l": 0.08,
}

# The head is not where the top of the figure is (a staff, wings, a raised hand). Card => x, y.
HEAD = {
    "CFM_315": (0.54, 0.2),
    "CORE_EX1_414": (0.41, 0.12),
    "CORE_GIL_623": (0.5, 0.22),
    "HERO_09bw": (0.48, 0.14),
    "JAIL_379": (0.55, 0.2),
}


def page(path: str) -> str:
    request = urllib.request.Request(SITE + path, headers={"User-Agent": "Mozilla/5.0"})
    with urllib.request.urlopen(request, timeout=60) as response:
        return response.read().decode("utf-8", "replace")


def site_cards() -> list[str]:
    """Signature cards of the archetypes and the skins on the streamer pages."""
    cards = [card for path in LISTS for card in re.findall(SIGNATURE, page(path))]
    for path in sorted(set(re.findall(r"/streamers/[a-z0-9_-]+/", page("/streamers/")))):
        head = page(path).partition("hs-cat-head")[2].partition("<h1")[0]
        cards += re.findall(SKIN, head)
    return list(dict.fromkeys(cards))


def figure(studio: Studio, card: str):
    """The figure in the whole square, 512x512."""
    file = studio.cache / f"{card}-square.png"
    if not file.exists():
        square = studio.square(card).resize((512, 512), Image.LANCZOS)
        box = frame(square)
        mask = Image.new("L", square.size, 0)
        mask.paste(studio.figure(square.crop(box)).resize((box[2] - box[0], box[3] - box[1]), Image.BICUBIC), box[:2])
        mask.save(file)
    return Image.open(file).convert("L")


def place(mask) -> tuple[float, float, float, float]:
    """The head: the middle of the upper third of the figure and its top; then how much and how tall it is."""
    solid = np.asarray(mask.resize((128, 128), Image.BOX)) > 128
    rows = np.where(solid.sum(1) >= 128 * 0.09)[0]
    if not len(rows):
        return 0.5, MIDDLE, float(solid.mean()), 0
    top, bottom = rows[0], rows[-1]
    return float(np.median(np.where(solid[top : top + 40])[1])) / 128, top / 128, float(solid.mean()), (bottom - top) / 128


def opacity(mask, top: float):
    """Crisp edges; where the art itself cuts the figure off, a soft end."""
    alpha = np.clip((np.asarray(mask.resize((SIDE, SIDE), Image.LANCZOS), "float32") / 255 - 0.18) / 0.5, 0, 1)
    columns = np.where((np.asarray(mask.resize((128, 128), Image.BOX)) > 128).any(0))[0]
    across = np.linspace(0, 1, SIDE)
    left, right = columns[0] / 128, (columns[-1] + 1) / 128
    if left < 0.2:
        alpha = alpha * smooth((across - left) / 0.06)
    if right > 0.8:
        alpha = alpha * smooth((right - across) / 0.06)
    if top < 0.05:
        alpha = alpha * smooth(np.linspace(0, 1, SIDE) / 0.05)[:, None]
    return Image.fromarray((alpha * 255).astype("uint8"))


def cut(studio: Studio, card: str) -> tuple[float, float, str]:
    """Write the mask of a card and return its place."""
    file, mask = HEROES / f"{card}.webp", figure(studio, card)
    x, y, cover, tall = place(mask)
    square = studio.square(card)
    if card in OWN or cover < COVER or tall < TALL:
        file.unlink(missing_ok=True)
        x, y, alpha = 0.5, OWN.get(card, MIDDLE), Image.new("L", (SIDE, SIDE), 255)
    else:
        x, y = HEAD.get(card, (x, y))
        alpha = opacity(mask, y)
        picture = Image.new("RGBA", (SIDE, SIDE), (0, 0, 0, 0))
        picture.putalpha(alpha)
        buffer = io.BytesIO()
        picture.save(buffer, "WEBP", quality=10, alpha_quality=70, method=6)
        file.write_bytes(buffer.getvalue())
    return round(x, 3), round(y, 3), "".join(f"{round(value):02x}" for value in accent(square, alpha))


def scene(studio: Studio, key: str) -> bytes:
    """The ground of a class page without its hero."""
    empty = HEADS[key]._replace(figures=[Figure("", 0.5, 0.3, 800)])
    return encode(ground(studio, empty).resize(SCENE, Image.LANCZOS), SCENE_BYTES)


def read_places() -> dict[str, tuple[float, float, str]]:
    text = PLACES.read_text(encoding="utf-8") if PLACES.is_file() else ""
    rows = re.findall(r"^\t'(\w+)'\s*=> array\( ([\d.]+), ([\d.]+), '([0-9a-f]{6})' \),$", text, re.M)
    if len(rows) != text.count(" => array("):
        raise SystemExit("places.php: a row of another shape")
    return {card: (float(x), float(y), light) for card, x, y, light in rows}


def write_places(places: dict[str, tuple[float, float, str]]) -> None:
    width = max(map(len, places)) + 2
    rows = "".join(f"\t{chr(39) + card + chr(39):{width}} => array( {x:g}, {y:g}, '{light}' ),\n" for card, (x, y, light) in sorted(places.items()))
    PLACES.write_text(
        "<?php\n/**\n * Heroes of one-card pages: card => x and y of the head in the square art, colour of its light.\n"
        " * Written by ops/page-heads/cuts.py. A card without <card>.webp keeps its own ground.\n *\n * @package HSManacost\n */\n\n"
        "defined( 'ABSPATH' ) || exit;\n\nreturn array(\n" + rows + ");\n",
        encoding="utf-8",
    )


def size_with_alpha(data: bytes) -> tuple[int, int]:
    """Size of a WebP with transparency without an image library."""
    if data[:4] != b"RIFF" or data[8:16] != b"WEBPVP8X":
        return (0, 0)
    return (int.from_bytes(data[24:27], "little") + 1, int.from_bytes(data[27:30], "little") + 1)


def check() -> list[str]:
    errors, places = [], read_places()
    for card, (x, y, _light) in places.items():
        if not (0 < x < 1 and 0 <= y < 0.6):
            errors.append(f"{card}: the head is outside the art")
    for file in sorted(HEROES.glob("*")):
        if file == PLACES:
            continue
        data = file.read_bytes()
        if file.stem not in places or file.suffix != ".webp":
            errors.append(f"{file.name}: not in places.php")
        if size_with_alpha(data) != (SIDE, SIDE) or len(data) > MASK_BYTES:
            errors.append(f"{file.name}: {size_with_alpha(data)}, {len(data)} bytes")
    errors += [f"{card}: in OWN, but has a mask" for card in OWN if (HEROES / f"{card}.webp").exists()]
    expected = {f"{name}-{number}.webp" for name in CLASSES for number in range(len(KINDS))}
    found = {file.name for file in SCENES.glob("*")}
    errors += [f"{name}: a scene too many or missing" for name in sorted(expected ^ found)]
    for name in sorted(expected & found):
        data = (SCENES / name).read_bytes()
        if dimensions(data) != SCENE or len(data) > SCENE_BYTES:
            errors.append(f"{name}: {dimensions(data)}, {len(data)} bytes")
    return errors


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("cards", nargs="*", help="cards to cut again; without them, the new cards of the site")
    parser.add_argument("--check", action="store_true")
    parser.add_argument("--scenes", action="store_true", help="draw the scenes, not the heroes")
    parser.add_argument("--models", type=Path, help="folder with the models of build.py")
    options = parser.parse_args()
    if not options.check:
        if Image is None or options.models is None:
            parser.error("drawing needs --models, Pillow, numpy and onnxruntime")
        studio = Studio(options.models)
        HEROES.mkdir(exist_ok=True)
        SCENES.mkdir(exist_ok=True)
        if options.scenes:
            for name in CLASSES:
                for number, prefix in enumerate(KINDS):
                    (SCENES / f"{name}-{number}.webp").write_bytes(scene(studio, prefix + name))
        else:
            places = read_places()
            for card in options.cards or [card for card in site_cards() if card not in places]:
                places[card] = cut(studio, card)
                print(card, *places[card], "" if (HEROES / f"{card}.webp").exists() else "own ground", flush=True)
            write_places(places)
    errors = check()
    print("\n".join(errors) or "Heroes: OK")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
