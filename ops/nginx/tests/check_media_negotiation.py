#!/usr/bin/env python3
"""Exercise the real media delivery configuration with an isolated fake S3.

Only loopback sockets and a private temporary directory are used. No live
configuration, WordPress, credentials, media objects or services are mutated.
"""
import argparse
import base64
import hashlib
import http.client
import http.server
import re
import shutil
import socket
import subprocess
import tempfile
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import unquote, urlsplit

ROOT = Path(__file__).resolve().parents[3]
SOURCE = ROOT / "ops/nginx/media-negotiation"
FALLBACK_UPSTREAM = ROOT / "ops/nginx/media-s3-fallback-upstream-http.conf"
BUCKET = "https://hs-manacost-media-3az.s3.eu-west-par.io.cloud.ovh.net"
PREFIX = "/wp-content/uploads/2026/09/hs-media-7716-dfxxbv2-production-jpg/"
CURRENT_UPLOAD_PREFIX = "/wp-content/uploads/2026/09/real-article/"
FUTURE_UPLOAD_PREFIX = "/wp-content/uploads/2027/01/real-article/"
BACKFILLED_UPLOAD_PREFIX = "/wp-content/uploads/2021/01/archive/"
HISTORICAL_UPLOAD_PREFIX = "/wp-content/uploads/2020/12/archive/"
MODERN = "image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8"


class ObjectStorage(http.server.BaseHTTPRequestHandler):
    objects = {}
    requests = []
    response_headers = {}
    delays = {}

    def do_HEAD(self):
        self.do_GET()

    def do_GET(self):
        path = unquote(urlsplit(self.path).path)
        self.requests.append((path, dict(self.headers)))
        # A slow storage service delays every peer, including a retry.
        delay = 2.5 if path == PREFIX + "slow-original.jpg" else self.delays.pop(path, 0)
        if delay:
            time.sleep(delay)
            if delay > 2 and path.endswith((".avif", ".webp")):
                # The optional upstream's read timeout should already have fired.
                self.close_connection = True
                return
        if path == PREFIX + "interrupted.jpg" and len(self.requests) == 1:
            self.close_connection = True
            self.connection.shutdown(socket.SHUT_RDWR)
            return
        status, mime, body = self.objects.get(path, (403, "application/xml", b"absent"))
        total = len(body)
        if status == 200 and self.headers.get("Range") == "bytes=0-1":
            status, body = 206, body[:2]
        self.send_response(status)
        self.send_header("Content-Type", mime)
        self.send_header("Content-Length", str(len(body)))
        policy = self.response_headers.get(path, {"Cache-Control": "public, max-age=31536000, immutable"})
        for header, value in policy.items():
            self.send_header(header, value)
        self.send_header("x-amz-request-id", "private-upstream-marker")
        if status == 206:
            self.send_header("Content-Range", f"bytes 0-1/{total}")
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(body)

    def log_message(self, *_args):
        pass


def check_sidecar_cache(request, public, authenticated):
    objects = ObjectStorage.objects
    requests = ObjectStorage.requests
    key = PREFIX + "repeat.png"
    objects[key] = (200, "image/png", b"original")
    objects[key + ".avif"] = (200, "image/avif", b"avif")
    objects[key + ".webp"] = (200, "image/webp", b"webp")
    # Offload uses anonymous public-read objects, often with no TTL header.
    ObjectStorage.response_headers[key + ".webp"] = {}
    requests.clear()
    for accept, mime, payload in (
        (MODERN, "image/avif", b"avif"), ("image/avif;q=0,image/webp", "image/webp", b"webp"),
        ("image/avif", "image/avif", b"avif"), ("image/webp", "image/webp", b"webp"),
        (MODERN, "image/avif", b"avif"), ("image/webp", "image/webp", b"webp"),
        (None, "image/png", b"original"), ("*/*", "image/png", b"original"),
    ):
        status, headers, body = request("repeat.png", accept)
        assert (status, headers["Content-Type"], body) == (200, mime, payload), (accept, headers, body)
        assert headers["Vary"] == "Accept" and "max-age=604800" in headers["Cache-Control"]
    paths = [path for path, _ in requests]
    assert paths == [key + ".avif", key + ".webp", key, key], paths

    # A hit must not outrank a new local copy or cross hosts, credentials or versions.
    objects[key + ".avif"] = (200, "image/avif", b"updated")
    for extra in ({"Cookie": "fixture=1"}, {"Authorization": "Bearer fixture"}, {"Cache-Control": "no-cache"},
                  {"Pragma": "no-cache"}, {"Range": "bytes=0-1"}, {"If-Range": '"original"'},
                  {"Host": "test.hs-manacost.ru", "Authorization": authenticated}):
        assert request("repeat.png", MODERN, extra=extra)[2] == b"updated", extra.keys()
    assert request("repeat.png?ver=2", MODERN)[2] == b"updated"
    status, headers, body = request("repeat.png", MODERN, "HEAD")
    assert (status, headers["Content-Length"], body) == (200, str(len(b"updated")), b"")
    assert request("repeat.png", MODERN)[2] == b"avif"
    _, headers, body = request("repeat.png", MODERN, extra={"Host": "hs-manacost.com"})
    assert body == b"updated" and headers["X-Robots-Tag"] == "noindex, follow"
    assert all("Cookie" not in headers and "Authorization" not in headers for _, headers in requests)
    objects[key + ".webp"] = (200, "image/webp", b"new-webp")
    assert request("repeat.png", "image/webp", extra={"Host": "cache-off.invalid"})[2] == b"new-webp"
    objects[key + ".webp"] = (200, "image/webp", b"latest-webp")
    assert request("repeat.png", "image/webp", extra={"Host": "cache-off.invalid"})[2] == b"latest-webp"
    for extension, accept in ((".avif", MODERN), (".webp", "image/webp")):
        local = public / (key + extension).lstrip("/")
        # A direct URL uses a different location and can leave a negative
        # entry in nginx's shared file cache before the optimizer publishes.
        assert request("repeat.png" + extension)[0] == 200
        local.write_bytes(b"local")
        assert request("repeat.png", accept)[2] == b"local", extension

    # Hold one cold fill in flight while a second reader asks for the same variant.
    shared = PREFIX + "shared.jpg.webp"
    objects[shared] = (200, "image/webp", b"shared")
    ObjectStorage.delays[shared] = 0.1
    requests.clear()
    with ThreadPoolExecutor(max_workers=2) as pool:
        readers = [pool.submit(request, "shared.jpg", "image/webp") for _ in range(2)]
        assert [reader.result()[2] for reader in readers] == [b"shared", b"shared"]
    assert [path for path, _ in requests] == [shared], "concurrent readers filled the same key twice"
    print(f"Origin requests: 3 AVIF -> {paths.count(key + '.avif')}, 3 WebP -> {paths.count(key + '.webp')}, "
          f"2 originals -> {paths.count(key)}, 2 concurrent WebP -> {len(requests)}")


def check_uncacheable_responses(request):
    # An upstream lifetime must never override the public, complete image requirement.
    for index, (status, mime, body, headers) in enumerate((
        (200, "image/webp", b"private", {"Cache-Control": "private, max-age=31536000"}),
        (200, "image/webp", b"no-store", {"Cache-Control": "public, no-store"}),
        (200, "image/webp", b"no-cache", {"Cache-Control": "no-cache"}),
        (200, "image/webp", b"short", {"Cache-Control": "public, max-age=5"}),
        (200, "image/webp", b"one-hour", {"Cache-Control": "public, max-age=3600"}),
        (200, "image/webp", b"cookie", {"Set-Cookie": "synthetic=1"}),
        (200, "image/webp", b"varies", {"Vary": "Cookie"}),
        (200, "image/webp", b"disabled", {"X-Accel-Expires": "0"}),
        (200, "image/webp", b"expired", {"Expires": "Thu, 01 Jan 1970 00:00:00 GMT"}),
        (200, "image/webp", b"partial", {"Content-Range": "bytes 0-6/8"}),
        (200, "image/webp", b"encoded", {"Content-Encoding": "gzip"}),
        (200, "image/webp", b"", {}),
        (200, "image/webp", b"x" * 1_000_000, {}),
        (200, "image/avif", b"wrong-format", {}),
        (200, "text/html", b"wrong-type", {}),
        (206, "image/webp", b"partial", {"Cache-Control": "public, max-age=31536000"}),
        (301, "image/webp", b"redirect", {"Cache-Control": "public, max-age=31536000"}),
        (401, "image/webp", b"denied", {"Cache-Control": "public, max-age=31536000"}),
    )):
        name = f"skip-{index}.jpg"
        key = PREFIX + name + ".webp"
        ObjectStorage.objects[key] = (status, mime, body)
        ObjectStorage.response_headers[key] = headers
        code, response, received = request(name, "image/webp")
        assert code == status, index
        if status == 200 and len(body) == 1_000_000:
            assert received == body and "max-age=604800" in response["Cache-Control"]
        else:
            assert response["Cache-Control"] == "no-store", (index, response)
        ObjectStorage.objects[key] = (200, "image/webp", b"recovered")
        assert request(name, "image/webp")[2] == b"recovered", index


def check_edge_recovery(request, edge):
    # A successful fallback after a transient AVIF failure must not pin the
    # inferior format on an edge. Respect private upstream metadata there too.
    for index, (status, mime, data, headers) in enumerate((
        (429, "text/plain", b"limited", {}), (503, "text/plain", b"outage", {}),
        (200, "image/avif", b"private", {"Cache-Control": "private, no-store"}),
        (200, "image/avif", b"cookie", {"Set-Cookie": "synthetic=1"}),
        (200, "image/avif", b"varies", {"Vary": "Cookie"}),
        (200, "text/html", b"invalid", {}), (200, "image/avif", b"", {}),
    )):
        name = f"edge-recovery-{edge}-{index}.jpg"
        avif = PREFIX + name + ".avif"
        ObjectStorage.objects[avif] = (status, mime, data)
        ObjectStorage.response_headers[avif] = headers
        ObjectStorage.objects[PREFIX + name + ".webp"] = (200, "image/webp", b"fallback")
        code, response, body = request(name, MODERN, target=edge)
        assert (code, body) == (200, data if status == 200 else b"fallback")
        assert response["Cache-Control"] == "no-store" and "Set-Cookie" not in response, (index, response)
        ObjectStorage.objects[avif] = (200, "image/avif", b"published")
        ObjectStorage.response_headers[avif] = {}
        for expected in ("MISS", "HIT"):
            code, response, body = request(name, MODERN, target=edge)
            assert (code, response["X-Test-Cache"], body) == (200, expected, b"published"), (index, response)


def check_fallback_cache_policy(request):
    results = {}
    for transient in (429, 503):
        name = f"revalidate-{transient}.jpg"
        webp = PREFIX + name + ".webp"
        ObjectStorage.objects[PREFIX + name + ".avif"] = (transient, "text/plain", b"busy")
        ObjectStorage.objects[webp] = (200, "image/webp", b"webp")
        ObjectStorage.response_headers[webp] = {"ETag": '"webp-v1"'}
        status, headers, body = request(name, MODERN)
        assert (status, body, headers["Cache-Control"]) == (200, b"webp", "no-store")
        status, headers, body = request(name, MODERN, extra={"If-None-Match": headers["ETag"]})
        assert (status, body) == (304, b""), headers
        results[f"conditional-{transient}"] = headers.get("Cache-Control")

    for key, policy in (("private", {"Cache-Control": "private"}),
                        ("no-store", {"Cache-Control": "no-store"}),
                        ("short", {"Cache-Control": "public, max-age=3600"}),
                        ("cookie", {"Set-Cookie": "synthetic=1"}),
                        ("vary", {"Vary": "Cookie"})):
        name = f"original-{key}.jpg"
        ObjectStorage.objects[PREFIX + name] = (200, "image/jpeg", b"original")
        ObjectStorage.response_headers[PREFIX + name] = policy
        status, headers, body = request(name, MODERN)
        assert (status, body) == (200, b"original") and "Set-Cookie" not in headers
        results[key] = headers.get("Cache-Control")
    assert set(results.values()) == {"no-store"}, results


def check_variant_recovery(request):
    # The lower-priority WebP may be reused, but the missing AVIF must be
    # tried again. Start each failure on a cold key, then publish both formats.
    for failure in (403, 404, 429, 500, 502, 503, 504):
        name = f"recover-{failure}.jpg"
        key = PREFIX + name
        ObjectStorage.objects[key] = (200, "image/jpeg", b"original")
        ObjectStorage.objects[key + ".avif"] = (failure, "text/plain", b"error")
        ObjectStorage.objects[key + ".webp"] = (failure, "text/plain", b"error")
        ObjectStorage.requests.clear()
        assert request(name, MODERN)[2] == b"original", failure
        ObjectStorage.objects[key + ".webp"] = (200, "image/webp", b"webp")
        for _ in range(2):
            _, headers, body = request(name, MODERN)
            assert body == b"webp", failure
            assert (headers["Cache-Control"] == "no-store") == (failure not in (403, 404)), (failure, headers)
        ObjectStorage.objects[key + ".avif"] = (200, "image/avif", b"avif")
        assert request(name, MODERN)[2] == b"avif", failure
        assert request(name, MODERN)[2] == b"avif", failure
        paths = [path.removeprefix(key) for path, _ in ObjectStorage.requests]
        assert paths == [".avif", ".webp", "", ".avif", ".webp", ".avif", ".avif"], (failure, paths)


def check_timeout_and_expiry(request, error_log, real_ttl):
    expiring = PREFIX + "expires.jpg.avif"
    ObjectStorage.objects[expiring] = (200, "image/avif", b"first")
    ObjectStorage.requests.clear()
    started = time.monotonic()
    assert request("expires.jpg", MODERN)[2] == b"first"
    assert request("expires.jpg", MODERN)[2] == b"first"
    assert len(ObjectStorage.requests) == 1

    # While the entry ages out, a different AVIF really times out at nginx.
    # Its recovered response must outrank the cached WebP.
    slow = PREFIX + "slow.jpg"
    ObjectStorage.delays[slow + ".avif"] = 2.5
    ObjectStorage.objects[slow + ".avif"] = (200, "image/avif", b"recovered")
    ObjectStorage.objects[slow + ".webp"] = (200, "image/webp", b"fallback")
    _, headers, body = request("slow.jpg", MODERN)
    assert body == b"fallback" and headers["Cache-Control"] == "no-store", headers
    assert "upstream timed out" in error_log.read_text()
    assert request("slow.jpg", MODERN)[2] == b"recovered"

    ObjectStorage.objects[expiring] = (503, "image/avif", b"outage")
    ObjectStorage.objects[PREFIX + "expires.jpg"] = (429, "text/plain", b"limited")
    if real_ttl:
        time.sleep(max(0, started + 58 - time.monotonic()))
        assert request("expires.jpg", "image/avif")[2] == b"first"
        time.sleep(4)
    status, headers, _ = request("expires.jpg", "image/avif")
    assert status == 429 and headers["Cache-Control"] == "no-store", (status, headers)
    ObjectStorage.objects[expiring] = (200, "image/avif", b"refreshed")
    assert request("expires.jpg", "image/avif")[2] == b"refreshed"
    if real_ttl:
        print("Unscaled cache TTL: warm at 58s, expired at 62s, canonical error and recovery PASS")


def main(real_ttl=False):
    nginx = shutil.which("nginx") or "/usr/sbin/nginx"
    # Verified TLS must not share the legacy implicit upstream peer/session
    # cache with proxy locations that do not load trusted certificates.
    assert "upstream hs_media_verified_s3" in (SOURCE / "http.conf").read_text()
    assert "proxy_pass https://hs_media_verified_s3;" in (SOURCE / "proxy.conf").read_text()
    # The legacy fallback resolves several OVH addresses; a stalled handshake
    # must fail over within seconds, not after nginx's 60 s default.
    fallback = (ROOT / "ops/nginx/resources/00-object-storage-fallback.conf").read_text()
    assert "proxy_connect_timeout 3s;" in fallback
    assert "proxy_next_upstream_tries 3;" in fallback
    # Every object-storage miss used to pay a fresh TCP+TLS handshake to Paris;
    # both pools reuse connections and expire idle ones before OVH does (60 s).
    assert "proxy_pass https://hs_media_s3_fallback;" in fallback
    fallback_upstream = FALLBACK_UPSTREAM.read_text()
    for pool, text in (("hs_media_verified_s3", (SOURCE / "http.conf").read_text()),
                       ("hs_media_s3_fallback", fallback_upstream)):
        block = re.search(rf"upstream {pool} \{{(?P<body>[^}}]*)\}}", text)
        assert block, f"{pool} upstream is missing"
        assert re.search(r"^\s*keepalive \d+;", block["body"], re.MULTILINE), f"{pool} has no keepalive pool"
        idle = re.search(r"^\s*keepalive_timeout (\d+)s;", block["body"], re.MULTILINE)
        assert idle and int(idle[1]) < 60, f"{pool} keepalive_timeout must stay below the OVH 60 s idle close"
    with tempfile.TemporaryDirectory(prefix="hs-media-negotiation-") as temporary:
        work = Path(temporary)
        upstream = http.server.ThreadingHTTPServer(("127.0.0.1", 0), ObjectStorage)
        thread = threading.Thread(target=upstream.serve_forever, daemon=True)
        thread.start()
        ports = []
        for _ in range(3):
            with socket.socket() as candidate:
                candidate.bind(("127.0.0.1", 0))
                ports.append(candidate.getsockname()[1])
        port = ports[0]
        # Substitute only transport, paths and the clock for cache expiration.
        for source in SOURCE.glob("*.conf"):
            content = source.read_text().replace(str(SOURCE), str(work))
            content = content.replace("/etc/nginx/hs-media-negotiation", str(work))
            content = content.replace("/var/cache/hs-media-variants", f"{work}/variants")
            if not real_ttl:
                content = content.replace("proxy_cache_valid 200 60s;", "proxy_cache_valid 200 1s;")
            content = content.replace(BUCKET, f"http://127.0.0.1:{upstream.server_port}")
            content = content.replace("https://hs_media_verified_s3", "http://hs_media_verified_s3")
            # Two logical peers, as with OVH DNS, backed by the same recording fixture.
            peer = f"127.0.0.1:{upstream.server_port}"
            content = content.replace(BUCKET.removeprefix("https://") + ":443", f"{peer} max_fails=0; server {peer}")
            (work / source.name).write_text(content)
        if (work / "server.conf").exists():
            route = f"include {work}/server.conf;"
            for filename in ("00-object-storage-fallback.conf", "01-image-variants.conf"):
                route += (ROOT / "ops/nginx/resources" / filename).read_text().replace(
                    BUCKET, f"http://127.0.0.1:{upstream.server_port}"
                ).replace("https://hs_media_s3_fallback", "http://hs_media_s3_fallback")
            maps = f"include {work}/http.conf;" + fallback_upstream.replace(
                BUCKET.removeprefix("https://") + ":443", f"127.0.0.1:{upstream.server_port}"
            )
        else:
            # RED: current production route only returns the original format.
            route = (ROOT / "ops/nginx/resources/01-image-variants.conf").read_text()
            route += "location @hs_manacost_media_object_storage { return 404; }"
            maps = ""
        config = work / "nginx.conf"
        # Disposable fixture credential, never a production account/session.
        fixture_secret = "isolated-nginx-test"
        fixture_hash = base64.b64encode(hashlib.sha1(fixture_secret.encode()).digest()).decode()
        (work / "htpasswd").write_text(f"fixture:{{SHA}}{fixture_hash}\n")
        authenticated = "Basic " + base64.b64encode(f"fixture:{fixture_secret}".encode()).decode()
        edge_config = ""
        for index, edge_port in enumerate(ports[1:]):
            edge_config += f"""
                proxy_cache_path {work}/edge-{index} keys_zone=edge{index}:1m;
                server {{ listen 127.0.0.1:{edge_port};
                    location / {{
                        proxy_pass http://127.0.0.1:{port};
                        proxy_set_header Host $host;
                        proxy_cache edge{index}; proxy_cache_valid 200 1m;
                        proxy_cache_valid 403 404 429 500 502 503 504 1m;
                        add_header X-Test-Cache $upstream_cache_status always;
                    }}
                }}"""
        config.write_text(f"""daemon off; master_process off;
            error_log {work}/error.log; pid {work}/nginx.pid;
            events {{ worker_connections 64; }}
            http {{
                include /etc/nginx/mime.types;
                access_log off; client_body_temp_path {work}/body;
                proxy_temp_path {work}/proxy;
                {maps}
                {edge_config}
                server {{
                    listen 127.0.0.1:{port}; server_name hs-manacost.ru;
                    # The origin normally remembers absent paths for two minutes.
                    open_file_cache max=512 inactive=2m;
                    open_file_cache_valid 2m;
                    open_file_cache_errors on;
                    root {work}/public; {route}
                    location / {{ return 404; }}
                }}
                server {{
                    listen 127.0.0.1:{port}; server_name test.hs-manacost.ru;
                    root {work}/public;
                    auth_basic "Isolated staging fixture";
                    auth_basic_user_file {work}/htpasswd;
                    client_max_body_size 1k;
                    {route}
                    location /upload {{ return 204; }}
                }}
            }}""")
        image = work / "public" / (PREFIX + "all.jpg").lstrip("/")
        image.parent.mkdir(parents=True)
        image.write_bytes(b"original")
        image.with_suffix(".jpg.webp").write_bytes(b"webp")
        image.with_suffix(".jpg.avif").write_bytes(b"avif")
        subprocess.run([nginx, "-t", "-c", str(config), "-p", temporary], check=True)
        process = subprocess.Popen([nginx, "-c", str(config), "-p", temporary])
        try:
            for attempt in range(50):
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                        break
                except OSError:
                    if process.poll() is not None or attempt == 49:
                        raise RuntimeError("isolated nginx failed to start")
                    time.sleep(0.05)

            def request(name, accept=None, method="GET", extra=None, target=port):
                return request_from_prefix(PREFIX, name, accept, method, extra, target)

            def request_from_prefix(prefix, name, accept=None, method="GET", extra=None, target=port):
                client = http.client.HTTPConnection("127.0.0.1", target, timeout=5)
                headers = {"Host": "hs-manacost.ru", **(extra or {})}
                if accept is not None:
                    headers["Accept"] = accept
                try:
                    client.request(method, prefix + name, headers=headers)
                    response = client.getresponse()
                    return response.status, dict(response.getheaders()), response.read()
                finally:
                    client.close()

            ObjectStorage.objects[PREFIX + "interrupted.jpg"] = (200, "image/jpeg", b"second-peer")
            assert request("interrupted.jpg")[2] == b"second-peer"
            assert len(ObjectStorage.requests) == 2
            ObjectStorage.requests.clear()
            ObjectStorage.objects[PREFIX + "slow-original.jpg"] = (200, "image/jpeg", b"slow original")
            status, _, body = request("slow-original.jpg")
            assert (status, body) == (200, b"slow original"), (status, len(ObjectStorage.requests))
            assert len(ObjectStorage.requests) == 1, "A slow original should not need a second peer"

            for failure in (403, 404, 429, 500, 502, 503, 504):
                ObjectStorage.requests.clear()
                ObjectStorage.objects[PREFIX + "failed.jpg"] = (failure, "text/plain", b"fail")
                assert request("failed.jpg")[0] == (404 if failure == 403 else failure)
                assert len(ObjectStorage.requests) == 1, "Do not retry application responses"
            ObjectStorage.requests.clear()
            status, headers, body = request("all.jpg", "image/avif,image/webp")
            assert (status, body) == (200, b"avif"), (status, headers, body)
            assert headers["Content-Type"] == "image/avif", headers
            assert request("all.jpg.webp")[2] == b"webp"
            assert request("all.jpg.avif")[2] == b"avif"

            # New real article uploads must receive the same safe negotiation
            # as the synthetic canary; pre-2021 uploads remain out of scope.
            current_image = work / "public" / (CURRENT_UPLOAD_PREFIX + "fresh.jpg").lstrip("/")
            current_image.parent.mkdir(parents=True)
            current_image.write_bytes(b"current-original")
            current_image.with_suffix(".jpg.webp").write_bytes(b"current-webp")
            status, headers, body = request_from_prefix(
                CURRENT_UPLOAD_PREFIX,
                "fresh.jpg",
                "image/webp",
            )
            assert (status, body) == (200, b"current-webp"), (status, headers, body)
            assert headers["Content-Type"] == "image/webp", headers
            assert request_from_prefix(CURRENT_UPLOAD_PREFIX, "fresh.jpg")[2] == b"current-original"

            future_image = work / "public" / (FUTURE_UPLOAD_PREFIX + "fresh.jpg").lstrip("/")
            future_image.parent.mkdir(parents=True)
            future_image.write_bytes(b"future-original")
            future_image.with_suffix(".jpg.webp").write_bytes(b"future-webp")
            assert request_from_prefix(FUTURE_UPLOAD_PREFIX, "fresh.jpg", "image/webp")[2] == b"future-webp"

            # 2021-2025 sidecars come from the bounded backfill and negotiate like new uploads.
            backfilled_image = work / "public" / (BACKFILLED_UPLOAD_PREFIX + "old.jpg").lstrip("/")
            backfilled_image.parent.mkdir(parents=True)
            backfilled_image.write_bytes(b"backfilled-original")
            backfilled_image.with_suffix(".jpg.webp").write_bytes(b"backfilled-webp")
            assert request_from_prefix(BACKFILLED_UPLOAD_PREFIX, "old.jpg", "image/webp")[2] == b"backfilled-webp"
            assert request_from_prefix(BACKFILLED_UPLOAD_PREFIX, "old.jpg")[2] == b"backfilled-original"

            historical_image = work / "public" / (HISTORICAL_UPLOAD_PREFIX + "old.jpg").lstrip("/")
            historical_image.parent.mkdir(parents=True)
            historical_image.write_bytes(b"historical-original")
            historical_image.with_suffix(".jpg.webp").write_bytes(b"historical-webp")
            status, headers, body = request_from_prefix(
                HISTORICAL_UPLOAD_PREFIX,
                "old.jpg",
                "image/webp",
            )
            assert (status, body) == (200, b"historical-original"), (status, headers, body)
            assert headers["Content-Type"] == "image/jpeg", headers

            # Offload removes every local copy. New uploads must still negotiate
            # sidecars in S3 and always retain a remotely served original.
            for extension, mime, payload in (
                ("", "image/jpeg", b"current-remote-original"),
                (".webp", "image/webp", b"current-remote-webp"),
                (".avif", "image/avif", b"current-remote-avif"),
            ):
                ObjectStorage.objects[CURRENT_UPLOAD_PREFIX + "offloaded.jpg" + extension] = (200, mime, payload)
            for accept, expected in (("image/avif,image/webp", b"current-remote-avif"),
                                     ("image/webp", b"current-remote-webp"),
                                     (None, b"current-remote-original")):
                status, headers, body = request_from_prefix(CURRENT_UPLOAD_PREFIX, "offloaded.jpg", accept)
                assert (status, body) == (200, expected), (status, headers, body)
            for failure in (403, 404, 429, 503):
                # Force a fresh read of this previously successful URL.
                bypass = {"Cache-Control": "no-cache"}
                ObjectStorage.objects[CURRENT_UPLOAD_PREFIX + "offloaded.jpg.avif"] = (failure, "text/plain", b"error")
                assert request_from_prefix(CURRENT_UPLOAD_PREFIX, "offloaded.jpg", MODERN, extra=bypass)[2] == b"current-remote-webp", failure
                ObjectStorage.objects[CURRENT_UPLOAD_PREFIX + "offloaded.jpg.webp"] = (failure, "text/plain", b"error")
                assert request_from_prefix(CURRENT_UPLOAD_PREFIX, "offloaded.jpg", MODERN, extra=bypass)[2] == b"current-remote-original", failure
                ObjectStorage.objects[CURRENT_UPLOAD_PREFIX + "offloaded.jpg.webp"] = (200, "image/webp", b"current-remote-webp")
            ObjectStorage.objects[CURRENT_UPLOAD_PREFIX + "offloaded.jpg.avif"] = (200, "image/avif", b"current-remote-avif")

            for accept, expected in (
                (None, b"original"), ("*/*", b"original"), ("image/*", b"original"),
                ("image/webp", b"webp"), ("image/avif;q=0,image/webp", b"webp"),
                ("image/avif;q=0.000,image/webp;q=0", b"original"),
                ("image/avif;q=0.001,image/webp", b"avif"),
                ("image/avif;q=2,image/webp;q=no", b"original"),
                ("image/avif;q=0,image/avif;q=1", b"original"),
                ("text/image/avif,image/webp-extra", b"original"),
                ("IMAGE/WEBP;Q=1.000", b"webp"),
                ("image/avif;unknown=value", b"original"),
            ):
                assert request("all.jpg", accept)[2] == expected, accept
                assert request("all.jpg", accept, "HEAD")[0] == 200, accept

            # No local copies: same URL must select remote sidecars or original.
            for extension, mime, payload in (
                ("", "image/jpeg", b"remote-original"),
                (".webp", "image/webp", b"remote-webp"),
                (".avif", "image/avif", b"remote-avif"),
            ):
                ObjectStorage.objects[PREFIX + "remote.jpg" + extension] = (200, mime, payload)
            for accept, expected in (("image/avif,image/webp", b"remote-avif"),
                                     ("image/webp", b"remote-webp"), (None, b"remote-original")):
                status, headers, body = request("remote.jpg", accept, extra={
                    "Cookie": "synthetic-private-cookie", "Authorization": "Bearer synthetic-fixture"
                })
                assert (status, body) == (200, expected), (status, headers, body)
                assert headers["Vary"] == "Accept" and "max-age=604800" in headers["Cache-Control"]
                assert "stale-while-revalidate=2592000" in headers["Cache-Control"]
                assert "x-amz-request-id" not in headers
                assert request("remote.jpg", accept, "HEAD")[2] == b""
            assert all("Cookie" not in headers and "Authorization" not in headers
                       for _, headers in ObjectStorage.requests)
            assert request("remote.jpg", "image/webp", extra={"Range": "bytes=0-1"})[0] == 200
            # An S3 implementation may ignore If-Range. Do not splice bytes from
            # a new representation into an old resumable download.
            status, _, body = request("remote.jpg", "image/webp", extra={
                "Range": "bytes=0-1", "If-Range": '"old-original-validator"'
            })
            assert (status, body) == (200, b"remote-webp"), (status, body)
            assert "Range" not in ObjectStorage.requests[-1][1]

            # OVH returns 403 for absent keys (no anonymous ListBucket). Unavailable
            # sidecars fall through; absent canonical keys map 403 -> 404 with no-store
            # while real storage errors (503) preserve their upstream status.
            check_sidecar_cache(request, work / "public", authenticated)
            check_uncacheable_responses(request)
            check_fallback_cache_policy(request)
            check_variant_recovery(request)
            check_timeout_and_expiry(request, work / "error.log", real_ttl)
            status, headers, _ = request("missing.jpg", "image/avif,image/webp")
            assert status == 404 and headers["Cache-Control"] == "no-store", (status, headers)
            ObjectStorage.objects[PREFIX + "missing.jpg"] = (503, "text/plain", b"unavailable")
            assert request("missing.jpg")[0] == 503

            ObjectStorage.objects[PREFIX + "space # имя.jpg"] = (200, "image/jpeg", b"escaped-original")
            assert request("space%20%23%20%D0%B8%D0%BC%D1%8F.jpg?version=a%26b")[2] == b"escaped-original"
            assert ObjectStorage.requests[-1][0] == PREFIX + "space # имя.jpg"
            status, headers, body = request("all.jpg", "image/avif", extra={"Range": "bytes=0-1"})
            assert (status, body) == (200, b"avif") and "Content-Range" not in headers
            original_date = request("all.jpg")[1]["Last-Modified"]
            assert request("all.jpg", "image/avif", extra={
                "Range": "bytes=0-1", "If-Range": original_date
            })[2] == b"avif"

            # BasicAuth must survive every early/fallback branch. Credentials
            # must never reach S3 even after a successful authenticated request.
            for accept in (None, "image/webp", "image/avif,image/webp"):
                for name in ("all.jpg", "remote.jpg", "missing.jpg"):
                    before = len(ObjectStorage.requests)
                    assert request(name, accept, extra={"Host": "test.hs-manacost.ru"})[0] == 401
                    assert len(ObjectStorage.requests) == before
            status, headers, body = request("remote.jpg", "image/webp", extra={
                "Host": "test.hs-manacost.ru", "Authorization": authenticated
            })
            assert (status, body) == (200, b"remote-webp"), (status, body)
            assert headers["X-Robots-Tag"] == "noindex, nofollow, noarchive"
            assert headers["Cache-Control"] == "private, no-store"
            assert "Authorization" not in ObjectStorage.requests[-1][1]
            assert request("all.jpg", "image/webp", method="POST")[0] == 403
            client = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
            try:
                client.request("POST", PREFIX + "all.jpg", body=b"x" * 2048,
                               headers={"Host": "test.hs-manacost.ru", "Authorization": authenticated})
                response = client.getresponse()
                response.read()
                assert response.status == 413
            finally:
                client.close()

            # An explicit sidecar can be requested before offload completes.
            # A transient S3 error must not poison that URL on either edge,
            # even if S3 supplies a long-lived cache header on its error.
            for edge_index, edge_port in enumerate(ports[1:]):
                for prefix, extension in (
                    (CURRENT_UPLOAD_PREFIX, ".png.webp"),
                    (CURRENT_UPLOAD_PREFIX, ".png.avif"),
                    (HISTORICAL_UPLOAD_PREFIX, ".jpg"),
                    ("/wp-content/uploads-webpc/uploads/2026/11/", ".png.webp"),
                ):
                    for failure in (403, 404, 429, 500, 502, 503, 504):
                        name = f"pending-{edge_index}-{failure}{extension}"
                        key = prefix + name
                        ObjectStorage.objects[key] = (failure, "application/xml", b"pending")
                        status, headers, _ = request_from_prefix(prefix, name, target=edge_port)
                        expected_error = 404 if failure == 403 else failure
                        assert status == expected_error, (failure, status, headers)
                        assert headers.get("Cache-Control") == "no-store", (name, headers)
                        ObjectStorage.objects[key] = (200, "image/webp", b"offload-complete")
                        status, headers, body = request_from_prefix(prefix, name, target=edge_port)
                        assert (status, body) == (200, b"offload-complete"), (name, headers, body)
                        assert headers["X-Test-Cache"] == "MISS", headers
                        status, headers, body = request_from_prefix(prefix, name, target=edge_port)
                        assert (status, body) == (200, b"offload-complete"), (name, headers, body)
                        assert headers["X-Test-Cache"] == "HIT", headers

            ObjectStorage.objects[PREFIX + "private.png.webp"] = (503, "application/xml", b"pending")
            assert request("private.png.webp", extra={"Host": "test.hs-manacost.ru"})[0] == 401
            status, headers, _ = request("private.png.webp", extra={
                "Host": "test.hs-manacost.ru", "Authorization": authenticated
            })
            assert status == 503 and headers["Cache-Control"] == "private, no-store", headers
            assert "Authorization" not in ObjectStorage.requests[-1][1]

            # Two independent local cache proxies: order/reload must not poison
            # representation choice. This does not prove live regional config.
            for edge_port in ports[1:]:
                check_edge_recovery(request, edge_port)
                for accept, expected in (("image/avif,image/webp", b"avif"),
                                         (None, b"original"), ("image/webp", b"webp")):
                    for pass_number in range(2):
                        status, headers, body = request("all.jpg", accept, target=edge_port)
                        assert (status, body) == (200, expected), (headers, body)
                        assert headers["X-Test-Cache"] == ("MISS" if pass_number == 0 else "HIT"), headers
            print("Media negotiation: local/S3, errors, Accept, HEAD/Range, escaping, auth and two cache proxies PASS")
        finally:
            process.terminate()
            try:
                process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                process.kill()
                process.wait(timeout=5)
            upstream.shutdown()
            upstream.server_close()
            thread.join(timeout=5)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--real-ttl", action="store_true", help="exercise the full 60-second origin cache TTL")
    main(parser.parse_args().real_ttl)
