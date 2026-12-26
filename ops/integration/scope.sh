#!/usr/bin/env bash
# Stable per-worktree Compose ownership keeps cleanup away from other sessions.
integration_project_name() {
    local integration_root integration_hash
    integration_root=$(cd -- "${1:?project root required}" && pwd -P) || return
    integration_hash=$(printf '%s' "$integration_root" | sha256sum)
    printf 'hs-manacost-integration-%s\n' "${integration_hash:0:12}"
}

# A reused fixture may predate the extraction of shared tool modules.
integration_refresh_tool_modules() {
    local mu=${1:?fixture MU directory required}
    # Shared packages sort before their consumers during production file sync.
    cp -a wordpress/mu-plugins/{common-card-data,common-static-assets,common-virtual-page} "$mu/"
    find "$mu"/{common-card-data,common-static-assets,common-virtual-page} -type d -exec chmod 0755 {} +
    find "$mu"/{common-card-data,common-static-assets,common-virtual-page} -type f -exec chmod 0644 {} +
}

# A quota alone can exhaust a frame's CPU time in a burst on many cores.
integration_perf_cpus() {
    local count=${1:?CPU count required}
    if [[ "${GITHUB_ACTIONS:-}" == true ]]; then
        python3 -c 'import os, sys
print("--cpuset-cpus=" + ",".join(map(str, sorted(os.sched_getaffinity(0))[-int(sys.argv[1]):])))' "$count"
    else
        printf '%s\n' "--cpus=$count"
    fi
}

# Size of the container that runs the browser scripts of a suite: sets browser_limits for its `docker run` and
# browser_jobs. One script at a time keeps the usual CPUs and gigabytes of the suite. HS_BROWSER_JOBS scripts
# at once (tests/support/run-parts.mjs), never more than there are CPUs, get one of each, and the stand, sized
# for one browser, gets room for all of them. A suite with a single script takes them too: a page keeps several
# processes busy, so it waits less. `docker update` leaves the network alone.
# Uses the docker_command and compose arrays of the suite script.
# shellcheck disable=SC2034,SC2154
integration_browsers() {
    local cpus=${1:?usual CPUs required} memory=${2:?usual gigabytes required} jobs=${HS_BROWSER_JOBS:-1} most stand
    if [[ ! "$jobs" =~ ^[1-8]$ ]]; then
        echo 'HS_BROWSER_JOBS must be a number from 1 to 8' >&2
        return 2
    fi
    most=$(nproc)
    browser_jobs=$((jobs < most ? jobs : most))
    if ((browser_jobs > 1)); then
        cpus=$browser_jobs memory=$browser_jobs
        if [[ "${HS_TIME_BUDGETS:-enforce}" != report ]]; then
            echo 'Scripts that run together slow each other down: HS_BROWSER_JOBS above 1 needs HS_TIME_BUDGETS=report' >&2
            return 2
        fi
        mapfile -t stand < <("${compose[@]}" ps -q wordpress database)
        "${docker_command[@]}" update --cpus "$cpus" --memory 2g --memory-swap 2g "${stand[@]}" >/dev/null
    fi
    browser_limits=("--cpus=$cpus" "--memory=${memory}g" "--pids-limit=$((256 * cpus))" -e "HS_BROWSER_JOBS=$browser_jobs")
}

# Every browser part that passes leaves its own report-<part>.json. The later steps of a suite read one
# report.json with all of them. A failed part ends the suite before that, so a failed job uploads report*.json.
integration_join_reports() {
    python3 - "$1" <<'PY'
import json, pathlib, sys
folder, joined = pathlib.Path(sys.argv[1]), {}
for path in sorted(folder.glob("report-*.json")):
    for key, value in json.loads(path.read_text(encoding="utf-8")).items():
        if isinstance(value, list):
            joined[key] = joined.get(key, []) + value
        elif isinstance(value, dict):
            joined[key] = {**joined.get(key, {}), **value}
        else:
            joined[key] = value
(folder / "report.json").write_text(json.dumps(joined, ensure_ascii=False, indent=2), encoding="utf-8")
PY
}
