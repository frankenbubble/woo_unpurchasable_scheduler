#!/bin/bash
# Runs inside the "web" container. Installs WordPress, WooCommerce, LiteSpeed Cache
# and the plugin under test, then creates fixture categories and products.
set -euo pipefail

DOCROOT=/var/www/vhosts/localhost/html
WP="wp --allow-root --path=$DOCROOT"
export PATH=/usr/local/lsws/lsphp83/bin:$PATH

mkdir -p "$DOCROOT"
cd "$DOCROOT"

if ! $WP core is-installed 2>/dev/null; then
  rm -rf "$DOCROOT"/*
  $WP core download --quiet
  $WP config create --dbname=wp --dbuser=wp --dbpass=wp --dbhost=db --skip-check --quiet
  $WP config set WP_DEBUG true --raw
  $WP config set WP_DEBUG_LOG true --raw
  $WP config set WP_DEBUG_DISPLAY false --raw
  $WP core install --url=http://localhost --title=WooWindowTest --admin_user=admin \
    --admin_password=admin --admin_email=admin@example.com --skip-email --quiet
  $WP rewrite structure '/%postname%/' --quiet
  $WP option update timezone_string 'America/New_York' --quiet
  $WP plugin install woocommerce litespeed-cache --activate --quiet
  $WP plugin install redis-cache --quiet || true
  $WP wc --user=admin tool run install_pages >/dev/null 2>&1 || true
fi

# Always sync the plugin under test from the mounted source.
rm -rf "$DOCROOT/wp-content/plugins/woo_unpurchasable_scheduler"
cp -r /plugin-src "$DOCROOT/wp-content/plugins/woo_unpurchasable_scheduler"
$WP plugin activate woo_unpurchasable_scheduler --quiet

# LSCache page cache on (OLS module is enabled in the image).
$WP option update woocommerce_coming_soon no --quiet
$WP option update woocommerce_store_pages_only no --quiet
$WP litespeed-option set cache true >/dev/null 2>&1 || true
$WP litespeed-option set cache-priv true >/dev/null 2>&1 || true

# Object cache backend via LiteSpeed Object Cache: none | redis | memcached
OBJECT_CACHE="${1:-none}"
case "$OBJECT_CACHE" in
  redis)     $WP litespeed-option set object-kind 1 >/dev/null 2>&1
             $WP litespeed-option set object-host redis >/dev/null 2>&1
             $WP litespeed-option set object-port 6379 >/dev/null 2>&1
             $WP litespeed-option set object true >/dev/null 2>&1 ;;
  memcached) $WP litespeed-option set object-kind 0 >/dev/null 2>&1
             $WP litespeed-option set object-host memcached >/dev/null 2>&1
             $WP litespeed-option set object-port 11211 >/dev/null 2>&1
             $WP litespeed-option set object true >/dev/null 2>&1 ;;
  none)      $WP litespeed-option set object false >/dev/null 2>&1
             rm -f "$DOCROOT/wp-content/object-cache.php" ;;
  *) echo "unknown object cache: $OBJECT_CACHE" >&2; exit 1 ;;
esac
$WP cache flush >/dev/null 2>&1 || true
echo "object-cache=$OBJECT_CACHE ext=$($WP eval 'echo wp_using_ext_object_cache() ? get_class($GLOBALS["wp_object_cache"])."/".(defined("LSCWP_OBJECT_CACHE")?"lscwp":"") : "no";' 2>/dev/null)"

cat > "$DOCROOT/wp-cli.yml" <<'YML'
apache_modules:
  - mod_rewrite
YML
$WP rewrite flush --hard --quiet

# Docroot must be owned by the PHP user (setUIDMode 2).
chown -R nobody:nogroup "$DOCROOT"
/usr/local/lsws/bin/lswsctrl restart >/dev/null
echo "setup-complete"
