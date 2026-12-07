#!/usr/bin/python3 -I
"""Operator-installed, narrowly pinned core cutover; no PHP from a checkout runs as root."""
import argparse
import contextlib
import fcntl
import json
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import sys
import time
import uuid

INSTALL = Path("/usr/local/libexec/hs-manacost-core")
if __name__ == "__main__":
    if Path(__file__).parent != INSTALL or os.geteuid() != 0:
        sys.exit("Use the reviewed, installed core release helper.")
    sys.path.insert(0, str(INSTALL))
from wp_core_files import NOFOLLOW_DIR, TARGET, install, official_package, restore, stage_files, sync_dir, trusted_dir, verify
from wp_core_database import database_state, maintenance_database, recover_database, recovery_status

HOST_ROOT = Path("/var/www/koloda/data/www")
WEBROOT = {"staging": "test-hs-manacost-wordpress", "production": "hs-manacost.ru"}
PREVIOUS = {"staging": "6.9.7", "production": "6.9.12"}
STATE = Path("/var/lib/hs-manacost-core-upgrades")
BACKUPS = Path("/var/backups/hs-manacost-core-upgrades")
TARGET_DB = 61833
PREVIOUS_DB = 60717


def write_json(path, obj):
    new = path.with_suffix(".tmp")
    with new.open("w", encoding="utf-8") as f:
        json.dump(obj, f, sort_keys=True)
        f.flush()
        os.fsync(f.fileno())
    new.replace(path)
    sync_dir(path.parent)


def open_site(env):
    for ancestor in (HOST_ROOT.parent, HOST_ROOT):
        s = ancestor.lstat()
        if not stat.S_ISDIR(s.st_mode) or s.st_uid or not s.st_mode & stat.S_ISVTX:
            raise RuntimeError("The WordPress parent is no longer protected")
    site = HOST_ROOT / WEBROOT[env]
    if site.resolve(strict=True) != site:
        raise RuntimeError("Unexpected site root")
    writable = subprocess.run(["/usr/sbin/runuser", "-u", "koloda", "--", "/usr/bin/test", "-w", str(site)])
    if writable.returncode != 1:
        raise RuntimeError("The site user must not be able to replace the document root entries")
    return os.open(site, NOFOLLOW_DIR)


def version_at(fd):
    core = os.open("wp-includes", NOFOLLOW_DIR, dir_fd=fd)
    try:
        version = os.open("version.php", os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=core)
        with os.fdopen(version, 'rb') as f:
            if not stat.S_ISREG(os.fstat(f.fileno()).st_mode):
                raise ValueError("Invalid version file")
            match = re.search(rb"^\$wp_version = '([.0-9]+)';$", f.read(16384), re.M)
    finally:
        os.close(core)
    return match[1].decode("ascii") if match else None


def owner_for(env):
    app = pwd.getpwnam("koloda")
    def owner(name):
        # The two original public text files are also site-owned on production.
        uid = app.pw_uid if env == "staging" or name in {"license.txt", "readme.html"} else 0
        return uid, app.pw_gid
    return owner


def marker_text(release):
    # WP refreshes this root-controlled marker on each bootstrap until we remove it.
    return ("<?php $upgrading = time(); // hs core release " + release + "\n").encode()


def mark(fd, release):
    flags = os.O_WRONLY | os.O_CREAT | os.O_NOFOLLOW | os.O_EXCL
    with os.fdopen(os.open(".maintenance", flags, 0o644, dir_fd=fd), 'wb') as f:
        os.fchmod(f.fileno(), 0o644)
        f.write(marker_text(release))
        f.flush()
        os.fsync(f.fileno())
    os.fsync(fd)


def check_marker(fd, release):
    f = os.open(".maintenance", os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd)
    with os.fdopen(f, 'rb') as marker:
        s = os.fstat(marker.fileno())
        if not stat.S_ISREG(s.st_mode) or s.st_uid != os.geteuid() or s.st_nlink != 1 or marker.read(256) != marker_text(release):
            raise RuntimeError("Foreign maintenance marker; operator reconciliation required")


def unmark(fd, release):
    check_marker(fd, release)
    os.unlink(".maintenance", dir_fd=fd)
    os.fsync(fd)


def caches_settle():
    # The shared FPM pool validates script timestamps at 60-second intervals.
    # Retain site maintenance across that interval without restarting shared FPM.
    time.sleep(65)


# SHA-256 of the deployed Redis database number and drop-in keys for this site.
CACHE_SCOPE = {
    "staging": "aa8f0808d045a3c1280592d5bd3911eb0ba191d7f4ce1f9af0fc5c0bdfa04ca4",
    "production": "e44405f1dbcfaaad2b666f85e1f1823e1adb56f1398c2b63deac8fd2275b6e12",
}


class StaleCacheVersion(RuntimeError):
    """The site cache returned a different numeric version than its verified SQL row."""


def object_cache(env, operation):
    host = "test.hs-manacost.ru" if env == "staging" else "hs-manacost.ru"
    app = pwd.getpwnam("koloda")
    result = subprocess.run(
        [
            "/usr/bin/setpriv",
            "--reuid=" + str(app.pw_uid),
            "--regid=" + str(app.pw_gid),
            "--init-groups",
            "--no-new-privs",
            "/opt/php84/bin/php",
            "-d",
            "auto_prepend_file=",
            "-d",
            "auto_append_file=",
            "-d",
            "display_errors=0",
            str(INSTALL / "wp_core_object_cache.php"),
            operation,
            str(HOST_ROOT / WEBROOT[env]),
            host,
            CACHE_SCOPE[env],
        ],
        env={"PATH": "/usr/bin:/bin"},
        cwd="/",
        capture_output=True,
        timeout=180,
        check=False,
    )
    if operation == "verify" and result.returncode == 4 and result.stdout == b"HS_CORE_CACHE_STALE\n":
        raise StaleCacheVersion("Site Redis cache holds an outdated database version")
    if result.returncode or result.stdout != b"HS_CORE_CACHE_OK\n":
        raise RuntimeError(f"Site Redis cache {operation} failed (status {result.returncode})")


def cache_receipt(env):
    try:
        receipt = json.loads((STATE / (env + ".object-cache.json")).read_text())
    except FileNotFoundError:
        return None
    if receipt.get("target") == TARGET and receipt.get("scope") == CACHE_SCOPE[env]:
        return receipt.get("release")
    return None


def location(env, release):
    if not re.fullmatch(r"[a-f0-9]{40}-[a-f0-9]{32}", release):
        raise ValueError("Invalid recovery identifier")
    return (BACKUPS / env / release,
            HOST_ROOT / (".hs-core-" + env + "-" + release))


def same_site(env, site):
    if not os.path.samestat((HOST_ROOT / WEBROOT[env]).lstat(), os.fstat(site)):
        raise RuntimeError("WordPress root was replaced during cutover")


def finish(env, site, state, record, recovery, result):
    same_site(env, site)
    if result == "committed":
        if record.pop("unmarked_before_recovery", False):
            mark(site, record["release"])
        check_marker(site, record["release"])
        record["phase"] = "cache_pending"
        write_json(state, record)
        object_cache(env, "purge")
        # A fresh PHP process verifies the same read path as the site, without the
        # runtime cache that performed the invalidation or WP_INSTALLING's SQL bypass.
        object_cache(env, "verify")
        same_site(env, site)
        check_marker(site, record["release"])
        write_json(
            STATE / (env + ".object-cache.json"),
            {"target": TARGET, "scope": CACHE_SCOPE[env], "release": record["release"]},
        )
    write_json(recovery / "result.json", {"result": result, "revision": record["revision"]})
    # On a crash after unmark there is still a journal and a verified terminal DB state.
    if record.get("phase") != "releasing":
        record["phase"] = "releasing"
        write_json(state, record)
    try:
        unmark(site, record["release"])
    except FileNotFoundError:
        if record.get("unmarked_before_recovery") is not True:
            raise
    state.unlink()
    sync_dir(STATE)


def recover(env, site, state):
    record = json.loads(state.read_text())
    recovery, work = location(env, record["release"])
    if str(record["revision"]) != record["release"].split('-')[0]:
        raise RuntimeError("Invalid persistent revision")
    status = recovery_status(env, recovery)
    owner = owner_for(env)
    cache_only = record.get("scope") == "object-cache"
    if cache_only:
        if status != "unstarted" or record.get("phase") not in {
            "cache_preparing",
            "cache_pending",
            "releasing",
        }:
            raise RuntimeError("Invalid cache-only recovery state")
        if record["phase"] == "cache_preparing":
            try:
                check_marker(site, record["release"])
            except FileNotFoundError:
                mark(site, record["release"])
            record["phase"] = "cache_pending"
            write_json(state,record)
    if status == "locking":
        raise RuntimeError("Interrupted account fencing. Operator reconciliation required.")
    if record.get("phase") == "preparing" and status == "unstarted":
        # No writes to core or DB occurred. Remove only a marker created by this release.
        try:
            unmark(site, record["release"])
        except FileNotFoundError:
            pass
        state.unlink()
        sync_dir(STATE)
        return
    if record.get("phase") == "releasing" and (cache_only or status in {"restored", "committed"}):
        try:
            check_marker(site, record["release"])
        except FileNotFoundError:
            record["unmarked_before_recovery"] = True
    else:
        check_marker(site, record["release"])
    if status == "committed" or cache_only:
        verify(site, official_package(TARGET), owner)
        if database_state(env) != TARGET_DB:
            raise RuntimeError("Committed DB does not match the target release")
        if not cache_only:
            recover_database(env, recovery)
        finish(env, site, state, record, recovery, "committed")
        return
    if status in {"migrating", "restoring"}:
        from wp_core_database import quiesce_interrupted_migration
        quiesce_interrupted_migration(env, recovery)
        raise RuntimeError("The live database may have changed. Keep the site fenced for separately authorized recovery.")
    if status not in {"unstarted", "locked", "restored"}:
        raise RuntimeError("Unknown DB recovery state")
    if status == "unstarted" and record["phase"] == "switching":
        raise RuntimeError("Unfenced partial switch; operator reconciliation required")
    if status == "locked":
        # Never roll files back on an ambiguous or externally removed SQL fence.
        from wp_core_database import verify_recovery_fence
        verify_recovery_fence(env, recovery)
        restore(site, work)
    verify(site, official_package(PREVIOUS[env]), owner)
    if database_state(env) != PREVIOUS_DB:
        raise RuntimeError("Recovered database schema did not match previous core")
    if status != "unstarted":
        caches_settle()
        recover_database(env, recovery)
    finish(env, site, state, record, recovery, "restored")


def apply(env, revision, site, state):
    owner = owner_for(env)
    current = version_at(site)
    if current not in {PREVIOUS[env], TARGET}:
        raise RuntimeError("Unexpected current WordPress version")
    old = official_package(current)
    verify(site, old, owner)
    if current == TARGET:
        if database_state(env) != TARGET_DB:
            raise RuntimeError("Current core and DB schema disagree")
        try:
            os.stat(".maintenance", dir_fd=site, follow_symlinks=False)
        except FileNotFoundError:
            pass
        else:
            raise RuntimeError("Existing maintenance marker belongs to a different operation")
        try:
            object_cache(env, "verify")
        except StaleCacheVersion:
            pass
        else:
            if cache_receipt(env):
                return
        # An upgrade by an older helper, or stale data after a Redis restore, needs
        # the same guarded invalidation even though the files and SQL already match.
        key = revision + "-" + uuid.uuid4().hex
        recovery, _ = location(env, key)
        trusted_dir(BACKUPS, 0o700)
        trusted_dir(BACKUPS / env, 0o700)
        recovery.mkdir(mode=0o700)
        sync_dir(recovery.parent)
        write_json(
            state, {"release": key, "revision": revision, "phase": "cache_preparing", "scope": "object-cache"}
        )
        recover(env, site, state)
        return
    if database_state(env) != PREVIOUS_DB:
        raise RuntimeError("Unexpected source DB schema")
    try:
        os.stat(".maintenance", dir_fd=site, follow_symlinks=False)
    except FileNotFoundError:
        pass
    else:
        raise RuntimeError("Existing maintenance marker belongs to a different operation")
    subprocess.run([str(INSTALL / "audit-status.sh")], check=True)
    package = official_package(TARGET)
    key = revision + "-" + uuid.uuid4().hex
    recovery, work = location(env, key)
    trusted_dir(BACKUPS, 0o700)
    trusted_dir(BACKUPS / env, 0o700)
    recovery.mkdir(mode=0o700)
    sync_dir(recovery.parent)
    stage_files(work, package, owner)
    verify(work / "after", package, owner, require_exact_root=True)
    record = {"release": key, "revision": revision, "phase": "preparing"}
    write_json(state, record)
    print(f"Core upgrade recovery point: {recovery}", flush=True)
    mark(site, key)
    record["phase"] = "fencing"
    write_json(state, record)
    try:
        with maintenance_database(env, recovery) as db:
            migration_requested = False
            try:
                same_site(env, site)
                check_marker(site, key)
                verify(site, old, owner)
                record["phase"] = "switching"
                write_json(state, record)
                install(site, work)
                verify(site, package, owner)
                verify(work / "before", old, owner, require_exact_root=True)
                migration_requested = True
                db.migrate(package)
                if database_state(env) != TARGET_DB:
                    raise RuntimeError("Target DB version verification failed")
                caches_settle()
                same_site(env, site)
                check_marker(site, key)
                verify(site, package, owner)
            except BaseException:
                if migration_requested:
                    # Restoring a pre-migration DB dump would overwrite live data.
                    # Retain this release, recovery point and SQL fence for the owner.
                    db.keep_locked()
                    raise
                try:
                    restore(site, work)
                    verify(site, old, owner)
                    if database_state(env) != PREVIOUS_DB:
                        raise RuntimeError("Previous core and database schema disagree")
                    caches_settle()
                except BaseException:
                    db.keep_locked()
                    raise
                raise
    except Exception:
        if recovery_status(env, recovery) in {"restored", "unstarted"}:
            recover(env, site, state)
        raise
    finish(env, site, state, record, recovery, "committed")
    print("Core files and migrated database verified.")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("action", choices=("apply", "recover"))
    parser.add_argument("environment", choices=sorted(WEBROOT))
    parser.add_argument("revision")
    parser.add_argument("version", choices=[TARGET])
    args = parser.parse_args()
    if not re.fullmatch(r"[0-9a-f]{40}", args.revision):
        parser.error("Expected exact Git revision")
    os.umask(0o077)
    trusted_dir(STATE, 0o700)
    state = STATE / (args.environment + ".json")
    with (STATE / (args.environment + ".lock")).open("a") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        fd = open_site(args.environment)
        with contextlib.ExitStack() as stack:
            stack.callback(os.close, fd)
            if state.exists():
                if args.action != "recover":
                    raise RuntimeError("Interrupted release. Run the operator recovery action first.")
                if json.loads(state.read_text())["revision"] != args.revision:
                    raise RuntimeError("Recovery revision does not match the interrupted release")
                recover(args.environment, fd, state)
            elif args.action == "apply":
                apply(args.environment, args.revision, fd, state)
            else:
                print("There is no interrupted core release.")


if __name__ == "__main__":
    main()
