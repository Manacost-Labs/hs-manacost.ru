# Managed WP Rocket configuration

WP Rocket includes the per-host PHP files before normal WordPress bootstrap. A root-owned, read-only config directory protects that include. The web worker can still update the three existing WP Rocket JSON lists in place.

Install the verified updater as root at `/usr/local/sbin/hs-manacost-rocket-config` with mode 0755. Install the matching service and timer from `ops/systemd` as root-owned files in `/etc/systemd/system`. Before first activation, back up the two host PHP files and the ownership/modes of the three JSON files to the incident's root-only backup directory. These configs contain private cache values and must stay outside Git and logs.

Run the updater with no arguments for a check. Exit 0 means both host configs match, 1 means at least one host needs refreshing, and 2 means validation or generation failed. Each host's config is generated with its own URL and Nginx context under the application identity. The updater accepts only known assignments with literal data and atomically replaces each changed host file. A failed generation for either host leaves both existing configs untouched.

Run `systemctl daemon-reload` and `systemctl start hs-manacost-rocket-config.service`. Check the service result, repeat the no-argument check, then enable and start `hs-manacost-rocket-config.timer`. It reconciles changes every five minutes. The MU plugin checks the installed files and write permissions before replacing WP Rocket’s standard warning. A new unsupported config format fails visibly and requires reviewing the new schema before widening the parser.

For rollback, disable and stop the timer and stop the service. Restore the backed-up host files atomically, restore the previous JSON permissions, and remove the root-created `.manacost-managed-config` attestation. The normal WP Rocket directory warning then applies again.
