import hashlib
import importlib.util
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('rector_ratchet', Path(__file__).resolve().parents[1] / 'ops/code-quality/rector-ratchet.py')
ratchet = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ratchet)


class RectorRatchetTests(unittest.TestCase):
    def test_new_proposal_or_changed_source_cannot_reuse_legacy_exception(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'a.php'
            source.write_text('<?php echo 1;')
            proposal = {'file': 'a.php', 'diff': 'legacy proposal'}
            baseline = {'entries': [{'path': 'a.php', 'source_sha256': hashlib.sha256(source.read_bytes()).hexdigest(),
                                     'diff_sha256': hashlib.sha256(proposal['diff'].encode()).hexdigest()}]}
            self.assertEqual([], ratchet.compare(root, [proposal], baseline))
            self.assertEqual([], ratchet.compare(root, [], baseline))
            self.assertEqual(['a.php'], ratchet.compare(root, [{**proposal, 'diff': 'new debt'}], baseline))
            source.write_text('<?php echo 2;')
            self.assertEqual(['a.php'], ratchet.compare(root, [proposal], baseline))

    def test_a_damaged_cache_costs_a_second_run_and_a_real_failure_stays_one(self):
        stub = """#!/bin/sh
echo run >>runs
[ ! -e .artifacts/rector/damaged ] && [ ! -e broken ] || exit 1
echo '{"totals": {"errors": 0}, "file_diffs": []}'
"""
        for damaged, broken, status, runs in ((False, False, 0, 1), (True, False, 0, 2), (True, True, 2, 2)):
            with self.subTest(damaged=damaged, broken=broken), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                for folder in ('ops/code-quality', 'config', 'vendor/bin', '.artifacts/rector'):
                    (root / folder).mkdir(parents=True)
                script = shutil.copy(spec.origin, root / 'ops/code-quality/rector-ratchet.py')
                (root / 'config/rector-baseline.json').write_text('{"entries": []}')
                (root / 'vendor/bin/rector').write_text(stub)
                (root / 'vendor/bin/rector').chmod(0o755)
                for flag, name in ((damaged, '.artifacts/rector/damaged'), (broken, 'broken')):
                    if flag:
                        (root / name).touch()
                result = subprocess.run([sys.executable, script], cwd=root, capture_output=True, text=True)
                self.assertEqual(status, result.returncode, result.stderr)
                self.assertEqual(runs, (root / 'runs').read_text().count('run'))
