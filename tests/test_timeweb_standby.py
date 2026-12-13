"""Timeweb is a private rehearsal, never an implicit public origin route."""
from pathlib import Path
import re
import unittest


ROOT = Path(__file__).resolve().parents[1]
CONF = ROOT / "ops/nginx/timeweb"
PROBES = {"151.80.21.140", "57.129.183.118", "186.246.28.244"}


class StandbyTest(unittest.TestCase):
    def test_only_probes_and_no_discovery(self):
        edge = (CONF / "edge.conf").read_text()
        self.assertEqual(set(re.findall(r"allow (\S+);", edge)), PROBES)
        self.assertLess(edge.rindex("allow "), edge.index("deny all;"))
        self.assertIn("proxy_protocol on;", edge)
        self.assertNotIn("ssl_certificate", edge)
        self.assertNotIn("91.198.220.213", (ROOT / "config/network.json").read_text())

    def test_tunnel_endpoints(self):
        edge = (CONF / "edge.conf").read_text()
        tunnel = (CONF / "tunnel.service").read_text()
        ssh = (CONF / "ssh.conf").read_text()
        relay = (CONF / "relay.conf").read_text()
        self.assertIn("StrictHostKeyChecking=yes", tunnel)
        self.assertIn("AllowTcpForwarding remote", ssh)
        self.assertIn("MaxSessions 0", ssh)
        self.assertIn("AllowStreamLocalForwarding no", ssh)
        ports = re.findall(r"proxy_pass (\S+);", edge)
        self.assertCountEqual(ports, ["127.0.0.1:18080", "127.0.0.1:18443"])
        self.assertCountEqual(re.search(r"PermitListen (.+)", ssh)[1].split(), ports)
        for port in ports:
            path = re.search(r"-R " + re.escape(port) + r":(\S+)", tunnel)[1]
            self.assertTrue(path.startswith("/run/manacost-timeweb/"))
            self.assertIn("listen unix:" + path + " proxy_protocol", relay)
        self.assertNotIn("listen 0.", relay)

    def test_relay_scope(self):
        relay = (CONF / "relay.conf").read_text()
        self.assertEqual(set(re.findall(r"^ +([0-9.]+) 1;", relay, re.M)), PROBES)
        self.assertIn("ssl_reject_handshake on;", relay)
        self.assertIn("if ($host != $ssl_server_name)", relay)
        self.assertIn("proxy_pass_request_headers off;", relay)
        self.assertIn("proxy_pass_request_body off;", relay)
        self.assertIn("proxy_ssl_verify on;", relay)
        self.assertIn("proxy_ssl_name $host;", relay)
        self.assertIn("if ($request_method !~ ^(GET|HEAD)$)", relay)
        self.assertEqual(re.findall(r"proxy_pass (\S+);", relay), ["https://151.80.21.140:443"])
        self.assertEqual(set(re.findall(r"\bserver_name (\S+);", relay)),
                         {"hs-manacost.ru", "hs-manacost.com"})

    def test_only_nginx_can_connect_to_local_forwards(self):
        unit = (CONF / "loopback.service").read_text()
        self.assertIn("Before=ssh.service nginx.service", unit)
        self.assertIn("-o lo -d 127.0.0.1", unit)
        self.assertIn("--dports 18080,18443", unit)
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

    def test_public_read_allowlist(self):
        relay = (CONF / "relay.conf").read_text()
        self.assertIn("if ($public_read = 0) { return 403; }", relay)
        policy = relay.split("map $request_uri $public_read {", 1)[1].split("\n    }", 1)[0]
        self.assertIn("default 0;", policy)
        rules = re.findall(r'^\s+"~([^"]+)" 1;', policy, re.M)

        def allowed(path):
            return any(re.search(rule, path) for rule in rules)

        for path in ("/", "/pwa-icons/icon-512.png", "/wp-content",
                     "/wp-content/uploads/2026/07/728x90.jpg", "/__manacost_header_check_missing__/",
                     "/wp-content/plugins/plugin/reader.min.js?ver=1.2", "/an-ordinary-article/"):
            self.assertTrue(allowed(path), path)
        for path in ("/fpm-status-hs-manacost", "/fpm-ping-hs-manacost", "/views/hit",
                     "/mca/script.js", "/mcv/script.js", "/wp-admin/", "/wp-json/",
                     "/wp-login.php", "/?preview=1", "/_edge_lb_health", "/wp-cron.php",
                     "/wp-content/../views/hit", "/wp-content/%2e%2e/fpm-status-hs-manacost",
                     "/wp-content/plugins/config.php", "/uploads/data.zip", "/.env"):
            self.assertFalse(allowed(path), path)
