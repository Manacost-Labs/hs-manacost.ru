#!/usr/bin/python3 -I
"""Origin side of the Novosibirsk transit: /usr/local/sbin/manacost-transit-accept.

systemd starts one process per connection with the socket on stdin and stdout.
The relay has already checked TLS and the address of the caller. Answer the
HTTP upgrade and hand the raw connection to a private sshd.
"""
import os
import sys

SSHD = ["/usr/sbin/sshd", "-i", "-f", "/etc/manacost-transit/sshd_config"]


def main() -> int:
    # Read byte by byte: everything after the blank line belongs to sshd.
    head = b""
    while not head.endswith(b"\r\n\r\n"):
        byte = os.read(0, 1)
        if not byte or len(head) > 8192:
            return 1
        head += byte
    if b"\r\nupgrade: manacost-transit\r\n" not in head.lower():
        os.write(1, b"HTTP/1.1 426 Upgrade Required\r\nConnection: close\r\nContent-Length: 0\r\n\r\n")
        return 1
    os.write(1, b"HTTP/1.1 101 Switching Protocols\r\nConnection: upgrade\r\nUpgrade: manacost-transit\r\n\r\n")
    os.execv(SSHD[0], SSHD)


if __name__ == "__main__":
    sys.exit(main())
