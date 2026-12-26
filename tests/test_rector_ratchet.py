import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parents[1] / 'ops/code-quality/rector-ratchet.py'


class RectorRatchetTests(unittest.TestCase):
    def test_only_a_complete_and_clean_report_passes(self):
        clean = {'totals': {'errors': 0, 'changed_files': 0}}
        proposed = {'totals': {'errors': 0, 'changed_files': 1}}
        for report, code, status in (
            (clean, 0, 0),  # Rector omits file_diffs if there are no proposals.
            ({**clean, 'file_diffs': []}, 0, 0),
            ({**clean, 'errors': [], 'changed_files': []}, 0, 0),
            ({**clean, 'errors': [{'message': 'failed to process'}]}, 0, 2),
            ({**clean, 'changed_files': ['a.php']}, 0, 2),
            ({'totals': {'errors': False, 'changed_files': 0}}, 0, 2),
            ({**proposed, 'file_diffs': [{'file': 'a.php', 'diff': 'change'}]}, 2, 1),
            (proposed, 2, 2),
            ({'totals': {'errors': 0}}, 0, 2),
            ({'totals': {'errors': 1, 'changed_files': 0}}, 0, 2),
            ({**clean, 'file_diffs': [{'file': 'a.php', 'diff': 'change'}]}, 0, 2),
            (clean, 2, 2),
            ('truncated', 0, 2),
        ):
            with self.subTest(report=report, code=code), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                for folder in ('ops/code-quality', 'vendor/bin'):
                    (root / folder).mkdir(parents=True)
                script = shutil.copy(SCRIPT, root / 'ops/code-quality')
                stub = root / 'vendor/bin/rector'
                output = json.dumps(report) if isinstance(report, dict) else report
                stub.write_text(f"#!/bin/sh\necho '{output}'\nexit {code}\n")
                stub.chmod(0o755)
                result = subprocess.run([sys.executable, script], cwd=root, capture_output=True, text=True)
                self.assertEqual(status, result.returncode, result.stderr)
                self.assertNotIn('Traceback', result.stderr)
                if status == 1:
                    self.assertIn('a.php', result.stdout)

    def test_a_damaged_cache_costs_a_second_run_and_a_real_failure_stays_one(self):
        stub = """#!/bin/sh
echo run >>runs
[ ! -e .artifacts/rector/damaged ] && [ ! -e broken ] || exit 1
echo '{"totals": {"errors": 0, "changed_files": 0}}'
"""
        for damaged, broken, status, runs in ((False, False, 0, 1), (True, False, 0, 2), (True, True, 2, 2)):
            with self.subTest(damaged=damaged, broken=broken), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                for folder in ('ops/code-quality', 'vendor/bin', '.artifacts/rector'):
                    (root / folder).mkdir(parents=True)
                script = shutil.copy(SCRIPT, root / 'ops/code-quality/rector-ratchet.py')
                (root / 'vendor/bin/rector').write_text(stub)
                (root / 'vendor/bin/rector').chmod(0o755)
                for flag, name in ((damaged, '.artifacts/rector/damaged'), (broken, 'broken')):
                    if flag:
                        (root / name).touch()
                result = subprocess.run([sys.executable, script], cwd=root, capture_output=True, text=True)
                self.assertEqual(status, result.returncode, result.stderr)
                self.assertEqual(runs, (root / 'runs').read_text().count('run'))
