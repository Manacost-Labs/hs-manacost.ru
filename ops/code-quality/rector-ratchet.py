#!/usr/bin/env python3
"""Reject any proposed Rector change or incomplete dry-run report."""
import json
from pathlib import Path
import shutil
import subprocess
import sys


def rector(root):
    result = subprocess.run([str(root / 'vendor/bin/rector'), 'process', '--config', 'config/rector-quality.php',
                             '--dry-run', '--no-progress-bar', '--output-format=json'], cwd=root,
                            capture_output=True, text=True, timeout=180, check=False)
    return result, result.returncode in (0, 2) and bool(result.stdout.strip())


def main():
    root = Path(__file__).resolve().parents[2]
    result, complete = rector(root)
    if not complete:
        # A damaged cache may stop Rector. Only a clean start can blame the code.
        shutil.rmtree(root / '.artifacts/rector', ignore_errors=True)
        result, complete = rector(root)
    if not complete:
        print('Rector execution failed; inspect stderr', file=sys.stderr)
        print(result.stderr[-2000:], file=sys.stderr)
        return 2
    try:
        report = json.loads(result.stdout)
        totals = report['totals']
        # Rector omits file_diffs entirely when there is nothing to fix.
        proposals = report.get('file_diffs', [])
        if (type(totals['errors']) is not int or totals['errors'] != 0 or report.get('errors', []) != []
                or not isinstance(proposals, list)
                or type(totals['changed_files']) is not int or totals['changed_files'] != len(proposals)
                or result.returncode != (2 if proposals else 0)):
            raise ValueError
        files = [item['file'] for item in proposals]
        if report.get('changed_files', files) != files:
            raise ValueError
    except (KeyError, TypeError, ValueError):
        print('Rector reported errors or returned an incomplete report', file=sys.stderr)
        return 2
    print(json.dumps({'new_or_changed_debt': files, 'mode': 'dry-run; original files unchanged'}))
    return int(bool(files))


if __name__ == '__main__':
    raise SystemExit(main())
