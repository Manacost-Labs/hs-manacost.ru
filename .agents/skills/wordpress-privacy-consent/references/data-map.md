# Personal-data map

Record one row per field or derived identifier:

| Field | Purpose | Required | Source | Storage | Recipient | Retention | Access role | Export | Deletion |
|---|---|---:|---|---|---|---|---|---|---|

For `wordpress/mu-plugins/hs-manacost-feedback` trace `store.php`, `admin.php` and `delivery.php`. Use `python3 -B -m unittest tests.test_feedback`. With a synthetic bug report compare consent refused, accepted without `with_client` and accepted with device details. The optional client field must stay empty without opt-in. Confirm attachments stay outside public media, file access requires capability and nonce, and notification mail omits submitted content. Verify retention and deletion separately on the fixture.

Include names, Telegram handles, form answers, comments, email, IP/rate-limit keys, cookies, user IDs, attachment metadata, logs and backup copies. Record hashed or pseudonymous identifiers too; hashing does not automatically make data anonymous.

For each change, identify the WordPress option/postmeta/table, REST/AJAX endpoint, cron/queue hook, webhook and external service. Update `config/wordpress-contracts.json` when a code contract changes.
