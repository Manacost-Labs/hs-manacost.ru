"""Soft navigation helper (hs-soft-nav): PHP fixture, the client contract and the pages that use it."""
import re
import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MU = ROOT / "wordpress/mu-plugins"
JS = (MU / "hs-soft-nav/soft-nav.js").read_text(encoding="utf-8")
# Page key => (plugin folder, page script, render file with the switcher).
PAGES = {
    "arena-card-tiers": ("hs-arena-card-tiers", "card-tiers.js", "render.php"),
    "bg-heroes": ("hs-bg-heroes", "heroes.js", "render.php"),
    "bg-timewarp": ("hs-bg-timewarp", "timewarp.js", "render.php"),
}


class SoftNavTest(unittest.TestCase):
    def test_fixture(self):
        result = subprocess.run(["php", "tests/fixtures/soft-nav.php"], cwd=ROOT, capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stdout.strip(), "PASS")

    @unittest.skipUnless(shutil.which("node"), "node is not installed")
    def test_scripts_parse(self):
        scripts = [MU / "hs-soft-nav/soft-nav.js"] + [MU / folder / script for folder, script, _ in PAGES.values()]
        for script in scripts:
            result = subprocess.run(["node", "--check", str(script)], capture_output=True, text=True, timeout=15)
            self.assertEqual(result.returncode, 0, f"{script}: {result.stderr}")

    def test_client_contract(self):
        # History with the real address, Back/Forward, title, cancelled requests, memory, fetch-ahead, no layout shift,
        # reduced motion and the plain page load as the way out.
        for needle in (
            "remember('pushState'",
            "history[method](state, '', href)",
            "addEventListener('popstate'",
            "document.title =",
            "AbortController",
            "pending?.abort()",
            "const cache = new Map()",
            "addEventListener('pointerover'",
            "addEventListener('focusin'",
            "style.minHeight",
            "prefers-reduced-motion: reduce",
            "location.assign(",
            "aria-busy",
            "new CustomEvent('hs:swap'",
            "saveData",
        ):
            self.assertIn(needle, JS)
        self.assertNotRegex(JS, r"https?://", "The helper calls no other host")
        # Only the marked part is parsed, by DOMParser (scripts stay inert), and adopted; no innerHTML anywhere.
        self.assertIn("html.slice(start, end)", JS)
        self.assertIn("new DOMParser().parseFromString(part.html", JS)
        self.assertIn("document.adoptNode(", JS)
        self.assertNotIn("innerHTML", JS)
        # Scroll position travels with the entries; the browser's own restoration stays on.
        self.assertIn("hsScroll: window.scrollY", JS)
        self.assertNotIn("scrollRestoration", JS)
        # Every change is read out, and the kept height is released once the new content fills it.
        self.assertIn("aria-live", JS)
        # Each swap marks its span, so the browser suites can hold its frames to the budget.
        self.assertIn("performance.mark('hs-soft-nav:start'", JS)
        self.assertIn("performance.mark('hs-soft-nav:end'", JS)
        self.assertRegex(JS, r"estimated \|\| !last \|\| last\.getBoundingClientRect\(\)\.bottom - element\.getBoundingClientRect\(\)\.top >= parseFloat\(held\) - 1")
        self.assertNotIn("eval(", JS)
        # A part put in place is finished while it is in the page, even when a newer click overtakes it; stay() puts
        # the address back on the shown page; rows shed by a waiting part go back before its height is released.
        self.assertIn("if (!element.isConnected) {", JS)
        # Deep in a long table (or Back/Forward to such a scroll): no shedding, the rows of the view arrive with the part.
        # Old part: keeps only the rows in view, measured right before the trim after a painted frame (a part still
        # taking its rows is frozen first, so it is measured as it stands); new part: the rows of the target view
        # between spacers, a batch parsed per frame; Back/Forward scrolls to the stored scroll first.
        self.assertRegex(JS, r"await next\(\);\s*if \(!aborted\(\)\) \{\s*(//[^\n]*\s*)*geo = measure\(old\);\s*view = scrolled \? options\.scroll : window\.scrollY;\s*await trim\(geo, aborted\);")
        self.assertRegex(JS, r"const estimated = unfinished === old;\s*if \(estimated\) \{\s*frozen = old;")
        self.assertIn("while (frozen === element) {", JS)
        self.assertIn("rest = await prepare(element, part, geo, view, aborted);", JS)
        # Rows put in above the view: the view follows their real height after the frame's layout, before its paint
        # (no forced layout), with the browser's own anchoring off the part meanwhile.
        self.assertIn("afterLayout(element, () => {", JS)
        self.assertIn("element.style.overflowAnchor = 'none';", JS)
        self.assertIn("now.push(...adopt(batches[batch]));\n\t\t\t\t\tawait next();", JS)
        self.assertIn("location.pathname + location.search !== shown", JS)
        self.assertRegex(JS, r"unshed\(\);\s*if \(frozen === old\) \{\s*frozen = null;\s*\}\s*if \(unfinished !== old\) \{\s*old\.style\.minHeight = '';")
        # One small piece of work per frame: a few rows a batch, the answer cut and the head read in separate tasks.
        self.assertRegex(JS, r"const FIRST_ROWS = (\d+);")
        self.assertLessEqual(int(re.search(r"const FIRST_ROWS = (\d+);", JS).group(1)), 10)
        self.assertLessEqual(int(re.search(r"const ROWS_PER_FRAME = (\d+);", JS).group(1)), 15)
        for seconds in re.findall(r"transition:[^;']*?([\d.]+)s", JS):
            self.assertLessEqual(float(seconds), 0.2)

    def test_pages_use_the_helper(self):
        for key, (folder, script, render) in PAGES.items():
            page = (MU / folder / "page.php").read_text(encoding="utf-8")
            self.assertIn(f"HS_Soft_Nav::region( '{key}', $body )", page, key)
            self.assertIn("HS_Soft_Nav::dependency()", page, key)
            self.assertIn('data-hs-swap-nav="', (MU / folder / render).read_text(encoding="utf-8"), key)
            client = (MU / folder / script).read_text(encoding="utf-8")
            self.assertIn("'hs:swap'", client, key)
            self.assertIn(f"event.detail.key === '{key}'", client, key)

    def test_card_tiers_drop_old_document_listeners(self):
        client = (MU / "hs-arena-card-tiers/card-tiers.js").read_text(encoding="utf-8")
        for match in re.finditer(r"(document|window)\.addEventListener\('(?!hs:swap)[^']+'", client):
            tail = client[match.end():match.end() + 900]
            self.assertRegex(tail.split("addEventListener", 1)[0], r"\bsignal\b", f"Listener without the session signal: {match.group(0)}")

    def test_port_rules_and_classification(self):
        rules = (ROOT / ".agents/skills/hearthpulse-page-port/references/clean-port-rules.md").read_text(encoding="utf-8")
        self.assertIn("hs-soft-nav", rules)
        self.assertIn("не перезагружают всю страницу", rules)
        impact = (ROOT / "config/change-impact-map.json").read_text(encoding="utf-8")
        self.assertIn("wordpress/mu-plugins/hs-soft-nav/**", impact)


if __name__ == "__main__":
    unittest.main()
