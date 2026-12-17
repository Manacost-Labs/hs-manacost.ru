import pathlib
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

    def test_library_css_styles_detail_video_and_section_spacing(self) -> None:
        css = (ROOT / "wordpress/mu-plugins/hs-card-library/library.css").read_text(encoding="utf-8")
        self.assertIn(".hscl-detail__card video", css)
        self.assertIn(".hscl-detail + .hscl-section", css)
