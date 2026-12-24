import importlib.util
import runpy
import json
import sys
import tomllib
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory

ROOT = Path(__file__).resolve().parents[1]
AUDITOR_PATH = ROOT / "ops/ai-skills/audit.py"
sys.dont_write_bytecode = True


def load_auditor():
    spec = importlib.util.spec_from_file_location("ai_skills_audit", AUDITOR_PATH)
    if spec is None or spec.loader is None:
        raise RuntimeError(f"Cannot load {AUDITOR_PATH}")
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


class AISkillsQualityTests(unittest.TestCase):
    def test_origin_requires_exact_skill_evidence_without_catalog_access(self) -> None:
        auditor = load_auditor()
        auditor.GLOBAL_SKILL_ROOTS = ()
        collector = runpy.run_path(str(ROOT / "ops/site-audit/collect.py"))
        with TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "config").mkdir()
            (root / "config/ai-skills.json").write_text(json.dumps({
                "project_local": [], "task_routes": {"review": ["agent-review"]},
            }))
            shared = root / "shared"
            (shared / "review").mkdir(parents=True)
            (shared / "review/SKILL.md").touch()
            (shared / "agent-review").mkdir()
            for present in (False, True):
                if present:
                    (shared / "agent-review/SKILL.md").touch()
                evidence = collector["skill_digests"](shared)
                self.assertNotIn("review", json.dumps(evidence))
                result = auditor.AuditResult()
                auditor.audit_registry(root, [], result, evidence)
                self.assertEqual(bool(result.errors), not present)
                self.assertFalse(result.warnings)

    def test_codex_reads_one_copy_and_lists_every_skill(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            for folder in (".agents", ".claude"):
                (root / folder / "skills/example").mkdir(parents=True)
                (root / folder / "skills/example/SKILL.md").write_text("same", encoding="utf-8")
            auditor = load_auditor()
            for duplicate in (False, True):
                if duplicate:
                    (root / ".codex/skills").mkdir(parents=True)
                result = auditor.AuditResult()
                auditor.audit_sync(root, root / ".agents/skills", result)
                self.assertEqual(duplicate, any("twice" in error for error in result.errors), result.errors)
                self.assertEqual(int(duplicate), len(result.errors))
        config = tomllib.loads((ROOT / ".codex/config.toml").read_text(encoding="utf-8"))
        # 135 project and global names need about 2270 tokens in Codex 0.177.
        self.assertGreaterEqual(config["skills"]["max_context_tokens"], 3000)

    def test_descriptions_stay_short_enough_to_be_listed(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            skill = root / ".agents/skills/example/SKILL.md"
            skill.parent.mkdir(parents=True)
            auditor = load_auditor()
            # The whole set at this length still fits the budget in .claude/settings.json.
            self.assertLessEqual(auditor.MAX_DESCRIPTION_CHARS, 240)
            for length, refused in ((auditor.MAX_DESCRIPTION_CHARS, False),
                                    (auditor.MAX_DESCRIPTION_CHARS + 1, True)):
                skill.write_text(f"---\nname: example\ndescription: {'a' * length}\n---\n{'Body. ' * 30}",
                                 encoding="utf-8")
                errors = auditor.audit(root).errors
                self.assertEqual(refused, any("description has" in error for error in errors), errors)

    def test_claude_settings_never_hide_a_skill_the_project_uses(self) -> None:
        cases = (
            ({"ours": "user-invocable-only"}, True),
            ({"routed-global": "off"}, True),
            ({"routed-global": "name-only"}, True),
            ({"unrouted-local": "off"}, True),
            ({"impact-only": "off"}, True),
            ({"guide": "off"}, True),
            ({"ours": "on", "unrelated": "user-invocable-only"}, False),
        )
        with TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "config").mkdir()
            (root / ".claude").mkdir()
            (root / "config/ai-skills.json").write_text(json.dumps({
                "project_local": [{"name": "ours"}, {"name": "unrouted-local"}],
                "task_routes": {"review": ["ours", "routed-global"]},
                "supporting_for_code_changes": ["guide"],
            }), encoding="utf-8")
            (root / "config/change-impact-map.json").write_text(json.dumps({
                "rules": [{"skills": ["impact-only"]}, {"patterns": ["docs/**"]}],
            }), encoding="utf-8")
            auditor = load_auditor()
            settings = root / ".claude/settings.json"

            def errors() -> list[str]:
                result = auditor.AuditResult()
                auditor.audit_registry(root, [], result)
                return [error for error in result.errors if str(settings) in error]

            self.assertEqual([], errors())
            for overrides, refused in cases:
                settings.write_text(json.dumps({"skillOverrides": overrides}), encoding="utf-8")
                self.assertEqual(refused, bool(errors()), overrides)
            for broken in ("{", "[]", '{"skillOverrides": []}'):
                settings.write_text(broken, encoding="utf-8")
                self.assertTrue(errors(), broken)

    def test_routes_must_be_unique_even_when_order_changes(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "config").mkdir()
            (root / "config/ai-skills.json").write_text(json.dumps({
                "project_local": [],
                "task_routes": {"responsive": ["layout", "mobile"], "typography": ["mobile", "layout"]},
            }))
            auditor = load_auditor()
            auditor.GLOBAL_SKILL_ROOTS = ()
            result = auditor.AuditResult()
            auditor.audit_registry(root, [], result)
            self.assertTrue(any("typography duplicates responsive" in error for error in result.errors))

    def test_external_routes_use_exact_names_across_both_catalogs(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            home = root / ".agents/skills"
            shared = root / "shared"
            for skill in (home / "frontend-design", shared / "seo-page", home / "review"):
                skill.mkdir(parents=True)
                (skill / "SKILL.md").write_text("Instructions", encoding="utf-8")
            (root / "config").mkdir()
            registry = root / "config/ai-skills.json"
            manifest = {
                "project_local": [],
                "baseline_for_code_changes": ["frontend-design"],
                "task_routes": {"seo": ["seo-page", "agent-review"]},
            }
            registry.write_text(json.dumps(manifest), encoding="utf-8")

            auditor = load_auditor()
            auditor.GLOBAL_SKILL_ROOTS = (home, shared)
            result = auditor.AuditResult()
            auditor.audit_registry(root, [], result)

            self.assertEqual(
                [f"{registry}: routed global skills are unavailable: agent-review"],
                result.errors,
            )

    def test_shared_catalog_alone_still_checks_missing_skills(self) -> None:
        with TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "config").mkdir()
            (root / "shared").mkdir()
            (root / "config/ai-skills.json").write_text(
                '{"project_local": [], "task_routes": {"seo": ["seo-page"]}}', encoding="utf-8"
            )
            auditor = load_auditor()
            auditor.GLOBAL_SKILL_ROOTS = (root / "missing", root / "shared")
            result = auditor.AuditResult()
            auditor.audit_registry(root, [], result)
            self.assertEqual(1, len(result.errors))
            self.assertIn("seo-page", result.errors[0])

    def test_guides_may_only_name_things_that_exist(self) -> None:
        auditor = load_auditor()
        cases = (
            ("Откройте `wordpress/mu-plugins/hs-real/page.php`.", ""),
            ("Откройте `wordpress/mu-plugins/hs-gone/page.php`.", "missing repository path"),
            ("Файлы `wordpress/mu-plugins/hs-real/{page,data}.php`.", ""),
            ("Файлы `wordpress/mu-plugins/hs-real/{page,gone}.php`.", "missing repository path"),
            ("Новый модуль `wordpress/mu-plugins/hs-<имя>/page.php`.", ""),
            ("В другом репозитории `kolodahearthstone.com/config/gone.json`.", ""),
            ("Данные в `hs-real/data.php`.", ""),
            ("Данные в `hs-real/gone.php`.", "missing module file"),
            ("Вызовите `HS_Real::html()`.", ""),
            ("Вызовите `HS_Real::gone()`.", "unknown member"),
            ("Наследуйте `HS_Gone`.", "unknown class"),
            ("Вызовите `HS_Real::from_trait()`.", ""),
            ("Вызовите `HS_Child::from_trait()`.", ""),
            ("Вызовите `HS_Child::gone()`.", "unknown member"),
            ("Вызовите `HS_Last::gone()`.", "unknown member"),
            ("Флаг `HS_S3_DELETE_LOCAL`.", ""),
            ("Страницы `docs/**.md`.", "missing repository path"),
            ("Модули `wordpress/mu-plugins/hs-**/page.php` и `wordpress/mu-plugins/***`.", ""),
            ("Запустите `make check`.", ""),
            ("Запустите `make web-v2-check`.", ""),
            ("```sh\nmake gone\n```", "unknown make target"),
            ("Возьмите `wordpress-real`.", ""),
            ("Возьмите `wordpress-gone`.", "unknown skill"),
            ("Возьмите `$wordpress-gone`.", "unknown skill"),
            ("Описание хранит AIOSEO.", "production does not run it"),
            ("Плагина AIOSEO на сайте нет.", ""),
        )
        with TemporaryDirectory() as directory:
            root = Path(directory)
            module = root / "wordpress/mu-plugins/hs-real"
            module.mkdir(parents=True)
            (module / "page.php").write_text("<?php\nfinal class HS_Real {\n\tuse HS_Parts;\n public static function html() {}\n}\n")
            (module / "parts.php").write_text("<?php\ntrait HS_Parts {\n public static function from_trait() {}\n}\n")
            (module / "child.php").write_text("<?php\nclass HS_Child extends HS_Real {\n}\nclass HS_Last extends HS_Child {\n}\n")
            (module / "data.php").write_text("<?php\n")
            (root / "config").mkdir()
            (root / "config/wordpress-plugins.json").write_text('{"plugins": [{"slug": "wp-rocket"}]}')
            (root / "Makefile").write_text("check: test\n\t@true\nweb-v2-check:\n\t@true\n")
            facts = auditor.RepositoryFacts.load(root, {"wordpress-real"})
            guide = root / "guide.md"
            for text, problem in cases:
                with self.subTest(text=text):
                    guide.write_text(text, encoding="utf-8")
                    result = auditor.AuditResult()
                    auditor.audit_guide_facts(guide, facts, result)
                    self.assertEqual(int(bool(problem)), len(result.errors), result.errors)
                    self.assertTrue(all(problem in error for error in result.errors), result.errors)

    def test_every_file_of_a_skill_is_reachable_from_its_pages(self) -> None:
        auditor = load_auditor()
        with TemporaryDirectory() as directory:
            skill = Path(directory) / "wordpress-real"
            for folder in ("references", "scripts", "agents"):
                (skill / folder).mkdir(parents=True)
            (skill / "agents/openai.yaml").touch()
            (skill / "SKILL.md").write_text("Читайте [карту](references/map.md), запускайте `run.py`.")
            (skill / "references/map.md").write_text("Карта")
            (skill / "scripts/run.py").write_text("from shared import fetch\n")
            (skill / "scripts/shared.py").write_text("")
            result = auditor.AuditResult()
            auditor.audit_skill_resources(skill, result)
            self.assertEqual([], result.errors)
            (skill / "references/forgotten.md").write_text("TODO")
            auditor.audit_skill_resources(skill, result)
            self.assertEqual(2, len(result.errors), result.errors)
            self.assertTrue(all("forgotten.md" in error for error in result.errors))

    def test_missing_global_catalogs_are_reported_on_standalone_ci(self) -> None:
        auditor = load_auditor()
        auditor.GLOBAL_SKILL_ROOTS = ()
        result = auditor.audit(ROOT)
        self.assertEqual([], result.errors)
        self.assertTrue(any("global" in warning for warning in result.warnings))

    def test_archived_skills_are_gone_and_name_a_live_replacement(self) -> None:
        registry = json.loads((ROOT / "config/ai-skills.json").read_text(encoding="utf-8"))
        archived = registry["archived_skills"]
        live = {entry["name"] for entry in registry["project_local"]}
        self.assertEqual([], sorted(live & {*archived["unused"], *archived["merged_into"]}),
                         "a restored skill leaves archived_skills")
        self.assertLessEqual(set(archived["merged_into"].values()), live)

    def test_every_project_skill_passes_the_complete_audit(self) -> None:
        auditor = load_auditor()
        result = auditor.audit(ROOT)
        expected_skills = sum(
            1
            for path in (ROOT / ".agents/skills").iterdir()
            if path.is_dir() and (path / "SKILL.md").is_file()
        )
        self.assertEqual(expected_skills, result.skills)
        self.assertGreaterEqual(result.scripts, 25)
        self.assertEqual([], result.errors)


if __name__ == "__main__":
    unittest.main()
