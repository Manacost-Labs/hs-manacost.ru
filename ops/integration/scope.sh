#!/usr/bin/env bash
# Stable per-worktree Compose ownership keeps cleanup away from other sessions.
integration_project_name() {
    local integration_root integration_hash
    integration_root=$(cd -- "${1:?project root required}" && pwd -P) || return
    integration_hash=$(printf '%s' "$integration_root" | sha256sum)
    printf 'hs-manacost-integration-%s\n' "${integration_hash:0:12}"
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
