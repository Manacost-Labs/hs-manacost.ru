---
name: wp-project-triage
description: "Use when you need a deterministic inspection of a WordPress repository (plugin/theme/block theme/WP core/Gutenberg/full site) including tooling/tests/version hints, and a structured JSON report to guide workflows and guardrails."
metadata:
  compatibility: "Targets WordPress 7.0+ (PHP 7.4.0+). Filesystem-based agent with bash + node. Some workflows require WP-CLI."
---

# WP Project Triage

## When to use

Use this skill to quickly understand what kind of WordPress repo you’re in and what commands/conventions to follow before making changes.

## Inputs required

- Repo root (current working directory).

## Procedure

1. Run the detector from the repository root (prints JSON to stdout):
   - `node .agents/skills/wp-project-triage/scripts/detect_wp_project.mjs`
2. If you need the exact output contract, read:
   - `.agents/skills/wp-project-triage/references/triage.schema.json`
3. Use the report to select workflow guardrails:
   - project kind(s)
   - PHP/Node tooling present
   - tests present
   - version hints and sources
4. For this project, expect `wp-site` with `signals.paths.wpContent` pointing to `wordpress/`.
   A standard `wp-content/` takes precedence when present. Scans prioritize plugin entrypoints
   and MU sources. If a scan is truncated, verify missing signals in the target directory.

A missing core hint is normal here. Check `config/site.json` and `ops/integration/start.sh` for the intended version. Use `config/wordpress-plugins.json` for active regular plugins and follow the root PHP loaders under `wordpress/mu-plugins/` to the implementation. A nested example, fixture or vendor header in a scan is insufficient evidence of activation.

## Verification

- The JSON should parse and include: `project.kind`, `signals`, and `tooling`.
- Re-run after changes that affect structure/tooling (adding `theme.json`, `block.json`, build config).

## Failure modes / debugging

- If it reports `unknown`, check whether the repo root is correct.
- If scanning is slow, add/extend ignore directories in the script.
