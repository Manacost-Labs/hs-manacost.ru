# Newspaper typography ownership

Inspect the final cascade across Website Manager, tagDiv Composer, Cloud Templates, first-party MU plugins, a possible child theme, and runtime optimization. The former `manacost-font-trim` branch was removed after a [guest font regression](../../../../docs/operations/2026-09-07-guest-font-repair.md). Run `python3 -B -m unittest tests.test_performance_optimizer_fonts` to check guest HTML with the old flag and logged-in bypass. In a browser compare actual Cyrillic glyph fonts on the descendant `.entry-title` and its parent after font loading. Check WP Rocket stylesheets, noscript fallback, preload requests and CLS. An unexpected trim marker warrants checking the deployed revision and stale HTML before adjusting CSS.

Preferred ownership order:

1. Newspaper setting or Cloud Template for a stable editorial/template concern.
2. Scoped first-party MU plugin for project-owned runtime behavior.
3. Child theme for reusable theme presentation when available.

Never edit the Newspaper parent theme, tagDiv vendor code, generated CSS, cache files, minified output, or uploads. Avoid global `!important`; if an existing runtime override requires a narrow counter-rule, document the cascade and add a computed-style regression check.
