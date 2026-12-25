#!/bin/sh
# Installed on Novosibirsk as /usr/local/sbin/manacost-transit-watch. ssh starts
# it when the tunnel opens.
# ssh knows only that its own connection lives. So packets enter the tunnel after
# an answer came back through it, and a tunnel that misses two checks in a row is
# closed: the kernel removes the route and systemd connects again.
set -u
device="$1"
silent=/run/manacost-transit-silent
if [ "${2:-}" = rest ]; then
  # The origin answers into the tunnel as soon as it opens. While Novosibirsk
  # cannot use it, every attempt spoils the ordinary way too: try once a minute.
  [ -e "$silent" ] || exit 0
  rm -f "$silent"
  sleep 60
  exit 0
fi
if [ "${2:-}" != run ]; then
  # ssh waits for this command and carries no packets meanwhile.
  "$0" "$device" run &
  exit 0
fi
/usr/local/sbin/manacost-transit-route "$device" link
# Until the route exists, rp_filter drops everything that arrives through a
# device without an address, also the answers of the origin's own route.
ip addr replace 169.254.9.9/32 dev "$device" scope link
missed=0
answered=no
while [ "$missed" -lt 2 ]; do
  sleep 1
  # Bound to the device: an answer that took the ordinary way does not count.
  if ping -q -c 3 -i 0.3 -W 2 -I "$device" -I 186.246.28.244 151.80.21.140 >/dev/null 2>&1; then
    missed=0
    answered=yes
    ip -4 route get 151.80.21.140 | grep -q " dev $device " || /usr/local/sbin/manacost-transit-route "$device"
    sleep 4
  else
    missed=$((missed + 1))
  fi
done
echo "transit: $device does not answer, connecting again"
[ "$answered" = yes ] || : > "$silent"
until systemctl kill --kill-who=main --signal=TERM manacost-transit.service; do sleep 5; done
