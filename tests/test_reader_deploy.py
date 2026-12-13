"""Exercise the installed Reader rollout without real service or deployment paths."""
import importlib.util
import io
import os
from pathlib import Path
import tarfile
import tempfile
import unittest
from unittest.mock import call, patch

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('reader_deploy', ROOT / 'ops/ci/deploy-reader.py')
deploy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(deploy)

OLD, FIRST, NEXT = ('a' * 40, 'b' * 40, 'c' * 40)


def archive(files, mtime=0):
    stream = io.BytesIO()
    with tarfile.open(fileobj=stream, mode='w') as bundle:
        for name, value in files.items():
            entry = tarfile.TarInfo(name)
            entry.mtime = mtime
            if value is None:
                entry.type = tarfile.SYMTYPE
                entry.linkname = '../outside'
            else:
                entry.size = len(value)
            bundle.addfile(entry, io.BytesIO(value or b''))
    return stream.getvalue()


class ReaderRollout(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        base = Path(temp.name)
        self.stage, self.prod = base / 'stage', base / 'prod'
        for app in [self.stage, self.prod]:
            old = app / 'releases' / OLD
            old.mkdir(parents=True)
            (old / 'server.js').write_text('previous')
            (app / 'current').symlink_to(old)
        self.source = archive({'server.js': b'current', 'http.js': b'new route',
                               'package.json': b'{}', 'package-lock.json': b'{}'})
        self.modules = archive({'node_modules/pkg/index.js': b'locked'})
        for name, value in [('STAGING', self.stage), ('PRODUCTION', self.prod),
                            ('OWNER', os.getuid())]:
            self.enterContext(patch.object(deploy, name, value))
        self.dependencies = self.enterContext(patch.object(deploy, 'dependencies', return_value=self.modules))
        self.systemctl = self.enterContext(patch.object(deploy.subprocess, 'run'))
        self.check = self.enterContext(patch.object(deploy, 'healthy', return_value=True))

    def release(self, env, sha=FIRST):
        deploy.release(env, sha, self.source, os.getgid())

    def test_promotes_the_staged_files_even_after_next_staging_run(self):
        self.release('staging')
        first = self.source
        self.source = archive({'server.js': b'next', 'http.js': b'next', 'package.json': b'{}',
                               'package-lock.json': b'{}'})
        self.release('staging', NEXT)
        with self.assertRaises(RuntimeError):
            self.release('production', FIRST)
        self.source = first
        self.release('production')
        self.assertEqual((self.prod / 'current/server.js').read_bytes(), b'current')
        self.assertEqual((self.prod / 'current/node_modules/pkg/index.js').read_bytes(), b'locked')
        self.assertEqual((self.prod / 'previous').resolve().name, OLD)
        self.assertEqual(self.dependencies.call_count, 2)
        self.assertEqual((self.prod / 'current/server.js').stat().st_mode & 0o777, 0o440)

    def test_same_code_without_service_interruptions_and_exact_staging_receipt(self):
        self.release('staging')
        self.release('production')
        with self.assertRaises((RuntimeError, FileNotFoundError)):
            self.release('production', NEXT)
        self.source = archive({'server.js': b'current', 'http.js': b'new route',
                               'package.json': b'{}', 'package-lock.json': b'{}'}, 99999)
        self.release('staging', NEXT)
        self.release('production', NEXT)
        self.release('production', NEXT)
        self.assertEqual(self.systemctl.call_count, 2)
        self.assertEqual(self.dependencies.call_count, 1)
        self.assertEqual((self.prod / 'previous').resolve().name, OLD)

    def test_rejects_mutated_staging_build(self):
        self.release('staging')
        module = self.stage / 'current/node_modules/pkg/index.js'
        module.chmod(0o640)
        module.write_bytes(b'changed')
        module.chmod(0o440)
        with self.assertRaises(RuntimeError):
            self.release('production')
        self.assertEqual((self.prod / 'current').resolve().name, OLD)

    def test_failed_health_check_restores_only_previous_binary_and_blocks_promotion(self):
        self.check.side_effect = [True, False, True]
        with self.assertRaises(RuntimeError):
            self.release('staging')
        self.assertEqual(self.systemctl.call_count, 4)
        self.assertEqual((self.stage / 'current').resolve().name, OLD)
        with self.assertRaises((RuntimeError, FileNotFoundError)):
            self.release('production')
        self.check.side_effect = None
        self.release('staging')
        self.release('production')
        self.assertEqual((self.prod / 'current').resolve().name, FIRST)

    def test_failed_production_restart_restores_current_and_keeps_staging(self):
        self.release('staging')
        self.systemctl.side_effect = [OSError('start-limit-hit'), None, None, None]
        with self.assertRaises(OSError):
            self.release('production')
        self.assertEqual((self.stage / 'current').resolve().name, FIRST)
        self.assertEqual((self.prod / 'current').resolve().name, OLD)
        self.assertEqual(deploy.TARGETS['production'].group, 'manacost-reader')
        self.assertEqual(self.systemctl.call_args_list, [
            call(['/usr/bin/systemctl', 'restart', 'manacost-reader-staging.service'], check=True, timeout=60),
            *(call(['/usr/bin/systemctl', action, 'manacost-reader-production.service'], check=True, timeout=60)
              for action in ('restart', 'stop', 'reset-failed', 'restart'))])

    def test_requires_existing_service_at_current_before_switch(self):
        self.check.return_value = False
        with self.assertRaises(RuntimeError):
            self.release('staging')
        self.systemctl.assert_not_called()
        self.assertEqual((self.stage / 'current').resolve().name, OLD)

    def test_interrupted_switch_recovers_predecessor_before_retry(self):
        self.systemctl.side_effect = KeyboardInterrupt
        with self.assertRaises(KeyboardInterrupt):
            self.release('staging')
        self.assertEqual((self.stage / 'ci-pending').resolve().name, OLD)
        self.assertFalse((self.stage / 'ci-verified' / FIRST).exists())
        self.systemctl.reset_mock(side_effect=True)
        self.check.reset_mock()
        (self.stage / 'current.next').symlink_to(self.stage / 'releases' / OLD)
        self.release('staging')
        self.assertEqual([c.args[0][1] for c in self.systemctl.call_args_list],
                         ['stop', 'reset-failed', 'restart', 'restart'])
        self.assertEqual(self.check.call_args_list[0],
                         call('staging', self.stage / 'releases' / OLD, previous=True))
        self.assertFalse((self.stage / 'ci-pending').is_symlink())
        self.assertEqual((self.stage / 'previous').resolve().name, OLD)
        self.assertEqual((self.stage / 'current').resolve().name, FIRST)

    def test_rejects_writeable_or_symlinked_build_and_invalid_sha(self):
        for bad in ['../bad', 'd' * 39, 'D' * 40]:
            with self.assertRaises(RuntimeError):
                self.release('staging', bad)
        self.release('staging')
        js = self.stage / 'current/http.js'
        js.chmod(0o664)
        with self.assertRaises(RuntimeError):
            self.release('production')
        js.parent.chmod(0o750)
        js.unlink()
        js.symlink_to(self.stage / 'current/server.js')
        with self.assertRaises(RuntimeError):
            self.release('production')
        self.assertEqual((self.prod / 'current').resolve().name, OLD)

    def test_health_requires_status_partition_and_no_store(self):
        with patch.object(deploy, 'HTTPConnection') as connect:
            response = connect.return_value.getresponse.return_value
            response.status = 401
            response.getheader.return_value = 'private, no-store'
            self.assertTrue(deploy.probe('staging', 'GET', '/reader-api/v1/me'))
            self.assertFalse(deploy.probe('staging', 'POST', '/reader-auth/email', True))
            response.status = 403
            self.assertTrue(deploy.probe('staging', 'POST', '/reader-auth/email', True))
            response.getheader.return_value = 'public'
            self.assertFalse(deploy.probe('staging', 'POST', '/reader-auth/email', True))

    def test_rejects_untrusted_archives_and_release_links(self):
        for name, value in [('../escape', b'data'), ('/absolute', b'data'), ('server.js', None),
                            ('node_modules/pkg', None), ('.env', b'bad')]:
            with self.subTest(name=name), self.assertRaises(RuntimeError):
                deploy.unpack(archive({name: value}), self.stage / 'releases', False)
        (self.stage / 'current').unlink()
        (self.stage / 'current').symlink_to(self.prod / 'releases' / OLD)
        with self.assertRaises(RuntimeError):
            self.release('staging')
        self.systemctl.assert_not_called()


class ReaderPipeline(unittest.TestCase):
    def test_helper_is_installed_and_verified_before_any_activation(self):
        wrapper = (ROOT / 'ops/ci/hs-manacost-ci-deploy').read_text()
        installer = (ROOT / 'ops/ci/install-deploy-helper.sh').read_text()
        path = '/usr/local/lib/hs-manacost/deploy-reader.py'
        self.assertIn(path, installer)
        self.assertIn('/usr/bin/python3 -I ' + path, wrapper)
        self.assertLess(wrapper.index('Deployment workspace must be clean'), wrapper.index(path))
        self.assertLess(wrapper.index(path), wrapper.index('backup_root='))
        for workflow in ['deploy-staging', 'promote-production']:
            pipeline = (ROOT / '.github/workflows' / (workflow + '.yml')).read_text()
            self.assertLess(pipeline.index('cmp --silent ops/ci/deploy-reader.py ' + path),
                            pipeline.index('sudo /usr/local/sbin/hs-manacost-ci-deploy'))
