#!/usr/bin/env python3
"""Run the named or all tests/test_*.py modules, each in its own process, several at a time."""
from concurrent.futures import ThreadPoolExecutor, as_completed
import os
from pathlib import Path
import re
import subprocess
import sys
import time

ROOT = Path(__file__).resolve().parents[2]
TIMEOUT = 600
# Start the longest modules first: a long one started last leaves the other cores
# idle. Every run ends with its slowest modules, so compare this list with them.
FIRST = ("test_cache_purge_opcache.py", "test_tooltip_dictionary.py", "test_availability_monitoring.py",
         "test_drive_media_archive.py", "test_nginx_traffic.py", "test_release_pipeline_speed.py", "test_edge38.py",
         "test_backup_verification.py", "test_local_image_optimizer_pipeline.py", "test_staging_media_diagnostic.py")
# Modules run at once and compare whole folders. Do not write caches there.
ENV = {**os.environ, "PYTHONDONTWRITEBYTECODE": "1"}


def run(module):
    started = time.monotonic()
    try:
        result = subprocess.run([sys.executable, "-m", "unittest", "discover", "-s", "tests", "-p", module, "-v"],
                                cwd=ROOT, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True,
                                errors="replace", timeout=TIMEOUT, env=ENV)
    except subprocess.TimeoutExpired as error:
        # Python hands back the partial output as bytes, even in text mode.
        shown = error.output.decode(errors="replace") if isinstance(error.output, bytes) else error.output or ""
        return 0, False, f"{shown}\n{module} did not finish in {TIMEOUT} seconds", TIMEOUT
    counts = re.findall(r"^Ran (\d+) tests? in", result.stdout, re.M)
    # A module that lost its tests must fail, not pass silently.
    count = int(counts[-1]) if counts else 0
    return count, result.returncode == 0 and count > 0, result.stdout, time.monotonic() - started


def order(names):
    return [name for name in FIRST if name in names] + sorted(names - set(FIRST))


def main(workers, names=()):
    modules = order(set(names) or {path.name for path in (ROOT / "tests").glob("test_*.py")})
    total, failed, times = 0, [], []
    with ThreadPoolExecutor(workers) as pool:
        jobs = {pool.submit(run, module): module for module in modules}
        for job in as_completed(jobs):
            count, passed, output, seconds = job.result()
            total += count
            times.append((seconds, jobs[job]))
            if not passed:
                failed.append(jobs[job])
                print(output, flush=True)
            else:
                for line in re.findall(r"^.* \.\.\. skipped .*$", output, re.M):
                    print(line, flush=True)
    print("Slowest:", ", ".join(f"{name} {seconds:.0f} s" for seconds, name in sorted(times, reverse=True)[:12]))
    print(f"Ran {total} tests in {len(modules)} modules, {workers} at a time")
    if failed or not modules:
        print(f"FAILED: {', '.join(sorted(failed)) or 'no test modules found'}")
        return 1
    return 0


if __name__ == "__main__":
    # The server is shared: a local gate never takes more than three cores. A disposable machine has them all,
    # and half of the modules mostly wait for the programs they start, so it runs one and a half per core.
    cores = os.cpu_count() or 1
    sys.exit(main(cores * 3 // 2 if os.environ.get("GITHUB_ACTIONS") else min(cores, 3), sys.argv[1:]))
