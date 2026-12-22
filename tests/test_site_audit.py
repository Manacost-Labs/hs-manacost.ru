import json
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'ops/site-audit'))
import site_audit as audit
import backups


class SiteAudit(unittest.TestCase):
    def test_recoverable_configs_match_host_manifest(self):
        manifest = json.loads((ROOT / 'config/site-host.json').read_text())
        paths = {path.lstrip('/'): value for path, value in manifest.items()
                 if path.startswith(('/etc/cron.d/', '/etc/mysql/mariadb.conf.d/99-hs-',
                                     '/opt/php84/etc/php-fpm.d/pool.d/'))}
        self.assertEqual(paths, audit.files(ROOT / 'ops/site-audit/origin'))

    def test_review_patch_cannot_add_raw_values_or_unexpected_keys(self):
        baseline = {'menus': {'count': 3, 'sha256': 'a' * 64}}
        changed = {'menus': {'count': 4, 'sha256': 'b' * 64}}
        patch = audit.settings_patch(baseline, changed)
        self.assertIn('+++ b/config/site-settings.json', patch)
        self.assertIn('b' * 64, patch)
        for key, value in [('count', True), ('sha256', 'secret'), ('extra', 'a' * 64)]:
            with self.subTest(key=key):
                unsafe = {'menus': dict(changed['menus'], **{key: value})}
                self.assertEqual('', audit.settings_patch(baseline, unsafe))

    def test_code_changes_additions_deletions_and_links(self):
        with tempfile.TemporaryDirectory() as tmp:
            tree = Path(tmp)
            (tree / 'code.php').write_text('one')
            original = audit.files(tree)
            (tree / 'code.php').write_text('two')
            self.assertNotEqual(original, audit.files(tree))
            (tree / 'code.php').unlink()
            self.assertNotEqual(original, audit.files(tree))
            (tree / 'extra.php').write_text('one')
            self.assertNotEqual(original, audit.files(tree))
            (tree / 'link').symlink_to('/etc/passwd')
            with self.assertRaises(ValueError):
                audit.files(tree)

    def test_runtime_exclusions_are_scoped(self):
        with tempfile.TemporaryDirectory() as tmp:
            tree = Path(tmp)
            (tree / 'hs_dictionary.json').write_text('nightly')
            self.assertFalse(audit.files(tree, audit.RUNTIME))
            self.assertTrue(audit.files(tree))
            (tree / 'extra.php').touch()
            self.assertTrue(audit.files(tree, audit.RUNTIME))

    def test_active_plugin_replaced_without_changing_count(self):
        self.assertEqual([], audit.changes({'a': '1'}, {'a': '1'}))
        self.assertEqual(['a', 'b'], audit.changes({'a': '1'}, {'b': '1'}))
        self.assertEqual(['a'], audit.changes({'a': '1'}, {'a': '2'}))

    def test_only_completed_fresh_backups_count(self):
        state = {'Result': 'success', 'ActiveState': 'inactive', 'ExecMainExitTimestamp': ''}
        self.assertFalse(backups.healthy(state, 1, 5000))
        self.assertTrue(backups.healthy(state, 1, 5000, 4900))
        self.assertFalse(backups.healthy(state, 1, 5000, 1000))
        self.assertFalse(backups.healthy(dict(state, Result='failed'), 1, 5000, 4900))
        self.assertFalse(backups.healthy(dict(state, ActiveState='active'), 1, 5000, 4900))

    def test_old_or_future_snapshot_fails(self):
        self.assertFalse(audit.fresh(0, 90000))
        self.assertFalse(audit.fresh(101, 100))
        self.assertTrue(audit.fresh(99, 100))


if __name__ == '__main__':
    unittest.main()
