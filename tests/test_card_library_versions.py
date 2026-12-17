import pathlib
import subprocess
import unittest


ROOT = pathlib.Path(__file__).resolve().parents[1]


class CardLibraryVersionsTests(unittest.TestCase):
    def test_versions_js_supports_looping_video_and_reduced_motion(self) -> None:
        js = (ROOT / "wordpress/mu-plugins/hs-card-library/versions.js").read_text(encoding="utf-8")
        for token in ("createElement('video')", "autoplay", "loop", "muted", "playsinline", "prefers-reduced-motion: reduce"):
            self.assertIn(token, js)

    def test_versions_js_reads_diamond_and_signature_animation_url(self) -> None:
        js = (ROOT / "wordpress/mu-plugins/hs-card-library/versions.js").read_text(encoding="utf-8")
        self.assertIn("data.animation?.url", js)
        self.assertIn("kind === 'diamond' || kind === 'signature'", js)
        self.assertIn(r"^-[a-f0-9]+\.(webm|mp4)\?v=[a-f0-9]+$", js)

    def test_versions_js_accepts_diamond_animation_and_rejects_invalid_sources(self) -> None:
        script = r"""
import assert from 'node:assert/strict';
import fs from 'node:fs';

const source = fs.readFileSync('./wordpress/mu-plugins/hs-card-library/versions.js', 'utf8');
const match = source.match(/const video = \(kind === 'diamond' \|\| kind === 'signature'\)\s*\?\s*media\(data\.animation\?\.url, kind, (\/[^/]+\/), owner\)\s*:\s*'';/);
assert.ok(match, 'versions.js must extract animation.url only for diamond and signature');
const animRegex = eval(match[1]);
const api = 'https://api.hs-manacost.ru/v1/';
const media = (url, kind, extension, owner = 'TSC_908') => {
  const base = api + 'renders/' + owner + '/';
  if (typeof url !== 'string' || !url.startsWith(base + kind)) return '';
  return extension.test(url.slice(base.length + kind.length)) ? url : '';
};
const resolveAnim = (kind, url, owner = 'TSC_908') =>
  (kind === 'diamond' || kind === 'signature') ? media(url, kind, animRegex, owner) : '';

const diamondUrl = 'https://api.hs-manacost.ru/v1/renders/TSC_908/diamond-b15bc9b8ea2c3c5e.webm?v=7e561a8a0d0a';
assert.equal(resolveAnim('diamond', diamondUrl), diamondUrl);
assert.equal(resolveAnim('normal', 'https://api.hs-manacost.ru/v1/renders/TSC_908/normal-b15bc9b8ea2c3c5e.webm?v=7e561a8a0d0a'), '');
assert.equal(resolveAnim('golden', 'https://api.hs-manacost.ru/v1/renders/TSC_908/golden-b15bc9b8ea2c3c5e.webm?v=7e561a8a0d0a'), '');
assert.equal(resolveAnim('diamond', 'https://evil.example/v1/renders/TSC_908/diamond-b15bc9b8ea2c3c5e.webm?v=7e561a8a0d0a'), '');
assert.equal(resolveAnim('diamond', 'https://api.hs-manacost.ru/v1/renders/OTHER_1/diamond-b15bc9b8ea2c3c5e.webm?v=7e561a8a0d0a'), '');
"""
        result = subprocess.run(
            ["node", "--input-type=module", "-e", script],
            cwd=ROOT,
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertEqual(0, result.returncode, result.stderr)

    def test_library_css_styles_detail_video_and_section_spacing(self) -> None:
        css = (ROOT / "wordpress/mu-plugins/hs-card-library/library.css").read_text(encoding="utf-8")
        self.assertIn(".hscl-detail__card video", css)
        self.assertIn(".hscl-detail + .hscl-section", css)
