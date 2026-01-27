# WooWindow

A WordPress plugin to schedule when WooCommerce products are purchasable by category.

Set a time window, and products in selected categories automatically become purchasable at the start time and unpurchasable at the end time. Useful for flash sales, pre-orders, or time-limited availability.

## Features

- Schedule a purchasable window (start and end date/time)
- Scope to specific product categories
- Immediate actions to make products purchasable/unpurchasable without changing the schedule
- Status dashboard showing current state, next scheduled events, and last job run
- LiteSpeed Cache integration with targeted purging
- Optional logging with secure log file download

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

## LiteSpeed Cache Note

LiteSpeed Object Cache using Memcached has produced inconsistent frontend cache invalidation. Redis (via LiteSpeed Object Cache) works more reliably.

**Recommendation:** Use Redis instead of Memcached for the object cache backend.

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
