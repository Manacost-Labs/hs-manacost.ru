#!/usr/bin/env python3
"""Find the place of the hero in card art (hs-manacost-category-archive/heroes/places.json).

An archetype page shows its signature card, a streamer page a hero skin. There are hundreds of them, and new ones come
every month, so these heads are put together in the browser: the whole 512px art the page already has, and the same art,
mirrored and blurred, to the sides of it. Nothing is cut out of the art: a mask loses hands, hats and weapons.

places.json gives for a card six parts of the square: the head of the hero (x, y) and the box of the picture itself
(left, top, right, bottom), because most art has flat margins. The page draws it with HS_Section_Masthead::hero_art()
and .hs-cat-head__scene. A card that is not here shows the middle of its art.

    python3 ops/page-heads/places.py --check                       # names and numbers
    python3 ops/page-heads/places.py --models DIR                  # add the cards of the live site that have no place yet
    python3 ops/page-heads/places.py --models DIR CARD ...         # find the named cards again
    python3 ops/page-heads/places.py --models DIR --sheet OUT.png CARD ...   # look: what a band of 224px shows of them

A wrong head is corrected by hand: the first two numbers of the card. Needs the packages and models of build.py.
"""

from __future__ import annotations

import argparse
import json
import re
import sys
import urllib.request
from pathlib import Path

from build import FOLDER, Image, Studio, frame, np

PLACES = FOLDER.parent / "heroes" / "places.json"
SITE = "https://hs-manacost.ru"
LISTS = ("/archetypes/", "/archetypes/wild/")  # they name the signature card of every archetype
SIGNATURE = r"/hs-archetypes/art/([A-Za-z0-9_]+)-128\.webp"
SKIN = r"/v1/512x/([A-Za-z0-9_]+)\.webp"
SIDE = 512
SIZE, BAND, ABOVE = 520, 224, 14  # --size of .hs-cat-head__scene, the height of a head, the air above the hero
PHONE = 176 / 330  # a phone shows a taller part of the square
MIDDLE = (0.5, 0.15)  # art without a figure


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


def head(studio: Studio, square) -> tuple[float, float]:
    """The middle of the upper third of the figure and its top."""
    left, top, right, bottom = frame(square)
    found = np.zeros((SIDE, SIDE))
    found[top:bottom, left:right] = np.asarray(studio.figure(square.crop((left, top, right, bottom))).resize((right - left, bottom - top)))
    solid = np.asarray(Image.fromarray(found.astype("uint8")).resize((128, 128), Image.BOX)) > 128
    rows = np.where(solid.sum(1) >= 12)[0]
    if solid.mean() < 0.1 or not len(rows) or rows[-1] - rows[0] < 51:
        return MIDDLE
    return float(np.median(np.where(solid[rows[0] : rows[0] + 40])[1])) / 128, min(0.3, rows[0] / 128)


def margins(square):
    """Pixels of the margins: white, grey or black like a corner of the square and reached from its edge."""
    pixels, found = np.asarray(square, "int16"), np.zeros((SIDE, SIDE), bool)
    for rows in (slice(0, 6), slice(-6, None)):
        for columns in (slice(0, 6), slice(-6, None)):
            corner = np.median(pixels[rows, columns].reshape(-1, 3), 0)
            if corner.max() - corner.min() > 14:
                continue
            near = np.abs(pixels - corner).max(2) < 10
            for axis in (0, 1):
                found |= np.logical_and.accumulate(near, axis) | np.flip(np.logical_and.accumulate(np.flip(near, axis), axis), axis)
    return found


def box(square, y: float) -> tuple[int, int, int, int]:
    """The picture without its margins in the rows a head shows; old art is often tilted or has torn corners."""
    left, top, right, bottom = frame(square)
    flat = margins(square)
    while top < SIDE // 4 and flat[top, left:right].mean() > 0.5:
        top += 1
    while bottom > SIDE * 3 // 4 and flat[bottom - 1, left:right].mean() > 0.5:
        bottom -= 1
    first = max(top, round((y - ABOVE / SIZE) * SIDE))
    share = flat[first : min(bottom, first + round(PHONE * SIDE))].mean(0)
    while left < SIDE * 0.4 and share[left] > 0.02:
        left += 1
    while right > SIDE * 0.6 and share[right - 1] > 0.02:
        right -= 1
    return left, top, right, bottom


def find(studio: Studio, card: str, point: tuple[float, float] | None = None) -> list[float]:
    square = studio.square(card).resize((SIDE, SIDE))
    x, y = point or head(studio, square)
    return [round(value, 3) for value in (x, y, *(edge / SIDE for edge in box(square, y)))]


def sheet(studio: Studio, places: dict[str, list[float]], cards: list[str], file: Path) -> None:
    """The art of the cards; the part a head does not show is dark."""
    from PIL import ImageDraw

    side, columns = 176, 9
    picture = Image.new("RGB", (columns * (side + 6), -(-len(cards) // columns) * (side + 20)), "white")
    draw = ImageDraw.Draw(picture)
    for number, card in enumerate(cards):
        x, y, left, top, right, bottom = places[card]
        first = max(top, min(y - ABOVE / SIZE, bottom - BAND / SIZE))
        art = studio.square(card).resize((side, side))
        dark = art.point(lambda value: value * 2 // 5)
        shown = tuple(round(value * side) for value in (left, first, right, first + BAND / SIZE))
        dark.paste(art.crop(shown), shown[:2])
        place = (number % columns * (side + 6), number // columns * (side + 20))
        picture.paste(dark, (place[0], place[1] + 14))
        draw.text(place, f"{card} {x} {y}", fill="black")
    picture.save(file)


def read_places() -> dict[str, list[float]]:
    return json.loads(PLACES.read_text(encoding="utf-8"))


def write_places(places: dict[str, list[float]]) -> None:
    rows = ",\n".join(f"{json.dumps(card)}: {json.dumps(place)}" for card, place in sorted(places.items()))
    PLACES.write_text("{\n" + rows + "\n}\n", encoding="utf-8")


def check() -> list[str]:
    errors = []
    for card, place in read_places().items():
        x, y, left, top, right, bottom = place if len(place) == 6 else [-1] * 6
        inside = 0 <= left < x < right <= 1 and 0 <= top < bottom <= 1 and 0 <= y < bottom
        # A narrower or lower picture would not fill the band.
        if not re.fullmatch(r"\w+", card) or not inside or right - left < 0.5 or bottom - top < PHONE:
            errors.append(f"{card}: {place}")
    errors += [f"{file.name}: not used" for file in PLACES.parent.iterdir() if file != PLACES]
    return errors


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("cards", nargs="*", help="cards to find again; without them, the new cards of the site")
    parser.add_argument("--check", action="store_true")
    parser.add_argument("--sheet", type=Path, help="draw the named cards, or all of them, instead of finding them")
    parser.add_argument("--models", type=Path, help="folder with the models of build.py")
    options = parser.parse_args()
    if not options.check:
        if Image is None or options.models is None:
            parser.error("drawing needs --models, Pillow, numpy and onnxruntime")
        studio, places = Studio(options.models), read_places()
        if options.sheet:
            sheet(studio, places, options.cards or sorted(places), options.sheet)
        else:
            for card in options.cards or [card for card in site_cards() if card not in places]:
                places[card] = find(studio, card)
                print(card, *places[card], flush=True)
            write_places(places)
    errors = check()
    print("\n".join(errors) or "Heroes: OK")
    return 1 if errors else 0


if __name__ == "__main__":
    sys.exit(main())
