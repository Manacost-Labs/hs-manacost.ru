"""Colab kernel entrypoint for the pinned frame404 runtime."""

import hashlib
import io
import runpy
import shutil
import sys
import tarfile
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

raw = b"".join(Path(f"/content/runtime.{i}").read_bytes() for i in range(4))
if hashlib.sha256(raw).hexdigest() != Path("/content/runtime.sha256").read_text():
    raise ValueError("runtime archive checksum")
with tarfile.open(fileobj=io.BytesIO(raw)) as archive:
    archive.extractall("/content", filter="data")
sys.path.insert(0, "/content")
import bundle_cache
import hs_standby

with ThreadPoolExecutor(1) as pool:
    entries = bundle_cache.inventory(Path("/content/inventory.json"))
    frames = pool.submit(
        bundle_cache.prefetch, bundle_cache.DATA, bundle_cache.COMMON, entries
    )
    runpy.run_path("/content/init.py")
    frames.result()
stage = Path(Path("/content/stagepath").read_text())
shutil.copy("/content/bundle_cache.py", stage / "bundle_cache.py")
if Path("/content/standby").exists():
    hs_standby.prepare(stage)
print("FAST_INIT")
