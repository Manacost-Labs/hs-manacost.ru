#!/usr/bin/env python3
"""Release aged local media only after both S3 copies can be read back."""

from __future__ import annotations

import hashlib
import json
import os
import re
import subprocess
import sys
import tempfile
import time
from pathlib import Path


EXTENSIONS = {".avif", ".bmp", ".gif", ".heic", ".heif", ".ico", ".jpeg", ".jpg", ".png", ".svg", ".tif", ".tiff", ".webp"}

# These versioned renditions must remain local for origin format negotiation
# and the anonymous mobile cover selection. The copy stage still backs up both.
RETAINED_LOCAL_MEDIA = (
    "2026/12/reno-chernoknizhnik-696x353.manacost-mobile-v1.png",
    "2026/12/reno-chernoknizhnik-696x353.manacost-mobile-v1.png.webp",
)

# WordPress keeps the media library in year/month folders. Plugins own the other
# upload folders (card library, archetypes) and link a picture only while its
# file is on disk, so those folders stay local.
MEDIA_LIBRARY_FOLDER = re.compile(r"\d{4}")

# Copies that differ need an owner decision; a failed read may heal by itself.
DIFFERS = "differs"
UNREADABLE = "unreadable"
RECHECK_SECONDS = {DIFFERS: 30 * 86400, UNREADABLE: 86400}


def digest_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def digest_remote(rclone: str, remote: str) -> str | None:
    with tempfile.TemporaryDirectory(prefix="hs-s3-restore-") as temporary:
        restored = Path(temporary) / "image"
        result = subprocess.run(
            [rclone, "copyto", remote, str(restored), "--contimeout", "10s", "--timeout", "60s", "--retries", "2"],
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
            check=False,
            timeout=180,
        )
        if result.returncode != 0 or not restored.is_file():
            return None
        return digest_file(restored)


def eligible_files(directory: Path, minimum_age: int, *, media_library: bool = True):
    cutoff = time.time() - minimum_age
    retained = {directory / relative for relative in RETAINED_LOCAL_MEDIA}
    for root, folders, files in os.walk(directory, followlinks=False):
        folders[:] = [name for name in folders if not (Path(root) / name).is_symlink()]
        if media_library and Path(root) == directory:
            folders[:] = [name for name in folders if MEDIA_LIBRARY_FOLDER.fullmatch(name)]
            continue
        for name in files:
            path = Path(root) / name
            if path in retained or path.suffix.lower() not in EXTENSIONS or path.is_symlink():
                continue
            try:
                stat = path.stat()
            except FileNotFoundError:
                continue
            if stat.st_mtime < cutoff and stat.st_size > 0:
                yield stat.st_mtime, path


def load_held(state: Path) -> dict[str, list]:
    """Read files held by earlier runs. A lost or damaged list only repeats checks."""
    try:
        held = json.loads(state.read_text())
    except FileNotFoundError:
        return {}
    except (OSError, ValueError, RecursionError) as error:
        print(f"held list is unreadable, starting over: {error}", file=sys.stderr)
        return {}
    if not isinstance(held, dict):
        return {}
    return {
        key: entry
        for key, entry in held.items()
        if isinstance(entry, list)
        and len(entry) == 4
        and all(type(number) is int and 0 <= number < 2**63 for number in entry[:3])
        and entry[3] in (DIFFERS, UNREADABLE)
    }


def save_held(state: Path, held: dict[str, list]) -> None:
    temporary = state.with_name(f"{state.name}.tmp")
    try:
        temporary.write_text(json.dumps(held))
        temporary.replace(state)
    except OSError as error:
        print(f"held list was not saved: {error}", file=sys.stderr)


def is_waiting(entry: list | None, path: Path, now: float) -> bool:
    """Tell whether an unchanged held file was already checked recently."""
    if entry is None:
        return False
    size, mtime_ns, checked_at, reason = entry
    try:
        stat = path.stat(follow_symlinks=False)
    except FileNotFoundError:
        return False
    return (stat.st_size, stat.st_mtime_ns) == (size, mtime_ns) and 0 <= now - checked_at < RECHECK_SECONDS[reason]


def forget_stored_copy(store: Path, address: str) -> None:
    """Drop what nginx keeps for this address, see ops/nginx/media-negotiation/http.conf.

    It was fetched before the local file appeared: an older image or its absence.
    """
    name = hashlib.md5(b"v1:" + os.fsencode(address), usedforsecurity=False).hexdigest()
    (store / name[-1] / name[-3:-1] / name).unlink(missing_ok=True)


def clean_one(path: Path, source: Path, primary: str, backup: str, rclone: str) -> tuple[bool, str | None]:
    """Release one verified file. Return whether it was removed and why it is held."""
    relative = path.relative_to(source).as_posix()
    primary_object = f"{primary.rstrip('/')}/{relative}"
    backup_object = f"{backup.rstrip('/')}/{relative}"
    try:
        original_stat = path.stat(follow_symlinks=False)
        if not path.is_file() or path.is_symlink():
            return False, None
        local_digest = digest_file(path)
        for label, remote in (("primary S3", primary_object), ("backup restore", backup_object)):
            remote_digest = digest_remote(rclone, remote)
            if remote_digest != local_digest:
                reason = UNREADABLE if remote_digest is None else DIFFERS
                print(f"held: {label} {reason}: {relative}", file=sys.stderr)
                return False, reason
        current_stat = path.stat(follow_symlinks=False)
        if (
            original_stat.st_ino != current_stat.st_ino
            or original_stat.st_dev != current_stat.st_dev
            or original_stat.st_size != current_stat.st_size
            or original_stat.st_mtime_ns != current_stat.st_mtime_ns
            or original_stat.st_ctime_ns != current_stat.st_ctime_ns
            or digest_file(path) != local_digest
        ):
            print(f"held: local file changed during verification: {relative}", file=sys.stderr)
            return False, None
        store = Path(os.environ.get("HS_S3_IMAGE_STORE", "/data/hs-media-cache"))
        # Both folders are published under their own names.
        forget_stored_copy(store, f"/wp-content/{source.name}/{relative}")
        path.unlink()
        return True, None
    except subprocess.TimeoutExpired as error:
        print(f"held: S3 read timed out: {relative}: {error}", file=sys.stderr)
        return False, UNREADABLE
    except (OSError, ValueError) as error:
        print(f"held: local verification failed: {relative}: {error}", file=sys.stderr)
        return False, None


def main() -> int:
    if os.environ.get("HS_S3_DELETE_LOCAL") != "1":
        return 0
    rclone = os.environ.get("HS_S3_RCLONE_BIN", "/usr/bin/rclone")
    minimum_age = int(os.environ.get("HS_S3_RETENTION_DAYS", "7")) * 86400
    limit = int(os.environ.get("HS_S3_CLEANUP_LIMIT", "100"))
    if minimum_age < 86400 or not 1 <= limit <= 500:
        print("invalid media retention or cleanup limit", file=sys.stderr)
        return 2
    state = Path(os.environ.get("HS_S3_HELD_STATE", "/var/lib/hs-manacost-s3-offload/held.json"))
    mappings = (
        ("HS_S3_UPLOADS_DIR", "HS_S3_REMOTE_UPLOADS", "HS_S3_BACKUP_UPLOADS", "/var/www/koloda/data/www/hs-manacost.ru/wp-content/uploads", "ovh:hs-manacost-media-3az/wp-content/uploads", "ovh:hs-manacost-backups-3az/media-offload/wp-content/uploads"),
        ("HS_S3_WEBPC_DIR", "HS_S3_REMOTE_WEBPC", "HS_S3_BACKUP_WEBPC", "/var/www/koloda/data/www/hs-manacost.ru/wp-content/uploads-webpc", "ovh:hs-manacost-media-3az/wp-content/uploads-webpc", "ovh:hs-manacost-backups-3az/media-offload/wp-content/uploads-webpc"),
    )
    previously_held = load_held(state)
    held = {}
    candidates = []
    waiting = 0
    now = time.time()
    for source_key, primary_key, backup_key, source_default, primary_default, backup_default in mappings:
        source = Path(os.environ.get(source_key, source_default))
        if not source.is_dir() or source.is_symlink():
            continue
        primary = os.environ.get(primary_key, primary_default)
        backup = os.environ.get(backup_key, backup_default)
        primary_bucket = primary.split(":", 1)[1].split("/", 1)[0] if ":" in primary else primary
        backup_bucket = backup.split(":", 1)[1].split("/", 1)[0] if ":" in backup else backup
        if primary_bucket == backup_bucket:
            print("primary and backup must use different buckets", file=sys.stderr)
            return 2
        media_library = source_key == "HS_S3_UPLOADS_DIR"
        for mtime, path in eligible_files(source, minimum_age, media_library=media_library):
            key = str(path)
            entry = previously_held.get(key)
            if entry is not None:
                held[key] = entry
            if is_waiting(entry, path, now):
                waiting += 1
            else:
                # Repeated checks go last, so they never delay files not seen before.
                candidates.append((entry is not None, mtime, path, source, primary, backup))
    removed = 0
    batch = sorted(candidates)[:limit]
    for _, _, path, source, primary, backup in batch:
        held.pop(str(path), None)
        # The entry describes the file as it was before the check, so a later change is noticed.
        try:
            stat = path.stat(follow_symlinks=False)
        except FileNotFoundError:
            continue
        released, reason = clean_one(path, source, primary, backup, rclone)
        removed += released
        if reason:
            held[str(path)] = [stat.st_size, stat.st_mtime_ns, int(time.time()), reason]
    save_held(state, held)
    print(f"verified local media removed={removed} checked={len(batch)} waiting={waiting}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
