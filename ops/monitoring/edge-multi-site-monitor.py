#!/usr/bin/env python3
"""Multi-site, 3-signal per-proxy health monitor and regional route quarantine controller.

Installed on the origin as /usr/local/sbin/edge-multi-site-monitor.

Signals checked per proxy (London, Moscow, Novosibirsk) and per site it serves
(hs-manacost.ru, kolodahearthstone.com, hearthpulse.net):
  1. local_nginx: HTTPS /_proxy_health or /_edge_lb_health on the proxy itself
  2. dynamic_uncached: cache-bypassed dynamic upstream probe (/wp-json/?_probe=..., /api/health/live?_probe=...)
  3. full_file_sha256: full published asset transfer, compared with the file on the origin
     (including Koloda's 419 KB editor.min.js that previously stalled at 16 KB)

Metrics recorded per probe:
  - tls_ms (time_appconnect)
  - ttfb_ms (time_starttransfer)
  - ttlb_ms (time_total)
  - http_code, bytes, cache_status, sha256_ok

Regional route control:
  - Compare two RU proxies only on the sites both of them serve. Moscow serves
    hs-manacost alone, so a Koloda or HearthPulse failure on Novosibirsk is
    logged but never moves the readers of hs-manacost.
  - When Origin itself is reachable locally and a RU proxy fails FAIL_RUNS runs
    in a row while a RU peer is healthy and in rotation, create the quarantine
    file of that proxy. /_edge_lb_health then returns HTTP 503 and Cloudflare LB
    steers traffic away.
  - Remove the file after CLEAN_RUNS consecutive clean runs. A lossy path passes
    a run now and then, so two clean runs prove nothing.
  - Put the file back if it disappeared from /run during a quarantine.
"""
import argparse
import hashlib
import json
import os
import subprocess
import sys
import tempfile
import time
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone
from pathlib import Path

STATE_PATH = Path("/var/lib/koloda-monitor/edge-multi-site-state.json")
LOG_PATH = Path("/var/log/edge-multi-site-monitor.jsonl")

ORIGIN_IP = "151.80.21.140"
FAIL_RUNS = 2
CLEAN_RUNS = 10

EDGES = {
    "london": {
        "ip": "57.129.183.118",
        "pool_group": "eu",
        "ssh": ["ssh", "-i", "/home/debian/.ssh/koloda_proxy_ed25519", "-o", "BatchMode=yes", "-o", "ConnectTimeout=6", "debian@57.129.183.118"],
        "sudo": "sudo -n ",
    },
    # Moscow only forwards TCP. Its TLS endpoint runs on this host, so its
    # quarantine file is local: see ops/nginx/timeweb/relay.conf.
    "moscow": {
        "ip": "91.198.220.213",
        "pool_group": "ru",
        "sites": ("hs-manacost.ru",),
        "quarantine_file": "/run/manacost-timeweb/quarantine",
    },
    "novosibirsk": {
        "ip": "186.246.28.244",
        "pool_group": "ru",
        "ssh": ["ssh", "-i", "/root/.ssh/koloda_proxy_ru-novosibirsk_ed25519", "-o", "BatchMode=yes", "-o", "ConnectTimeout=15", "root@186.246.28.244"],
        "sudo": "",
    },
}

SITES = {
    "hs-manacost.ru": {
        "local_path": "/_edge_lb_health",
        "dynamic_path": "/wp-json/?_probe={nonce}",
        "file_path": "/wp-includes/js/dist/blocks.min.js?ver=6.8",
    },
    "kolodahearthstone.com": {
        "local_path": "/_edge_lb_health",
        "dynamic_path": "/wp-json/?_probe={nonce}",
        "file_path": "/wp-includes/js/dist/editor.min.js?ver=6.8",
    },
    "hearthpulse.net": {
        # The origin knows this site under its older name.
        "origin_host": "arena.hs-manacost.ru",
        "local_path": "/_proxy_health",
        "dynamic_path": "/api/health/live?_probe={nonce}",
        "file_path": "/class_icon/deathknight.png",
    },
}


def origin_is_healthy_locally() -> bool:
    p = subprocess.run(
        [
            "curl", "-ksS", "--noproxy", "*", "--connect-timeout", "2", "--max-time", "4",
            "-H", "Host: arena.hs-manacost.ru",
            "-o", "/dev/null", "-w", "%{http_code}",
            f"https://{ORIGIN_IP}/api/health/live",
        ],
        capture_output=True,
        text=True,
    )
    return p.returncode == 0 and p.stdout.strip() == "200"


def origin_sha256(site: str) -> str | None:
    host = SITES[site].get("origin_host", site)
    p = subprocess.run(
        ["curl", "-ksS", "--compressed", "--noproxy", "*", "--connect-timeout", "2", "--max-time", "4",
         "--resolve", f"{host}:443:{ORIGIN_IP}", "-w", "%{stderr}%{http_code}",
         f"https://{host}{SITES[site]['file_path']}"],
        capture_output=True,
    )
    good = p.returncode == 0 and p.stderr.strip() == b"200" and p.stdout
    return hashlib.sha256(p.stdout).hexdigest() if good else None


def learn_assets(state: dict) -> None:
    """Remember the last three versions the origin served, newest first.

    After an update of WordPress Moscow shows the new file at once, while the
    cache of Novosibirsk keeps the previous one. Neither of them is broken.
    """
    with ThreadPoolExecutor(max_workers=len(SITES)) as pool:
        fresh = dict(zip(SITES, pool.map(origin_sha256, SITES)))
    for site, sha in fresh.items():
        known = state["assets"].get(site, [])
        if sha:
            state["assets"][site] = [sha, *(old for old in known if old != sha)][:3]


def sites_of(edge_name: str) -> tuple[str, ...]:
    return EDGES[edge_name].get("sites", tuple(SITES))


def curl_probe(host: str, ip: str, path: str, max_time: int = 12, compressed: bool = True, verify_sha256: tuple[str, ...] = (), allow_codes: tuple[int, ...] = (200,)) -> dict:
    with tempfile.NamedTemporaryFile(delete=False) as tf:
        out_file = tf.name
    try:
        cmd = [
            "curl", "-sS", "--noproxy", "*",
            "--connect-timeout", "4",
            "--max-time", str(max_time),
            "--resolve", f"{host}:443:{ip}",
            "-o", out_file,
            "-w", "%{http_code}|%{time_appconnect}|%{time_starttransfer}|%{time_total}|%{size_download}|%header{x-proxy-cache}",
        ]
        if compressed:
            cmd.append("--compressed")
        cmd.append(f"https://{host}{path}")
        proc = subprocess.run(cmd, capture_output=True, text=True)
        parts = (proc.stdout.strip().split("|") + ["", "", "", "", "", ""])[:6]
        code = int(parts[0]) if parts[0].isdigit() else 0
        tls_ms = round(float(parts[1] or 0.0) * 1000.0, 2)
        ttfb_ms = round(float(parts[2] or 0.0) * 1000.0, 2)
        ttlb_ms = round(float(parts[3] or 0.0) * 1000.0, 2)
        wire_bytes = int(parts[4]) if parts[4].isdigit() else 0
        cache_hdr = parts[5]

        body = Path(out_file).read_bytes() if os.path.exists(out_file) else b""
        actual_sha = hashlib.sha256(body).hexdigest() if verify_sha256 else None
        sha_ok = (actual_sha in verify_sha256) if verify_sha256 else True
        ok = (proc.returncode == 0) and (code in allow_codes) and sha_ok

        res = {
            "ok": ok,
            "http_code": code,
            "tls_ms": tls_ms,
            "ttfb_ms": ttfb_ms,
            "ttlb_ms": ttlb_ms,
            "wire_bytes": wire_bytes,
            "decoded_bytes": len(body),
            "cache": cache_hdr,
        }
        if verify_sha256:
            res["sha256_ok"] = sha_ok
            if not sha_ok:
                res["actual_sha256"] = actual_sha
        if proc.returncode != 0 or not ok:
            res["error"] = proc.stderr.strip()[-240:]
        return res
    finally:
        try:
            os.unlink(out_file)
        except OSError:
            pass


def set_quarantine(edge_name: str, quarantine: bool, reason: str = "") -> bool:
    cfg = EDGES[edge_name]
    note = reason.replace("'", "").replace('"', "").replace("\n", " ")[:120]
    if "quarantine_file" in cfg:
        path = Path(cfg["quarantine_file"])
        try:
            if quarantine:
                # The folder belongs to the relay's account: never follow its links.
                flags = os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW
                with open(os.open(path, flags, 0o644), "w", encoding="utf-8") as f:
                    f.write(note + "\n")
            else:
                path.unlink(missing_ok=True)
            return True
        except OSError:
            return False

    remote = (f"sh -c 'printf \"%s\\n\" \"{note}\" > /run/edge-route-quarantine'" if quarantine
              else "rm -f /run/edge-route-quarantine")
    ssh = cfg["ssh"]
    if edge_name == "novosibirsk" and os.geteuid() != 0:
        ssh = ["sudo", "-n"] + ssh
    try:
        # A lossy path needs several retransmits to finish the handshake.
        p = subprocess.run(ssh + [cfg["sudo"] + remote], capture_output=True, text=True, timeout=18)
    except subprocess.TimeoutExpired:
        return False
    return p.returncode == 0


def load_state() -> dict:
    """Start from scratch when the file is missing or has an unexpected shape."""
    try:
        state = json.loads(STATE_PATH.read_text())
        parts = [state.get("edges", {}), state.get("assets", {})]
        if not all(isinstance(part, dict) for part in parts) \
                or not all(isinstance(edge, dict) for edge in parts[0].values()) \
                or not all(isinstance(known, list) for known in parts[1].values()):
            raise ValueError("unexpected shape")
    except (OSError, ValueError, AttributeError):
        parts = [{}, {}]
    return {"edges": parts[0], "assets": parts[1]}


def save_state(state: dict) -> None:
    STATE_PATH.parent.mkdir(parents=True, exist_ok=True)
    tmp = STATE_PATH.with_suffix(".tmp")
    tmp.write_text(json.dumps(state, indent=2, sort_keys=True) + "\n")
    tmp.replace(STATE_PATH)


def probe_site(edge_name: str, site: str, nonce: str, origin_up: bool, quarantined: bool, known: list) -> dict:
    ip, scfg = EDGES[edge_name]["ip"], SITES[site]
    # Allow 503 on /_edge_lb_health ONLY if already quarantined so we still test real traffic!
    local_allow = (200, 503) if quarantined and scfg["local_path"] == "/_edge_lb_health" else (200,)
    # Before the losses the slowest one percent took under 7 seconds.
    signals = {
        "local_nginx": curl_probe(site, ip, scfg["local_path"], max_time=6, compressed=False, allow_codes=local_allow),
        "dynamic_uncached": curl_probe(site, ip, scfg["dynamic_path"].format(nonce=nonce), max_time=8),
        "full_file_sha256": curl_probe(site, ip, scfg["file_path"], max_time=8, verify_sha256=tuple(known)),
    }
    reasons = [
        f"{site}:{name.split('_')[0]}:{result['http_code']}"
        for name, result in signals.items()
        if not result["ok"] and not (name == "dynamic_uncached" and not origin_up)
    ]
    return {"ok": not reasons, "fail_reasons": reasons, **signals}


def probe_edges(state: dict, nonce: str, origin_up: bool) -> dict:
    """Check every pair at once: one after another a sick node ate the 55-second limit."""
    pairs = [(edge, site) for edge in EDGES for site in sites_of(edge)]
    quarantined = {edge: bool(state["edges"].get(edge, {}).get("quarantined")) for edge in EDGES}
    with ThreadPoolExecutor(max_workers=len(pairs)) as pool:
        results = list(pool.map(
            lambda pair: probe_site(
                *pair, nonce, origin_up, quarantined[pair[0]], state.get("assets", {}).get(pair[1], [])), pairs))
    reports = {}
    for (edge, site), result in zip(pairs, results):
        rep = reports.setdefault(edge, {
            "ip": EDGES[edge]["ip"], "pool_group": EDGES[edge]["pool_group"],
            "ok": True, "fail_reasons": [], "sites": {}})
        reasons = result.pop("fail_reasons")
        rep["sites"][site] = result
        rep["fail_reasons"] += reasons
        rep["ok"] = rep["ok"] and result["ok"]
    return reports


def shared_sites(edge_name: str) -> set[str]:
    """Sites that this proxy and another one of its group both serve."""
    group = EDGES[edge_name]["pool_group"]
    return {
        site for other in EDGES
        if other != edge_name and EDGES[other]["pool_group"] == group
        for site in set(sites_of(other)) & set(sites_of(edge_name))
    }


def count_runs(state: dict, reports: dict) -> None:
    for edge_name, rep in reports.items():
        st = state["edges"].setdefault(edge_name, {"fail_streak": 0, "pass_streak": 0, "quarantined": False})
        shared = shared_sites(edge_name) or set(rep["sites"])
        clean = all(rep["sites"][site]["ok"] for site in shared)
        st["pass_streak"] = st.get("pass_streak", 0) + 1 if clean else 0
        st["fail_streak"] = 0 if clean else st.get("fail_streak", 0) + 1


def decide(state: dict, reports: dict) -> list[tuple[str, bool, str]]:
    """Return (edge, quarantine, reason) for every change of the routing."""
    actions = []
    leaving = set()
    for edge_name, rep in reports.items():
        st = state["edges"][edge_name]
        shared = shared_sites(edge_name)
        if st.get("quarantined"):
            if st["pass_streak"] >= CLEAN_RUNS:
                actions.append((edge_name, False, ""))
            elif any(site in rep["sites"] and SITES[site]["local_path"] == "/_edge_lb_health"
                     and rep["sites"][site]["local_nginx"]["http_code"] == 200 for site in shared):
                actions.append((edge_name, True, st.get("quarantine_reason", "restored")))
            continue
        peer_ready = any(
            other != edge_name
            and other not in leaving
            and reports[other]["pool_group"] == rep["pool_group"]
            and not state["edges"][other].get("quarantined")
            and state["edges"][other]["pass_streak"] > 0
            for other in reports
        )
        if shared and st["fail_streak"] >= FAIL_RUNS and peer_ready:
            reasons = [r for r in rep["fail_reasons"] if r.split(":")[0] in shared]
            actions.append((edge_name, True, ",".join(reasons) or "multi-site-signal-failure"))
            leaving.add(edge_name)
    return actions


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--no-quarantine-act", action="store_true", help="Observe only; do not change the routing, state or log")
    ap.add_argument("--stdout", action="store_true", help="Also print JSON summary to stdout")
    args = ap.parse_args()

    now_iso = datetime.now(timezone.utc).isoformat()
    origin_up = origin_is_healthy_locally()
    state = load_state()
    learn_assets(state)
    reports = probe_edges(state, f"{int(time.time() * 1000)}", origin_up)
    count_runs(state, reports)
    actions = decide(state, reports) if origin_up else []
    failed = []

    if not args.no_quarantine_act:
        # Keep the counters even if the change of routing below is cut short.
        save_state(state)
        for edge_name, quarantine, reason in actions:
            if not set_quarantine(edge_name, quarantine, reason):
                failed.append(edge_name)
                continue
            st = state["edges"][edge_name]
            if quarantine and not st.get("quarantined"):
                st.update(quarantined_at=now_iso, quarantine_reason=reason)
            elif not quarantine:
                st["recovered_at"] = now_iso
            st["quarantined"] = quarantine
        save_state(state)

    record = {
        "timestamp": now_iso,
        "origin_healthy_local": origin_up,
        "edges": reports,
        "state": state["edges"],
        "actions": [{"edge": edge, "quarantine": on, "reason": why, "applied": edge not in failed}
                    for edge, on, why in actions],
    }
    if not args.no_quarantine_act:
        try:
            LOG_PATH.parent.mkdir(parents=True, exist_ok=True)
            with open(LOG_PATH, "a", encoding="utf-8") as f:
                f.write(json.dumps(record, ensure_ascii=False) + "\n")
        except OSError:
            pass

    if args.stdout:
        print(json.dumps(record, indent=2, ensure_ascii=False))

    return 0 if all(r["ok"] for r in reports.values()) else 1


if __name__ == "__main__":
    sys.exit(main())
