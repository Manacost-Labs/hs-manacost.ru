#!/bin/sh
# Forced command of the transit key on the origin: /usr/local/sbin/manacost-transit-serve.
# sshd ends it with the session.
set -eu
/usr/local/sbin/manacost-transit-route tun9
exec sleep infinity
