#!/usr/bin/python3 -I
"""Novosibirsk side of the transit: ProxyCommand of manacost-transit.service.

Installed as /usr/local/sbin/manacost-transit-connect. Opens verified TLS to
the public Moscow address, upgrades the connection and joins it to ssh.
"""
import asyncio
import socket
import ssl
import sys

MOSCOW = ("91.198.220.213", 443)
HOST = "hs-manacost.ru"
REQUEST = (f"GET /_edge_transit HTTP/1.1\r\nHost: {HOST}\r\n"
           "Connection: upgrade\r\nUpgrade: manacost-transit\r\n\r\n").encode()
CHUNK = 65536


async def upgrade(reader: asyncio.StreamReader, writer: asyncio.StreamWriter) -> None:
    writer.write(REQUEST)
    await writer.drain()
    head = await asyncio.wait_for(reader.readuntil(b"\r\n\r\n"), 10)
    status = head.split(b"\r\n", 1)[0]
    if status.split(b" ")[1:2] != [b"101"]:
        raise ConnectionError(f"upgrade refused: {status.decode('ascii', 'replace')}")


async def copy(reader: asyncio.StreamReader, writer: asyncio.StreamWriter) -> None:
    while data := await reader.read(CHUNK):
        writer.write(data)
        await writer.drain()


async def join(tls: tuple, ssh: tuple) -> None:
    """Copy each way on its own: one full buffer must not stop the other way."""
    tasks = [asyncio.create_task(copy(tls[0], ssh[1])), asyncio.create_task(copy(ssh[0], tls[1]))]
    done, rest = await asyncio.wait(tasks, return_when=asyncio.FIRST_COMPLETED)
    for task in rest:
        task.cancel()
    for task in done:
        task.result()


async def pipes(source, target) -> tuple:
    loop = asyncio.get_running_loop()
    reader = asyncio.StreamReader(limit=4 * CHUNK)
    await loop.connect_read_pipe(lambda: asyncio.StreamReaderProtocol(reader), source)
    transport, protocol = await loop.connect_write_pipe(asyncio.streams.FlowControlMixin, target)
    return reader, asyncio.StreamWriter(transport, protocol, None, loop)


async def main() -> int:
    try:
        tls = await asyncio.wait_for(asyncio.open_connection(
            *MOSCOW, ssl=ssl.create_default_context(), server_hostname=HOST, limit=4 * CHUNK), 15)
        tls[1].get_extra_info("socket").setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
        await upgrade(*tls)
        await join(tls, await pipes(sys.stdin.buffer, sys.stdout.buffer))
    except (OSError, EOFError, asyncio.TimeoutError) as error:
        print(f"manacost-transit: {type(error).__name__} {error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(asyncio.run(main()))
