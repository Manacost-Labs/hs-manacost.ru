# Security guardrails (plugin work)

Use this file when making security fixes or when handling any input/output.

## Nonces + permissions

- Nonces help prevent CSRF, not authorization.
- Always pair nonces with capability checks (`current_user_can()` or a more specific capability).

Upstream reference:

- https://developer.wordpress.org/apis/security/nonces/

## Sanitization and escaping

Golden rule:

- sanitize/validate on input, escape on output.

Practical rules:

- never process the entire `$_POST` / `$_GET` array; read explicit keys
- use `wp_unslash()` before sanitizing when needed
- use prepared statements for SQL; avoid interpolating user input into queries

At the final sink use `esc_html()` for text, `esc_attr()` for an attribute and `esc_url()` for a displayed link. For intentional HTML use `wp_kses()` with the component's allowed elements and attributes. A JSON data attribute needs both `wp_json_encode()` and attribute escaping. For inline script data protect the script boundary and test quotes, Cyrillic and closing tags. Preserve the stored editor source.

For `wp_ajax_nopriv_*` trace the guest path separately. Test that changing the target object never grants access to a draft or another user's data. A guest nonce cannot carry a user's identity. Keep public handlers narrowly scoped and bounded.

Common review guidance:

- https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/

