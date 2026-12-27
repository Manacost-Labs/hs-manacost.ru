"""Exercise WordPress component checks in a small, isolated Git repository."""

import json
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class ArchitectureTests(unittest.TestCase):
    def setUp(self):
        work = tempfile.TemporaryDirectory()
        self.addCleanup(work.cleanup)
        self.root = Path(work.name)
        self.env = {k: v for k, v in os.environ.items() if not k.startswith(("GIT_", "MAKE"))}
        for folder in ("ops/code-quality", "ops/contracts"):
            shutil.copytree(ROOT / folder, self.root / folder)
        self.write("config/wordpress-plugins.json", json.dumps({"plugins": [
            {"slug": "one", "status": "active", "origin": "custom"},
            {"slug": "two", "status": "active", "origin": "legacy"},
            {"slug": "other", "status": "active", "origin": "commercial"},
        ]}))
        self.write("wordpress/mu-plugins/one.php", "<?php\n")
        for slug in ("one", "two", "other"):
            self.write(f"wordpress/plugins/{slug}/main.php", "<?php\n")
        self.git("init", "-q")

    def git(self, *args):
        subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@example.org", *args],
                       cwd=self.root, env=self.env, check=True, capture_output=True)

    def commit(self):
        self.git("add", ".")
        self.git("commit", "-qm", "reference")

    def write(self, name, source):
        path = self.root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(source)
        return path

    def check(self, script, expected):
        result = subprocess.run(["python3", "-B", "ops/code-quality/" + script, "--base", "HEAD"],
                                env=self.env, cwd=self.root, text=True, capture_output=True, timeout=30)
        self.assertEqual(expected, result.returncode, result.stdout + result.stderr)
        return result.stdout + result.stderr

    def test_only_project_plugins_can_introduce_diagnostics_and_old_ones_cannot_multiply(self):
        # Both tools report real source locations. No Composer installation needed here.
        for tool in ("phpstan", "phpcs"):
            self.write("vendor/bin/" + tool, r'''#!/usr/bin/env python3
import json, pathlib, sys
stan = sys.argv[0].endswith('phpstan')
files = {}
for path in map(pathlib.Path, sys.argv[1:]):
    if path.suffix != '.php':
        continue
    findings = []
    for line, text in enumerate(path.read_text().splitlines(), 1):
        if "CRASH" in text:
            print(json.dumps({"files": {}, "totals": {}, "errors": ["memory exhausted"]}))
            sys.exit(1)
        if ("UNUSED" if stan else "UNSAFE") in text:
            findings.append({"message":"diagnostic", "line":line,
              **({"identifier":"method.unused"} if stan else {"source":"WordPress.Security.Example", "type":"ERROR"})})
    files[str(path)] = {"messages": findings, "errors": len(findings), "warnings": 0}
count = sum(item["errors"] for item in files.values())
totals = {"errors": 0, "file_errors": count} if stan else {"errors": count, "warnings": 0, "fixable": 0}
print(json.dumps({"files": files, "totals": totals, "errors": []}))
sys.exit(int(any(row["messages"] for row in files.values())))
''').chmod(0o755)
        def run(code):
            return self.check("check-plugins.py", code)

        existing = "wordpress/plugins/one/main.php"
        self.write(existing, "<?php\n// UNUSED\n")
        self.commit()
        for folder in ("other", "one/vendor", "two/test-fixtures", "two/tests", "two/node_modules"):
            self.write(f"wordpress/plugins/{folder}/skip.php", "<?php\n// CRASH\n")
        self.write(existing, "<?php\n\n// UNUSED\n")
        run(0)
        self.write(existing, "<?php\n\n// UNUSED\n// UNUSED\n")
        self.assertIn("method.unused", run(1))
        self.write(existing, "<?php\n")
        self.write("wordpress/plugins/two/new.php", "<?php\n// UNUSED\n// UNSAFE\n")
        output = run(1)
        for key in ("method.unused", "WordPress.Security.Example", "two/new.php"):
            self.assertIn(key, output)
        self.write("wordpress/plugins/two/new.php", "<?php\n// CRASH\n")
        self.assertIn("memory exhausted", run(2))
        self.write("wordpress/plugins/two/new.php", "<?php\n" + "// comment\n" * 500)
        self.assertIn("new PHP file", run(1))

    def test_interrupted_structure_check_cannot_certify_a_plugin(self):
        self.commit()
        self.write("wordpress/plugins/one/main.php", "<?php\n// Changed\n")
        for signal_name in ("TERM", "KILL"):
            with self.subTest(signal_name=signal_name):
                self.write("ops/code-quality/check-php-structure.py",
                           f"#!/bin/sh\nkill -{signal_name} $$\n").chmod(0o755)
                self.assertIn("analysis incomplete", self.check("check-plugins.py", 2))

    def test_incomplete_json_reports_do_not_certify_an_empty_diff(self):
        source = "wordpress/plugins/one/main.php"
        self.commit()
        self.write(source, "<?php\n// Changed, but still legal PHP.\n")
        clean = {"phpstan": {"errors": 0, "file_errors": 0}, "phpcs": {"errors": 0, "warnings": 0, "fixable": 0}}
        no_findings = {"errors": 0, "warnings": 0, "messages": []}

        def install(tool, totals, files=None, error_field=None):
            if files is None:
                files = {source: no_findings} if tool == "phpcs" else {}
            if error_field is None:
                error_field = {"errors": []} if tool == "phpstan" else {}
            report = {"totals": totals, "files": files, **error_field}
            self.write("vendor/bin/" + tool, f"#!/usr/bin/env python3\nprint({json.dumps(report)!r})\n").chmod(0o755)

        for tool, totals in clean.items():
            install(tool, totals)
        self.check("check-plugins.py", 0)
        for field in ({}, {"errors": None}, {"errors": False}, {"errors": {}}, {"errors": ""}):
            with self.subTest(phpstan=field):
                install("phpstan", clean["phpstan"], error_field=field)
                self.assertIn("analysis incomplete", self.check("check-plugins.py", 2))
        install("phpstan", clean["phpstan"])
        for tool, totals in clean.items():
            for field in totals:
                for value in (1, False):
                    with self.subTest(tool=tool, field=field, value=value):
                        install(tool, {**totals, field: value})
                        self.assertIn("analysis incomplete", self.check("check-plugins.py", 2))
            install(tool, totals, {source: {"errors": 1, "warnings": 0, "messages": []}})
            self.assertIn("analysis incomplete", self.check("check-plugins.py", 2))
            install(tool, totals)

        # PHPCS lists even files without diagnostics. A missing file on either
        # side can leave all counters correct and still conceal a regression.
        extra = "wordpress/plugins/one/extra.php"
        self.write(extra, "<?php\n")
        for paths in ([], [source], [source, extra], [source, "other.php"]):
            with self.subTest(paths=paths):
                install("phpcs", clean["phpcs"], dict.fromkeys(paths, no_findings))
                self.assertIn("PHPCS file list", self.check("check-plugins.py", 2))
        self.commit()
        self.write(extra, "<?php\n// Changed again.\n")
        for paths, result in (([source, extra], 0), ([source], 2), ([source, "other.php"], 2)):
            with self.subTest(paths=paths, result=result):
                install("phpcs", clean["phpcs"], dict.fromkeys(paths, no_findings))
                self.check("check-plugins.py", result)

    # Explicitly selected by quality-changed. Ordinary test discovery has no PHPStan memory reservation.
    def check_installed_analyzers(self):
        """Real tools must compare the old tree and detect unused methods, unsafe output and wrong types."""
        source = "wordpress/plugins/two/main.php"
        self.write(source, "<?php\necho $_GET['old'];\n")
        self.commit()
        (self.root / "vendor").symlink_to(ROOT / "vendor", target_is_directory=True)
        shutil.copy(ROOT / "phpcs-strict.xml.dist", self.root)
        self.write("wordpress/plugins/two/render.php", "<?php\ntrait Renderer {\n"
                   "    public function label(): string { return []; }\n}\n")
        self.write(source, "<?php\necho $_GET['old'];\necho $_GET['new'];\n"
                           "class Example { use Renderer; private function orphan() {} }\n")
        output = self.check("check-plugins.py", 1)
        self.assertIn("two/main.php:3: WordPress.Security.EscapeOutput", output)
        self.assertNotIn("two/main.php:2: WordPress.Security", output)
        self.assertIn("method.unused", output)
        self.assertIn("two/render.php:3: return.type", output)

    @unittest.skipUnless((ROOT / "vendor/autoload.php").exists(), "requires Composer parser")
    def test_duplicates_follow_occurrences_across_moves_but_ignore_vendored_or_existing_copies(self):
        (self.root / "vendor").symlink_to(ROOT / "vendor", target_is_directory=True)
        for suffix in ("php", "js"):
            with self.subTest(suffix=suffix):
                sample = "\n".join(f"render_card_heading({i}, 'regular');" for i in range(24))
                if suffix == "php":
                    sample = "<?php\n" + sample
                # A pre-existing pair can move unchanged.
                first = self.write("wordpress/mu-plugins/one/shared." + suffix, sample)
                self.write("wordpress/plugins/two/render." + suffix, sample)
                self.commit()
                first.rename(first.with_name("moved." + suffix))
                self.write("wordpress/plugins/other/copy." + suffix, sample)
                self.write("wordpress/plugins/one/vendor/skip." + suffix, sample)
                self.check("check-architecture.py", 0)
                copy = self.write("wordpress/plugins/one/more." + suffix, sample.replace("\n", "\n  "))
                report = self.check("check-architecture.py", 1)
                self.assertIn("duplicate", report)
                self.assertIn("more." + suffix, report)
                copy.unlink()

    @unittest.skipUnless((ROOT / "vendor/autoload.php").exists(), "requires Composer parser")
    def test_unqualified_functions_prefer_the_namespace_and_fall_back_to_global(self):
        (self.root / "vendor").symlink_to(ROOT / "vendor", target_is_directory=True)
        self.commit()
        self.write("wordpress/mu-plugins/one.php", "<?php namespace Tools; function one() { two(); }")
        for namespace in ("namespace Tools;", ""):
            with self.subTest(namespace=namespace):
                self.write("wordpress/mu-plugins/two.php", "<?php " + namespace + " function two() { \\Tools\\one(); }")
                self.assertIn("cycle", self.check("check-architecture.py", 1))
        # A local declaration shadows the global function without creating an edge to it.
        self.write("wordpress/mu-plugins/one/functions.php", "<?php namespace Tools; function two() {}")
        self.check("check-architecture.py", 0)

    @unittest.skipUnless((ROOT / "vendor/autoload.php").exists(), "requires Composer parser")
    def test_types_mentioning_another_component_also_count_as_dependencies(self):
        (self.root / "vendor").symlink_to(ROOT / "vendor", target_is_directory=True)
        self.write("wordpress/mu-plugins/one.php", "<?php namespace Tools; class Card { use \\Render; }")
        self.commit()
        for declaration in ("function draw(?Item $card) {}", "function read(): Item|false {}",
                            "private Item&Countable $card;"):
            with self.subTest(declaration=declaration):
                self.write("wordpress/mu-plugins/two.php", "<?php use Tools\\Card as Item; trait Render { "
                           + declaration + " }")
                self.assertIn("class:tools\\card", self.check("check-architecture.py", 1))

    @unittest.skipUnless((ROOT / "vendor/autoload.php").exists(), "requires Composer parser")
    def test_imports_traits_and_global_functions_cannot_close_a_cycle(self):
        (self.root / "vendor").symlink_to(ROOT / "vendor", target_is_directory=True)
        self.write("wordpress/mu-plugins/one.php", """<?php
            namespace Tools;
            use Other\\Page as Section;
            class Cards { public function data() { Section::head(); } }
            function costs() {}
        """)
        self.write("wordpress/mu-plugins/two/page.php", """<?php
            namespace Other;
            class Page { use \\Render; }
        """)
        path = "wordpress/plugins/two/main.php"
        self.write(path, "<?php trait Render { public static function head() {} }")
        self.commit()
        self.write("wordpress/mu-plugins/one/init.php", "<?php new Tools\\Cards();")
        self.write(path, "<?php trait Render { public static function head() { echo 'Tools\\Cards'; } }")
        self.check("check-architecture.py", 0)
        for call in ("new \\Tools\\Cards()", "\\Tools\\costs()"):
            self.write(path, "<?php trait Render { public static function head() { " + call + "; } }")
            report = self.check("check-architecture.py", 1)
            for name in ("cycle", "mu/one", "mu/two", "plugins/two"):
                self.assertIn(name, report)
        # A remaining cycle cannot pass just because an unrelated line changed.
        self.commit()
        self.write(path, "<?php trait Render { public static function head() { \\Tools\\costs(); return; } }")
        self.assertIn("cycle", self.check("check-architecture.py", 1))
        self.write(path, "<?php trait Render { public static function head() {} }")
        self.check("check-architecture.py", 0)
