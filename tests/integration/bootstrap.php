<?php
/**
 * Minimal integration-test harness for WooWindow, executed inside a real
 * WordPress + WooCommerce + LiteSpeed install via `wp eval-file`.
 *
 * Every test runs in its own PHP process (see run.sh) so static/global caches
 * never leak between tests — the same way cron, admin and frontend requests
 * are separate processes in production.
 */

class WW_Assertion_Failed extends Exception {}

$GLOBALS['ww_assert_count'] = 0;

function ww_fail( $msg ) {
    throw new WW_Assertion_Failed( $msg );
}

function ww_assert( $cond, $msg ) {
    $GLOBALS['ww_assert_count']++;
    if ( ! $cond ) {
        ww_fail( $msg );
    }
}

function ww_assert_same( $expected, $actual, $msg ) {
    ww_assert( $expected === $actual, $msg . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')' );
}

/* ------------------------------------------------------------------ */
/* Fixtures                                                            */
/* ------------------------------------------------------------------ */

/**
 * Fixture layout (created once, reused):
 *   ww-a            -> simple ww-simple-a, variable ww-variable-a (2 variations), draft ww-draft-a
 *     ww-a-child    -> simple ww-simple-a-child
 *   ww-b            -> simple ww-simple-b
 *   ww-other        -> simple ww-simple-other (never in scope)
 *   ww-late         -> (empty; used for "product added later" tests)
 *   ww-late-product -> simple product with no category of ours
 */
function ww_fixtures() {
    static $fx = null;
    if ( null !== $fx ) {
        return $fx;
    }

    $cat = static function ( $slug, $parent = 0 ) {
        $t = get_term_by( 'slug', $slug, 'product_cat' );
        if ( $t ) {
            return (int) $t->term_id;
        }
        $r = wp_insert_term( $slug, 'product_cat', array( 'slug' => $slug, 'parent' => $parent ) );
        return (int) $r['term_id'];
    };

    $a      = $cat( 'ww-a' );
    $achild = $cat( 'ww-a-child', $a );
    $b      = $cat( 'ww-b' );
    $other  = $cat( 'ww-other' );
    $late   = $cat( 'ww-late' );

    $simple = static function ( $slug, $cats, $status = 'publish' ) {
        $existing = get_page_by_path( $slug, OBJECT, 'product' );
        if ( $existing ) {
            return (int) $existing->ID;
        }
        $p = new WC_Product_Simple();
        $p->set_name( $slug );
        $p->set_slug( $slug );
        $p->set_regular_price( '10' );
        $p->set_status( $status );
        $p->set_category_ids( $cats );
        return (int) $p->save();
    };

    $fx = array(
        'cat_a'        => $a,
        'cat_a_child'  => $achild,
        'cat_b'        => $b,
        'cat_other'    => $other,
        'cat_late'     => $late,
        'simple_a'     => $simple( 'ww-simple-a', array( $a ) ),
        'simple_child' => $simple( 'ww-simple-a-child', array( $achild ) ),
        'simple_b'     => $simple( 'ww-simple-b', array( $b ) ),
        'simple_other' => $simple( 'ww-simple-other', array( $other ) ),
        'draft_a'      => $simple( 'ww-draft-a', array( $a ), 'draft' ),
        'late_product' => $simple( 'ww-late-product', array( $other ) ),
    );

    $var = get_page_by_path( 'ww-variable-a', OBJECT, 'product' );
    if ( ! $var ) {
        $attr = new WC_Product_Attribute();
        $attr->set_name( 'Size' );
        $attr->set_options( array( 'S', 'L' ) );
        $attr->set_visible( true );
        $attr->set_variation( true );
        $p = new WC_Product_Variable();
        $p->set_name( 'ww-variable-a' );
        $p->set_slug( 'ww-variable-a' );
        $p->set_category_ids( array( $a ) );
        $p->set_attributes( array( $attr ) );
        $pid = $p->save();
        foreach ( array( 'S', 'L' ) as $size ) {
            $v = new WC_Product_Variation();
            $v->set_parent_id( $pid );
            $v->set_attributes( array( 'size' => $size ) );
            $v->set_regular_price( '20' );
            $v->save();
        }
        WC_Product_Variable::sync( $pid );
        $var_id = (int) $pid;
    } else {
        $var_id = (int) $var->ID;
    }
    $fx['variable_a'] = $var_id;
    $children         = wc_get_product( $var_id )->get_children();
    $fx['variation_a'] = (int) $children[0];

    return $fx;
}

/**
 * Put the site back to a known baseline: no plugin settings, no events,
 * no meta, fixtures in their original categories, all caches flushed.
 */
function ww_reset() {
    global $wpdb;
    $fx = ww_fixtures();

    wp_set_object_terms( $fx['late_product'], array( $fx['cat_other'] ), 'product_cat' );
    wp_update_post( array( 'ID' => $fx['draft_a'], 'post_status' => 'draft' ) );

    delete_option( 'spp_settings' );
    delete_option( 'spp_last_run' );
    foreach ( ww_spp_option_names() as $name ) {
        delete_option( $name );
    }
    wp_clear_scheduled_hook( 'spp_make_products_purchasable' );
    wp_clear_scheduled_hook( 'spp_make_products_unpurchasable' );
    foreach ( ww_extra_hooks() as $hook ) {
        wp_clear_scheduled_hook( $hook );
    }
    $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_spp_purchasable_status'" );
    if ( function_exists( 'spp_maybe_install' ) ) {
        spp_maybe_install();
        $wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}spp_log" );
    }
    if ( function_exists( 'spp_clear_product_transients' ) ) {
        spp_clear_product_transients();
    }
    wp_cache_flush();
    if ( function_exists( 'spp_reset_settings_cache' ) ) {
        spp_reset_settings_cache();
    }
    if ( function_exists( 'litespeed_purge_all' ) ) {
        do_action( 'litespeed_purge_all' );
    }
    do_action( 'litespeed_purge_all' );
    // From WP-CLI LSCache only queues the purge until shutdown; deliver it now
    // so the next test never sees a page cached by the previous one.
    if ( class_exists( '\\LiteSpeed\\Core' ) && method_exists( '\\LiteSpeed\\Core', 'kick_purge_queue' ) ) {
        \LiteSpeed\Core::kick_purge_queue();
    }
}

/** Extra option names / hooks the plugin may define (keeps reset future-proof). */
function ww_spp_option_names() {
    return array( 'spp_applied_state' );
}
function ww_log_count() {
    global $wpdb;
    return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}spp_log" );
}
function ww_log_text() {
    global $wpdb;
    return implode( "\n", $wpdb->get_col( "SELECT message FROM {$wpdb->prefix}spp_log ORDER BY id" ) );
}
function ww_extra_hooks() {
    return array( 'spp_reconcile' );
}

/* ------------------------------------------------------------------ */
/* Helpers that mimic real admin / cron / frontend behaviour           */
/* ------------------------------------------------------------------ */

/** Format a unix timestamp as the admin datetime-local value in the site timezone. */
function ww_local( $ts ) {
    return wp_date( 'Y-m-d\TH:i', $ts );
}

/**
 * Save settings the way the admin Settings API form does: through
 * register_setting()'s sanitize callback and update_option() — and nothing else.
 * (No manual do_action(): the old test script did that, which hid bugs.)
 */
function ww_save_settings( $start_ts, $end_ts, $cats, $logging = 0, $extra = array( 'spp_close_late_products' => '1' ) ) {
    if ( function_exists( 'spp_settings_init' ) ) {
        spp_settings_init(); // registers the sanitize callback like admin_init does.
    }
    $input = array(
        'spp_start_datetime' => null === $start_ts ? '' : ( is_string( $start_ts ) ? $start_ts : ww_local( $start_ts ) ),
        'spp_end_datetime'   => null === $end_ts ? '' : ( is_string( $end_ts ) ? $end_ts : ww_local( $end_ts ) ),
        'spp_categories'     => array_map( 'strval', $cats ),
    );
    if ( $logging ) {
        $input['spp_enable_logging'] = '1';
    }
    // Ticked checkboxes, as the browser would post them (default form state:
    // "close late products" ticked, "enforce before window" unticked).
    foreach ( $extra as $k => $v ) {
        $input[ $k ] = $v;
    }
    update_option( 'spp_settings', $input );
    spp_reset_settings_cache();
}

/** Fresh-from-DB purchasable check, like a new request would see. */
function ww_purchasable( $product_id ) {
    wp_cache_delete( $product_id, 'post_meta' );
    $product = wc_get_product( $product_id );
    return $product && $product->is_purchasable();
}

function ww_meta( $product_id ) {
    wp_cache_delete( $product_id, 'post_meta' );
    return get_post_meta( $product_id, '_spp_purchasable_status', true );
}

/**
 * Rewrite cron so our events become due now — simulates time passing to the
 * event's timestamp without changing the clock.
 */
function ww_make_due( $hook ) {
    $crons = _get_cron_array();
    $found = false;
    $new   = array();
    foreach ( $crons as $ts => $hooks ) {
        foreach ( $hooks as $h => $events ) {
            $target = ( $h === $hook ) ? time() - 5 : $ts;
            $found  = $found || ( $h === $hook );
            foreach ( $events as $key => $event ) {
                $new[ $target ][ $h ][ $key ] = $event;
            }
        }
    }
    ksort( $new );
    _set_cron_array( $new );
    return $found;
}

/**
 * Time travel: shift the saved window, the applied-state record and our cron
 * events back by whole minutes so that $target_ts lies in the past. This is
 * exactly what the site would look like if the clock had moved forward.
 * Done directly in the DB so no plugin hooks fire.
 */
function ww_advance_past( $target_ts ) {
    global $wpdb;
    $delta = (int) ( ceil( ( $target_ts - time() + 5 ) / 60 ) * 60 );
    if ( $delta <= 0 ) {
        return;
    }
    $shift = static function ( $local ) use ( $delta ) {
        $dt = DateTime::createFromFormat( '!Y-m-d\TH:i', $local, wp_timezone() );
        return wp_date( 'Y-m-d\TH:i', $dt->getTimestamp() - $delta );
    };
    $opt                       = get_option( 'spp_settings' );
    $opt['spp_start_datetime'] = $shift( $opt['spp_start_datetime'] );
    $opt['spp_end_datetime']   = $shift( $opt['spp_end_datetime'] );
    $wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $opt ) ), array( 'option_name' => 'spp_settings' ) );

    $applied = get_option( 'spp_applied_state' );
    if ( is_array( $applied ) && ! empty( $applied['window'] ) ) {
        list( $s, $e )      = array_map( 'intval', explode( '-', $applied['window'] ) );
        $applied['window'] = ( $s - $delta ) . '-' . ( $e - $delta );
        $wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $applied ) ), array( 'option_name' => 'spp_applied_state' ) );
    }
    wp_cache_flush();
    spp_reset_settings_cache();

    $new = array();
    foreach ( _get_cron_array() as $ts => $hooks ) {
        foreach ( $hooks as $h => $events ) {
            $t = ( 0 === strpos( $h, 'spp_' ) ) ? $ts - $delta : $ts;
            foreach ( $events as $key => $event ) {
                $new[ $t ][ $h ][ $key ] = $event;
            }
        }
    }
    ksort( $new );
    _set_cron_array( $new );
}

/**
 * Run due cron in a *separate web request* through wp-cron.php, exactly like
 * WordPress' spawn_cron() does on a real site.
 */
function ww_run_cron_http() {
    // Same lock handshake as spawn_cron().
    $key = sprintf( '%.22F', microtime( true ) );
    set_transient( 'doing_cron', $key );
    $r = wp_remote_post(
        site_url( 'wp-cron.php?doing_wp_cron=' . $key ),
        array( 'timeout' => 30, 'blocking' => true, 'sslverify' => false )
    );
    // wp-cron.php calls litespeed_finish_request() and keeps working after the
    // response is sent; wait until it releases the lock (deletes the transient).
    $deadline = microtime( true ) + 60;
    do {
        usleep( 200000 );
        wp_cache_flush_runtime_if_possible();
        wp_cache_delete( 'doing_cron', 'transient' );
        wp_cache_delete( '_transient_doing_cron', 'options' );
        $lock = get_transient( 'doing_cron' );
    } while ( $lock === $key && microtime( true ) < $deadline );
    usleep( 300000 );
    wp_cache_flush_runtime_if_possible();
    return $r;
}

/** Run due cron in a separate WP-CLI process (how system-cron setups work). */
function ww_run_cron_cli() {
    $out = shell_exec( 'cd ' . escapeshellarg( ABSPATH ) . ' && wp --allow-root cron event run --due-now 2>&1' );
    wp_cache_flush_runtime_if_possible();
    return (string) $out;
}

function wp_cache_flush_runtime_if_possible() {
    if ( function_exists( 'wp_cache_flush_runtime' ) ) {
        @wp_cache_flush_runtime();
    }
    // Drop in-process copies of the cron + settings options.
    wp_cache_delete( 'alloptions', 'options' );
    wp_cache_delete( 'cron', 'options' );
    wp_cache_delete( 'spp_settings', 'options' );
    if ( function_exists( 'spp_reset_settings_cache' ) ) {
        spp_reset_settings_cache();
    }
}

/** Anonymous frontend GET via the real LiteSpeed web server. */
function ww_http_get( $url ) {
    $r = wp_remote_get( $url, array( 'timeout' => 30, 'headers' => array( 'User-Agent' => 'ww-test' ) ) );
    if ( is_wp_error( $r ) ) {
        ww_fail( 'HTTP error for ' . $url . ': ' . $r->get_error_message() );
    }
    return array(
        'code'  => wp_remote_retrieve_response_code( $r ),
        'body'  => wp_remote_retrieve_body( $r ),
        'cache' => (string) wp_remote_retrieve_header( $r, 'x-litespeed-cache' ),
    );
}

/** Request a page until LSCache serves it from cache (so we test purge, not a cold miss). */
function ww_prime_page_cache( $url ) {
    for ( $i = 0; $i < 4; $i++ ) {
        $r = ww_http_get( $url );
        if ( 'hit' === $r['cache'] ) {
            return $r;
        }
    }
    ww_fail( 'Could not get an LSCache hit for ' . $url . ' (last header: ' . $r['cache'] . ')' );
}

function ww_page_has_add_to_cart( $html ) {
    return false !== strpos( $html, 'single_add_to_cart_button' );
}

/** Loop (shop/category archive) add-to-cart link for a given product id. */
function ww_loop_has_add_to_cart( $html, $product_id ) {
    return (bool) preg_match( '/add_to_cart_button[^>]*data-product_id="' . (int) $product_id . '"|data-product_id="' . (int) $product_id . '"[^>]*add_to_cart_button/', $html )
        || (bool) preg_match( '/\?add-to-cart=' . (int) $product_id . '\b/', $html );
}

/** Simulate an admin submitting the Immediate Actions form. */
function ww_submit_manual_action( $purchasable, $categories = array(), $all = false ) {
    $admin = get_user_by( 'login', 'admin' );
    wp_set_current_user( $admin->ID );
    $_POST = $_REQUEST = array();
    $_POST['spp_manual_action_nonce']         = wp_create_nonce( 'spp_manual_action' );
    $_POST['spp_manual_categories_submitted'] = '1';
    $_POST[ $purchasable ? 'spp_make_purchasable_now' : 'spp_make_unpurchasable_now' ] = '1';
    if ( $all ) {
        $_POST['spp_manual_all_categories'] = '1';
    }
    if ( $categories ) {
        $_POST['spp_manual_categories'] = array_map( 'strval', $categories );
    }
    $_REQUEST                 = $_POST;
    $_SERVER['HTTP_REFERER'] = admin_url( 'options-general.php?page=scheduled-purchasable' );
    spp_handle_manual_actions();
    $_POST = $_REQUEST = array();
}

/** Store API add-to-cart as an anonymous shopper. Returns HTTP status code. */
function ww_store_api_add_to_cart( $product_id ) {
    $cart = wp_remote_get( rest_url( 'wc/store/v1/cart' ), array( 'timeout' => 30 ) );
    $nonce = wp_remote_retrieve_header( $cart, 'nonce' );
    $cookies = wp_remote_retrieve_cookies( $cart );
    $r = wp_remote_post(
        rest_url( 'wc/store/v1/cart/add-item' ),
        array(
            'timeout' => 30,
            'headers' => array( 'Nonce' => $nonce, 'Content-Type' => 'application/json' ),
            'cookies' => $cookies,
            'body'    => wp_json_encode( array( 'id' => $product_id, 'quantity' => 1 ) ),
        )
    );
    return (int) wp_remote_retrieve_response_code( $r );
}
