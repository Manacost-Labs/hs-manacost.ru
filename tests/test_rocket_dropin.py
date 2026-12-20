import os
from pathlib import Path
import runpy
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]
TOOL = runpy.run_path(str(ROOT / "ops/plugins/rocket-dropin.py"))
PACKAGE = ROOT / "wordpress/plugins/wp-rocket"
PHP = os.environ.get("PHP_BIN", "php")
HANDSET = "Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1"
DESKTOP = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36"
PROBE = r"""
define('ABSPATH', dirname($argv[1]) . '/');
$_SERVER = ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/article/', 'REQUEST_METHOD' => 'GET',
            'HTTP_USER_AGENT' => $argv[2], 'HTTP_ACCEPT' => 'image/webp', 'HTTPS' => 'on'];
function is_admin() { return true; } // Skip serving during include, then inspect the real lookup.
function is_ssl() { return true; }
function do_action($hook) {}
function apply_filters($name, $value) { return $value; }
require $argv[1];
$cache = new WP_Rocket\Buffer\Cache(new WP_Rocket\Buffer\Tests($rocket_config_class),
                                  $rocket_config_class, ['cache_dir_path' => $rocket_cache_path]);
echo basename($cache->get_cache_path());
"""


class RocketDropinTests(unittest.TestCase):
    def test_only_production_is_selectable_by_the_operator(self):
        self.assertEqual({"production"}, set(TOOL["SITES"]))

    def test_device_filenames_with_real_package(self):
        packages = [PACKAGE]
        if os.environ.get("ROCKET_PREVIOUS_PACKAGE"):
            packages.append(Path(os.environ["ROCKET_PREVIOUS_PACKAGE"]).resolve())
        for package in packages:
            with self.subTest(package=package), tempfile.TemporaryDirectory() as tmp:
                content = Path(tmp)
                (content / "plugins").mkdir()
                (content / "plugins/wp-rocket").symlink_to(package)
                config = content / "wp-rocket-config"
                config.mkdir()
                (config / "example.test.php").write_text(
                    '<?php $rocket_cache_mobile = $rocket_do_caching_mobile_files = '
                    '$rocket_cache_ssl = $rocket_cache_webp = 1;'
                )
                (content / "cache/wp-rocket").mkdir(parents=True)
                dropin = content / "advanced-cache.php"
                old_detector = (package / TOOL["LEGACY_FILE"]).is_file()
                for mobile, variant, handset_name in [
                    (True, "legacy", "index-mobile-https-webp.html" if old_detector else "index-https-webp.html"),
                    (True, "transition", "index-mobile-https-webp.html"),
                    (False, "transition", "index-https-webp.html"),
                ]:
                    dropin.write_bytes(TOOL["render"](content, variant, mobile))
                    for agent, name in [(DESKTOP, "index-https-webp.html"), (HANDSET, handset_name)]:
                        result = subprocess.run(
                            [PHP, "-r", PROBE, str(dropin), agent], capture_output=True, text=True
                        )
                        self.assertEqual(result.returncode, 0, result.stderr)
                        self.assertEqual(result.stdout.strip(), name, result.stderr)

    def test_install_backup_rollback_and_unrecognized_content(self):
        for mobile in (True, False):
            with self.subTest(mobile=mobile), tempfile.TemporaryDirectory() as tmp:
                content = Path(tmp) / "site"
                content.mkdir()
                header = content / "plugins/wp-rocket/wp-rocket.php"
                header.parent.mkdir(parents=True)
                header.write_text("<?php\n * Version: 3.21.3\n")
                vault = Path(tmp) / "backups"
                args = (content, vault, {os.getuid()}, os.getgid())
                dropin = content / "advanced-cache.php"
                legacy = TOOL["render"](content, "legacy", mobile)
                dropin.write_bytes(legacy)
                dropin.chmod(0o644)
                TOOL["operate"]("staging", "install", *args)
                self.assertEqual(dropin.read_bytes(), TOOL["render"](content, "transition", mobile))
                backup, = vault.iterdir()
                self.assertEqual(backup.read_bytes(), legacy)
                backup.write_bytes(b"damaged")
                with self.assertRaisesRegex(ValueError, "backup failed verification"):
                    TOOL["operate"]("staging", "install", *args)
                self.assertEqual(dropin.read_bytes(), TOOL["render"](content, "transition", mobile))
                backup.write_bytes(legacy)
                TOOL["operate"]("staging", "install", *args)
                header.write_text("<?php\n * Version: 3.24.3\n")
                with self.assertRaisesRegex(ValueError, "outgoing plugin version"):
                    TOOL["operate"]("staging", "rollback", *args)
                header.write_text("<?php\n * Version: 3.21.3\n")
                TOOL["operate"]("staging", "rollback", *args)
                self.assertEqual(dropin.read_bytes(), legacy)
                dropin.write_bytes(b"unexpected PHP")
                with self.assertRaisesRegex(ValueError, "trusted templates"):
                    TOOL["operate"]("staging", "install", *args)

    def test_vendor_regeneration_can_restore_transition_only_with_original_backup(self):
        with tempfile.TemporaryDirectory() as tmp:
            content = Path(tmp) / "site"
            content.mkdir()
            vault = Path(tmp) / "backups"
            args = (content, vault, {os.getuid()}, os.getgid())
            dropin = content / "advanced-cache.php"
            legacy = TOOL["render"](content, "legacy", True)
            current = TOOL["render"](content, "current", True)
            dropin.write_bytes(current)
            dropin.chmod(0o644)
            with self.assertRaises(FileNotFoundError):
                TOOL["operate"]("staging", "install", *args)
            self.assertEqual(dropin.read_bytes(), current)
            self.assertFalse(vault.exists())

            dropin.write_bytes(legacy)
            TOOL["operate"]("staging", "install", *args)
            backup, = vault.iterdir()
            # Simulate the writable staging drop-in regenerated by the upgrade callback.
            dropin.write_bytes(current)
            with self.assertRaisesRegex(ValueError, "transition before"):
                TOOL["operate"]("staging", "rollback", *args)
            backup.write_bytes(b"damaged")
            with self.assertRaisesRegex(ValueError, "backup failed verification"):
                TOOL["operate"]("staging", "install", *args)
            self.assertEqual(dropin.read_bytes(), current)
            self.assertEqual(backup.read_bytes(), b"damaged")

            backup.write_bytes(legacy)
            TOOL["operate"]("staging", "install", *args)
            self.assertEqual(dropin.read_bytes(), TOOL["render"](content, "transition", True))
            self.assertEqual(backup.read_bytes(), legacy)
