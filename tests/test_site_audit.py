import json
import os
import shlex
import sqlite3
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'ops/site-audit'))
import site_audit as audit
import backups
import collect


class SiteAudit(unittest.TestCase):
    def test_inventory_warns_for_unenrolled_administrators_without_exposing_accounts(self):
        db = sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        db.executescript("""
            CREATE TABLE site_users (ID integer);
            CREATE TABLE site_usermeta (user_id integer, meta_key text, meta_value text);
            CREATE TABLE site_wfls_2fa_secrets (user_id integer);
            CREATE TABLE site_wfls_passkeys (user_id integer);
            INSERT INTO site_users VALUES (11), (22), (33);
            INSERT INTO site_usermeta VALUES
                (11,'site_capabilities','a:1:{s:13:"administrator";b:1;}'),
                (22,'site_capabilities','a:2:{s:6:"editor";b:1;s:13:"administrator";b:1;}'),
                (33,'site_capabilities','a:1:{s:6:"editor";b:1;}'),
                (33,'other_capabilities','a:1:{s:13:"administrator";b:1;}');
            INSERT INTO site_wfls_passkeys VALUES (11), (11);
        """)

        def cli(*args):
            if 'plugin' in args:
                return '[{"name":"wordfence","version":"9.2.0"}]'
            if 'option' in args:
                return 'theme'
            if '--export' in args:
                return '{}'
            if args[-2:] == ('db', 'prefix'):
                return 'site_'
            row = db.execute(next(arg for arg in args if arg.startswith('SELECT '))).fetchone()
            return '\t'.join(map(str, row))

        with patch.object(collect, 'wordpress', side_effect=cli), patch.object(collect, 'host', return_value={}), \
                patch.object(collect, 'verified_check', return_value=0), patch.object(collect, 'skill_digests', return_value=[]):
            self.assertIs(collect.collect().get('admin_enrollment'), False)
            db.execute('INSERT INTO site_wfls_2fa_secrets VALUES (22)')
            self.assertIs(collect.collect().get('admin_enrollment'), True)
            db.execute('DELETE FROM site_usermeta')
            self.assertIsNone(collect.admin_enrollment([]))
        with patch.object(collect, 'wordpress', return_value='unexpected prefix'):
            self.assertIsNone(collect.admin_enrollment([]))
        with patch.object(collect, 'wordpress', side_effect=subprocess.TimeoutExpired('wp', 1)):
            self.assertIsNone(collect.admin_enrollment([]))
        self.assertIn('Wordfence', audit.enrollment_warning(False))
        self.assertEqual('', audit.enrollment_warning(True))
        for value in (None, 'unexpected', 1):
            message = audit.enrollment_warning(value)
            self.assertIn('unavailable', message)
            self.assertNotIn('unexpected', message)

    def test_retired_tunnel_stays_absent_and_reappearing_unit_is_drift(self):
        manifest = json.loads((ROOT / 'config/site-host.json').read_text())
        retired = '/etc/systemd/system/hs-manacost-db-reverse-tunnel.service'
        self.assertNotIn(retired, manifest.keys())
        self.assertEqual([retired], audit.changes(manifest, {**manifest, retired: 'f' * 64}))

    def test_delivery_inventory_detects_changed_or_missing_deployed_files(self):
        manifest = json.loads((ROOT / 'config/site-host.json').read_text())
        deployed = {
            '/etc/systemd/system/hs-manacost-restore-drill.service': 'ops/systemd/hs-manacost-restore-drill.service',
            '/etc/nginx/vhosts-resources/hs-manacost.ru/00-security-hardening.conf':
                'ops/nginx/resources/00-security-hardening.conf',
            '/usr/local/sbin/hs-manacost-healthcheck': 'ops/monitoring/hs-manacost-healthcheck.sh',
            '/usr/local/lib/hs-manacost/nginx_recent.py': 'ops/monitoring/nginx_recent.py',
        }
        for name in ('http.conf', 'headers.conf', 'proxy.conf', 'server.conf'):
            deployed['/etc/nginx/hs-media-negotiation/' + name] = 'ops/nginx/media-negotiation/' + name
        with tempfile.TemporaryDirectory() as temp:
            def local(*parts):
                return Path(temp) / str(Path(*parts)).lstrip('/')

            def failing_read(target, error):
                read_bytes = Path.read_bytes

                def read(path):
                    if path == target:
                        raise error(path.name)
                    return read_bytes(path)

                return patch.object(Path, 'read_bytes', read)

            for name, source in deployed.items():
                local(name).parent.mkdir(parents=True, exist_ok=True)
                local(name).write_bytes((ROOT / source).read_bytes())
            version = local(collect.SITE, 'wp-includes/version.php')
            version.parent.mkdir(parents=True)
            version.write_text("$wp_version = '6.9';")
            for path in (collect.POOL, collect.REDIS, '/opt/php84/etc/php.ini'):
                local(path).parent.mkdir(parents=True, exist_ok=True)
                local(path).touch()

            with patch.object(collect, 'Path', local), patch.object(collect, 'POOL', local(collect.POOL)), \
                    patch.object(collect, 'REDIS', local(collect.REDIS)):
                before = collect.host()
                for name in deployed:
                    self.assertIn(str(local(name)), before)
                    self.assertEqual(manifest[name], before[str(local(name))], name)
                for name, source in deployed.items():
                    if not source.startswith('ops/monitoring/'):
                        continue
                    with self.subTest(disappeared=name), failing_read(local(name), FileNotFoundError):
                        self.assertEqual([str(local(name))], audit.changes(before, collect.host()))
                    with self.subTest(inaccessible=name), failing_read(local(name), PermissionError):
                        with self.assertRaises(PermissionError):
                            collect.host()
                    with self.subTest(missing=name):
                        local(name).unlink()
                        try:
                            self.assertEqual([str(local(name))], audit.changes(before, collect.host()))
                        finally:
                            local(name).write_bytes((ROOT / source).read_bytes())
                        self.assertEqual([], audit.changes(before, collect.host()))
                with failing_read(collect.POOL, FileNotFoundError), self.assertRaises(FileNotFoundError):
                    collect.host()
                changed = local('/usr/local/lib/hs-manacost/nginx_recent.py')
                missing = local('/etc/nginx/hs-media-negotiation/proxy.conf')
                changed.write_text('different')
                missing.unlink()
                self.assertCountEqual([str(changed), str(missing)], audit.changes(before, collect.host()))

    def test_drill_proof_survives_reboot_and_is_invalidated_before_next_attempt(self):
        unit = 'hs-manacost-restore-drill.service'
        service = ROOT / 'ops/systemd' / unit
        props = dict(line.split('=', 1) for line in service.read_text().splitlines() if '=' in line)
        state = {'Result': 'success', 'ActiveState': 'inactive', 'ExecMainExitTimestamp': ''}
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            directory = root / 'hs-manacost-restore-drill'
            directory.mkdir()
            marker = directory / 'verified'

            def run(step):
                if step not in props:
                    return
                cmd = shlex.split(props[step].replace('%S', temp))
                self.assertIn(cmd[0], ('/usr/bin/touch', '/usr/bin/rm'))
                self.assertEqual([arg for arg in cmd[1:] if not arg.startswith('-')], [str(marker)])
                subprocess.run(cmd, check=True)

            run('ExecStartPre')
            self.assertFalse(marker.exists())
            run('ExecStartPost')
            self.assertTrue(marker.exists(), 'A completed restore must leave durable evidence')
            self.assertEqual(props['StateDirectory'], directory.name)
            now = marker.stat().st_mtime + 1
            with patch.object(backups, 'DRILL_MARKER', marker), patch.object(backups, 'ROOT_UID', os.getuid()):
                self.assertTrue(backups.completed('hs-manacost-restore-drill', state, 840, now))
                self.assertFalse(backups.completed('hs-manacost-s3-backup', state, 48, now))
                self.assertFalse(backups.completed('hs-manacost-restore-drill', state, 840, now + 840 * 3600))
                self.assertFalse(backups.completed('hs-manacost-restore-drill', state, 840, now - 60))
                for fields in [dict(Result='failed'), dict(ActiveState='activating'),
                               dict(ExecMainStartTimestamp='today'), dict(ExecMainExitTimestamp='2001-01-01')]:
                    self.assertFalse(backups.completed('hs-manacost-restore-drill', state | fields, 840, now))
                run('ExecStartPre')
                self.assertFalse(backups.completed('hs-manacost-restore-drill', state, 840, now))
                marker.symlink_to(service)
                self.assertFalse(backups.completed('hs-manacost-restore-drill', state, 840, now))
                marker.unlink()
                marker.write_text('partial')
                self.assertFalse(backups.completed('hs-manacost-restore-drill', state, 840, now))
                marker.write_bytes(b'')
                with patch.object(backups, 'ROOT_UID', os.getuid() + 1):
                    self.assertFalse(backups.completed('hs-manacost-restore-drill', state, 840, now))
                marker.chmod(0o666)
                self.assertFalse(backups.completed('hs-manacost-restore-drill', state, 840, now))

    def test_backup_state_rejects_partial_timestamps_and_conflicting_evidence(self):
        state = {'Result': 'success', 'ActiveState': 'inactive', 'ExecMainExitTimestamp': '@4800'}
        self.assertFalse(backups.completed('server-backup-core', state, 1, 5000))
        for started in ['@4900', '@100', 'n/a', 'bad time']:
            with self.subTest(started=started):
                self.assertFalse(backups.completed('server-backup-core',
                                                   state | {'ExecMainStartTimestamp': started}, 1, 5000))
        self.assertTrue(backups.completed('server-backup-core',
                                          state | {'ExecMainStartTimestamp': '@4700'}, 1, 5000))
        with tempfile.TemporaryDirectory() as temp, patch.object(backups, 'REPORT', Path(temp) / 'report'):
            empty = dict(state, ExecMainExitTimestamp='n/a')
            for value in ('{}', 'invalid', '{"check_time":true}', '{"check_time":5001}'):
                backups.REPORT.write_text(value)
                self.assertFalse(backups.completed('server-backup-check', empty, 1, 5000))
            backups.REPORT.write_text('{"check_time":4900}')
            self.assertTrue(backups.completed('server-backup-check', empty, 1, 5000))
            self.assertFalse(backups.completed('hs-manacost-restore-drill', empty, 1, 5000))

    def test_backup_impact_routes_host_changes_to_restore_checks(self):
        analyzer = ROOT / '.agents/skills/wordpress-change-impact/scripts/analyze_change_impact.py'
        for path in ('ops/systemd/hs-manacost-restore-drill.service', 'ops/site-audit/backups.py',
                     'ops/backup/restore-drill.sh', 'config/site-host.json'):
            with self.subTest(path=path):
                impact = json.loads(subprocess.check_output([analyzer, '--format', 'json', '--paths', path]))
                self.assertIn(impact['risk'], ['high', 'critical'])
                self.assertIn('host-operations', impact['surfaces'])
                self.assertIn('make test', impact['checks'])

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
