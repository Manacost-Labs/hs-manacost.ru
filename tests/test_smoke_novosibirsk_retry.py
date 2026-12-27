from __future__ import annotations

import os
import shlex
import subprocess
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[1]
SMOKE_SH = ROOT / "ops/smoke-check.sh"


class SmokeNovosibirskRetryTest(unittest.TestCase):
    def production(self, failure="", maintenance="false", code=28, interrupted_status="200"):
        # Replace curl at the process boundary. Require both domains on each
        # route to start before either can finish its first request.
        fixture = r"""
curl() (
  [[ " $* " == *" --fail-early "* && " $* " != *" --parallel "* ]] || return 7
  local -a args=()
  local arg
  for arg in "$@" --next; do
    if [[ "$arg" == --next ]]; then
      transfer "${args[@]}" || return $?
      args=()
    else
      args+=("$arg")
    fi
  done
)
transfer() {
  local ip headers body url status=200 region insecure=false compressed=false host bypass i
  while (( $# )); do
    case "$1" in
      --resolve) ip=${2##*:}; host=${2%:*} ;;
      --compressed) compressed=true ;;
      --noproxy) bypass=$2 ;;
      --insecure|-k) insecure=true ;;
      --dump-header) headers=$2 ;;
      --output) body=$2 ;;
      https://*) url=$1 ;;
    esac
    shift
  done
  [[ "$url" == "https://${host%:443}/"* && "$bypass" == '*' && "$compressed" == true ]] || return 7
  echo "$ip $url $headers $body $BASHPID $insecure" >> "$log"
  case "$ip" in
    151.80.21.140) region=origin ;;
    91.198.220.213) region=ru-moscow ;;
    186.246.28.244) region=ru-novosibirsk ;;
    *) return 8 ;;
  esac
  touch "$log.$ip.${host%:443}"
  for ((i=0; i<100; i++)); do
    [[ -e "$log.$ip.hs-manacost.ru" && -e "$log.$ip.hs-manacost.com" && -e "$log.91.198.220.213.hs-manacost.ru" ]] && break
    sleep .02
  done
  (( i < 100 )) || return 9
  if [[ "$ip" == 186.246.28.244 && "$url" == https://hs-manacost.ru/pwa-icons/icon-512.png ]]; then
    if [[ "$failure" == stuck || ( "$failure" == recover && ! -e "$log.failed" ) ]]; then
      touch "$log.failed"
      printf '%s\n' "$interrupted_status"
      return "$code"
    fi
  fi
  : > "$headers"
  : > "$body"
  if [[ "$failure" == missing_status && "$ip" == 186.246.28.244 && "$url" == https://hs-manacost.ru/wp-content ]]; then
    if [[ ! -e "$log.first" ]]; then
      touch "$log.first"
    elif [[ ! -e "$log.failed" ]]; then
      touch "$log.failed"
      printf '301\n'
      return "$code"
    else
      return 0
    fi
  fi
  if [[ "$url" == https://hs-manacost.com/* && "$failure" != mirror ]]; then
    printf 'X-Manacost-Mirror: active\nX-Robots-Tag: noindex\n' >> "$headers"
  fi
  case "$url" in
    */_proxy_health)
      if [[ "$failure" == region && "$region" == ru-moscow ]]; then region=wrong; fi
      echo "X-Proxy-Region: $region" >> "$headers" ;;
    */icon-*.png)
      echo 'Content-Type: image/png' >> "$headers"
      cp "public/pwa-icons/${url##*/}" "$body" ;;
    *.jpg) echo 'Content-Type: image/jpeg' >> "$headers" ;;
    */wp-content) status=301 ;;
    */__manacost_header_check_missing__/) status=404 ;;
    https://hs-manacost.ru/)
      if [[ "$failure" == transport && "$ip" == 151.80.21.140 ]]; then printf '000\n'; return 60; fi
      echo '<script src="/mcv/script.js" data-auto-track="false"></script><script id="manacost-umami-pageview"></script>' > "$body" ;;
  esac
  printf '%s\n' "$status"
}
sleep() { [[ "$1" == 2 ]] || command sleep "$@"; }
source ops/smoke-check.sh production
"""
        with tempfile.TemporaryDirectory() as tmp:
            log = Path(tmp) / "calls"
            work = Path(tmp) / "tmp"
            work.mkdir()
            result = subprocess.run(
                ["bash", "-c", fixture], cwd=ROOT, timeout=15, text=True, capture_output=True,
                env={"PATH": os.defpath, "log": str(log), "TMPDIR": str(work), "failure": failure,
                     "code": str(code), "interrupted_status": interrupted_status,
                     "MANACOST_SKIP_NOVOSIBIRSK": maintenance},
            )
            self.assertEqual(list(work.iterdir()), [])
            return result, [line.split() for line in log.read_text().splitlines()]

    def test_parallel_routes_keep_all_checks_and_private_responses(self):
        for maintenance, total in (("false", 64), ("true", 42)):
            with self.subTest(maintenance=maintenance):
                result, calls = self.production(maintenance=maintenance)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(result.stdout.count("OK: "), total)
                self.assertEqual(len(calls), total)
                ips = {"151.80.21.140", "91.198.220.213"}
                if maintenance == "false":
                    ips.add("186.246.28.244")
                self.assertEqual({call[0] for call in calls}, ips)
                for ip in ips:
                    for domain in ("hs-manacost.ru", "hs-manacost.com"):
                        paths = [url.removeprefix("https://" + domain) for addr, url, *_ in calls
                                 if addr == ip and url.startswith("https://" + domain)]
                        health = [] if ip == "151.80.21.140" else ["/_proxy_health"]
                        self.assertEqual(paths, health + ["/", "/wp-content/uploads/2026/07/728x90.jpg",
                                                         "/pwa-icons/icon-192.png", "/pwa-icons/icon-512.png"]
                                         + ["/", "/__manacost_header_check_missing__/", "/wp-content"] * 2)
                        worker = [call for call in calls if call[0] == ip and call[1].startswith("https://" + domain)]
                        self.assertEqual({call[5] for call in worker}, {"true" if ip == "151.80.21.140" else "false"})
                        self.assertEqual(len({call[4] for call in worker}), 1)
                for column in (2, 3):
                    self.assertEqual(len({call[column] for call in calls}), total)

    def test_mid_batch_failure_retries_only_the_failed_request(self):
        # 28 is a timeout. 16 is a connection closed by a node that reloads nginx after a cache purge.
        for failure, code, expected in (("recover", 28, 0), ("stuck", 28, 28), ("recover", 16, 0), ("stuck", 16, 16)):
            with self.subTest(failure=failure, code=code):
                result, calls = self.production(failure, code=code)
                self.assertEqual(result.returncode, expected, result.stderr)
                self.assertEqual(result.stderr.count("RETRY:"), 1)
                reason = {16: "lost its connection", 28: "timed out"}[code]
                self.assertIn(f"{reason} (curl {code})", result.stderr)
                paths = [url.removeprefix("https://hs-manacost.ru") for ip, url, *_ in calls
                         if ip == "186.246.28.244" and url.startswith("https://hs-manacost.ru/")]
                self.assertEqual(paths[4:6], ["/pwa-icons/icon-512.png"] * 2)
                self.assertEqual(paths[6:], [] if expected else
                                 ["/", "/__manacost_header_check_missing__/", "/wp-content"] * 2)
                self.assertEqual(result.stdout.count("OK: "), 57 if expected else 64)

    def test_retry_cannot_erase_an_unexpected_http_status(self):
        for code in (16, 28):
            with self.subTest(code=code):
                result, calls = self.production("recover", code=code, interrupted_status="503")
                self.assertNotEqual(result.returncode, 0)
                self.assertIn("returned 503, expected 200", result.stderr)
                self.assertNotIn("RETRY:", result.stderr)
                self.assertEqual(len([url for ip, url, *_ in calls if ip == "186.246.28.244"
                                      and url == "https://hs-manacost.ru/pwa-icons/icon-512.png"]), 1)

    def test_connection_lost_before_headers_can_recover(self):
        result, _ = self.production("recover", code=16, interrupted_status="000")
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stderr.count("RETRY:"), 1)
        self.assertEqual(result.stdout.count("OK: "), 64)

    def test_retry_must_report_its_own_final_status(self):
        result, _ = self.production("missing_status", code=16)
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(result.stderr.count("RETRY:"), 1)
        self.assertIn("incomplete curl status report", result.stderr)

    def test_other_transport_errors_stop_the_series_at_once(self):
        for code in (18, 56, 92):
            with self.subTest(code=code):
                result, calls = self.production("stuck", code=code)
                self.assertEqual(result.returncode, code, result.stderr)
                self.assertNotIn("RETRY:", result.stderr)
                self.assertEqual(result.stdout.count("OK: "), 57)
                self.assertEqual(len([url for ip, url, *_ in calls if ip == "186.246.28.244"
                                      and url == "https://hs-manacost.ru/pwa-icons/icon-512.png"]), 1)

    def test_worker_failure_blocks_success_and_other_workers_finish(self):
        for failure, expected in (("transport", 60), ("region", 1), ("mirror", 1)):
            with self.subTest(failure=failure):
                result, calls = self.production(failure)
                self.assertEqual(result.returncode, expected, result.stderr)
                self.assertNotIn("Smoke checks passed", result.stdout)
                self.assertIn("FAIL:", result.stderr)
                self.assertNotIn("RETRY:", result.stderr)
                self.assertTrue(any(ip == "186.246.28.244" and url.endswith("/wp-content")
                                    for ip, url, *_ in calls))

    def test_only_the_production_novosibirsk_timeout_retry_gets_a_longer_budget(self) -> None:
        completed = subprocess.run(["bash", "-n", str(SMOKE_SH)], capture_output=True, text=True, check=False)
        self.assertEqual(completed.returncode, 0, completed.stderr)
        source = SMOKE_SH.read_text(encoding="utf-8")
        # Load the real request function without running the live domain checks.
        functions, marker, _ = source.partition('if [[ "$mode" == ci ||')
        self.assertTrue(marker)
        probe = functions + r"""
sleep() { :; }
log="$temporary_directory/calls"
curl() {
  printf '%q ' "$@" >> "$log"
  echo >> "$log"
  if [[ ! -e "$temporary_directory/first" ]]; then
    touch "$temporary_directory/first"
    return 28
  fi
  printf 200
}
request "$2" "$3" /_proxy_health 200 >/dev/null
cat "$log"
"""
        for domain, ip, retry in (
            ("hs-manacost.ru", "186.246.28.244", ("12", "50")),
            ("hs-manacost.com", "186.246.28.244", ("7", "25")),
            ("hs-manacost.ru", "91.198.220.213", ("7", "25")),
            ("hs-manacost.ru", "151.80.21.140", ("7", "25")),
        ):
            with self.subTest(domain=domain, ip=ip):
                result = subprocess.run(
                    ["bash", "-s", "--", "production", domain, ip],
                    input=probe, capture_output=True, text=True, timeout=5,
                )
                self.assertEqual(result.returncode, 0, result.stderr)
                calls = [shlex.split(line) for line in result.stdout.splitlines()]
                self.assertEqual(len(calls), 2)
                for args, expected in zip(calls, [("7", "25"), retry]):
                    # curl uses the last occurrence of each timeout.
                    options = dict(zip(args, args[1:]))
                    self.assertEqual((options["--connect-timeout"], options["--max-time"]), expected)


if __name__ == "__main__":
    unittest.main()
