# Impact model

## Risk levels

- `low`: documentation or tests with no runtime behavior.
- `medium`: isolated first-party behavior with bounded rollback.
- `high`: editor/admin data flow, Newspaper, plugins, cache, SEO, analytics, deployment, proxy or security behavior.
- `critical`: production data mutation, destructive media work, credentials, DNS authority or an explicitly declared critical rule. The automated map does not grant authority for these operations.

The final risk is the highest matching rule. Path rules accumulate skills, surfaces, domains and checks rather than allowing a later rule to erase an earlier requirement.

Order in a rule's `skills` is priority. The first two are required reading, the rest are supporting. Put the skill that owns the changed surface first and `agent-security-and-hardening` in the first two wherever the rule names it. A checks list has no such split: every listed check applies.

## Classification

First-party PHP under `wordpress/mu-plugins` must match an owning rule in `config/change-impact-map.json`. The generic first-party rule provides baseline checks but deliberately remains unclassified. Add a narrow rule when introducing a new subsystem.

Contracts are selected from `config/wordpress-contracts.json` when their owning file changes. Dynamic contracts remain a manual-review item and require an integration test.

## Domain model

- `isolated-ci`: disposable fixtures and browser verification.
- `hs-manacost.ru`: production canonical.
- `hs-manacost.com`: production noindex mirror sharing runtime behavior.
- `origin`, `ru-moscow`, `ru-novosibirsk`: delivery routes required for production/network changes. Europe is served by a third edge in London, which the map and `config/network.json` do not list: check it by hand.

Admin-only changes affect the shared production runtime, even though public rendering may not change.
