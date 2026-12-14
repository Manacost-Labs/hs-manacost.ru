from __future__ import annotations

import contextlib
import importlib.util
import io
import json
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SKILL = ROOT / ".agents/skills/hearthpulse-page-port"


def load(name: str):
    spec = importlib.util.spec_from_file_location(f"hs_port_{name}", SKILL / "scripts" / f"{name}.py")
    module = importlib.util.module_from_spec(spec)
    assert spec.loader is not None
    sys.modules[f"hs_port_{name}"] = module
    spec.loader.exec_module(module)
    return module


audit_port_page = load("audit_port_page")
port_status = load("port_status")

CANONICAL = "https://hs-manacost.ru/standard/meta/"
SCHEMA = json.dumps({"@context": "https://schema.org", "@graph": [
    {"@type": "CollectionPage", "url": CANONICAL},
    {"@type": "BreadcrumbList", "itemListElement": []},
]}, ensure_ascii=False)


def page(main: str = "", *, head: str = "", robots: str = "", canonical: str = CANONICAL,
         title: str = "Мета Hearthstone: лучшие колоды и винрейты | Манакост",
         schema: str = SCHEMA, h1: str = "<h1>Мета Hearthstone</h1>",
         header: bool = True, footer: bool = True) -> str:
    robots_tag = f'<meta name="robots" content="{robots}">' if robots else ""
    return f"""<!doctype html><html><head><title>{title}</title>
<meta name="description" content="Лучшие архетипы Стандарта и Вольного: винрейт и популярность по рангам, обновляется каждый час.">
<link rel="canonical" href="{canonical}">{robots_tag}
<meta property="og:title" content="t"><meta property="og:description" content="d">
<meta property="og:image" content="https://hs-manacost.ru/x.webp"><meta property="og:url" content="{canonical}">
<script type="application/ld+json">{schema}</script>{head}</head><body>
{'<div class="td-header-wrap td-header-style-1"><a href="#">Войти через HearthPulse</a></div>' if header else ''}
<div class="hs-cat-head">{h1}</div>
<div class="td-main-content-wrap"><main id="hs-meta"><p>Таблица архетипов.</p>{main}</main></div>
{'<div class="td-footer-wrapper">Публикация материалов с ссылкой на источник.</div>' if footer else ''}
</body></html>"""


def errors(html: str, host: str = "primary", **kwargs) -> list[str]:
    return audit_port_page.audit(html, host=host, expect_canonical=CANONICAL, **kwargs).errors


class AuditPortPageTest(unittest.TestCase):
    def test_clean_page_passes_and_ignores_site_chrome(self) -> None:
        # The header login and the footer copyright mention HearthPulse/«источник»; only <main> is content.
        self.assertEqual(errors(page()), [])

    def test_card_names_are_not_source_credits(self) -> None:
        html = page('<p>Источник Вечности и Космические источники в колоде.</p>')
        self.assertEqual(errors(html), [])

    def test_source_credit_and_paywall_fail(self) -> None:
        for snippet, term in (
            ("<p>Источник: HearthPulse</p>", "источник"),
            ("<p>Источник данных — сторонний сервис</p>", "источник"),
            ("<p>По данным HSReplay за неделю</p>", "по данным"),
            ("<p>Продолжение — по подписке</p>", "по подписке"),
            ('<img src="/a.webp" alt="Колода с hearthpulse" width="1" height="1">', "hearthpulse"),
            ('<button>Войдите через HearthPulse</button>', "войти через"),
        ):
            with self.subTest(term=term, snippet=snippet):
                self.assertTrue(any(repr(term) in message for message in errors(page(snippet))), errors(page(snippet)))

    def test_links_and_scripts_to_source_fail(self) -> None:
        self.assertTrue(any("link to source" in e for e in errors(page('<a href="https://hearthpulse.net/standard/meta/">x</a>'))))
        self.assertTrue(any("script from source" in e for e in errors(page(head='<script src="https://hearthpulse.net/a.js"></script>'))))
        self.assertTrue(any("external script inside <main>" in e for e in errors(page('<script src="https://cdn.example.com/x.js"></script>'))))

    def test_site_shell_and_single_h1(self) -> None:
        self.assertTrue(any("site header" in e for e in errors(page(header=False))))
        self.assertTrue(any("site footer" in e for e in errors(page(footer=False))))
        self.assertTrue(any("exactly one <h1>" in e for e in errors(page("<h1>Ещё</h1>"))))

    def test_canonical_rules(self) -> None:
        self.assertTrue(any("canonical must be on" in e for e in errors(page(canonical="https://hs-manacost.com/standard/meta/"))))
        self.assertTrue(any("query string" in e for e in errors(page(canonical=CANONICAL + "?format=wild"))))

    def test_robots_per_host(self) -> None:
        self.assertTrue(any("primary page is noindex" in e for e in errors(page(robots="noindex, follow"))))
        self.assertEqual(errors(page(robots="noindex, follow"), expect_noindex=True), [])
        self.assertTrue(any("mirror must be noindex" in e for e in errors(page(), host="mirror")))
        self.assertEqual(errors(page(robots="noindex, follow"), host="mirror"), [])
        self.assertTrue(any("staging must be" in e for e in errors(page(robots="noindex"), host="staging")))
        self.assertEqual(errors(page(robots="noindex, nofollow, noarchive"), host="staging"), [])

    def test_schema_and_title(self) -> None:
        self.assertTrue(any("invalid JSON-LD" in e for e in errors(page(schema="{"))))
        self.assertTrue(any("BreadcrumbList" in e for e in errors(page(schema='{"@type":"WebPage"}'))))
        self.assertTrue(any("forbidden term in title" in e for e in errors(page(title="Мета Hearthstone — винрейты колод | HearthPulse"))))
        self.assertTrue(any("title length" in e for e in errors(page(title="Мета"))))

    def test_owner_exception_is_explicit(self) -> None:
        html = page("<p>Отчёт Vicious Syndicate за неделю</p>")
        self.assertTrue(errors(html))
        self.assertEqual(errors(html, allowed_terms={"vicious syndicate"}), [])

    def test_images_need_alt(self) -> None:
        self.assertTrue(any("without alt" in e for e in errors(page('<img src="/a.webp" width="1" height="1">'))))


class PortStatusTest(unittest.TestCase):
    def test_repository_backlog_is_consistent(self) -> None:
        backlog = json.loads((SKILL / "references/port-backlog.json").read_text(encoding="utf-8"))
        problems, rows = port_status.check(backlog, None, ROOT)
        self.assertEqual(problems, [])
        self.assertTrue(any(row["status"] == "candidate" for row in rows))

    def test_detects_missing_evidence_and_uncovered_routes(self) -> None:
        backlog = {"routes": [
            {"hp": "/heroes", "status": "ported", "evidence": {"file": "wordpress/mu-plugins/hs-bg-heroes/page.php", "contains": "'/nowhere/'"}},
            {"hp": "/standard/meta/", "status": "candidate"},
            {"hp": "/x", "status": "later"},
        ]}
        inventory = [{"pattern": "/standard/meta", "indexPolicy": "index"}, {"pattern": "/leaderboards", "indexPolicy": "index"}]
        problems, _ = port_status.check(backlog, inventory, ROOT)
        joined = "\n".join(problems)
        self.assertIn("does not contain", joined)
        self.assertIn("candidate needs an integer priority", joined)
        self.assertIn("unknown status", joined)
        self.assertIn("/leaderboards: missing indexable route", joined)
        self.assertNotIn("/standard/meta: missing", joined)

    def test_cli_exit_status(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            inventory = Path(directory) / "inventory.json"
            inventory.write_text(json.dumps({"routes": [{"pattern": "/brand-new", "indexPolicy": "index"}]}), encoding="utf-8")
            with contextlib.redirect_stdout(io.StringIO()) as output:
                status = port_status.main(["--inventory", str(inventory), "--json"])
            self.assertEqual(status, 1)
            self.assertIn("/brand-new: missing indexable route in backlog (index)", json.loads(output.getvalue())["errors"])


if __name__ == "__main__":
    unittest.main()
