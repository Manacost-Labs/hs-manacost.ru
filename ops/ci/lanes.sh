#!/usr/bin/env bash
# Suites that share a runner (GROUPS in quality_plan.py, HS_LANES here) work side by side.
# Every suite gets a lane: an overlay copy of the checkout, a port and a Compose project.
#   lanes.sh start           start every suite of HS_LANES in the background
#   lanes.sh run <command>   show the lane of this suite and exit with its status
#   lanes.sh report          after a failure: the other suites and all diagnostics
# start changes the network of the whole machine, so only a disposable GitHub runner gets
# lanes. Anywhere else the same steps run their suites one after another.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
# Not in RUNNER_TEMP: at the end of a job the runner would delete every file of every lane.
root="${TMPDIR:-/tmp}/hs-lanes"
read -ra suites <<<"${HS_LANES:-}"

disposable() { [[ "${RUNNER_ENVIRONMENT:-}" == github-hosted ]]; }

suite_command() {
    local mode=''
    # The nightly run judges the frame budgets of this page on a stand of its own.
    if [[ $1 == arena-card-tiers ]]; then mode=' --functional'; fi
    echo "bash ops/integration/$1.sh$mode"
}

run_lane() {
    local lane="$root/$1" port=$2 before=$3 status=0 command
    if [[ -n $before ]]; then tail --pid="$before" -f /dev/null; fi
    read -ra command <"$lane/command"
    SECONDS=0
    cd "$lane/checkout"
    HS_KEEP_STAND=1 WP_TEST_PORT=$port "${command[@]}" || status=$?
    echo "$1: exit status $status after $SECONDS s"
    echo "$status" >"$lane/status"
}

start() {
    if ! disposable; then
        echo 'Not a disposable GitHub runner. The suites run one after another.'
        return
    fi
    # shellcheck source=ops/integration/scope.sh
    source ops/integration/scope.sh
    # Chromium drops every open request when an address of the host changes. Containers add
    # IPv6 addresses and networks add IPv4 ones, so there is no IPv6, all networks exist
    # before the first browser, and stop.sh leaves the stands alone (HS_KEEP_STAND).
    sudo sysctl -qw net.ipv6.conf.all.disable_ipv6=1 net.ipv6.conf.default.disable_ipv6=1
    local i suite lane project before slots=${#suites[@]}
    for suite in "${suites[@]}"; do
        lane="$root/$suite"
        mkdir -p "$lane"/{upper,work,checkout}
        sudo mount -t overlay overlay \
            -o "lowerdir=$PWD,upperdir=$lane/upper,workdir=$lane/work" "$lane/checkout"
        project=$(integration_project_name "$lane/checkout")
        docker network create --label "com.docker.compose.project=$project" \
            --label com.docker.compose.network=default "${project}_default" >/dev/null
    done
    # Runners of a private repository have two cores and 7 GB: two stands at a time.
    if (( $(nproc) < 4 )); then slots=2; fi
    for i in "${!suites[@]}"; do
        suite=${suites[i]}
        lane="$root/$suite"
        before=''
        if (( i >= slots )); then before=$(<"$root/${suites[i - slots]}/pid"); fi
        suite_command "$suite" >"$lane/command"
        run_lane "$suite" "$((8901 + i))" "$before" >"$lane/log" 2>&1 </dev/null &
        echo "$!" >"$lane/pid"
        echo "$suite: http://127.0.0.1:$((8901 + i))"
    done
}

# Print the log of a lane until it ends. A lane without a status was killed.
show() {
    local lane="$root/$1"
    if [[ ! -f $lane/pid ]]; then
        echo "::error::Suite $1 never started."
        return 1
    fi
    tail --pid="$(<"$lane/pid")" -s 0.2 -n +1 -f "$lane/log"
    touch "$lane/shown"
    if [[ ! -s $lane/status ]]; then
        echo "::error::Suite $1 was killed."
        return 1
    fi
    return "$(<"$lane/status")"
}

run() {
    local suite expected
    suite=$(basename "$2" .sh)
    if disposable && [[ " ${suites[*]} " == *" $suite "* ]]; then
        expected=$(suite_command "$suite")
        if [[ "$*" != "$expected" ]]; then
            echo "::error::The lane of $suite ran '$expected', not '$*'."
            return 1
        fi
        show "$suite"
        return
    fi
    # The web server owns files of the previous site. Move the whole directory aside.
    if [[ -d .artifacts/integration ]]; then
        mv .artifacts/integration ".artifacts/integration-before-$suite"
    fi
    exec "$@"
}

report() {
    disposable || return 0
    local suite failed=0
    for suite in "${suites[@]}"; do
        if [[ -f $root/$suite/shown ]]; then continue; fi
        echo "::group::$suite"
        if show "$suite"; then
            echo '::endgroup::'
            echo "$suite passed."
        else
            echo '::endgroup::'
            echo "::error::Suite $suite failed too."
            failed=1
        fi
    done
    # An overlay must not see its checkout change, so copy after the last lane. Take only the
    # reports of a suite: .artifacts/integration holds the site and its passwords.
    for suite in "${suites[@]}"; do
        if [[ -d $root/$suite/checkout/.artifacts/$suite ]]; then
            mkdir -p .artifacts
            sudo cp -a "$root/$suite/checkout/.artifacts/$suite" .artifacts/
        fi
    done
    return "$failed"
}

case "${1:-}" in
    start | report) "$1" ;;
    run) run "${@:2}" ;;
    *) echo 'Usage: lanes.sh start | run <command> | report' >&2; exit 2 ;;
esac
