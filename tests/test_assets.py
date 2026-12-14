import hashlib
import subprocess
import unittest
from html.parser import HTMLParser
from pathlib import Path


class Downloads(HTMLParser):
    def __init__(self):
        super().__init__()
        self.links = []

    def handle_starttag(self, tag, attrs):
        attributes = dict(attrs)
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
        self.assertEqual(len(parser.links), 83)
        names = set()
        hashes = set()
        for name, url in parser.links:
            self.assertRegex(name, r"^[a-z0-9-]+\.(png|webp)$")
            self.assertEqual(url, "/wp-content/mu-plugins/hs-assets/images/" + name)
            extension = name.split(".")[-1]
            data = (root / "wordpress/mu-plugins/hs-assets/images" / name).read_bytes()
            if extension == "png":
                self.assertEqual(data[:8], b"\x89PNG\r\n\x1a\n")
            else:
                self.assertEqual(data[:4] + data[8:12], b"RIFFWEBP")
            names.add(name)
            hashes.add(hashlib.sha256(data).digest())
        self.assertEqual(len(names), 83)
        self.assertEqual(len(hashes), 83)
        # Pin the complete set of supplied originals, independent of display order.
        self.assertEqual(
            hashlib.sha256(b"".join(sorted(hashes))).hexdigest(),
            "f8b86924c758eb83dac8b680c2eb9ad880d558e6b2fbb51ab3caff843526bb21",
        )
