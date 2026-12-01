# WooWindow

A WordPress plugin to schedule when WooCommerce products are purchasable by category.

Set a time window, and products in selected categories automatically become purchasable at the start time and unpurchasable at the end time. Useful for flash sales, pre-orders, or time-limited availability.

## Features

- Schedule a purchasable window (start and end date/time)
- Scope to specific product categories
- Immediate actions to make products purchasable/unpurchasable without changing the schedule
- Status dashboard showing current state, next scheduled events, and last job run
- LiteSpeed Cache integration with targeted purging
- Optional logging, stored in the database (never in a web-reachable file), downloadable by administrators only

## Requirements

- WordPress 5.0+
- WooCommerce 5.0+
- PHP 7.4+

## Installation

1. Upload the `woo_unpurchasable_scheduler` folder to `/wp-content/plugins/`
2. Activate the plugin through the WordPress admin
3. Go to **Settings > WooWindow** to configure

## Usage

1. Set the **Start** and **End** date/time for your purchasable window
2. Select which **Categories** should be affected
3. Click **Save Changes**

Products in those categories will:
- Become **purchasable** at the start time
- Become **unpurchasable** at the end time

Use **Immediate Actions** to manually toggle purchasability without changing your schedule.

### Enforcement options

- **Keep products unpurchasable before the window starts** (default: off). When ticked, saving a future window closes the products straight away, and they open at the start time. When unticked, products keep their current state until the start time.
- **Also close products added to these categories after the window has ended** (default: on). This covers products that are moved into a selected category, or published, after the end time. A product you reopen with **Make Purchasable Now** stays open.

The plugin only ever *closes* products. "Purchasable" means "don't block": WooCommerce's own checks still apply, so private, draft and unpriced products are never made buyable.

## LiteSpeed Cache Note

Earlier versions appeared to work with Redis but not with Memcached. The actual causes, found by the test suite in `tests/`:

1. When the start/end event ran inside WP-Cron, LSCache had to queue the purge until the next request that reached PHP. On a page-cached site that could be hours away, so shoppers kept seeing a stale **Add to cart** button. The plugin now delivers the queued purge immediately.
2. The plugin flushed the entire object cache on every event (`litespeed_purge_all_object`). With Redis or Memcached this also deleted WP-Cron's lock, so any other due events (for example the end event) were skipped. That flush has been removed.
3. With an external object cache, the cached product list was never invalidated. It is now keyed by a generation number.

## Tests

Automated integration tests (OpenLiteSpeed + LSCache + WooCommerce, with no object cache, Redis and Memcached) live in `tests/`; see [tests/README.md](tests/README.md). Only Docker is required:

```bash
tests/run.sh                         # full suite
tests/realtime.sh memcached mixed    # real-clock timer test
```

## Scheduling reliability

WP-Cron only runs when a request reaches PHP. With LiteSpeed page caching, anonymous visitors are served from cache, so on quiet sites the start and end events can be late. For exact timing, run a real system cron and disable the traffic-triggered one:

```
# wp-config.php
define( 'DISABLE_WP_CRON', true );
# crontab
* * * * * cd /path/to/wordpress && wp cron event run --due-now >/dev/null 2>&1
```

If an event is missed anyway, the next uncached request (admin, cart, checkout, add-to-cart, Woo AJAX) applies the overdue state, so a sale cannot be completed after the window ends.

## Test Script

A WP-CLI test script is included at `scripts/spp_test_plan.sh` for validating the plugin works correctly.

```bash
WP_PATH=/var/www/html \
PRODUCT_SLUG=my-test-product \
TEST_CAT_SLUG=spp-test \
./scripts/spp_test_plan.sh
```

Required inputs:
- `PRODUCT_ID` or `PRODUCT_SLUG`
- `TEST_CAT_ID` or `TEST_CAT_SLUG`

Optional:
- `WP` (default: `wp`)
- `WP_PATH` (WordPress installation path)
- `START_OFFSET_MINUTES` (default: `3`)
- `END_OFFSET_MINUTES` (default: `8`)
- `LOGGING_ENABLED` (default: `0`)
- `CLEANUP=0` to keep test changes for inspection

## License

GPL-2.0-or-later
