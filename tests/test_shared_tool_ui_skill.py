import json
import runpy
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SKILL = "wordpress-shared-tool-ui"
CHECK = runpy.run_path(str(ROOT / ".agents/skills" / SKILL / "scripts/reuse_check.py"))
MODULE = "wordpress/mu-plugins/hs-new-page"


def required_skills(path: str) -> list[str]:
    analyzer = ROOT / ".agents/skills/wordpress-change-impact/scripts/analyze_change_impact.py"
    report = subprocess.run([str(analyzer), "--format", "json", "--paths", path],
                            cwd=ROOT, capture_output=True, text=True)
    return json.loads(report.stdout)["skills"]


class SharedToolUISkillTests(unittest.TestCase):
    def test_visible_work_always_starts_from_ready_components(self) -> None:
        routes = json.loads((ROOT / "config/ai-skills.json").read_text(encoding="utf-8"))["task_routes"]
        # Only the first two skills of a route or a rule are required reading.
        for route in ("shared_tool_ui", "responsive_frontend", "frontend_design", "wordpress_redesign",
                      "hearthpulse_page_port"):
            with self.subTest(route=route):
                self.assertIn(SKILL, routes[route][:2])
        for path in ("hs-meta/meta.css", "hs-card-library/library.css", "hs-manacost-nav-menu/nav-menu.css",
                     "hs-manacost-search/search.css", "manacost-partner-placements/partner-placements.css"):
            with self.subTest(path=path):
                self.assertIn(SKILL, required_skills(f"wordpress/mu-plugins/{path}"))
        self.assertNotIn(SKILL, required_skills("wordpress/mu-plugins/hs-roles/admin.css"))

    def test_reuse_check_names_the_ready_component(self) -> None:
        cases = (
            (f"{MODULE}/page.css", ".hs-new-masthead{color:#fff}", "шапка"),
            (f"{MODULE}/page.css", "#hs-new .hs-alg-tile{height:40px}", "плитка карты"),
            (f"{MODULE}/page.css", "a{border-radius:999px}", "таблетка"),
            (f"{MODULE}/page.css", "a{border-radius:4px}", ""),
            (f"{MODULE}/page.css", "a{box-shadow:0 8px 32px #0003}", "крупная тень"),
            (f"{MODULE}/page.css", "a::after{content:'→'}", "стрелка"),
            (f"{MODULE}/page.js", "location.reload()", "перезагрузка"),
            (f"{MODULE}/page.php", "$src = 'https://art.hearthstonejson.com/v1/tiles/' . $id;", "плитка карты"),
            ("wordpress/mu-plugins/hs-card-tile/tile.css", "#hs .hs-alg-tile{height:40px}", ""),
            ("wordpress/mu-plugins/hs-admin-page/page.css", "a{border-radius:999px}", ""),
            ("wordpress/plugins/td-composer/a.css", "a{border-radius:999px}", ""),
        )
        for path, line, expected in cases:
            with self.subTest(path=path, line=line):
                self.assertEqual([expected] if expected else [], [name for name, _ in CHECK["findings"](path, line)])

    def test_reuse_check_reads_only_added_lines(self) -> None:
        diff = (f"--- a/{MODULE}/a.css\n+++ b/{MODULE}/a.css\n@@ -3,1 +3,2 @@\n-old\n+first\n+second\n"
                f"--- a/{MODULE}/gone.css\n+++ /dev/null\n@@ -1 +0,0 @@\n-old\n")
        self.assertEqual([(f"{MODULE}/a.css", 3, "first"), (f"{MODULE}/a.css", 4, "second")],
                         list(CHECK["added_lines"](diff)))


if __name__ == "__main__":
    unittest.main()
