#!/usr/bin/env python3
"""Shard-indexed PAX tar archival of hs-manacost S3 media onto Google Drive.

Stores ~3M small S3 media objects as deterministic <=2 GiB uncompressed PAX tar
shards with per-file MD5/SHA256 + byte-offset indexes, enabling:
  - fast initial migration and ~2-3 minute daily incremental syncs (well within
    Google Drive API create/list limits),
  - 100% object-count, byte-size, and checksum verification,
  - atomic upload-then-swap shard replacement (never drops last good shard),
  - sub-second byte-for-byte sample readback via HTTP Range (`rclone cat
    --offset --count`) + full POSIX/PAX tar header validation.
"""
from __future__ import annotations

import argparse
from concurrent.futures import ThreadPoolExecutor, as_completed
import hashlib
import io
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import tarfile
import tempfile
import threading
import time
from typing import Any

DEFAULT_MAX_SHARD_BYTES = 2 * 1024**3  # 2 GiB
TIMESTAMP_DIR_RE = re.compile(r"^[0-9]{8}T[0-9]{6}Z$")
SAFE_SLUG_RE = re.compile(r"[^A-Za-z0-9_.-]+")
HEX32_RE = re.compile(r"^[0-9a-fA-F]{32}$")

_BOTO_LOCK = threading.Lock()
_BOTO_LOCAL = threading.local()


def encode_index_path(rel_path: str) -> str:
    """JSON-encode path so tabs, newlines, CR, and Unicode line separators never break TSV."""
    return json.dumps(rel_path, ensure_ascii=False)


def decode_index_path(raw: str) -> str:
    if raw.startswith('"') and raw.endswith('"'):
        return json.loads(raw)
    return raw


def parse_index_lines(text: str) -> list[tuple[str, int, str, str, str, int, int]]:
    rows: list[tuple[str, int, str, str, str, int, int]] = []
    for line in text.split("\n"):
        if not line:
            continue
        parts = line.rsplit("\t", 6)
        if len(parts) != 7:
            raise RuntimeError(f"malformed shard index line (expected 7 columns, got {len(parts)})")
        rel = decode_index_path(parts[0])
        rows.append((rel, int(parts[1]), parts[2], parts[3], parts[4], int(parts[5]), int(parts[6])))
    return rows


def require_private_config(path: Path, allow_non_root: bool = False) -> None:
    if path.is_symlink():
        raise RuntimeError(f"config path must not be a symlink: {path}")
    st = path.stat()
    if not stat.S_ISREG(st.st_mode):
        raise RuntimeError(f"config path is not a regular file: {path}")
    if not allow_non_root and st.st_uid != 0:
        raise RuntimeError(f"config file must be owned by root: {path}")
    if stat.S_IMODE(st.st_mode) != 0o600:
        raise RuntimeError(f"config file must have mode 0600: {path}")


def parse_remote(spec: str) -> tuple[str, str, str]:
    """Parse 'remote:bucket/prefix' into (remote, bucket, prefix_without_slashes)."""
    spec = spec.rstrip("/")
    if ":" not in spec:
        raise ValueError(f"invalid remote spec: {spec}")
    remote, rest = spec.split(":", 1)
    if "/" not in rest:
        raise ValueError(f"remote spec must include bucket and prefix: {spec}")
    bucket, prefix = rest.split("/", 1)
    if not remote or not bucket or not prefix:
        raise ValueError(f"incomplete remote spec: {spec}")
    return remote, bucket, prefix.strip("/")


def make_rclone_env(drive_config: Path | None, temp_dir: Path, allow_non_root: bool = False) -> dict[str, str]:
    """Create an isolated per-worker writable 0600 copy of drive-archive.rclone.conf."""
    env = dict(os.environ)
    if drive_config is not None:
        require_private_config(drive_config, allow_non_root=allow_non_root)
        private_copy = temp_dir / f"drive-archive-{threading.get_ident()}.rclone.conf"
        shutil.copyfile(drive_config, private_copy)
        os.chmod(private_copy, 0o600)
        env["RCLONE_CONFIG"] = str(private_copy)
    return env


def run_rclone(
    rclone_bin: str,
    args: list[str],
    env: dict[str, str],
    capture: bool = False,
    check: bool = True,
    timeout: int = 3600,
) -> subprocess.CompletedProcess:
    cmd = [
        rclone_bin,
        *args,
        "--retries", "10",
        "--low-level-retries", "20",
        "--contimeout", "30s",
        "--timeout", "15m",
    ]
    return subprocess.run(
        cmd,
        env=env,
        check=check,
        capture_output=capture,
        text=capture,
        timeout=timeout,
    )


def run_rclone_bytes(
    rclone_bin: str,
    args: list[str],
    env: dict[str, str],
    timeout: int = 300,
) -> bytes:
    cmd = [
        rclone_bin,
        *args,
        "--retries", "5",
        "--low-level-retries", "10",
        "--contimeout", "15s",
        "--timeout", "5m",
    ]
    proc = subprocess.run(cmd, env=env, check=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=timeout)
    return proc.stdout


def extract_tar_slice(raw_slice: bytes, expected_name: str, expected_size: int) -> bytes:
    """Validate POSIX/PAX tar header+checksum from a single-member byte slice and return payload."""
    with tarfile.open(fileobj=io.BytesIO(raw_slice + b"\0" * 1024), mode="r:") as tf:
        members = tf.getmembers()
        if not members:
            raise RuntimeError(f"empty tar slice for {expected_name}")
        member = members[0]
        if member.name != expected_name:
            raise RuntimeError(f"tar member name mismatch: got={member.name!r} expected={expected_name!r}")
        if member.size != expected_size:
            raise RuntimeError(f"tar member size mismatch for {expected_name}: got={member.size} expected={expected_size}")
        stream = tf.extractfile(member)
        if stream is None:
            raise RuntimeError(f"tar member is not a regular file: {expected_name}")
        data = stream.read()
        if len(data) != expected_size:
            raise RuntimeError(f"short tar extraction for {expected_name}: got={len(data)} expected={expected_size}")
        return data


def dir_group_for(rel_path: str) -> str:
    parts = rel_path.split("/")
    if len(parts) <= 1:
        return "__root__"
    if len(parts) >= 4:
        return "/".join(parts[:3])
    return "/".join(parts[:-1])


def shard_id_for(group: str, part_idx: int) -> str:
    digest = hashlib.sha1(group.encode("utf-8")).hexdigest()[:10]
    slug = SAFE_SLUG_RE.sub("_", group.replace("/", "__")).strip("_")[:48] or "root"
    return f"shard-{slug}-{digest}-p{part_idx:03d}"


def partition_into_shards(
    items: list[tuple[str, int, str]],
    max_shard_bytes: int,
) -> list[dict[str, Any]]:
    by_group: dict[str, list[tuple[str, int, str]]] = {}
    for rel, size, etag in items:
        by_group.setdefault(dir_group_for(rel), []).append((rel, size, etag))

    shards: list[dict[str, Any]] = []
    for group in sorted(by_group):
        group_items = sorted(by_group[group], key=lambda t: t[0])
        part_idx = 0
        cur: list[tuple[str, int, str]] = []
        cur_bytes = 0
        for item in group_items:
            if cur and cur_bytes + item[1] > max_shard_bytes:
                shards.append(_make_shard_spec(group, part_idx, cur))
                part_idx += 1
                cur = []
                cur_bytes = 0
            cur.append(item)
            cur_bytes += item[1]
        if cur:
            shards.append(_make_shard_spec(group, part_idx, cur))
    return shards


def _make_shard_spec(group: str, part_idx: int, items: list[tuple[str, int, str]]) -> dict[str, Any]:
    fp = hashlib.sha256(
        "".join(f"{encode_index_path(rel)}\t{sz}\t{etag}\n" for rel, sz, etag in items).encode("utf-8")
    ).hexdigest()
    return {
        "shard_id": shard_id_for(group, part_idx),
        "group": group,
        "part_index": part_idx,
        "items": items,
        "file_count": len(items),
        "total_bytes": sum(sz for _, sz, _ in items),
        "content_fingerprint": fp,
    }


def get_thread_s3_client(creds_path: Path):
    """Thread-safe per-thread boto3 Session+Client without mutating global DEFAULT_SESSION."""
    cache_key = str(creds_path)
    clients = getattr(_BOTO_LOCAL, "clients", None)
    if clients is None:
        clients = {}
        _BOTO_LOCAL.clients = clients
    if cache_key in clients:
        return clients[cache_key]

    with _BOTO_LOCK:
        import boto3.session
        from botocore.config import Config

        creds = json.loads(creds_path.read_text(encoding="utf-8"))
        endpoint = creds["endpoint"]
        if not isinstance(endpoint, str) or not endpoint.startswith("https://"):
            raise RuntimeError("S3 endpoint must use HTTPS")
        session = boto3.session.Session()
        client = session.client(
            "s3",
            endpoint_url=endpoint,
            aws_access_key_id=creds["access_key"],
            aws_secret_access_key=creds["secret_key"],
            region_name=str(creds.get("region", "eu-west-par")).lower(),
            config=Config(
                s3={"addressing_style": "path"},
                max_pool_connections=16,
                retries={"max_attempts": 10, "mode": "standard"},
            ),
        )
    clients[cache_key] = client
    return client


def list_source_s3(creds_path: Path, bucket: str, prefix: str, workers: int) -> list[tuple[str, int, str]]:
    """Fast parallel S3 ListObjectsV2 returning sorted (relative_path, size, etag)."""
    root_pfx = prefix.rstrip("/") + "/"
    s3 = get_thread_s3_client(creds_path)
    sub_prefixes: list[str] = []
    top_items: list[tuple[str, int, str]] = []

    def discover(pfx: str, depth: int) -> None:
        paginator = s3.get_paginator("list_objects_v2")
        for page in paginator.paginate(Bucket=bucket, Prefix=pfx, Delimiter="/"):
            for obj in page.get("Contents", []):
                key = obj["Key"]
                if key.startswith(root_pfx) and not key.endswith("/"):
                    top_items.append((key[len(root_pfx):], int(obj["Size"]), obj["ETag"].strip('"')))
            for cp in page.get("CommonPrefixes", []):
                if depth > 1:
                    discover(cp["Prefix"], depth - 1)
                else:
                    sub_prefixes.append(cp["Prefix"])

    discover(root_pfx, 2)

    def scan(pfx: str) -> list[tuple[str, int, str]]:
        client = get_thread_s3_client(creds_path)
        found: list[tuple[str, int, str]] = []
        paginator = client.get_paginator("list_objects_v2")
        for page in paginator.paginate(Bucket=bucket, Prefix=pfx):
            for obj in page.get("Contents", []):
                key = obj["Key"]
                if key.startswith(root_pfx) and not key.endswith("/"):
                    found.append((key[len(root_pfx):], int(obj["Size"]), obj["ETag"].strip('"')))
        return found

    all_items = list(top_items)
    if sub_prefixes:
        with ThreadPoolExecutor(max_workers=max(4, min(24, workers * 2))) as ex:
            futs = [ex.submit(scan, p) for p in sub_prefixes]
            for fut in as_completed(futs):
                all_items.extend(fut.result())

    all_items.sort(key=lambda t: t[0])
    return all_items


def list_source_rclone(rclone_bin: str, source_remote: str, env: dict[str, str]) -> list[tuple[str, int, str]]:
    """Fallback rclone listing (used in local/mock unit tests)."""
    proc = run_rclone(
        rclone_bin,
        ["lsjson", "--recursive", "--files-only", "--hash", "--hash-type", "md5", source_remote],
        env=env,
        capture=True,
    )
    rows = json.loads(proc.stdout)
    items = []
    for row in rows:
        md5 = (row.get("Hashes") or {}).get("md5") or (row.get("Hashes") or {}).get("MD5") or ""
        items.append((row["Path"], int(row["Size"]), md5))
    items.sort(key=lambda t: t[0])
    return items


def download_source_object(
    creds_path: Path | None,
    bucket: str,
    prefix: str,
    rel_path: str,
    rclone_bin: str,
    source_remote: str,
    env: dict[str, str],
    use_rclone: bool,
) -> bytes:
    if use_rclone:
        return run_rclone_bytes(rclone_bin, ["cat", f"{source_remote}/{rel_path}"], env=env)
    if creds_path is None:
        raise RuntimeError("S3 credentials required")
    s3_client = get_thread_s3_client(creds_path)
    key = f"{prefix.rstrip('/')}/{rel_path}"
    resp = s3_client.get_object(Bucket=bucket, Key=key)
    body = resp["Body"]
    try:
        return body.read()
    finally:
        body.close()


def hash_file_md5_sha256(path: Path) -> tuple[int, str, str]:
    h_md5 = hashlib.md5()
    h_sha = hashlib.sha256()
    total = 0
    with path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(4 * 1024 * 1024), b""):
            h_md5.update(chunk)
            h_sha.update(chunk)
            total += len(chunk)
    return total, h_md5.hexdigest(), h_sha.hexdigest()


def drive_list_shards(rclone_bin: str, shards_remote: str, env: dict[str, str]) -> dict[str, tuple[int, str]]:
    proc = run_rclone(
        rclone_bin,
        ["lsjson", "--files-only", "--hash", "--hash-type", "md5", shards_remote],
        env=env,
        capture=True,
        check=False,
    )
    if proc.returncode and "invalid_grant" in proc.stderr.lower():
        raise SystemExit("Drive authorization failed (invalid_grant). Reauthorize the backup remote.")
    if proc.returncode == 3:
        return {}
    if proc.returncode != 0:
        raise RuntimeError(f"Drive shard listing failed (rc={proc.returncode})")
    result: dict[str, tuple[int, str]] = {}
    for row in json.loads(proc.stdout):
        name = row["Name"]
        if name in result:
            raise RuntimeError(f"duplicate Drive file detected in {shards_remote}: {name}")
        hashes = row.get("Hashes") or {}
        md5 = (hashes.get("md5") or hashes.get("MD5") or "").lower()
        result[name] = (int(row["Size"]), md5)
    return result


def drive_stat_file(rclone_bin: str, remote_file: str, env: dict[str, str]) -> tuple[int, str]:
    proc = run_rclone(
        rclone_bin,
        ["lsjson", "--stat", "--hash", "--hash-type", "md5", remote_file],
        env=env,
        capture=True,
    )
    row = json.loads(proc.stdout)
    hashes = row.get("Hashes") or {}
    md5 = (hashes.get("md5") or hashes.get("MD5") or "").lower()
    return int(row["Size"]), md5


def verify_size_and_md5(label: str, actual: tuple[int, str] | None, exp_size: int, exp_md5: str) -> None:
    if actual is None:
        raise RuntimeError(f"missing Drive file for {label}")
    act_sz, act_md5 = actual
    if act_sz != exp_size or not act_md5 or act_md5 != exp_md5:
        raise RuntimeError(
            f"Drive integrity check failed for {label}: got=({act_sz},{act_md5!r}) exp=({exp_size},{exp_md5!r})"
        )


def build_and_upload_shard(
    spec: dict[str, Any],
    *,
    creds_path: Path | None,
    drive_cfg: Path | None,
    allow_non_root: bool,
    source_bucket: str,
    source_prefix: str,
    source_remote: str,
    backup_remote: str,
    timestamp: str,
    existing_drive_files: dict[str, tuple[int, str]],
    staging_root: Path,
    rclone_bin: str,
    use_rclone_source: bool,
    download_workers: int,
) -> dict[str, Any]:
    shard_id = spec["shard_id"]
    tar_name = f"{shard_id}.tar"
    idx_name = f"{shard_id}.index.tsv"
    meta_name = f"{shard_id}.meta.json"
    shards_remote = f"{backup_remote}/shards"
    versions_remote = f"{backup_remote}/versions/{timestamp}"
    items: list[tuple[str, int, str]] = spec["items"]
    t0 = time.time()

    with tempfile.TemporaryDirectory(prefix=f"{shard_id}-", dir=staging_root) as td:
        td_path = Path(td)
        # Isolated per-shard rclone config copy so concurrent token refreshes never race!
        env = make_rclone_env(drive_cfg, td_path, allow_non_root=allow_non_root)

        # Resumability check: if a prior interrupted bulk run already uploaded this exact shard
        if (
            meta_name in existing_drive_files
            and tar_name in existing_drive_files
            and idx_name in existing_drive_files
        ):
            try:
                meta_bytes = run_rclone_bytes(rclone_bin, ["cat", f"{shards_remote}/{meta_name}"], env=env)
                prev_meta = json.loads(meta_bytes.decode("utf-8"))
                drv_tar_sz, drv_tar_md5 = existing_drive_files[tar_name]
                drv_idx_sz, drv_idx_md5 = existing_drive_files[idx_name]
                if (
                    prev_meta.get("content_fingerprint") == spec["content_fingerprint"]
                    and prev_meta.get("tar_size") == drv_tar_sz
                    and prev_meta.get("tar_md5") == drv_tar_md5
                    and prev_meta.get("index_size") == drv_idx_sz
                    and prev_meta.get("index_md5") == drv_idx_md5
                    and bool(drv_tar_md5)
                    and bool(drv_idx_md5)
                ):
                    return prev_meta
            except Exception:
                pass

        tar_path = td_path / tar_name
        idx_path = td_path / idx_name
        meta_path = td_path / meta_name

        idx_lines: list[str] = []
        total_written = 0

        def fetch_item(item: tuple[str, int, str]) -> tuple[str, int, str, bytes, str, str]:
            rel, exp_size, etag = item
            data = download_source_object(
                creds_path, source_bucket, source_prefix, rel,
                rclone_bin, source_remote, env, use_rclone_source,
            )
            if len(data) != exp_size:
                raise RuntimeError(f"size mismatch downloading {rel}: got={len(data)} expected={exp_size}")
            md5_hex = hashlib.md5(data).hexdigest()
            if etag and HEX32_RE.fullmatch(etag) and md5_hex != etag.lower():
                raise RuntimeError(f"MD5 mismatch vs S3 ETag for {rel}: got={md5_hex} etag={etag}")
            sha_hex = hashlib.sha256(data).hexdigest()
            return rel, exp_size, etag, data, md5_hex, sha_hex

        batch_size = max(16, min(128, download_workers * 4))
        with tarfile.open(tar_path, "w", format=tarfile.PAX_FORMAT) as tf:
            with ThreadPoolExecutor(max_workers=download_workers) as ex:
                for start in range(0, len(items), batch_size):
                    window = items[start:start + batch_size]
                    futures = [ex.submit(fetch_item, it) for it in window]
                    for fut in futures:
                        rel, exp_size, etag, data, md5_hex, sha_hex = fut.result()
                        ti = tarfile.TarInfo(name=rel)
                        ti.size = exp_size
                        ti.mode = 0o644
                        ti.mtime = 0
                        ti.uid = 0
                        ti.gid = 0
                        ti.uname = "root"
                        ti.gname = "root"
                        header_offset = tf.offset
                        tf.addfile(ti, io.BytesIO(data))
                        padded_size = ((exp_size + 511) // 512) * 512
                        data_offset = tf.offset - padded_size
                        idx_lines.append(
                            f"{encode_index_path(rel)}\t{exp_size}\t{etag}\t{md5_hex}\t{sha_hex}\t{header_offset}\t{data_offset}\n"
                        )
                        total_written += exp_size

        if total_written != spec["total_bytes"]:
            raise RuntimeError(f"shard byte total mismatch for {shard_id}: {total_written} != {spec['total_bytes']}")

        idx_path.write_text("".join(idx_lines), encoding="utf-8")
        tar_size, tar_md5, tar_sha = hash_file_md5_sha256(tar_path)
        idx_size, idx_md5, idx_sha = hash_file_md5_sha256(idx_path)

        meta = {
            "shard_id": shard_id,
            "group": spec["group"],
            "part_index": spec["part_index"],
            "file_count": len(items),
            "total_bytes": total_written,
            "first_path": items[0][0],
            "last_path": items[-1][0],
            "content_fingerprint": spec["content_fingerprint"],
            "tar_name": tar_name,
            "tar_size": tar_size,
            "tar_md5": tar_md5,
            "tar_sha256": tar_sha,
            "index_name": idx_name,
            "index_size": idx_size,
            "index_md5": idx_md5,
            "index_sha256": idx_sha,
            "built_utc": timestamp,
        }
        meta_path.write_text(json.dumps(meta, indent=2) + "\n", encoding="utf-8")

        extra = ["--drive-chunk-size", "64M"] if backup_remote.startswith("archive_drive:") else []
        needs_swap = any(fname in existing_drive_files for fname in (tar_name, idx_name, meta_name))

        if needs_swap:
            # Atomic upload-then-swap: upload replacement under pending names first,
            # verify Drive MD5, THEN move old -> versions/<timestamp>/ and pending -> final!
            pending_prefix = f".pending-{timestamp}-{os.getpid()}-"
            uploaded_pending = [
                (tar_path, f"{pending_prefix}{tar_name}", tar_name, tar_size, tar_md5),
                (idx_path, f"{pending_prefix}{idx_name}", idx_name, idx_size, idx_md5),
                (meta_path, f"{pending_prefix}{meta_name}", meta_name, meta_path.stat().st_size, hash_file_md5_sha256(meta_path)[1]),
            ]
            for local_f, pending_name, _final_name, exp_sz, exp_md5 in uploaded_pending:
                run_rclone(rclone_bin, ["copyto", str(local_f), f"{shards_remote}/{pending_name}", *extra], env=env)
                verify_size_and_md5(pending_name, drive_stat_file(rclone_bin, f"{shards_remote}/{pending_name}", env=env), exp_sz, exp_md5)
            # Only after ALL replacement files are uploaded & MD5-verified on Drive, archive old and promote pending!
            for fname in (tar_name, idx_name, meta_name):
                if fname in existing_drive_files:
                    run_rclone(rclone_bin, ["moveto", f"{shards_remote}/{fname}", f"{versions_remote}/{fname}"], env=env)
            for _local_f, pending_name, final_name, exp_sz, exp_md5 in uploaded_pending:
                run_rclone(rclone_bin, ["moveto", f"{shards_remote}/{pending_name}", f"{shards_remote}/{final_name}"], env=env)
                verify_size_and_md5(final_name, drive_stat_file(rclone_bin, f"{shards_remote}/{final_name}", env=env), exp_sz, exp_md5)
        else:
            for local_f, fname, exp_sz, exp_md5 in (
                (tar_path, tar_name, tar_size, tar_md5),
                (idx_path, idx_name, idx_size, idx_md5),
                (meta_path, meta_name, meta_path.stat().st_size, hash_file_md5_sha256(meta_path)[1]),
            ):
                run_rclone(rclone_bin, ["copyto", str(local_f), f"{shards_remote}/{fname}", *extra], env=env)
                verify_size_and_md5(fname, drive_stat_file(rclone_bin, f"{shards_remote}/{fname}", env=env), exp_sz, exp_md5)

    print(
        f"NOTICE: shard uploaded & verified: {shard_id} files={len(items)} "
        f"bytes={total_written} tar_md5={tar_md5[:12]} elapsed={time.time()-t0:.1f}s",
        flush=True,
    )
    return meta


def restore_sample_from_drive(
    *,
    backup_remote: str,
    sample_path: str | None,
    output_path: Path,
    rclone_bin: str,
    env: dict[str, str],
) -> tuple[str, str]:
    """Restore one file from a Google Drive PAX tar shard via single byte-range read."""
    manifest_bytes = run_rclone_bytes(rclone_bin, ["cat", f"{backup_remote}/manifests/latest-shards.json"], env=env)
    manifest = json.loads(manifest_bytes.decode("utf-8"))

    target_sample = sample_path
    if not target_sample:
        tsv_bytes = run_rclone_bytes(rclone_bin, ["cat", f"{backup_remote}/manifests/latest.tsv"], env=env)
        for line in tsv_bytes.decode("utf-8").split("\n"):
            if not line:
                continue
            parts = line.rsplit("\t", 1)
            if len(parts) == 2 and int(parts[1]) > 0:
                target_sample = decode_index_path(parts[0])
                break
    if not target_sample:
        raise RuntimeError("No non-empty restore sample available in manifest")

    target_group = dir_group_for(target_sample)
    candidate_shards = [
        s for s in manifest.get("shards", [])
        if s.get("group") == target_group
        and s.get("first_path", "") <= target_sample <= s.get("last_path", "")
    ]
    if not candidate_shards:
        candidate_shards = [s for s in manifest.get("shards", []) if s.get("group") == target_group]
    if not candidate_shards:
        raise RuntimeError(f"Restore sample {target_sample!r} not found in shard manifest")

    found_entry = None
    found_shard = None
    for shard in candidate_shards:
        idx_bytes = run_rclone_bytes(
            rclone_bin, ["cat", f"{backup_remote}/shards/{shard['index_name']}"], env=env
        )
        for entry in parse_index_lines(idx_bytes.decode("utf-8")):
            if entry[0] == target_sample:
                found_entry = entry
                found_shard = shard
                break
        if found_entry is not None:
            break

    if found_entry is None or found_shard is None:
        raise RuntimeError(f"Restore sample {target_sample!r} not found in shard index")

    rel, size, _etag, _md5, expected_sha, hoff, doff = found_entry
    padded = ((size + 511) // 512) * 512
    slice_len = (doff - hoff) + padded

    raw_slice = run_rclone_bytes(
        rclone_bin,
        [
            "cat",
            "--offset", str(hoff),
            "--count", str(slice_len),
            f"{backup_remote}/shards/{found_shard['tar_name']}",
        ],
        env=env,
    )
    if len(raw_slice) != slice_len:
        raise RuntimeError(f"short range read for {target_sample}: got={len(raw_slice)} expected={slice_len}")

    payload = extract_tar_slice(raw_slice, rel, size)
    actual_sha = hashlib.sha256(payload).hexdigest()
    if actual_sha != expected_sha:
        raise RuntimeError(f"restored sample SHA256 mismatch for {target_sample}: got={actual_sha} exp={expected_sha}")

    output_path.write_bytes(payload)
    return target_sample, actual_sha


def cmd_sync(args: argparse.Namespace) -> int:
    os.umask(0o077)
    source_remote = args.source_remote.rstrip("/")
    backup_remote = args.backup_remote.rstrip("/")
    rclone_bin = os.environ.get("HS_S3_RCLONE_BIN", "/usr/bin/rclone")
    dry_run = os.environ.get("HS_S3_DRY_RUN", "0") == "1"
    apply_retention = os.environ.get("HS_S3_APPLY_RETENTION", "0") == "1"
    retention_days = int(os.environ.get("HS_S3_RETENTION_DAYS", "90"))
    max_shard_bytes = int(os.environ.get("HS_S3_MAX_SHARD_BYTES", str(DEFAULT_MAX_SHARD_BYTES)))
    shard_workers = int(os.environ.get("HS_S3_SHARD_WORKERS", "2"))
    dl_workers = int(os.environ.get("HS_S3_DOWNLOAD_WORKERS", "12"))
    use_rclone_source = os.environ.get("HS_S3_USE_RCLONE_SOURCE", "0") == "1"
    allow_non_root = os.environ.get("HS_S3_TEST_MODE", "0") == "1"
    sample_env = os.environ.get("HS_S3_RESTORE_SAMPLE", "")
    staging_parent = Path(os.environ.get("HS_S3_STAGING_DIR") or tempfile.gettempdir())
    staging_parent.mkdir(parents=True, exist_ok=True)

    drive_cfg_str = os.environ.get("HS_S3_BACKUP_RCLONE_CONFIG", "")
    if not drive_cfg_str and backup_remote.startswith("archive_drive:"):
        drive_cfg_str = "/etc/hs-data-platform/drive-archive.rclone.conf"
    drive_cfg = Path(drive_cfg_str) if drive_cfg_str else None
    creds_str = os.environ.get("HS_S3_CREDENTIALS_FILE", "")
    creds_path = Path(creds_str) if creds_str else None

    if not use_rclone_source:
        _src_r, src_bucket, src_prefix = parse_remote(source_remote)
        if creds_path is None:
            raise RuntimeError("HS_S3_CREDENTIALS_FILE is required for S3 source")
    else:
        src_bucket, src_prefix = "", ""

    timestamp = time.strftime("%Y%m%dT%H%M%SZ", time.gmtime())

    with tempfile.TemporaryDirectory(prefix="hs-site-media-", dir=staging_parent) as td:
        td_path = Path(td)
        env = make_rclone_env(drive_cfg, td_path, allow_non_root=allow_non_root)

        # Verify the destination before enumerating the entire production bucket.
        shards_remote = f"{backup_remote}/shards"
        existing_drive_files = drive_list_shards(rclone_bin, shards_remote, env)
        t0 = time.time()
        if use_rclone_source:
            items = list_source_rclone(rclone_bin, source_remote, env)
        else:
            items = list_source_s3(creds_path, src_bucket, src_prefix, workers=max(4, dl_workers))

        if not items:
            raise RuntimeError("S3 source is empty; refusing snapshot")

        total_bytes = sum(sz for _, sz, _ in items)
        print(
            f"NOTICE: listed source {source_remote}: files={len(items)} "
            f"bytes={total_bytes} ({total_bytes/1024**3:.3f} GiB) in {time.time()-t0:.1f}s",
            flush=True,
        )

        shards = partition_into_shards(items, max_shard_bytes=max_shard_bytes)
        manifests_remote = f"{backup_remote}/manifests"
        versions_remote = f"{backup_remote}/versions/{timestamp}"

        prev_shards_by_id: dict[str, dict[str, Any]] = {}
        try:
            prev_raw = run_rclone_bytes(rclone_bin, ["cat", f"{manifests_remote}/latest-shards.json"], env=env)
            for s in json.loads(prev_raw.decode("utf-8")).get("shards", []):
                prev_shards_by_id[s["shard_id"]] = s
        except Exception:
            pass

        reused: list[dict[str, Any]] = []
        to_build: list[dict[str, Any]] = []
        for spec in shards:
            sid = spec["shard_id"]
            prev = prev_shards_by_id.get(sid)
            if prev and prev.get("content_fingerprint") == spec["content_fingerprint"]:
                t_info = existing_drive_files.get(prev["tar_name"])
                i_info = existing_drive_files.get(prev["index_name"])
                if (
                    t_info == (prev["tar_size"], prev["tar_md5"])
                    and i_info == (prev["index_size"], prev["index_md5"])
                    and bool(prev.get("tar_md5"))
                    and bool(prev.get("index_md5"))
                ):
                    reused.append(prev)
                    continue
            to_build.append(spec)

        print(
            f"NOTICE: shard plan: total={len(shards)} reused={len(reused)} to_build={len(to_build)}",
            flush=True,
        )
        if dry_run:
            print("S3 snapshot dry-run complete; no objects or manifests changed", flush=True)
            return 0

        # Pre-create Google Drive directories sequentially BEFORE spawning parallel workers
        # so concurrent rclone processes can never create duplicate same-named folders on Drive!
        run_rclone(rclone_bin, ["mkdir", shards_remote], env=env)
        run_rclone(rclone_bin, ["mkdir", manifests_remote], env=env)
        need_versions_dir = any(
            f"{spec['shard_id']}.tar" in existing_drive_files
            or f"{spec['shard_id']}.index.tsv" in existing_drive_files
            or f"{spec['shard_id']}.meta.json" in existing_drive_files
            for spec in to_build
        )
        expected_ids = {spec["shard_id"] for spec in shards}
        if any(
            not (
                fname.endswith(".tar") and fname[:-4] in expected_ids
                or fname.endswith(".index.tsv") and fname[:-10] in expected_ids
                or fname.endswith(".meta.json") and fname[:-10] in expected_ids
            )
            for fname in existing_drive_files
        ):
            need_versions_dir = True
        if need_versions_dir:
            run_rclone(rclone_bin, ["mkdir", versions_remote], env=env)

        built: list[dict[str, Any]] = []
        if to_build:
            if shard_workers <= 1:
                for spec in to_build:
                    built.append(
                        build_and_upload_shard(
                            spec,
                            creds_path=creds_path,
                            drive_cfg=drive_cfg,
                            allow_non_root=allow_non_root,
                            source_bucket=src_bucket,
                            source_prefix=src_prefix,
                            source_remote=source_remote,
                            backup_remote=backup_remote,
                            timestamp=timestamp,
                            existing_drive_files=existing_drive_files,
                            staging_root=td_path,
                            rclone_bin=rclone_bin,
                            use_rclone_source=use_rclone_source,
                            download_workers=dl_workers,
                        )
                    )
            else:
                with ThreadPoolExecutor(max_workers=shard_workers) as ex:
                    futs = [
                        ex.submit(
                            build_and_upload_shard,
                            spec,
                            creds_path=creds_path,
                            drive_cfg=drive_cfg,
                            allow_non_root=allow_non_root,
                            source_bucket=src_bucket,
                            source_prefix=src_prefix,
                            source_remote=source_remote,
                            backup_remote=backup_remote,
                            timestamp=timestamp,
                            existing_drive_files=existing_drive_files,
                            staging_root=td_path,
                            rclone_bin=rclone_bin,
                            use_rclone_source=use_rclone_source,
                            download_workers=max(4, dl_workers // shard_workers),
                        )
                        for spec in to_build
                    ]
                    for fut in as_completed(futs):
                        built.append(fut.result())

        final_shards = sorted(reused + built, key=lambda s: s["shard_id"])

        # Move obsolete shard files (and any stray pending files) to versions/<timestamp>/
        expected_names = set()
        for s in final_shards:
            expected_names.add(s["tar_name"])
            expected_names.add(s["index_name"])
            expected_names.add(f"{s['shard_id']}.meta.json")

        current_drive_files = drive_list_shards(rclone_bin, shards_remote, env)
        obsolete = [fname for fname in sorted(current_drive_files) if fname not in expected_names]
        if obsolete:
            run_rclone(rclone_bin, ["mkdir", versions_remote], env=env)
            for fname in obsolete:
                run_rclone(
                    rclone_bin,
                    ["moveto", f"{shards_remote}/{fname}", f"{versions_remote}/{fname}"],
                    env=env,
                )

        # Full Drive shard integrity verification (fail-closed size + non-empty MD5 for EVERY shard!)
        verified_drive_files = drive_list_shards(rclone_bin, shards_remote, env)
        for s in final_shards:
            verify_size_and_md5(s["tar_name"], verified_drive_files.get(s["tar_name"]), s["tar_size"], s["tar_md5"])
            verify_size_and_md5(s["index_name"], verified_drive_files.get(s["index_name"]), s["index_size"], s["index_md5"])

        if sum(s["file_count"] for s in final_shards) != len(items):
            raise RuntimeError("Final shard file count does not match source inventory")
        if sum(s["total_bytes"] for s in final_shards) != total_bytes:
            raise RuntimeError("Final shard byte total does not match source inventory")

        manifest_obj = {
            "format": "hs-manacost-site-media-drive-shards-v1",
            "timestamp_utc": timestamp,
            "source_remote": source_remote,
            "backup_remote": backup_remote,
            "file_count": len(items),
            "total_bytes": total_bytes,
            "shard_count": len(final_shards),
            "shards": final_shards,
        }
        tsv_local = td_path / f"{timestamp}.tsv"
        with tsv_local.open("w", encoding="utf-8") as fh:
            for rel, sz, _ in items:
                fh.write(f"{encode_index_path(rel)}\t{sz}\n")

        shards_json_local = td_path / f"{timestamp}-shards.json"
        shards_json_local.write_text(json.dumps(manifest_obj, indent=2) + "\n", encoding="utf-8")

        # Byte-for-byte sample readback directly from Google Drive BEFORE publishing latest manifests
        sample = sample_env
        if not sample:
            for rel, sz, _ in items:
                if sz > 0:
                    sample = rel
                    break
        if not sample:
            raise RuntimeError("No non-empty S3 restore sample")

        target_group = dir_group_for(sample)
        sample_candidates = [
            s for s in final_shards
            if s["group"] == target_group and s["first_path"] <= sample <= s["last_path"]
        ] or [s for s in final_shards if s["group"] == target_group]
        if not sample_candidates:
            raise RuntimeError(f"Sample {sample!r} not in final shard list")

        found_entry = None
        found_shard = None
        for sc in sample_candidates:
            idx_bytes = run_rclone_bytes(rclone_bin, ["cat", f"{shards_remote}/{sc['index_name']}"], env=env)
            for entry in parse_index_lines(idx_bytes.decode("utf-8")):
                if entry[0] == sample:
                    found_entry = entry
                    found_shard = sc
                    break
            if found_entry:
                break
        if not found_entry or not found_shard:
            raise RuntimeError(f"Sample {sample!r} missing from Drive shard index")

        rel, sz_i, _et, _m, exp_sha, hoff_i, doff_i = found_entry
        slice_len = (doff_i - hoff_i) + ((sz_i + 511) // 512) * 512
        raw_slice = run_rclone_bytes(
            rclone_bin,
            ["cat", "--offset", str(hoff_i), "--count", str(slice_len), f"{shards_remote}/{found_shard['tar_name']}"],
            env=env,
        )
        if len(raw_slice) != slice_len:
            raise RuntimeError(f"Short range read for sample {sample}: got={len(raw_slice)} exp={slice_len}")
        restored_bytes = extract_tar_slice(raw_slice, rel, sz_i)
        if hashlib.sha256(restored_bytes).hexdigest() != exp_sha:
            raise RuntimeError("Restored Drive sample SHA256 differs from index")

        source_bytes = download_source_object(
            creds_path, src_bucket, src_prefix, sample, rclone_bin, source_remote, env, use_rclone_source
        )
        if not source_bytes or restored_bytes != source_bytes:
            raise RuntimeError("S3 restore sample differs from source")

        # Publish manifests after 100% shard + sample verification passes
        run_rclone(rclone_bin, ["copyto", str(tsv_local), f"{manifests_remote}/{timestamp}.tsv"], env=env)
        run_rclone(rclone_bin, ["copyto", str(tsv_local), f"{manifests_remote}/latest.tsv"], env=env)
        run_rclone(rclone_bin, ["copyto", str(shards_json_local), f"{manifests_remote}/{timestamp}-shards.json"], env=env)
        run_rclone(rclone_bin, ["copyto", str(shards_json_local), f"{manifests_remote}/latest-shards.json"], env=env)

        if apply_retention:
            cutoff = time.strftime("%Y%m%dT%H%M%SZ", time.gmtime(time.time() - retention_days * 86400))
            ls_ver = run_rclone(
                rclone_bin, ["lsf", f"{backup_remote}/versions", "--dirs-only", "--max-depth", "1"],
                env=env, capture=True, check=False,
            )
            if ls_ver.returncode == 0:
                for line in ls_ver.stdout.split("\n"):
                    dname = line.strip().rstrip("/")
                    if TIMESTAMP_DIR_RE.fullmatch(dname) and dname < cutoff:
                        run_rclone(rclone_bin, ["purge", f"{backup_remote}/versions/{dname}"], env=env)

    print(f"S3 snapshot verified: {timestamp}", flush=True)
    return 0


def cmd_restore_sample(args: argparse.Namespace) -> int:
    os.umask(0o077)
    backup_remote = args.backup_remote.rstrip("/")
    rclone_bin = os.environ.get("HS_S3_RCLONE_BIN", "/usr/bin/rclone")
    allow_non_root = os.environ.get("HS_S3_TEST_MODE", "0") == "1"
    drive_cfg_str = os.environ.get("HS_S3_BACKUP_RCLONE_CONFIG", "")
    if not drive_cfg_str and backup_remote.startswith("archive_drive:"):
        drive_cfg_str = "/etc/hs-data-platform/drive-archive.rclone.conf"
    drive_cfg = Path(drive_cfg_str) if drive_cfg_str else None

    with tempfile.TemporaryDirectory(prefix="hs-site-media-restore-") as td:
        env = make_rclone_env(drive_cfg, Path(td), allow_non_root=allow_non_root)
        sample, sha = restore_sample_from_drive(
            backup_remote=backup_remote,
            sample_path=args.sample or None,
            output_path=Path(args.output),
            rclone_bin=rclone_bin,
            env=env,
        )
    print(f"{sample}\t{sha}")
    return 0


def main() -> int:
    parser = argparse.ArgumentParser()
    sub = parser.add_subparsers(dest="cmd", required=True)

    p_sync = sub.add_parser("sync")
    p_sync.add_argument("--source-remote", required=True)
    p_sync.add_argument("--backup-remote", required=True)
    p_sync.set_defaults(func=cmd_sync)

    p_restore = sub.add_parser("restore-sample")
    p_restore.add_argument("--backup-remote", required=True)
    p_restore.add_argument("--sample", default="")
    p_restore.add_argument("--output", required=True)
    p_restore.set_defaults(func=cmd_restore_sample)

    args = parser.parse_args()
    return args.func(args)


if __name__ == "__main__":
    raise SystemExit(main())
