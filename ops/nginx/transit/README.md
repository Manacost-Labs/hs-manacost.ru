# Novosibirsk reaches the origin through Moscow

Since 24 December 2026 the direct way from Novosibirsk to OVH loses 25-60 % of
packets. They disappear between Timeweb (AS57494, `5.129.192.1`) and Rostelecom
(AS12389, `212.164.50.113`), outside our servers. The way to our Moscow node
loses nothing, and neither does the way from Moscow to the origin, so the
traffic takes that detour: 93 ms instead of 108 ms, without losses.

```
Novosibirsk ssh -> https://hs-manacost.ru/_edge_transit at 91.198.220.213
  -> nginx stream and the existing tunnels -> relay on the origin
  -> /run/manacost-transit/http.sock -> private sshd (no TCP port)
```

Inside runs `ssh -w`, a layer 3 tunnel `tun9` between the two public addresses.
Everything Novosibirsk asks of `151.80.21.140` uses it: the page cache, Koloda,
HearthPulse and the older reverse tunnels. nginx on both ends keeps its settings
and sees the same source addresses as before.

The route lives in its own table 90 with an `ip rule`. ssh owns the device. When
the connection breaks, the kernel removes the device with its route and packets
take the ordinary way within the same second. systemd connects again 3 seconds
later.

ssh knows only that its own connection lives, not that packets pass. So
`watch.sh` on Novosibirsk pings the origin through the device: the route appears
after the first answer, comes back if something removed it, and two silent
checks in a row, 7 to 12 seconds, close the tunnel. A tunnel that never answered
is opened again after a minute: the origin sends its answers into it at once. That also repairs the
origin's side, where `systemd-networkd` may drop foreign rules when it restarts.
The device on Novosibirsk has the address `169.254.9.9`, which nobody uses:
`rp_filter` drops everything that arrives through a device without an address
while no route points to it, so the first answer would never be seen.

## Files

| Here | Host | Installed as |
| --- | --- | --- |
| `accept.py` | origin | `/usr/local/sbin/manacost-transit-accept` |
| `serve.sh` | origin | `/usr/local/sbin/manacost-transit-serve` |
| `route.sh` | both | `/usr/local/sbin/manacost-transit-route` |
| `sshd_config` | origin | `/etc/manacost-transit/sshd_config` |
| `origin.socket` | origin | `/etc/systemd/system/manacost-transit.socket` |
| `origin@.service` | origin | `/etc/systemd/system/manacost-transit@.service` |
| `90-manacost-tcp.conf` | origin | `/etc/sysctl.d/90-manacost-tcp.conf` |
| `connect.py` | Novosibirsk | `/usr/local/sbin/manacost-transit-connect` |
| `watch.sh` | Novosibirsk | `/usr/local/sbin/manacost-transit-watch` |
| `novosibirsk.service` | Novosibirsk | `/etc/systemd/system/manacost-transit.service` |

The relay location is in [relay.conf](../timeweb/relay.conf). Keys stay on the
hosts, root only: `host_ed25519` and `authorized_keys` on the origin, `identity`
and `known` on Novosibirsk, all in `/etc/manacost-transit`. The key line on the
origin starts with
`restrict,port-forwarding,tunnel="9",command="/usr/local/sbin/manacost-transit-serve"`.
It opens this one tunnel. There is no shell, and `sshd_config` refuses TCP and
socket forwarding for everybody.

## Who can get in

The location answers only to `186.246.28.244` and gives everybody else 404. The
socket belongs to the relay's account. Behind it sshd accepts one key with one
forced command. The raw table drops any packet in the tunnel whose source or
destination is not one of the two servers, and IPv6 is off on the device.

## Install or change

1. No release may be running. Save every file you replace.
2. On the origin install the scripts, `sshd_config`, the units and the sysctl
   file, check `/usr/sbin/sshd -t -f /etc/manacost-transit/sshd_config`, reload
   systemd and enable `manacost-transit.socket`.
3. For a new `relay.conf` follow [its document](../timeweb/README.md). Moscow
   pauses for less than a second and the tunnel connects again.
4. On Novosibirsk install the scripts and the unit and enable
   `manacost-transit.service`.

## Check

```bash
# on Novosibirsk
systemctl is-active manacost-transit
ip route get 151.80.21.140           # dev tun9 table 90
ping -c 20 -i 0.2 151.80.21.140      # 0 % loss, about 93 ms
```

The controller probes the node every minute, see
[availability monitoring](../../../docs/operations/availability-monitoring.md).

## Roll back

`systemctl disable --now manacost-transit` on Novosibirsk. The direct way works at
once, with its losses. On the origin also disable `manacost-transit.socket`; the
relay location then answers 502 to Novosibirsk alone.

Remove the detour when the provider repairs its junction: a week of
`ping -I eth0` without losses is enough proof.
