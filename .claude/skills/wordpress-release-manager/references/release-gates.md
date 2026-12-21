# Release gates

| Change | Required gate beyond `make check` |
|---|---|
| publishing/editor/media/S3/views/canonical/cache | `make integration` |
| Newspaper/CSS/frontend/wp-admin | `make visual` and reviewed diffs |
| plugin update | one plugin, vulnerability/compatibility report, integration in isolated CI |
| database migration | dry-run, verified backup restore, bounded CI rehearsal |
| Nginx/proxy | configuration syntax, isolated CI first, every edge |
| SEO/domain | canonical, robots, sitemap and redirect matrix |
| performance | before/after cold and warm measurement |

Every release requires security scanning of the staged diff and a rollback whose commands/targets are known before promotion.

Keep the reviewed PR head, combined queue revision and resulting main push separate in the report. Record each check against the revision it actually exercised. For a skills-only slice, include the selector, audit and synchronized-copy results. A local handoff neither enqueues the PR nor verifies deployment.

The main push Quality SHA, production promotion SHA and recorded deployed SHA must be identical. Treat mismatch as a failed release.
