"""Head pictures: every page has its own hero, drawn by ops/page-heads/build.py or placed by places.py."""

import importlib.util
import json
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BUILDER = ROOT / "ops/page-heads/build.py"
WORDPRESS = ROOT / "wordpress"


def heads():
    spec = importlib.util.spec_from_file_location("page_heads", BUILDER)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return set(module.HEADS)


class PageHeadsTest(unittest.TestCase):
    def test_pictures_match_the_table(self):
        result = subprocess.run(["python3", "-B", str(BUILDER), "--check"], capture_output=True, text=True, timeout=60)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)

    def test_heroes_of_cards_have_a_place(self):
        result = subprocess.run(["python3", "-B", str(BUILDER.with_name("places.py")), "--check"], capture_output=True, text=True, timeout=60)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        places = json.loads((WORDPRESS / "mu-plugins/hs-manacost-category-archive/heroes/places.json").read_text(encoding="utf-8"))
        self.assertGreater(len(places), 500)

    def test_every_picture_is_shown_by_a_page(self):
        sources = [*WORDPRESS.glob("mu-plugins/**/*.php"), WORDPRESS / "plugins/hs-parses-graphs-wp/radar-page.php"]
        names = set()
        for path in sources:
            if "hs-manacost-site-header" not in path.parts:
                names |= set(re.findall(r"'([a-z-]+)'", path.read_text(encoding="utf-8", errors="replace")))
        # Class pages add the class to a prefix.
        data = (WORDPRESS / "mu-plugins/hs-manacost-category-archive/data.php").read_text(encoding="utf-8")
        block = data[data.index("const CLASSES"):]
        classes = set(re.findall(r"=>\s*'([a-z]+)'", block[:block.index(");")]))
        self.assertEqual(len(classes), 11, classes)
        names |= {prefix + name for prefix in names if prefix in ("class-", "decks-", "arena-") for name in classes}
        self.assertEqual(heads() - names, set(), "Pictures no page shows")

    def test_rubrics_and_plain_pages_have_their_picture(self):
        keys = heads()
        data = (WORDPRESS / "mu-plugins/hs-manacost-category-archive/data.php").read_text(encoding="utf-8")
        block = data[data.index("const ART_BY_SLUG"):]
        rubrics = set(re.findall(r"=>\s*'([a-z-]+)'", block[:block.index(");")]))
        pages = (WORDPRESS / "mu-plugins/hs-text-pages/pages.php").read_text(encoding="utf-8")
        plain = set(re.findall(r"'art'\s*=>\s*'([a-z-]+)'", pages))
        self.assertGreater(len(rubrics), 20)
        self.assertGreater(len(plain), 10)
        self.assertEqual((rubrics | plain) - keys, set())

    def test_social_cards_state_the_size_of_their_file(self):
        common = (WORDPRESS / "mu-plugins/common-virtual-page/list-seo.php").read_text(encoding="utf-8")
        home = (WORDPRESS / "mu-plugins/hs-new-home/page.php").read_text(encoding="utf-8")
        for source, pattern, picture in (
            (common, r"\$size = array\( (\d+), (\d+) \)", "hs-manacost-category-archive/heads/meta-1680.webp"),
            (home, r"'img/addon\.webp' \),\s*true,\s*array\( (\d+), (\d+) \)", "hs-new-home/img/addon.webp"),
        ):
            stated = re.search(pattern, source)
            self.assertIsNotNone(stated, picture)
            code = "echo implode(' ', array_slice(getimagesize($argv[1]), 0, 2));"
            real = subprocess.run(["php", "-r", code, str(WORDPRESS / "mu-plugins" / picture)], capture_output=True, text=True, timeout=30).stdout
            self.assertEqual(" ".join(stated.groups()), real, picture)

    def test_every_head_has_one_size(self):
        """Heads are drawn by several stylesheets; the owner wants one comfortable height: 224px, 176px on phones."""
        band = re.compile(r"(\.hs-cat-head|\.hs-decks-head__banner|\.hs-exp-band|\.hs-bgg-head|\.hp-banner \.td-container)(:[a-z-]+\(.*\)|--[a-z]+)*$")
        inner = re.compile(r"\.(hs-cat-head|hs-decks-head|hs-exp-band|hs-bgg-head)__in$")
        heights, paddings, patches = {}, {}, []
        for path in sorted(WORDPRESS.glob("mu-plugins/**/*.css")):
            css = re.sub(r"/\*.*?\*/", "", path.read_text(encoding="utf-8"), flags=re.S)
            for selectors, body in re.findall(r"([^{}]+)\{([^{}]*)\}", css):
                for selector in re.split(r",(?![^(]*\))", selectors):
                    if band.search(selector.strip()):
                        heights.setdefault(path.name, []).extend(re.findall(r"min-height:\s*([^;]+?)\s*(?:;|$)", body))
                        if path.name == "patches.css":
                            patches += re.findall(r"padding:\s*([^;]+?)\s*(?:;|$)", body)
                    if inner.search(selector.strip()):
                        paddings.setdefault(path.name, []).extend(re.findall(r"padding-(?:top|bottom|block):\s*([^;]+?)\s*(?:;|$)", body))
        sheets = ["category-archive.css", "expansions.css", "feed-head.css", "games.css"]
        self.assertEqual({name: value for name, value in heights.items() if value}, dict.fromkeys([*sheets, "patches.css"], ["224px", "176px"]))
        self.assertEqual({name: value for name, value in paddings.items() if value}, dict.fromkeys(sheets, ["12px", "20px", "12px"]))
        # The banner of one patch is centred; the list of patches has the padding of the other heads.
        self.assertEqual(patches, ["24px 0", "12px 0 20px", "12px 20px"])

    def test_phones_show_one_link_and_keep_the_face_in_view(self):
        """The whole trail ran over the hero's face; an art flush with the edge of a narrow band put the face under the title."""
        for name, head in (
            ("hs-manacost-category-archive/category-archive.css", ".hs-cat .hs-cat-head"),
            ("hs-manacost-seo-audit/feed-head.css", ".hs-decks-top .hs-decks-head"),
            ("hs-expansions/expansions.css", ".hs-exp-band"),
            ("hs-bg-games/games.css", ".hs-bgg-head"),
        ):
            css = (WORDPRESS / "mu-plugins" / name).read_text(encoding="utf-8")
            rule = re.search(re.escape(head) + r"__crumbs > :not\(a:last-of-type\) \{\s*display: none;", css)
            self.assertIsNotNone(rule, name)
            self.assertIn("(max-width: 767px)", css[:rule.start()].rpartition("@media")[2].partition("{")[0], name)
        css = (WORDPRESS / "mu-plugins/hs-manacost-category-archive/category-archive.css").read_text(encoding="utf-8")
        scenes = re.findall(r"\.hs-cat-head__scene \{([^}]*)\}", css)
        self.assertEqual([re.findall(r"--reach: ([^;]+);", body) for body in scenes], [["100%"], ["146px"], ["110px"]], "wide, tablet, phone")

    def test_heads_are_sharp(self):
        """The owner does not want blur in the heads."""
        css = (WORDPRESS / "mu-plugins/hs-manacost-category-archive/category-archive.css").read_text(encoding="utf-8")
        self.assertNotIn("blur(", css)
        self.assertNotIn("ImageFilter", BUILDER.read_text(encoding="utf-8"))

    def test_remembered_pictures_are_filtered_on_every_page(self):
        loader = (WORDPRESS / "mu-plugins/hs-manacost-category-archive.php").read_text(encoding="utf-8")
        for hook in ("rocket_buffer", "rocket_performance_hints_buffer"):
            self.assertIn(f"add_filter( '{hook}', array( 'HS_Section_Masthead', 'drop_stale_hints' ), 18 );", loader)


if __name__ == "__main__":
    unittest.main()
