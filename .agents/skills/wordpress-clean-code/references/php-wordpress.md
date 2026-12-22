# First-party WordPress implementation rules

## Boundaries

- Read explicit request keys after `wp_unslash()`; validate type and allowed values before sanitizing.
- Check the capability for the resource/action and verify the nonce on every browser-originated write.
- Register every REST route with an explicit `permission_callback`; use public access only for intentionally public data.
- Use `$wpdb->prepare()` for variable SQL and bound/paginated queries for lists.
- Escape at output time with the context-specific function: `esc_html()`, `esc_attr()`, `esc_url()`, `wp_kses_post()`, or JSON helpers.

## Attack surface

- Outgoing requests to an address that a user, a post or a remote response can influence: allow only known hosts over HTTPS and call `wp_safe_remote_get()` or `wp_safe_remote_post()`. They reject loopback, link-local and private addresses and check redirects. `wp_remote_get()`, cURL and Python or Node clients do not, so add the same checks there.
- Public endpoints: cap the body size and count, limit the rate per client, and answer repeated or abusive requests cheaply. A public `permission_callback` is a decision to justify, not a default.
- LLM calls: text from a post, page or file can carry instructions, so enforce permissions in code, never in the prompt. Keep secrets and other users' data out of the prompt. Cap tokens, retries and requests. Validate and escape the answer like user input.
- Secrets: a key that reached Git, a log or a chat is compromised. Tell the owner so that it is revoked and reissued first. Revoke a live key or rewrite pushed history only with explicit permission. Never log tokens or personal data.
- New packages: check the exact name, maintainer and install scripts, commit the lockfile, and install with `npm ci` or `composer install`.

## Structure

- Keep bootstrap files declarative: constants, includes, and hook registration.
- Keep callbacks thin. Put parsing, policy, storage, and rendering in separately testable units.
- Prefer a named value object or documented array shape over an undocumented associative array crossing several functions.
- Prefer early returns over deep nesting; split functions when they coordinate unrelated concerns.
- Use WordPress APIs and existing project helpers before introducing a dependency or a new abstraction.

## Performance

- Attach code to the narrowest hook and screen; avoid unconditional admin/frontend assets.
- Bound queries, avoid N+1 access, disable found rows when totals are unused, and request IDs when only IDs are needed.
- Cache only public or correctly user-scoped data with an explicit TTL and invalidation owner.
- Never add uncached remote HTTP calls to page rendering; set a timeout and safe fallback.

## Compatibility

- Support PHP 8.2-8.4 and the WordPress version in `config/site.json`.
- Feature-detect optional plugin/theme APIs and fail gracefully when the dependency is absent.
- Preserve Classic Editor, Newspaper/tagDiv, S3 media, view counters, canonical hosts, cache purge, and proxy behavior when a change crosses those contracts.
