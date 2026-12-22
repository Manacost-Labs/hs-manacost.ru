#!/usr/bin/env python3
"""Run every tests/test_*.py module in its own process, several at a time."""
from concurrent.futures import ThreadPoolExecutor, as_completed
import os
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
TIMEOUT = 600
# Modules run at once and compare whole folders. Do not write caches there.
ENV = {**os.environ, "PYTHONDONTWRITEBYTECODE": "1"}


def run(module):
    try:
        result = subprocess.run([sys.executable, "-m", "unittest", "discover", "-s", "tests", "-p", module, "-v"],
                                cwd=ROOT, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True,
                                errors="replace", timeout=TIMEOUT, env=ENV)
    except subprocess.TimeoutExpired as error:
        # Python hands back the partial output as bytes, even in text mode.
        shown = error.output.decode(errors="replace") if isinstance(error.output, bytes) else error.output or ""
        return 0, False, f"{shown}\n{module} did not finish in {TIMEOUT} seconds"
    counts = re.findall(r"^Ran (\d+) tests? in", result.stdout, re.M)
    # A module that lost its tests must fail, not pass silently.
    count = int(counts[-1]) if counts else 0
    return count, result.returncode == 0 and count > 0, result.stdout


def main(workers):
    modules = sorted(path.name for path in (ROOT / "tests").glob("test_*.py"))
    total, failed = 0, []
    with ThreadPoolExecutor(workers) as pool:
        jobs = {pool.submit(run, module): module for module in modules}
        for job in as_completed(jobs):
            count, passed, output = job.result()
            total += count
            if not passed:
                failed.append(jobs[job])
                print(output, flush=True)
            else:
                for line in re.findall(r"^.* \.\.\. skipped .*$", output, re.M):
                    print(line, flush=True)
    print(f"Ran {total} tests in {len(modules)} modules, {workers} at a time")
    if failed or not modules:
        print(f"FAILED: {', '.join(sorted(failed)) or 'no test modules found'}")
        return 1
    return 0


if __name__ == "__main__":
    # The server is shared: a local gate never takes more than three cores.
    cores = os.cpu_count() or 1
    sys.exit(main(cores if os.environ.get("GITHUB_ACTIONS") else min(cores, 3)))
