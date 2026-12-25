#!/usr/bin/env bash
# Install only from the reviewed, deployed main revision.
set -euo pipefail
cd "$(dirname "$0")/../.."
[[ $EUID -ne 0 && -z $(git status --porcelain) ]]
revision=$(git rev-parse HEAD)
[[ "$revision" == "$(git rev-parse origin/main)" && "$revision" == "${1:?expected deployed SHA}" ]]
destination=/usr/local/lib/hs-traffic
unit=hs-manacost-traffic
for path in config/network.json ops/traffic/{aggregate,alerts,classify,collect,digest,guard,move,networks,notify,report}.py \
    ops/traffic/networks.json ops/traffic/panel.html; do
    git show "$revision:$path" | sudo install -D -o root -g root -m 0644 /dev/stdin "$destination/$path"
done
for name in "$unit.service" "$unit.timer" "$unit-alerts.service"; do
    git show "$revision:ops/traffic/$name" | sudo install -o root -g root -m 0644 /dev/stdin "/etc/systemd/system/$name"
done
sudo systemctl daemon-reload
sudo systemctl enable --now "$unit.timer"
sudo systemctl is-active "$unit.timer"
sudo systemctl start "$unit.service"
