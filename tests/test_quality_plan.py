import inspect
import json
import os
import re
import subprocess
import tempfile
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path
from unittest.mock import patch

from ops.ci import quality_plan as plan


def names(path, text, skipped):
    """Find a mention of the skipped folder: whole, next to this file, or joined from parts."""
    folder, last = skipped.rstrip("/").rsplit("/", 1)
    forms = [rf"{re.escape(folder)}/{re.escape(last)}(?![\w-])", rf"""(['"]){re.escape(folder)}\1,\s*(['"]){re.escape(last)}\2"""]
    if path.startswith(folder + "/"):
        forms.append(rf"\.\./{re.escape(last)}(?![\w-])")
    return re.search("|".join(forms), text)


class QualityPlanTests(unittest.TestCase):
    def test_only_known_module_owners_narrow_the_matrix(self):
        core = {"behaviour"}
        self.assertEqual((), plan.select(["docs/guide.md"]))
        # The firewall rollback and verification commands are asserted by a repository test.
        runbook = "docs/operations/stability-phase2.md"
        self.assertFalse(plan.docs_only([runbook]))
        self.assertFalse(plan.docs_only(["docs/uploads/guide.md"]))
        self.assertIn("behaviour", plan.select([runbook]))
        self.assertEqual((), plan.select(["README.md", "docs/runbooks/check.md"]))
        self.assertEqual(plan.SUITES, plan.select(["docs/guide.md", "ops/ci/tools.py"]))
        self.assertEqual({"behaviour", "bg-video", "visual-1", "visual-2"},
                         set(plan.select(["docs/guide.md", "wordpress/mu-plugins/hs-bg-video/view.css"])))
        self.assertEqual({"behaviour", "bg-video"}, set(plan.select(["tests/bg-video/sample.php"])))
        self.assertEqual(core, set(plan.select(["AGENTS.md", "config/ai-skills.json",
            ".agents/skills/a/SKILL.md", ".claude/skills/a/SKILL.md", ".claude/settings.json", ".codex/config.toml"])))
        self.assertEqual(plan.SUITES, plan.select([".agents/skills/a/scripts/verify.py"]))
        self.assertEqual(core | {"visual-1", "visual-2", "bg-video", "expansions", *plan.LIBRARY, "assemble"}, set(plan.select([
            "wordpress/mu-plugins/hs-bg-video.php", "tests/expansions/browser.mjs",
        ])))
        for path in ["wordpress/mu-plugins/hs-soft-nav/soft-nav.js",
                     "wordpress/mu-plugins/hs-manacost-site-header/tree.php",
                     "wordpress/mu-plugins/manacost-koloda-api.php",
                     "wordpress/mu-plugins/hs-card-tile.php", "unknown",
                     "ops/integration/start.sh", ".github/workflows/quality.yml",
                     "tests/bg-games/head-plugin.php", "tests/unknown\nfile"]:
            with self.subTest(path=path):
                self.assertEqual(plan.SUITES, plan.select(["docs/a.md", path]))
        self.assertEqual(plan.SUITES, plan.select([]))

    def test_dependent_suites(self):
        for path, suites in [
            ("wordpress/mu-plugins/hs-archetypes.php", {"archetypes", "meta", "matchups", "card-library", "site-header"}),
            ("tests/fixtures/arena-legendaries/dataset.json", {"arena-legendaries", "arena-class-tiers", "card-library"}),
            ("wordpress/mu-plugins/hs-arena-card-tiers/neutral.webp", {"card-library", "site-header"}),
            ("wordpress/mu-plugins/hs-arena-class-tiers.php", {"page-promos", "arena-card-tiers"}),
            ("wordpress/mu-plugins/hs-bg-games/filters.php", {"bg-heroes", "bg-video", "bg-strategies", "ad-slots"}),
            ("wordpress/mu-plugins/hs-bg-heroes.php", {"bg-games", "card-library"}),
            ("wordpress/mu-plugins/hs-bg-timewarp.php", {"bg-games", "bg-strategies", "editor-toolbar"}),
            ("wordpress/mu-plugins/hs-expansions/band/art.webp", {"assemble", "card-library"}),
            ("wordpress/mu-plugins/hs-fun-decks.php", {"fun-decks", "site-header"}),
            ("wordpress/mu-plugins/hs-streamers.php", {"streamers", "site-header"}),
            ("wordpress/mu-plugins/hs-cosmetics.php", {"cosmetics", "site-header"}),
            ("wordpress/mu-plugins/hs-leaderboards.php", {"leaderboards", "site-header"}),
            ("wordpress/mu-plugins/hs-new-home.php", {"new-home", "site-header"}),
            ("wordpress/mu-plugins/hs-sidebar/sidebar.css", {"new-home"}),
            ("wordpress/mu-plugins/mc-cover-hero/mc-cover-hero.css", {"new-home"}),
            ("wordpress/mu-plugins/hs-site-trailer/trailer.js", {"site-header"}),
            ("wordpress/mu-plugins/hs-assemble.php", {"assemble", "archetypes", "card-library", "site-header"}),
            ("wordpress/mu-plugins/hs-article-image-frame.php", {"image-frame", "shortcodes-gallery"}),
            ("wordpress/mu-plugins/hs-card-library/art.php", {"site-header", "arena-legendaries"}),
            ("wordpress/mu-plugins/hs-meta.php", {"site-header", "meta"}),
            ("wordpress/mu-plugins/hs-matchups.php", {"site-header", "matchups"}),
        ]:
            with self.subTest(path=path):
                picked = set(plan.select([path]))
                # Half of a suite proves nothing about the other half.
                for halves in (plan.LIBRARY, plan.GALLERY):
                    self.assertIn(picked & set(halves), (set(), set(halves)))
                self.assertTrue(suites <= picked < set(plan.SUITES), picked)
        for owner, suites in plan.OWNERS.items():
            self.assertFalse(set(suites) - set(plan.SUITES), owner)

    def test_shared_card_helpers_cover_each_consumer(self):
        for helper, consumers in (
            ('image', {'bg-games', 'card-library'}),
            ('renders', {'bg-heroes', 'bg-timewarp', 'bg-strategies', 'bg-games', 'arena-card-tiers', 'card-library'}),
            ('taxonomy', {'expansions', 'card-library'}),
        ):
            with self.subTest(helper=helper):
                selected = plan.select([f'wordpress/mu-plugins/common-card-data/{helper}.php'])
                self.assertFalse(consumers - set(selected))

    def test_files_outside_the_wordpress_fixture_run_only_the_core_suite(self):
        for paths in (["ops/nginx/mirror.conf", "tests/test_nginx_generated_assets.py"], ["ops/monitoring/check.py"],
                      ["tests/test_card_library.py"], ["config/wordpress-contracts.json"],
                      ["config/site-host.json", "ops/traffic/rules.py"], ["services/web-v2/package-lock.json"]):
            with self.subTest(paths=paths):
                self.assertEqual({"behaviour"}, set(plan.select(paths)))
        self.assertEqual({"behaviour", "reader-shell"}, set(plan.select(["ops/smoke-check.sh"])))
        for path in ("ops/nginx.py", "ops/integration/run.sh", "tests/support/frame-budget.mjs", "tests/nested/test_a.py",
                     "config/admin-performance-budgets.json", "ops/performance/collect.mjs"):
            self.assertEqual(plan.SUITES, plan.select(["ops/nginx/mirror.conf", path]), path)

    def test_no_suite_or_browser_test_reads_what_the_matrix_skips(self):
        files = subprocess.check_output(["git", "ls-files", "ops/integration", "ops/performance", "ops/ci/*.sh", "ops/smoke-check.sh",
                                         "playwright.config.ts", ":(glob)services/reader/*.js", "tests"],
                                        cwd=plan.ROOT, text=True).splitlines()
        # The check job, not a suite, runs the Python tests and the fixtures that only they name.
        code = {path: (plan.ROOT / path).read_text() for path in files
                if path.endswith((".cjs", ".conf", ".js", ".mjs", ".php", ".py", ".sh", ".ts", ".yml"))
                and not re.search(r"/test_\w+\.py$", path)}
        # The workflow and the Makefile name scripts too, and some suites borrow one from a skill.
        code["wordpress-integration.yml"] = (plan.ROOT / ".github/workflows/quality.yml").read_text().split(
            "\n  wordpress-integration:\n")[1].split("\n  quality-ready:\n")[0]
        env = {key: value for key, value in os.environ.items() if not key.startswith(("MAKE", "HS_LOCAL"))}
        code["reader-browser-test.sh"] = subprocess.check_output(["make", "-n", "reader-browser-test"], cwd=plan.ROOT,
                                                                 env={**env, "GITHUB_ACTIONS": "true"}, text=True)
        borrowed = set(re.findall(r"\.agents/skills/[\w./-]+\.\w+", "\n".join(code.values())))
        self.assertGreater(len(borrowed), 1)
        code.update({path: (plan.ROOT / path).read_text() for path in borrowed})
        named = set(re.findall(r"fixtures/([\w-]+)", "\n".join(
            text for path, text in code.items() if not path.startswith("tests/fixtures/"))))
        checked = 0
        for path, text in code.items():
            if path.startswith("tests/fixtures/") and Path(path).parts[2].split(".")[0] not in named:
                continue
            checked += 1
            commands = re.sub(r"(?m)^\s*#.*", "", text) if path.endswith((".sh", ".yml")) else text
            for name in plan.OUTSIDE_THE_STAND:
                self.assertIsNone(names(path, commands, name), f"{path} reads {name}: drop it from OUTSIDE_THE_STAND")
            # Nor a guide: after a merge that changes only guides main repeats no suite.
            self.assertNotRegex(commands, r"[\w-]\.md\b|ai-skills\.json|\.(?:claude|codex)/", f"{path} reads a guide, see guide()")
        self.assertGreater(checked, 200)

    def test_every_way_to_name_a_skipped_folder_is_found(self):
        for path, text in (("ops/integration/a.sh", "php ops/media/backfill.php"),
                           ("ops/integration/a.sh", "php ../media/backfill.php"),
                           ("ops/integration/compose.yml", "- ../../ops/media/a.php:/a.php:ro"),
                           ("ops/integration/compose.yml", "- ../media/a.php:/a.php:ro"),
                           ("tests/a/browser.mjs", "path.join(root, 'ops', 'media', 'a.php')"),
                           ("tests/a/browser.mjs", 'join("ops","media")')):
            self.assertTrue(names(path, text, "ops/media/"), text)
        # Folders with the same last name inside tests/ are something else.
        for path, text in (("tests/a/browser.mjs", "import '../media/a.mjs'"), ("ops/integration/a.sh", "ops/multimedia ../mediator")):
            self.assertFalse(names(path, text, "ops/media/"), text)

    def test_frame_budget_suites_run_only_at_night_or_on_request(self):
        nightly = {"arena-card-tiers-perf", "card-library-perf"}
        self.assertEqual(nightly, set(plan.NIGHTLY))
        self.assertEqual(set(plan.SUITE_STEPS) - nightly, set(plan.SUITES))
        for event in ("schedule", "workflow_dispatch"):
            suites, exact, reuse = plan.safe_plan({"GITHUB_EVENT_NAME": event, "GITHUB_SHA": "x"})
            self.assertEqual((set(plan.SUITE_STEPS), False, False), (set(suites), exact, reuse))
            # These runs judge time, so every suite has a runner of its own.
            self.assertEqual({s: (s,) for s in suites}, plan.batches(suites))
        for event in ("pull_request", "merge_group", "push"):
            with patch.object(plan, "parents", return_value=(None, None, False)):
                self.assertEqual(plan.FULL, plan.plan({"GITHUB_EVENT_NAME": event, "GITHUB_REF": "refs/heads/x"}))
        self.assertTrue(nightly.isdisjoint(plan.FULL[0]))
        for path in ("wordpress/mu-plugins/hs-card-library/library.js", "tests/card-library/perf.mjs",
                     "wordpress/mu-plugins/hs-arena-card-tiers/card-tiers.js", plan.TILE_STYLE, "ops/ci/quality_plan.py"):
            self.assertTrue(nightly.isdisjoint(plan.select([path])), path)

    def test_small_unrelated_fix_leaves_the_card_library_to_the_nightly_run(self):
        about, deck = "wordpress/mu-plugins/hs-manacost-about/render.php", "wordpress/plugins/wp-manacost-decks_old/a.js"
        def skipped(*paths, stat="5\t3"):
            raw = "".join(f"{stat}\t{path}\0" for path in paths)
            with patch.object(plan, "git", return_value=raw):
                return set(plan.SUITES) - set(plan.select(list(paths), "base"))

        self.assertEqual(set(plan.LIBRARY), skipped(about, "tests/fixtures/about.php", "tests/test_about.py", "docs/a.md"))
        # The library fixture activates the deck plugin.
        for shared in (deck, "tests/card-library/browser.mjs", "tests/fixtures/deck-feed-index-integration.php", "wordpress/mu-plugins/hs-soft-nav/soft-nav.js", "wordpress/mu-plugins/hs-card-tile.php",
                       "wordpress/mu-plugins/hs-manacost-lightbox/lightbox.js", "wordpress/plugins/hs-tooltip/a.css",
                       "wordpress/mu-plugins/hs-manacost-category-archive/archive.php", "ops/ci/quality_plan.py",
                       "tests/support/frame-budget.mjs", "wordpress/mu-plugins/unknown.php", "wordpress/themes/a.css"):
            self.assertEqual(set(), skipped(about, shared), shared)
        # A large or binary change still runs everything, as does a caller without a comparison base.
        self.assertEqual(set(), skipped(about, stat="150\t51"))
        self.assertEqual(set(), skipped(about, stat="-\t-"))
        self.assertEqual(set(), skipped(*[f"wordpress/mu-plugins/hs-manacost-about/{i}.php" for i in range(11)]))
        self.assertEqual(plan.SUITES, plan.select([about]))

    def test_fixture_data_selects_every_suite_that_reads_it(self):
        # The mobile layout suite imports support.mjs.
        for path in ("tests/card-library/setup.php", "tests/card-library/support.mjs", "tests/fixtures/card-library/cards.json",
                     "tests/fixtures/bg-timewarp/timewarped.json"):
            self.assertLessEqual({"card-library", "frontend-perf"}, set(plan.select([path])), path)
        self.assertNotIn("frontend-perf", plan.select(["tests/card-library/browser.mjs"]))

    def test_shared_owners_and_page_code_never_leave_the_full_route(self):
        # Extending either list needs evidence that card pages don't load the module.
        self.assertEqual({
            "admin-navigation", "advertising-rates", "archive-guide-layout", "editor-ai-tools", "editor-article-cards",
            "editor-card-changes", "homepage-editorial-visibility", "homepage-newspaper-thumbnail-fallback",
            "public-about-page", "public-article-cover-loading", "public-feedback", "wp-admin-media",
        }, plan.UNRELATED_OWNERS)
        for path in ("wordpress/plugins/a.php", "wordpress/mu-plugins/a.php", "wordpress/themes/a.css",
                     "services/reader/a.js", "ops/new-folder/a.py", "ops/deploy.sh", "config/a.json"):
            self.assertFalse(plan.ships_no_page_code(["tests/a/browser.mjs", path]), path)
            self.assertFalse(plan.inert(path), path)

    @patch.dict(os.environ, {"PATH": os.defpath, "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": os.devnull}, clear=True)
    def test_shared_file_renamed_into_an_unrelated_module_runs_everything(self):
        with tempfile.TemporaryDirectory() as repo:
            def git(*args):
                return subprocess.check_output(["git", "-C", repo, *args], text=True).strip()
            git("init", "-q")
            git("config", "user.name", "CI")
            git("config", "user.email", "ci@example.invalid")
            shared, about = "wordpress/mu-plugins/hs-soft-nav/a.js", "wordpress/mu-plugins/hs-manacost-about/a.js"
            for path in (shared, "config/change-impact-map.json"):
                (Path(repo) / path).parent.mkdir(parents=True, exist_ok=True)
                (Path(repo) / path).write_bytes((plan.ROOT / path).read_bytes() if path.startswith("config") else b"x\n" * 30)
            git("add", ".")
            git("commit", "-qm", "base")
            base = git("rev-parse", "HEAD")
            (Path(repo) / about).parent.mkdir()
            git("mv", shared, about)
            git("commit", "-qm", "rename")
            renamed = git("rev-parse", "HEAD")
            (Path(repo) / about).write_text("y\n")
            git("commit", "-qam", "small fix")
            fixed = git("rev-parse", "HEAD")
            (Path(repo) / about).write_text("z\n" * 300)
            git("commit", "-qam", "later work")
            with patch.object(plan, "ROOT", Path(repo)):
                self.assertEqual(plan.SUITES, plan.select([about, shared], base, renamed))
                self.assertEqual(plan.SUITES, plan.select([about], base, renamed))
                # The diff ends at the commit under test, not at the checkout.
                self.assertNotIn("card-library", plan.select([about], renamed, fixed))
                self.assertEqual(plan.SUITES, plan.select([about], renamed))

    @patch.dict(os.environ, {"PATH": os.defpath, "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": os.devnull}, clear=True)
    def test_sparse_checkout_gives_the_same_plan_and_a_failed_download_runs_everything(self):
        guide, about, card = ("docs/runbooks/check.md", "wordpress/mu-plugins/hs-manacost-about/render.php",
                              "wordpress/mu-plugins/hs-expansions/patches/36.6.json")
        workflow = (plan.ROOT / ".github/workflows/quality.yml").read_text().split("\n  plan:\n")[1].split("\n  npm-advisories:\n")[0]
        condition, folders = re.search(r"sparse-checkout: \$\{\{ (.+) && fromJSON\('(.+)'\) \|\| '' \}\}", workflow).groups()
        # The queue merges offline. A private repository gives no file without a token.
        self.assertEqual("(github.event_name == 'pull_request' || github.event_name == 'push') && "
                         "!github.event.repository.private", condition)
        folders = json.loads(folders).split("\n")
        planner = (plan.ROOT / "ops/ci/quality_plan.py").read_text()
        for name in re.findall(r'ROOT / "([^"]+)"', planner) + re.findall(r"(?:bash|python3) (ops/\S+)", workflow):
            self.assertIn(name.split("/")[0], folders)
        with tempfile.TemporaryDirectory() as temporary:
            origin = Path(temporary, "origin")

            def git(*args, repo=origin):
                return subprocess.check_output(["git", "-C", repo, *args], text=True).strip()
            origin.mkdir()
            git("init", "-qb", "main")
            for name, value in [("user.name", "CI"), ("user.email", "ci@example.invalid"),
                                ("uploadpack.allowFilter", "true"), ("uploadpack.allowAnySHA1InWant", "true")]:
                git("config", name, value)
            for path in ("ops/ci/quality_plan.py", "config/change-impact-map.json", guide, about, card):
                (origin / path).parent.mkdir(parents=True, exist_ok=True)
                (origin / path).write_bytes((plan.ROOT / path).read_bytes() if path[:3] in ("ops", "con") else b'{"name":"Old"}\n')
            git("add", ".")
            git("commit", "-qm", "base")
            base = git("rev-parse", "HEAD")
            for path, text, narrow in [(guide, "New\n", True), (guide, "space at the end \n", None),
                                       (about, "small fix\n", True), (card, '{"name":"New"}\n', True), ("unknown", "x\n", False)]:
                git("checkout", "-qB", "change", base)
                (origin / path).write_text(text)
                git("add", ".")
                git("commit", "-qm", "change")
                head = git("rev-parse", "HEAD")
                git("checkout", "-qB", "merge", base)
                git("merge", "-q", "--no-ff", "-m", "merge", head)
                results = {}
                for kind in ("full", "sparse", "offline"):
                    clone, output = Path(temporary, kind), Path(temporary, "output")
                    subprocess.run(["rm", "-rf", clone, output], check=True)
                    options = [] if kind == "full" else ["--filter=blob:none", "--sparse"]
                    git("clone", "-q", "--depth=2", "--no-checkout", *options, f"file://{origin}", str(clone), repo=temporary)
                    if options:
                        git("sparse-checkout", "set", *folders, repo=clone)
                    git("checkout", "-q", "merge", repo=clone)
                    if kind == "offline":
                        git("remote", "set-url", "origin", f"file://{temporary}/gone", repo=clone)
                    result = subprocess.run(
                        ["python3", "-B", clone / "ops/ci/quality_plan.py"], capture_output=True, text=True,
                        env=dict(os.environ, GITHUB_EVENT_NAME="pull_request", GITHUB_SHA=git("rev-parse", "HEAD"),
                                 PR_BASE=base, PR_HEAD=head, GITHUB_OUTPUT=str(output)))
                    results[kind] = result.returncode, output.read_text() if output.exists() else ""
                with self.subTest(path=path, text=text):
                    self.assertEqual(results["full"], results["sparse"])
                    self.assertEqual(narrow is None, results["full"][0] != 0, "whitespace errors stop a guide")
                    everything = f"suites={json.dumps(list(plan.batches(plan.SUITES)))}\n"
                    self.assertEqual(narrow is False, everything in results["full"][1])
                    self.assertEqual(0, results["offline"][0])
                    self.assertIn(everything, results["offline"][1])

    def test_trimmed_full_run_keeps_shared_runners(self):
        suites = tuple(s for s in plan.SUITES if s not in plan.LIBRARY)
        groups = plan.batches(suites)
        self.assertCountEqual(suites, [s for batch in groups.values() for s in batch])
        self.assertEqual(len(plan.batches(plan.SUITES)) - 2, len(groups))
        self.assertEqual(("expansions",), plan.batches(("behaviour", "expansions", "ad-slots"))["expansions"])

    def test_wide_runs_share_runners_and_long_suites_stay_alone(self):
        groups = plan.batches(plan.SUITES)
        self.assertCountEqual(plan.SUITES, [s for batch in groups.values() for s in batch])
        self.assertEqual({r: (r, *c) for r, c in plan.GROUPS.items()}, {r: b for r, b in groups.items() if len(b) > 1})
        for suite in (*plan.LIBRARY, *plan.GALLERY, "archetypes", "reader-shell", "behaviour", "admin-perf",
                      "frontend-perf", "visual-1", "visual-2", "api-gallery", "editor-media", "matchups"):
            self.assertEqual((suite,), groups[suite])

    def test_asset_and_its_own_regression_keep_targeted_coverage(self):
        tile = "wordpress/mu-plugins/hs-card-tile/tile.css"
        page = "wordpress/mu-plugins/hs-archetypes/archetypes.css"
        browser = "tests/archetypes/browser.mjs"
        for files in ([page, browser], [page, "tests/test_archetypes.py"], [tile, browser],
                      [page, "tests/archetypes/detail.mjs"], [tile, "tests/card-library/widths.mjs", browser],
                      [page, "docs/page.md"], [page, browser, "README.md"]):
            suites = plan.select(files)
            self.assertLess(len(suites), len(plan.SUITES))
            self.assertTrue({"archetypes", "behaviour", "visual-1", "visual-2"} <= set(suites))
            if tile in files:
                self.assertTrue({"card-library", "arena-card-tiers", "arena-legendaries",
                                 "arena-class-tiers", "site-header"} <= set(suites))
            raw = "".join(f":100644 100644 1234567 abcdef0 M\0{path}\0" for path in files)
            with patch.object(plan, "git", return_value=raw):
                self.assertTrue(plan.isolated_assets("base", files, suites))
            with patch.object(plan, "git", return_value=raw.replace(" M", " A")):
                self.assertFalse(plan.isolated_assets("base", files, suites))
        for files in ([browser], [page, "tests/meta/browser.mjs"], [tile, page], [page, "docs/example.php"],
                      [page, "docs/operations/stability-phase2.md"], [page, "docs/uploads/guide.md"],
                      [page, "tests/card-library/widths.mjs"], [page, "tests/archetypes/perf.mjs"],
                      [tile, "tests/card-library/support.mjs"], [tile, "tests/card-library/frame-metrics.mjs"],
                      [page, "tests/archetypes/setup.php"], [tile, "wordpress/mu-plugins/hs-card-tile/tile.php"]):
            raw = "".join(f":100644 100644 1234567 abcdef0 M\0{path}\0" for path in files)
            with patch.object(plan, "git", return_value=raw):
                self.assertFalse(plan.isolated_assets("base", files, plan.select(files)))

        paths = [page, "docs/page.md"]
        raw = f":100644 100644 1234567 abcdef0 M\0{page}\0"
        for mode, expected in (("100644", True), ("120000", False), ("100755", False)):
            with patch.object(plan, "git", return_value=raw + f":000000 {mode} 0000000 abcdef0 A\0docs/page.md\0"):
                self.assertEqual(expected, plan.isolated_assets("base", paths, plan.select(paths)))

    def test_a_part_of_a_page_test_is_imported_only_by_its_own_page(self):
        parts, foreign = set(), set()
        for folder in ("ops", "tests"):
            for path in (plan.ROOT / folder).rglob("*"):
                name = str(path.relative_to(plan.ROOT))
                if plan.PAGE_TEST.fullmatch(name) and path.parent.name in plan.PAGE_PATHS:
                    parts.add(name)
                if path.suffix in {".cjs", ".js", ".mjs", ".py", ".sh", ".ts"} and path.is_file():
                    for page, file in re.findall(r"""(?:from|import)\s*\(?['"][^'"]*/([a-z-]+)/([\w.-]+\.mjs)['"]""", path.read_text()):
                        if path.parent != plan.ROOT / "tests" / page:
                            foreign.add(f"tests/{page}/{file}")
        self.assertIn("tests/card-library/widths.mjs", parts)
        self.assertIn("tests/card-library/support.mjs", foreign)
        self.assertEqual(set(), parts & foreign)

    def test_archive_exception_is_limited_to_a_single_post_and_its_fixture(self):
        archive = "wordpress/mu-plugins/hs-manacost-seo-audit/class-archives.php"
        paths = ["tests/fixtures/seo-recovery.php", archive]
        base = "\tprivate static function has_notice( WP_Post $post ): bool {\n"
        guard = "\t\t// Updated guide\n\t\tif ( 42 === $post->ID ) {\n\t\t\treturn false;\n\t\t}\n"
        body = "\t\treturn in_array( $post->post_name, array( self::HEROES ), true );\n\t}\n"
        raw = "".join(f":100644 100644 1234567 abcdef0 M\0{path}\0" for path in paths)
        for change in (guard, guard.replace("42", "0"), guard.replace("false", "true"),
                       guard.replace("guide", "?>"), guard * 2, guard + "exit;\n"):
            with self.subTest(change=change), patch.object(plan, "git", side_effect=lambda *a:
                    raw if "--raw" in a else base + ("" if "base:" + archive in a else change) + body):
                suites = plan.select(paths, "base")
                if change == guard:
                    self.assertEqual({"visual-1", "visual-2", "behaviour", "ad-slots"}, set(suites))
                    self.assertTrue(plan.isolated_assets("base", paths, suites))
                else:
                    self.assertEqual(plan.SUITES, suites)
        self.assertEqual(plan.SUITES, plan.select(paths))
        self.assertEqual(plan.SUITES, plan.select(paths + ["shared.php"], "base"))

    def test_patch_viewer_with_its_browser_regression_runs_only_consumers(self):
        js = "wordpress/mu-plugins/hs-expansions/patches.js"
        css = js.replace(".js", ".css")
        expected = {"expansions", "behaviour", "visual-1", "visual-2"}
        for changed in ([js], [css], [js, css], ["tests/expansions/browser.mjs", js]):
            raw = "".join(f":100644 100644 1234567 abcdef0 M\0{path}\0" for path in changed)
            with patch.object(plan, "git", return_value=raw):
                self.assertEqual(expected, set(plan.select(changed, "base")))
            with patch.object(plan, "git", return_value=raw.replace(" M", " A")):
                self.assertIn("card-library", plan.select(changed, "base"))
        for other in ("patches.php", "expansions.css", "patches/index.json"):
            self.assertIn("card-library", plan.select([js, js.replace("patches.js", other)], "base"))

    def test_single_patch_card_rename_keeps_browser_and_visual_coverage(self):
        path = "wordpress/mu-plugins/hs-expansions/patches/1.1.0.6024.json"
        old = '[{"id":"FP1_031","after":{"name":"Барон Ривендер"}},{"id":"FP1_004","after":{"name":"Безумный ученый"}}]'
        new = old.replace("Барон Ривендер", "Барон Ривендер II", 1)
        self.assertNotEqual(old, new)
        suites = plan.select([path])
        raw = f":100644 100644 1234567 abcdef0 M\0{path}\0"
        self.assertTrue({"expansions", "card-library", "visual-1", "visual-2"} <= set(suites) < set(plan.SUITES))
        for after, allowed in ((new, True), (new.replace("FP1_031", "OTHER"), False),
                               (new.replace('Безумный ученый', 'Учёный'), False),
                               (new.replace(' II', '<br>'), False)):
            with patch.object(plan, "git", side_effect=lambda *a: raw if "--raw" in a else
                              old if "base:" + path in a else after):
                self.assertEqual(allowed, plan.isolated_assets("base", [path], suites))
                self.assertEqual(allowed, "card-library" not in plan.select([path], "base"))

    @patch.dict(os.environ, {"PATH": os.defpath, "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": os.devnull}, clear=True)
    def test_diff_includes_removed_side_of_renames(self):
        with tempfile.TemporaryDirectory() as repo:
            def git(*args):
                return subprocess.check_output(["git", "-C", repo, *args], text=True).strip()
            git("init", "-q")
            git("config", "user.name", "CI")
            git("config", "user.email", "ci@example.invalid")
            page = "wordpress/mu-plugins/hs-bg-video/video.js"
            script = Path(repo) / page
            script.parent.mkdir(parents=True)
            script.write_text("let x = 1;")
            (Path(repo) / "shared").write_text("shared")
            git("add", ".")
            git("commit", "-qm", "base")
            base = git("rev-parse", "HEAD")
            script.write_text("let x = 2;")
            git("commit", "-qam", "page")
            suites = plan.select([page])
            with patch.object(plan, "ROOT", Path(repo)):
                self.assertIn("visual-2", suites)
                self.assertTrue(plan.isolated_assets(base, [page], suites))
                script.unlink()
                script.symlink_to("shared")
                git("commit", "-qam", "link")
                self.assertFalse(plan.isolated_assets(base, [page], suites))
            base = git("rev-parse", "HEAD")
            (Path(repo) / "docs").mkdir()
            git("mv", "shared", "docs/new.md")
            (Path(repo) / "docs/new.md").write_text("shared text")
            git("commit", "-qam", "rename")
            head = git("rev-parse", "HEAD")
            git("checkout", "-qb", "merged", base)
            git("merge", "-q", "--no-ff", head, "-m", "merge")
            # The plan job has no old versions of the files. To name the parents it must not download them.
            old = git("rev-parse", f"{base}:shared")
            (Path(repo) / ".git/objects" / old[:2] / old[2:]).unlink()
            with patch.object(plan, "ROOT", Path(repo)):
                self.assertEqual((base, head, True), plan.parents())
                self.assertEqual({"shared", "docs/new.md"}, set(plan.changes(base)))
                (Path(repo) / "extra").write_text("conflict resolution")
                git("add", ".")
                git("commit", "--amend", "--no-edit", "-q")
                self.assertEqual((base, head, False), plan.parents())

    def test_shared_editor_and_admin_assets_never_qualify_as_public_page_changes(self):
        for file in ("article-images/image-toolbar.js", "article-images/insert-size.js",
                     "article-images/toolbar.css", "hearthpulse-users/admin.css", "bg-games/editor.js"):
            path = "wordpress/mu-plugins/hs-" + file
            raw = f":100644 100644 1234567 abcdef0 M\0{path}\0"
            with self.subTest(file=file), patch.object(plan, "git", return_value=raw):
                self.assertFalse(plan.isolated_assets("base", [path], plan.select([path])))

    def test_partial_or_mismatched_merges_cannot_skip_main(self):
        env = dict(GITHUB_EVENT_NAME="push", GITHUB_REF="refs/heads/main", BEFORE="base",
                   GITHUB_SHA="d" * 40, GITHUB_RUN_ATTEMPT="1",
                   GITHUB_REPOSITORY="owner/repo")
        for parents, path, reuse in [
            (("base", "head", True), "file", True),
            (("base", "head", False), "file", False),
            (("other", "head", True), "file", False),
            ((None, None, False), "file", False),
            (("base", "head", True), ".github/workflows/quality.yml", False),
        ]:
            with patch.object(plan, "parents", return_value=parents), \
                 patch.object(plan, "changes", return_value=[path]), \
                 patch.object(plan, "api", return_value={"total_count": 0, "workflow_runs": []}), \
                 patch.object(plan, "reusable", return_value=True):
                self.assertEqual((() if reuse else plan.SUITES, False, reuse), plan.plan(env))
                self.assertEqual((tuple(plan.SUITE_STEPS), False, False),
                                 plan.safe_plan(dict(env, GITHUB_EVENT_NAME="workflow_dispatch")))

    def test_squash_reuse_requires_a_unique_same_repo_pr_and_identical_tree(self):
        repo = "org/repo"
        pr = dict(merged_at="now", merge_commit_sha="squash", base=dict(ref="main", repo=dict(full_name=repo)),
                  head=dict(sha="head", repo=dict(full_name=repo)))
        for pulls, tree, parent, expected in [
            ([pr], "tree", "base", True), ([pr], "other", "base", False),
            ([pr, pr], "tree", "base", False), ([pr], "tree", "moved", False),
            ([dict(pr, merged_at=None)], "tree", "base", False),
            ([dict(pr, head=dict(repo=None))], "tree", "base", False),
        ]:
            with patch.object(plan, "api", side_effect=[pulls, {"tree": {"sha": tree}}]), \
                 patch.object(plan, "git", side_effect=[parent, "tree"]), \
                 patch.object(plan, "parents", return_value=(None, None, False)), \
                 patch.object(plan, "changes", return_value=["feature"]), \
                 patch.object(plan, "reusable", return_value=True) as reuse:
                result = plan.plan(dict(GITHUB_EVENT_NAME="push", GITHUB_REF="refs/heads/main",
                                        BEFORE="base", GITHUB_SHA="squash", GITHUB_REPOSITORY=repo,
                                        GITHUB_RUN_ATTEMPT="1"))
                self.assertEqual(expected, result[2])
                if expected:
                    reuse.assert_called_once_with(repo, "base", "head", plan.SUITES)
                else:
                    reuse.assert_not_called()

    def test_api_errors_and_wrong_checkout_run_everything(self):
        with patch.object(plan, "git", return_value="merge"), \
             patch.object(plan, "plan", side_effect=subprocess.TimeoutExpired("gh", 12)) as check:
            self.assertEqual((plan.SUITES, False, False), plan.safe_plan({"GITHUB_SHA": "other"}))
            check.assert_not_called()
            self.assertEqual((plan.SUITES, False, False), plan.safe_plan({"GITHUB_SHA": "merge"}))
            check.assert_called_once()

class OutdatedBaseTests(unittest.TestCase):
    """The event of a pull request keeps an older base after main moved on. CI does not even download it."""
    IMPACT = ".agents/skills/wordpress-change-impact/scripts/analyze_change_impact.py"

    def test_pull_request_is_compared_with_the_base_github_merged(self):
        env = {**os.environ, "GIT_CONFIG_GLOBAL": os.devnull, "GITHUB_EVENT_NAME": "pull_request"}

        def run(*command, cwd):
            return subprocess.run(command, cwd=cwd, env=env, capture_output=True, text=True)

        def git(*command, cwd):
            result = run("git", "-c", "user.name=t", "-c", "user.email=t@t", *command, cwd=cwd)
            self.assertEqual(0, result.returncode, result.stderr)
            return result.stdout.strip()

        def commit(root, path, text):
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text(text)
            git("add", ".", cwd=root), git("commit", "-qm", path, cwd=root)
            return git("rev-parse", "HEAD", cwd=root)

        page = "wordpress/mu-plugins/hs-bg-video/video.css"
        for path, text, suites, docs in ((page, "a{}\n", ["behaviour", "bg-video", "visual-1", "visual-2"], "false"),
                                         ("docs/guide.md", "Text\n", ["behaviour"], "true")):
            with self.subTest(path=path), tempfile.TemporaryDirectory() as directory:
                origin, checkout = Path(directory, "origin"), Path(directory, "checkout")
                for source in ("ops/ci/quality_plan.py", self.IMPACT, "config/change-impact-map.json", "config/wordpress-contracts.json"):
                    (origin / source).parent.mkdir(parents=True, exist_ok=True)
                    (origin / source).write_bytes((plan.ROOT / source).read_bytes())
                git("init", "-q", "-b", "main", cwd=origin)
                old = commit(origin, "README.md", "old")
                git("checkout", "-q", "-b", "change", cwd=origin)
                head = commit(origin, path, text)
                git("checkout", "-q", "main", cwd=origin)
                current = commit(origin, "wordpress/mu-plugins/hs-expansions/page.php", "<?php\n")
                git("merge", "-q", "--no-ff", "--no-edit", "change", cwd=origin)
                git("clone", "-q", "--depth=2", origin.as_uri(), str(checkout), cwd=directory)
                self.assertNotEqual(0, run("git", "cat-file", "-e", old, cwd=checkout).returncode)

                output = Path(directory, "output")
                env.update(GITHUB_SHA=git("rev-parse", "HEAD", cwd=checkout), GITHUB_OUTPUT=str(output), PR_HEAD=head)
                # The outdated base still selects only what the change needs, but never counts as a proof for main.
                for base in (old, current):
                    env["PR_BASE"] = base
                    output.write_text("")
                    result = run("python3", "ops/ci/quality_plan.py", cwd=checkout)
                    self.assertEqual(0, result.returncode, result.stderr)
                    self.assertNotIn("::warning::", result.stdout)
                    chosen = dict(line.split("=", 1) for line in output.read_text().splitlines())
                    self.assertEqual((suites, docs, "false", "false", "false"),
                                     (sorted(json.loads(chosen["suites"])), chosen["docs"], chosen["exact"], chosen["focused"], chosen["reuse"]))
                report = run("python3", self.IMPACT, "--base", "HEAD^1", "--format", "markdown", cwd=checkout)
                self.assertEqual(0, report.returncode, report.stdout)
                self.assertNotIn("hs-expansions", report.stdout)

    def test_only_an_up_to_date_branch_proves_the_tree_of_main(self):
        env = {"GITHUB_EVENT_NAME": "pull_request", "GITHUB_SHA": "merge", "PR_HEAD": "head"}
        with patch.object(plan, "git", return_value="merge"), patch.object(plan, "changes", return_value=["docs/guide.md"]), \
             patch.object(plan, "parents", return_value=("base", "head", True)):
            self.assertEqual(((), True, False), plan.safe_plan({**env, "PR_BASE": "base"}))
            self.assertEqual(((), False, False), plan.safe_plan({**env, "PR_BASE": "older"}))
            self.assertEqual(plan.FULL, plan.safe_plan({**env, "PR_BASE": "base", "PR_HEAD": "other"}))

    def test_every_check_of_a_pull_request_uses_the_merged_base(self):
        workflow = (plan.ROOT / ".github/workflows/quality.yml").read_text()
        for name in ("CODE_QUALITY_BASE", "CHANGE_IMPACT_BASE"):
            self.assertIn(f"          {name}: ${{{{ github.event_name == 'pull_request' && 'HEAD^1' ||", workflow)


class MergeGroupProofTests(unittest.TestCase):
    full = (plan.SUITES, False, False)

    def setUp(self):
        self.sha, self.base, self.head = "a" * 40, "b" * 40, "c" * 40
        repo = "Manacost-Labs/hs-manacost.ru"
        self.env = {"GITHUB_EVENT_NAME": "push", "GITHUB_REF": "refs/heads/main", "GITHUB_RUN_ATTEMPT": "1",
                    "GITHUB_SHA": self.sha, "GITHUB_REPOSITORY": repo, "BEFORE": self.base}
        now = datetime.now(timezone.utc)
        self.run = {"id": 45, "run_attempt": 1, "name": "Quality", "path": ".github/workflows/quality.yml",
                    "workflow_id": 343715176, "event": "merge_group", "status": "completed", "conclusion": "success",
                    "head_sha": self.sha, "head_branch": f"gh-readonly-queue/main/pr-699-{self.base}",
                    "repository": {"full_name": repo}, "head_repository": {"full_name": repo},
                    "created_at": (now - timedelta(minutes=10)).isoformat(), "updated_at": now.isoformat()}
        # Derive the executed steps from the workflow, including shared runners.
        steps = {
            f"plan ({self.sha})": ["Select suites and check prior coverage"],
            "check": ["Check repository"],
            "code-quality": ["Check first-party WordPress code quality", "Audit locked PHP dependencies",
                             "Build WordPress change impact report"],
            "reader-package": ["Test and package the locked Reader dependencies"],
            "reader-pr": [],
            "quality-ready": ["Require every selected check to succeed"],
            "mutation": [],
            "npm-advisories": [],
        }
        workflow = (plan.ROOT / self.run["path"]).read_text()
        # Main repeats every suite after each merge if the proof asks for a step that no longer exists.
        for name in re.findall(r'"([A-Z][^"]+)"', inspect.getsource(plan.jobs_passed)):
            self.assertIn(f"- name: {name}\n", workflow)
        for name, condition in re.findall(r"^      - name: (.+)\n        if: (matrix\.suite == .+)$", workflow, re.MULTILINE):
            for suite in re.findall(r"matrix\.suite == '([^']+)'", condition):
                steps.setdefault(f"wordpress-integration ({suite})", []).append(name)
        for suite in plan.NIGHTLY:
            del steps[f"wordpress-integration ({suite})"]
        # Small runs keep one suite per job, wide runs share runners.
        self.alone = self.finished(steps)
        for runner, companions in plan.GROUPS.items():
            members = steps[f"wordpress-integration ({runner})"]
            members.append("Start WordPress stands side by side")
            for companion in companions:
                condition = f" || contains(fromJSON(needs.plan.outputs.groups)[matrix.suite], '{companion}')\n"
                self.assertEqual(1, workflow.count(condition))
                members.extend(steps.pop(f"wordpress-integration ({companion})"))
        self.jobs = self.finished(steps)
        self.listing = {"total_count": 1, "workflow_runs": [self.run]}
        self.results = {"total_count": len(self.jobs), "jobs": self.jobs}
        self.latest = self.run.copy()
        self.paths = ["docs/guide.md"]

    def finished(self, steps):
        return [
            {"id": i, "run_id": 45, "run_attempt": 1, "head_sha": self.sha, "head_branch": self.run["head_branch"],
             "workflow_name": "Quality", "name": name, "status": "completed",
             "conclusion": "success" if names else "skipped",
             "steps": [{"name": s, "status": "completed", "conclusion": "success"} for s in names]}
            for i, (name, names) in enumerate(steps.items(), 1)
        ]

    def pr_jobs(self, jobs=None):
        names = {"reader-package": "reader-pr", "reader-pr": "reader-package"}
        return [dict(j, name=names.get(j["name"], j["name"])) for j in jobs or self.jobs]

    def proof(self, responses, identifier, event, sha, base, suites):
        """Record a passed run of these suites the way GitHub reports it."""
        pr = event == "pull_request"
        branch = "feature" if pr else f"gh-readonly-queue/main/pr-{identifier}-{base}"
        run = dict(self.run, id=identifier, event=event, head_sha=sha, head_branch=branch)
        source = self.jobs if plan.wide(suites) else self.alone
        jobs = [dict(job, run_id=identifier, head_sha=sha, head_branch=branch) for job in (self.pr_jobs(source) if pr else source)
                if not job["name"].startswith("wordpress-integration") or job["name"] in {
                    f"wordpress-integration ({suite})" for suite in suites}]
        steps = ["Select suites and check prior coverage"]
        if pr:
            steps.append("Confirm exact PR tree for main")
        elif not suites:
            steps.extend(["Confirm verified PR coverage", "Recheck release controls"])
        elif suites != plan.SUITES:
            steps.append("Check combined changes")
        jobs[0].update(name=f"plan ({base if pr else sha})", steps=[
            dict(name=s, status="completed", conclusion="success") for s in steps])
        if not suites:
            for job in jobs[1:]:
                if job["name"] == "check" or pr and job["name"] != "quality-ready":
                    job.update(conclusion="skipped", steps=[])
            jobs.append(dict(jobs[-1], id=100, name="wordpress-integration (${{ matrix.suite }})",
                             conclusion="skipped", steps=[]))
        root = f"repos/{self.env['GITHUB_REPOSITORY']}/actions"
        responses[f"{root}/workflows/quality.yml/runs?event={event}&head_sha={sha}&per_page=1"] = dict(
            total_count=1, workflow_runs=[run])
        responses[f"{root}/runs/{identifier}/attempts/1/jobs?per_page=100"] = dict(total_count=len(jobs), jobs=jobs)
        responses[f"{root}/runs/{identifier}"] = run.copy()
        return jobs

    def api(self, endpoint):
        root = f"repos/{self.env['GITHUB_REPOSITORY']}/actions"
        if endpoint == f"{root}/workflows/quality.yml/runs?event=merge_group&head_sha={self.sha}&per_page=1":
            return self.listing
        if endpoint == f"{root}/runs/45/attempts/1/jobs?per_page=100":
            return self.results
        if endpoint == f"{root}/runs/45":
            return self.latest
        self.fail(f"unexpected request: {endpoint}")

    def push(self, same_tree=True, **env):
        with patch.object(plan, "git", return_value=self.sha), \
             patch.object(plan, "parents", return_value=(self.base, self.head, same_tree)), \
             patch.object(plan, "changes", return_value=self.paths), \
             patch.object(plan, "api", side_effect=self.api), \
             patch.object(plan, "reusable", return_value=True):
            return plan.safe_plan(dict(self.env, **env))

    def test_queue_and_main_require_exact_pr_checks_for_the_same_tree(self):
        group = dict(self.env, GITHUB_EVENT_NAME="merge_group", GROUP_BASE=self.base,
                     GROUP_TARGET="refs/heads/main", GITHUB_REF="refs/heads/" + self.run["head_branch"])
        pr = dict(self.run, id=46, event="pull_request", head_sha=self.head, head_branch="feature")
        path = "wordpress/mu-plugins/hs-bg-video/video.css"
        pr_jobs = [dict(j, run_id=46, head_sha=self.head, head_branch="feature") for j in self.pr_jobs(self.alone)
                   if not j["name"].startswith("wordpress-integration") or j["name"] in {
                       f"wordpress-integration ({s})" for s in ("behaviour", "visual-1", "visual-2", "bg-video")}]
        def step(name):
            return dict(name=name, status="completed", conclusion="success")

        pr_jobs[0].update(name=f"plan ({self.base})", steps=pr_jobs[0]["steps"] + [step("Confirm exact PR tree for main")])

        def check(env=group, paths=(path,), same=True, jobs=None, latest=None):
            jobs = pr_jobs if jobs is None else jobs
            evidence = [{"total_count": 1, "workflow_runs": [pr]}, {"total_count": len(jobs), "jobs": jobs},
                        latest or pr]
            if env is self.env:
                evidence = [self.listing, self.results, *evidence, self.latest]
            raw = "".join(f":100644 100644 1234567 abcdef0 M\0{file}\0" for file in paths)
            with patch.object(plan, "git", side_effect=lambda *a: raw if "--raw" in a else self.sha), \
                 patch.object(plan, "parents", return_value=(self.base, self.head, same)), \
                 patch.object(plan, "changes", return_value=paths), \
                 patch.object(plan, "api", side_effect=evidence):
                return plan.safe_plan(env)

        self.assertEqual(((), False, True), check())
        paired = [path, "tests/bg-video/browser.mjs"]
        self.assertEqual(((), False, True), check(paths=paired))
        self.assertEqual(self.full, check(paths=paired, jobs=pr_jobs[:-1]))
        full_jobs = pr_jobs[:1] + [dict(j, run_id=46, head_sha=self.head, head_branch="feature")
                                   for j in self.pr_jobs()[1:]]
        self.assertEqual(((), False, True), check(paths=["shared.php"], jobs=full_jobs))
        for ci in ("ops/ci/quality_plan.py", ".github/workflows/quality.yml"):
            self.assertEqual(((), False, True), check(paths=[ci], jobs=full_jobs))
            self.assertEqual(self.full, check(paths=[ci], jobs=pr_jobs))
            self.assertEqual(self.full, check(paths=[ci], jobs=full_jobs, same=False))
        self.assertEqual(self.full, check(paths=["shared.php"]))
        # Tests, server files and guides don't ship page code. Their exact PR tree needs no second full run.
        core_jobs = [j for j in pr_jobs if not j["name"].startswith("wordpress-integration") or "(behaviour)" in j["name"]]
        nginx = ["ops/nginx/mirror.conf", "tests/test_nginx_generated_assets.py"]
        self.assertEqual(((), False, True), check(paths=nginx, jobs=core_jobs))
        self.assertEqual(self.full, check(paths=nginx, jobs=core_jobs, same=False))
        self.assertEqual(self.full, check(paths=nginx, jobs=[j for j in core_jobs if j["name"] != "check"]))
        guides = [".agents/skills/a/SKILL.md", ".claude/skills/a/references/b.md", "AGENTS.md", "config/ai-skills.json",
                  "docs/runbooks/roles.md"]
        self.assertEqual(((), False, True), check(paths=[*nginx, *guides], jobs=core_jobs))
        self.assertEqual(self.full, check(paths=guides, jobs=[j for j in core_jobs if j["name"] != "check"]))
        # Not every Markdown file is a guide: the editor sends some of them to the language model.
        for shipped in (".agents/skills/a/scripts/a.py", "wordpress/mu-plugins/hs-editor-ai/editor-team/voice.md"):
            self.assertFalse(plan.ships_no_page_code([shipped]), shipped)
        # A trimmed run is reused with all of its groups, and main rebuilds the same proof.
        about = ["wordpress/mu-plugins/hs-manacost-about/render.php"]
        trimmed = [j for j in full_jobs if "(card-library" not in j["name"]]
        with patch.object(plan, "unrelated", return_value=True):
            self.assertEqual(((), False, True), check(paths=about, jobs=trimmed))
            self.assertEqual(self.full, check(paths=about, jobs=trimmed[:-1]))
            self.assertEqual(self.full, check(paths=about, jobs=trimmed, same=False))
        for wrong in [dict(GROUP_BASE=self.head), dict(GROUP_TARGET="refs/heads/dev"),
                      dict(GITHUB_REF="refs/heads/feature"), dict(GITHUB_RUN_ATTEMPT="2")]:
            self.assertEqual(self.full, check(dict(group, **wrong)))
        self.assertEqual(self.full, check(same=False))
        self.assertEqual(self.full, check(latest=dict(pr, run_attempt=2)))
        self.assertEqual(self.full, check(paths=[path, "wordpress/mu-plugins/hs-bg-video/page.php"]))
        for job in pr_jobs:
            with self.subTest(missing=job["name"]):
                self.assertEqual(self.full, check(jobs=[j for j in pr_jobs if j is not job]))
        with patch.dict(pr_jobs[0], steps=pr_jobs[0]["steps"][:-1]):
            self.assertEqual(self.full, check())

        # A compact queue receipt alone never proves coverage on main.
        compact = [j for j in self.jobs if not j["name"].startswith("wordpress-integration")]
        compact[0]["steps"] = [step("Select suites and check prior coverage"), step("Confirm verified PR coverage"),
                                     step("Recheck release controls")]
        compact.append(dict(self.jobs[-1], name="wordpress-integration (${{ matrix.suite }})",
                            conclusion="skipped", steps=[]))
        docs = [dict(j, run_id=46, head_sha=self.head, head_branch="feature") for j in compact]
        docs[0] = pr_jobs[0].copy()
        for job in docs[1:]:
            if job["name"] != "quality-ready":
                job.update(conclusion="skipped", steps=[])
        self.assertEqual(((), False, True), check(paths=["docs/guide.md"], jobs=docs))
        self.assertEqual(self.full, check(jobs=docs))
        for job in compact:
            if job["name"] == "check":
                job.update(conclusion="skipped", steps=[])
            if job["name"] == "code-quality":
                job["steps"] = [step("Audit locked PHP dependencies")]
        self.results = {"total_count": len(compact), "jobs": compact}
        self.assertEqual(((), False, True), check(self.env))
        self.assertEqual(((), False, True), check(self.env, paths=paired))
        ci = [".github/workflows/quality.yml"]
        self.assertEqual(((), False, True), check(self.env, paths=ci, jobs=full_jobs))
        with patch.object(plan, "unrelated", return_value=True):
            self.assertEqual(((), False, True), check(self.env, paths=about, jobs=trimmed))
            self.assertEqual(self.full, check(self.env, paths=about, jobs=trimmed[:-1]))
        with patch.dict(compact[0], steps=compact[0]["steps"][:-1]):
            self.assertEqual(self.full, check(self.env, paths=ci, jobs=full_jobs))

        # Without a queue run main accepts the PR run on the same terms, except for CI changes.
        def main(paths=(path,), same=True, jobs=None):
            absent = {"total_count": 0, "workflow_runs": []}
            jobs = pr_jobs if jobs is None else jobs
            runs = {"total_count": 1, "workflow_runs": [pr]}
            evidence = {"event=merge_group": absent, "event=pull_request": runs,
                        "/attempts/1/jobs": {"total_count": len(jobs), "jobs": jobs}, "/runs/46": pr}
            raw = "".join(f":100644 100644 1234567 abcdef0 M\0{file}\0" for file in paths)
            with patch.object(plan, "git", side_effect=lambda *a: raw if "--raw" in a else self.sha), \
                 patch.object(plan, "parents", return_value=(self.base, self.head, same)), \
                 patch.object(plan, "changes", return_value=paths), \
                 patch.object(plan, "api", side_effect=lambda e: next(v for k, v in evidence.items() if k in e)):
                return plan.safe_plan(self.env)

        self.assertEqual(((), False, True), main())
        self.assertEqual(((), False, True), main(paths=["shared.php"], jobs=full_jobs))
        self.assertEqual(self.full, main(same=False))
        self.assertEqual(self.full, main(jobs=pr_jobs[:-1]))
        self.assertEqual(self.full, main(paths=ci, jobs=full_jobs))
        self.assertEqual(self.full, check(self.env, jobs=pr_jobs[:-1]))
        self.assertEqual(self.full, check(self.env, same=False))
        with patch.dict(compact[0], steps=compact[0]["steps"][:1]):
            self.assertEqual(self.full, check(self.env))

    def test_queue_rechecks_failed_pr_batches_and_main_requires_their_success(self):
        group = dict(self.env, GITHUB_EVENT_NAME="merge_group", GROUP_BASE=self.base,
                     GROUP_TARGET="refs/heads/main", GITHUB_REF="refs/heads/" + self.run["head_branch"])
        pr = dict(self.run, id=46, event="pull_request", head_sha=self.head, head_branch="feature", run_attempt=2)
        jobs = [dict(j, run_id=46, head_sha=self.head, head_branch="feature", run_attempt=2) for j in self.pr_jobs()]
        def step(name):
            return dict(name=name, status="completed", conclusion="success")

        jobs[0].update(name=f"plan ({self.base})", steps=jobs[0]["steps"] + [step("Confirm exact PR tree for main")])
        failed = {"wordpress-integration (matchups)", "quality-ready"}
        original = [dict(j, run_attempt=1, conclusion="failure" if j["name"] in failed else j["conclusion"])
                    for j in jobs]
        queue = [j.copy() for j in self.jobs if not j["name"].startswith("wordpress-integration")
                 or j["name"] in failed]
        queue[0]["steps"] = queue[0]["steps"] + [step("Confirm verified PR coverage"), step("Recheck release controls")]
        for job in queue:
            if job["name"] == "check":
                job.update(conclusion="skipped", steps=[])
            if job["name"] == "code-quality":
                job["steps"] = [step("Audit locked PHP dependencies")]

        def check(env=group, latest=pr):
            responses = [dict(total_count=1, workflow_runs=[pr]), dict(total_count=len(jobs), jobs=jobs),
                         dict(total_count=len(original), jobs=original), latest]
            if env is self.env:
                responses = [self.listing, dict(total_count=len(queue), jobs=queue), *responses, self.latest]
            with patch.object(plan, "git", return_value=self.sha), \
                 patch.object(plan, "parents", return_value=(self.base, self.head, True)), \
                 patch.object(plan, "changes", return_value=["shared.php"]), \
                 patch.object(plan, "api", side_effect=responses):
                return plan.safe_plan(env)

        self.assertEqual((("matchups",), False, True), check())
        self.assertEqual(((), False, True), check(self.env))
        self.assertEqual(self.full, check(latest=dict(pr, run_attempt=3)))
        with patch.dict(queue[-1], conclusion="skipped"):
            self.assertEqual(self.full, check(self.env))
        for job, wrong in [(original[0], {"conclusion": "failure"}), (original[-1], {"run_attempt": 2}),
                           (jobs[-1], {"run_attempt": 1}), (jobs[-1], {"steps": []})]:
            with self.subTest(wrong=wrong), patch.dict(job, wrong):
                self.assertEqual(self.full, check())
        paired = next(j for j in original if j["name"] == "wordpress-integration (site-header)")
        with patch.dict(paired, conclusion="failure"):
            self.assertEqual({"matchups", "site-header", *plan.GROUPS["site-header"]}, set(check()[0]))
            self.assertEqual(self.full, check(self.env))

    @patch.dict(os.environ, {"PATH": os.defpath, "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": os.devnull}, clear=True)
    def test_one_intervening_merge_rechecks_both_changes_and_main_rebuilds_the_proof(self):
        video = "wordpress/mu-plugins/hs-bg-video/video.css"
        viewer = "wordpress/mu-plugins/hs-expansions/patches.js"
        meta = "wordpress/mu-plugins/hs-meta/meta.css"
        common = {"behaviour", "visual-1", "visual-2"}
        video_suites = common | {"bg-video"}
        meta_suites = common | {"archetypes", "meta", "matchups", "site-header"}

        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)

            def git(*args):
                return subprocess.check_output(["git", "-C", directory, *args], text=True).strip()

            git("init", "-q")
            git("config", "user.name", "CI")
            git("config", "user.email", "ci@example.invalid")
            for path in (video, viewer, meta, "docs/page.md", plan.TILE_STYLE, "ops/ci/tools.py",
                         "wordpress/mu-plugins/hs-matchups/matchups.js", "config/change-impact-map.json"):
                file = root / path
                file.parent.mkdir(parents=True, exist_ok=True)
                file.write_bytes((plan.ROOT / path).read_bytes() if path.startswith("config/") else b"initial\n")
            git("add", ".")
            git("commit", "-qm", "base")
            old = git("rev-parse", "HEAD")
            (root / meta).write_text("new meta\n")
            git("commit", "-qam", "current PR")
            head = git("rev-parse", "HEAD")

            def check(env, checkout=root):
                def api(endpoint):
                    self.assertIn(endpoint, responses)
                    return responses[endpoint]

                with patch.object(plan, "ROOT", checkout), patch.object(plan, "api", side_effect=api):
                    return plan.safe_plan(env)

            for previous, expected in [(video, video_suites | meta_suites), ("docs/new.md", meta_suites),
                                       (viewer, meta_suites | {"expansions"}),
                                       ("docs/link.md", None), ("wordpress/mu-plugins/hs-bg-video/video.js", None),
                                       (plan.TILE_STYLE, None), ("ops/ci/tools.py", None),
                                       ("wordpress/mu-plugins/hs-matchups/matchups.js", None)]:
                git("checkout", "-q", "--detach", old)
                if previous == "docs/link.md":
                    (root / previous).symlink_to("page.md")
                else:
                    (root / previous).write_text("previous task\n")
                git("add", "--", previous)
                git("commit", "-qam", "previous PR")
                prior = git("rev-parse", "HEAD")
                git("checkout", "-q", "--detach", old)
                git("merge", "-q", "--no-ff", prior, "-m", "previous merge")
                base = git("rev-parse", "HEAD")
                git("merge", "-q", "--no-ff", head, "-m", "combined")
                sha = git("rev-parse", "HEAD")
                push = dict(self.env, BEFORE=base, GITHUB_SHA=sha)
                group = dict(push, GITHUB_EVENT_NAME="merge_group", GROUP_BASE=base, GROUP_TARGET="refs/heads/main",
                             GITHUB_REF=f"refs/heads/gh-readonly-queue/main/pr-4-{base}")
                responses = {}
                prior_suites = {video: video_suites, viewer: common | {"expansions"}}.get(previous, set())
                prior_jobs = self.proof(responses, 1, "pull_request", prior, old, prior_suites)
                previous_jobs = self.proof(responses, 2, "merge_group", base, old, set() if expected else plan.SUITES)
                current_jobs = self.proof(responses, 3, "pull_request", head, old, meta_suites)
                queue_jobs = self.proof(responses, 4, "merge_group", sha, base, expected or meta_suites)
                if not expected:
                    self.assertEqual(self.full, check(group), previous)
                    self.assertEqual(self.full, check(push), previous)
                    continue
                suites, exact, reuse = check(group)
                self.assertEqual((expected, False, False), (set(suites), exact, reuse))
                self.assertEqual(((), False, True), check(push))
                if previous == video:
                    git("branch", "candidate", sha)
                    with tempfile.TemporaryDirectory() as clone:
                        git("clone", "-q", "--no-local", "--depth=3", "-b", "candidate", directory, clone)
                        self.assertEqual((suites, False, False), check(group, Path(clone)))
                        self.assertEqual(((), False, True), check(push, Path(clone)))
                for jobs in (prior_jobs, previous_jobs, current_jobs, queue_jobs):
                    with patch.dict(jobs[0], steps=jobs[0]["steps"][:-1]):
                        if jobs is not queue_jobs:
                            self.assertEqual(self.full, check(group))
                        self.assertEqual(self.full, check(push))
                with patch.dict(queue_jobs[-1], conclusion="skipped"):
                    self.assertEqual(self.full, check(push))
                for endpoint, latest in responses.items():
                    if endpoint.endswith(("/runs/2", "/runs/3")):
                        with patch.dict(latest, run_attempt=2):
                            self.assertEqual(self.full, check(group))
                            self.assertEqual(self.full, check(push))
                self.assertEqual(self.full, check(dict(group, GITHUB_RUN_ATTEMPT="2")))
                self.proof(responses, 2, "merge_group", base, old, plan.SUITES)
                self.assertEqual((suites, False, False), check(group))
                self.assertEqual(((), False, True), check(push))
                (root / meta).write_text("unreviewed resolution\n")
                git("commit", "-qam", "combined", "--amend")
                self.assertEqual(self.full, check(dict(group, GITHUB_SHA=git("rev-parse", "HEAD"))))

    @patch.dict(os.environ, {"PATH": os.defpath, "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": os.devnull}, clear=True)
    def test_main_fetches_changed_files_of_a_sparse_checkout_on_demand(self):
        about, card = "wordpress/mu-plugins/hs-manacost-about/render.php", "wordpress/mu-plugins/hs-expansions/patches/36.6.json"
        trimmed = tuple(s for s in plan.SUITES if s not in plan.LIBRARY)
        with tempfile.TemporaryDirectory() as directory:
            origin = Path(directory, "origin")

            def git(*args, repo=origin):
                return subprocess.check_output(["git", "-C", repo, *args], text=True).strip()

            origin.mkdir()
            git("init", "-qb", "main")
            for name, value in [("user.name", "CI"), ("user.email", "ci@example.invalid"),
                                ("uploadpack.allowFilter", "true"), ("uploadpack.allowAnySHA1InWant", "true")]:
                git("config", name, value)
            for path in ("config/change-impact-map.json", "docs/page.md", about, card):
                (origin / path).parent.mkdir(parents=True, exist_ok=True)
                (origin / path).write_bytes(
                    (plan.ROOT / path).read_bytes() if path.startswith("config/") else b'{"name":"Old"}\n')
            git("add", ".")
            git("commit", "-qm", "base")
            base = git("rev-parse", "HEAD")
            for path, text, suites, reads in [("docs/page.md", "New\n", (), False), (about, "small fix\n", trimmed, True),
                                              (card, '{"name":"New"}\n', plan.PATCH_SUITES, True),
                                              ("unknown", "x\n", plan.SUITES, False)]:
                git("checkout", "-qB", "change", base)
                (origin / path).write_text(text)
                git("add", ".")
                git("commit", "-qm", "change")
                head = git("rev-parse", "HEAD")
                git("checkout", "-qB", "merge", base)
                git("merge", "-q", "--no-ff", "-m", "merge", head)
                sha = git("rev-parse", "HEAD")
                queue = f"repos/{self.env['GITHUB_REPOSITORY']}/actions/workflows/quality.yml/runs?event=merge_group"
                responses = {f"{queue}&head_sha={sha}&per_page=1": {"total_count": 0, "workflow_runs": []}}
                self.proof(responses, 46, "pull_request", head, base, suites)
                for kind in ("full", "sparse", "offline"):
                    clone = Path(directory, kind)
                    subprocess.run(["rm", "-rf", clone], check=True)
                    options = [] if kind == "full" else ["--filter=blob:none", "--sparse"]
                    git("clone", "-q", "--depth=3", "--no-checkout", *options, f"file://{origin}", str(clone), repo=directory)
                    if options:
                        git("sparse-checkout", "set", "config", repo=clone)
                    git("checkout", "-q", "merge", repo=clone)
                    if kind == "offline":
                        git("remote", "set-url", "origin", f"file://{directory}/gone", repo=clone)
                    with self.subTest(path=path, kind=kind), patch.object(plan, "ROOT", clone), \
                         patch.object(plan, "api", side_effect=responses.__getitem__):
                        self.assertEqual(self.full if reads and kind == "offline" else ((), False, True),
                                         plan.safe_plan(dict(self.env, BEFORE=base, GITHUB_SHA=sha)))

    def test_exact_merge_group_covers_all_suites_even_when_pr_tree_differs(self):
        for same_tree in (True, False):
            self.assertEqual(((), False, True), self.push(same_tree))

    def test_only_absent_group_evidence_allows_normal_pr_reuse(self):
        self.listing = {"total_count": 0, "workflow_runs": []}
        self.paths = ["wordpress/mu-plugins/hs-bg-video/view.php"]
        remaining = tuple(s for s in plan.SUITES if s not in {"behaviour", "bg-video", "visual-1", "visual-2"})
        self.assertEqual((remaining, False, True), self.push())
        self.assertEqual(self.full, self.push(same_tree=False))

    def test_push_must_be_first_attempt_on_main_and_ci_requires_queue_evidence(self):
        for env in [{"GITHUB_REF": "refs/heads/other"}, {"BEFORE": self.head},
                    {"GITHUB_SHA": self.head}, {"GITHUB_RUN_ATTEMPT": "2"}, {"GITHUB_RUN_ATTEMPT": ""}]:
            with self.subTest(env=env):
                self.assertEqual(self.full, self.push(**env))
        for path in [".github/workflows/quality.yml", ".github/actions/action.yml", "ops/ci/quality_plan.py"]:
            self.paths = ["docs/guide.md", path]
            self.assertEqual(((), False, True), self.push())
            with patch.dict(self.listing, total_count=0, workflow_runs=[]):
                self.assertEqual(self.full, self.push())

    def test_wrong_or_stale_run_cannot_fall_back_to_green_pr(self):
        for wrong in [
            {"name": "Other"}, {"path": ".github/workflows/other.yml"}, {"workflow_id": 42},
            {"event": "pull_request"}, {"head_sha": self.head}, {"head_branch": "main"},
            {"head_branch": f"gh-readonly-queue/main/pr-699-{self.head}"},
            {"head_branch": f"gh-readonly-queue/other/pr-699-{self.base}"},
            {"repository": {"full_name": "other/repo"}}, {"head_repository": {"full_name": "fork/repo"}},
            {"status": "in_progress"}, {"conclusion": "failure"}, {"run_attempt": 2}, {"run_attempt": True},
            {"created_at": "2024-01-01T00:00:00Z", "updated_at": "2024-01-01T00:10:00Z"},
            {"updated_at": "not a date"}, {"updated_at": "2099-12-31T23:59:59Z"},
        ]:
            with self.subTest(wrong=wrong), patch.dict(self.run, wrong), patch.dict(self.latest, wrong):
                self.assertEqual(self.full, self.push())

    def test_incomplete_ambiguous_or_changing_evidence_runs_everything(self):
        for payload, wrong in [
            (self.listing, {"total_count": 2}), (self.listing, {"workflow_runs": []}),
            (self.results, {"total_count": 100}), (self.results, {"jobs": self.jobs[:-1], "total_count": len(self.jobs) - 1}),
            (self.results, {"jobs": [*self.jobs, self.jobs[0]], "total_count": len(self.jobs) + 1}),
            (self.results, {"total_count": float(len(self.jobs))}), (self.latest, {"run_attempt": True}),
            (self.latest, {"id": 46}), (self.latest, {"run_attempt": 2}),
            (self.latest, {"status": "queued"}), (self.latest, {"head_sha": self.head}),
        ]:
            with self.subTest(keys=wrong.keys()), patch.dict(payload, wrong):
                self.assertEqual(self.full, self.push())
        for payload in [self.listing, self.run, self.latest, self.results, self.jobs[0]]:
            with patch.dict(payload, clear=True):
                self.assertEqual(self.full, self.push())
        with patch.object(self, "api", side_effect=subprocess.TimeoutExpired("gh", 12)):
            self.assertEqual(self.full, self.push())

    def test_each_job_belongs_to_the_same_attempt_and_ran_its_check(self):
        job = self.jobs[-1]
        # The halves of one suite have the same steps.
        other = next(j for j in reversed(self.jobs) if j["steps"] != job["steps"])
        for wrong in [{"run_id": 46}, {"run_id": 45.0}, {"run_attempt": 2}, {"head_sha": self.head}, {"head_branch": "main"},
                      {"workflow_name": "Other"}, {"id": self.jobs[0]["id"]}, {"status": "queued"},
                      {"name": other["name"]}, {"steps": other["steps"]}]:
            with self.subTest(wrong=wrong), patch.dict(job, wrong):
                self.assertEqual(self.full, self.push())
        for job in self.jobs:
            if job["name"] in ("mutation", "npm-advisories", "reader-pr"):
                continue
            for wrong in [{"name": "unknown"}, {"conclusion": "skipped"}, {"steps": []},
                          {"steps": [dict(s, conclusion="skipped") for s in job["steps"]]}]:
                with self.subTest(job=job["name"], keys=wrong.keys()), patch.dict(job, wrong):
                    self.assertEqual(self.full, self.push())

    def test_skipped_or_duplicated_required_step_cannot_hide_behind_successful_job(self):
        for job in self.jobs:
            for step in job["steps"]:
                if step["name"].startswith("Install "):
                    continue
                with self.subTest(job=job["name"], step=step["name"]):
                    with patch.dict(step, status="in_progress"):
                        self.assertEqual(self.full, self.push())
                    with patch.dict(job, steps=[*job["steps"], step]):
                        self.assertEqual(self.full, self.push())
