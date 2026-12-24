#!/usr/bin/env python3
"""Rebuilds the site header icon block in site-header.css from Material Symbols Rounded.

The header draws its icons as CSS masks (one cached stylesheet, no icon markup in the page). Each icon is the outline
of one Material Symbols Rounded glyph, taken from the variable font at a fixed instance, so every icon shares one
stroke and one corner style.

Usage (fonttools is only needed here, never on the server):
    python3 -m venv /tmp/icons && /tmp/icons/bin/pip install fonttools==4.55.3
    /tmp/icons/bin/python ops/site-header/build-icons.py [path/to/MaterialSymbolsRounded[FILL,GRAD,opsz,wght].ttf]

Material Symbols: Apache License 2.0, Copyright Google LLC (see hs-manacost-site-header/icons-LICENSE.txt).
"""
import re
import sys
from pathlib import Path

from fontTools.pens.basePen import BasePen
from fontTools.ttLib import TTFont
from fontTools.varLib import instancer

ROOT = Path(__file__).resolve().parents[2]
CSS = ROOT / "wordpress/mu-plugins/hs-manacost-site-header/site-header.css"
FONT = Path("/opt/ai-agent-resources/repos/material-design-icons/variablefont/MaterialSymbolsRounded[FILL,GRAD,opsz,wght].ttf")
START, END = "/* icons:start", "/* icons:end */"

# Header icon name -> Material Symbols name. Names on the left are the ones tree.php and class-render.php use.
ICONS = {
    "home": "home",
    "news": "newspaper",
    "feed": "feed",
    "crown": "crown",
    "route": "route",
    "book": "menu_book",
    "video": "smart_display",
    "cards": "playing_cards",
    "chart": "leaderboard",
    "report": "article",
    "radar": "radar",
    "trend": "trending_up",
    "category": "category",
    "compare": "compare_arrows",
    "build": "build",
    "layers": "layers",
    "calendar": "calendar_month",
    "strategy": "strategy",
    "library": "library_books",
    "hero": "shield_person",
    "school": "school",
    "medal": "military_tech",
    "rated": "cards_star",
    "groups": "groups",
    "deck": "style",
    "map": "map",
    "history": "history",
    "patch": "difference",
    "mug": "sports_bar",
    "sprout": "psychiatry",
    "grid": "grid_view",
    "hourglass": "hourglass",
    "dice": "casino",
    "ban": "block",
    "sword": "swords",
    "team": "group",
    "star": "star",
    "shield": "shield",
    "infinity": "all_inclusive",
    "pen": "edit",
    "user": "person",
    "search": "search",
    "chevron": "expand_more",
    "next": "chevron_right",
    "back": "arrow_back",
    "arrow": "arrow_forward",
    "moon": "dark_mode",
    "sun": "light_mode",
    "send": "send",
    "trophy": "trophy",
}
# Regular weight at the 20px optical size: the header shows its icons at 18-22px.
AXES = {"FILL": 0, "GRAD": 0, "opsz": 20, "wght": 400}
# The section arrows sit next to bold labels and get the medium weight.
HEAVIER = {"chevron": 500}


class CompactPen(BasePen):
    """Short SVG path: whole units (1/960 of the icon), relative steps, no zero-length or straight curves.

    Variable font instances keep the points of every master, so many segments collapse to nothing at one weight.
    """

    def __init__(self, glyphs):
        super().__init__(glyphs)
        self.parts = []
        self.current = self.start = (0, 0)

    @staticmethod
    def point(p):
        # Font units are y-up with the baseline at 0; SVG is y-down, hence the 0 -960 960 960 view box.
        return (round(p[0]), -round(p[1]))

    def _moveTo(self, p):
        self.parts.append(("m", self.point(p)))
        self.current = self.start = self.point(p)

    def _lineTo(self, p):
        p = self.point(p)
        if p != self.current:
            self.parts.append(("l", p))
            self.current = p

    def _qCurveToOne(self, c, p):
        c, p = self.point(c), self.point(p)
        if c in (self.current, p):
            self._lineTo((p[0], -p[1]))
        else:
            self.parts.append(("q", c, p))
            self.current = p

    def _curveToOne(self, c1, c2, p):
        raise SystemExit("cubic outlines are not expected in Material Symbols")

    def _closePath(self):
        if self.parts and self.parts[-1][0] == "l" and self.parts[-1][1] == self.start:
            self.parts.pop()
        self.parts.append(("z",))
        self.current = self.start

    def _endPath(self):
        self.current = self.start

    def svg(self) -> str:
        out, here, last = [], (0, 0), ""
        for part in self.parts:
            kind = part[0]
            if kind == "z":
                out.append("z")
                here, last = self.start_of(out, here), "z"
                continue
            end = part[-1]
            dx, dy = end[0] - here[0], end[1] - here[1]
            if kind == "m":
                cmd, nums = ("M", [end[0], end[1]]) if not out else ("m", [dx, dy])
                self.sub = end
            elif kind == "l":
                cmd, nums = ("h", [dx]) if dy == 0 else ("v", [dy]) if dx == 0 else ("l", [dx, dy])
            else:
                c = part[1]
                cmd, nums = "q", [c[0] - here[0], c[1] - here[1], dx, dy]
            text = "" if cmd == last and cmd not in "Mm" else cmd
            for n in nums:
                text += ("" if (text and text[-1] in "MmlhvqLHVQ") or n < 0 else " ") + str(n)
            out.append(text)
            here, last = end, cmd
        return "".join(out).replace("z ", "z")

    def start_of(self, out, here):
        return self.sub


def outlines(font_path: Path, weight: int) -> tuple:
    font = instancer.instantiateVariableFont(TTFont(str(font_path)), {**AXES, "wght": weight})
    codepoints = {}
    for line in font_path.with_suffix(".codepoints").read_text(encoding="utf-8").splitlines():
        name, code = line.split()
        codepoints.setdefault(name, int(code, 16))
    return font.getBestCmap(), font.getGlyphSet(), codepoints


def path_data(cmap, glyphs, codepoints, symbol: str) -> str:
    pen = CompactPen(glyphs)
    glyphs[cmap[codepoints[symbol]]].draw(pen)
    return pen.svg()


def main() -> None:
    font_path = Path(sys.argv[1]) if len(sys.argv) > 1 else FONT
    cache = {}
    rules = []
    for name, symbol in ICONS.items():
        weight = HEAVIER.get(name, AXES["wght"])
        if weight not in cache:
            cache[weight] = outlines(font_path, weight)
        data = path_data(*cache[weight], symbol)
        if re.search(r"[^Mmlhvqz0-9 \-]", data):
            raise SystemExit(f"unexpected character in {symbol}")
        svg = "%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 -960 960 960'%3E%3Cpath d='" + data + "'/%3E%3C/svg%3E"
        rules.append(f'.hs-hdr .hs-hdr__i--{name} {{ --hh-i: url("data:image/svg+xml,{svg}"); }}')
    axes = ", ".join(f"{k} {v}" for k, v in AXES.items())
    block = (
        f"{START}: generated by ops/site-header/build-icons.py from Material Symbols Rounded ({axes}; chevron wght 500).\n"
        "   Apache License 2.0, Copyright Google LLC, see icons-LICENSE.txt. Do not edit by hand. */\n"
        + "\n".join(rules)
        + "\n"
        + END
    )
    css = CSS.read_text(encoding="utf-8")
    start, end = css.find(START), css.find(END)
    if start < 0 or end < start:
        raise SystemExit("icon markers not found in site-header.css")
    CSS.write_text(css[:start] + block + css[end + len(END):], encoding="utf-8")
    print(f"{len(rules)} icons written")


if __name__ == "__main__":
    main()
