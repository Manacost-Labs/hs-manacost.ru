"""Fixed origin collector. Install reviewed files outside the runner checkout."""
from datetime import datetime
import hashlib
import json
import os
import re
import subprocess
import sys
from pathlib import Path

BASE = Path('/usr/local/lib/hs-site-audit')
REPORT = Path('/var/lib/hs-site-audit/report.json')
SITE = '/var/www/koloda/data/www/hs-manacost.ru'
POOL = Path('/opt/php84/etc/php-fpm.d/pool.d/hs-manacost.ru.conf')
REDIS = Path('/etc/redis/redis.conf')


def host():
    paths = [POOL, REDIS, Path('/opt/php84/etc/php.ini'),
             *Path('/etc/mysql/mariadb.conf.d').glob('*.cnf'),
             *Path('/etc/cron.d').glob('hs-manacost-*'),
             *Path('/etc/systemd/system').glob('hs-manacost-*.service'),
             *Path('/etc/systemd/system').glob('hs-manacost-*.timer'),
             *Path('/etc/nginx/vhosts-resources/hs-manacost.ru').rglob('*.conf')]
    result = {}
    for path in sorted(paths):
        if '.bak' in path.name or path.name.startswith('hs-manacost-site-audit.'):
            continue
        result[str(path)] = hashlib.sha256(path.read_bytes()).hexdigest()
    for path, pattern in [(POOL, r'(pm(?:\.\w+)?)\s*=\s*(dynamic|static|ondemand|\d+)'),
                          (REDIS, r'(databases|appendonly|maxmemory|maxmemory-policy)\s+([\w-]+)')]:
        for line in path.read_text().splitlines():
            match = re.fullmatch(pattern, line.strip())
            if match:
                result[path.name + '/' + match[1]] = match[2]
    version = Path(SITE, 'wp-includes/version.php').read_text()
    result['wordpress'] = re.search(r"^\$wp_version\s*=\s*'([0-9.]+)';", version, re.M)[1]
    return result


def wordpress(*args):
    return subprocess.check_output(args, user='koloda', group='koloda', extra_groups=[],
                                   cwd='/', env={'PATH': '/usr/local/bin:/usr/bin:/bin',
                                                 'HOME': '/nonexistent', 'REQUEST_URI': '/'},
                                   stderr=subprocess.DEVNULL, text=True, timeout=100).strip()


def verified_check():
    marker = Path('/var/lib/server-backup/status/check.last_success')
    if not marker.is_file():
        return 0
    stamp, _, result = marker.read_text().strip().partition(' ')
    if result != 'snapshot=restore-test-ok':
        return 0
    return int(datetime.fromisoformat(stamp).timestamp())


def skill_digests(root):
    """Stat global entrypoints without copying their content into the runner."""
    return sorted(hashlib.sha256(path.name.encode()).hexdigest()
                  for path in root.iterdir()
                  if re.fullmatch(r'[a-z0-9-]+', path.name) and (path / 'SKILL.md').is_file())


def collect():
    wp = ['/usr/local/bin/wp', '--path=' + SITE, '--skip-plugins', '--skip-themes']
    plugins = json.loads(wordpress(*wp, 'plugin', 'list', '--status=active', '--skip-update-check',
                                   '--fields=name,version', '--format=json'))
    active = {entry['name']: entry['version'].split()[0] for entry in plugins}
    theme = wordpress(*wp, 'option', 'get', 'stylesheet')
    if not active or not re.fullmatch(r'[\w.-]+', theme) or any(
            not re.fullmatch(r'[\w.-]+', s) for s in [*active, *active.values()]):
        raise ValueError
    settings = json.loads(wordpress('/usr/bin/python3', '-I', str(BASE / 'ops/site-settings/check.py'),
                                    '--export'))
    return dict(check_time=verified_check(), host=host(),
                skill_digests=skill_digests(Path('/opt/ai-agent-resources/skills')),
                plugins=active, theme=theme, settings=settings)


if __name__ == '__main__':
    try:
        if sys.argv[1:] == ['--host']:
            print(json.dumps(host(), sort_keys=True, indent=2))
        elif not sys.argv[1:]:
            os.umask(0o027)
            data = collect()
            temp = REPORT.with_suffix('.tmp')
            temp.write_text(json.dumps(data))
            temp.replace(REPORT)
        else:
            sys.exit(2)
    except Exception:
        sys.exit('Collection failed. No settings or host data logged.')
