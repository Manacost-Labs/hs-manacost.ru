import json
import subprocess
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SKILLS = ROOT / ".agents/skills"


class OperationalAISkillTests(unittest.TestCase):
    SKILL_NAMES = (
        "wordpress-media-integrity",
        "wordpress-database-migrations",
        "wordpress-release-manager",
        "wordpress-site-health",
        "wordpress-publication-check",
    )

    def test_media_status_script_is_read_only_and_reports_the_pipeline(self) -> None:
        status_script = SKILLS / "wordpress-media-integrity/scripts/media-pipeline-status.sh"
        self.assertTrue(status_script.stat().st_mode & 0o111)
        result = subprocess.run(
            [str(status_script)],
            cwd=ROOT,
            check=True,
            capture_output=True,
            text=True,
        )
        self.assertIn("hs-local-image-optimizer", result.stdout)
        self.assertIn("hs-manacost-s3-offload.timer", result.stdout)
        self.assertNotIn("password", result.stdout.lower())

    def test_observability_snapshot_is_read_only_and_domain_aware(self) -> None:
        health_script = SKILLS / "wordpress-site-health/scripts/read-only-health.sh"
        self.assertTrue(health_script.stat().st_mode & 0o111)
        result = subprocess.run(
            [str(health_script)],
            cwd=ROOT,
            check=True,
            capture_output=True,
            text=True,
        )
        for marker in (
            "hs-manacost.ru (primary)",
            "hs-manacost.com (mirror)",
            "ru-moscow",
            "ru-novosibirsk",
            "London",
        ):
            self.assertIn(marker, result.stdout)

    def test_merged_guides_keep_the_production_limits(self) -> None:
        limits = {
            "wordpress-site-health/SKILL.md": (
                "Нужно отдельное поручение: любой откат",
                "перезапуск служб и сервера, DNS, nginx",
                "Просмотры, платные ссылки и формы как пробный запрос не повторяйте",
                "Чужую выкладку останавливает владелец или её автор",
            ),
            "wordpress-runtime-stack/SKILL.md": ("## Нужно отдельное поручение владельца", "`wrangler deploy`"),
            "wordpress-article-editor/references/links-and-anchors.md": (
                "На живом сайте тест не создаёт просмотров, платных кликов и событий аналитики",
                "у рекламной и партнёрской сверьте только адрес",
                "нажаты в предпросмотре или на стенде",
                "остальные ссылки сверены без нажатия",
                "Правка ссылок не разрешает публикацию",
            ),
            "wordpress-site-ui/SKILL.md": (
                "нет строки в реестре или такого вида на сайте ещё нет",
                "варианты показываются до кода",
            ),
            "wordpress-site-ui/references/new-look.md": ("строка есть, а такого вида на сайте ещё нет",),
            "hearthstone-deck-article/references/site-adapters.md": (
                "всегда передавать `status=draft`",
                "Когда запись на сайт прямо поручена",
                "сам доступ записи не разрешает",
            ),
        }
        for page, sentences in limits.items():
            text = (SKILLS / page).read_text(encoding="utf-8")
            for sentence in sentences:
                self.assertIn(sentence, text, page)

    def test_skills_are_registered_routed_and_synchronized(self) -> None:
        registry = json.loads(
            (ROOT / "config/ai-skills.json").read_text(encoding="utf-8")
        )
        registered = {item["name"] for item in registry["project_local"]}
        for name in self.SKILL_NAMES:
            self.assertIn(name, registered)

        routes = registry["task_routes"]
        self.assertIn("wordpress-site-health", routes["incident"])
        self.assertIn("wordpress-media-integrity", routes["media_integrity"])
        self.assertIn("wordpress-database-migrations", routes["database_migration"])
        self.assertIn("wordpress-release-manager", routes["release"])
        self.assertIn("wordpress-site-health", routes["observability"])
        self.assertIn("wordpress-publication-check", routes["publication_check"])

        for name in self.SKILL_NAMES:
            canonical = {
                path.relative_to(SKILLS / name): path.read_bytes()
                for path in (SKILLS / name).rglob("*")
                if path.is_file() and "__pycache__" not in path.parts
            }
            synchronized = ROOT / ".claude/skills" / name
            copy = {
                path.relative_to(synchronized): path.read_bytes()
                for path in synchronized.rglob("*")
                if path.is_file() and "__pycache__" not in path.parts
            }
            self.assertEqual(canonical, copy)


if __name__ == "__main__":
    unittest.main()
