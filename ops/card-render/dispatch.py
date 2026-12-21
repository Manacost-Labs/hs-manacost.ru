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
import tarfile
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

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
ASSETS = {
    OB
    / "bootstrap.py": "64b1cdefa7f7d12ed263da0218bb394d299e5e433262ecd9637db90edd760f64",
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
        if action in ("exec", "upload", "download") and any(
            msg in result.stderr
            for msg in (
                "ReadTimeout",
                "Connection reset",
                "502 Bad Gateway",
                "503 Service Unavailable",
                "504 Gateway",
            )
        ):
            raise ConnectionError("transient Colab error")
        if action == "stop" and f"Session '{session}' not found." in result.stderr:
            return ""
        if action == "new" and "Allocation refused" in result.stderr:
            SESSION.unlink()
            raise RuntimeError("Colab GPU allocation refused; queue retained")
        # Never echo kernel output or provider responses containing credentials.
        raise RuntimeError(f"Colab {action} failed ({result.returncode})")
    return result.stdout


def execute(path, timeout):
    return cli("exec", "-f", path, "--timeout", str(timeout), timeout=timeout + 45)


def stop():
    if SESSION.exists():
        cli("stop", timeout=90)
        SESSION.unlink()


def warm():
    require(not SESSION.exists(), "use the existing session or close it first")
    SESSION.write_text("hsrapid" + secrets.token_hex(6))
    cli("new", "--gpu", "T4", "--high-mem", timeout=120)
    try:
        cli("upload", Path.home() / ".cache/huggingface/token", "/content/.hsr-access")
        require(
            "OB_READY 4364" in execute(OB / "bootstrap.py", 1200), "asset bootstrap"
        )
        with tarfile.open(ROOT / "runtime.tar", "w") as archive:
            for path in [*ASSETS, HERE / "worker.py"]:
                if path.name != "bootstrap.py":
                    archive.add(
                        path, "ob-code.tgz" if path.name == "code.tgz" else path.name
                    )
        cli("upload", ROOT / "runtime.tar", "/content/runtime.tar")
        require("INIT_OK" in execute(HERE / "start.py", 240), "renderer init")
    except BaseException:
        stop()
        raise
    print("READY", SESSION.read_text(), flush=True)


def cache_key(card):
    key = [list(ASSETS.values()), digest(HERE / "worker.py"), card]
    return hashlib.sha256(json.dumps(key, sort_keys=True).encode()).hexdigest()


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
            source = published / "new" / cid
            if not source.is_dir():
                source = Path("/srv/hs-cards/renders-s3") / cid
            expected = {f: hashes[cid + "/" + f][0] for f in SIZES}
        else:
            return None
        try:
            contents = {f: (source / f).read_bytes() for f in SIZES}
        except OSError:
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
            key = digest(request)
            if not archive.exists():
                if not SESSION.exists():
                    warm()
                for attempt in range(3):
                    try:
                        cli("upload", request, "/content/rapid.json")
                        result = execute(HERE / "remote.py", 1200)
                        break
                    except (ConnectionError, subprocess.TimeoutExpired):
                        if attempt == 2:
                            raise
                        time.sleep(2**attempt)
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
            import tempfile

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


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("action", choices=["prepare", "run", "warm", "stop", "resume"])
    parser.add_argument("input", nargs="?")
    parser.add_argument("--lanes", type=int, choices=[1, 2, 3, 4], default=2)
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
        if not args.keep_warm:
            stop()


if __name__ == "__main__":
    main()
