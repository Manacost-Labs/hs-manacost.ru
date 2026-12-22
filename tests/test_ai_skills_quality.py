import importlib.util
import runpy
import json
import sys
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

    def test_missing_global_catalogs_are_reported_on_standalone_ci(self) -> None:
        auditor = load_auditor()
        auditor.GLOBAL_SKILL_ROOTS = ()
        result = auditor.audit(ROOT)
        self.assertEqual([], result.errors)
        self.assertTrue(any("global" in warning for warning in result.warnings))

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
