#!/usr/bin/env bash
set -euo pipefail
[[ $EUID == 0 ]]
src="$(dirname "$(realpath "$0")")/release_queue.py"
[[ -f $src && ! -L $src ]]
install -d -o root -g root -m 0755 /usr/local/lib/hs-manacost
install -o root -g root -m 0644 "$src" /usr/local/lib/hs-manacost/release_queue.py
install -d -o debian -g debian -m 0700 /var/lib/hs-manacost-queue
install -o root -g hs-manacost-runner -m 0620 /dev/null /var/lib/hs-manacost-release-ready
cat >/etc/systemd/system/hs-manacost-queue.path <<'UNIT'
[Path]
PathModified=/var/lib/hs-manacost-release-ready

[Install]
WantedBy=multi-user.target
UNIT
cat >/etc/systemd/system/hs-manacost-queue.service <<'UNIT'
[Service]
Type=oneshot
User=debian
Group=debian
WorkingDirectory=/
ExecStart=/usr/bin/python3 -I /usr/local/lib/hs-manacost/release_queue.py drain
Environment=GH_PROMPT_DISABLED=1
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=read-only
ReadWritePaths=/var/lib/hs-manacost-queue
PrivateTmp=yes
PrivateDevices=yes
RestrictSUIDSGID=yes
UMask=0077
CPUQuota=25%
MemoryMax=128M
TimeoutStartSec=5min
UNIT
systemd-analyze verify /etc/systemd/system/hs-manacost-queue.{path,service}
systemctl daemon-reload
systemctl enable --now hs-manacost-queue.path
systemctl restart hs-manacost-queue.path
