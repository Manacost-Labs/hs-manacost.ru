"""One disposable renderer per Colab kernel. Only immutable assets are preloaded."""

import os
import subprocess
import sys
from pathlib import Path

ready = None


def environment():
    return dict(
        os.environ,
        HS_GL_BACKEND="egl",
        HS_DATA="/content/hs-assets/OSX",
        __EGL_VENDOR_LIBRARY_FILENAMES="/content/nvidia.json",
        OPENBLAS_NUM_THREADS="1",
        OMP_NUM_THREADS="1",
    )


def prepare(stage):
    global ready
    if ready is None or ready.poll() is not None:
        ready = subprocess.Popen(
            [sys.executable, Path(stage) / "worker.py", "--standby"],
            cwd=stage,
            env=environment(),
            stdin=subprocess.PIPE,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
            start_new_session=True,
        )


def consume(job, count):
    global ready
    process, ready = ready, None
    if process is None or process.poll() is not None:
        return
    try:
        if count == 1:
            process.communicate((str(job) + "\n").encode(), timeout=90)
    except (subprocess.TimeoutExpired, BrokenPipeError):
        # The regular batch worker retries any card without a done marker.
        pass
    finally:
        if process.poll() is None:
            process.kill()
        process.wait()
        process.stdin.close()
