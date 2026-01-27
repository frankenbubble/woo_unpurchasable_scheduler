#!/usr/bin/env bash
set -euo pipefail

# Safe, scoped test plan for the Scheduled Purchasable plugin.
#
# This script performs WRITE operations to wp_options and post meta.
# It is designed to be safe by scoping to a dedicated test category.

WP_PATH="${WP_PATH:-}"
WP="${WP:-wp}"
PRODUCT_ID="${PRODUCT_ID:-}"
PRODUCT_SLUG="${PRODUCT_SLUG:-}"
TEST_CAT_ID="${TEST_CAT_ID:-}"
TEST_CAT_SLUG="${TEST_CAT_SLUG:-}"
START_OFFSET_MINUTES="${START_OFFSET_MINUTES:-3}"
END_OFFSET_MINUTES="${END_OFFSET_MINUTES:-8}"
CLEANUP="${CLEANUP:-1}"
LOGGING_ENABLED="${LOGGING_ENABLED:-0}"
STATE_DIR="$(mktemp -d -t spp-test-plan-XXXXXX)"

log() {
  printf "\n[%s] %s\n" "$(date '+%Y-%m-%d %H:%M:%S')" "$*"
}

require_cmd() {
  command -v "$1" >/dev/null 2>&1 || {
    echo "Missing required command: $1" >&2
    exit 1
  }
}

require_cmd "$WP"
require_cmd curl

wp_cmd() {
  if [[ -n "$WP_PATH" ]]; then
    "$WP" --path="$WP_PATH" "$@"
  else
    "$WP" "$@"
  fi
}

usage() {
  cat >&2 <<'USAGE'
Usage (set env vars, then run):
  WP_PATH=/var/www/html \
  PRODUCT_SLUG=my-test-product \
  TEST_CAT_SLUG=spp-test \
  ./scripts/spp_test_plan.sh

You must provide:
  PRODUCT_ID or PRODUCT_SLUG
  TEST_CAT_ID or TEST_CAT_SLUG

Optional:
  WP (default: wp)
  START_OFFSET_MINUTES (default: 3)
  END_OFFSET_MINUTES (default: 8)
  LOGGING_ENABLED (default: 0)
  CLEANUP=0 to keep changes for inspection
USAGE
}

if [[ -z "$PRODUCT_ID" && -z "$PRODUCT_SLUG" ]]; then
  echo "Missing PRODUCT_ID or PRODUCT_SLUG." >&2
  usage
  exit 1
fi

if [[ -z "$TEST_CAT_ID" && -z "$TEST_CAT_SLUG" ]]; then
  echo "Missing TEST_CAT_ID or TEST_CAT_SLUG." >&2
  usage
  exit 1
fi

if [[ -z "$PRODUCT_ID" ]]; then
  log "Resolving product ID for slug: ${PRODUCT_SLUG}"
  PRODUCT_ID="$(wp_cmd post list --post_type=product --name="$PRODUCT_SLUG" --field=ID)"
  if [[ -z "${PRODUCT_ID}" ]]; then
    echo "Could not find product with slug: ${PRODUCT_SLUG}" >&2
    exit 1
  fi
fi
echo "PRODUCT_ID=${PRODUCT_ID}"

PRODUCT_SLUG="$(wp_cmd post get "$PRODUCT_ID" --field=post_name)"
echo "PRODUCT_SLUG=${PRODUCT_SLUG}"

if [[ -z "$TEST_CAT_ID" ]]; then
  log "Resolving test category ID for slug: ${TEST_CAT_SLUG}"
  TEST_CAT_ID="$(wp_cmd term list product_cat --slug="$TEST_CAT_SLUG" --field=term_id)"
  if [[ -z "${TEST_CAT_ID}" ]]; then
    echo "Could not find product category with slug: ${TEST_CAT_SLUG}" >&2
    exit 1
  fi
fi
echo "TEST_CAT_ID=${TEST_CAT_ID}"

if [[ -z "$TEST_CAT_SLUG" ]]; then
  TEST_CAT_SLUG="$(wp_cmd term get product_cat "$TEST_CAT_ID" --field=slug)"
fi
echo "TEST_CAT_SLUG=${TEST_CAT_SLUG}"

log "Snapshotting current settings and product categories"
ORIG_SETTINGS_JSON="$STATE_DIR/orig-settings.json"
ORIG_TERMS_TXT="$STATE_DIR/orig-terms.txt"

wp_cmd option get spp_settings --format=json >"$ORIG_SETTINGS_JSON" 2>/dev/null || echo "{}" >"$ORIG_SETTINGS_JSON"
wp_cmd term list product_cat --object_ids="$PRODUCT_ID" --field=slug >"$ORIG_TERMS_TXT" 2>/dev/null || true

cleanup() {
  if [[ "$CLEANUP" != "1" ]]; then
    log "Cleanup disabled (CLEANUP=${CLEANUP})"
    rm -rf "$STATE_DIR"
    return
  fi

  log "Restoring original product categories and plugin settings"
  if [[ -s "$ORIG_TERMS_TXT" ]]; then
    # Restore original category assignments by slug.
    # shellcheck disable=SC2046
    wp_cmd post term set "$PRODUCT_ID" product_cat $(tr '\n' ' ' <"$ORIG_TERMS_TXT") --by=slug || true
  fi

  wp_cmd eval '
  $old = get_option("spp_settings", array());
  $json = file_get_contents("'$ORIG_SETTINGS_JSON'");
  $new = json_decode($json, true);
  if (! is_array($new)) { $new = array(); }
  update_option("spp_settings", $new);
  do_action("update_option_spp_settings", $old, $new);
  echo "settings-restored\n";
  ' || true

  rm -rf "$STATE_DIR"
}

trap cleanup EXIT

log "Assigning product to the dedicated test category only"
wp_cmd post term set "$PRODUCT_ID" product_cat "$TEST_CAT_SLUG" --by=slug

log "Setting safe far-future schedule while scoping to the test category"
wp_cmd eval '
$old = get_option("spp_settings", array());
$new = array(
  "spp_start_datetime" => "2030-01-01T00:00",
  "spp_end_datetime"   => "2030-01-01T00:01",
  "spp_categories"     => array('"${TEST_CAT_ID}"'),
  "spp_enable_logging" => '"${LOGGING_ENABLED}"',
);
update_option("spp_settings", $new);
do_action("update_option_spp_settings", $old, $new);
echo "settings-updated\n";
'

log "Immediate action: make UNPURCHASABLE now (test category only)"
wp_cmd eval 'spp_make_products_purchasable_or_unpurchasable(false, array('"${TEST_CAT_ID}"')); echo "ran-unpurchasable\n";'
wp_cmd post meta get "$PRODUCT_ID" _spp_purchasable_status || true

log "WooCommerce truth check (backend): is_purchasable?"
wp_cmd eval '
$p = wc_get_product('"${PRODUCT_ID}"');
echo ($p && $p->is_purchasable()) ? "purchasable\n" : "unpurchasable\n";
'

log "Curl content check (frontend HTML markers)"
PRODUCT_URL="$(wp_cmd post url "$PRODUCT_ID")"
echo "PRODUCT_URL=${PRODUCT_URL}"
HTML_UNP="$(curl -fsSL -H "Cache-Control: no-cache" -H "Pragma: no-cache" "${PRODUCT_URL}?t=$(date +%s)")"
if echo "$HTML_UNP" | grep -q 'single_add_to_cart_button'; then
  echo "FAIL: single_add_to_cart_button present while unpurchasable"
  exit 1
else
  echo "OK: single_add_to_cart_button missing while unpurchasable"
fi
echo "$HTML_UNP" | grep -Eio "unpurchasable|sorry|not purchasable|unavailable" | head -n 5 || true

log "Immediate action: make PURCHASABLE now (test category only)"
wp_cmd eval 'spp_make_products_purchasable_or_unpurchasable(true, array('"${TEST_CAT_ID}"')); echo "ran-purchasable\n";'
wp_cmd post meta get "$PRODUCT_ID" _spp_purchasable_status || true

log "Curl content check again after purchasable"
HTML_PUR="$(curl -fsSL -H "Cache-Control: no-cache" -H "Pragma: no-cache" "${PRODUCT_URL}?t=$(date +%s)")"
if echo "$HTML_PUR" | grep -q 'single_add_to_cart_button'; then
  echo "OK: single_add_to_cart_button present while purchasable"
else
  echo "FAIL: single_add_to_cart_button missing while purchasable"
  exit 1
fi
echo "$HTML_PUR" | grep -Eio "single_add_to_cart_button|add-to-cart" | head -n 5 || true

log "Scheduling test: set a short future window (still test category only)"
wp_cmd eval '
$tz = wp_timezone();
$now_ts = current_time("timestamp");
$now = (new DateTimeImmutable("@".$now_ts))->setTimezone($tz);
$now_str = wp_date("Y-m-d H:i:s", $now_ts);
$start = $now->modify("+'${START_OFFSET_MINUTES}' minutes");
$end   = $now->modify("+'${END_OFFSET_MINUTES}' minutes");
$old = get_option("spp_settings", array());
$new = array(
  "spp_start_datetime" => $start->format("Y-m-d\TH:i"),
  "spp_end_datetime"   => $end->format("Y-m-d\TH:i"),
  "spp_categories"     => array('"${TEST_CAT_ID}"'),
  "spp_enable_logging" => '"${LOGGING_ENABLED}"',
);
update_option("spp_settings", $new);
do_action("update_option_spp_settings", $old, $new);
echo "wp_now=" . $now_str . "\n";
echo "start=" . $start->format("Y-m-d H:i:s") . "\n";
echo "end=" . $end->format("Y-m-d H:i:s") . "\n";
'

log "Scheduled events snapshot"
wp_cmd cron event list --fields=hook,next_run,next_run_gmt,recurrence | grep spp_make_products || true

log "Note: run this to execute due events on demand:"
if [[ -n "$WP_PATH" ]]; then
  echo "  ${WP} --path=${WP_PATH} cron event run --due-now"
else
  echo "  ${WP} cron event run --due-now"
fi

log "Running due cron events now and checking backend truth"
wp_cmd cron event run --due-now || true
wp_cmd eval '
$p = wc_get_product('"${PRODUCT_ID}"');
echo ($p && $p->is_purchasable()) ? "purchasable\n" : "unpurchasable\n";
'

log "Cleanup note"
if [[ "$CLEANUP" == "1" ]]; then
  echo "  Original settings and categories will be restored on exit."
else
  echo "  Cleanup disabled. Re-save prior settings in the plugin UI when done."
fi
