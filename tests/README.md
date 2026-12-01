# WooWindow tests

Integration tests that run the plugin inside a real, disposable stack:
**OpenLiteSpeed + LSCache plugin (page cache on) + WooCommerce + MariaDB**, with
the LiteSpeed Object Cache switched between **none**, **Redis** and **Memcached**.

Only Docker is needed on the host.

## Run

```bash
tests/run.sh                          # all tests × all object-cache modes (~6 min)
OBJECT_CACHES=memcached tests/run.sh  # one mode
tests/run.sh frontend                 # only tests whose name contains "frontend"
```

The first run downloads WordPress, WooCommerce and LiteSpeed Cache into the
container. The site is reachable from the host at http://localhost:8089
(`WOOWINDOW_TEST_PORT` to change it; admin/admin). Tear down with
`docker compose -f tests/docker/docker-compose.yml down`.

The plugin source is mounted read-only and re-copied into the site on each
run, so edit `plugins/woo_unpurchasable_scheduler/` and simply re-run.

## Real-clock timer test

`tests/run.sh` simulates time passing (it shifts the saved window and cron
events back in time). `tests/realtime.sh` uses the real clock instead: it
schedules a 1-minute window starting ~1–2 minutes from now and watches the
cached product page and the DB through both boundaries (~4 min per run).

```bash
tests/realtime.sh memcached mixed     # page views + an uncached request every 20s
tests/realtime.sh memcached cached    # ONLY cached page views (no PHP is hit)
tests/realtime.sh memcached syscron   # page views + `wp cron event run --due-now` every minute
```

It ends with a line like
`RESULT ... backend_open_lag=10s page_open_lag=10s backend_close_lag=2s page_close_lag=2s`.

## Layout

| File | Purpose |
| --- | --- |
| `docker/docker-compose.yml` | the stack |
| `docker/setup.sh <none\|redis\|memcached>` | installs/configures WP, Woo, LSCache, object cache |
| `integration/bootstrap.php` | fixtures + helpers (admin-style save, wp-cron over HTTP, WP-CLI cron, time travel, LSCache page checks, Store API add-to-cart) |
| `integration/tests.php` | the tests (`test_*` functions) |
| `integration/runner.php` | runs one test in a fresh PHP process |
| `run.sh` | runs everything |
| `realtime.sh` | real-clock timer test |

Each test runs in its own `wp eval-file` process, so nothing is shared through
PHP globals or statics. That matches production, where the admin save, the cron
run and the shopper's request are separate processes. Settings are saved through
the Settings API sanitize callback and `update_option()` only. The test does not
call `do_action()` by hand, so hook wiring bugs show up.
