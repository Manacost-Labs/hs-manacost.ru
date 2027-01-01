#!/usr/bin/env python3
"""Find the place of the hero in card art (hs-manacost-category-archive/heroes/places.json).

An archetype page shows its signature card, a streamer page a hero skin. There are hundreds of them, and new ones come
every month, so these heads are put together in the browser, like the drawn ones of build.py: the whole 512px art the
page already has at the right edge, and a location of the class (locations/) in the colour of the art behind it.

places.json gives for a card six parts of the square and a colour: the head of the hero (x, y), the box of the picture
itself (left, top, right, bottom), because most art has flat margins, and the colour of the location. The page draws it
with HS_Section_Masthead::hero_art() and .hs-cat-head__scene. A card that is not here shows the middle of its art over
a blue location.

    python3 ops/page-heads/places.py --check                       # names and numbers
    python3 ops/page-heads/places.py --models DIR                  # add the cards of the live site that have no place yet
    python3 ops/page-heads/places.py --models DIR CARD ...         # find the named cards again
    python3 ops/page-heads/places.py --models DIR --sheet OUT.png CARD ...   # look: what a band of 224px shows of them

A wrong head is corrected by hand: the first two numbers of the card. So are a strip at the right edge (the fifth) and a
colour. Needs the packages of build.py and its models folder with `isnet-general-use.onnx` in it, which finds the figure.
"""

from __future__ import annotations

import argparse
import json
import re
import sys
import urllib.request
from pathlib import Path

from build import ARCHIVE, Image, Studio, frame, np, tint

PLACES = ARCHIVE / "heroes" / "places.json"
SITE = "https://hs-manacost.ru"
LISTS = ("/archetypes/", "/archetypes/wild/")  # they name the signature card of every archetype
SIGNATURE = r"/hs-archetypes/art/([A-Za-z0-9_]+)-128\.webp"
SKIN = r"/v1/512x/([A-Za-z0-9_]+)\.webp"
SIDE = 512
SIZE, BAND, ABOVE = 560, 224, 14  # --size of .hs-cat-head__scene, the height of a head, the air above the hero
PHONE = 176 / 340  # a phone shows a taller part of the square
MIDDLE = (0.5, 0.15)  # art without a figure
STRIP = 16  # pixels at the right edge where a flat strip is looked for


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
    return left, top, clean_edge(square, right, first), bottom


def clean_edge(square, right: int, first: int) -> int:
    """The right edge without a light or dark strip: the art stands flush with the head there, so even two pixels show."""
    pixels = np.asarray(square, "int16")[first : first + round(PHONE * SIDE), right - STRIP : right]
    steps = (np.abs(np.diff(pixels, axis=1)).max(2) > 24).mean(0)
    strip = np.where(steps > 0.3)[0]
    return right - STRIP + int(strip[0]) - 1 if len(strip) else right - 3


def first_row(y: float, top: float, bottom: float) -> float:
    """Where a head starts to show the art, as --top of .hs-cat-head__scene."""
    return max(top, min(y - ABOVE / SIZE, bottom - BAND / SIZE))


def colour(square, place: list[float]) -> str:
    """The colour of the location behind the part of the art a head shows."""
    _, y, left, top, right, bottom = place
    first = first_row(y, top, bottom)
    return "#" + "".join(f"{value:02x}" for value in tint(square.crop(tuple(round(edge * SIDE) for edge in (left, first, right, first + BAND / SIZE)))))


def find(studio: Studio, card: str) -> list[float | str]:
    square = studio.square(card).resize((SIDE, SIDE))
    x, y = head(studio, square)
    place = [round(value, 3) for value in (x, y, *(edge / SIDE for edge in box(square, y)))]
    return [*place, colour(square, place)]


def sheet(studio: Studio, places: dict[str, list[float | str]], cards: list[str], file: Path) -> None:
    """The art of the cards over their colour; the part a head does not show is dark."""
    from PIL import ImageDraw

    side, columns = 176, 9
    picture = Image.new("RGB", (columns * (side + 6), -(-len(cards) // columns) * (side + 20)), "white")
    draw = ImageDraw.Draw(picture)
    for number, card in enumerate(cards):
        x, y, left, top, right, bottom, ground = places[card]
        first = first_row(y, top, bottom)
        art = studio.square(card).resize((side, side))
        dark = art.point(lambda value: value * 2 // 5)
        shown = tuple(round(value * side) for value in (left, first, right, first + BAND / SIZE))
        dark.paste(art.crop(shown), shown[:2])
        place = (number % columns * (side + 6), number // columns * (side + 20))
        draw.rectangle((*place, place[0] + side + 5, place[1] + side + 19), fill=ground)
        picture.paste(dark, (place[0], place[1] + 14))
        draw.text(place, f"{card} {x} {y}", fill="white")
    picture.save(file)


def read_places() -> dict[str, list[float | str]]:
    return json.loads(PLACES.read_text(encoding="utf-8"))


def write_places(places: dict[str, list[float | str]]) -> None:
    rows = ",\n".join(f"{json.dumps(card)}: {json.dumps(place)}" for card, place in sorted(places.items()))
    PLACES.write_text("{\n" + rows + "\n}\n", encoding="utf-8")


def check() -> list[str]:
    errors = []
    for card, place in read_places().items():
        x, y, left, top, right, bottom, ground = place if len(place) == 7 else [-1] * 7
        # The last pixels of the square are often a strip of another colour, and they would stand at the edge of the head.
        inside = 0 <= left < x < right <= 0.995 and 0 <= top < bottom <= 1 and 0 <= y < bottom
        # A narrower or lower picture would not fill the band.
        if not re.fullmatch(r"\w+", card) or not inside or right - left < 0.5 or bottom - top < PHONE or not re.fullmatch("#[0-9a-f]{6}", str(ground)):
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
