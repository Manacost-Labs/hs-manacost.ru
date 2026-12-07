#!/usr/bin/env python3
"""Install the reviewed two-version advanced-cache.php before the WP Rocket rollout."""

import argparse
import contextlib
import fcntl
import grp
import hashlib
import os
from pathlib import Path
import pwd
import re
import stat
import tempfile


SITES = {
    "production": Path("/var/www/koloda/data/www/hs-manacost.ru/wp-content"),
    "staging": Path("/var/www/koloda/data/www/test-hs-manacost-wordpress/wp-content"),
}
TEMPLATE = Path(__file__).resolve().parents[2] / "wordpress/plugins/wp-rocket/views/cache/advanced-cache.php"
TEMPLATE_SHA = "0c78bb81155f77aa39492e7250483eefc68e16e69817bf0861b7acdd1a2548a6"
BACKUPS = Path("/var/backups/hs-rocket-dropin-3.24.3")
DROPIN = "advanced-cache.php"
LEGACY_FILE = "inc/classes/dependencies/mobiledetect/mobiledetectlib/Mobile_Detect.php"
CURRENT_FILE = "inc/Dependencies/Detection/MobileDetect.php"
DIR_FLAGS = os.O_DIRECTORY | os.O_NOFOLLOW


def render(content, variant, mobile):
    template = TEMPLATE.read_bytes()
    if hashlib.sha256(template).hexdigest() != TEMPLATE_SHA:
        raise ValueError("unrecognized vendor template")
    start, block = template.decode().split("'{{MOBILE_CACHE}}';")
    block, end = block.split("'{{/MOBILE_CACHE}}';")
    legacy = block.replace(CURRENT_FILE, LEGACY_FILE).replace(
        r"WP_Rocket\Dependencies\Detection\MobileDetect", "WP_Rocket_Mobile_Detect"
    )
    blocks = {"legacy": legacy, "transition": legacy + block, "current": block}
    text = start + (blocks[variant] if mobile else "") + end
    for name, value in {
        "PHP_VERSION": "7.3" if variant == "legacy" else "7.4",
        "PATH": f"{content}/plugins/wp-rocket/",
        "CONFIG_PATH": f"{content}/wp-rocket-config/",
        "CACHE_PATH": f"{content}/cache/wp-rocket/",
    }.items():
        text = text.replace("{{WP_ROCKET_" + name + "}}", value)
    if "{{" in text:
        raise ValueError("unresolved template placeholder")
    return text.encode()


@contextlib.contextmanager
def directory(path):
    fd = os.open("/", DIR_FLAGS)
    try:
        for component in path.parts[1:]:
            child = os.open(component, DIR_FLAGS, dir_fd=fd)
            os.close(fd)
            fd = child
        yield fd
    finally:
        os.close(fd)


def read_file(directory_fd, name, limit):
    flags = os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK
    with os.fdopen(os.open(name, flags, dir_fd=directory_fd), "rb") as stream:
        info = os.fstat(stream.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_size > limit:
            raise ValueError(f"unexpected file type or size for {name}")
        return stream.read(limit + 1), info


def operate(site, action, content, backups, allowed_owners, expected_gid):
    with directory(content) as target:
        parent = os.fstat(target)
        current, info = read_file(target, DROPIN, 16384)
        if (parent.st_uid not in allowed_owners or parent.st_mode & 0o022
                or info.st_uid not in allowed_owners or info.st_gid != expected_gid
                or stat.S_IMODE(info.st_mode) != 0o644 or info.st_nlink != 1):
            raise ValueError("unexpected drop-in or directory ownership/permissions")
        for mobile in (True, False):
            for variant in ("legacy", "transition", "current"):
                if current == render(content, variant, mobile):
                    break
            else:
                continue
            break
        else:
            raise ValueError("installed drop-in differs from trusted templates")
        print(f"{site} {variant} mobile={mobile} sha256={hashlib.sha256(current).hexdigest()}")
        if action == "check":
            return
        if action == "rollback":
            if variant == "current":
                raise ValueError("reinstall the transition before rolling back the plugin")
            with directory(content / "plugins/wp-rocket") as plugin:
                header, _ = read_file(plugin, "wp-rocket.php", 65536)
                if not re.search(rb"^\s*\*\s*Version:\s*3\.21\.3\s*$", header, re.M):
                    raise ValueError("restore the outgoing plugin version before its legacy loader")
        desired = render(content, "transition" if action == "install" else "legacy", mobile)
        if current == desired and action == "rollback":
            return

        if action == "install" and variant == "legacy":
            backups.mkdir(mode=0o700, exist_ok=True)
        with directory(backups) as vault:
            meta = os.fstat(vault)
            if meta.st_uid != os.geteuid() or stat.S_IMODE(meta.st_mode) != 0o700:
                raise ValueError("backup directory must be private and operator-owned")
            if meta.st_dev != parent.st_dev:
                raise ValueError("backup directory and drop-in must share a filesystem")
            fcntl.flock(vault, fcntl.LOCK_EX)
            prior = render(content, "legacy", mobile)
            original = f"{site}-{'mobile' if mobile else 'desktop'}-before.php"
            if action == "install" and variant == "legacy":
                with tempfile.NamedTemporaryFile(dir=backups) as pending:
                    pending.write(current)
                    pending.flush()
                    os.fsync(pending.fileno())
                    try:
                        os.link(Path(pending.name).name, original, src_dir_fd=vault, dst_dir_fd=vault)
                    except FileExistsError:
                        pass  # Reuse only after the byte and permissions check below.
                    os.fsync(vault)
            saved, backup_info = read_file(vault, original, 16384)
            if saved != prior or backup_info.st_uid != os.geteuid() or stat.S_IMODE(backup_info.st_mode) != 0o600:
                raise ValueError("backup failed verification")
            if current == desired:
                return
            if action == "rollback":
                desired = saved
            with tempfile.NamedTemporaryFile(dir=backups, delete=False) as candidate:
                temporary = Path(candidate.name)
                try:
                    candidate.write(desired)
                    candidate.flush()
                    os.fchown(candidate.fileno(), info.st_uid, info.st_gid)
                    os.fchmod(candidate.fileno(), 0o644)
                    os.fsync(candidate.fileno())
                    if read_file(vault, temporary.name, 16384)[0] != desired:
                        raise ValueError("candidate failed verification")
                    latest, latest_info = read_file(target, DROPIN, 16384)
                    if (latest != current or latest_info.st_ino != info.st_ino
                            or latest_info.st_ctime_ns != info.st_ctime_ns):
                        raise ValueError("drop-in changed during installation")
                    os.replace(temporary.name, DROPIN, src_dir_fd=vault, dst_dir_fd=target)
                    os.fsync(target)
                    os.fsync(vault)
                finally:
                    temporary.unlink(missing_ok=True)
            after, after_info = read_file(target, DROPIN, 16384)
            if (after != desired or after_info.st_uid != info.st_uid or after_info.st_gid != info.st_gid
                    or stat.S_IMODE(after_info.st_mode) != 0o644):
                raise ValueError("post-install verification failed")
            print(f"{action} verified sha256={hashlib.sha256(after).hexdigest()} backup={backups / original}")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("site", choices=SITES)
    parser.add_argument("action", choices=("check", "install", "rollback"))
    args = parser.parse_args()
    if args.action != "check" and os.geteuid() != 0:
        parser.error("install/rollback require the operator's root account")
    owners = {0} if args.site == "production" else {0, pwd.getpwnam("koloda").pw_uid}
    operate(args.site, args.action, SITES[args.site], BACKUPS, owners, grp.getgrnam("koloda").gr_gid)


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError) as error:
        raise SystemExit(str(error))
