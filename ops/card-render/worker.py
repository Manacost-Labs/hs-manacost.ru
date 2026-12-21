"""Runs only on Colab. Each process owns its EGL context and Unity asset cache."""

import json
import os
import signal
import subprocess
import sys
import time
import zipfile
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path


def supervise(command, cwd, env, timeout):
    with subprocess.Popen(command, cwd=cwd, env=env, start_new_session=True) as process:
        try:
            status = process.wait(timeout=timeout)
            if status:
                raise subprocess.CalledProcessError(status, command)
        except BaseException:
            try:
                os.killpg(process.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            process.wait()
            raise


def parallel(items, lanes, run):
    lanes = min(lanes, len(items))
    with ThreadPoolExecutor(lanes) as pool:
        return list(pool.map(run, [items[i::lanes] for i in range(lanes)]))


def encode(path, image, article):
    from PIL import Image

    path.mkdir(exist_ok=True)
    if article:
        image.save(path / "article.webp", quality=93, method=3)
    else:
        for w, quality in [(512, 90), (256, 85), (1200, None)]:
            if quality:
                thumb = image.resize(
                    (w, round(image.height * w / 1200)), Image.Resampling.LANCZOS
                )
                thumb.save(path / f"normal_{w}.webp", quality=quality, method=4)
            else:
                image.save(path / "normal.webp", lossless=True, quality=60, method=1)
    (path / "done").touch()


def portrait_image(encoded):
    import base64
    import io

    if not isinstance(encoded, str) or len(encoded) > 12_000_000:
        raise ValueError("portrait size")
    raw = base64.b64decode(encoded, validate=True)
    from PIL import Image

    with Image.open(io.BytesIO(raw), formats=["PNG"]) as im:
        if im.is_animated or min(im.size) < 256 or max(im.size) > 4096:
            raise ValueError("portrait dimensions")
        return im.convert("RGBA")


def install_portraits(module, batch):
    from types import SimpleNamespace

    original = module.portrait_texture

    def texture(cid):
        card = batch.get(cid, {})
        if "portrait_png" not in card:
            return original(cid)
        return SimpleNamespace(
            assets_file=SimpleNamespace(name="rapid-" + cid),
            object_reader=SimpleNamespace(path_id=card["dbf"]),
            image=portrait_image(card["portrait_png"]),
        )

    module.portrait_texture = texture


def render(job, ids):
    from bundle_cache import install
    from hsr import card

    install(card, ids)

    if job is None:
        import select

        card.cards()
        if not select.select([sys.stdin], [], [], 900)[0]:
            return
        path = sys.stdin.readline().strip()
        if not path:
            return
        job = Path(path)
    payload = json.loads((job / "plan.json").read_bytes())
    if not ids:
        ids = list(payload["cards"])
    card.cards().update(payload["cards"])
    install_portraits(card, payload["cards"])
    renderer = card.CardRenderer(time=0)
    previous = None
    with ThreadPoolExecutor(1) as encoder:
        for cid in ids:
            article = payload["article"]
            style = payload["highlights"].get(cid)
            image = renderer.render(
                cid,
                448 if article else 1200,
                premium=0,
                margin=0.14 if article else 0.04,
                highlight=style,
            )
            if previous:
                previous.result()
            previous = encoder.submit(encode, job / cid, image, article)
            if (
                int(Path("/proc/self/statm").read_text().split()[1]) * 4096
                > payload["rss"]
            ):
                break
        if previous:
            previous.result()


def batch(job):
    start = time.monotonic()
    plan = json.loads((job / "plan.json").read_bytes())

    def lane(ids):
        while ids:
            remaining = [cid for cid in ids if not (job / cid / "done").exists()]
            if not remaining:
                return
            result = subprocess.run(
                [sys.executable, __file__, str(job), *remaining],
                timeout=900,
                check=False,
            )
            ids = [cid for cid in remaining if not (job / cid / "done").exists()]
            if len(ids) == len(remaining):
                raise RuntimeError(f"no progress on {ids[0]} ({result.returncode})")

    parallel(list(plan["cards"]), plan["lanes"], lane)
    with zipfile.ZipFile(job / "out.part", "w") as archive:
        for cid in plan["cards"]:
            for path in (job / cid).glob("*.webp"):
                archive.write(path, str(path.relative_to(job)))
    os.replace(job / "out.part", job / "out.zip")
    print("RENDER_SECONDS", round(time.monotonic() - start, 2), flush=True)


if __name__ == "__main__":
    if sys.argv[1] == "--standby":
        render(None, [])
    elif len(sys.argv) > 2:
        render(Path(sys.argv[1]), sys.argv[2:])
    else:
        batch(Path(sys.argv[1]))
