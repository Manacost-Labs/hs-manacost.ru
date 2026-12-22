"""Check completed services without reading backup credentials."""
import json
from pathlib import Path
import subprocess
import sys
import time


def healthy(fields, hours, now, marker=0):
    if fields.get('Result') != 'success' or fields.get('ActiveState') != 'inactive':
        return False
    stamp = fields.get('ExecMainExitTimestamp', '')
    if not stamp or stamp == 'n/a':
        return bool(marker) and 0 <= now - marker <= hours * 3600
    completed = int(subprocess.check_output(['date', '-d', stamp, '+%s'], text=True))
    return 0 <= now - completed <= hours * 3600


if __name__ == '__main__':
    report = Path('/var/lib/hs-site-audit/report.json')
    marker = json.loads(report.read_text())['check_time']
    failed = False
    for name, limit in [('server-backup-core', 36), ('server-backup-check', 840),
                        ('hs-manacost-s3-backup', 48), ('hs-manacost-restore-drill', 840)]:
        props = subprocess.check_output(['systemctl', 'show', name + '.service',
                                         '-p', 'Result,ActiveState,ExecMainExitTimestamp'], text=True)
        timer = subprocess.run(['systemctl', 'is-active', '--quiet', name + '.timer'])
        enabled = subprocess.run(['systemctl', 'is-enabled', '--quiet', name + '.timer'])
        fields = dict(s.split('=', 1) for s in props.splitlines())
        fallback = marker if name == 'server-backup-check' else 0
        if timer.returncode or enabled.returncode or not healthy(fields, limit, time.time(), fallback):
            failed = True
            print(name, 'missing, running, failed or stale')
    sys.exit(failed)
