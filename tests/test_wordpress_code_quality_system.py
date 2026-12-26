import json
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SKILLS = ROOT / ".agents/skills"


class WordPressCodeQualitySystemTests(unittest.TestCase):
    def test_composer_tools_are_pinned_and_scoped_to_first_party_code(self) -> None:
        composer = json.loads((ROOT / "composer.json").read_text(encoding="utf-8"))
        required = composer["require-dev"]
        self.assertEqual("3.4.1", required["wp-coding-standards/wpcs"])
        self.assertEqual(
            "2.1.8", required["phpcompatibility/phpcompatibility-wp"]
        )
        self.assertEqual("2.0.3", required["szepeviktor/phpstan-wordpress"])
        self.assertTrue((ROOT / "composer.lock").is_file())

        phpcs = (ROOT / "phpcs.xml.dist").read_text(encoding="utf-8")
        compatibility = (ROOT / "phpcompat.xml.dist").read_text(encoding="utf-8")
        phpstan = (ROOT / "phpstan.neon.dist").read_text(encoding="utf-8")
        for configuration in (phpcs, compatibility, phpstan):
            self.assertIn("wordpress/mu-plugins", configuration)
            self.assertNotIn("wordpress/themes/Newspaper_new", configuration)
            self.assertNotIn("wordpress/plugins", configuration)

    def test_phpcs_scans_source_in_an_artifacts_checkout(self) -> None:
        phpcs = ROOT / "vendor/bin/phpcs"
        if not phpcs.is_file():
            self.skipTest("PHPCS requires composer install")
        with tempfile.TemporaryDirectory() as tmp:
            plugins = Path(tmp) / ".artifacts" / "worktree" / "wordpress" / "mu-plugins"
            generated = plugins / ".artifacts" / "generated.php"
            source = plugins / "owned.php"
            generated.parent.mkdir(parents=True)
            for path in (source, generated):
                path.write_text("<?php\n", encoding="utf-8")
            for standard in ("phpcs.xml.dist", "phpcompat.xml.dist"):
                for entry in (source, plugins):
                    with self.subTest(standard=standard, entry=entry.name):
                        result = subprocess.run(
                            [phpcs, "--standard=" + standard,
                             "--report=json", "-q", entry],
                            cwd=ROOT, capture_output=True, text=True, timeout=15, check=False,
                        )
                        files = json.loads(result.stdout)["files"]
                        self.assertEqual(["owned.php"], [Path(path).name for path in files])

    def test_quality_gate_and_ci_install_locked_dependencies(self) -> None:
        makefile = (ROOT / "Makefile").read_text(encoding="utf-8")
        workflow = (ROOT / ".github/workflows/quality.yml").read_text(
            encoding="utf-8"
        )
        self.assertIn("code-quality:", makefile)
        self.assertIn("composer validate --strict", makefile)
        self.assertIn("composer install --no-interaction --prefer-dist", workflow)
        self.assertIn("make code-quality", workflow)

        quality_runner = (ROOT / "ops/code-quality/run.sh").read_text(
            encoding="utf-8"
        )
        self.assertIn("phpcs-strict.xml.dist", quality_runner)
        self.assertIn("--level=7", quality_runner)
        self.assertIn("check-baseline-ratchet.py", quality_runner)
        self.assertIn("check-php-structure.py", quality_runner)

    def test_both_halves_of_the_quality_gate_run_everything_the_whole_does(self) -> None:
        # Every tool only writes down how it was called.
        stub = '#!/bin/sh\necho "$(basename "$0") $*" >>"$CALLS"\n[ "$FAIL" != "$(basename "$0")" ]\n'
        tools = ("vendor/bin/phpcs", "vendor/bin/phpstan", "ops/code-quality/check-baseline-ratchet.py",
                 "ops/code-quality/check-php-structure.py", "ops/code-quality/check-plugins.py",
                 "ops/code-quality/check-architecture.py")
        with tempfile.TemporaryDirectory() as temporary_directory:
            root = Path(temporary_directory)
            changed = root / "wordpress/mu-plugins/changed.php"
            for path in (*tools, "ops/code-quality/run.sh", "wordpress/mu-plugins/changed.php"):
                (root / path).parent.mkdir(parents=True, exist_ok=True)
            for path in tools:
                (root / path).write_text(stub, encoding="utf-8")
                (root / path).chmod(0o755)
            shutil.copy(ROOT / "ops/code-quality/run.sh", root / "ops/code-quality/run.sh")
            changed.write_text("<?php\n", encoding="utf-8")
            for command in (["init", "-q"], ["add", "."], ["commit", "-qm", "base"]):
                subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@t", *command], cwd=root, check=True)
            changed.write_text("<?php\necho 1;\n", encoding="utf-8")

            def run(*half: str, fail: str = "", base: str = "HEAD", hosted: bool = True) -> tuple[int, list[str]]:
                calls = root / "calls"
                calls.write_text("", encoding="utf-8")
                result = subprocess.run(
                    ["ops/code-quality/run.sh", *half], cwd=root, capture_output=True, text=True, timeout=30, check=False,
                    env={**os.environ, "GITHUB_ACTIONS": "true" if hosted else "", "CODE_QUALITY_BASE": base,
                         "CALLS": str(calls), "FAIL": fail})
                return result.returncode, calls.read_text(encoding="utf-8").splitlines()

            _, whole = run()
            self.assertEqual(["check-baseline-ratchet.py", "phpcs", "phpcs", "phpcs", "phpstan", "check-php-structure.py",
                              "check-plugins.py", "check-architecture.py", "phpstan"], [call.split()[0] for call in whole])
            self.assertEqual((0, whole[:-1]), run("changed"))
            self.assertEqual((0, whole[-1:]), run("full"))
            self.assertNotIn("--memory-limit", " ".join(whole))
            for name in dict.fromkeys(call.split()[0] for call in whole):
                self.assertNotEqual(0, run("changed", fail=name)[0], name)
            self.assertNotEqual(0, run("full", fail="phpstan")[0])
            self.assertNotEqual(0, run("changed", base="0" * 40)[0])
            self.assertEqual((2, []), run("fast"))

            # A local cold start may split setup into a separate process, but
            # the unfiltered pass and its exit status must always be retained.
            cold_status, cold = run("full", hosted=False)
            self.assertEqual(0, cold_status)
            self.assertIn("wordpress/mu-plugins/changed.php", cold[0])
            self.assertNotIn("wordpress/mu-plugins/", cold[-1])
            self.assertTrue(all("--memory-limit=2G" in call for call in cold))
            self.assertNotEqual(0, run("full", hosted=False, fail="phpstan")[0])
            self.assertEqual((0, run("changed", hosted=False)[1] + cold), run(hosted=False))
            cache = root / ".artifacts/phpstan/resultCache.php"
            cache.parent.mkdir(parents=True)
            cache.write_text("populated")
            self.assertEqual((0, [cold[-1]]), run("full", hosted=False))
            self.assertNotEqual(0, run("full", hosted=False, fail="phpstan")[0])
            stubs = root / "vendor/php-stubs/wordpress-stubs/wordpress-stubs.php"
            stubs.parent.mkdir(parents=True)
            stubs.touch()
            os.utime(cache, (1, 1))
            self.assertEqual((0, cold), run("full", hosted=False))

    def test_changed_files_are_found_without_old_versions_and_a_failed_search_stops_the_gate(self) -> None:
        # CI clones without old file versions and may fail to download one later.
        with tempfile.TemporaryDirectory() as temporary_directory:
            root = Path(temporary_directory)
            modules = root / "wordpress/mu-plugins"
            for folder in (modules, root / "vendor/bin", root / "ops/code-quality"):
                folder.mkdir(parents=True)
            for tool in ("vendor/bin/phpcs", "vendor/bin/phpstan", "ops/code-quality/check-baseline-ratchet.py",
                         "ops/code-quality/check-php-structure.py", "ops/code-quality/check-plugins.py",
                         "ops/code-quality/check-architecture.py"):
                (root / tool).write_text('#!/bin/sh\necho "$*" >>calls\n', encoding="utf-8")
                (root / tool).chmod(0o755)
            shutil.copy(ROOT / "ops/code-quality/run.sh", root / "ops/code-quality/run.sh")

            def git(*command: str) -> str:
                return subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@t", *command], cwd=root, check=True,
                                      capture_output=True, text=True).stdout.strip()

            def run(**env: str) -> tuple[int, str]:
                (root / "calls").write_text("", encoding="utf-8")
                result = subprocess.run(["ops/code-quality/run.sh", "changed"], cwd=root, capture_output=True, text=True,
                                        timeout=30, check=False,
                                        env={**os.environ, "GITHUB_ACTIONS": "true", "CODE_QUALITY_BASE": "HEAD^1", **env})
                return result.returncode, (root / "calls").read_text(encoding="utf-8")

            (modules / "old.php").write_text("<?php\n" + "echo 1;\n" * 20, encoding="utf-8")
            git("init", "-q"), git("add", "."), git("commit", "-qm", "base")
            (modules / "old.php").rename(modules / "new.php")
            (modules / "new.php").write_text("<?php\n" + "echo 1;\n" * 19 + "echo 2;\n", encoding="utf-8")
            old = git("rev-parse", "HEAD:wordpress/mu-plugins/old.php")
            git("add", "-A"), git("commit", "-qm", "renamed with a change")
            (root / ".git/objects" / old[:2] / old[2:]).unlink()
            status, calls = run()
            self.assertEqual(0, status)
            self.assertEqual(5, calls.count("wordpress/mu-plugins/new.php"), calls)
            self.assertNotIn("old.php", calls)
            shim = root / "bin/git"
            shim.parent.mkdir()
            for failing in ("diff --no-renames", "ls-files"):
                shim.write_text(f'#!/bin/sh\ncase "$*" in "{failing} "*) exit 128 ;; esac\nexec {shutil.which("git")} "$@"\n',
                                encoding="utf-8")
                shim.chmod(0o755)
                self.assertNotEqual(0, run(PATH=f"{shim.parent}:{os.environ['PATH']}")[0], failing)

    def test_phpstan_baseline_can_shrink_but_cannot_grow(self) -> None:
        ratchet = ROOT / "ops/code-quality/check-baseline-ratchet.py"
        baseline = """parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessage: '#^one$#'\n\t\t\tidentifier: one\n\t\t\tcount: 1\n\t\t\tpath: first.php\n"""
        extra = """\n\t\t-\n\t\t\tmessage: '#^two$#'\n\t\t\tidentifier: two\n\t\t\tcount: 1\n\t\t\tpath: second.php\n"""
        with tempfile.TemporaryDirectory() as temporary_directory:
            temporary = Path(temporary_directory)
            reference = temporary / "reference.neon"
            current = temporary / "current.neon"
            _ = reference.write_text(baseline, encoding="utf-8")
            _ = current.write_text(baseline, encoding="utf-8")
            unchanged = subprocess.run(
                [str(ratchet), "--reference", str(reference), "--current", str(current)],
                cwd=ROOT,
                check=False,
                capture_output=True,
                text=True,
            )
            self.assertEqual(0, unchanged.returncode, unchanged.stderr)

            _ = current.write_text(baseline + extra, encoding="utf-8")
            grown = subprocess.run(
                [str(ratchet), "--reference", str(reference), "--current", str(current)],
                cwd=ROOT,
                check=False,
                capture_output=True,
                text=True,
            )
            self.assertEqual(1, grown.returncode, grown.stdout)
            self.assertIn("new baseline", grown.stderr)

    def test_wp_cli_diagnostics_are_version_pinned_and_non_production(self) -> None:
        manifest = json.loads(
            (ROOT / "config/wp-cli-diagnostics.json").read_text(encoding="utf-8")
        )
        self.assertEqual("2.1.5", manifest["packages"]["wp-cli/profile-command"])
        self.assertEqual("2.3.1", manifest["packages"]["wp-cli/doctor-command"])
        self.assertEqual(["local", "staging"], manifest["allowed_environments"])
        self.assertNotIn("production", manifest["allowed_environments"])

        installer = (ROOT / "ops/wp-cli/install-diagnostics.sh").read_text(
            encoding="utf-8"
        )
        self.assertIn("allowed_environments", installer)
        self.assertIn("wp package path", installer)
        self.assertIn("composer --working-dir", installer)
        self.assertIn("--environment", installer)

        result = subprocess.run(
            [
                str(ROOT / "ops/wp-cli/install-diagnostics.sh"),
                "--environment",
                "production",
            ],
            capture_output=True,
            text=True,
        )
        self.assertNotEqual(0, result.returncode)
        self.assertIn("not allowed", result.stderr)

    def test_clean_code_skill_is_registered_and_synchronized(self) -> None:
        skill_name = "wordpress-clean-code"
        skill = SKILLS / skill_name
        required_resources = (
            "SKILL.md",
            "agents/openai.yaml",
            "references/php-wordpress.md",
            "references/review-gates.md",
        )
        for relative_path in required_resources:
            content = (skill / relative_path).read_text(encoding="utf-8")
            self.assertTrue(content.strip(), relative_path)
            self.assertNotIn("TODO", content, relative_path)

        skill_text = (skill / "SKILL.md").read_text(encoding="utf-8")
        for marker in (
            "WPCS",
            "PHPCompatibilityWP",
            "PHPStan",
            "nonce",
            "capability",
            "escape",
            "newspaper-tagdiv",
        ):
            self.assertIn(marker, skill_text)

        registry = json.loads(
            (ROOT / "config/ai-skills.json").read_text(encoding="utf-8")
        )
        self.assertIn(
            skill_name,
            {item["name"] for item in registry["project_local"]},
        )
        self.assertIn(skill_name, registry["baseline_for_code_changes"])
        self.assertIn(skill_name, registry["task_routes"]["code_quality"])

        canonical = {
            path.relative_to(skill): path.read_bytes()
            for path in skill.rglob("*")
            if path.is_file() and "__pycache__" not in path.parts
        }
        synchronized = ROOT / ".claude/skills" / skill_name
        copy = {
            path.relative_to(synchronized): path.read_bytes()
            for path in synchronized.rglob("*")
            if path.is_file() and "__pycache__" not in path.parts
        }
        self.assertEqual(canonical, copy)


if __name__ == "__main__":
    unittest.main()
