# Temporary reader filter, 15 December 2026

Incident record only. Neither file belongs in the permanent deployment or in
the normal resource directory. The authorized window was 10:43–11:13 UTC.
The HTTP map and the site-level limiter were installed together under a
30-minute removal timer, with a second cleanup job and SHA-256 guards.
Removal drops the site include before the HTTP include, validates nginx
configuration and gracefully reloads nginx. No WordPress data is changed.

The shared bucket admits two matching guest requests per second with a burst
of five. A legitimate matching client can also receive 429. Reuse requires
fresh traffic evidence, authorization, a rollback timer and isolated testing.
Run `python3 -m unittest discover -s tests -p test_temporary_reader_filter.py`.
