import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
# Stands in for PHP: reports its settings, records each linted file, rejects broken ones.
PHP = """#!/bin/sh
if [ "$1" = -r ]; then echo "build $BUILD"; exit; fi
echo "$#:$2" >>"$CALLS"
if grep -q broken "$2"; then echo "PHP Parse error in $2"; exit 255; fi
"""


class PhpLintTests(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name)
        script = self.root / "ops/code-quality/php-lint.py"
        script.parent.mkdir(parents=True)
        shutil.copy(ROOT / "ops/code-quality/php-lint.py", script)
        (self.root / "bin").mkdir()
        php = self.root / "bin/php"
        php.write_text(PHP)
        php.chmod(0o755)
        self.store = self.root / ".artifacts/php-lint"

    def write(self, **files):
        for name, text in files.items():
            (self.root / f"{name}.php").write_text(text)

    def lint(self, *names, build="1"):
        """Return whether the files passed, which of them PHP opened and what was printed."""
        calls = self.root / "calls"
        calls.write_text("")
        env = {**os.environ, "PATH": f"{self.root / 'bin'}:{os.environ['PATH']}", "CALLS": str(calls), "BUILD": build}
        result = subprocess.run([sys.executable, "ops/code-quality/php-lint.py", "--jobs", "3"], cwd=self.root, env=env,
                                input="".join(f"{name}.php\0" for name in names).encode(), capture_output=True)
        opened = sorted(calls.read_text().splitlines())
        self.assertTrue(all(call.startswith("2:") for call in opened), "PHP before 8.3 lints only the first file")
        return result.returncode == 0, [call[2:-4] for call in opened], (result.stdout + result.stderr).decode()

    def test_every_new_content_is_linted_once_in_its_own_process(self):
        self.write(a="1", b="2", c="3")
        self.assertEqual((True, ["a", "b", "c"]), self.lint("a", "b", "c")[:2])
        self.assertEqual((True, []), self.lint("a", "b", "c")[:2])
        self.write(b="4")
        self.assertEqual((True, ["b"]), self.lint("a", "b", "c")[:2])
        # A change back is known too. A partial run must not forget the other files.
        self.write(b="2")
        self.assertEqual((True, []), self.lint("b")[:2])
        self.assertEqual((True, []), self.lint("a", "b", "c")[:2])

    def test_a_broken_file_fails_every_time_and_is_never_remembered(self):
        self.write(a="1", b="broken")
        for opened in (["a", "b"], ["b"]):
            passed, calls, output = self.lint("a", "b")
            self.assertFalse(passed)
            self.assertEqual(opened, calls)
            self.assertIn("PHP Parse error in b.php", output)
        self.write(b="2")
        self.assertEqual((True, ["b"]), self.lint("a", "b")[:2])

    def test_another_php_build_or_a_damaged_store_starts_from_scratch(self):
        self.write(a="1", b="2")
        self.lint("a", "b")
        self.assertEqual((True, ["a", "b"]), self.lint("a", "b", build="2")[:2])
        for damage in (b"", b"\xff\xfe\n", b"not a build\n" + self.store.read_bytes()):
            self.store.write_bytes(damage)
            self.assertEqual((True, ["a", "b"]), self.lint("a", "b", build="2")[:2])

    def test_no_files_pass_and_an_unreadable_file_or_missing_php_fails(self):
        self.assertEqual((True, []), self.lint()[:2])
        self.assertFalse(self.lint("missing")[0])
        self.write(a="1")
        (self.root / "bin/php").write_text("#!/bin/sh\nexit 1\n")
        self.assertFalse(self.lint("a")[0])

    @unittest.skipUnless(shutil.which("php"), "needs PHP")
    def test_real_php_separates_good_and_broken_code(self):
        for name, text, passes in (("good", "<?php\nfunction hs_lint() {}\n", True), ("parse", "<?php if (\n", False),
                                   # Only a PHP with its extensions loaded sees this one.
                                   ("compile", "<?php\nfunction strlen() {}\n", False)):
            self.write(**{name: text})
            for _ in range(2):
                result = subprocess.run([sys.executable, "ops/code-quality/php-lint.py"], cwd=self.root,
                                        input=f"{name}.php".encode(), capture_output=True)
                self.assertEqual(passes, result.returncode == 0, result.stderr)


if __name__ == "__main__":
    unittest.main()
