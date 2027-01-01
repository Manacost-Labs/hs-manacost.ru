"""Sharded media archive on Google Drive, exercised against local directories."""
from __future__ import annotations

import json
import os
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tests'))

from test_backup_verification import MOCK  # noqa: E402

BACKUP = ROOT / 'ops/backup'

# The few rclone commands the archive uses. Each remote is a local directory.
# The tests start it hundreds of times, so it imports only what a command needs.
RCLONE = '''#!/usr/bin/env python3
import os,sys
a=sys.argv[1:]
if '--retries' in a:a=a[:a.index('--retries')]
def local(x):
 remote,colon,path=x.partition(':')
 return os.path.join(os.environ['REMOTES'],remote,path) if colon else x
def read(x):
 with open(x,'rb') as f:return f.read()
def row(p,base):
 import hashlib
 return {'Path':os.path.relpath(p,base),'Name':os.path.basename(p),'Size':os.path.getsize(p),'Hashes':{'md5':hashlib.md5(read(p)).hexdigest()}}
if a[0]=='lsjson' and os.environ.get('DENIED') and a[-1].startswith('archive_drive:'):
 sys.exit('invalid_grant private-provider-detail')
if a[0]=='lsjson':
 import json
 from pathlib import Path
 t=Path(local(a[-1]))
 if '--stat' in a:
  r=row(t,t.parent)
  if os.environ.get('BAD_UPLOAD'):r['Hashes']={'md5':'0'*32}
  print(json.dumps(r))
 elif not t.is_dir():sys.exit(3)
 else:print(json.dumps([row(p,t) for p in sorted(t.rglob('*') if '--recursive' in a else t.glob('*')) if p.is_file()]))
elif a[0]=='cat':
 b=read(local(a[-1]))
 if '--offset' in a:
  o=int(a[a.index('--offset')+1]);b=b[o:o+int(a[a.index('--count')+1])]
 sys.stdout.buffer.write(b)
elif a[0]=='mkdir':os.makedirs(local(a[1]),exist_ok=True)
elif a[0] in('copyto','moveto'):
 s,d=local(a[1]),local(a[2]);os.makedirs(os.path.dirname(d),exist_ok=True)
 if a[0]=='moveto':os.replace(s,d)
 else:
  with open(d,'wb') as f:f.write(read(s))
elif a[0]=='lsf':print('\\n'.join(p+'/' for p in sorted(os.listdir(local(a[1])))))
elif a[0]=='purge':
 import shutil
 shutil.rmtree(local(a[1]))
else:sys.exit('unexpected rclone command '+a[0])
'''


class DriveMediaArchiveTest(unittest.TestCase):
    def setUp(self) -> None:
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.source = self.root / 'hssource/media/wp-content'
        self.drive = self.root / 'archive_drive/archive/site-media'
        self.drive.mkdir(parents=True)
        self.long_name = 'a' * 130 + '-кириллица "quoted" name.png'
        self.media = {
            'uploads/2026/09/cover.png': b'PNG-COVER-' * 200,
            f'uploads/2026/09/{self.long_name}': b'LONG-NAME-' * 60,
            'uploads/2026/09/empty.png': b'',
            'uploads/2026/12/new.webp': b'WEBP-NEW-' * 100,
        }
        for name, data in self.media.items():
            self.put(name, data)
        rclone = self.root / 'rclone'
        rclone.write_text(RCLONE)
        rclone.chmod(0o755)
        self.config = self.root / 'drive.conf'
        self.config.write_text('# synthetic\n')
        self.config.chmod(0o600)
        self.env = {
            **{k: v for k, v in os.environ.items() if not k.startswith('HS_')},
            'PATH': f"{self.root}:{os.environ['PATH']}",
            'REMOTES': str(self.root),
            'HS_S3_RCLONE_BIN': str(rclone),
            'HS_S3_PYTHON_BIN': sys.executable,
            'HS_S3_USE_RCLONE_SOURCE': '1',
            'HS_S3_TEST_MODE': '1',
            'HS_S3_STAGING_DIR': str(self.root / 'staging'),
            'HS_S3_MAX_SHARD_BYTES': '3000',
            'HS_S3_SOURCE_REMOTE': 'hssource:media/wp-content',
            'HS_S3_BACKUP_REMOTE': 'archive_drive:archive/site-media',
            'HS_S3_BACKUP_RCLONE_CONFIG': str(self.config),
            'HS_S3_RESTORE_SAMPLE': 'uploads/2026/09/cover.png',
        }

    def put(self, name: str, data: bytes) -> None:
        path = self.source / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(data)

    def snapshot(self, **env: str) -> subprocess.CompletedProcess:
        return subprocess.run(['bash', str(BACKUP / 's3-snapshot.sh')], env={**self.env, **env},
                              capture_output=True, text=True, timeout=60)

    def restore(self, sample: str) -> tuple[subprocess.CompletedProcess, Path]:
        output = self.root / 'restored'
        output.unlink(missing_ok=True)
        result = subprocess.run(
            [sys.executable, str(BACKUP / 'drive_media_archive.py'), 'restore-sample',
             '--backup-remote', self.env['HS_S3_BACKUP_REMOTE'], '--sample', sample, '--output', str(output)],
            env=self.env, capture_output=True, text=True, timeout=60)
        return result, output

    def manifest(self) -> dict:
        return json.loads((self.drive / 'manifests/latest-shards.json').read_text())

    def test_denied_drive_stops_before_source_scan_without_leaking_provider_response(self) -> None:
        result = self.snapshot(DENIED='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('listed source', result.stdout)
        self.assertNotIn('private-provider-detail', result.stderr)
        self.assertIn('Drive authorization', result.stderr)
        self.assertEqual(list(self.drive.iterdir()), [])

    def test_every_stored_file_restores_byte_for_byte(self) -> None:
        result = self.snapshot()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('S3 snapshot verified', result.stdout)
        self.assertEqual(self.manifest()['file_count'], len(self.media))
        for name, data in self.media.items():
            with self.subTest(name=name[:40]):
                restored, output = self.restore(name)
                self.assertEqual(restored.returncode, 0, restored.stderr)
                self.assertEqual(output.read_bytes(), data)

    def test_dry_run_leaves_the_archive_untouched(self) -> None:
        result = self.snapshot(HS_S3_DRY_RUN='1')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(list(self.drive.iterdir()), [])
        self.assertNotIn('S3 snapshot verified', result.stdout)

    def test_change_replaces_only_its_shard_and_keeps_the_previous_copy(self) -> None:
        self.assertEqual(self.snapshot().returncode, 0)
        before = {p.name: p.read_bytes() for p in (self.drive / 'shards').iterdir()}
        self.put('uploads/2026/12/new.webp', b'REPLACED-' * 90)
        result = self.snapshot()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('to_build=1', result.stdout)
        after = {p.name: p.read_bytes() for p in (self.drive / 'shards').iterdir()}
        changed = {name for name in before if before[name] != after[name]}
        self.assertTrue(changed and all('2026__12' in name for name in changed))
        kept = {p.name: p.read_bytes() for p in (self.drive / 'versions').rglob('*') if p.is_file()}
        self.assertEqual(kept, {name: before[name] for name in kept})
        self.assertLessEqual(changed, set(kept))
        self.assertEqual(self.restore('uploads/2026/12/new.webp')[1].read_bytes(), b'REPLACED-' * 90)

    def test_unverified_upload_never_replaces_the_good_shard(self) -> None:
        self.assertEqual(self.snapshot().returncode, 0)
        manifest = self.manifest()
        self.put('uploads/2026/12/new.webp', b'REPLACED-' * 90)
        result = self.snapshot(BAD_UPLOAD='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('S3 snapshot verified', result.stdout)
        self.assertEqual(self.manifest(), manifest)
        restored, output = self.restore('uploads/2026/12/new.webp')
        self.assertEqual(restored.returncode, 0, restored.stderr)
        self.assertEqual(output.read_bytes(), self.media['uploads/2026/12/new.webp'])

    def test_corrupted_archive_fails_the_restore(self) -> None:
        self.assertEqual(self.snapshot().returncode, 0)
        for shard in (self.drive / 'shards').glob('*.tar'):
            shard.write_bytes(shard.read_bytes().replace(b'PNG-COVER-', b'BAD-COVER-', 1))
        result, output = self.restore('uploads/2026/09/cover.png')
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(output.exists())

    def test_retention_removes_only_expired_versions(self) -> None:
        def version(days: int) -> Path:
            stamp = time.strftime('%Y%m%dT%H%M%SZ', time.gmtime(time.time() - days * 86400))
            path = self.drive / 'versions' / stamp
            path.mkdir(parents=True)
            (path / 'old.tar').write_bytes(b'version')
            return path

        expired, recent = version(91), version(89)
        self.assertEqual(self.snapshot(HS_S3_RETENTION_DAYS='90').returncode, 0)
        self.assertTrue(expired.exists(), 'retention must stay off by default')
        result = self.snapshot(HS_S3_RETENTION_DAYS='90', HS_S3_APPLY_RETENTION='1')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse(expired.exists())
        self.assertTrue(recent.exists())
        restored, output = self.restore('uploads/2026/09/cover.png')
        self.assertEqual(restored.returncode, 0, restored.stderr)
        self.assertEqual(output.read_bytes(), self.media['uploads/2026/09/cover.png'])

    def test_restore_drill_compares_the_drive_copy_with_the_source(self) -> None:
        self.assertEqual(self.snapshot().returncode, 0)
        for tool in ['restic', 'docker']:
            (self.root / tool).write_text(MOCK)
            (self.root / tool).chmod(0o755)

        def drill() -> subprocess.CompletedProcess:
            return subprocess.run(
                ['bash', str(BACKUP / 'restore-drill.sh')], capture_output=True, text=True, timeout=60,
                env={**self.env, 'CALLS': str(self.root / 'calls'), 'HS_RESTIC_REPOSITORY': '/synthetic/restic',
                     'HS_RESTIC_PASSWORD_FILE': '/synthetic/password', 'HS_DB_BACKUP_GLOB': '*/wordpress.sql.gz'})

        result = drill()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('Restore drill passed', result.stdout)
        self.put('uploads/2026/09/cover.png', b'CHANGED-SINCE-BACKUP')
        result = drill()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('differs from original source', result.stderr)

    def test_empty_source_and_readable_config_are_refused_before_any_write(self) -> None:
        (self.root / 'hssource/empty/wp-content').mkdir(parents=True)
        result = self.snapshot(HS_S3_SOURCE_REMOTE='hssource:empty/wp-content')
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('S3 source is empty', result.stderr)
        self.config.chmod(0o644)
        result = self.snapshot()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('must be a readable private file (0600)', result.stderr)
        self.assertEqual(list(self.drive.iterdir()), [])


if __name__ == '__main__':
    unittest.main()
