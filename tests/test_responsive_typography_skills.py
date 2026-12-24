import importlib.util
import json
import sys
import unittest
from pathlib import Path
from typing import Protocol, cast

ROOT = Path(__file__).resolve().parents[1]
SKILLS = ROOT / ".agents/skills"
SITE_UI = SKILLS / "wordpress-site-ui"
sys.dont_write_bytecode = True


class ValidatorModule(Protocol):
    def validate(self, contract: object) -> list[str]: ...


def load_script(name: str, path: Path) -> ValidatorModule:
    spec = importlib.util.spec_from_file_location(name, path)
    if spec is None or spec.loader is None:
        raise RuntimeError(f"Cannot load {path}")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return cast(ValidatorModule, cast(object, module))


class ResponsiveTypographySkillTests(unittest.TestCase):
    def test_responsive_contract_accepts_project_baseline(self) -> None:
        validator = load_script(
            "validate_responsive_contract",
            SITE_UI / "scripts/validate_responsive_contract.py",
        )
        contract = cast(
            dict[str, object],
            json.loads(
                (ROOT / "config/responsive-experience-contract.json").read_text(
                    encoding="utf-8"
                )
            ),
        )
        self.assertEqual([], validator.validate(contract))

    def test_responsive_contract_rejects_hidden_features_and_unsafe_zoom(self) -> None:
        validator = load_script(
            "validate_responsive_contract_unsafe",
            SITE_UI / "scripts/validate_responsive_contract.py",
        )
        contract = cast(
            dict[str, object],
            json.loads(
                (ROOT / "config/responsive-experience-contract.json").read_text(
                    encoding="utf-8"
                )
            ),
        )
        cast(dict[str, object], contract["parity"])["allow_content_removal"] = True
        cast(dict[str, object], contract["responsive"])["zoom_percent"] = 100
        cast(dict[str, object], contract["implementation"])["ownership_layers"] = [
            "parent-theme"
        ]
        errors = validator.validate(contract)
        self.assertTrue(any("allow_content_removal" in error for error in errors))
        self.assertTrue(any("zoom_percent" in error for error in errors))
        self.assertTrue(any("unsupported layer" in error for error in errors))

    def test_visual_system_accepts_baseline_and_rejects_design_drift(self) -> None:
        validator = load_script(
            "validate_visual_system",
            SITE_UI / "scripts/validate_visual_system.py",
        )
        contract = cast(
            dict[str, object],
            json.loads(
                (ROOT / "config/typography-layout-contract.json").read_text(
                    encoding="utf-8"
                )
            ),
        )
        self.assertEqual([], validator.validate(contract))

        cast(dict[str, object], contract["typography"])["cyrillic_required"] = False
        cast(dict[str, object], contract["spacing"])["scale"] = [4, 8, 13, 19]
        cast(dict[str, object], contract["runtime"])["manacost_font_trim_reviewed"] = (
            False
        )
        cast(dict[str, object], contract["implementation"])["ownership_layers"] = [
            "generated-css"
        ]
        errors = validator.validate(contract)
        self.assertTrue(any("cyrillic_required" in error for error in errors))
        self.assertTrue(any("spacing.scale" in error for error in errors))
        self.assertTrue(any("manacost_font_trim_reviewed" in error for error in errors))
        self.assertTrue(any("unsupported layer" in error for error in errors))

    def test_contract_validators_report_malformed_input_without_crashing(self) -> None:
        validators = (
            load_script(
                "validate_responsive_contract_malformed",
                SITE_UI / "scripts/validate_responsive_contract.py",
            ),
            load_script(
                "validate_visual_system_malformed",
                SITE_UI / "scripts/validate_visual_system.py",
            ),
        )
        for validator in validators:
            self.assertGreater(len(validator.validate([])), 0)
            self.assertGreater(len(validator.validate({"schema_version": 1})), 0)

    def test_visual_suite_covers_every_supported_width(self) -> None:
        visual_spec = (ROOT / "tests/visual/wordpress.spec.ts").read_text(
            encoding="utf-8"
        )
        self.assertIn("RESPONSIVE_WIDTHS", visual_spec)
        for width in (320, 390, 768, 1024, 1440):
            self.assertIn(str(width), visual_spec)
        self.assertIn("responsive overflow sweep", visual_spec)


if __name__ == "__main__":
    _ = unittest.main()
