"""Installed Reader phase of hs-manacost-ci-deploy. No execution from checkout."""
import fcntl
import grp
import hashlib
from http.client import HTTPConnection, HTTPException
import io
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import tarfile
import tempfile
import time
from typing import NamedTuple


class Target(NamedTuple):
    unit: str
    group: str
    host: str
    port: int


OWNER = 0
STAGING = Path('/srv/manacost-reader-staging')
PRODUCTION = Path('/srv/manacost-reader')
WORKSPACE = '/opt/actions-runner/hs-manacost/_work/hs-manacost.ru/hs-manacost.ru'
TARGETS = {
    'staging': Target('manacost-reader-staging.service', 'manacost-reader-staging',
                        'test.hs-manacost.ru', 18181),
    'production': Target('manacost-reader-production.service', 'manacost-reader',
                        'hs-manacost.ru', 18183),
}


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def trusted(path, directory=True):
    info = path.lstat()
    correct_type = stat.S_ISDIR if directory else stat.S_ISREG
    require(correct_type(info.st_mode) and info.st_uid == OWNER and not info.st_mode & 0o022,
            'Unsafe Reader release path')


def release_path(app, name):
    require(re.fullmatch('[a-f0-9]{40}', name), 'Invalid release identifier')
    return app / 'releases' / name


def pointer(app, name):
    link = app / name
    require(link.is_symlink() and link.lstat().st_uid == OWNER, 'Unexpected Reader pointer')
    target = link.resolve(strict=True)
    require(target == release_path(app, target.name), 'Reader pointer outside releases')
    trusted(target)
    trusted(target / 'server.js', False)
    return target


def switch(app, name, target):
    temporary = app / (name + '.next')
    if temporary.is_symlink():  # interrupted before rename under the release lock
        temporary.unlink()
    temporary.symlink_to(target)
    os.replace(temporary, app / name)


def runner(*args):
    # Only the unprivileged runner reads its Git checkout and npm output.
    return subprocess.check_output(['/usr/sbin/runuser', '-u', 'hs-manacost-runner', '--',
                                    *args], cwd=WORKSPACE, timeout=60)


def dependencies():
    return runner('/usr/bin/tar', '-C', 'services/reader', '-cf', '-', 'node_modules')


def unpack(payload, into, modules):
    # Never restore archive owners, permission bits, links or special files.
    with tarfile.open(fileobj=io.BytesIO(payload), mode='r:') as archive:
        for entry in archive:
            path = Path(entry.name)
            require(path.parts and not path.is_absolute() and '..' not in path.parts
                    and (path.parts[0] == 'node_modules') == modules
                    and not any(p in ('.git', '.npmrc') or p.startswith('.env') for p in path.parts),
                    'Unsafe Reader archive path')
            if entry.isdir():
                continue
            require(entry.isreg(), 'Unexpected link or device in Reader archive')
            dest = into / path
            dest.parent.mkdir(parents=True, exist_ok=True)
            with archive.extractfile(entry) as source, dest.open('xb') as output:
                shutil.copyfileobj(source, output)


def fingerprint(root):
    trusted(root)
    digest = hashlib.sha256()
    for path in sorted(root.rglob('*')):
        trusted(path, path.is_dir())
        if path.is_file():
            digest.update(path.relative_to(root).as_posix().encode() + b'\0')
            digest.update(hashlib.sha256(path.read_bytes()).digest())
    return digest.hexdigest()


def prepare(app, sha, gid, source, staged=None):
    target = release_path(app, sha)
    if os.path.lexists(target):
        raise RuntimeError('Reader release already exists without matching build record')
    with tempfile.TemporaryDirectory(dir=target.parent) as tmp:
        root = Path(tmp)
        if staged:
            shutil.copytree(staged, root, dirs_exist_ok=True, symlinks=True)
        else:
            unpack(source, root, False)
            unpack(dependencies(), root, True)
        for name in ('server.js', 'http.js', 'package.json', 'package-lock.json'):
            trusted(root / name, False)
        trusted(root / 'node_modules')
        # Directories remain inaccessible to the service until their contents are sealed.
        for path in [*root.rglob('*'), root]:
            require(not path.is_symlink(), 'Unexpected Reader symlink')
            os.chown(path, OWNER, gid)
            path.chmod(0o550 if path.is_dir() else 0o440)
        root.rename(target)
    return target


def control(env, action):
    subprocess.run(['/usr/bin/systemctl', action, TARGETS[env].unit],
                   check=True, timeout=60)


def probe(env, method, path, foreign=False):
    _, _, host, port = TARGETS[env]
    conn = HTTPConnection('127.0.0.1', port, timeout=2)
    try:
        conn.request(method, path, headers={'Host': host, 'X-Reader-Email': '1',
                     'Origin': 'https://other.invalid' if foreign else 'https://' + host,
                     'Sec-Fetch-Site': 'same-origin', 'X-Forwarded-Proto': 'https'})
        response = conn.getresponse()
        private = 'no-store' in response.getheader('Cache-Control', '')
        if method == 'GET' or foreign:
            return private and response.status == (401 if method == 'GET' else 403)
        if not private or response.status != 200:
            return False
        fields = json.loads(response.read(4096))
        cookie = response.getheader('Set-Cookie', '')
        return (isinstance(fields, dict) and set(fields) == {'intent', 'nonce', 'state', 'codeChallenge'}
                and all(isinstance(value, str) for value in fields.values())
                and re.fullmatch('[0-9a-f]{64}', fields['intent'])
                and all(re.fullmatch('[a-zA-Z0-9_-]{43}', fields[k])
                        for k in ('nonce', 'state', 'codeChallenge'))
                and 'HttpOnly; Secure; SameSite=Lax' in cookie)
    finally:
        conn.close()


def healthy(env, target, previous=False):
    for _ in range(20):
        try:
            pid = subprocess.check_output(['/usr/bin/systemctl', 'show', '-p', 'MainPID', '--value',
                                           TARGETS[env].unit], timeout=4, text=True).strip()
            if (pid.isdecimal() and Path('/proc', pid, 'cwd').resolve(strict=True) == target
                    and probe(env, 'GET', '/reader-api/v1/me')):
                # A pre-upgrade binary may not implement the email route yet.
                return previous or (probe(env, 'POST', '/reader-auth/email', True)
                                    and probe(env, 'POST', '/reader-auth/email'))
        except (OSError, HTTPException, ValueError, subprocess.SubprocessError):
            pass
        time.sleep(0.5)
    return False


def recover(env, app):
    prior = pointer(app, 'ci-pending')
    try:
        control(env, 'stop')
    finally:
        switch(app, 'current', prior)
    control(env, 'reset-failed')
    control(env, 'restart')
    require(healthy(env, prior, previous=True), 'Previous Reader failed recovery check')
    (app / 'ci-pending').unlink()


def activate(env, app, current, target):
    if current == target:
        require(healthy(env, target), 'Active Reader failed health check')
        return
    require(healthy(env, current, previous=True), 'Cannot verify existing Reader service')
    switch(app, 'ci-pending', current)
    try:
        switch(app, 'current', target)
        control(env, 'restart')
        require(healthy(env, target), 'Candidate Reader failed health check')
        switch(app, 'previous', current)
    except Exception:
        recover(env, app)
        raise
    (app / 'ci-pending').unlink()


def read_record(path):
    trusted(path, False)
    return json.loads(path.read_text())


def record(path, data):
    temporary = path.with_suffix('.tmp')
    if temporary.exists():
        trusted(temporary, False)
        temporary.unlink()
    with temporary.open('x') as out:
        json.dump(data, out)
    os.replace(temporary, path)


def release(env, sha, source, gid):
    require(env in TARGETS and re.fullmatch('[a-f0-9]{40}', sha), 'Invalid release')
    app = STAGING if env == 'staging' else PRODUCTION
    for parent in (STAGING, STAGING / 'releases', app, app / 'releases'):
        trusted(parent)
    if os.path.lexists(app / 'ci-pending'):
        recover(env, app)
    current = pointer(app, 'current')
    if os.path.lexists(app / 'previous'):
        pointer(app, 'previous')
    build_dir = app / 'ci-builds'
    build_dir.mkdir(mode=0o700, exist_ok=True)
    trusted(build_dir)
    receipts = STAGING / 'ci-verified'
    if env == 'staging':
        receipts.mkdir(mode=0o700, exist_ok=True)
    trusted(receipts)
    # git archive of a subtree carries the current timestamp. Compare file contents.
    with tempfile.TemporaryDirectory(dir=build_dir) as tmp:
        unpack(source, Path(tmp), False)
        key = fingerprint(Path(tmp))
    staged = None
    if env == 'production':
        proof = read_record(receipts / sha)
        require(proof['source'] == key, 'Reader source differs from staged revision')
        staged = release_path(STAGING, proof['release'])
        require(fingerprint(staged) == proof['digest'], 'Staged Reader artifact changed')
        key = proof['digest']
    build = build_dir / key
    if build.exists():
        saved = read_record(build)
        target = release_path(app, saved['release'])
        digest = fingerprint(target)
        require(digest == saved['digest'], 'Reader build integrity mismatch')
    else:
        target = prepare(app, sha, gid, source, staged)
        digest = fingerprint(target)
        record(build, {'release': sha, 'digest': digest})
    if staged:
        require(digest == key, 'Production Reader differs from staging')
    activate(env, app, current, target)
    if env == 'staging':
        record(receipts / sha, {'source': key, 'release': target.name, 'digest': digest})
    print(f'Reader {env}: verified {sha}, artifact {target.name}, digest {digest}')


def main():
    env, sha = sys.argv[1:]
    require(os.geteuid() == 0 and env in TARGETS, 'Invalid Reader invocation')
    release_path(STAGING, sha)
    trusted(Path('/srv'))
    trusted(STAGING)
    # Serialize both environments while sealing, promoting and switching binaries.
    with (STAGING / 'ci.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        source = runner('/usr/bin/git', 'archive', '--format=tar', sha + ':services/reader')
        release(env, sha, source, grp.getgrnam(TARGETS[env].group).gr_gid)


if __name__ == '__main__':
    main()
