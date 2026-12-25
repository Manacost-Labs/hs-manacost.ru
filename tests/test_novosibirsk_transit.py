"""Transit of Novosibirsk through Moscow. No network calls."""
import asyncio
import importlib.util
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]
TRANSIT = ROOT / "ops/nginx/transit"
NOVOSIBIRSK, ORIGIN, MOSCOW = "186.246.28.244", "151.80.21.140", "91.198.220.213"


def load(name):
    spec = importlib.util.spec_from_file_location(f"transit_{name}", TRANSIT / f"{name}.py")
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class TransitTest(unittest.TestCase):
    def test_only_novosibirsk_can_open_the_transit(self):
        relay = (ROOT / "ops/nginx/timeweb/relay.conf").read_text()
        block = re.search(r"location = /_edge_transit \{(.*?)\n        \}", relay, re.S)[1]
        self.assertIn(f"if ($remote_addr != {NOVOSIBIRSK}) {{ return 404; }}", block)
        path = re.search(r"proxy_pass http://unix:(\S+);", block)[1]
        unit = (TRANSIT / "origin.socket").read_text()
        self.assertIn(f"ListenStream={path}\n", unit)
        self.assertIn("SocketMode=0600", unit)
        self.assertIn("User=hs-tw-relay", (ROOT / "ops/nginx/timeweb/relay.service").read_text())
        self.assertIn("SocketUser=hs-tw-relay", unit)

    def test_private_sshd_gives_a_tunnel_and_nothing_else(self):
        config = dict(line.split(None, 1) for line in (TRANSIT / "sshd_config").read_text().splitlines()
                      if line and not line.startswith("#"))
        self.assertEqual(config["PermitRootLogin"], "forced-commands-only")
        self.assertEqual(config["PermitTunnel"], "point-to-point")
        for option in ("PasswordAuthentication", "KbdInteractiveAuthentication", "AllowTcpForwarding",
                       "AllowStreamLocalForwarding", "AllowAgentForwarding", "X11Forwarding", "PermitTTY",
                       "PermitUserRC", "UsePAM"):
            self.assertEqual(config[option], "no", option)
        self.assertNotIn("Port", config)
        self.assertNotIn("ListenAddress", config)

    def test_client_checks_tls_and_the_host_key(self):
        connect = load("connect")
        self.assertEqual(connect.MOSCOW, (MOSCOW, 443))
        self.assertNotIn("CERT_NONE", (TRANSIT / "connect.py").read_text())
        unit = (TRANSIT / "novosibirsk.service").read_text()
        for option in ("StrictHostKeyChecking=yes", "ExitOnForwardFailure=yes", "ServerAliveInterval=5",
                       "manacost-transit-watch %%T", "ExecStartPre=/usr/local/sbin/manacost-transit-watch tun9 rest"):
            self.assertIn(option, unit)

    def run_accept(self, request):
        """Run accept.py on a socket pair with a stand-in for sshd."""
        with tempfile.TemporaryDirectory() as tmp:
            sshd = Path(tmp) / "sshd"
            sshd.write_text("#!/bin/sh\nprintf 'got:'; head -c 5\n")
            sshd.chmod(0o755)
            script = Path(tmp) / "accept.py"
            script.write_text((TRANSIT / "accept.py").read_text().replace("/usr/sbin/sshd", str(sshd)))
            ours, theirs = socket.socketpair()
            with ours, subprocess.Popen([sys.executable, "-I", str(script)], stdin=theirs, stdout=theirs) as process:
                theirs.close()
                ours.settimeout(10)
                ours.sendall(request)
                answer = b""
                while part := ours.recv(4096):
                    answer += part
                process.wait(10)
            return answer

    def test_upgrade_keeps_every_byte_for_sshd(self):
        head = b"GET /_edge_transit HTTP/1.1\r\nConnection: upgrade\r\nUpgrade: manacost-transit\r\n\r\n"
        answer = self.run_accept(head + b"SSH-2")
        self.assertTrue(answer.startswith(b"HTTP/1.1 101 "))
        self.assertTrue(answer.endswith(b"\r\n\r\ngot:SSH-2"), answer)
        self.assertTrue(self.run_accept(b"GET / HTTP/1.1\r\nHost: x\r\n\r\n").startswith(b"HTTP/1.1 426 "))

    def test_client_reads_the_answer_and_refuses_an_error(self):
        connect = load("connect")

        async def talk(answer):
            ours, theirs = socket.socketpair()
            with theirs:
                reader, writer = await asyncio.open_connection(sock=ours)
                theirs.sendall(answer)
                try:
                    await connect.upgrade(reader, writer)
                    self.assertIn(b"Upgrade: manacost-transit\r\n", theirs.recv(4096))
                    return await reader.readexactly(7)
                finally:
                    writer.close()

        self.assertEqual(asyncio.run(talk(b"HTTP/1.1 101 Switching Protocols\r\n\r\nSSH-2.0")), b"SSH-2.0")
        with self.assertRaises(ConnectionError):
            asyncio.run(talk(b"HTTP/1.1 404 Not Found\r\n\r\n"))

    def test_full_load_in_both_directions_does_not_lock_up(self):
        connect = load("connect")
        payload = os.urandom(3_000_000)

        async def scenario():
            ours, theirs = socket.socketpair()
            tls = await asyncio.open_connection(sock=ours)
            server = await asyncio.open_connection(sock=theirs)
            to_ssh, from_tls = os.pipe()
            from_ssh, to_tls = os.pipe()
            local = await connect.pipes(open(from_ssh, "rb"), open(from_tls, "wb"))
            ssh = await connect.pipes(open(to_ssh, "rb"), open(to_tls, "wb"))
            joined = asyncio.create_task(connect.join(tls, local))

            async def exchange(side):
                side[1].write(payload)
                answer, _ = await asyncio.gather(side[0].readexactly(len(payload)), side[1].drain())
                return answer

            answers = await asyncio.gather(exchange(server), exchange(ssh))
            server[1].close()
            await joined
            for _, writer in (tls, local, ssh):
                writer.close()
            return answers

        self.assertEqual(asyncio.run(asyncio.wait_for(scenario(), 20)), [payload, payload])

    def run_watch(self, pings, routed=()):
        """Run watch.sh with stand-ins. `pings` holds the exit code of each ping.

        The next start of the service follows: its pause ends the returned log.
        """
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            log = folder / "log"
            (folder / "pings").write_text("".join(f"{code}\n" for code in pings))
            (folder / "routed").write_text("".join(f"{line}\n" for line in routed))
            take = "line=$(head -n 1 {0}); sed -i 1d {0}\n"
            for name, body in {
                    "ping": take.format(folder / "pings") + "echo ping >> $LOG; exit ${line:-1}\n",
                    "ip": "[ \"$1\" = -4 ] || exit 0\n" + take.format(folder / "routed")
                          + "echo \"1.1.1.1 dev ${line:-eth0} src\"\n",
                    "sleep": '[ "$1" -lt 60 ] || echo "sleep $1" >> $LOG\n',
                    "manacost-transit-route": 'echo "route $*" >> $LOG\n',
                    "systemctl": 'echo "systemctl $*" >> $LOG\n'}.items():
                (folder / name).write_text("#!/bin/sh\n" + body)
                (folder / name).chmod(0o755)
            script = (TRANSIT / "watch.sh").read_text()
            script = script.replace("/usr/local/sbin/", f"{folder}/").replace("/run/", f"{folder}/")
            (folder / "watch").write_text(script)
            for mode in ("rest", "run", "rest", "rest"):
                subprocess.run(["sh", str(folder / "watch"), "tun9", mode], check=True, timeout=20,
                               capture_output=True, env={"PATH": f"{folder}:/usr/bin:/bin", "LOG": str(log)})
            return log.read_text().splitlines()

    def test_traffic_enters_the_tunnel_after_an_answer_only(self):
        close = "systemctl kill --kill-who=main --signal=TERM manacost-transit.service"
        self.assertEqual(self.run_watch([1, 1]), ["route tun9 link", "ping", "ping", close, "sleep 60"])
        self.assertEqual(self.run_watch([1, 0, 1, 1]),
                         ["route tun9 link", "ping", "ping", "route tun9", "ping", "ping", close])

    def test_lost_route_returns_and_one_miss_changes_nothing(self):
        lines = self.run_watch([0, 0, 1, 0, 1, 1], routed=["eth0", "tun9", "eth0"])
        self.assertEqual(lines[:-1], ["route tun9 link", "ping", "route tun9", "ping", "ping", "ping", "route tun9",
                                      "ping", "ping"])

    def test_relay_stops_at_once(self):
        # The transit is an endless connection. A graceful stop would wait for it
        # and refuse every new visitor of Moscow meanwhile.
        self.assertIn("\nKillSignal=SIGTERM\n", (ROOT / "ops/nginx/timeweb/relay.service").read_text())

    def test_route_covers_the_two_servers_only(self):
        script = (TRANSIT / "route.sh").read_text()
        self.assertEqual(set(re.findall(r"\d+\.\d+\.\d+\.\d+", script.replace("\\", ""))), {ORIGIN, NOVOSIBIRSK})
        self.assertRegex(script, r'ip route replace "\$there/32" dev "\$device" .*table 90')
        for name in ("route.sh", "serve.sh", "watch.sh"):
            subprocess.run(["sh", "-n", str(TRANSIT / name)], check=True)
        refused = subprocess.run(["sh", str(TRANSIT / "route.sh"), "eth0"], capture_output=True, text=True)
        self.assertEqual(refused.returncode, 1)


if __name__ == "__main__":
    unittest.main()
