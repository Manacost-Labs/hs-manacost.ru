"""First-party stylesheets with non-ASCII text must declare UTF-8 themselves.

The server sends CSS as plain `text/css` without a charset. Without a BOM or a
leading `@charset`, a browser may fall back to windows-1252 and show strings
such as the library mode captions (`--mode-title`, `content: "✓"`) as mojibake.
Comments do not matter; only text inside rules is checked.
"""
import re
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
THIRD_PARTY = (
    "/Newspaper", "/td-composer/", "/td-standard-pack/", "/wp-rocket/", "/vendor/",
    "/all-in-one-seo-pack/", "/wordfence/", "/node_modules/",
)


def stylesheets():
    listed = subprocess.run(
        ["git", "ls-files", "wordpress/*.css"], cwd=ROOT, capture_output=True, text=True, check=True
    ).stdout.split()
    for name in listed:
        if name.endswith(".min.css") or any(part in "/" + name for part in THIRD_PARTY):
            continue
        yield name


class CssCharsetTest(unittest.TestCase):
    def test_non_ascii_rules_declare_utf8_first(self):
        missing = []
        for name in stylesheets():
            raw = (ROOT / name).read_bytes()
            rules = re.sub(rb"/\*.*?\*/", b"", raw, flags=re.S)
            if re.search(rb"[^\x00-\x7f]", rules) and not raw.startswith(b'@charset "UTF-8";'):
                missing.append(name)
        self.assertEqual(missing, [], "add '@charset \"UTF-8\";' as the very first bytes")

    def test_library_mode_captions_are_utf8(self):
        css = (ROOT / "wordpress/mu-plugins/hs-card-library/library.css").read_text(encoding="utf-8")
        self.assertTrue(css.startswith('@charset "UTF-8";\n'))
        self.assertIn('--mode-title: "Карты текущей ротации"', css)


if __name__ == "__main__":
    unittest.main()
