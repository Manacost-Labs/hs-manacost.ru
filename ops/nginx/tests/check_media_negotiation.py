#!/usr/bin/env python3
"""Exercise the real media delivery configuration with an isolated fake S3.

Only loopback sockets and a private temporary directory are used. No live
configuration, WordPress, credentials, media objects or services are mutated.
"""
import base64
import hashlib
import http.client
import http.server
import re
import runpy
import shutil
import socket
import subprocess
import tempfile
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import quote, unquote, urlsplit

ROOT = Path(__file__).resolve().parents[3]
SOURCE = ROOT / "ops/nginx/media-negotiation"
FALLBACK_UPSTREAM = ROOT / "ops/nginx/media-s3-fallback-upstream-http.conf"
BUCKET = "hs-manacost-media-3az.s3.eu-west-par.io.cloud.ovh.net"
PREFIX = "/wp-content/uploads/2026/09/hs-media-7716-dfxxbv2-production-jpg/"
CURRENT_UPLOAD_PREFIX = "/wp-content/uploads/2026/09/real-article/"
FUTURE_UPLOAD_PREFIX = "/wp-content/uploads/2027/01/real-article/"
BACKFILLED_UPLOAD_PREFIX = "/wp-content/uploads/2021/01/archive/"
HISTORICAL_UPLOAD_PREFIX = "/wp-content/uploads/2020/12/archive/"
MODERN = "image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8"
FRESH = 4  # Seconds in the test instead of five days.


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
        if path == PREFIX + "interrupted.jpg" and len(self.requests) == 1:
            self.close_connection = True
            self.connection.shutdown(socket.SHUT_RDWR)
            return
        status, mime, body = self.objects.get(path, (403, "application/xml", b"absent"))
        total = len(body)
        policy = self.response_headers.get(path, {"Cache-Control": "public, max-age=31536000, immutable"})
        if status == 200 and self.headers.get("If-None-Match", "-") == policy.get("ETag"):
            status, body = 304, b""
        if status == 200 and self.headers.get("Range") == "bytes=0-1":
            status, body = 206, body[:2]
        self.send_response(status)
        self.send_header("Content-Type", mime)
        self.send_header("Content-Length", str(len(body)))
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


def check_store(request, public, authenticated, store, store_files):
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
    assert paths == [key + ".avif", key + ".webp", key], paths

    # Every reader and both sites share the public object. Nothing private
    # reaches the storage, and a query cannot force another download.
    for extra in ({"Cookie": "fixture=1"}, {"Authorization": "Bearer fixture"}, {"Cache-Control": "no-cache"},
                  {"Pragma": "no-cache"}, {"Range": "bytes=0-1"}, {"If-Range": '"original"'},
                  {"Host": "test.hs-manacost.ru", "Authorization": authenticated}):
        status, headers, body = request("repeat.png", MODERN, extra=extra)
        assert (status, body) == (200, b"avif"), (extra.keys(), headers)
    assert request("repeat.png?ver=2", MODERN)[2] == b"avif"
    status, headers, body = request("repeat.png", MODERN, "HEAD")
    assert (status, headers["Content-Length"], body) == (200, str(len(b"avif")), b"")
    _, headers, body = request("repeat.png", MODERN, extra={"Host": "hs-manacost.com"})
    assert body == b"avif" and headers["X-Robots-Tag"] == "noindex, follow"
    # The direct address of a format takes the other route to the same copy.
    for extension, body in ((".avif", b"avif"), (".webp", b"webp")):
        assert request("repeat.png" + extension)[2] == body
    assert len(requests) == 3 and all("Cookie" not in headers and "Authorization" not in headers
                                      for _, headers in requests)

    # A new local file outranks every copy at once.
    for extension, accept in ((".avif", MODERN), (".webp", "image/webp"), ("", None)):
        local = public / (key + extension).lstrip("/")
        # A direct URL uses a different location and can leave a negative
        # entry in nginx's shared file cache before the optimizer publishes.
        assert request("repeat.png" + extension)[0] == 200
        local.write_bytes(b"local")
        assert request("repeat.png", accept)[2] == b"local", extension

    # Hold one cold fill in flight while a second reader asks for the same variant.
    shared = PREFIX + "shared.jpg.webp"
    objects[shared] = (200, "image/webp", b"shared")
    ObjectStorage.delays[shared] = 0.4
    requests.clear()
    with ThreadPoolExecutor(max_workers=2) as pool:
        readers = [pool.submit(request, "shared.jpg", "image/webp") for _ in range(2)]
        assert [reader.result()[2] for reader in readers] == [b"shared", b"shared"]
    assert [path for path, _ in requests] == [shared], "concurrent readers filled the same key twice"

    # The reader leaves before a slow storage answers. The next one gets the copy.
    left = PREFIX + "left.jpg"
    objects[left] = (200, "image/jpeg", b"finished")
    ObjectStorage.delays[left] = 1
    requests.clear()
    with socket.create_connection(("127.0.0.1", store), timeout=1) as reader:
        reader.sendall(f"GET {left} HTTP/1.1\r\nHost: store\r\n\r\n".encode())
        time.sleep(0.3)
    time.sleep(1.2)
    status, _, body = request("left.jpg")
    assert (status, body, len(requests)) == (200, b"finished", 1)

    # The offload worker drops the stored copy of a released file, or its
    # remembered absence. The very next reader gets the current object.
    forget = runpy.run_path(str(ROOT / "ops/s3-offload/verified_cleanup.py"))["forget_stored_copy"]
    for name, mime, before in (("replaced имя 1.jpg", "image/jpeg", (200, "image/jpeg", b"old")),
                               ("early.jpg.avif", "image/avif", (403, "application/xml", b"absent"))):
        objects[PREFIX + name] = before
        for _ in range(3):  # Frequent reads put a descriptor into nginx's file cache.
            assert request(quote(name))[0] == (200 if before[0] == 200 else 404)
        objects[PREFIX + name] = (200, mime, b"new")
        assert request(quote(name))[2] != b"new", name
        forget(store_files, PREFIX + name)
        assert request(quote(name))[2] == b"new", name
    requests.clear()

    # Only images under uploads, only reads.
    for method, path, expected in (("GET", "/", 404), ("GET", "/wp-content/plugins/x.jpg", 404),
                                   ("GET", "/wp-content/uploads/../plugins/x.jpg", 404), ("POST", left, 405)):
        client = http.client.HTTPConnection("127.0.0.1", store, timeout=5)
        try:
            client.request(method, path)
            assert client.getresponse().status == expected, (method, path)
        finally:
            client.close()
    assert not requests
    print(f"Storage requests: 3 AVIF -> {paths.count(key + '.avif')}, 3 WebP -> {paths.count(key + '.webp')}, "
          f"2 originals -> {paths.count(key)}, 2 concurrent WebP -> 1, a reader who left -> 1")


def check_uncacheable_responses(request):
    # An upstream lifetime must never override the public, complete image requirement.
    # The store keeps none of these: the next reader gets the repaired object.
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
        assert received == body and response["Cache-Control"] == "no-store", (index, response)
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


def check_variant_recovery(request, public):
    # The lower-priority WebP may be reused, but an AVIF that failed must be
    # tried again. Start each failure on a cold key, then publish both formats.
    for failure in (429, 500, 502, 503, 504):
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
            assert body == b"webp" and headers["Cache-Control"] == "no-store", (failure, headers)
        ObjectStorage.objects[key + ".avif"] = (200, "image/avif", b"avif")
        assert request(name, MODERN)[2] == b"avif", failure
        assert request(name, MODERN)[2] == b"avif", failure
        paths = [path.removeprefix(key) for path, _ in ObjectStorage.requests]
        assert paths == [".avif", ".webp", "", ".avif", ".webp", ".avif", ".avif"], (failure, paths)

    # A missing format is remembered for a while, so it costs no waiting. The
    # optimizer publishes on the local disk, which is always checked first.
    for absence in (403, 404):
        name = f"absent-{absence}.jpg"
        key = PREFIX + name
        ObjectStorage.objects[key] = (200, "image/jpeg", b"original")
        for extension in (".avif", ".webp"):
            ObjectStorage.objects[key + extension] = (absence, "application/xml", b"absent")
        ObjectStorage.requests.clear()
        for _ in range(3):
            _, headers, body = request(name, MODERN)
            assert body == b"original" and "max-age=604800" in headers["Cache-Control"], (absence, headers)
        assert len(ObjectStorage.requests) == 3, absence
        (public / (key + ".webp").lstrip("/")).write_bytes(b"published")
        assert request(name, MODERN)[2] == b"published", absence
        # An object that appears only in the storage is noticed after the pause.
        ObjectStorage.objects[key + ".avif"] = (200, "image/avif", b"later")
        eventually(lambda: request(name, MODERN)[2] == b"later", f"{absence} was remembered for good")


def eventually(ready, message):
    deadline = time.monotonic() + 8
    while not ready():
        assert time.monotonic() < deadline, message
        time.sleep(0.2)


def check_timeout_and_expiry(request, error_log, store):
    # A slow AVIF gives way to WebP in time, yet the store finishes it.
    slow = PREFIX + "slow.jpg"
    ObjectStorage.delays[slow + ".avif"] = 2.5
    ObjectStorage.objects[slow + ".avif"] = (200, "image/avif", b"recovered")
    ObjectStorage.objects[slow + ".webp"] = (200, "image/webp", b"fallback")
    ObjectStorage.requests.clear()
    _, headers, body = request("slow.jpg", MODERN)
    assert body == b"fallback" and headers["Cache-Control"] == "no-store", headers
    assert "upstream timed out" in error_log.read_text()
    time.sleep(0.8)
    assert request("slow.jpg", MODERN)[2] == b"recovered"
    assert [path for path, _ in ObjectStorage.requests] == [slow + ".avif", slow + ".webp"]

    # An old copy is better than an outage, and nobody waits for its renewal.
    expiring = PREFIX + "expires.jpg.avif"
    ObjectStorage.objects[expiring] = (200, "image/avif", b"first")
    assert request("expires.jpg", MODERN)[2] == b"first"
    unchanged = PREFIX + "unchanged.jpg"
    ObjectStorage.objects[unchanged] = (200, "image/jpeg", b"unchanged")
    ObjectStorage.response_headers[unchanged] = {"ETag": '"same"'}
    assert request("unchanged.jpg", target=store)[1]["X-Media-Cache"] == "MISS"
    ObjectStorage.objects[expiring] = (503, "image/avif", b"outage")
    time.sleep(FRESH + 1.5)  # nginx counts whole seconds.
    ObjectStorage.requests.clear()
    for _ in range(3):
        status, headers, body = request("expires.jpg", MODERN)
        assert (status, body) == (200, b"first") and "max-age=604800" in headers["Cache-Control"], headers
        time.sleep(0.2)
    assert {path for path, _ in ObjectStorage.requests} == {expiring}
    # An unchanged object is confirmed by its ETag, not downloaded again.
    assert request("unchanged.jpg", target=store)[1]["X-Media-Cache"] == "STALE"
    eventually(lambda: request("unchanged.jpg", target=store)[1]["X-Media-Cache"] == "HIT", "never confirmed")
    assert ObjectStorage.requests[-1][1].get("If-None-Match") == '"same"', ObjectStorage.requests[-1]
    # The renewal occupies the connection of its reader. Others must not queue there.
    ObjectStorage.objects[PREFIX + "neighbour.jpg.avif"] = (200, "image/avif", b"neighbour")
    assert request("neighbour.jpg", MODERN)[2] == b"neighbour"
    ObjectStorage.objects[expiring] = (200, "image/avif", b"refreshed")
    ObjectStorage.delays[expiring] = 1.5
    started = time.monotonic()
    assert request("expires.jpg", MODERN)[2] == b"first"
    assert request("neighbour.jpg", MODERN)[2] == b"neighbour"
    assert time.monotonic() - started < 1, "a reader waited for somebody else's renewal"
    eventually(lambda: request("expires.jpg", MODERN)[2] == b"refreshed", "the copy was never renewed")


def main():
    nginx = shutil.which("nginx") or "/usr/sbin/nginx"
    # Verified TLS must not share the legacy implicit upstream peer/session
    # cache with proxy locations that do not load trusted certificates.
    assert "upstream hs_media_verified_s3" in (SOURCE / "http.conf").read_text()
    http_source = (SOURCE / "http.conf").read_text()
    assert "proxy_pass https://hs_media_verified_s3;" in http_source
    # Both public routes read through the store. Nothing else talks to S3.
    fallback = (ROOT / "ops/nginx/resources/00-object-storage-fallback.conf").read_text()
    for route in (fallback, (SOURCE / "proxy.conf").read_text()):
        assert "proxy_pass http://hs_media_store;" in route and "https://" not in route
    # Every object-storage miss used to pay a fresh TCP+TLS handshake to Paris;
    # the pool reuses connections and expires idle ones before OVH does (60 s).
    block = re.search(r"upstream hs_media_verified_s3 \{(?P<body>[^}]*)\}", http_source)
    assert block, "hs_media_verified_s3 upstream is missing"
    assert re.search(r"^\s*keepalive \d+;", block["body"], re.MULTILINE), "S3 has no keepalive pool"
    idle = re.search(r"^\s*keepalive_timeout (\d+)s;", block["body"], re.MULTILINE)
    assert idle and int(idle[1]) < 60, "S3 keepalive_timeout must stay below the OVH 60 s idle close"
    # The offload worker removes stored copies in the same directory.
    directory = re.search(r"^proxy_cache_path (\S+) ", http_source, re.MULTILINE)[1]
    assert f'"HS_S3_IMAGE_STORE", "{directory}"' in (ROOT / "ops/s3-offload/verified_cleanup.py").read_text()
    assert f"ReadWritePaths=-{directory}\n" in (ROOT / "ops/s3-offload/image-store.conf").read_text()
    # A reader of the last format outwaits the last retry of the store.
    seconds = [int(re.search(rf"^\s*{name} (\d+)s;", http_source, re.MULTILINE)[1])
               for name in ("proxy_next_upstream_timeout", "proxy_connect_timeout", "proxy_read_timeout")]
    for route in (fallback, (SOURCE / "server.conf").read_text()):
        assert f"proxy_read_timeout {sum(seconds)}s;" in route, seconds
    fallback_upstream = FALLBACK_UPSTREAM.read_text()
    with tempfile.TemporaryDirectory(prefix="hs-media-negotiation-") as temporary:
        work = Path(temporary)
        upstream = http.server.ThreadingHTTPServer(("127.0.0.1", 0), ObjectStorage)
        thread = threading.Thread(target=upstream.serve_forever, daemon=True)
        thread.start()
        ports = []
        for _ in range(4):
            with socket.socket() as candidate:
                candidate.bind(("127.0.0.1", 0))
                ports.append(candidate.getsockname()[1])
        store = ports.pop()
        port = ports[0]
        # Substitute only transport, paths and the clock for cache expiration.
        for source in SOURCE.glob("*.conf"):
            content = source.read_text().replace(str(SOURCE), str(work))
            content = content.replace("/etc/nginx/hs-media-negotiation", str(work))
            content = content.replace("/data/hs-media-cache", f"{work}/store")
            content = content.replace("127.0.0.1:18098", f"127.0.0.1:{store}")
            content = content.replace("proxy_cache_valid 200 5d;", f"proxy_cache_valid 200 {FRESH}s;")
            content = content.replace("proxy_cache_valid 403 404 10m;", "proxy_cache_valid 403 404 2s;")
            content = content.replace("https://hs_media_verified_s3", "http://hs_media_verified_s3")
            # Two logical peers, as with OVH DNS, backed by the same recording fixture.
            peer = f"127.0.0.1:{upstream.server_port}"
            content = content.replace(BUCKET + ":443", f"{peer} max_fails=0; server {peer}")
            (work / source.name).write_text(content)
        if (work / "server.conf").exists():
            route = f"include {work}/server.conf;"
            for filename in ("00-object-storage-fallback.conf", "01-image-variants.conf"):
                route += (ROOT / "ops/nginx/resources" / filename).read_text()
            maps = f"include {work}/http.conf;" + fallback_upstream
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
                # As on the origin, where absent paths are remembered, too.
                open_file_cache max=512 inactive=2m;
                open_file_cache_valid 2m;
                open_file_cache_errors on;
                {maps}
                {edge_config}
                server {{
                    listen 127.0.0.1:{port}; server_name hs-manacost.ru;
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
                    headers = dict(response.getheaders())
                    assert target == store or "X-Media-Cache" not in headers, "an internal header is public"
                    return response.status, headers, response.read()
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
                ObjectStorage.objects[PREFIX + f"failed-{failure}.jpg"] = (failure, "text/plain", b"fail")
                assert request(f"failed-{failure}.jpg")[0] == (404 if failure == 403 else failure)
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
                for failed, expected in (((".avif",), b"remote-webp"), ((".avif", ".webp"), b"remote-original")):
                    name = f"offloaded-{failure}-{len(failed)}.jpg"
                    for extension, mime, payload in (("", "image/jpeg", b"remote-original"),
                                                     (".webp", "image/webp", b"remote-webp")):
                        ObjectStorage.objects[CURRENT_UPLOAD_PREFIX + name + extension] = (200, mime, payload)
                    for extension in failed:
                        ObjectStorage.objects[CURRENT_UPLOAD_PREFIX + name + extension] = (failure, "text/plain", b"error")
                    assert request_from_prefix(CURRENT_UPLOAD_PREFIX, name, MODERN)[2] == expected, (failure, failed)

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
            check_store(request, work / "public", authenticated, store, work / "store")
            check_uncacheable_responses(request)
            check_fallback_cache_policy(request)
            check_variant_recovery(request, work / "public")
            check_timeout_and_expiry(request, work / "error.log", store)
            status, headers, _ = request("missing.jpg", "image/avif,image/webp")
            assert status == 404 and headers["Cache-Control"] == "no-store", (status, headers)
            ObjectStorage.objects[PREFIX + "unavailable.jpg"] = (503, "text/plain", b"unavailable")
            assert request("unavailable.jpg")[0] == 503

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
            pending = [(edge_port, prefix, f"pending-{edge_index}-{failure}{extension}", failure, mime)
                       for edge_index, edge_port in enumerate(ports[1:])
                       for prefix, extension, mime in (
                           (CURRENT_UPLOAD_PREFIX, ".png.webp", "image/webp"),
                           (CURRENT_UPLOAD_PREFIX, ".png.avif", "image/avif"),
                           (HISTORICAL_UPLOAD_PREFIX, ".jpg", "image/jpeg"),
                           ("/wp-content/uploads-webpc/uploads/2026/11/", ".png.webp", "image/webp"),
                       )
                       for failure in (403, 404, 429, 500, 502, 503, 504)]
            for edge_port, prefix, name, failure, mime in pending:
                ObjectStorage.objects[prefix + name] = (failure, "application/xml", b"pending")
                status, headers, _ = request_from_prefix(prefix, name, target=edge_port)
                assert status == (404 if failure == 403 else failure), (failure, status, headers)
                assert headers.get("Cache-Control") == "no-store", (name, headers)
                ObjectStorage.objects[prefix + name] = (200, mime, b"offload-complete")
            for edge_port, prefix, name, failure, _ in pending:
                if failure in (403, 404):
                    # The store remembers absence. Ask it, not the edge, until it looks again.
                    eventually(lambda: request_from_prefix(prefix, name)[0] == 200, name)
                for expected in ("MISS", "HIT"):
                    status, headers, body = request_from_prefix(prefix, name, target=edge_port)
                    assert (status, body) == (200, b"offload-complete"), (name, headers, body)
                    assert headers["X-Test-Cache"] == expected, (name, headers)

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
    main()
