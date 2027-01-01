from __future__ import annotations

import json
import os
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]

MOCK = '''#!/usr/bin/env python3
import datetime,gzip,json,os,sys
from pathlib import Path
a=sys.argv[1:];tool=Path(sys.argv[0]).name
with open(os.environ['CALLS'],'a') as f:f.write(json.dumps([tool,*a])+'\\n')
if tool=='rclone':
 if a[0]=='check':sys.exit(int(os.environ.get('CHECK_EXIT','0')))
 if a[0]=='lsf':
  if '--dirs-only' in a:print('20000101T000000Z/')
  elif not os.environ.get('EMPTY_SOURCE'):print('sample.png\\t10')
 if a[0]=='copyto' and ':' in a[1] and ':' not in a[2]:
  corrupted=os.environ.get('CORRUPT_BACKUP') and 'backup-bucket' in a[1]
  Path(a[2]).write_bytes(b'bad' if corrupted else b'original')
elif tool=='restic':
 now=datetime.datetime.now(datetime.timezone.utc)
 if 'snapshots' in a and 'SNAPSHOTS' in os.environ:
  print(os.environ['SNAPSHOTS'])
  sys.exit(int(os.environ.get('SNAPSHOT_EXIT','0')))
 if 'snapshots' in a:print(json.dumps([{'id':'older','time':(now-datetime.timedelta(hours=24)).isoformat()},{'id':'newest','time':now.isoformat()}]))
 if 'ls' in a:print(json.dumps({'struct_type':'node','type':'file','path':'/backup/wordpress.sql.gz'}))
 if 'restore' in a:
  p=Path(a[a.index('--target')+1])/'backup/wordpress.sql.gz';p.parent.mkdir(parents=True);p.write_bytes(gzip.compress(b'-- synthetic dump'))
elif tool=='docker':
 if 'exec' in a and '-i' in a:sys.stdin.buffer.read()
 if any('COUNT(*)' in x for x in a):
  print('0' if os.environ.get('NO_POSTS') and any("post_status" in x for x in a) else '1')
 # Like the real image, the bootstrap server answers ping and queries while PID 1 is still a shell.
 if any('SELECT 1' in x for x in a) and not (os.environ.get('BOOTSTRAP_ONLY') and any('/proc/1/comm' in x for x in a)):print('1')
'''


class BackupVerificationTest(unittest.TestCase):
    def setUp(self) -> None:
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.directory = Path(self.temp.name)
        for tool in ['rclone', 'restic', 'docker']:
            p = self.directory / tool
            p.write_text(MOCK)
            p.chmod(0o755)
        self.calls_file = self.directory / 'calls.jsonl'
        self.env = {
            **os.environ,
            'PATH': str(self.directory) + ':' + os.environ['PATH'],
            'CALLS': str(self.calls_file),
            'HS_S3_SOURCE_REMOTE': 'source:source-bucket/uploads',
            'HS_S3_BACKUP_REMOTE': 'backup:backup-bucket/site',
            'HS_RESTIC_REPOSITORY': '/synthetic/restic',
            'HS_RESTIC_PASSWORD_FILE': '/synthetic/password',
            'HS_DB_BACKUP_GLOB': '*/wordpress.sql.gz',
            'HS_DB_RESTORE_DATABASE': 'expected_wp',
            'HS_S3_RESTORE_SAMPLE': 'sample.png',
        }

    def run_script(self, name: str, **env: str) -> subprocess.CompletedProcess:
        return subprocess.run(['bash', str(ROOT / 'ops/backup' / name)], env={**self.env, **env}, capture_output=True, text=True, timeout=15)

    def calls(self) -> list[list[str]]:
        return [json.loads(line) for line in self.calls_file.read_text().splitlines()] if self.calls_file.exists() else []

    def test_audit_requires_completed_runs_and_reports_independent_failures(self) -> None:
        systemctl = self.directory / 'systemctl'
        systemctl.write_text("""#!/bin/bash
if [[ $1 == is-enabled || $1 == is-active ]]; then exit 0; fi
state=inactive
result=success
[[ $2 == server-backup-core.service ]] && state=$CORE_STATE
[[ $2 == server-backup-check.service ]] && result=exit-code
echo "ActiveState=$state"
echo "Result=$result"
echo "ExecMainStartTimestamp=$(date -u -R)"
if [[ $state == inactive ]]; then echo "ExecMainExitTimestamp=$(date -u -R)"; fi
""")
        systemctl.chmod(0o755)
        running = self.run_script('audit-status.sh', CORE_STATE='activating')
        self.assertNotEqual(running.returncode, 0)
        self.assertNotIn('server-backup-core.service: successful', running.stdout)
        self.assertIn('server-backup-core.service', running.stderr)
        self.assertIn('server-backup-check.service', running.stderr)
        finished = self.run_script('audit-status.sh', CORE_STATE='inactive')
        self.assertIn('server-backup-core.service: successful', finished.stdout)
        self.assertNotEqual(finished.returncode, 0)

    def test_snapshot_verifies_before_publishing_and_preserves_old_versions(self) -> None:
        result = self.run_script('s3-snapshot.sh')
        self.assertEqual(result.returncode, 0, result.stderr)
        calls = self.calls()
        operations = [call[1] for call in calls]
        self.assertIn('check', operations)
        self.assertLess(operations.index('sync'), operations.index('check'))
        self.assertLess(operations.index('check'), operations.index('copyto'))
        self.assertNotIn('purge', operations)
        self.assertIn('--backup-dir', next(c for c in calls if c[1] == 'sync'))

    def test_dry_run_performs_no_copy_or_success_publication(self) -> None:
        result = self.run_script('s3-snapshot.sh', HS_S3_DRY_RUN='1')
        self.assertEqual(result.returncode, 0, result.stderr)
        sync = next(c for c in self.calls() if c[1] == 'sync')
        self.assertIn('--dry-run', sync)
        self.assertFalse(any(c[1] in ['copyto', 'purge'] for c in self.calls()))
        self.assertNotIn('S3 snapshot verified', result.stdout)

    def test_default_workers_are_bounded_and_copy_progress_contains_no_paths(self) -> None:
        result = self.run_script('s3-snapshot.sh')
        self.assertEqual(result.returncode, 0, result.stderr)
        sync = next(c for c in self.calls() if c[1] == 'sync')
        check = next(c for c in self.calls() if c[1] == 'check')
        self.assertEqual(sync[sync.index('--transfers') + 1], '8')
        self.assertEqual(sync[sync.index('--checkers') + 1], '8')
        self.assertEqual(check[check.index('--checkers') + 1], '8')
        for call in [sync, check]:
            self.assertEqual(call[call.index('--tpslimit') + 1], '16')
        self.assertIn('--stats-one-line', sync)
        self.assertEqual(sync[sync.index('--stats') + 1], '5m')
        self.assertEqual(sync[sync.index('--stats-log-level') + 1], 'NOTICE')
        self.assertNotIn('--fast-list', sync)

    def test_operator_can_reduce_workers_without_removing_request_limit(self) -> None:
        result = self.run_script('s3-snapshot.sh', HS_S3_WORKERS='2')
        self.assertEqual(result.returncode, 0, result.stderr)
        sync = next(c for c in self.calls() if c[1] == 'sync')
        self.assertEqual(sync[sync.index('--transfers') + 1], '2')
        self.assertEqual(sync[sync.index('--checkers') + 1], '2')
        self.assertEqual(sync[sync.index('--tpslimit') + 1], '16')

    def test_invalid_worker_limits_fail_before_storage_io(self) -> None:
        for workers in ['0', '17', '999', '01', '-1', 'invalid']:
            with self.subTest(workers=workers):
                self.calls_file.unlink(missing_ok=True)
                result = self.run_script('s3-snapshot.sh', HS_S3_WORKERS=workers)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn('S3 workers must be an integer from 1 to 16', result.stderr)
                self.assertEqual(self.calls(), [])

    def test_failed_verification_cannot_publish_success_manifest(self) -> None:
        result = self.run_script('s3-snapshot.sh', CHECK_EXIT='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('S3 snapshot verified', result.stdout)
        self.assertFalse(any(c[1] == 'copyto' for c in self.calls()))

    def test_same_bucket_under_two_remote_aliases_is_rejected_before_io(self) -> None:
        result = self.run_script('s3-snapshot.sh', HS_S3_SOURCE_REMOTE='one:shared-bucket/uploads', HS_S3_BACKUP_REMOTE='two:shared-bucket/backup')
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.calls(), [])

    def test_empty_source_cannot_move_the_entire_existing_backup_to_versions(self) -> None:
        result = self.run_script('s3-snapshot.sh', EMPTY_SOURCE='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(any(c[1] == 'sync' for c in self.calls()))

    def test_missing_credential_field_fails_before_any_storage_request(self) -> None:
        credentials = self.directory / 'storage.json'
        credentials.write_text(json.dumps({'endpoint': 'https://example.invalid', 'access_key': 'synthetic'}))
        credentials.chmod(0o600)
        result = self.run_script('s3-snapshot.sh', HS_S3_CREDENTIALS_FILE=str(credentials))
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.calls(), [])
        self.assertNotIn('synthetic', result.stdout + result.stderr)

    def test_installer_selects_only_backup_and_restore_units(self) -> None:
        import re
        source = (ROOT / 'ops/backup/install-timers.sh').read_text()
        fragment = re.search(r'for unit in .*?\ndone', source, re.S)
        self.assertIsNotNone(fragment)
        units = self.directory / 'ops/systemd'
        units.mkdir(parents=True)
        expected = {f'hs-manacost-{name}.{suffix}' for name in ['s3-backup', 'restore-drill'] for suffix in ['service', 'timer']}
        for filename in expected | {'hs-manacost-unrelated.service'}:
            (units / filename).write_text('synthetic unit')
        destination = self.directory / 'installed'
        destination.mkdir()
        script = 'ROOT_DIR=' + str(self.directory) + '\n' + fragment.group(0).replace('/etc/systemd/system/', str(destination) + '/')
        result = subprocess.run(['bash', '-ec', script], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual({p.name for p in destination.iterdir()}, expected)

    def test_installed_services_use_copied_scripts_and_record_the_commit(self) -> None:
        source = (ROOT / 'ops/backup/install-timers.sh').read_text()
        self.assertIn('storage-credentials.sh', source)
        self.assertIn('source-revision', source)
        self.assertIn('git -C "$ROOT_DIR" rev-parse --verify HEAD', source)
        for name, script in [('s3-backup', 's3-snapshot.sh'), ('restore-drill', 'restore-drill.sh')]:
            unit = (ROOT / f'ops/systemd/hs-manacost-{name}.service').read_text()
            self.assertIn('ExecStart=/usr/local/libexec/hs-manacost-backup/' + script, unit)
            self.assertNotIn('ExecStart=/srv/projects/', unit)

    def test_manifest_uploads_need_no_bucket_creation_permission(self) -> None:
        result = self.run_script('s3-snapshot.sh')
        self.assertEqual(result.returncode, 0, result.stderr)
        uploads = [call for call in self.calls() if call[1] == 'copyto' and '/manifests/' in call[3]]
        self.assertEqual(len(uploads), 2)
        self.assertTrue(all('--s3-no-check-bucket' in call for call in uploads))

    def test_git_failure_stops_installer_before_any_write(self) -> None:
        import re
        source = (ROOT / 'ops/backup/install-timers.sh').read_text()
        start = source.index('source_status=') if 'source_status=' in source else source.index('[[ -z $(git')
        fragment = source[start:source.index('for service in')]
        fake = self.directory / 'git'
        fake.write_text('#!/bin/sh\nexit 128\n')
        fake.chmod(0o755)
        result = subprocess.run(['bash', '-ec', fragment + '\nprintf WRITES_STARTED'], env=self.env, capture_output=True, text=True)
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('WRITES_STARTED', result.stdout)

    def test_installer_blocks_activating_oneshot(self) -> None:
        import re
        source = (ROOT / 'ops/backup/install-timers.sh').read_text()
        fragment = re.search(r'for service in .*?\ndone', source, re.S).group(0)
        fake = self.directory / 'systemctl'
        fake.write_text('#!/bin/sh\nif [ "$1" = show ]; then echo activating; exit 0; fi\nexit 3\n')
        fake.chmod(0o755)
        result = subprocess.run(['bash', '-ec', fragment + '\nprintf WRITES_STARTED'], env=self.env, capture_output=True, text=True)
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('WRITES_STARTED', result.stdout)

    def test_invalid_snapshots_stop_before_restoring_or_importing(self) -> None:
        for response, code, reason in [
            ('[]', '1', 'Cannot list database snapshots'),
            ('[]', '0', 'No matching database snapshots'),
            ('', '0', 'Invalid database snapshot'),
            ('not-json', '0', 'Invalid database snapshot'),
            ('[{}]', '0', 'Invalid database snapshot'),
            ('[{"id":"a","time":"2099-01-01T00:00:00Z"}]', '0', 'future'),
            ('[{"id":"a","time":"2000-01-01T00:00:00Z"}]', '0', 'older'),
        ]:
            with self.subTest(reason=reason, response=response):
                result = self.run_script('restore-drill.sh', SNAPSHOTS=response, SNAPSHOT_EXIT=code)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn(reason, result.stderr)
                self.assertFalse(any('restore' in c or 'run' in c for c in self.calls()))

    def test_checks_database_and_media_timers_independently(self) -> None:
        systemctl = self.directory / 'systemctl'
        systemctl.write_text("""#!/bin/bash
if [[ $1 == is-enabled ]]; then [[ $3 != server-backup-media.timer && $3 != server-backup-databases.timer ]]; exit; fi
if [[ $1 == is-active ]]; then exit 0; fi
echo ActiveState=inactive
echo Result=success
echo "ExecMainStartTimestamp=$(date -u -R)"
echo "ExecMainExitTimestamp=$(date -u -R)"
""")
        systemctl.chmod(0o755)
        result = self.run_script('audit-status.sh')
        for job in ['databases', 'media']:
            self.assertIn(f'server-backup-{job}.service', result.stderr)

    def test_restore_uses_latest_snapshot_actual_database_and_private_password_file(self) -> None:
        result = self.run_script('restore-drill.sh')
        self.assertEqual(result.returncode, 0, result.stderr)
        calls = self.calls()
        restore = next(c for c in calls if c[:2] == ['restic', 'restore'])
        self.assertEqual(restore[2], 'newest')
        queries = [c for c in calls if c[0] == 'docker' and any('COUNT(*)' in x for x in c)]
        self.assertEqual(len(queries), 4)
        self.assertTrue(all('expected_wp' in c for c in queries))
        run = next(c for c in calls if c[:2] == ['docker', 'run'])
        self.assertIn('--network', run)
        self.assertIn('none', run)
        self.assertIn('--env-file', run)
        self.assertIn('--memory=12g', run)
        self.assertFalse(any('MARIADB_ROOT_PASSWORD=' in x for x in run))
        copies = [c for c in calls if c[:2] == ['rclone', 'copyto']]
        self.assertTrue(any(c[2].startswith(self.env['HS_S3_SOURCE_REMOTE']) for c in copies))

    def test_restore_requires_published_content_and_records_elapsed_time(self):
        result = self.run_script('restore-drill.sh', NO_POSTS='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertRegex(result.stderr, r'stage=content status=failed elapsed_seconds=\d+')
        self.assertFalse(any(c[0] == 'rclone' for c in self.calls()))
        passed = self.run_script('restore-drill.sh')
        self.assertEqual(passed.returncode, 0, passed.stderr)
        self.assertRegex(passed.stderr, r'stage=media status=ok elapsed_seconds=\d+')
        self.assertNotIn('sample.png', passed.stderr)

    def test_restore_fails_when_backup_sample_differs_from_source(self) -> None:
        result = self.run_script('restore-drill.sh', CORRUPT_BACKUP='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('Restore drill passed', result.stdout)

    def test_restore_waits_for_the_final_database_server_before_import(self) -> None:
        sleep = self.directory / 'sleep'
        sleep.write_text('#!/bin/sh\nexit 0\n')
        sleep.chmod(0o755)
        result = self.run_script('restore-drill.sh', BOOTSTRAP_ONLY='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('Isolated database not ready', result.stderr)
        self.assertFalse(any(c[0] == 'docker' and '-i' in c for c in self.calls()))

    def test_core_snapshot_dump_is_restored_without_listing_the_whole_host(self) -> None:
        stage = '/data/server-backup/staging/core.abcdef'
        dump = stage + '/databases/mariadb/site.sql.gz'
        restic = self.directory / 'restic'
        restic.write_text(MOCK.replace("'id':'newest'", f"'id':'newest','paths':['/etc','{stage}']")
                          .replace('backup/wordpress.sql.gz', dump[1:]))
        result = self.run_script('restore-drill.sh', HS_DB_BACKUP_GLOB='*/mariadb/site.sql.gz')
        self.assertEqual(result.returncode, 0, result.stderr)
        restic_calls = [c for c in self.calls() if c[0] == 'restic']
        self.assertFalse(any(c[1] == 'ls' for c in restic_calls))
        restore = next(c for c in restic_calls if c[1] == 'restore')
        self.assertEqual(restore[restore.index('--include') + 1], dump)

    def test_installer_copies_every_helper_the_installed_scripts_call(self) -> None:
        import re
        source = (ROOT / 'ops/backup/install-timers.sh').read_text()
        fragment = re.search(r'for script in .*?\ndone', source, re.S).group(0)
        destination = self.directory / 'installed'
        destination.mkdir()
        script = f'ROOT_DIR={ROOT}\n' + fragment.replace('/usr/local/libexec/hs-manacost-backup/', f'{destination}/')
        subprocess.run(['bash', '-ec', script], check=True, capture_output=True, text=True)
        for installed in destination.glob('*.sh'):
            for helper in re.findall(r'\$\(dirname "\$\{BASH_SOURCE\[0\]\}"\)/([\w.-]+)', installed.read_text()):
                self.assertTrue((destination / helper).is_file(), f'{installed.name} needs {helper}')
        self.assertTrue((destination / 'drive_media_archive.py').is_file())


if __name__ == '__main__':
    unittest.main()
