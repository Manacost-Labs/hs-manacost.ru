import json
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SKILL = ROOT / ".agents/skills/wordpress-admin-ui"


class WordPressAdminUISkillTests(unittest.TestCase):
    def test_skill_is_registered_and_routed(self) -> None:
        registry = json.loads(
            (ROOT / "config/ai-skills.json").read_text(encoding="utf-8")
        )
        local_skills = {item["name"]: item for item in registry["project_local"]}
        self.assertIn("wordpress-admin-ui", local_skills)
        self.assertIn(
            "wordpress-admin-ui", registry["task_routes"]["wordpress_admin_ui"]
        )

    def test_skill_is_synchronized_for_supported_agents(self) -> None:
        canonical = (SKILL / "SKILL.md").read_text(encoding="utf-8")
        synchronized = (
            ROOT / ".claude/skills/wordpress-admin-ui/SKILL.md"
        ).read_text(encoding="utf-8")
        self.assertEqual(canonical, synchronized)


if __name__ == "__main__":
    unittest.main()
