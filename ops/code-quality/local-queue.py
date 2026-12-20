"""Serialize heavy local make invocations in the shared Git directory."""
import calendar
import fcntl
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import time

SERVER = Path("/etc/cron.d/hs-manacost-healthcheck")
HEALTH = Path("/var/log/hs-manacost-healthcheck.log")


def busy(available_gib, memory_full, io_full, queue, utilization):
    # One observed PHPStan burst (~9 GiB) plus a production reserve.
    # PSI thresholds are rounded daily p95s, in percent over 60 seconds.
    return (available_gib < 16 or memory_full >= 1.5 or io_full >= 19
            or queue > 0 or utilization >= 75)


def psi(resource):
    for line in Path("/proc/pressure", resource).read_text().splitlines():
        if line.startswith("full "):
            return float(dict(item.split("=") for item in line.split()[1:])["avg60"])
    raise ValueError("missing full PSI")


def short_on_memory(scope, root, goal):
    # The PHPStan peak was measured for code-quality only. A child scope may
    # show "max" even when systemd applies MemoryHigh on an ancestor.
    if goal != "code-quality":
        return False
    while scope != root and root in scope.parents:
        for name in ("memory.high", "memory.max"):
            limit = scope / name
            if not limit.is_file():
                continue
            value = limit.read_text().strip()
            if value != "max" and int(value) - int((scope / "memory.current").read_text()) < 9 * 2**30:
                return True
        scope = scope.parent
    return False


def fpm_status():
    with HEALTH.open("rb") as stream:
        stream.seek(max(0, os.fstat(stream.fileno()).st_size - 32768))
        lines = stream.read(32768).splitlines()
    for line in reversed(lines):
        if b" fpm_status pool=php84 " not in line:
            continue
        stamp = time.strptime(line[:20].decode(), "%Y-%m-%dT%H:%M:%SZ")
        if not 0 <= time.time() - calendar.timegm(stamp) <= 150:
            break
        fields = dict(re.findall(rb"(\w+)=(\d+)", line))
        return int(fields[b"listen_queue"]), int(fields[b"utilization_pct"])
    raise ValueError("missing recent FPM sample")


def cpu_line():
    with open("/proc/stat", encoding="ascii") as stream:
        return stream.readline()


def cpu_busy():
    def ticks():
        # Include steal as unavailable time. Guest is already included in user/nice.
        fields = cpu_line().split()
        if fields[0] != "cpu" or len(fields) < 9:
            raise ValueError("invalid CPU counters")
        times = list(map(int, fields[1:9]))
        return sum(times), times[3] + times[4]

    try:
        total, idle = ticks()
        time.sleep(0.25)
        end, free = ticks()
        return end > total and (free - idle) * 5 <= end - total
    except (OSError, ValueError, IndexError):
        print("CPU counters unavailable. Keeping other pressure guards", file=sys.stderr)
        return False


def local_cpus(allowed):
    # The same subset across worktrees. Never add CPUs outside the caller's mask.
    return set(sorted(allowed)[:min(6, max(1, len(allowed) // 2))])


def saturated(goal):
    if cpu_busy():
        return True
    # A missing log must not remove independent host or ancestor safeguards.
    try:
        queue, utilization = fpm_status()
    except (OSError, KeyError, ValueError):
        print("FPM unavailable. Checking host and cgroup pressure", file=sys.stderr)
        queue, utilization = 0, 0
    try:
        root = Path("/sys/fs/cgroup")
        relative = Path("/proc/self/cgroup").read_text().strip().removeprefix("0::/")
        if short_on_memory((root / relative).resolve(), root, goal):
            return True
    except (OSError, ValueError):
        print("Cgroup counters unavailable", file=sys.stderr)
    try:
        available = next(int(line.split()[1]) for line in Path("/proc/meminfo").read_text().splitlines()
                         if line.startswith("MemAvailable:"))
        return busy(available / 1048576, psi("memory"), psi("io"), queue, utilization)
    except (OSError, KeyError, ValueError, StopIteration):
        print("Host counters unavailable. Keeping FPM check", file=sys.stderr)
        return queue > 0 or utilization >= 75


def main(argv):
    common = subprocess.check_output(["git", "rev-parse", "--git-common-dir"], text=True).strip()
    lock = os.open(Path(common) / "hs-local-checks.lock", os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    print("Waiting for the shared hs-manacost check slot", file=sys.stderr, flush=True)
    fcntl.flock(lock, fcntl.LOCK_EX)
    while SERVER.exists() and saturated(argv[-1]):
        print("Production under pressure. Deferring this check for 30 s", file=sys.stderr, flush=True)
        # A pressure-bound job must not hold up an eligible worktree.
        fcntl.flock(lock, fcntl.LOCK_UN)
        time.sleep(30)
        fcntl.flock(lock, fcntl.LOCK_EX)
    if SERVER.exists() and hasattr(os, "sched_setaffinity"):
        os.sched_setaffinity(0, local_cpus(os.sched_getaffinity(0)))
    if os.nice(0) < 15:
        os.nice(15 - os.nice(0))
    if shutil.which("ionice"):
        argv = ["ionice", "-c", "3", *argv]
    os.set_inheritable(lock, True)
    os.execvp(argv[0], argv)


if __name__ == "__main__":
    main(sys.argv[1:])
