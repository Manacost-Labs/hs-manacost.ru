"""The cleanup command must target only the current worktree's test stack."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class IntegrationIsolationTests(unittest.TestCase):
    def test_reused_stacks_load_each_refreshed_page_without_a_previous_shared_install(self):
        for suite in ('assemble', 'bg-heroes', 'bg-timewarp', 'editor-toolbar', 'matchups'):
            with self.subTest(suite=suite), tempfile.TemporaryDirectory() as temporary:
                root = Path(temporary)
                scripts = root / 'ops/integration'
                scripts.mkdir(parents=True)
                for script in ('scope.sh', suite + '.sh'):
                    shutil.copyfile(ROOT / 'ops/integration' / script, scripts / script)
                (root / 'tests').symlink_to(ROOT / 'tests')
                (root / 'wordpress/plugins').mkdir(parents=True)
                (root / 'wordpress/mu-plugins').symlink_to(ROOT / 'wordpress/mu-plugins')
                # The toolbar also copies the regular plugins, irrelevant to PHP loading here.
                for plugin in (ROOT / 'wordpress/plugins').iterdir():
                    if plugin.is_dir():
                        (root / 'wordpress/plugins' / plugin.name).mkdir()
                fixture = root / '.artifacts/integration'
                mu = fixture / 'site/wp-content/mu-plugins'
                for name in ('hs-soft-nav', 'hs-manacost-site-header', 'manacost-color-scheme'):
                    (mu / name).mkdir(parents=True)
                (mu.parent / 'plugins').mkdir()
                (fixture / 'runtime.env').touch()
                # Stop at the first container command after the real copy steps.
                docker = root / 'docker'
                docker.write_text('#!/bin/sh\n[ "$1" = info ] || exit 77\n')
                docker.chmod(0o700)
                result = subprocess.run(['bash', scripts / (suite + '.sh'), '--reuse'],
                                        env={'PATH': f'{root}:/usr/bin:/bin'}, capture_output=True, text=True, timeout=15)
                self.assertEqual(77, result.returncode, result.stderr)
                page = 'bg-timewarp' if suite == 'editor-toolbar' else suite
                load = subprocess.run(['php', '-r', 'define("ABSPATH", __DIR__); require "page.php"; require "seo.php";'],
                                      cwd=mu / ('hs-' + page), capture_output=True, text=True, timeout=5)
                self.assertEqual(0, load.returncode, load.stderr)

    def test_two_worktrees_have_separate_cleanup_targets(self):
        names = []
        with tempfile.TemporaryDirectory() as temporary:
            base = Path(temporary)
            for number in range(2):
                root = base / str(number)
                (root / 'ops/integration').mkdir(parents=True)
                (root / '.artifacts/integration').mkdir(parents=True)
                (root / '.artifacts/integration/runtime.env').touch()
                for name in ['scope.sh', 'stop.sh']:
                    shutil.copyfile(ROOT / 'ops/integration' / name, root / 'ops/integration' / name)
                binary = root / 'bin'
                binary.mkdir()
                log = root / 'docker.json'
                fake = binary / 'docker'
                fake.write_text(f'#!{sys.executable}\nimport json,os,sys\nfrom pathlib import Path\n'
                                "if sys.argv[1:] != ['info']:\n"
                                " Path(os.environ['QUALITY_DOCKER_LOG']).write_text(json.dumps(sys.argv[1:]))\n")
                fake.chmod(0o700)
                subprocess.run(['bash', str(root / 'ops/integration/stop.sh')], check=True,
                               env={**os.environ, 'PATH': str(binary) + os.pathsep + os.environ['PATH'],
                                    'QUALITY_DOCKER_LOG': str(log)})
                argv = json.loads(log.read_text())
                name = argv[argv.index('--project-name') + 1]
                self.assertRegex(name, r'^hs-manacost-integration-[a-f0-9]{12}$')
                self.assertNotEqual(name, 'hs-manacost-integration')
                names.append(name)
            self.assertNotEqual(names[0], names[1])


if __name__ == '__main__':
    unittest.main()
