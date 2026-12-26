"""Read-only comparison of a clean main checkout with the production origin."""
import difflib
import hashlib
import json
import os
import re
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
REPORT = Path('/var/lib/hs-site-audit/report.json')
RUNTIME = {'hs_dictionary.json', 'hs_dictionary.bak.json', 'hs_bgs_dictionary.json',
           'assets/hs-tooltip-bgs-catalog.json'}


def digest(path):
    if path.is_symlink() or not path.is_file():
        raise ValueError('Expected regular file')
    with path.open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()


def files(root, skip=()):
    if root.is_symlink() or not root.is_dir():
        raise ValueError('Expected directory')
    result = {}
    for folder, dirs, names in os.walk(root, onerror=raise_error):
        for name in dirs + names:
            path = Path(folder) / name
            if path.is_symlink():
                raise ValueError('Unexpected symlink')
        for name in names:
            path = Path(folder) / name
            key = path.relative_to(root).as_posix()
            if key not in skip:
                result[key] = digest(path)
    return result


def raise_error(error):
    raise error


def changes(expected, actual):
    return sorted(k for k in expected.keys() | actual.keys()
                  if k not in actual or k not in expected or actual[k] != expected[k])


def fresh(timestamp, now):
    return 0 <= now - timestamp < 24 * 3600


def settings_patch(before, after):
    """Only existing field names, digests and bounded counters may leave the host."""
    if before.keys() != after.keys():
        return ''
    for group, fields in before.items():
        current = after[group]
        if not isinstance(current, dict) or fields.keys() != current.keys():
            return ''
        for key, value in current.items():
            if key == 'count':
                if type(value) is not int or not 0 <= value <= 10_000_000:
                    return ''
            elif not isinstance(value, str) or not re.fullmatch('[a-f0-9]{64}', value):
                return ''

    def lines(data):
        return (json.dumps(data, sort_keys=True, indent=2) + '\n').splitlines(keepends=True)

    return ''.join(difflib.unified_diff(lines(before), lines(after),
                                        'a/config/site-settings.json',
                                        'b/config/site-settings.json'))


def enrollment_warning(enrolled):
    if enrolled is True:
        return ''
    if enrolled is False:
        return 'Wordfence: an administrator has neither an authenticator nor a passkey enrolled.'
    return 'Wordfence administrator enrollment check unavailable. Check the origin collector.'


def compare():
    if not fresh(REPORT.stat().st_mtime, time.time()):
        raise ValueError('Stale report')
    live = json.loads(REPORT.read_text())
    warning = enrollment_warning(live.get('admin_enrollment'))
    if warning:
        print('::warning::' + warning)
    config = ROOT / 'config'
    site = json.loads((config / 'site.json').read_text())
    prod = Path(site['paths']['production'])
    registry = json.loads((config / 'wordpress-plugins.json').read_text())['plugins']
    wanted = {p['slug']: p['version'].split()[0] for p in registry}
    issues = []

    def check(label, expected, actual):
        keys = changes(expected, actual)
        if keys:
            # Print only labels from the repository. Never echo runtime input.
            known = [k for k in keys if k in expected and re.fullmatch(r'[\w./-]+', k)]
            issues.append(f'{label}: {len(keys)} differences, known files or fields: {known[:12]}')

    check('active plugins', wanted, live['plugins'])
    check('host', json.loads((config / 'site-host.json').read_text()), live['host'])
    settings = json.loads((config / 'site-settings.json').read_text())
    check('settings', settings, live['settings'])
    if settings != live['settings'] and os.environ.get('AUDIT_PATCH'):
        patch = settings_patch(settings, live['settings'])
        if patch:
            with Path(os.environ['AUDIT_PATCH']).open('x') as output:
                output.write(patch)
    if live['theme'] != site['runtime']['theme']:
        issues.append('active theme changed')
    for relative in ['mu-plugins', 'themes/Newspaper_new', *('plugins/' + s for s in wanted)]:
        skip = RUNTIME if relative == 'plugins/hs-tooltip' else ()
        check(relative, files(ROOT / 'wordpress' / relative, skip),
              files(prod / 'wp-content' / relative, skip))
    for key, value in files(ROOT / 'public').items():
        if digest(prod / key) != value:
            issues.append('public/' + key)
    check('pwa-icons', files(ROOT / 'public/pwa-icons'), files(prod / 'pwa-icons'))
    for src, dst in [('nginx/origin.conf', 'vhosts/koloda/hs-manacost.ru.conf'),
                     ('nginx/mirror.conf', 'vhosts/koloda/hs-manacost.com.conf'),
                     ('reader/origin-production.conf', 'snippets/manacost-reader-production.conf')]:
        if digest(ROOT / 'ops' / src) != digest(Path('/etc/nginx') / dst):
            issues.append(src)
    return issues


if __name__ == '__main__':
    try:
        problems = compare()
    except (OSError, ValueError, KeyError, TypeError) as error:
        sys.exit(f'Audit incomplete ({type(error).__name__}). Check collector, freshness and permissions.')
    print('\n'.join(problems) if problems else 'Production inventory matches the repository.')
    sys.exit(bool(problems))
