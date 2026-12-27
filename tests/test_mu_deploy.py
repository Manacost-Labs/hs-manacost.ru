"""Exercise the MU transfer steps against disposable WordPress trees."""
import os
from pathlib import Path
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]
LOADER = "hs-lost-images.php"
SCRIPT = "hs-lost-images/lost-images.js"
INCLUDE = "hs-lost-images/src/render.php"


def transfer(root, manual=False, dry_run=False):
    # Run only the real MU sync block, without privileges or production paths.
    script = r"""
set -euo pipefail
repo_root=$PWD/workspace
workspace_real=$repo_root
target_root=$PWD/site
code_owner=root
sudo() { "$@"; }
rsync() {
  local arg args=()
  for arg in "$@"; do
    [[ "$arg" == --chown=* ]] || args+=("$arg")
  done
  # %b makes rsync report each file after transfer. A protected child lets
  # the fixture force a real write error even when the tests run as root.
  command rsync "${args[@]}" --out-format='%i %n %b' --filter='P /hs-lost-images/lost-images.js/keep'
}
"""
    if manual:
        source = (ROOT / "ops/deploy.sh").read_text()
        # Use the real flags, staying in dry-run mode through the host preflight.
        dry = source.index('if [[ "$apply" != true ]]; then')
        script += "environment=production\napply=false\n" + source[source.index("rsync_args=("):dry]
        if not dry_run:
            script += "apply=true\n"
        script += source[dry:source.index("\nfi\n", dry) + 4]
        start = source.index("sync_tree() {")
    else:
        source = (ROOT / "ops/ci/hs-manacost-ci-deploy").read_text()
        source = source.replace('0, grp.getgrnam("koloda").gr_gid', 'os.getuid(), os.getgid()')
        start = source.index("changed_files() {")
    script += source[start:source.index("\nfor plugin_dir in ", start)]
    return subprocess.run(["bash", "-c", script], cwd=root, env={"PATH": os.defpath},
                          capture_output=True, text=True, timeout=10)


class MuDeployTest(unittest.TestCase):
    def fixture(self):
        root = Path(self.enterContext(tempfile.TemporaryDirectory()))
        source = root / "workspace/wordpress/mu-plugins"
        target = root / "site/wp-content/mu-plugins"
        (source / INCLUDE).parent.mkdir(parents=True)
        (source / LOADER).write_text("<?php echo file_get_contents(__DIR__ . '/hs-lost-images/lost-images.js');"
                                     " require __DIR__ . '/hs-lost-images/src/render.php';")
        (source / SCRIPT).write_text("script")
        (source / INCLUDE).write_text("<?php echo ' include';")
        target.mkdir(parents=True)
        return root, source, target

    def test_module_files_arrive_before_the_loader(self):
        for mode in ("full", "delta", "manual"):
            with self.subTest(mode=mode):
                root, source, target = self.fixture()
                if mode == "delta":
                    (target / INCLUDE).parent.mkdir(parents=True)
                    for path in (LOADER, SCRIPT, INCLUDE):
                        (target / path).write_text("old")
                    for base in (source, target):
                        (base / "stable.php").write_text("unchanged")
                        for item in (base, *base.rglob("*")):
                            item.chmod(0o755 if item.is_dir() else 0o644)
                    inode = (target / "stable.php").stat().st_ino
                else:
                    (target / "retired.php").touch()
                    (target / "retired").mkdir()
                    (target / "retired/old.php").touch()
                result = transfer(root, manual=mode == "manual")
                self.assertEqual(result.returncode, 0, result.stderr)
                files = [line.split()[1] for line in result.stdout.splitlines() if line.startswith(">f")]
                self.assertCountEqual(files, [SCRIPT, INCLUDE, LOADER])
                self.assertEqual(files[-1], LOADER, files)
                self.assertEqual(subprocess.check_output(["php", "-n", target / LOADER]), b"script include")
                if mode == "delta":
                    self.assertEqual((target / "stable.php").stat().st_ino, inode)
                else:
                    for path in ("retired.php", "retired/old.php"):
                        self.assertEqual((target / path).exists(), mode == "manual", path)
                    if mode == "full":
                        self.assertLess(result.stdout.index("retired.php"), result.stdout.index("retired/old.php"))

    def test_full_sync_can_still_replace_directories_with_files(self):
        root, source, target = self.fixture()
        for path in (LOADER, INCLUDE):
            (target / path).mkdir(parents=True)
            (target / path / "stale").touch()
        result = transfer(root)
        self.assertEqual(result.returncode, 0, result.stderr)
        for path in (LOADER, INCLUDE):
            self.assertEqual((target / path).read_bytes(), (source / path).read_bytes())

    def test_failed_dependency_transfer_does_not_activate_the_module(self):
        for manual in (False, True):
            with self.subTest(manual=manual):
                root, _, target = self.fixture()
                (target / SCRIPT).mkdir(parents=True)
                (target / SCRIPT / "keep").touch()
                result = transfer(root, manual=manual)
                self.assertEqual(result.returncode, 23, result.stderr)
                self.assertFalse((target / LOADER).exists(), result.stdout)

    def test_manual_dry_run_leaves_no_files(self):
        root, _, target = self.fixture()
        result = transfer(root, manual=True, dry_run=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn(LOADER, result.stdout)
        self.assertEqual(list(target.iterdir()), [])
