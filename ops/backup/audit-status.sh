#!/usr/bin/env bash
set -euo pipefail

# Systemd may unload the finished oneshot or lose its start timestamp at reboot.
# server-backup-check atomically publishes this record only after its restore test.
monthly_check_epoch() {
    local status_dir=/var/lib/server-backup/status
    local record="$status_dir/check.last_success"
    local dir line stamp trigger completed triggered
    local stamp_pattern='[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[+-][0-9]{2}:[0-9]{2}'
    for dir in "${status_dir%/*}" "$status_dir"; do
        [[ -d "$dir" && ! -L "$dir" && $(stat -c '%u:%a' -- "$dir") == 0:700 ]] || return 1
    done
    [[ -f "$record" && ! -L "$record" && $(stat -c '%u:%a' -- "$record") == 0:600 ]] || return 1
    IFS= read -r line < "$record" || return 1
    [[ "$line" =~ ^($stamp_pattern)' snapshot=restore-test-ok'$ ]] || return 1
    stamp=${BASH_REMATCH[1]}
    [[ $(stat -c %s -- "$record") == "$(( ${#line} + 1 ))" ]] || return 1

    trigger=$(LC_ALL=C systemctl show server-backup-check.timer -p LastTriggerUSec --value) || return 1
    [[ "$trigger" =~ ^[A-Z][a-z]{2}" "[0-9]{4}-[0-9]{2}-[0-9]{2}" "[0-9]{2}:[0-9]{2}:[0-9]{2}" " ]] || return 1
    triggered=$(LC_ALL=C date -d "$trigger" +%s) || return 1
    completed=$(date -d "$stamp" +%s) || return 1
    (( triggered > 0 && completed >= triggered )) || return 1
    printf '%s\n' "$completed"
}

check_unit() {
    local timer=$1 service=$2 maximum_age_hours=$3
    systemctl is-enabled --quiet "$timer"
    systemctl is-active --quiet "$timer"
    local fields=LoadState,ActiveState,SubState,Job,Result,ExecMainCode,ExecMainStatus,ExecMainStartTimestamp,ExecMainExitTimestamp
    local output name value started ended start_epoch end_epoch now
    local -A state=()
    # Read one service snapshot. Result is already "success" while a new job runs.
    output=$(LC_ALL=C systemctl show "$service" --all -p "$fields")
    while IFS='=' read -r name value; do
        case ",$fields," in
            *,"$name",*) state[$name]=$value ;;
            *) return 1 ;;
        esac
    done <<< "$output"
    if [[ ${state[LoadState]-} != loaded || ${state[ActiveState]-} != inactive ||
          ${state[SubState]-} != dead || ${state[Job]-unknown} != '' ||
          ${state[Result]-} != success || ${state[ExecMainStatus]-} != 0 ]]; then
        echo "$service has no terminal successful result or has a pending job" >&2
        return 1
    fi

    started=${state[ExecMainStartTimestamp]-unknown}
    ended=${state[ExecMainExitTimestamp]-unknown}
    if [[ "$service" == server-backup-check.service && ${state[ExecMainCode]-} == 0 &&
          ( -z "$started" || "$started" == n/a ) && ( -z "$ended" || "$ended" == n/a ) ]]; then
        start_epoch=$(monthly_check_epoch) \
            || { echo "$service has no verifiable recent successful check" >&2; return 1; }
        end_epoch=$start_epoch
    else
        if [[ ${state[ExecMainCode]-} != 1 || -z "$started" || -z "$ended" ]]; then
            echo "$service has no completed successful invocation" >&2
            return 1
        fi
        start_epoch=$(LC_ALL=C date -d "$started" +%s)
        end_epoch=$(LC_ALL=C date -d "$ended" +%s)
    fi
    now=$(date +%s)
    if (( start_epoch <= 0 || start_epoch > end_epoch || end_epoch > now ||
          now - start_epoch > maximum_age_hours * 3600 )); then
        echo "$service has stale or inconsistent invocation timestamps" >&2
        return 1
    fi
    printf '%s: successful, %sh old\n' "$service" "$(( (now - start_epoch) / 3600 ))"
}

check_unit server-backup-core.timer server-backup-core.service 36
check_unit server-backup-check.timer server-backup-check.service 840

if [[ -f /etc/hs-manacost/backup.env ]]; then
    check_unit hs-manacost-s3-backup.timer hs-manacost-s3-backup.service 48
    check_unit hs-manacost-restore-drill.timer hs-manacost-restore-drill.service 840
else
    echo "Independent S3 backup destination is not configured at /etc/hs-manacost/backup.env" >&2
    exit 2
fi
