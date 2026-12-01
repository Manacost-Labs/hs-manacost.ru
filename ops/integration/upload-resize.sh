#!/usr/bin/env bash
# Browser-side shrinking of oversized photos (hs-media-upload-accelerator) in a disposable WordPress.
set -euo pipefail
ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
cd "$ROOT_DIR"
# shellcheck source=ops/integration/scope.sh
source "$ROOT_DIR/ops/integration/scope.sh"
PROJECT_NAME=$(integration_project_name "$ROOT_DIR")
docker_command=(docker)
if ! docker info >/dev/null 2>&1; then docker_command=(sudo -n docker); fi
if [[ "${1:-}" != --reuse ]]; then
    if [[ -n $("${docker_command[@]}" ps --filter "label=com.docker.compose.project=$PROJECT_NAME" --format '{{.ID}}') ]]; then
        echo 'This worktree already has an active integration stack; use --reuse only for an owned fixture.' >&2
        exit 2
    fi
    trap '"$ROOT_DIR/ops/integration/stop.sh"' EXIT
    "$ROOT_DIR/ops/integration/start.sh"
fi
site="$ROOT_DIR/.artifacts/integration/site"
cp wordpress/mu-plugins/hs-media-upload-accelerator.php "$site/wp-content/mu-plugins/"
chmod 0644 "$site/wp-content/mu-plugins/hs-media-upload-accelerator.php"
# Fixtures need Pillow on the host (a 4000x3000 phone-like JPEG with EXIF rotation, a 1200x800 JPEG).
python3 tests/upload-resize/make-fixtures.py .artifacts/upload-resize
"${docker_command[@]}" run --rm --network host --ipc=host --cpus=1 --memory=1g --pids-limit=256 \
    -v "$ROOT_DIR:/work" -w /work \
    'mcr.microsoft.com/playwright@sha256:dcc5531e97840b9b5e794f2814476b21571c5124a3fca2267d73041f56e7580e' \
    node tests/upload-resize/browser.mjs
# The red marker sits at the stored top-left of each rotated fixture; as displayed (EXIF applied,
# like a browser) it must land in the corner the camera rotation implies.
python3 - <<'PY'
import json
from pathlib import Path
from urllib.parse import urlparse
from PIL import Image, ImageOps
report = json.loads(Path(".artifacts/upload-resize/report.json").read_text())
site = Path(".artifacts/integration/site")
expected = {"phone-portrait.jpg": "top-right", "phone-upside-down.jpg": "bottom-right", "small-rotated.jpg": "top-right"}
for name, corner in expected.items():
    image = ImageOps.exif_transpose(Image.open(site / urlparse(report["uploads"][name]["url"]).path.lstrip("/"))).convert("RGB")
    w, h = image.size
    points = {"top-left": (5, 5), "top-right": (w - 6, 5), "bottom-left": (5, h - 6), "bottom-right": (w - 6, h - 6)}
    red = [where for where, xy in points.items() if image.getpixel(xy)[0] > 200 and image.getpixel(xy)[1] < 60 and image.getpixel(xy)[2] < 60]
    if red != [corner]:
        raise SystemExit(f"{name}: red marker at {red}, expected {corner} ({w}x{h})")
    print(f"{name}: upright, {w}x{h}, marker {corner}")
PY
echo 'Upload resize integration: PASS'
