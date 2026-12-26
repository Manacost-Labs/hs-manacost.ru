"""One private Colab session for successive immutable batches."""

import argparse
import fcntl
import hashlib
import json
import os
import re
import secrets
import shutil
import subprocess
import sys
import tarfile
import tempfile
import time
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone
from http.client import HTTPException
from pathlib import Path

from bundle_cache import COMMON, definitions, inventory, prefetch, valid
from rapid import (
    FULL,
    HERE,
    OB,
    PATCH,
    SIZES,
    catalog,
    plan,
    require,
    stage,
    unpack,
    verify,
)

ROOT = FULL.parents[1] / "rapid"
CLI = Path.home() / ".local/bin/colab"
SESSION = ROOT / "session"
# Pictures of the site as they are in the storage now, see ops/nginx/card-renders.
SITE = "http://127.0.0.1:18197/v1/renders"
ASSETS = {
    OB / "code.tgz": "a1bb13ba59e6a27e9713e3a094910c6bf5acf6833843d97dc36d1506218e6bfb",
    FULL
    / "init.py": "b30d8ff430eb6575a859f3b108a16af8f944b40ab46498e5f6130d1475618675",
    FULL
    / "frame.patch": "73a3e17a99f4877e074ef8ab4a7981397dd8a41f21770c9bd0651143231b99c8",
    PATCH
    / "cost.patch.py": "a42cdde5d0b0701958e5a4677ed37d708d923463e9908c30fbe84fd05a676fd6",
    PATCH
    / "stat.inc": "caf0fc8034b1e623c2545421708324fb5d6ef38f5db939474e150399bcaa0e03",
    PATCH
    / "updated.json": "c762e6e4392c0aa1f285367393f1a5cdf1227046cb908de4c1baaae1966f4cf7",
}


def digest(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()


def receive(target, expected, download):
    tmp = target.with_suffix(".part")
    for attempt in range(3):
        tmp.unlink(missing_ok=True)
        try:
            download(tmp)
            if digest(tmp) == expected:
                tmp.replace(target)
                return
        except (subprocess.SubprocessError, OSError):
            pass
        if attempt < 2:
            time.sleep(2**attempt)
    raise RuntimeError("download failed checksum, retry same job")


class SessionLost(RuntimeError):
    pass


def cli(action, *args, timeout=180):
    session = SESSION.read_text()
    require(re.fullmatch("hsrapid[a-f0-9]{12}", session), "invalid session")
    result = subprocess.run(
        [CLI, action, "-s", session, *args],
        text=True,
        capture_output=True,
        check=False,
        timeout=timeout,
    )
    if result.returncode:
        output = result.stdout + "\n" + result.stderr
        if f"Session '{session}' not found." in output or (
            action == "exec"
            and f"Session '{session}' appears to be lost (404/401). Cleaning up."
            in output
        ):
            if action == "stop":
                return ""
            raise SessionLost("Colab session expired")
        if action in ("upload", "download") and any(
            message in output
            for message in (
                "File or directory not found:",
                "401 Client Error",
                "404 Client Error",
            )
        ):
            # A missing file alone never warrants another GPU assignment.
            cli("status", timeout=30)
        if action in ("exec", "upload", "download") and any(
            msg in output
            for msg in (
                "ReadTimeout",
                "Connection reset",
                "502 Bad Gateway",
                "503 Service Unavailable",
                "504 Gateway",
            )
        ):
            raise ConnectionError("transient Colab error")
        if action == "new" and "Allocation refused" in result.stderr + result.stdout:
            SESSION.unlink()
            raise RuntimeError("Colab GPU allocation refused; queue retained")
        # Never echo kernel output or provider responses containing credentials.
        raise RuntimeError(f"Colab {action} failed ({result.returncode})")
    return result.stdout


def execute(path, timeout):
    return cli("exec", "-f", path, "--timeout", str(timeout), timeout=timeout + 45)


def stop(*, replacing=False):
    if SESSION.exists():
        cli("stop", timeout=90)
        SESSION.unlink()
    if not replacing:
        (ROOT / "window").unlink(missing_ok=True)


def pack():
    entries = inventory(ROOT / "inventory.json")
    cache = ROOT / "seed"
    cache.mkdir(exist_ok=True)
    names = {n for n in COMMON if entries[n][0] <= 131072}
    names.update(n for n in entries if n.startswith("carddef_"))
    prefetch(cache, names, entries)
    print("packed", len(names))


def upload_runtime(ids):
    entries = inventory(ROOT / "inventory.json")
    with tarfile.open(ROOT / "runtime.tar", "w") as archive:
        for path in [
            *ASSETS,
            HERE / "worker.py",
            HERE / "bundle_cache.py",
            HERE / "hs_standby.py",
            ROOT / "inventory.json",
        ]:
            archive.add(path, "ob-code.tgz" if path.name == "code.tgz" else path.name)
        if not ids:
            archive.addfile(tarfile.TarInfo("standby"))
        remaining = 8 * 1024**2
        names = COMMON.copy()
        if ids and (ROOT / "seed").exists():
            with tarfile.open(OB / "code.tgz") as source:
                names.update(
                    definitions(
                        json.load(source.extractfile("index/bundles.json")), set(ids)
                    )
                    & entries.keys()
                )
        for name in sorted(names, key=lambda n: (entries[n][0], n)):
            path = ROOT / "seed" / name
            if (
                path.exists()
                and entries[name][0] <= remaining
                and valid(path.read_bytes(), entries[name])
            ):
                archive.add(path, "hs-assets/OSX/" + name)
                remaining -= entries[name][0]
    send_runtime(ROOT / "runtime.tar")


def send_runtime(path):
    def send(piece):
        for attempt in range(3):
            try:
                cli("upload", piece, "/content/" + piece.name, timeout=60)
                return
            except (ConnectionError, subprocess.TimeoutExpired):
                if attempt == 2:
                    raise
                time.sleep(2**attempt)

    with tempfile.TemporaryDirectory(dir=path.parent) as tmp:
        raw = path.read_bytes()
        pieces = [Path(tmp) / "runtime.sha256"]
        pieces[0].write_text(hashlib.sha256(raw).hexdigest())
        for i in range(4):
            part = Path(tmp) / f"runtime.{i}"
            part.write_bytes(raw[i * len(raw) // 4 : (i + 1) * len(raw) // 4])
            pieces.append(part)
        with ThreadPoolExecutor(4) as pool:
            list(pool.map(send, pieces))


def warm(ids=()):
    require(not SESSION.exists(), "use the existing session or close it first")
    if not ids:
        (ROOT / "window").unlink(missing_ok=True)
    SESSION.write_text("hsrapid" + secrets.token_hex(6))
    cli("new", "--gpu", "T4", "--high-mem", timeout=120)
    try:
        with ThreadPoolExecutor(2) as pool:
            upload = pool.submit(upload_runtime, ids)
            require(
                "FAST_READY" in execute(HERE / "bootstrap.py", 180), "environment setup"
            )
            upload.result()
        require("FAST_INIT" in execute(HERE / "start.py", 240), "renderer init")
    except BaseException:
        stop()
        raise
    print("READY", SESSION.read_text(), flush=True)


def submit(request):
    for attempt in range(3):
        try:
            cli("upload", request, "/content/rapid.json")
            return execute(HERE / "remote.py", 1200)
        except (ConnectionError, subprocess.TimeoutExpired):
            if attempt == 2:
                raise
            time.sleep(2**attempt)


def transfer(request, archive, remote):
    key = digest(request)
    for attempt in range(2):
        if not SESSION.exists():
            warm(remote)
        try:
            result = submit(request)
            match = re.search(
                r"^COMPLETE " + key + r" ([0-9a-f]{64}) ([0-9.]+)$",
                result,
                re.MULTILINE,
            )
            require(match, "incomplete remote batch, retry same job")
            print("remote seconds", match[2], flush=True)
            receive(
                archive,
                match[1],
                lambda tmp: cli(
                    "download", f"/content/{key}/out.zip", tmp, timeout=300
                ),
            )
            break
        except SessionLost:
            stop(replacing=True)
            if attempt:
                raise
    match = re.search(r"^BUNDLES ([0-9]+)$", result, re.MULTILINE)
    if match:
        print("bundles", match[1], flush=True)


def cache_key(card):
    key = [list(ASSETS.values()), digest(HERE / "worker.py"), card]
    return hashlib.sha256(json.dumps(key, sort_keys=True).encode()).hexdigest()


def picture(cid, name):
    with urllib.request.urlopen(f"{SITE}/{cid}/{name}", timeout=30) as answer:
        return answer.read()


def reuse(cards, target):
    published = FULL.parent / "publish-20261220"
    current = json.loads(
        (
            HERE.parents[1] / "wordpress/mu-plugins/hs-card-library/renders.json"
        ).read_bytes()
    )
    original = catalog()
    hashes = {}
    if (published / "new-files.json").exists() and digest(
        published / "new-files.json"
    ) == "d876bd0afbdca21ad9c486191d7f6ef45a14ee6396b67397c8724f3a8c72e382":
        hashes = json.loads((published / "new-files.json").read_bytes())

    def copy(cid):
        entry = ROOT / "cache" / cache_key(cards[cid])
        if entry.exists():
            record = json.loads(entry.read_bytes())
            require(re.fullmatch("[0-9a-f]{64}", record["job"]), "invalid cache key")
            source = ROOT / record["job"] / "files" / cid
            expected = record["files"]
        elif original.get(cid) == cards[cid] and cid + "/normal.webp" in hashes:
            source = None
            expected = {f: hashes[cid + "/" + f][0] for f in SIZES}
        else:
            return None
        try:
            contents = {
                f: (source / f).read_bytes() if source else picture(cid, f)
                for f in SIZES
            }
        except (OSError, HTTPException):
            return None
        if not all(
            hashlib.sha256(data).hexdigest() == expected[f]
            for f, data in contents.items()
        ):
            return None
        if (
            not entry.exists()
            and current.get(cid)
            != hashlib.sha1(contents["normal.webp"]).hexdigest()[:12] + "#frame404"
        ):
            return None
        (target / cid).mkdir(exist_ok=True, parents=True)
        for f, data in contents.items():
            (target / cid / f).write_bytes(data)
        return cid

    with ThreadPoolExecutor(8) as pool:
        return set(pool.map(copy, cards)) - {None}


def run(job, payload):
    cards = payload["cards"]
    article = payload["article"]
    target = job / "files"
    archive = job / "out.zip"
    if not target.exists():
        temp = job / "assembling"
        temp.mkdir(exist_ok=True)
        request = job / "remote.json"
        if not request.exists() or (not archive.exists() and not payload["force"]):
            hits = set() if article or payload["force"] else reuse(cards, temp)
            pending = {cid: c for cid, c in cards.items() if cid not in hits}
            tmp = job / "remote.tmp"
            request_data = {
                k: payload[k]
                for k in ("worker", "article", "lanes", "force", "highlights")
            }
            tmp.write_text(json.dumps(dict(request_data, cards=pending)))
            tmp.replace(request)
        remote = json.loads(request.read_bytes())["cards"]
        print("GPU", len(remote), "cached", len(cards) - len(remote), flush=True)
        if remote:
            if not archive.exists():
                transfer(request, archive, remote)

            with tempfile.TemporaryDirectory(dir=job) as directory:
                part = Path(directory) / "part"
                unpack(archive, part, remote, article)
                shutil.copytree(part, temp, dirs_exist_ok=True)
        versions = verify(temp, cards, article)
        temp.rename(target)
    else:
        versions = verify(target, cards, article)
    manifest = {
        str(p.relative_to(target)): digest(p)
        for cid in cards
        for p in (target / cid).glob("*.webp")
    }
    receipt = job / "verified.json"
    if receipt.exists():
        require(json.loads(receipt.read_bytes()) == manifest, "file drift")
    if not article:
        stage(job, cards, versions)
        cache = ROOT / "cache"
        cache.mkdir(exist_ok=True)
        for cid, card in cards.items():
            tmp = cache / "entry.tmp"
            tmp.write_text(
                json.dumps(
                    {
                        "job": job.name,
                        "files": {f: digest(target / cid / f) for f in SIZES},
                    }
                )
            )
            tmp.replace(cache / cache_key(card))
    if not receipt.exists():
        tmp = job / "verified.tmp"
        tmp.write_text(json.dumps(manifest, sort_keys=True))
        tmp.replace(receipt)
    print("verified", len(cards), job, flush=True)


def schedule(patch_time):
    patch = datetime.fromisoformat(patch_time)
    require(patch.tzinfo is not None, "patch time needs an explicit UTC offset")
    start = int(patch.timestamp()) - 900
    require(start > time.time(), "less than 15 minutes left, use warm now")
    unit = f"hs-card-warm-{start}"
    subprocess.run(
        [
            "systemd-run",
            "--user",
            "--collect",
            "--unit",
            unit,
            "--on-calendar="
            + datetime.fromtimestamp(start, timezone.utc).strftime(
                "%Y-%m-%d %H:%M:%S UTC"
            ),
            sys.executable,
            str(HERE / "dispatch.py"),
            "window",
            str(start + 8100),
        ],
        check=True,
        timeout=15,
    )


def window(lock, deadline):
    require(0 < deadline - time.time() <= 8100, "expired or invalid patch window")
    warm()
    marker = ROOT / "window"
    owner = f"{deadline} {SESSION.read_text()}"
    marker.write_text(owner)
    fcntl.flock(lock, fcntl.LOCK_UN)
    try:
        time.sleep(max(0, deadline - time.time()))
    finally:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if marker.exists() and marker.read_text() == owner:
            stop()


def in_window():
    marker = ROOT / "window"
    if not marker.exists():
        return False
    deadline, _, owner = marker.read_text().partition(" ")
    return deadline.isdecimal() and int(deadline) > time.time() and bool(owner)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument(
        "action",
        choices=[
            "prepare",
            "run",
            "warm",
            "stop",
            "resume",
            "pack",
            "schedule",
            "window",
        ],
    )
    parser.add_argument("input", nargs="?")
    parser.add_argument("--lanes", type=int, choices=[1, 2, 3, 4], default=4)
    parser.add_argument("--force", action="store_true")
    parser.add_argument("--article", action="store_true")
    parser.add_argument("--keep-warm", action="store_true")
    args = parser.parse_args()
    os.umask(0o077)
    ROOT.mkdir(exist_ok=True, mode=0o700)
    lock = (ROOT / "lock").open("a")
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    if args.action == "stop":
        return stop()
    for path, sha in ASSETS.items():
        require(digest(path) == sha, f"asset drift {path.name}")
    if args.action == "schedule":
        return schedule(args.input)
    if args.action == "window":
        return window(lock, int(args.input))
    if args.action == "pack":
        return pack()
    if args.action == "warm":
        return warm()
    require(args.input, "supply JSON file or resume key")
    if args.action == "resume":
        require(re.fullmatch("[a-f0-9]{64}", args.input), "job key")
        job = ROOT / args.input
        require(digest(job / "plan.json") == job.name, "job drift")
        payload = json.loads((job / "plan.json").read_bytes())
    else:
        require(
            Path(args.input).stat().st_size <= 96 * 1024**2,
            "split large portrait batch",
        )
        changes = json.loads(Path(args.input).read_bytes())
        cards = plan(catalog(), changes, args.article)
        payload = {
            "cards": cards,
            "changes": changes,
            "article": args.article,
            "lanes": args.lanes,
            "force": secrets.token_hex(8) if args.force else "",
            "highlights": {
                cid: row["highlight"]
                for cid, row in zip(cards, changes)
                if "highlight" in row
            },
            "worker": digest(HERE / "worker.py"),
        }
        raw = json.dumps(payload, ensure_ascii=False).encode()
        job = ROOT / hashlib.sha256(raw).hexdigest()
        job.mkdir(exist_ok=True)
        tmp = job / "plan.tmp"
        tmp.write_bytes(raw)
        tmp.replace(job / "plan.json")
    print("queued", job.name, len(payload["cards"]), flush=True)
    if args.action == "prepare":
        return
    require(
        payload["worker"] == digest(HERE / "worker.py"), "worker changed, re-prepare"
    )
    start = time.monotonic()
    try:
        run(job, payload)
        print("elapsed seconds", round(time.monotonic() - start, 2))
    finally:
        if not args.keep_warm and not in_window():
            stop()


if __name__ == "__main__":
    main()
