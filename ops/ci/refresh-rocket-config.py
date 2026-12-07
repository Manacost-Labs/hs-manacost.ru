#!/usr/bin/python3 -I
"""Reconcile two read-only WP Rocket host configs from unprivileged WordPress output."""
import argparse
import grp
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import tempfile

ROOT = Path('/var/www/koloda/data/www/hs-manacost.ru')
DIR = ROOT / 'wp-content/wp-rocket-config'
HOSTS = ('hs-manacost.ru', 'hs-manacost.com')
DATA_FILES = ('dynamic-lists.json', 'dynamic-lists-delayjs.json', 'dynamic-lists-incompatible-plugins.json')
MAX_BYTES = 65536
HEADER = b"<?php\ndefined( 'ABSPATH' ) || exit;\n\n"
STRINGS = set(b'cookie_hash logged_in_cookie cache_mobile_files_tablet secret_cache_key cache_reject_uri cache_reject_cookies cache_reject_ua cache_mandatory_cookies permalink_structure'.split())
FLAGS = set(b'cache_ssl cache_webp cache_mobile do_caching_mobile_files common_cache_logged_users url_no_dots'.split())
ARRAYS = set(b'cache_query_strings cache_ignored_parameters cache_dynamic_cookies'.split())
REQUIRED = STRINGS | ARRAYS | {b'cache_ssl', b'cache_mobile'}
# Only this data grammar may cross from PHP-FPM's user into a root-owned include.
STRING = rb"'(?:[^'\\]|\\[\s\S])*'"
ELEMENT = rb"(?:" + STRING + rb"|(?:0|[1-9][0-9]*))"
ARRAY = rb'array\([ \t\r\n]*(?:' + ELEMENT + rb'[ \t\r\n]*=>[ \t\r\n]*' + ELEMENT + rb'[ \t\r\n]*,[ \t\r\n]*)*\)'
ASSIGNMENT = re.compile(rb'\$rocket_([a-z_]+)[ \t\r\n]*=[ \t\r\n]*(' + STRING + rb'|' + ARRAY + rb'|[01])[ \t\r\n]*;[ \t\r\n]*')
GENERATE = """
global $is_nginx;
$is_nginx = true;
[$paths, $bytes] = get_rocket_config_file();
$expected = WP_CONTENT_DIR . '/wp-rocket-config/' . $_SERVER['HTTP_HOST'] . '.php';
if ([$expected] !== $paths || !is_string($bytes)) { exit(2); }
echo $bytes;
"""


def validate(data):
    if len(data) > MAX_BYTES or not data.startswith(HEADER) or b'\x00' in data:
        raise ValueError('unsupported PHP config header/size')
    position = len(HEADER)
    seen = set()
    while position < len(data):
        match = ASSIGNMENT.match(data, position)
        if not match:
            raise ValueError('config contains unsupported syntax')
        name, value = match.groups()
        allowed = STRINGS if value.startswith(b"'") else ARRAYS if value.startswith(b'array(') else FLAGS
        if name not in allowed or name in seen:
            raise ValueError('config contains unsupported or duplicate setting')
        seen.add(name)
        position = match.end()
    if not REQUIRED.issubset(seen):
        raise ValueError('required WP Rocket settings are absent')


def secure_directory(directory):
    for ancestor in (*reversed(directory.parents), directory):
        mode = ancestor.lstat()
        if not stat.S_ISDIR(mode.st_mode) or mode.st_uid != 0:
            raise ValueError('unexpected config ancestor')
        if mode.st_mode & 0o022 and (ancestor == directory or not mode.st_mode & stat.S_ISVTX):
            raise ValueError('config ancestor permits replacement')


def checked_file(path):
    entry = path.lstat()
    if not stat.S_ISREG(entry.st_mode) or entry.st_nlink != 1 or entry.st_uid != 0:
        raise ValueError('unexpected file type, owner, or link count')
    return entry


def candidate(host):
    with tempfile.TemporaryFile() as output:
        subprocess.run(
            ['/usr/sbin/runuser', '-u', 'koloda', '--', '/usr/bin/prlimit', f'--fsize={MAX_BYTES + 1}',
             '--', '/usr/bin/env', '-i', 'PATH=/usr/bin:/bin', 'SERVER_SOFTWARE=nginx', '/opt/php84/bin/php',
             '/usr/local/bin/wp', '--skip-packages', '--no-color', f'--path={ROOT}', f'--url=https://{host}',
             'eval', GENERATE],
            cwd='/', stdout=output, stderr=subprocess.DEVNULL, check=True, timeout=30,
        )
        output.seek(0)
        data = output.read(MAX_BYTES + 1)
    validate(data)
    return data


def replace(path, data, gid, mode=0o640):
    with tempfile.NamedTemporaryFile(dir=path.parent, prefix='.managed-', delete=False) as out:
        temporary = Path(out.name)
        try:
            out.write(data)
            out.flush()
            os.fchown(out.fileno(), 0, gid)
            os.fchmod(out.fileno(), mode)
            os.fsync(out.fileno())
            os.replace(temporary, path)
        finally:
            temporary.unlink(missing_ok=True)


def reconcile(apply):
    secure_directory(DIR)
    gid = grp.getgrnam('koloda').gr_gid
    updates = {}
    manifest = {}
    for host in HOSTS:
        path = DIR / f'{host}.php'
        if checked_file(path).st_mode & 0o022:
            raise ValueError('executable config writable by non-root')
        data = candidate(host)
        manifest[host] = hashlib.sha256(data).hexdigest()
        if manifest[host] != hashlib.sha256(path.read_bytes()).hexdigest():
            updates[path] = data
    for name in DATA_FILES:
        checked_file(DIR / name)
    print(f'Validated {len(manifest)} hosts. Configs to refresh: {len(updates)}.')
    if not apply:
        return int(bool(updates))
    for path, data in updates.items():
        replace(path, data, gid)
    for name in DATA_FILES:
        path = DIR / name
        os.chown(path, 0, gid)
        os.chmod(path, 0o660)
    stamp = DIR / '.manacost-managed-config'
    value = json.dumps(manifest, sort_keys=True).encode()
    if not stamp.exists() or checked_file(stamp).st_mode & 0o022 or stamp.read_bytes() != value:
        replace(stamp, value, gid)
    return 0


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--apply', action='store_true', help='atomically install changed configs and grant JSON data writes')
    args = parser.parse_args()
    if os.geteuid() != 0:
        parser.exit(2, 'Run as root, WordPress generation runs as the site user.\n')
    try:
        raise SystemExit(reconcile(args.apply))
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        parser.exit(2, f'Managed WP Rocket refresh failed ({type(error).__name__}).\n')
