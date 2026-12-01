<?php
/**
 * WooWindow integration tests. Each function named test_* is one test.
 * Each test asserts the behaviour a store owner would expect; a failure is a bug.
 */

/* ================================================================== */
/* Scheduling from the settings form                                   */
/* ================================================================== */

/** The very first save on a fresh install must schedule the window. */
function test_first_ever_save_schedules_events() {
    $fx = ww_fixtures();
    ww_assert( false === get_option( 'spp_settings' ), 'precondition: option absent' );
    $start = time() + 3600;
    $end   = time() + 7200;
    ww_save_settings( $start, $end, array( $fx['cat_a'] ) );

    ww_assert( (bool) wp_next_scheduled( 'spp_make_products_purchasable' ), 'start event scheduled after first save' );
    ww_assert( (bool) wp_next_scheduled( 'spp_make_products_unpurchasable' ), 'end event scheduled after first save' );
}

function test_future_window_schedules_both_events() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) ); // existing option
    $start = time() + 3600;
    $end   = time() + 7200;
    ww_save_settings( $start, $end, array( $fx['cat_a'] ) );

    $n_start = wp_next_scheduled( 'spp_make_products_purchasable' );
    $n_end   = wp_next_scheduled( 'spp_make_products_unpurchasable' );
    ww_assert( (bool) $n_start, 'start event scheduled' );
    ww_assert( (bool) $n_end, 'end event scheduled' );
    // Admin form has minute precision; events should fire exactly on the minute.
    ww_assert_same( 0, $n_start % 60, 'start event is on an exact minute boundary' );
    ww_assert_same( 0, $n_end % 60, 'end event is on an exact minute boundary' );
    ww_assert_same( (int) ( floor( $start / 60 ) * 60 ), (int) $n_start, 'start timestamp matches entered local time' );
}

function test_window_in_site_timezone() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_a'] ) );
    ww_save_settings( '2031-07-04T09:30', '2031-07-04T17:00', array( $fx['cat_a'] ) );
    $expected = ( new DateTime( '2031-07-04 09:30:00', new DateTimeZone( 'America/New_York' ) ) )->getTimestamp();
    ww_assert_same( $expected, (int) wp_next_scheduled( 'spp_make_products_purchasable' ), 'start interpreted in site timezone' );
}

function test_window_spanning_now_applies_purchasable_and_schedules_end() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_a'] ) );
    ww_save_settings( time() - 3600, time() + 3600, array( $fx['cat_a'] ) );

    ww_assert_same( 'yes', ww_meta( $fx['simple_a'] ), 'meta set to yes immediately' );
    ww_assert( ww_purchasable( $fx['simple_a'] ), 'product purchasable inside window' );
    ww_assert( ! wp_next_scheduled( 'spp_make_products_purchasable' ), 'no start event when already inside window' );
    ww_assert( (bool) wp_next_scheduled( 'spp_make_products_unpurchasable' ), 'end event scheduled' );
}

function test_window_in_past_applies_unpurchasable() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_a'] ) );
    ww_save_settings( time() - 7200, time() - 3600, array( $fx['cat_a'] ) );

    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'simple product unpurchasable after window' );
    ww_assert( ! ww_purchasable( $fx['simple_child'] ), 'child-category product unpurchasable after window' );
    ww_assert( ww_purchasable( $fx['simple_other'] ), 'out-of-scope product untouched' );
    ww_assert( ! wp_next_scheduled( 'spp_make_products_purchasable' ), 'no start event' );
    ww_assert( ! wp_next_scheduled( 'spp_make_products_unpurchasable' ), 'no end event' );
}

function test_invalid_dates_rejected_and_previous_kept() {
    $fx    = ww_fixtures();
    $start = time() + 3600;
    $end   = time() + 7200;
    ww_save_settings( $start, $end, array( $fx['cat_a'] ) );
    ww_save_settings( $end, $start, array( $fx['cat_a'] ) ); // reversed
    $opt = get_option( 'spp_settings' );
    ww_assert_same( ww_local( $start ), $opt['spp_start_datetime'], 'reversed window rejected, old start kept' );
    ww_save_settings( 'garbage', 'nonsense', array( $fx['cat_a'] ) );
    $opt = get_option( 'spp_settings' );
    ww_assert_same( ww_local( $end ), $opt['spp_end_datetime'], 'garbage rejected, old end kept' );
}

function test_resave_same_settings_keeps_single_events() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    $start = time() + 3600;
    $end   = time() + 7200;
    ww_save_settings( $start, $end, array( $fx['cat_a'] ) );
    ww_save_settings( $start, $end, array( $fx['cat_a'] ) );
    ww_save_settings( $start, $end, array( $fx['cat_a'], $fx['cat_b'] ) );

    $count = 0;
    foreach ( _get_cron_array() as $hooks ) {
        foreach ( array( 'spp_make_products_purchasable', 'spp_make_products_unpurchasable' ) as $h ) {
            $count += isset( $hooks[ $h ] ) ? count( $hooks[ $h ] ) : 0;
        }
    }
    ww_assert_same( 2, $count, 'exactly two scheduled events' );
}

/** Moving the window to a new future range replaces the old events. */
function test_changing_window_replaces_events() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_a'] ) );
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ) );
    ww_save_settings( time() + 86400, time() + 90000, array( $fx['cat_a'] ) );
    $n = wp_next_scheduled( 'spp_make_products_purchasable' );
    ww_assert( $n > time() + 80000, 'start event moved to new time' );
}

/* ================================================================== */
/* Cron events actually firing                                         */
/* ================================================================== */

function test_start_event_via_wp_cron_http_makes_purchasable() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ) );
    update_post_meta( $fx['simple_a'], '_spp_purchasable_status', 'no' );

    ww_assert( (bool) wp_next_scheduled( 'spp_make_products_purchasable' ), 'start event exists' );
    ww_advance_past( wp_next_scheduled( 'spp_make_products_purchasable' ) );
    ww_run_cron_http();

    ww_assert( ! wp_next_scheduled( 'spp_make_products_purchasable' ), 'start event consumed' );
    ww_assert( ww_purchasable( $fx['simple_a'] ), 'simple product purchasable after start event' );
    ww_assert( ww_purchasable( $fx['variation_a'] ), 'variation purchasable after start event' );
    $last = get_option( 'spp_last_run' );
    ww_assert_same( 'scheduled', $last['context'] ?? null, 'last run recorded as scheduled' );
}

function test_end_event_via_wp_cron_http_makes_unpurchasable() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 3600, time() + 3600, array( $fx['cat_a'] ) );
    ww_assert( (bool) wp_next_scheduled( 'spp_make_products_unpurchasable' ), 'end event exists' );
    ww_advance_past( wp_next_scheduled( 'spp_make_products_unpurchasable' ) );
    ww_run_cron_http();

    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'simple product unpurchasable after end' );
    ww_assert( ! ww_purchasable( $fx['simple_child'] ), 'child-category product unpurchasable after end' );
    ww_assert( ! ww_purchasable( $fx['variation_a'] ), 'variation unpurchasable after end' );
    ww_assert( ww_purchasable( $fx['simple_b'] ), 'cat B untouched' );
    ww_assert( ww_purchasable( $fx['simple_other'] ), 'other category untouched' );
}

function test_end_event_via_wp_cli_cron_makes_unpurchasable() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 3600, time() + 3600, array( $fx['cat_a'] ) );
    ww_advance_past( wp_next_scheduled( 'spp_make_products_unpurchasable' ) );
    $out = ww_run_cron_cli();
    // Either the event itself or the init-time catch-up may apply the change first.
    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'unpurchasable after CLI cron: ' . trim( $out ) );
    ww_assert( ! wp_next_scheduled( 'spp_make_products_unpurchasable' ), 'end event no longer pending' );
}

/** Both events overdue (site had no traffic through the whole window): end state must win. */
function test_both_events_overdue_end_state_wins() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ) );
    // The site had no traffic during the whole window: both events overdue.
    ww_advance_past( wp_next_scheduled( 'spp_make_products_unpurchasable' ) );
    ww_run_cron_http();
    ww_assert( ! wp_next_scheduled( 'spp_make_products_purchasable' ), 'start event consumed' );
    ww_assert( ! wp_next_scheduled( 'spp_make_products_unpurchasable' ), 'end event consumed' );
    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'end state applied after both overdue events' );
}

/* ================================================================== */
/* Scope changes / products changing category                          */
/* ================================================================== */

/** After the window has ended, a product newly put in a scoped category must not be buyable. */
function test_product_added_to_category_after_window_end_is_unpurchasable() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 7200, time() - 3600, array( $fx['cat_a'] ) );
    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'precondition: window closed' );

    wp_set_object_terms( $fx['late_product'], array( $fx['cat_a'] ), 'product_cat' );
    ww_assert( ! ww_purchasable( $fx['late_product'] ), 'product added to closed category is unpurchasable' );
}

/** A draft in a closed category that gets published later must not be buyable. */
function test_draft_published_after_window_end_is_unpurchasable() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 7200, time() - 3600, array( $fx['cat_a'] ) );
    wp_update_post( array( 'ID' => $fx['draft_a'], 'post_status' => 'publish' ) );
    ww_assert( ! ww_purchasable( $fx['draft_a'] ), 'newly published product in closed category is unpurchasable' );
}

/**
 * Product list caching: product moved into a scoped category shortly before the
 * end event must still be switched off by the event. Fails when the product-ID
 * cache lives in an external object cache (Redis/Memcached) because the
 * invalidation only deletes rows from wp_options.
 */
function test_product_list_cache_invalidated_when_category_changes() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 3600, time() + 3600, array( $fx['cat_a'] ) );
    // Warm the cache (as the admin page / start event would).
    $before = spp_get_products_by_categories( array( $fx['cat_a'] ) );
    ww_assert( ! in_array( $fx['late_product'], $before, true ), 'precondition: late product not in scope' );

    wp_set_object_terms( $fx['late_product'], array( $fx['cat_a'] ), 'product_cat' );
    $after = spp_get_products_by_categories( array( $fx['cat_a'] ) );
    ww_assert( in_array( $fx['late_product'], array_map( 'intval', $after ), true ), 'product list refreshed after category change (ext object cache: ' . ( wp_using_ext_object_cache() ? 'yes' : 'no' ) . ')' );

    ww_advance_past( wp_next_scheduled( 'spp_make_products_unpurchasable' ) );
    ww_run_cron_http();
    ww_assert( ! ww_purchasable( $fx['late_product'] ), 'late-added product switched off by end event' );
}

/**
 * Two requests racing on the product-list cache. Request A holds the current
 * generation in memory; request B invalidates and caches a list under the next
 * one; then A changes a product's categories and invalidates. A's invalidation
 * must not land on B's generation (the old "current + 1" did), or the list
 * cached by B, which lacks A's change, survives.
 */
function test_product_list_cache_concurrent_invalidation() {
    global $wpdb;
    $fx   = ww_fixtures();
    $cats = array( $fx['cat_a'] );
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() + 3600, time() + 7200, $cats );

    // Request A: has read the generation (kept in its in-memory cache).
    $gen_a = (string) get_option( 'spp_products_cache_gen', '0' );
    $stale = spp_get_products_by_categories( $cats );
    ww_assert( ! in_array( $fx['late_product'], $stale, true ), 'precondition: late product not in scope' );

    // Request B (another process): bumps the generation the old way and caches
    // the current list under it. Only the DB and the shared cache change, not A's memory.
    $gen_b = (string) ( (int) $gen_a + 1 );
    $wpdb->update( $wpdb->options, array( 'option_value' => $gen_b ), array( 'option_name' => 'spp_products_cache_gen' ) );
    sort( $cats, SORT_NUMERIC );
    set_transient( 'spp_products_' . $gen_b . '_' . md5( implode( '_', $cats ) ), $stale, DAY_IN_SECONDS );

    // Request A: moves a product into the scope and invalidates.
    wp_set_object_terms( $fx['late_product'], array( $fx['cat_a'] ), 'product_cat' );
    spp_flush_products_cache_if_dirty();
    ww_assert( (string) get_option( 'spp_products_cache_gen' ) !== $gen_b, 'invalidation did not reuse a generation another request already used' );
    $after = spp_get_products_by_categories( $cats );
    ww_assert( in_array( $fx['late_product'], $after, true ), 'fresh lookup includes the newly scoped product' );
}

/** Adding a category to the scope while inside the window applies the window state to it. */
function test_adding_category_after_window_end_applies_closed_state() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    $start = time() - 7200;
    $end   = time() - 3600;
    ww_save_settings( $start, $end, array( $fx['cat_a'] ) );
    // Window closed. Now add cat B to the scope without touching the dates.
    ww_save_settings( $start, $end, array( $fx['cat_a'], $fx['cat_b'] ) );
    ww_assert( ! ww_purchasable( $fx['simple_b'] ), 'newly scoped category gets the closed-window state' );
}

function test_removing_category_clears_its_state() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    $start = time() - 7200;
    $end   = time() - 3600;
    ww_save_settings( $start, $end, array( $fx['cat_a'], $fx['cat_b'] ) );
    ww_assert( ! ww_purchasable( $fx['simple_b'] ), 'precondition: B closed' );
    ww_save_settings( $start, $end, array( $fx['cat_a'] ) );
    ww_assert( ww_purchasable( $fx['simple_b'] ), 'B purchasable again once removed from scope' );
    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'A still closed' );
}

/* ================================================================== */
/* Reliability: missed cron, deactivate/reactivate                     */
/* ================================================================== */

/**
 * On LiteSpeed every anonymous page view served from cache bypasses PHP, so
 * WP-Cron is never spawned. If the end event is missed, the products should
 * still be unpurchasable once the window has ended.
 */
function test_state_correct_when_end_event_never_fires() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 3600, time() + 3600, array( $fx['cat_a'] ) );
    // Clock passes the end, but cron never runs (all traffic served from page cache).
    ww_advance_past( wp_next_scheduled( 'spp_make_products_unpurchasable' ) );

    // The next shopper request that reaches PHP (add-to-cart is never page-cached)
    // must be refused, and must bring the stored state up to date.
    $code = ww_store_api_add_to_cart( $fx['simple_a'] );
    ww_assert( $code >= 400, 'add-to-cart refused after window end although the end event was missed (HTTP ' . $code . ')' );
    ww_assert_same( 'no', ww_meta( $fx['simple_a'] ), 'missed end state caught up by the request' );
    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'product unpurchasable' );
}

function test_reactivation_restores_schedule() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ) );
    spp_plugin_deactivate();
    ww_assert( ! wp_next_scheduled( 'spp_make_products_unpurchasable' ), 'deactivate clears events' );
    spp_plugin_activate();
    ww_assert( (bool) wp_next_scheduled( 'spp_make_products_purchasable' ), 'reactivate restores start event' );
    ww_assert( (bool) wp_next_scheduled( 'spp_make_products_unpurchasable' ), 'reactivate restores end event' );
}

/* ================================================================== */
/* Immediate actions                                                   */
/* ================================================================== */

function test_manual_action_selected_categories() {
    $fx = ww_fixtures();
    ww_submit_manual_action( false, array( $fx['cat_b'] ) );
    ww_assert( ! ww_purchasable( $fx['simple_b'] ), 'B unpurchasable' );
    ww_assert( ww_purchasable( $fx['simple_a'] ), 'A untouched' );
    ww_submit_manual_action( true, array( $fx['cat_b'] ) );
    ww_assert( ww_purchasable( $fx['simple_b'] ), 'B purchasable again' );
}

function test_manual_action_all_categories() {
    $fx = ww_fixtures();
    ww_submit_manual_action( false, array(), true );
    foreach ( array( 'simple_a', 'simple_b', 'simple_other', 'simple_child', 'variation_a' ) as $k ) {
        ww_assert( ! ww_purchasable( $fx[ $k ] ), "$k unpurchasable after all-categories action" );
    }
}

function test_manual_action_falls_back_to_saved_categories() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_submit_manual_action( false, array() );
    ww_assert( ! ww_purchasable( $fx['simple_b'] ), 'saved category used when none ticked' );
    ww_assert( ww_purchasable( $fx['simple_a'] ), 'A untouched' );
}

/* ================================================================== */
/* Frontend: LiteSpeed page cache + Store API                          */
/* ================================================================== */

function ww_frontend_case( $runner ) {
    $fx  = ww_fixtures();
    $url = get_permalink( $fx['simple_a'] );
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 3600, time() + 3600, array( $fx['cat_a'] ) );

    $r = ww_prime_page_cache( $url );
    ww_assert( ww_page_has_add_to_cart( $r['body'] ), 'cached page shows add-to-cart while inside window' );
    $cat_url = get_term_link( $fx['cat_a'], 'product_cat' );
    $rc      = ww_prime_page_cache( $cat_url );
    ww_assert( ww_loop_has_add_to_cart( $rc['body'], $fx['simple_a'] ), 'cached category page shows add-to-cart link while inside window' );

    ww_advance_past( wp_next_scheduled( 'spp_make_products_unpurchasable' ) );
    $runner();

    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'backend: unpurchasable' );
    $r2 = ww_http_get( $url );
    ww_assert( ! ww_page_has_add_to_cart( $r2['body'] ), 'product page purged: no add-to-cart after end (x-litespeed-cache=' . $r2['cache'] . ')' );
    $rc2 = ww_http_get( $cat_url );
    ww_assert( ! ww_loop_has_add_to_cart( $rc2['body'], $fx['simple_a'] ), 'category page purged: no add-to-cart link after end (x-litespeed-cache=' . $rc2['cache'] . ')' );
}

function test_frontend_cache_purged_when_cron_runs_via_http() {
    ww_frontend_case( 'ww_run_cron_http' );
}

function test_frontend_cache_purged_when_cron_runs_via_wp_cli() {
    ww_frontend_case( 'ww_run_cron_cli' );
}

function test_store_api_rejects_unpurchasable() {
    $fx = ww_fixtures();
    ww_submit_manual_action( false, array( $fx['cat_a'] ) );
    $code = ww_store_api_add_to_cart( $fx['simple_a'] );
    ww_assert( $code >= 400, 'Store API add-to-cart rejected (HTTP ' . $code . ')' );
    ww_submit_manual_action( true, array( $fx['cat_a'] ) );
    $code = ww_store_api_add_to_cart( $fx['simple_a'] );
    ww_assert( 201 === $code || 200 === $code, 'Store API add-to-cart allowed when purchasable (HTTP ' . $code . ')' );
}

function test_store_api_rejects_unpurchasable_variation() {
    $fx = ww_fixtures();
    ww_submit_manual_action( false, array( $fx['cat_a'] ) );
    $code = ww_store_api_add_to_cart( $fx['variation_a'] );
    ww_assert( $code >= 400, 'Store API rejects variation of closed product (HTTP ' . $code . ')' );
}

/* ================================================================== */
/* Admin status snapshot                                               */
/* ================================================================== */

function test_snapshot_reports_window_and_counts() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 3600, time() + 3600, array( $fx['cat_a'] ) );
    $s = spp_get_schedule_snapshot();
    ww_assert( $s['inside_window'], 'snapshot inside window' );
    ww_assert_same( 0, $s['state_counts']['unset'], 'no unset products in scope' );
    ww_assert_same( $s['state_counts']['total'], $s['state_counts']['purchasable'], 'all in-scope products purchasable' );
}

/** Admin settings page renders without PHP errors/warnings. */
function test_admin_page_renders() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ) );
    wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
    set_current_screen( 'settings_page_scheduled-purchasable' );
    spp_settings_init();
    $errors = array();
    set_error_handler( function ( $no, $str, $file, $line ) use ( &$errors ) {
        if ( false !== strpos( $file, 'woo_unpurchasable_scheduler' ) ) {
            $errors[] = "$str @ $file:$line";
        }
        return true;
    } );
    ob_start();
    spp_options_page();
    $html = ob_get_clean();
    restore_error_handler();
    ww_assert( empty( $errors ), 'no PHP notices from plugin: ' . implode( '; ', $errors ) );
    ww_assert( false !== strpos( $html, 'Schedule Status' ), 'status section rendered' );
}

/* ================================================================== */
/* Option: keep products unpurchasable before the window starts        */
/* ================================================================== */

function ww_opts( $enforce_before, $close_late = true ) {
    $o = array();
    if ( $enforce_before ) { $o['spp_enforce_before_window'] = '1'; }
    if ( $close_late ) { $o['spp_close_late_products'] = '1'; }
    return $o;
}

/** Default (unticked): a future window leaves products as they are. */
function test_before_window_default_leaves_products_alone() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ) );
    ww_assert( ww_purchasable( $fx['simple_a'] ), 'purchasable before the window (enforcement off)' );
    ww_assert_same( '', ww_meta( $fx['simple_a'] ), 'no state written' );
}

/** Ticked: closed now, opens at start, closes at end. */
function test_before_window_enforced_full_cycle() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ), 0, ww_opts( true ) );
    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'closed before the window' );
    ww_assert( ! ww_purchasable( $fx['variation_a'] ), 'variation closed before the window' );
    ww_assert( ww_purchasable( $fx['simple_b'] ), 'other category untouched' );

    ww_advance_past( wp_next_scheduled( 'spp_make_products_purchasable' ) );
    ww_run_cron_http();
    ww_assert( ww_purchasable( $fx['simple_a'] ), 'open after start event' );

    ww_advance_past( wp_next_scheduled( 'spp_make_products_unpurchasable' ) );
    ww_run_cron_http();
    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'closed after end event' );
}

/** Ticked: a product moved into the category before the start is closed too. */
function test_before_window_enforced_covers_late_added_product() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ), 0, ww_opts( true ) );
    wp_set_object_terms( $fx['late_product'], array( $fx['cat_a'] ), 'product_cat' );
    ww_assert( ! ww_purchasable( $fx['late_product'] ), 'late-added product closed before the window' );
}

/** Ticking the box later (same dates) closes products immediately; unticking releases them. */
function test_before_window_toggle_takes_effect_immediately() {
    $fx    = ww_fixtures();
    $start = time() + 3600;
    $end   = time() + 7200;
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( $start, $end, array( $fx['cat_a'] ) );
    ww_assert( ww_purchasable( $fx['simple_a'] ), 'precondition: open' );

    ww_save_settings( $start, $end, array( $fx['cat_a'] ), 0, ww_opts( true ) );
    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'ticking closes immediately' );

    ww_save_settings( $start, $end, array( $fx['cat_a'] ), 0, ww_opts( false ) );
    ww_assert( ww_purchasable( $fx['simple_a'] ), 'unticking releases immediately' );
    ww_assert( (bool) wp_next_scheduled( 'spp_make_products_purchasable' ), 'start event still scheduled' );
}

/** Ticked + missed start event: the next shopper request opens the window. */
function test_before_window_enforced_missed_start_caught_up() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ), 0, ww_opts( true ) );
    ww_advance_past( wp_next_scheduled( 'spp_make_products_purchasable' ) );
    $code = ww_store_api_add_to_cart( $fx['simple_a'] );
    ww_assert( 201 === $code || 200 === $code, 'add-to-cart allowed once the window has started, without cron (HTTP ' . $code . ')' );
    ww_assert_same( 'yes', ww_meta( $fx['simple_a'] ), 'start state caught up' );
}

/* ================================================================== */
/* Option: close products added after the window has ended             */
/* ================================================================== */

function test_close_late_products_can_be_turned_off() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 7200, time() - 3600, array( $fx['cat_a'] ), 0, ww_opts( false, false ) );
    ww_assert( ! ww_purchasable( $fx['simple_a'] ), 'existing product closed by the window' );
    wp_set_object_terms( $fx['late_product'], array( $fx['cat_a'] ), 'product_cat' );
    ww_assert( ww_purchasable( $fx['late_product'] ), 'late-added product stays purchasable when the option is off' );
}

/**
 * Unticking "close late products" after the end opens late-added products (no
 * explicit status) at render time. Their cached pages must be purged, or
 * LSCache keeps serving them without Add to cart. The reverse must purge too.
 */
function test_close_late_toggle_purges_cached_pages() {
    $fx    = ww_fixtures();
    $start = time() - 7200;
    $end   = time() - 3600;
    $cats  = array( $fx['cat_a'] );
    $url   = get_permalink( $fx['late_product'] );
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( $start, $end, $cats, 0, ww_opts( false, true ) );
    wp_set_object_terms( $fx['late_product'], $cats, 'product_cat' );
    ww_assert_same( '', ww_meta( $fx['late_product'] ), 'precondition: late product has no explicit status' );
    \LiteSpeed\Core::kick_purge_queue();

    $r = ww_prime_page_cache( $url );
    ww_assert( ! ww_page_has_add_to_cart( $r['body'] ), 'precondition: cached page closed' );

    ww_save_settings( $start, $end, $cats, 0, ww_opts( false, false ) );
    \LiteSpeed\Core::kick_purge_queue(); // end of the admin request
    ww_assert( ww_purchasable( $fx['late_product'] ), 'backend: open once the option is off' );
    $r = ww_http_get( $url );
    ww_assert( ww_page_has_add_to_cart( $r['body'] ), 'page purged: Add to cart shown after unticking (x-litespeed-cache=' . $r['cache'] . ')' );
}

/** The reverse direction (own process: LSCache ignores repeat purge tags within one PHP process). */
function test_close_late_toggle_on_purges_cached_pages() {
    $fx    = ww_fixtures();
    $start = time() - 7200;
    $end   = time() - 3600;
    $cats  = array( $fx['cat_a'] );
    $url   = get_permalink( $fx['late_product'] );
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( $start, $end, $cats, 0, ww_opts( false, false ) );
    wp_set_object_terms( $fx['late_product'], $cats, 'product_cat' );
    \LiteSpeed\Core::kick_purge_queue();

    $r = ww_prime_page_cache( $url );
    ww_assert( ww_page_has_add_to_cart( $r['body'] ), 'precondition: cached page open' );

    ww_save_settings( $start, $end, $cats, 0, ww_opts( false, true ) );
    \LiteSpeed\Core::kick_purge_queue(); // end of the admin request
    ww_assert( ! ww_purchasable( $fx['late_product'] ), 'backend: closed once the option is on' );
    $r = ww_http_get( $url );
    ww_assert( ! ww_page_has_add_to_cart( $r['body'] ), 'page purged: closed after ticking (x-litespeed-cache=' . $r['cache'] . ')' );
}

/** Settings saved by v1.10 (no option key) keep the safe default: late products closed. */
function test_close_late_products_defaults_on_for_old_settings() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 7200, time() - 3600, array( $fx['cat_a'] ) );
    global $wpdb;
    $opt = get_option( 'spp_settings' );
    unset( $opt['spp_close_late_products'], $opt['spp_enforce_before_window'] );
    $wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $opt ) ), array( 'option_name' => 'spp_settings' ) );
    wp_cache_flush();
    spp_reset_settings_cache();
    wp_set_object_terms( $fx['late_product'], array( $fx['cat_a'] ), 'product_cat' );
    ww_assert( ! ww_purchasable( $fx['late_product'] ), 'late product closed with legacy settings' );
}

/** Manual "Make Purchasable Now" after the end is respected (not re-closed by catch-up). */
function test_manual_open_after_end_is_not_reverted() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 7200, time() - 3600, array( $fx['cat_a'] ) );
    ww_submit_manual_action( true, array( $fx['cat_a'] ) );
    $code = ww_store_api_add_to_cart( $fx['simple_a'] );
    ww_assert( 201 === $code || 200 === $code, 'manual reopen honoured by a fresh request (HTTP ' . $code . ')' );
    ww_assert_same( 'yes', ww_meta( $fx['simple_a'] ), 'meta still yes' );
}

/** The settings page shows both tick boxes with the right defaults. */
function test_admin_page_shows_enforcement_checkboxes() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ) );
    wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
    set_current_screen( 'settings_page_scheduled-purchasable' );
    spp_settings_init();
    ob_start();
    spp_options_page();
    $html = ob_get_clean();
    ww_assert( (bool) preg_match( '/id="spp_enforce_before_window"(?![^>]*checked)[^>]*>/', $html ), 'before-window box present and unticked' );
    ww_assert( (bool) preg_match( '/id="spp_close_late_products"[^>]*checked/', $html ), 'close-late box present and ticked' );
}

/* ================================================================== */
/* Security                                                            */
/* ================================================================== */

/** "Open" must never make a private / unpriced product buyable. */
function test_open_state_does_not_bypass_woocommerce_checks() {
    $fx = ww_fixtures();
    $private = new WC_Product_Simple();
    $private->set_name( 'ww-private' );
    $private->set_regular_price( '10' );
    $private->set_status( 'private' );
    $private->set_category_ids( array( $fx['cat_a'] ) );
    $private_id = $private->save();
    $noprice = new WC_Product_Simple();
    $noprice->set_name( 'ww-noprice' );
    $noprice->set_status( 'publish' );
    $noprice->set_category_ids( array( $fx['cat_a'] ) );
    $noprice_id = $noprice->save();
    try {
        ww_submit_manual_action( true, array( $fx['cat_a'] ) ); // admin: "Make Purchasable Now"
        wp_set_current_user( 0 );
        ww_assert_same( 'yes', ww_meta( $private_id ), 'private product marked open' );
        $code = ww_store_api_add_to_cart( $private_id );
        ww_assert( $code >= 400, 'anonymous cannot add a private product (HTTP ' . $code . ')' );
        $code = ww_store_api_add_to_cart( $noprice_id );
        ww_assert( $code >= 400, 'anonymous cannot add a product with no price (HTTP ' . $code . ')' );
        ww_assert( ! ww_purchasable( $fx['draft_a'] ), 'draft not purchasable for anonymous' );
    } finally {
        wp_delete_post( $private_id, true );
        wp_delete_post( $noprice_id, true );
    }
}

function test_rolled_over_dates_rejected() {
    $fx    = ww_fixtures();
    $start = time() + 3600;
    $end   = time() + 7200;
    ww_save_settings( $start, $end, array( $fx['cat_a'] ) );
    ww_save_settings( '2031-13-45T10:00', '2031-14-01T99:99', array( $fx['cat_a'] ) );
    $opt = get_option( 'spp_settings' );
    ww_assert_same( ww_local( $start ), $opt['spp_start_datetime'], 'impossible date rejected' );
}

/* ================================================================== */
/* Concurrency                                                         */
/* ================================================================== */

/** While another process holds the lock, a request must not run the catch-up job. */
function test_reconcile_skips_while_locked_then_runs() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 3600, time() + 3600, array( $fx['cat_a'] ) );
    ww_advance_past( wp_next_scheduled( 'spp_make_products_unpurchasable' ) );
    wp_clear_scheduled_hook( 'spp_make_products_unpurchasable' ); // only reconcile can fix it now

    ww_assert( spp_acquire_lock( 0 ), 'test process takes the lock' );
    ww_http_get( add_query_arg( 'wc-ajax', 'get_refreshed_fragments', home_url( '/' ) ) );
    ww_assert_same( 'yes', ww_meta( $fx['simple_a'] ), 'request skipped the job while locked' );
    spp_release_lock();

    ww_http_get( add_query_arg( 'wc-ajax', 'get_refreshed_fragments', home_url( '/' ) ) );
    ww_assert_same( 'no', ww_meta( $fx['simple_a'] ), 'next request applied the missed end state' );
}

/** Many simultaneous requests at the boundary: job runs exactly once. */
function test_reconcile_runs_once_under_concurrent_requests() {
    $fx  = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ) );
    ww_save_settings( time() - 3600, time() + 3600, array( $fx['cat_a'] ), 1 ); // logging on
    ww_advance_past( wp_next_scheduled( 'spp_make_products_unpurchasable' ) );
    wp_clear_scheduled_hook( 'spp_make_products_unpurchasable' ); // only reconcile can fix it now

    $url      = add_query_arg( 'wc-ajax', 'get_refreshed_fragments', home_url( '/' ) );
    $requests = array();
    for ( $i = 0; $i < 8; $i++ ) {
        $requests[] = array( 'url' => $url . '&n=' . $i, 'type' => 'GET' );
    }
    WpOrg\Requests\Requests::request_multiple( $requests, array( 'timeout' => 60 ) );

    ww_assert_same( 'no', ww_meta( $fx['simple_a'] ), 'state applied' );
    $runs = substr_count( ww_log_text(), 'Reconcile: window phase' );
    ww_assert_same( 1, $runs, 'catch-up job ran exactly once across 8 concurrent requests' );
}

/* ================================================================== */
/* Logging: never reachable from the web, cannot be filled             */
/* ================================================================== */

function test_logs_are_stored_in_db_not_files() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ), 1 );
    ww_assert( ww_log_count() > 0, 'log entries written' );
    $uploads = wp_upload_dir();
    ww_assert( ! is_dir( trailingslashit( $uploads['basedir'] ) . 'spp-logs' ), 'no log directory under uploads' );
    $found = glob( WP_CONTENT_DIR . '/{,*/,*/*/}*spp*.log', GLOB_BRACE );
    ww_assert( empty( $found ), 'no spp log files anywhere in wp-content: ' . implode( ', ', (array) $found ) );
}

function test_legacy_log_files_removed_on_upgrade() {
    $uploads = wp_upload_dir();
    $dir     = trailingslashit( $uploads['basedir'] ) . 'spp-logs';
    $url     = content_url( 'uploads/spp-logs/spp-legacy.log' );
    try {
        wp_mkdir_p( $dir );
        file_put_contents( $dir . '/spp-legacy.log', "secret line\n" );
        file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n" );
        // Note: OpenLiteSpeed ignores these .htaccess access rules and serves
        // the file (HTTP 200) - the reason logs no longer live in files.
        delete_option( 'spp_db_version' );
        spp_maybe_install();
        ww_assert( ! file_exists( $dir . '/spp-legacy.log' ), 'legacy log file deleted' );
        ww_assert( ! is_dir( $dir ), 'legacy log directory removed' );
        $r = ww_http_get( $url );
        ww_assert( false === strpos( $r['body'], 'secret line' ), 'legacy log URL no longer serves content (HTTP ' . $r['code'] . ')' );
    } finally {
        if ( is_dir( $dir ) ) {
            array_map( 'unlink', glob( $dir . '/{,.}*.*', GLOB_BRACE ) ?: array() );
            @rmdir( $dir );
        }
    }
}

function test_log_download_refused_for_anonymous_and_without_nonce() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ), 1 );
    $r = ww_http_get( admin_url( 'admin-post.php?action=spp_download_log' ) );
    ww_assert( false === strpos( $r['body'], 'Scheduled purchasable' ) && false === strpos( $r['body'], 'Parsed start' ), 'anonymous gets no log content (HTTP ' . $r['code'] . ')' );
    $r = ww_http_get( admin_url( 'admin-post.php?action=spp_download_log&_wpnonce=deadbeef' ) );
    ww_assert( false === strpos( $r['body'], 'Parsed start' ), 'forged nonce gets no log content' );
    $r = ww_http_get( admin_url( 'admin-post.php?action=spp_clear_log' ) );
    ww_assert( ww_log_count() > 0, 'anonymous cannot clear the log' );
}

function test_log_table_is_capped() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 3600, time() + 7200, array( $fx['cat_a'] ), 1 );
    for ( $i = 0; $i < SPP_LOG_MAX_ROWS + 1500; $i++ ) {
        spp_custom_log( 'flood ' . $i . ' ' . str_repeat( 'x', 5000 ) );
    }
    $count = ww_log_count();
    ww_assert( $count <= SPP_LOG_MAX_ROWS + 100, 'table capped (' . $count . ' rows)' );
    global $wpdb;
    $longest = (int) $wpdb->get_var( "SELECT MAX(LENGTH(message)) FROM {$wpdb->prefix}spp_log" );
    ww_assert( $longest <= 2000, 'messages truncated (' . $longest . ' bytes)' );
}

/** Anonymous traffic (incl. add-to-cart attempts) must not write log rows. */
function test_anonymous_traffic_does_not_grow_log() {
    $fx = ww_fixtures();
    ww_save_settings( time() + 86400 * 30, time() + 86400 * 31, array( $fx['cat_b'] ), 1 );
    ww_save_settings( time() - 7200, time() - 3600, array( $fx['cat_a'] ), 1 );  // closed, state applied
    $before = ww_log_count();
    $urls   = array();
    for ( $i = 0; $i < 10; $i++ ) {
        $urls[] = array( 'url' => add_query_arg( array( 'wc-ajax' => 'get_refreshed_fragments', 'r' => $i ), home_url( '/' ) ), 'type' => 'GET' );
        $urls[] = array( 'url' => add_query_arg( array( 'add-to-cart' => $fx['simple_a'], 'r' => $i ), home_url( '/' ) ), 'type' => 'GET' );
        $urls[] = array( 'url' => add_query_arg( array( 'add-to-cart' => 999999 + $i ), home_url( '/' ) ), 'type' => 'GET' );
    }
    WpOrg\Requests\Requests::request_multiple( $urls, array( 'timeout' => 60 ) );
    ww_store_api_add_to_cart( $fx['simple_a'] );
    ww_assert_same( $before, ww_log_count(), 'no log rows written by anonymous requests' );
}
