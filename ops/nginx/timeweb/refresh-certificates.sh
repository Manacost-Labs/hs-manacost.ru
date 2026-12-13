#!/usr/bin/env bash
# systemd LoadCredential snapshots are immutable for the lifetime of the relay.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
umask 077
unit=manacost-timeweb-relay.service
credentials=${CREDENTIALS_DIRECTORY:?systemd public certificate snapshots required}
changed=0

check_pair() {
    local zone="$1" directory="/etc/letsencrypt/live/$2" chain key
    chain="$directory/fullchain.pem"
    key="$directory/privkey.pem"
    openssl x509 -in "$chain" -checkend 604800 -noout
    for name in "hs-manacost.$zone" "www.hs-manacost.$zone"; do
        openssl verify -untrusted "$chain" -verify_hostname "$name" -CAfile /etc/ssl/certs/ca-certificates.crt "$chain"
    done
    local cert_id key_id
    cert_id=$(openssl x509 -in "$chain" -pubkey -noout | sha256sum)
    key_id=$(openssl pkey -in "$key" -pubout -passin pass: | sha256sum)
    [[ "$cert_id" == "$key_id" ]] || return 1
    if ! cmp -s "$chain" "$credentials/$zone.pem"; then
        changed=1
    fi
}

systemctl is-active --quiet "$unit" || exit 0
test -r "$credentials/ru.pem" && test -r "$credentials/com.pem" || exit 1
check_pair ru hs-manacost-timeweb
check_pair com hs-manacost.com
if (( changed )); then
    systemctl restart manacost-timeweb-relay.service
fi
