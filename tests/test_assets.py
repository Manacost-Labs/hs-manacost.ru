import hashlib
import subprocess
import unittest
from html.parser import HTMLParser
from pathlib import Path


class Downloads(HTMLParser):
    def __init__(self):
        super().__init__()
        self.links = []
        self.previews = []

    def handle_starttag(self, tag, attrs):
        attributes = dict(attrs)
        if tag == "img":
            self.previews.append(attributes["src"])
        if tag == "a" and "download" in attributes:
            self.links.append((attributes["download"], attributes["href"]))


class AssetCatalogTest(unittest.TestCase):
    def render(self, query=""):
        return subprocess.check_output(
            ["php", "tests/fixtures/assets.php", query], cwd=Path(__file__).resolve().parents[1], text=True
        )

    def test_pagination_and_search(self):
        first = self.render()
        self.assertIn("Для обложек", first)
        self.assertEqual(first.count("<h1>"), 1)
        self.assertIn("asset_page=2", first)
        self.assertEqual(first.count("<img "), 36)
        self.assertEqual(self.render("asset_page=16").count("<img "), 1)
        self.assertEqual(self.render("asset_page=999"), self.render("asset_page=16"))
        self.assertIn("Алмаз 5", self.render("asset_search=алМаз+5"))
        self.assertIn("Ничего не найдено", self.render("asset_search=xyz000"))
        self.assertEqual(self.render("asset_group=types").count("<img "), 12)
        self.assertEqual(self.render("asset_group=vintage&asset_page=2").count("<img "), 15)
        self.assertEqual(self.render("asset_search[]=bad&asset_group[]=bad&asset_page[]=bad"), first)

    def test_unique_originals(self):
        parser = Downloads()
        root = Path(__file__).resolve().parents[1]
        html = "".join(self.render(f"asset_page={n}") for n in range(1, 17))
        self.assertIn("<header>", html)
        self.assertIn("<footer>", html)
        parser.feed(html)
        self.assertEqual(len(parser.links), 541)
        names = set()
        hashes = set()
        self.assertEqual(len(parser.previews), 541)
        additions = set()
        originals = set()
        preview_hashes = []
        for (name, url), preview in zip(parser.links, parser.previews, strict=True):
            self.assertRegex(name, r"^[a-z0-9-]+\.(png|webp)$")
            self.assertEqual(url, "/wp-content/mu-plugins/hs-assets/images/" + name)
            extension = name.split(".")[-1]
            data = (root / "wordpress/mu-plugins/hs-assets/images" / name).read_bytes()
            if not name.startswith("cover-"):
                source = root / "wordpress/mu-plugins/hs-assets/images" / name.removeprefix("clear-")
                originals.add(hashlib.sha256(source.read_bytes()).digest())
            if extension == "png":
                self.assertEqual(data[25], 6, name)
                self.assertEqual(data[:8], b"\x89PNG\r\n\x1a\n")
            else:
                self.assertEqual(data[:4] + data[8:12], b"RIFFWEBP")
            if preview != url:
                expected = "/wp-content/mu-plugins/hs-assets/previews/" + name.removesuffix(".png") + ".webp"
                self.assertEqual(preview, expected)
                thumb = (root / "wordpress/mu-plugins/hs-assets/previews" / Path(preview).name).read_bytes()
                self.assertEqual(thumb[:4] + thumb[8:12], b"RIFFWEBP")
                self.assertLess(len(thumb), 100_000)
                if not name.startswith("cover-"):
                    additions.add(hashlib.sha256(source.read_bytes()).digest())
            preview_hashes.append(hashlib.sha256(thumb if preview != url else data).digest())
            names.add(name)
            hashes.add(hashlib.sha256(data).digest())
        self.assertEqual(len(names), 541)
        self.assertEqual(len(hashes), 541)
        # Pin the complete alpha-checked set of downloads and previews.
        self.assertEqual(
            hashlib.sha256(b"".join(sorted([*hashes, *preview_hashes]))).hexdigest(),
            "3a4262cddf9da1928c526a2d50ada76c8ce9ba3f975426aff4e58ed31e1de4d8",
        )
        self.assertEqual(len(additions), 422)
        self.assertEqual(
            hashlib.sha256(b"".join(sorted(additions))).hexdigest(),
            "a3a30a871c121a023e76ce2286f29e306685d791ff93e91e49c47561876f7d13",
        )
        # Pin the complete set of supplied originals, independent of display order.
        self.assertEqual(
            hashlib.sha256(b"".join(sorted(originals - additions))).hexdigest(),
            "f8b86924c758eb83dac8b680c2eb9ad880d558e6b2fbb51ab3caff843526bb21",
        )
