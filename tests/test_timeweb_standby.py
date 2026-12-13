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
