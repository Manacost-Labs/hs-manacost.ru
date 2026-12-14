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
    def test_unique_originals(self):
        parser = Downloads()
        root = Path(__file__).resolve().parents[1]
        html = subprocess.check_output(["php", "tests/fixtures/assets.php"], cwd=root, text=True)
        self.assertIn("<header>", html)
        self.assertIn("<footer>", html)
        parser.feed(html)
        self.assertEqual(len(parser.links), 505)
        names = set()
        hashes = set()
        self.assertEqual(len(parser.previews), 505)
        additions = set()
        for (name, url), preview in zip(parser.links, parser.previews, strict=True):
            self.assertRegex(name, r"^[a-z0-9-]+\.(png|webp)$")
            self.assertEqual(url, "/wp-content/mu-plugins/hs-assets/images/" + name)
            extension = name.split(".")[-1]
            data = (root / "wordpress/mu-plugins/hs-assets/images" / name).read_bytes()
            if extension == "png":
                self.assertEqual(data[:8], b"\x89PNG\r\n\x1a\n")
            else:
                self.assertEqual(data[:4] + data[8:12], b"RIFFWEBP")
            if preview != url:
                expected = "/wp-content/mu-plugins/hs-assets/previews/" + name.removesuffix(".png") + ".webp"
                self.assertEqual(preview, expected)
                thumb = (root / "wordpress/mu-plugins/hs-assets/previews" / Path(preview).name).read_bytes()
                self.assertEqual(thumb[:4] + thumb[8:12], b"RIFFWEBP")
                self.assertLess(len(thumb), 100_000)
                additions.add(hashlib.sha256(data).digest())
            names.add(name)
            hashes.add(hashlib.sha256(data).digest())
        self.assertEqual(len(names), 505)
        self.assertEqual(len(hashes), 505)
        self.assertEqual(len(additions), 422)
        self.assertEqual(
            hashlib.sha256(b"".join(sorted(additions))).hexdigest(),
            "a3a30a871c121a023e76ce2286f29e306685d791ff93e91e49c47561876f7d13",
        )
        # Pin the complete set of supplied originals, independent of display order.
        self.assertEqual(
            hashlib.sha256(b"".join(sorted(hashes - additions))).hexdigest(),
            "f8b86924c758eb83dac8b680c2eb9ad880d558e6b2fbb51ab3caff843526bb21",
        )
