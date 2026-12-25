#!/bin/sh
# Installed on both ends as /usr/local/sbin/manacost-transit-route.
# Send traffic for the other end through the tunnel, or with "link" only prepare
# the device. ssh owns it: when the connection breaks, the kernel removes the
# device with the route, table 90 is empty and the ordinary route works again. A
# table of its own, because the units of the older tunnels rewrite the static
# route in the main one.
set -eu
device="$1"
case "$device" in tun[0-9]*) ;; *) echo "unexpected device: $device" >&2; exit 1 ;; esac
if ip -4 -o addr show | grep -q ' 151\.80\.21\.140/'; then
  here=151.80.21.140 there=186.246.28.244
else
  here=186.246.28.244 there=151.80.21.140
fi
# Nothing but the two servers may talk through the tunnel.
for rule in "! -s $there" "! -d $here"; do
  # shellcheck disable=SC2086 # the rule is two words plus the negation
  iptables -w 5 -t raw -C PREROUTING -i "$device" $rule -j DROP 2>/dev/null \
    || iptables -w 5 -t raw -I PREROUTING -i "$device" $rule -j DROP
done
[ ! -d /proc/sys/net/ipv6 ] || sysctl -q -w "net.ipv6.conf.$device.disable_ipv6=1"
ip link set dev "$device" up mtu 1500 txqueuelen 1000
[ "${2:-}" != link ] || exit 0
# The way through Moscow loses nothing: start with 90 KB instead of 14. A page
# that is not in the cache travels uncompressed and arrives two trips earlier.
ip route replace "$there/32" dev "$device" src "$here" initcwnd 64 initrwnd 64 table 90
ip -4 rule show | grep -q "to $there lookup 90" || ip rule add priority 90 to "$there/32" lookup 90
echo "transit: $there through $device"
