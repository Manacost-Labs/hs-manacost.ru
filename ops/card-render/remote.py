"""Colab kernel entrypoint. A dropped connection can replay the same plan."""

import fcntl
import hashlib
import json
import os
import runpy
import sys
import time
from pathlib import Path


def run_batch():
    start = time.monotonic()
    raw = Path("/content/rapid.json").read_bytes()
    job = Path("/content") / hashlib.sha256(raw).hexdigest()
    job.mkdir(exist_ok=True)
    stage = Path("/content/stagepath").read_text()
    worker = Path(stage) / "worker.py"
    payload = json.loads(raw)
    if hashlib.sha256(worker.read_bytes()).hexdigest() != payload["worker"]:
        raise ValueError("restart warm session")
    ram = int(Path("/proc/meminfo").read_text().split()[1]) * 1024
    payload["rss"] = int((ram - 3 * 2**30) / payload["lanes"] * 0.85)
    if payload["rss"] < 5 * 2**30:
        raise MemoryError("reduce lanes")
    with (job / "lock").open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        (job / "plan.json").write_text(json.dumps(payload))
        env = dict(
            os.environ,
            HS_GL_BACKEND="egl",
            HS_DATA="/content/hs-assets/OSX",
            __EGL_VENDOR_LIBRARY_FILENAMES="/content/nvidia.json",
            OPENBLAS_NUM_THREADS="1",
            OMP_NUM_THREADS="1",
        )
        if not (job / "out.zip").exists():
            supervise = runpy.run_path(str(worker))["supervise"]
            supervise([sys.executable, worker, job], stage, env, 1150)
        with (job / "out.zip").open("rb") as f:
            print(
                "COMPLETE",
                job.name,
                hashlib.file_digest(f, "sha256").hexdigest(),
                round(time.monotonic() - start, 2),
            )


run_batch()
