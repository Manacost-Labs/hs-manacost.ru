import json
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SKILLS = ROOT / ".agents/skills"


class SpecializedWordPressSkillTests(unittest.TestCase):
    def test_skills_are_registered_and_routed(self) -> None:
        registry = json.loads(
            (ROOT / "config/ai-skills.json").read_text(encoding="utf-8")
        )
        local_skills = {item["name"] for item in registry["project_local"]}
        routes = registry["task_routes"]

        self.assertIn("wordpress-article-editor", local_skills)
        self.assertIn("wordpress-runtime-stack", local_skills)
        self.assertIn("wordpress-article-editor", routes["wordpress_article_editor"])
        self.assertIn("wordpress-runtime-stack", routes["wordpress_runtime_stack"])

    def test_skills_are_synchronized_for_supported_agents(self) -> None:
        for skill_name in ("wordpress-article-editor", "wordpress-runtime-stack"):
            canonical = SKILLS / skill_name
            canonical_files = {
                path.relative_to(canonical): path.read_bytes()
                for path in canonical.rglob("*")
                if path.is_file() and "__pycache__" not in path.parts
            }
            synchronized = ROOT / ".claude/skills" / skill_name
            synchronized_files = {
                path.relative_to(synchronized): path.read_bytes()
                for path in synchronized.rglob("*")
                if path.is_file() and "__pycache__" not in path.parts
            }
            self.assertEqual(canonical_files, synchronized_files)


if __name__ == "__main__":
    unittest.main()
