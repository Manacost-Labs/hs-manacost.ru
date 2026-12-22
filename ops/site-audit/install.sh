#!/usr/bin/env bash
# Install only from the reviewed, deployed main revision.
set -euo pipefail
cd "$(dirname "$0")/../.."
[[ $EUID -ne 0 && -z $(git status --porcelain) ]]
revision=$(git rev-parse HEAD)
[[ "$revision" == "$(git rev-parse origin/main)" && "$revision" == "${1:?expected deployed SHA}" ]]
destination=/usr/local/lib/hs-site-audit
unit=hs-manacost-site-audit
for path in config/site.json ops/site-settings/check.py ops/site-audit/collect.py; do
    git show "$revision:$path" | sudo install -D -o root -g root -m 0644 /dev/stdin "$destination/$path"
done
for extension in service timer; do
    git show "$revision:ops/site-audit/$unit.$extension" |
        sudo install -o root -g root -m 0644 /dev/stdin "/etc/systemd/system/$unit.$extension"
done
sudo systemctl daemon-reload
sudo systemctl start "$unit.service"
sudo systemctl enable --now "$unit.timer"
sudo systemctl is-active "$unit.timer"
