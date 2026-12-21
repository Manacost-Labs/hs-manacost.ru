"""Install EGL dependencies concurrently with the runtime upload."""

import json
import subprocess
import sys
from pathlib import Path

import google.colab  # noqa: F401

subprocess.run(
    [
        sys.executable,
        "-m",
        "pip",
        "install",
        "-q",
        "moderngl",
        "UnityPy==1.25.4",
        "fonttools",
        "pillow",
        "lz4",
        "texture2ddecoder",
        "etcpak",
        "astc_encoder_py",
        "imageio-ffmpeg",
    ],
    check=True,
    timeout=140,
)
lib = next(Path("/usr/lib64-nvidia").glob("libEGL_nvidia.so*"))
Path("/content/nvidia.json").write_text(
    json.dumps({"file_format_version": "1.0.0", "ICD": {"library_path": str(lib)}})
)
Path("/content/hs-assets/OSX").mkdir(parents=True, exist_ok=True)
print("FAST_READY")
