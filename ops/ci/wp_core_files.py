"""Install only the checksum-pinned WordPress distribution's core files."""
import errno
import hashlib
import os
from pathlib import Path
import shutil
import stat
import subprocess
import tarfile
import tempfile

TARGET = "7.1.5"
PACKAGES = {
    "6.9.7": "11fd65eccbf4dd5de5ecb3724b55f92c56d6c1ea967497fe9374bcdd7a6fbda6",
    "6.9.12": "9a3c0b04cb05186f6b2cad955bd6b0d709ea21985476c8ace425ffd336fcb513",
    TARGET: "053857d980eaee8702c617c685948becb9be2523ba0dcbc98e4dbb2300367c79",
}
TREES = {"wp-admin", "wp-includes"}
TOP_FILES = {
    "index.php", "license.txt", "readme.html", "wp-activate.php",
    "wp-blog-header.php", "wp-comments-post.php", "wp-config-sample.php",
    "wp-cron.php", "wp-links-opml.php", "wp-load.php", "wp-login.php",
    "wp-mail.php", "wp-settings.php", "wp-signup.php", "wp-trackback.php", "xmlrpc.php",
}
TOP = sorted(TOP_FILES | TREES)
CACHE = Path("/var/cache/hs-manacost-core-packages")
NOFOLLOW_DIR = os.O_DIRECTORY | os.O_NOFOLLOW


def sync_dir(path):
    fd = os.open(path, NOFOLLOW_DIR)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def trusted_dir(path, mode):
    """Call only below a trusted parent; reject preexisting links and foreign owners."""
    try:
        path.mkdir(mode=mode)
    except FileExistsError:
        pass
    else:
        path.chmod(mode)
    s = path.lstat()
    if not stat.S_ISDIR(s.st_mode) or s.st_uid or s.st_gid or stat.S_IMODE(s.st_mode) != mode:
        raise RuntimeError(f"Untrusted root-managed directory: {path.name}")


def digest(path):
    with path.open("rb") as f:
        return hashlib.file_digest(f, "sha256").hexdigest()


def unpack(archive, dest):
    """No archive links, ownership, permissions or path aliases are imported."""
    with tarfile.open(archive, 'r:gz') as package:
        for member in package:
            parts = member.name.rstrip('/').split('/')
            if parts[0] != "wordpress" or any(p in (".", "..", "") for p in parts):
                raise ValueError("Invalid WordPress package path")
            if len(parts) == 1 or parts[1] == "wp-content":
                continue
            if parts[1] not in TREES and (len(parts) != 2 or parts[1] not in TOP_FILES):
                raise ValueError("Unknown top-level file in the pinned package")
            path = dest.joinpath(*parts[1:])
            if member.isdir():
                path.mkdir(exist_ok=True, mode=0o755)
                path.chmod(0o755)
            elif member.isfile():
                with package.extractfile(member) as source, path.open("xb") as target:
                    shutil.copyfileobj(source, target)
                path.chmod(0o644)
            else:
                raise ValueError("Unexpected core package member type")
    if set(x.name for x in dest.iterdir()) != set(TOP):
        raise ValueError("Incomplete core package")


def official_package(version):
    trusted_dir(CACHE, 0o755)
    archive = CACHE / (version + ".tar.gz")
    with tempfile.TemporaryDirectory(dir=CACHE) as temporary:
        temp = Path(temporary)
        if not archive.exists():
            new = temp / "download"
            subprocess.run([
                "/usr/bin/curl", "--disable", "--fail", "--silent", "--show-error",
                "--proto", "=https", "--proto-redir", "=https", "--location",
                "--connect-timeout", "10", "--max-time", "180", "--output", str(new),
                f"https://wordpress.org/wordpress-{version}.tar.gz",
            ], check=True)
            if digest(new) != PACKAGES[version]:
                raise ValueError("Official package SHA-256 mismatch")
            new.chmod(0o644)
            new.replace(archive)
        if archive.is_symlink() or digest(archive) != PACKAGES[version]:
            raise ValueError("Cached package SHA-256 mismatch")
        fresh = temp / "official"
        fresh.mkdir()
        unpack(archive, fresh)
        fresh.chmod(0o755)
        pinned = CACHE / version
        try:
            fresh.rename(pinned)
        except OSError as error:
            if error.errno not in (errno.ENOTEMPTY, errno.EEXIST):
                raise
            verify(pinned, fresh, lambda _: (0, 0), require_exact_root=True)
        else:
            sync_dir(CACHE)
    return pinned


def verify(site, reference, owner, require_exact_root=False):
    """Follow no links in the live tree; reject unknown entries within core directories."""
    def check(parent_fd, name, ref, top):
        is_dir = ref.is_dir()
        flags = os.O_RDONLY | os.O_NONBLOCK | os.O_NOFOLLOW
        fd = os.open(name, flags | (os.O_DIRECTORY if is_dir else 0), dir_fd=parent_fd)
        try:
            s = os.fstat(fd)
            if (s.st_uid, s.st_gid) != owner(top):
                raise ValueError(f"Unexpected owner: {name}")
            if stat.S_IMODE(s.st_mode) != (0o755 if is_dir else 0o644):
                raise ValueError(f"Unexpected mode: {name}")
            if is_dir:
                if set(os.listdir(fd)) != {p.name for p in ref.iterdir()}:
                    raise ValueError(f"Unexpected files or missing core files: {name}")
                for p in ref.iterdir():
                    check(fd, p.name, p, top)
            else:
                if not stat.S_ISREG(s.st_mode) or s.st_nlink != 1:
                    raise ValueError(f"Non-regular or hard-linked core file: {name}")
                with os.fdopen(os.dup(fd), 'rb') as current:
                    if hashlib.file_digest(current, "sha256").hexdigest() != digest(ref):
                        raise ValueError(f"Core file checksum mismatch: {ref.name}")
        finally:
            os.close(fd)

    parent = os.dup(site) if isinstance(site, int) else os.open(site, NOFOLLOW_DIR)
    try:
        if require_exact_root and set(os.listdir(parent)) != set(TOP):
            raise ValueError("Unexpected files in verified offline package")
        for name in TOP:
            check(parent, name, reference / name, name)
    finally:
        os.close(parent)


def stage_files(work, package, owner):
    """The enclosing sibling is private and root-owned, outside every webroot."""
    work.mkdir(mode=0o700)
    for name in ("before", "after", "rejected"):
        (work / name).mkdir(mode=0o700)
    for name in TOP:
        src, dest = package / name, work / "after" / name
        if src.is_dir():
            shutil.copytree(src, dest, copy_function=shutil.copyfile)
            paths = [dest, *dest.rglob('*')]
        else:
            shutil.copyfile(src, dest)
            paths = [dest]
        for path in paths:
            os.chown(path, *owner(name))
            path.chmod(0o755 if path.is_dir() else 0o644)
            if path.is_file():
                with path.open("rb") as f:
                    os.fsync(f.fileno())
        for directory in reversed([p for p in paths if p.is_dir()]):
            sync_dir(directory)
    for path in ("after", "before", "rejected"):
        sync_dir(work / path)
    sync_dir(work)
    sync_dir(work.parent)


def install(site, work):
    # All operations are top-level renames. No installed PHP, wp-config or wp-content
    # is opened for writing, even if a writable staging entry is replaced by a link.
    for name in TOP:
        os.rename(name, work / "before" / name, src_dir_fd=site)
        sync_dir(work / "before")
        os.fsync(site)
        os.rename(work / "after" / name, name, dst_dir_fd=site)
        os.fsync(site)
        sync_dir(work / "after")


def restore(site, work):
    # Survives interruption on either side of each rename. Originals retain their
    # inodes, owner, ACLs and contents; unknown files outside TOP are untouched.
    for name in TOP:
        before = work / "before" / name
        if not os.path.lexists(before):
            continue
        rejected = work / "rejected" / name
        try:
            os.stat(name, dir_fd=site, follow_symlinks=False)
        except FileNotFoundError:
            pass
        else:
            if os.path.lexists(rejected):
                raise RuntimeError(f"Unexpected conflicting restore entry: {name}")
            os.rename(name, rejected, src_dir_fd=site)
            os.fsync(site)
            sync_dir(work / "rejected")
        os.rename(before, name, dst_dir_fd=site)
        os.fsync(site)
        sync_dir(work / "before")
