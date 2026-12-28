#!/usr/bin/env bash
# Install or update Morph, the service that names the archetype of a deck code.
# Without --apply nothing is changed: the script only says what it would do.
set -euo pipefail

usage() {
    cat >&2 <<'USAGE'
Usage: ops/morph/install.sh [--apply] [--rollback] [--source DIR] [--prefix DIR]
  --apply       make the changes (root); without it, only show them
  --rollback    go back to the release that worked before the current one
  --source DIR  take the pinned revision from this git clone, not from GitHub
  --prefix DIR  work under DIR and leave systemd alone (for tests)
USAGE
    exit 2
}

apply=false rollback=false source_dir='' prefix=''
while (($#)); do
    case "$1" in
        --apply) apply=true ;;
        --rollback) rollback=true ;;
        --source) shift; source_dir=${1:-}; [[ -d "$source_dir" ]] || usage ;;
        --prefix) shift; prefix=${1:-}; [[ "$prefix" == /?* && -d "$prefix" && ! -L "$prefix" ]] || usage ;;
        *) usage ;;
    esac
    shift
done
prefix=${prefix%/}

here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
readonly here repository='https://github.com/Manacost-Labs/Morph.git' name='manacost-morph'
readonly app="$prefix/srv/$name" unit="$prefix/etc/systemd/system/$name.service"
readonly live_port=18096
sha=$(<"$here/REVISION")
readonly sha
work=''

fail() { echo "morph: $*" >&2; exit 1; }
say() { echo "morph: $*"; }
# The unpacked release is closed to writing.
trap 'if [[ -n "$work" ]]; then chmod -R u+w -- "$work"; rm -rf -- "$work"; fi' EXIT

[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || fail 'ops/morph/REVISION must hold one full commit SHA'
if [[ -z "$prefix" && "$apply" == true && $EUID -ne 0 ]]; then fail '--apply needs root'; fi

# A release pointer is a relative link to releases/<sha>, or does not exist.
pointer() {
    local link="$app/$1" target
    [[ -e "$link" || -L "$link" ]] || return 0
    [[ -L "$link" ]] || fail "$link is not a link"
    target=$(readlink -- "$link")
    [[ "$target" =~ ^releases/[0-9a-f]{40}$ && -d "$app/$target" && ! -L "$app/$target" ]] || fail "$link points to an unexpected place"
    echo "${target#releases/}"
}

point() {
    ln -sfn -- "releases/$2" "$app/.$1.new"
    mv -Tf -- "$app/.$1.new" "$app/$1"
}

# Asks the service on a port about its health and about one deck that must be decoded.
# With a process number as well it stops waiting as soon as that process ends.
answers() {
    python3 -I - "$@" <<'PY'
import json, sys, time, urllib.request

base = f"http://127.0.0.1:{sys.argv[1]}"
code = "AAECAea5AwSongbDgweD2gfziQgN4fgF0J4G3v8G/oMHqocHtpcHzpsHm7AHlb8Ht+EH1+kHvoEI+4kIAAA="
opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
error = "no answer"


def ended():
    if len(sys.argv) < 3:
        return False
    try:
        with open(f"/proc/{sys.argv[2]}/stat", encoding="utf-8", errors="replace") as stat:
            return stat.read().rsplit(")", 1)[1].split()[0] in "ZX"
    except OSError:
        return True


for _ in range(40):
    if ended():
        error = "the program has ended"
        break
    try:
        with opener.open(f"{base}/health", timeout=3) as reply:
            health = json.load(reply)
        ask = urllib.request.Request(f"{base}/detect", json.dumps({"codes": [code]}).encode(),
                                     {"Content-Type": "application/json"})
        with opener.open(ask, timeout=5) as reply:
            result = json.load(reply)["results"][0]
        if health["ok"] is True and result["hero_class"] and "archetype" in result and "confidence" in result:
            print(f"morph: healthy, knowledge {health['version']}")
            sys.exit(0)
        error = "unexpected answer"
    except (OSError, ValueError, KeyError, IndexError, TypeError) as problem:
        error = str(problem)
    time.sleep(0.5)
print(f"morph: {error}", file=sys.stderr)
sys.exit(1)
PY
}

# Starts a release on a spare port without root rights, before anything depends on it.
try_release() {
    local release=$1 port state pid status=0
    local -a as=()
    if ((EUID == 0)); then as=(setpriv --reuid=65534 --regid=65534 --clear-groups --no-new-privs); fi
    port=$(python3 -I -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])')
    state="$work/state"
    mkdir -m 0700 -- "$state"
    if ((EUID == 0)); then
        chmod 0711 -- "$work"
        chown 65534:65534 -- "$state"
    fi
    (
        cd -- "$release"
        exec env -i PATH=/usr/bin:/bin LANG=C.UTF-8 PYTHONDONTWRITEBYTECODE=1 MORPH_STATE="$state" \
            "${as[@]}" /usr/bin/python3 -m archetype_engine serve --host 127.0.0.1 --port "$port" --queue "$state/queue.jsonl"
    ) >/dev/null &
    pid=$!
    answers "$port" "$pid" || status=1
    kill "$pid" 2>/dev/null || true
    wait "$pid" 2>/dev/null || true
    return "$status"
}

# The pinned commit goes into a clone of our own, and only that one is unpacked: settings of the source clone
# (filters, attributes) are programs of its owner and must not run with the rights of this script.
fetch_pinned() {
    local clone=$1 from=$repository owner
    local -a reader=()
    git init --quiet --template= -- "$clone"
    if [[ -n "$source_dir" ]]; then
        from=$(cd -- "$source_dir" && pwd -P)
        owner=$(stat -c '%u:%g' -- "$from")
        # A local fetch starts git-upload-pack inside the source. Root starts it as the owner of the source, which
        # also passes git's check of ownership without trusting any foreign folder.
        if ((EUID == 0)) && [[ "$owner" != 0:* ]]; then
            reader=(--upload-pack "setpriv --reuid=${owner%:*} --regid=${owner#*:} --clear-groups --no-new-privs env -i PATH=/usr/bin:/bin HOME=/ GIT_PROTOCOL=version=2 git-upload-pack")
        fi
    fi
    git -C "$clone" fetch --quiet --depth 1 --no-tags --no-recurse-submodules "${reader[@]}" -- "$from" "$sha"
}

unpack() {
    local release="$app/releases/$sha" clone="$work/clone"
    fetch_pinned "$clone" || fail "the source has no commit $sha"
    [[ "$(git -C "$clone" rev-parse --verify --quiet "$sha^{commit}")" == "$sha" ]] || fail "the source has no commit $sha"
    mkdir -- "$work/release"
    # Only what the service runs: no tests, tools or pictures.
    git -C "$clone" archive "$sha" -- archetype_engine data | tar -x --no-same-owner -C "$work/release"
    [[ -z "$(find "$work/release" ! -type f ! -type d -print -quit)" ]] || fail 'the release has something besides files and folders'
    find "$work/release" -type d -exec chmod 0555 {} +
    find "$work/release" -type f -exec chmod 0444 {} +
    if ((EUID == 0)); then chown -R root:root -- "$work/release"; chmod 0711 -- "$work"; fi
    try_release "$work/release" || fail "release $sha does not work here; nothing was switched"
    # Moving a folder needs write permission on the folder itself.
    chmod 0755 -- "$work/release"
    mv -T -- "$work/release" "$release"
    chmod 0555 -- "$release"
}

restart() {
    if [[ -n "$prefix" ]]; then
        say 'test prefix: systemd is not touched'
        return 0
    fi
    systemctl daemon-reload && systemctl enable --quiet "$name.service" || return 1
    # Failed starts count against the limit of the unit; going back must not be refused because of them.
    systemctl reset-failed "$name.service" 2>/dev/null || true
    systemctl restart "$name.service" && answers "$live_port"
}

current=$(pointer current)
previous=$(pointer previous)

if [[ "$rollback" == true ]]; then
    [[ -n "$current" && -n "$previous" && "$previous" != "$current" ]] || fail 'there is no earlier release to go back to'
    say "back from $current to $previous"
    if [[ "$apply" != true ]]; then say 'dry run: no changes'; exit 0; fi
    point current "$previous"
    point previous "$current"
    restart || fail 'the earlier release does not answer either; see journalctl -u manacost-morph'
    say "running $previous"
    exit 0
fi

same_unit=false
if [[ -f "$unit" ]] && cmp -s -- "$here/$name.service" "$unit"; then same_unit=true; fi
say "pinned $sha, installed ${current:-nothing}"
if [[ "$current" == "$sha" && "$same_unit" == true ]] \
    && { [[ -n "$prefix" ]] || { systemctl is-active --quiet "$name.service" && answers "$live_port"; }; }; then
    say 'nothing to do'
    exit 0
fi
[[ -d "$app/releases/$sha" ]] || say "would unpack and try $app/releases/$sha"
[[ "$current" == "$sha" ]] || say "would switch $app/current"
[[ "$same_unit" == true ]] || say "would install $unit"
say "would restart $name.service and check it on port $live_port"
if [[ "$apply" != true ]]; then say 'dry run: no changes'; exit 0; fi

install -d -m 0755 -- "$app" "$app/releases" "$(dirname -- "$unit")"
if ((EUID == 0)); then
    for path in "$prefix/srv" "$app" "$app/releases"; do
        [[ ! -L "$path" && "$(stat -c %u -- "$path")" == 0 && $((8#$(stat -c %a -- "$path") & 022)) == 0 ]] \
            || fail "$path must belong to root and be closed to other writers"
    done
fi
# On the same disk as the releases, so that a release appears there whole.
work=$(mktemp -d -- "$app/.work.XXXXXX")
[[ -d "$app/releases/$sha" ]] || unpack
old_unit=''
if [[ -f "$unit" ]]; then old_unit="$work/unit"; cp -- "$unit" "$old_unit"; fi
install -m 0644 -- "$here/$name.service" "$unit"
if [[ "$current" != "$sha" ]]; then
    point current "$sha"
    [[ -z "$current" ]] || point previous "$current"
fi
if restart; then
    say "running $sha"
    exit 0
fi
if [[ -n "$current" && -n "$old_unit" ]]; then
    install -m 0644 -- "$old_unit" "$unit"
    point current "$current"
    if [[ -n "$previous" ]]; then point previous "$previous"; elif [[ "$current" != "$sha" ]]; then rm -f -- "$app/previous"; fi
    restart || fail 'the update failed and the earlier release does not answer; see journalctl -u manacost-morph'
    fail "the update failed; $current is running again"
fi
systemctl disable --now --quiet "$name.service" || true
fail 'the service does not answer and is stopped; see journalctl -u manacost-morph'
