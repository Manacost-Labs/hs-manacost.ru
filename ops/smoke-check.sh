#!/usr/bin/env bash
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

mode="${1:-production}"
case "$mode" in
  ci|production|all) ;;
  *) echo 'Usage: ./ops/smoke-check.sh [ci|production|all]' >&2; exit 2 ;;
esac

origin_ip='151.80.21.140'
edge_ips=('91.198.220.213' '186.246.28.244')
edge_regions=('ru-moscow' 'ru-novosibirsk')
skip_novosibirsk="${MANACOST_SKIP_NOVOSIBIRSK:-false}"
image_path='/wp-content/uploads/2026/07/728x90.jpg'
temporary_directory="$(mktemp -d)"
trap 'wait; rm -rf "$temporary_directory"' EXIT

case "$skip_novosibirsk" in
  true|false) ;;
  *) echo 'MANACOST_SKIP_NOVOSIBIRSK must be true or false' >&2; exit 2 ;;
esac

skip_edge_for_maintenance() {
  local region="$1"
  if [[ "$skip_novosibirsk" == true && "$region" == 'ru-novosibirsk' ]]; then
    echo 'SKIP: ru-novosibirsk edge is in declared maintenance'
    return 0
  fi
  return 1
}

request() {
  local domain="$1"
  local ip="$2"
  local path="$3"
  local expected_status="$4"
  local insecure="${5:-false}"
  local headers_file="$temporary_directory/headers"
  local body_file="$temporary_directory/body"
  local curl_args=(
    --noproxy '*'
    --silent
    --show-error
    --connect-timeout 7
    --max-time 25
    --resolve "$domain:443:$ip"
    --dump-header "$headers_file"
    --output "$body_file"
    --write-out '%{http_code}'
  )

  local probe_socket=/run/manacost-moscow-probe/https.sock
  local -a route=()
  if [[ "$ip" == '194.67.92.242' && -S "$probe_socket" && -w "$probe_socket" ]]; then
    route=(--unix-socket "$probe_socket")
    if [[ "$path" == '/_proxy_health' ]]; then
      echo "Probing $domain on ru-moscow from ru-novosibirsk"
    fi
  fi

  if [[ "$insecure" == true ]]; then
    curl_args+=(--insecure)
  fi

  local status curl_exit=0
  status="$(curl "${curl_args[@]}" "${route[@]}" "https://$domain$path")" || curl_exit=$?
  if [[ "$curl_exit" == 28 ]]; then
    echo "RETRY: $domain via $ip$path timed out (curl 28), retrying once in 2 s" >&2
    if [[ "$domain" == hs-manacost.ru && "$ip" == 186.246.28.244 ]]; then
      curl_args+=(--connect-timeout 12 --max-time 50)
    fi
    sleep 2
    : > "$headers_file"
    : > "$body_file"
    curl_exit=0
    status="$(curl "${curl_args[@]}" "${route[@]}" "https://$domain$path")" || curl_exit=$?
  fi
  if [[ "$curl_exit" != 0 ]]; then
    echo "FAIL: $domain via $ip$path curl exit $curl_exit" >&2
    return "$curl_exit"
  fi
  if [[ "$status" != "$expected_status" ]]; then
    echo "FAIL: $domain via $ip$path returned $status, expected $expected_status" >&2
    return 1
  fi

  echo "OK: $domain via $ip$path -> $status"
  if [[ "$path" != '/_proxy_health' ]]; then
    assert_host_policy "$domain" "$path"
  fi
}

header_value() {
  local name="$1"
  awk -F': *' -v wanted="$name" '
    tolower($1) == tolower(wanted) {
      gsub("\r", "", $2)
      value = $2
    }
    END { print value }
  ' "$temporary_directory/headers"
}

assert_host_policy() {
  local domain="$1" path="$2" robots marker
  robots="$(header_value 'X-Robots-Tag')"
  marker="$(header_value 'X-Manacost-Mirror')"
  if [[ "$domain" == 'hs-manacost.com' ]]; then
    if [[ "$marker" != 'active' || ! ${robots,,} =~ (^|[[:space:],])noindex($|[[:space:],]) ]]; then
      echo "FAIL: $domain$path is missing the mirror marker or noindex header" >&2
      return 1
    fi
  elif [[ "$domain" == 'hs-manacost.ru' ]]; then
    if [[ -n "$marker" ]]; then
      echo "FAIL: primary $domain$path received the mirror marker" >&2
      return 1
    fi
    # A page-level 404 noindex is valid; public HTML/assets/redirects must not
    # inherit a site-wide mirror robots policy.
    if [[ "$path" != '/__manacost_header_check_missing__/' && ${robots,,} =~ (^|[[:space:],])noindex($|[[:space:],]) ]]; then
      echo "FAIL: primary $domain$path received noindex" >&2
      return 1
    fi
  fi
}

check_edge() {
  local domain="$1"
  local ip="$2"
  local region="$3"
  local root_status="$4"

  request "$domain" "$ip" '/_proxy_health' '200'
  local actual_region
  actual_region="$(header_value 'X-Proxy-Region')"
  if [[ "$actual_region" != "$region" ]]; then
    echo "FAIL: $domain via $ip reports region '$actual_region', expected '$region'" >&2
    return 1
  fi

  request "$domain" "$ip" '/' "$root_status"
}

check_ci() {
  python3 -B "$repo_root/tests/test_umami_views.py"
  # Fetch only public JavaScript. Chromium intercepts every pageview locally.
  curl --proto '=https' --fail --silent --show-error --retry 2 --max-time 20 \
    https://hs-manacost.ru/mcv/script.js -o "$temporary_directory/tracker.js"
  UMAMI_VIEWS_TEST_SCRIPT="$temporary_directory/tracker.js" node "$repo_root/tests/umami-pageview-smoke.cjs"
}

check_pwa_icons() {
  local domain="$1" ip="$2" insecure="${3:-false}" size
  for size in 192 512; do
    request "$domain" "$ip" "/pwa-icons/icon-$size.png" '200' "$insecure"
    if [[ "$(header_value 'Content-Type')" != image/png* ]]; then
      echo "FAIL: $domain via $ip returned a non-PNG PWA icon" >&2
      return 1
    fi
    python3 - "$temporary_directory/body" "$size" <<'PY'
import struct
import sys

with open(sys.argv[1], "rb") as icon:
    header = icon.read(24)
expected = int(sys.argv[2])
if (len(header) != 24 or header[:8] != b"\x89PNG\r\n\x1a\n"
        or header[12:16] != b"IHDR"
        or struct.unpack(">II", header[16:24]) != (expected, expected)):
    raise SystemExit(f"FAIL: PWA icon must be a {expected}x{expected} PNG")
PY
  done
}

check_production_route() {
  local ip="$1" region="$2" domain insecure=false _attempt
  local temporary_directory="$temporary_directory/$region"
  mkdir "$temporary_directory"
  for domain in hs-manacost.ru hs-manacost.com; do
    if [[ "$ip" == "$origin_ip" ]]; then
      insecure=true
      request "$domain" "$ip" '/' '200' true
    else
      check_edge "$domain" "$ip" "$region" '200'
    fi
    request "$domain" "$ip" "$image_path" '200' "$insecure"
    if [[ "$ip" != "$origin_ip" && "$(header_value 'Content-Type')" != image/* ]]; then
      echo "FAIL: $domain via $ip did not return an image content type" >&2
      return 1
    fi
    check_pwa_icons "$domain" "$ip" "$insecure"

    for _attempt in 1 2; do
      request "$domain" "$ip" '/' '200' "$insecure"
      assert_umami_pageview_tag "$domain"
      request "$domain" "$ip" '/__manacost_header_check_missing__/' '404' "$insecure"
      request "$domain" "$ip" '/wp-content' '301' "$insecure"
    done
  done
}

check_production() {
  # One worker per route (at most three). Keep repeated requests on each
  # route sequential so the second pass still exercises warm responses.
  local ip region pid status=0 index=0
  local -a regions=(origin "${edge_regions[@]}") workers=()
  for ip in "$origin_ip" "${edge_ips[@]}"; do
    region="${regions[index]}"
    index=$((index + 1))
    if skip_edge_for_maintenance "$region"; then
      continue
    fi
    check_production_route "$ip" "$region" &
    workers+=("$!")
  done
  for pid in "${workers[@]}"; do
    wait "$pid" || status=$?
  done
  return "$status"
}

assert_umami_pageview_tag() {
  python3 - "$temporary_directory/body" "$1" <<'PY'
from html.parser import HTMLParser
from pathlib import Path
import sys

class Tracker(HTMLParser):
    count = 0
    boot_count = 0

    def handle_starttag(self, tag, raw_attrs):
        attrs = dict(raw_attrs)
        if tag != "script":
            return
        if "/mcv/script.js" in (attrs.get("src") or ""):
            if attrs.get("data-auto-track") != "false" or not executable(attrs):
                raise SystemExit("FAIL: the Umami tracker is delayed or can count prerenders")
            self.count += 1
        if attrs.get("id") == "manacost-umami-pageview" and executable(attrs):
            self.boot_count += 1

def executable(attrs):
    return attrs.get("type") in (None, "text/javascript", "application/javascript")

parser = Tracker()
parser.feed(Path(sys.argv[1]).read_text(encoding="utf-8"))
expected = int(sys.argv[2] == "hs-manacost.ru")
if (parser.count, parser.boot_count) != (expected, expected):
    raise SystemExit(f"FAIL: {sys.argv[2]} rendered {parser.count} Umami trackers and "
                     f"{parser.boot_count} executable pageview hooks, expected {expected} each")
PY
}

if [[ "$mode" == ci || "$mode" == all ]]; then
  check_ci
fi

if [[ "$mode" == production || "$mode" == all ]]; then
  check_production
fi

echo "Smoke checks passed: $mode"
