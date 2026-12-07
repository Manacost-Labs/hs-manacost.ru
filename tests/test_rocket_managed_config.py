import importlib.util
import os
import pwd
from unittest.mock import patch
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / 'ops/ci/refresh-rocket-config.py'


class ManagedConfigTests(unittest.TestCase):
    def setUp(self):
        spec = importlib.util.spec_from_file_location('managed_rocket', SCRIPT)
        self.mod = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(self.mod)

    def test_literal_only_and_duplicate_rejection(self):
        m = self.mod
        values = {**dict.fromkeys(m.STRINGS, b"'quoted\\\\value'"), **dict.fromkeys(m.FLAGS, b"0"),
                  **dict.fromkeys(m.ARRAYS, b"array(0 => 'a', 1 => 'b',)")}
        body = b''.join(b'$rocket_' + name + b' = ' + value + b';\n' for name, value in values.items())
        good = m.HEADER + body
        m.validate(good)
        for malformed in (good + b'hello();', good + body, good.replace(b"array(0", b"array($other"),
                          good.replace(b" = 0;", b" = 9;"), good.replace(b"$rocket_cookie_hash", b"$different"),
                          m.HEADER + b'$rocket_cookie_hash = "double";', good[:-2],
                          good.replace(b" = ", b"\x0b= "), good.replace(b"array(", b"array(\x0c")):
            with self.subTest(sample=malformed[-12:]), self.assertRaises(ValueError):
                m.validate(malformed)

    def test_safe_paths_reject_links(self):
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / 'config'
            original = Path(temp) / 'original'
            original.write_text('fixture')
            path.symlink_to(original)
            with self.assertRaises(ValueError):
                self.mod.checked_file(path)


    @unittest.skipUnless(os.geteuid() == 0, 'disposable OS permissions test needs root and site user')
    def test_apply_preserves_host_identity_and_allows_only_data_writes(self):
        try:
            pwd.getpwnam('koloda')
        except KeyError:
            self.skipTest('site service account missing')
        m = self.mod
        with tempfile.TemporaryDirectory() as temp:
            directory = Path(temp)
            directory.chmod(0o755)
            for host in m.HOSTS:
                (directory / (host + '.php')).write_text('prior')
            for name in m.DATA_FILES:
                (directory / name).write_text('{}')
            def render(host):
                values = {**dict.fromkeys(m.STRINGS, repr(host).encode()), **dict.fromkeys(m.FLAGS, b"0"),
                          **dict.fromkeys(m.ARRAYS, b"array()")}
                return m.HEADER + b''.join(b'$rocket_' + k + b' = ' + v + b';\n' for k, v in values.items())
            with patch.object(m, 'DIR', directory), patch.object(m, 'candidate', side_effect=render):
                self.assertEqual(m.reconcile(False), 1)
                self.assertEqual(m.reconcile(True), 0)
                self.assertEqual(m.reconcile(False), 0)
            for host in m.HOSTS:
                target = directory / (host + '.php')
                self.assertEqual(target.read_bytes(), render(host))
                self.assertEqual(target.stat().st_uid, 0)
                m.validate(target.read_bytes())
            as_site = ['/usr/sbin/runuser', '-u', 'koloda', '--']
            protected = [directory, directory / '.manacost-managed-config', *directory.glob('*.php')]
            for target in protected:
                subprocess.run([*as_site, '/usr/bin/test', '!', '-w', str(target)], check=True)
            for name in m.DATA_FILES:
                target = directory / name
                subprocess.run([*as_site, '/usr/bin/tee', str(target)], input=b'{"updated":true}',
                               stdout=subprocess.DEVNULL, check=True)
                self.assertEqual(target.read_bytes(), b'{"updated":true}')

    def test_admin_notice_uses_managed_health_and_fresh_current_host(self):
        result = subprocess.run(['php', str(ROOT/'tests/fixtures/rocket-managed-config.php'),
                                 str(ROOT/'wordpress/mu-plugins/hs-admin-rocket-managed-config.php')],
                                capture_output=True, text=True, timeout=5)
        self.assertEqual(result.returncode, 0, result.stderr)
