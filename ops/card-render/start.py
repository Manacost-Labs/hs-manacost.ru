"""Colab kernel entrypoint for the pinned frame404 runtime."""

import runpy
import tarfile

with tarfile.open("/content/runtime.tar") as archive:
    archive.extractall("/content", filter="data")
runpy.run_path("/content/init.py")
