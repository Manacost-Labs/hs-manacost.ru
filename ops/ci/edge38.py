#!/usr/bin/env python3
"""Run as root from the protected production deploy script."""
import base64
import hashlib
import json
import re
import subprocess
import sys
import zlib
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor

NOVOSIBIRSK = '186.246.28.244'
EDGES = ('57.129.183.118', '91.198.220.213', NOVOSIBIRSK)
HOST = 'hs-manacost.ru'
ORIGIN = '151.80.21.140'


class StaleAsset(RuntimeError):
    """HTTP 200 with a digest different from the deployed file."""


def versions(path, body, file, root):
    digest=hashlib.sha256(body).hexdigest()
    result={'',str(int(file.stat().st_mtime)),digest[:16]}
    # hs-page-feeds.php uses a fixed WordPress version for home.css.
    if path == '/wp-content/mu-plugins/hs-page-feeds/home.css':
        result.add('1.0.0')
    if path.startswith('/wp-content/mu-plugins/hs-manacost-site-header/'):
        source=(root/'wp-content/mu-plugins/hs-manacost-site-header.php').read_text(encoding='utf-8')
        version=re.search(r"""const VERSION\s*=\s*['"]([\w.-]+)['"]""",source)
        if not version:
            raise ValueError('header version not found')
        result.add(f'{version[1]}-{zlib.crc32(body):08x}')
    return {path+('?ver='+v if v else ''):digest for v in sorted(result)}

def collect(root,backup,workspace):
    dirs=['wp-content/mu-plugins','wp-content/themes/Newspaper_new','pwa-icons']
    dirs.extend('wp-content/plugins/'+p.name for p in (workspace/'wordpress/plugins').iterdir() if p.is_dir())
    assets={}
    for folder in dirs:
        directory = root / folder
        if directory.resolve() != directory:
            raise ValueError('unsafe directory')
        for f in sorted(directory.rglob('*')):
            if f.suffix.lower() not in {'.css','.js','.woff','.woff2','.ttf','.svg','.ico'} or not f.is_file():
                continue
            path=f.relative_to(root).as_posix()
            if '..' in path or f.resolve() != f:
                raise ValueError('unsafe path')
            old=backup/path
            body=f.read_bytes()
            if old.resolve()!=old:
                raise ValueError('unsafe backup path')
            if old.is_file() and old.read_bytes()==body:
                continue
            # Only changed assets become URLs. Legacy filenames may contain apostrophes.
            if not re.fullmatch(r'[A-Za-z0-9._/-]+', path):
                raise ValueError('unsafe path')
            assets.update(versions('/'+path,body,f,root))
    return assets

def check(item):
    ip, (path, expected), compressed = item
    cmd = [
        'curl', '-q', '--noproxy', '*', '--silent', '--show-error',
        '--connect-timeout', '7', '--resolve', f'{HOST}:443:{ip}',
        '-w', '%{http_code}',
    ]
    if ip == ORIGIN:
        cmd.extend(['--cacert', '/etc/ssl/origin-certs/hs-manacost-origin-ca.crt'])
    if compressed:
        cmd.extend(['-H', 'Accept-Encoding: gzip, deflate, br', '--compressed'])
    # curl decodes the body before appending the status code.
    for timeout in ('25', '50'):
        result = subprocess.run(
            [*cmd, '--max-time', timeout, f'https://{HOST}{path}'], capture_output=True
        )
        if ip != NOVOSIBIRSK or result.returncode != 28:
            break
    got = hashlib.sha256(result.stdout[:-3]).hexdigest()
    status = result.stdout[-3:]
    variant = 'browser' if compressed else 'identity'
    if result.returncode or status != b'200' or got != expected:
        error = StaleAsset if not result.returncode and status == b'200' else RuntimeError
        raise error(
            f'{ip} {path} {variant}: curl={result.returncode} '
            f'http={status!r} sha256={got} expected={expected}'
        )
    print(ip, path, variant, got, file=sys.stderr, flush=True)


def check_result(item):
    # Returning the error keeps pool.map iterable after a failed request.
    try:
        check(item)
    except Exception as exc:
        return exc
    return None


def report(results):
    """Retry only if every failure was an HTTP 200 with a stale digest."""
    code = 0
    for error in results:
        if error is None:
            continue
        print(error, file=sys.stderr, flush=True)
        if not isinstance(error, StaleAsset):
            code = 1
        elif code == 0:
            code = 75
    return code


def origin(file):
    assets = json.loads(file.read_text(encoding='utf-8'))
    # Query strings do not change the static file on the origin.
    jobs = ((ORIGIN, pair, False) for pair in assets.items() if '?' not in pair[0])
    return report(map(check_result, jobs))


def verify(file, skip_novosibirsk):
    if skip_novosibirsk not in ('true', 'false'):
        raise ValueError('invalid skip_novosibirsk')
    edges = [ip for ip in EDGES if ip != NOVOSIBIRSK or skip_novosibirsk == 'false']
    assets = json.loads(file.read_text(encoding='utf-8'))
    # Only the URL count goes to stdout, including on subsequent curl failures.
    print(len(assets), flush=True)
    jobs = ((ip, pair, compressed) for pair in assets.items()
            for ip in edges for compressed in (False, True))
    with ThreadPoolExecutor(4) as pool:
        return report(pool.map(check_result, jobs))


if __name__=='__main__':
    mode,filename,*args=sys.argv[1:]
    file=Path(filename)
    if mode=='collect':
        assets=collect(*(Path(x).resolve() for x in args))
        with file.open('x') as out:
            json.dump(assets,out)
        paths = list(assets)
        for start in range(0,len(paths),10):
            data=json.dumps(paths[start:start+10]).encode()
            print(base64.b64encode(data).decode())
    elif mode == 'origin':
        sys.exit(origin(file))
    elif mode == 'verify':
        sys.exit(verify(file, *args))
    else:
        raise ValueError(mode)
