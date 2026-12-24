import importlib.util
import json
import sys
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SKILL = ROOT / ".agents/skills/wordpress-site-ui"
sys.dont_write_bytecode = True


def load_validator():
    path = SKILL / "scripts/validate_redesign_contract.py"
    spec = importlib.util.spec_from_file_location("validate_redesign_contract", path)
    if spec is None or spec.loader is None:
        raise RuntimeError(f"Cannot load {path}")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def valid_contract() -> dict:
    return {
        "project": "hs-manacost editorial redesign",
        "audience": "Russian-speaking Hearthstone readers and editors",
        "goals": ["make news and guides easier to scan"],
        "user_journeys": [
            {"name": "read guide", "entry": "homepage", "success": "article read"}
        ],
        "pages": [
            {"template": "homepage", "job": "prioritize current editorial material"}
        ],
        "direction": {
            "name": "Tavern desk",
            "thesis": "Editorial clarity shaped by Hearthstone play surfaces",
            "signature": "A restrained live-meta rail",
            "rationale": "Supports daily scanning without hiding articles",
            "avoid": ["generic card grid", "purple gradient"],
        },
        "tokens": {
            "colors": {
                "surface": "#071923",
                "text": "#F7F4E8",
                "accent": "#E8A735",
                "border": "#36505E",
            },
            "typography": {
                "display": "approved Cyrillic display",
                "body": "approved Cyrillic body",
                "utility": "approved Cyrillic utility",
                "scale": [14, 16, 20, 28, 40],
                "rationale": "Editorial hierarchy with dense utility metadata",
            },
            "spacing": [4, 8, 12, 16, 24, 32],
            "radii": [0, 4, 8],
            "shadows": {"raised": "0 2px 8px rgb(0 0 0 / 20%)"},
            "motion": {"standard_ms": 160, "reduced": "none"},
        },
        "components": [
            {"name": "article-card", "states": ["default", "missing-image"]}
        ],
        "responsive": {
            "viewports": [320, 390, 768, 1024, 1440],
            "zoom_percent": 200,
            "horizontal_overflow_px": 0,
        },
        "quality": {
            "accessibility": "keyboard, axe and reduced motion",
            "performance": "measure cold and warm LCP INP CLS",
            "seo": "hs-manacost.ru canonical; hs-manacost.com noindex; test.hs-manacost.ru noindex",
            "media": "S3, aspect ratio, fallback and CLS",
            "ads": "preserve current slots",
            "analytics": "one production tracker; staging disabled",
        },
        "implementation": {
            "ownership_layers": ["cloud-template", "mu-plugin"],
            "vertical_slices": ["navigation", "homepage", "article"],
        },
        "rollout": {
            "staging_evidence": "screenshots and flows",
            "approval_owner": "site owner",
            "rollback_commit": "0123456789abcdef0123456789abcdef01234567",
            "template_restore": "restore recorded template assignments",
        },
    }


class RedesignAISkillTests(unittest.TestCase):
    def test_contract_validator_accepts_complete_project_contract(self) -> None:
        validator = load_validator()
        self.assertEqual([], validator.validate(valid_contract()))

    def test_contract_validator_blocks_generic_or_unsafe_contracts(self) -> None:
        validator = load_validator()
        contract = valid_contract()
        contract["direction"]["signature"] = ""
        contract["responsive"]["viewports"] = [1440]
        contract["implementation"]["ownership_layers"] = ["parent-theme"]
        errors = validator.validate(contract)
        self.assertTrue(any("direction.signature" in error for error in errors))
        self.assertTrue(any("responsive.viewports" in error for error in errors))
        self.assertTrue(any("unsupported layer" in error for error in errors))

    def test_a_new_look_needs_directions_and_the_owner_choice_first(self) -> None:
        guide = (SKILL / "references/new-look.md").read_text(encoding="utf-8")
        for text in ((ROOT / "AGENTS.md").read_text(encoding="utf-8"), guide):
            self.assertIn("2–3", text)
            self.assertIn("design contract", text)
        self.assertIn("Дождитесь выбора владельца.** До него код сайта не меняется", guide)
        entry = (SKILL / "SKILL.md").read_text(encoding="utf-8")
        self.assertIn("Во всех этих случаях сначала [new-look.md](references/new-look.md)", entry)


if __name__ == "__main__":
    unittest.main()
