"""Moscow production and its independent staging fallback. No network calls."""
import json
from pathlib import Path
import re
import unittest


ROOT = Path(__file__).resolve().parents[1]
CONF = ROOT / "ops/nginx/timeweb"
TIMEWEB = "91.198.220.213"
LEGACY = "194.67.92.242"


class TimewebTest(unittest.TestCase):
    def test_inventory_and_direct_smoke(self):
        inventory = json.loads((ROOT / "config/network.json").read_text())
        self.assertEqual(inventory["edges"][0], {"region": "ru-moscow", "ipv4": TIMEWEB})
        smoke = (ROOT / "ops/smoke-check.sh").read_text()
        self.assertIn("edge_ips=('" + TIMEWEB + "' '186.246.28.244')", smoke)
        self.assertIn("staging_edge_ips=('" + LEGACY + "' '186.246.28.244')", smoke)
        self.assertIn('in "${!staging_edge_ips[@]}"', smoke)
        self.assertIn("EXPECTED_A_RU=(\"" + TIMEWEB + "\" \"186.246.28.244\")",
                      (ROOT / "ops/monitoring/hs-manacost-healthcheck.sh").read_text())

    def test_tunnel_endpoints_and_guard(self):
        edge = (CONF / "edge.conf").read_text()
        tunnel = (CONF / "tunnel@.service").read_text()
        ssh = (CONF / "ssh.conf").read_text()
        guard = (CONF / "loopback.service").read_text()
        relay = (CONF / "relay.conf").read_text()
        self.assertIn("StrictHostKeyChecking=yes", tunnel)
        self.assertIn("AllowTcpForwarding remote", ssh)
        self.assertIn("MaxSessions 0", ssh)
        self.assertIn("AllowStreamLocalForwarding no", ssh)
        self.assertIn("proxy_protocol on;", edge)
        self.assertNotIn("ssl_certificate", edge)
        self.assertNotIn("deny all;", edge)
        ports = re.findall(r"server 127.0.0.1:(\d+) ", edge)
        self.assertCountEqual(ports, ["18083", "18084", "18085", "18443", "18444", "18445"])
        self.assertCountEqual(re.search(r"PermitListen (.+)", ssh)[1].split(),
                              ["127.0.0.1:" + p for p in ports])
        self.assertCountEqual(re.search(r"--dports (\S+)", guard)[1].split(","), ports)
        for port in ports:
            cmd = tunnel.replace("%i", port[-1])
            path = re.search(r"-R 127\.0\.0\.1:" + port + r":(\S+)", cmd)[1]
            self.assertTrue(path.startswith("/run/manacost-timeweb/"))
            self.assertIn("listen unix:" + path + " proxy_protocol", relay)
        self.assertNotRegex(relay, r"listen (?!unix:)")

    def test_guest_library_only(self):
        relay = (CONF / "relay.conf").read_text()
        self.assertEqual(relay.count("proxy_cache hs_library;"), 1)
        self.assertIn("location = /library/ {", relay)
        self.assertIn("proxy_pass_request_headers off;", relay)
        self.assertIn("proxy_cache_valid 200 10m;", relay)
        self.assertIn("proxy_cache_background_update on;", relay)
        self.assertIn("proxy_no_cache $library_reject;", relay)
        self.assertIn("set $library_epoch $realpath_root;", relay)
        self.assertIn("add_header X-Proxy-Cache $relay_status always;", relay)
        self.assertIn("$http_cookie$http_authorization", relay)
        guest = re.search(r"~(.*) 1;", relay.split("$library_guest {", 1)[1]).group(1)
        for method in ("GET", "HEAD"):
            self.assertRegex(method + ":hs-manacost.ru:/library/:", guest)
        for case in ("POST:hs-manacost.ru:/library/:", "GET:hs-manacost.com:/library/:",
                     "GET:hs-manacost.ru:/library/?q=x:", "GET:hs-manacost.ru:/wp-admin/:",
                     "GET:hs-manacost.ru:/library/:wordpress_logged_in_test=1"):
            self.assertNotRegex(case, guest)
        self.assertIn("$request_uri", relay)
        self.assertIn("proxy_cache_bypass $library_missing;", relay)

    def test_proxy_integrity(self):
        relay = (CONF / "relay.conf").read_text()
        self.assertIn("ssl_reject_handshake on;", relay)
        self.assertIn("if ($host != $ssl_server_name)", relay)
        self.assertIn("proxy_ssl_verify on;", relay)
        self.assertIn("proxy_ssl_name $host;", relay)
        self.assertIn("proxy_next_upstream off;", relay)
        self.assertIn("proxy_cache off;", relay)
        self.assertIn("proxy_request_buffering off;", relay)
        self.assertNotIn("proxy_hide_header Set-Cookie", relay)
        self.assertNotIn("proxy_pass_request_body off", relay)
        self.assertIn("real_ip_header proxy_protocol;", relay)
        for name in ("X-Forwarded-For", "X-Real-IP", "CF-Connecting-IP"):
            self.assertIn(f"proxy_set_header {name} $remote_addr;", relay)
        self.assertNotIn("$proxy_add_x_forwarded_for", relay)
        self.assertEqual(set(re.findall(r"proxy_pass (\S+);", relay)), {"https://151.80.21.140:443"})
        self.assertIn("fpm-status", relay)
        self.assertIn("fpm-ping", relay)
        self.assertIn("__koloda_proxy_purge", relay)
        self.assertIn("/_edge_lb_health", relay)
        self.assertIn("limit_req zone=login_post", relay)

    def test_separate_certificates_and_renewal(self):
        unit = (CONF / "relay.service").read_text()
        refresh = (CONF / "refresh-certificates.sh").read_text()
        for lineage in ("hs-manacost-timeweb", "hs-manacost.com"):
            self.assertIn(f"/etc/letsencrypt/live/{lineage}/fullchain.pem", unit)
            self.assertIn(lineage, refresh)
        timer_service = (CONF / "refresh.service").read_text()
        self.assertIn("CREDENTIALS_DIRECTORY", refresh)
        for zone in ("ru", "com"):
            self.assertIn(f"LoadCredential={zone}.pem:/run/credentials/manacost-timeweb-relay.service/{zone}.pem",
                          timer_service)
        self.assertNotIn(".key:", timer_service)
        self.assertIn("openssl verify", refresh)
        self.assertIn("openssl pkey", refresh)
        self.assertIn("systemctl restart manacost-timeweb-relay", refresh)
        self.assertNotIn("restart nginx", refresh)

    def test_only_nginx_can_connect_to_local_forwards(self):
        unit = (CONF / "loopback.service").read_text()
        self.assertIn("Before=ssh.service nginx.service", unit)
        self.assertIn("-o lo -d 127.0.0.1", unit)
        self.assertIn("-p tcp -m multiport", unit)
        self.assertIn("-m owner ! --uid-owner www-data", unit)
        self.assertIn("-j REJECT", unit)

    def test_no_forwarding_key_until_loopback_is_guarded(self):
        unit = (CONF / "loopback.service").read_text()
        ssh = (CONF / "ssh.conf").read_text()
        runtime = re.search(r"^RuntimeDirectory=(.+)$", unit, re.M)[1]
        key = f"/run/{runtime}/authorized_keys"
        self.assertIn(f"AuthorizedKeysFile {key}", ssh)
        self.assertLess(unit.index("-j REJECT"), unit.index("ExecStartPost="))
        self.assertTrue(re.search(r"^ExecStartPost=(.+)$", unit, re.M)[1].endswith(key))
