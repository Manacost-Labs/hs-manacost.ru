import json
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SKILL = ROOT / ".agents/skills/hs-manacost-project"


class HSManacostProjectSkillTests(unittest.TestCase):
    def test_project_skill_has_complete_progressive_context(self) -> None:
        required = (
            "SKILL.md",
            "agents/openai.yaml",
            "scripts/context-snapshot.sh",
            "references/architecture.md",
            "references/task-routing.md",
            "references/data-and-migrations.md",
            "references/delivery-and-incidents.md",
            "references/verification.md",
        )
        for relative_path in required:
            content = (SKILL / relative_path).read_text(encoding="utf-8")
            self.assertTrue(content.strip(), relative_path)
            self.assertNotIn("TODO", content, relative_path)

        skill_text = (SKILL / "SKILL.md").read_text(encoding="utf-8").lower()
        for requirement in (
            "source repository",
            "runtime",
            "staging",
            "production",
            "rollback",
            "database",
            "s3",
            "proxy",
            "wordpress-article-editor",
            "wordpress-runtime-stack",
        ):
            self.assertIn(requirement, skill_text)

    def test_project_skill_is_mandatory_and_routed(self) -> None:
        registry = json.loads(
            (ROOT / "config/ai-skills.json").read_text(encoding="utf-8")
        )
        local_skills = {item["name"] for item in registry["project_local"]}
        self.assertIn("hs-manacost-project", local_skills)
        self.assertIn(
            "hs-manacost-project", registry["baseline_for_project_tasks"]
        )
        self.assertIn("hs-manacost-project", registry["task_routes"]["wordpress"])

    def test_context_snapshot_is_read_only_and_useful(self) -> None:
        script = SKILL / "scripts/context-snapshot.sh"
        self.assertTrue(script.stat().st_mode & 0o111)
        result = subprocess.run(
            [str(script)],
            cwd=ROOT,
            check=True,
            capture_output=True,
            text=True,
        )
        for marker in (
            "hs-manacost.ru",
            "hs-manacost.com",
            "test.hs-manacost.ru",
            "WordPress",
            "Newspaper_new",
            "Active plugins",
            "Required project skills",
        ):
            self.assertIn(marker, result.stdout)
        self.assertNotIn('"ipv4"', result.stdout)

    def test_agent_entrypoints_point_to_canonical_rules(self) -> None:
        for relative_path in ("CLAUDE.md", ".github/copilot-instructions.md"):
            content = (ROOT / relative_path).read_text(encoding="utf-8")
            self.assertIn("AGENTS.md", content)
            self.assertIn("config/ai-skills.json", content)
            self.assertIn("hs-manacost-project", content)

    def skill_plan(self, *args: str) -> tuple[list[str], list[str]]:
        script = SKILL / "scripts/context-snapshot.sh"
        output = subprocess.check_output([str(script), *args], cwd=ROOT, text=True)
        required, _, supporting = output.split("Required project skills\n", 1)[1].partition("\nSupporting skills")
        return tuple([line[2:] for line in part.splitlines() if line.startswith("- ")]
                     for part in (required, supporting))

    def selected_skills(self, *args: str) -> list[str]:
        required, supporting = self.skill_plan(*args)
        return required + supporting

    def test_only_the_first_two_skills_of_a_route_are_required(self) -> None:
        registry = json.loads((ROOT / "config/ai-skills.json").read_text(encoding="utf-8"))
        baseline = registry["baseline_for_project_tasks"] + registry["baseline_for_code_changes"]
        for route, members in registry["task_routes"].items():
            with self.subTest(route=route):
                required, supporting = self.skill_plan("--code", route)
                self.assertEqual(list(dict.fromkeys(baseline + members[:2])), required)
                self.assertTrue(set(required).isdisjoint(supporting))
                self.assertEqual({*baseline, *members, *registry["supporting_for_code_changes"]},
                                 {*required, *supporting})
        # A skill required by one route stays required when another route only supports it.
        required, supporting = self.skill_plan("responsive_frontend", "accessibility")
        self.assertIn("playwright", required)
        self.assertNotIn("playwright", supporting)
        self.assertEqual((["hs-manacost-project", "wordpress-release-manager"], []), self.skill_plan("release"))
        output = subprocess.check_output([str(SKILL / "scripts/context-snapshot.sh"), "release"], cwd=ROOT, text=True)
        self.assertNotIn("Supporting skills", output)

    def test_snapshot_selects_only_relevant_release_skills(self) -> None:
        self.assertEqual(
            ["hs-manacost-project", "wordpress-release-manager"],
            self.selected_skills("release"),
        )
        skills = self.selected_skills("--code", "release", "release_handoff", "infrastructure")
        self.assertEqual(len(skills), len(set(skills)))
        self.assertEqual("hs-manacost-project", skills[0])
        self.assertIn("wordpress-change-impact", skills)
        self.assertIn("agent-security-and-hardening", skills)
        self.assertIn("wordpress-audit-handoff", skills)
        self.assertIn("agent-ci-cd-and-automation", skills)
        self.assertNotIn("cloudflare", skills)

    def test_snapshot_limits_specialists_to_the_requested_surface(self) -> None:
        skills = self.selected_skills("wordpress", "seo", "seo_schema")
        self.assertIn("wordpress-seo-editorial", skills)
        self.assertIn("seo-schema", skills)
        self.assertNotIn("seo-images", skills)
        self.assertNotIn("seo-sitemap", skills)
        self.assertNotIn("newspaper-tagdiv", self.selected_skills("wordpress_article_editor"))
        self.assertIn("newspaper-tagdiv", self.selected_skills("wordpress_article_editor", "newspaper_tagdiv"))
        self.assertNotIn("wrangler", self.selected_skills("cloudflare"))
        self.assertIn("wrangler", self.selected_skills("cloudflare_worker"))

    def test_workflows_select_only_the_affected_specialist(self) -> None:
        baseline = self.selected_skills("wordpress", "newspaper_tagdiv")
        routes = {
            "newspaper_cloud": ("newspaper-cloud-templates", "newspaper-tagdiv"),
            "newspaper_loop": ("newspaper-query-loop", "newspaper-tagdiv"),
            "shortcode_roundtrip": ("wordpress-shortcode-roundtrip", "wordpress-article-editor"),
            "shared_tool_ui": ("wordpress-shared-tool-ui", "wordpress-responsive-experience"),
        }
        specialists = {skill for skill, _ in routes.values()}
        self.assertTrue(specialists.isdisjoint(baseline))
        for route, (skill, prerequisite) in routes.items():
            with self.subTest(route=route):
                plan = self.selected_skills("wordpress", route)
                self.assertEqual({skill}, specialists.intersection(plan))
                self.assertLess(plan.index(prerequisite), plan.index(skill))
                self.assertNotIn("wordpress-release-manager", plan)

    def test_snapshot_rejects_unknown_route_without_partial_plan(self) -> None:
        result = subprocess.run(
            [str(SKILL / "scripts/context-snapshot.sh"), "release", "unknown-route"],
            cwd=ROOT, capture_output=True, text=True,
        )
        self.assertNotEqual(0, result.returncode)
        self.assertIn("unknown-route", result.stderr)
        self.assertNotIn("wordpress-release-manager", result.stdout)

    def test_project_skill_is_synchronized(self) -> None:
        canonical = {
            path.relative_to(SKILL): path.read_bytes()
            for path in SKILL.rglob("*")
            if path.is_file() and "__pycache__" not in path.parts
        }
        for agent_directory in (".codex", ".claude"):
            synchronized = ROOT / agent_directory / "skills/hs-manacost-project"
            synchronized_files = {
                path.relative_to(synchronized): path.read_bytes()
                for path in synchronized.rglob("*")
                if path.is_file() and "__pycache__" not in path.parts
            }
            self.assertEqual(canonical, synchronized_files)


if __name__ == "__main__":
    unittest.main()
