# TODO

## Investigate Memcached + LiteSpeed Object Cache
Observed during real-world production testing on January 27, 2026:
- With LiteSpeed Object Cache set to Memcached, frontend HTML often remained stale even when backend state changed correctly.
- The same purge logic behaved reliably once LiteSpeed Object Cache was switched to Redis.

Working theories to validate:
- LiteSpeed's Memcached drop-in may behave differently under WP-CLI vs web requests (e.g., different prefixes, DB/config, or a no-op flush in CLI).
- LiteSpeed may use async signaling or server-side hooks that do not run the same way under WP-CLI.
- Memcached mode may be using different key prefixes or cache groups than Redis mode.
- The Memcached drop-in may not fully clear WooCommerce product object caches or relevant groups.

Potential next diagnostics:
1. Inspect `wp-content/object-cache.php` and LiteSpeed's object cache library for Memcached-specific behavior and WP-CLI branches.
2. Compare cache keys/prefixes between WP-CLI and HTTP context (e.g., by logging/prefix inspection or temporary debug endpoints).
3. Confirm whether LiteSpeed Memcached mode flushes the same backend as the web server sees.
4. If needed, add a temporary authenticated HTTP "flush object cache" endpoint to trigger purges in HTTP context instead of WP-CLI.
