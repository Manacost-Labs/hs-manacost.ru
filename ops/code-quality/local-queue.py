"""Bound local checks across linked worktrees and serialize access to each checkout."""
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


def lock_file(path):
    return os.open(path, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)


def lane_for(goal):
    return "preflight" if goal in ("check", "code-quality") else "suites"


def focused_check(common, checkout, legacy, prefix):
    if os.environ.get("HS_LOCAL_FOCUSED") != "1":
        return False
    quick = Path("ops/ci/quick-check.py")
    slot = lock_file(Path(common) / "hs-local-focused.lock")
    locks = checkout, slot, legacy
    try:
        if not admit("check", *locks, quick=quick):
            return False
        status = subprocess.call(prefix + ["python3", "-B", str(quick), "--preflight"], pass_fds=locks)
        if status not in (0, 77):
            sys.exit(status if status > 0 else 128 - status)
        return status == 0
    finally:
        # Retain checkout exclusion, but never wait for PHPStan in the focused slot.
        fcntl.flock(legacy, fcntl.LOCK_UN)
        os.close(slot)


def main(argv):
    commands = [argv]
    if "--then" in argv:
        split = argv.index("--then")
        commands = [argv[:split], argv[split + 1:]]
        if not all(commands) or [cmd[-1] for cmd in commands] != ["check", "code-quality"]:
            raise ValueError("Only check and code-quality may share one turn")
    goal = commands[0][-1]
    common, private = subprocess.check_output(
        ["git", "rev-parse", "--git-common-dir", "--absolute-git-dir"], text=True
    ).splitlines()
    # Do not let a second command in the same checkout occupy a shared slot
    # while waiting for its dependencies, node_modules or fixtures to be free.
    checkout = lock_file(Path(private) / "hs-worktree.lock")
    # Older checkouts take this lock exclusively for every job, including
    # PHPStan. Two PHPStan processes must never count the same memory reserve.
    legacy = lock_file(Path(common) / "hs-local-checks.lock")
    if SERVER.exists() and hasattr(os, "sched_setaffinity"):
        os.sched_setaffinity(0, local_cpus(os.sched_getaffinity(0)))
    if os.nice(0) < 15:
        os.nice(15 - os.nice(0))
    prefix = ["ionice", "-c", "3"] if shutil.which("ionice") else []
    if goal == "check" and focused_check(common, checkout, legacy, prefix):
        commands.pop(0)
        if not commands:
            return
        goal = commands[0][-1]
    slot = lock_file(Path(common) / f"hs-local-{lane_for(goal)}.lock")
    locks = (checkout, slot, legacy)
    admit(goal, *locks)
    for lock in locks:
        os.set_inheritable(lock, True)
    if len(commands) == 2:
        status = subprocess.call(prefix + commands[0], pass_fds=locks)
        if status:
            sys.exit(status if status > 0 else 128 - status)
        # Re-evaluate the larger PHPStan reserve before the second gate.
        # Keep our turn while healthy and yield all locks under pressure.
        if SERVER.exists() and saturated("code-quality"):
            defer(*locks)
            admit("code-quality", *locks)
    command = prefix + commands[-1]
    os.execvp(command[0], command)


def defer(checkout, slot, legacy):
    for lock in (legacy, slot, checkout):
        fcntl.flock(lock, fcntl.LOCK_UN)
    print("Production under pressure. Deferring this check for 30 s", file=sys.stderr, flush=True)
    time.sleep(30)


def admit(goal, checkout, slot, legacy, *, quick=None):
    lane = "focused" if quick else lane_for(goal)
    started = time.monotonic()
    print(f"Waiting for the shared {lane} slot", file=sys.stderr, flush=True)
    while True:
        fcntl.flock(checkout, fcntl.LOCK_EX)
        # Older quick runners ignore arguments and can succeed on an empty diff.
        # Check again after any pressure delay that released this checkout.
        if quick and (quick.is_symlink() or not quick.is_file()
                      or not re.search(rb"""['"]--preflight['"]""", quick.read_bytes())):
            return False
        fcntl.flock(slot, fcntl.LOCK_EX)
        fcntl.flock(legacy, fcntl.LOCK_SH)
        if not SERVER.exists() or not saturated(goal):
            break
        defer(checkout, slot, legacy)
    print(f"Admitted to {lane} after {time.monotonic() - started:.2f} s", file=sys.stderr, flush=True)
    return True


if __name__ == "__main__":
    main(sys.argv[1:])
