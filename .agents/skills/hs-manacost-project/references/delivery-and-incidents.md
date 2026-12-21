# Delivery and incident workflow

## Normal delivery

Follow `wordpress-release-manager` and `docs/operations/ci-release.md`. Confirm that the standing owner authorization in `AGENTS.md` still covers the assignment or obtain separate explicit authorization before queue admission. Record the reviewed PR head, merge group and resulting main SHA separately. Only the exact successful main push Quality SHA is eligible for automatic promotion. Never dispatch a duplicate release.

## Incident triage

1. Define user impact, start time, domains/regions and whether authenticated or anonymous traffic is affected.
2. Preserve evidence: status/redirect, selected headers, content marker/hash and exact failing interaction. Do not collect secrets unnecessarily.
3. Compare DNS/TLS, edge/proxy, origin, WordPress/cache, database and S3 in that order appropriate to the symptom.
4. Isolate the first divergent layer. Prefer a reversible mitigation limited to that layer.
5. Add a regression check and implement the source fix. If an authorized runtime hotfix is unavoidable, reproduce its exact diff in Git immediately.
6. Verify recovery on affected routes and watch for a reasonable period proportional to impact.

## Rollback

Rollback restores the prior source/config/data state; cache invalidation only exposes that restored state. Record:

- exact known-good commit or version;
- changed runtime/data objects;
- restore action and required authority;
- health checks deciding rollback success;
- cache/proxy URLs to invalidate after restoration.

Never use `git reset --hard`, broad filesystem deletion, database import or plugin deactivate-all as an improvised rollback.

## Manual boundaries

DNS, Cloudflare account rules, nginx activation, Wordfence optimized firewall, Redis drop-ins, database writes, S3 deletion and manual production deployment are external/runtime state changes. Execute only when they are inside the explicit request and a precise rollback exists.
