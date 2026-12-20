#!/usr/bin/env bash
set -euo pipefail

check_unit() {
    local timer=$1 service=$2 maximum_age_hours=$3
    if ! systemctl is-enabled --quiet "$timer" || ! systemctl is-active --quiet "$timer"; then
        echo "$timer is disabled or inactive" >&2
        return 1
    fi
    local properties key value started='' finished='' state='' result='' epoch age
    properties=$(systemctl show "$service" -p ActiveState -p Result -p ExecMainStartTimestamp -p ExecMainExitTimestamp) \
        || { echo "$service status unavailable" >&2; return 1; }
    while IFS='=' read -r key value; do
        case "$key" in
            ActiveState) state=$value ;;
            Result) result=$value ;;
            ExecMainStartTimestamp) started=$value ;;
            ExecMainExitTimestamp) finished=$value ;;
        esac
    done <<<"$properties"
    [[ $result == success ]] \
        || { echo "$service last result is not successful" >&2; return 1; }
    [[ $state == inactive && -n $finished && $finished != n/a && -n $started && $started != n/a ]] \
        || { echo "$service has no completed run (state=$state)" >&2; return 1; }
    epoch=$(date -d "$started" +%s) || return 1
    age=$(( ($(date +%s) - epoch) / 3600 ))
    (( age <= maximum_age_hours )) \
        || { echo "$service is stale (${age}h > ${maximum_age_hours}h)" >&2; return 1; }
    printf '%s: successful, %sh old\n' "$service" "$age"
}

status=0
check_unit server-backup-core.timer server-backup-core.service 36 || status=1
check_unit server-backup-check.timer server-backup-check.service 840 || status=1

if [[ -f /etc/hs-manacost/backup.env ]]; then
    check_unit hs-manacost-s3-backup.timer hs-manacost-s3-backup.service 48 || status=1
    check_unit hs-manacost-restore-drill.timer hs-manacost-restore-drill.service 840 || status=1
else
    echo "Independent S3 backup destination is not configured at /etc/hs-manacost/backup.env" >&2
    exit 2
fi
exit "$status"
