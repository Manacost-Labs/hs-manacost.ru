# Task routing

Use `config/ai-skills.json` for membership. Run the snapshot with the relevant route names. Order in a route is priority: the first two skills are required, the rest are supporting and are read when the edit touches their subject. Each skill appears once, including overlaps with the project and code baselines. The selector lists skills, grants no authority and does not infer extra surfaces from a diff. Apply the impact report and specialist prerequisites too.

```bash
.agents/skills/hs-manacost-project/scripts/context-snapshot.sh --code wordpress wordpress_article_editor
.agents/skills/hs-manacost-project/scripts/context-snapshot.sh wordpress seo seo_schema
.agents/skills/hs-manacost-project/scripts/context-snapshot.sh release
```

Start WordPress work with `wordpress`, then add only rows matching the task. Use `--code` for code/config changes. For a read-only impact assessment use `change_impact`. For first-party lint, refactoring or static analysis add `code_quality`.

| Task | Routes and conditions |
|---|---|
| Plugins, hooks, AJAX, cron | `plugin_development`. Add `rest_api` for WordPress REST endpoints and `wordpress_operations` for WP-CLI. |
| Admin screens, forms, lists, settings | `wordpress_admin_ui`. Add `portable_admin_plugin` for transfers and `wordpress_admin_performance` for slow editor/admin paths. |
| Editor, autosave, revisions, shortcodes | `wordpress_article_editor`. Add `newspaper_tagdiv` when the theme, Composer, modules or theme CSS are involved. |
| Wrong header, footer or single template, Composer differs from the public page | `newspaper_cloud` → `newspaper-cloud-templates`. Add `database_migration` for option or meta writes. |
| Duplicate cards, missing posts, AJAX page two, archive ordering | `newspaper_loop` → `newspaper-query-loop`. Add `wordpress_runtime_stack` if only warm results differ. |
| TinyMCE alters a nested tag, restricted gallery preview, legacy VIP markup | `shortcode_roundtrip` → `wordpress-shortcode-roundtrip`. For a link destination alone use `article_anchors`. |
| Any visible change of a public page: new page or block, header, filters, card tiles, decks, tables, buttons, banners, dark theme, «сделай красиво» | `shared_tool_ui` → `wordpress-shared-tool-ui`. It leads to the ready components. Add `hearthpulse_page_port` only for ports. |
| Editorial imports, anchors, publication | `deck_article_import` or `article_anchors` as applicable. Require `editorial_publish_gate` before publishing, scheduling or republishing. |
| Published pages, links, shortcodes, images | `content_integrity`. Add `media_integrity` for missing, heavy, overwritten, duplicate, WebP/AVIF or S3 images. |
| SEO, titles, robots, redirects, sitemap, schema (IndexPilot) | `seo` plus the affected `seo_page`, `seo_schema`, `seo_images` or `seo_sitemap`. |
| Only layout on a phone, overflow, fonts, spacing, zoom | `responsive_frontend` for parity and layout, `accessibility` for keyboard, focus, names or contrast. Pair accessibility with `wordpress_admin_ui` or `newspaper_tagdiv` for the affected surface. |
| A new look the owner asked for | `wordpress_redesign`: 2–3 directions before code. `frontend_design` for a design review of an existing page, `web_quality_audit` for a full quality audit. |
| HearthPulse page or tool | `hearthpulse_page_port`. |
| Banners, Playerok, Plausible, counters | `ads_analytics`. Add `performance` for browser timings, cache performance or Core Web Vitals. |
| Cookies, forms, comments, retention, exports | `privacy_consent`. Include `wordpress_admin_ui` for forms or internal screens. |
| Data API, AI provider, webhook, mail, OAuth, S3, embeds | `external_integrations`. Add `rest_api` for WordPress REST and `privacy_consent` for personal data. |
| Stale page or file, cache, WP Rocket, Redis, edges, Perfmatters, Wordfence, plugin updates | `wordpress_runtime_stack`. |
| Cloudflare platform, WAF, DNS or cache | `cloudflare`. Use `cloudflare_worker` for Worker code and `bot_protection` for Turnstile. Include `wrangler` for CLI operations. |
| Database, options, postmeta or bulk writes | `database_migration`. Read the data safety guide before any write. |
| WordPress core | `wordpress_core_upgrade` for upgrades. Add `wordpress_69_compatibility` only when auditing the 6.9 release notes or compatibility. |
| Outage, DNS/TLS, 5xx, regional regression | `incident` and the affected subsystem. Use `observability` for health, latency, cron, capacity or post-release reports. |
| PR or CI verification | `release`. Use `infrastructure` for pipeline, nginx, proxy or deployment configuration. Include Cloudflare only when affected. |
| Production rollout, rollback or formal handoff | `production_launch` for rollout and rollback planning, `release_handoff` for audit or SRE evidence. |

Read each required skill once and open only relevant references. The general guides in `supporting_for_code_changes` stay supporting unless a route or an impact rule puts them in its first two. Their baseline rules live in `wordpress-clean-code` and `AGENTS.md`. Preserve security, privacy, accessibility and verification gates when combining routes.
