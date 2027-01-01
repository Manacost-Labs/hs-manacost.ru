"""Check completed services without reading backup credentials."""
import json
from pathlib import Path
import stat
import subprocess
import sys
import time

DRILL_MARKER = Path('/var/lib/hs-manacost-restore-drill/verified')
REPORT = Path('/var/lib/hs-site-audit/report.json')
ROOT_UID = 0


def last_success(name):
    """Only fall back to evidence of the same job after systemd lost its timestamps."""
    try:
        if name == 'hs-manacost-restore-drill':
            info = DRILL_MARKER.lstat()
            if (stat.S_ISREG(info.st_mode) and info.st_uid == ROOT_UID
                    and not info.st_mode & 0o022 and info.st_size == 0):
                return info.st_mtime
        if name == 'server-backup-check':
            stamp = json.loads(REPORT.read_text())['check_time']
            if type(stamp) is int:
                return stamp
    except (OSError, ValueError, KeyError, TypeError):
        pass
    return 0


def healthy(fields, hours, now, marker=0):
    if fields.get('Result') != 'success' or fields.get('ActiveState') != 'inactive':
        return False
    stamp = fields.get('ExecMainExitTimestamp', '')
    if not stamp or stamp == 'n/a':
        if fields.get('ExecMainStartTimestamp', '') not in ('', 'n/a'):
            return False
        return bool(marker) and 0 <= now - marker <= hours * 3600
    started = fields.get('ExecMainStartTimestamp', '')
    if not started or started == 'n/a':
        return False
    try:
        start, end = [int(subprocess.check_output(['date', '-d', value, '+%s'], text=True,
                                                  stderr=subprocess.DEVNULL))
                      for value in (started, stamp)]
    except (ValueError, subprocess.CalledProcessError):
        return False
    return now - hours * 3600 <= start <= end <= now


def completed(name, fields, hours, now):
    marker = last_success(name) if fields.get('ExecMainExitTimestamp', '') in ('', 'n/a') else 0
    return healthy(fields, hours, now, marker)


def check(verbose=False):
    failed = False
    for name, limit in [('server-backup-core', 35), ('server-backup-databases', 9),
                        ('server-backup-media', 35), ('server-backup-check', 840),
                        ('hs-manacost-s3-backup', 48), ('hs-manacost-restore-drill', 840)]:
        props = subprocess.run(['systemctl', 'show', name + '.service',
                                '-p', 'Result,ActiveState,ExecMainStartTimestamp,ExecMainExitTimestamp'],
                               stdout=subprocess.PIPE, text=True)
        timer = subprocess.run(['systemctl', 'is-active', '--quiet', name + '.timer'])
        enabled = subprocess.run(['systemctl', 'is-enabled', '--quiet', name + '.timer'])
        fields = dict(s.split('=', 1) for s in props.stdout.splitlines() if '=' in s)
        if (props.returncode or timer.returncode or enabled.returncode
                or not completed(name, fields, limit, time.time())):
            failed = True
            print(name + '.service: missing, running, failed or stale',
                  file=sys.stderr if verbose else sys.stdout)
        elif verbose:
            print(name + '.service: successful')
    return int(failed)


if __name__ == '__main__':
    sys.exit(check(verbose=sys.argv[1:] == ['--verbose']))
