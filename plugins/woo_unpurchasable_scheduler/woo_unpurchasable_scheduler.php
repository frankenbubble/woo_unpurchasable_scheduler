<?php
/**
 * Plugin Name: WooWindow
 * Description: Schedule when WooCommerce products are purchasable by category. Set a time window, and products automatically become purchasable/unpurchasable. Includes LiteSpeed Cache purging.
 * Version: 1.11
 * Author: FrankenBubble
 * Text Domain: scheduled-purchasable
 * Requires at least: 5.0
 * Requires PHP: 7.4
 * WC requires at least: 5.0
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * WooCommerce dependency guard.
 */
function spp_is_woocommerce_active() {
    return class_exists( 'WooCommerce' );
}

/**
 * LiteSpeed Cache dependency guard.
 */
function spp_is_litespeed_active() {
    return class_exists( 'LiteSpeed_Cache' ) || defined( 'LSCWP_V' );
}

/**
 * Cached settings getter to avoid repeated option lookups.
 *
 * @return array
 */
function spp_get_settings() {
    global $spp_settings_cache;

    if ( null === $spp_settings_cache ) {
        $spp_settings_cache = get_option( 'spp_settings', array() );
        if ( ! is_array( $spp_settings_cache ) ) {
            $spp_settings_cache = array();
        }
    }

    return $spp_settings_cache;
}

/**
 * Reset the cached settings value.
 *
 * @return void
 */
function spp_reset_settings_cache() {
    global $spp_settings_cache;
    $spp_settings_cache = null;
}

/**
 * Diagnostics logger that is safe under WP-CLI when file logging is blocked.
 *
 * @param string $message Message to log.
 * @return void
 */
function spp_diag_log( $message ) {
    if ( ! defined( 'SPP_DEBUG' ) || ! SPP_DEBUG ) {
        return;
    }

    $message = '[scheduled-purchasable][diag] ' . (string) $message;

    if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
        WP_CLI::log( $message );
        return;
    }

    error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

add_action( 'admin_notices', 'spp_woocommerce_missing_notice' );

function spp_woocommerce_missing_notice() {
    if ( spp_is_woocommerce_active() || ! current_user_can( 'manage_options' ) ) {
        return;
    }

    echo '<div class="notice notice-error"><p>';
    echo esc_html__( 'Scheduled Purchasable requires WooCommerce to be active.', 'scheduled-purchasable' );
    echo '</p></div>';
}

// Add admin menu
add_action( 'admin_menu', 'spp_add_admin_menu' );

function spp_add_admin_menu() {
    if ( ! spp_is_woocommerce_active() ) {
        return;
    }

    add_options_page(
        __( 'WooWindow Settings', 'scheduled-purchasable' ),
        __( 'WooWindow', 'scheduled-purchasable' ),
        'manage_options',
        'scheduled-purchasable',
        'spp_options_page'
    );
}

// Add a Settings link on the Plugins list page.
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'spp_add_settings_action_link' );

function spp_add_settings_action_link( $links ) {
    if ( ! current_user_can( 'manage_options' ) ) {
        return $links;
    }

    $settings_url  = admin_url( 'options-general.php?page=scheduled-purchasable' );
    $settings_link = '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'scheduled-purchasable' ) . '</a>';

    array_unshift( $links, $settings_link );
    return $links;
}

// Register settings with validation
add_action( 'admin_init', 'spp_settings_init' );

function spp_settings_init() {
    if ( ! spp_is_woocommerce_active() ) {
        return;
    }

    register_setting( 'spp_settings_group', 'spp_settings', 'spp_settings_validate' );

    add_settings_section(
        'spp_settings_section',
        __( 'Scheduling Settings', 'scheduled-purchasable' ),
        'spp_settings_section_callback',
        'spp_settings_group'
    );

    add_settings_field(
        'spp_window',
        __( 'Purchasable Window', 'scheduled-purchasable' ),
        'spp_window_render',
        'spp_settings_group',
        'spp_settings_section'
    );

    add_settings_field(
        'spp_categories',
        __( 'Select Categories', 'scheduled-purchasable' ),
        'spp_categories_render',
        'spp_settings_group',
        'spp_settings_section'
    );

    add_settings_field(
        'spp_enforcement',
        __( 'Enforcement', 'scheduled-purchasable' ),
        'spp_enforcement_render',
        'spp_settings_group',
        'spp_settings_section'
    );

    add_settings_field(
        'spp_enable_logging',
        __( 'Enable Logging', 'scheduled-purchasable' ),
        'spp_enable_logging_render',
        'spp_settings_group',
        'spp_settings_section'
    );
}

function spp_settings_validate( $input ) {
    $validated = array();
    $existing  = get_option( 'spp_settings', array() );
    $timezone  = wp_timezone();

    $start_value = isset( $input['spp_start_datetime'] ) ? sanitize_text_field( $input['spp_start_datetime'] ) : '';
    $end_value   = isset( $input['spp_end_datetime'] ) ? sanitize_text_field( $input['spp_end_datetime'] ) : '';

    $start_dt = '' !== $start_value ? DateTime::createFromFormat( '!Y-m-d\TH:i', $start_value, $timezone ) : false;
    $end_dt   = '' !== $end_value ? DateTime::createFromFormat( '!Y-m-d\TH:i', $end_value, $timezone ) : false;

    // Reject values PHP would silently roll over (e.g. 2026-13-45T99:99).
    if ( $start_dt && $start_dt->format( 'Y-m-d\TH:i' ) !== $start_value ) {
        $start_dt = false;
    }
    if ( $end_dt && $end_dt->format( 'Y-m-d\TH:i' ) !== $end_value ) {
        $end_dt = false;
    }

    if ( ! $start_dt || ! $end_dt ) {
        add_settings_error( 'spp_messages', 'spp_message', __( 'Invalid start or end date.', 'scheduled-purchasable' ), 'error' );
        $validated['spp_start_datetime'] = isset( $existing['spp_start_datetime'] ) ? $existing['spp_start_datetime'] : '';
        $validated['spp_end_datetime']   = isset( $existing['spp_end_datetime'] ) ? $existing['spp_end_datetime'] : '';
    } elseif ( $start_dt >= $end_dt ) {
        add_settings_error( 'spp_messages', 'spp_message', __( 'Start date must be before end date.', 'scheduled-purchasable' ), 'error' );
        $validated['spp_start_datetime'] = isset( $existing['spp_start_datetime'] ) ? $existing['spp_start_datetime'] : '';
        $validated['spp_end_datetime']   = isset( $existing['spp_end_datetime'] ) ? $existing['spp_end_datetime'] : '';
    } else {
        $validated['spp_start_datetime'] = $start_value;
        $validated['spp_end_datetime']   = $end_value;
    }

    // Validate categories
    if ( isset( $input['spp_categories'] ) && is_array( $input['spp_categories'] ) ) {
        $validated['spp_categories'] = array_values( array_filter( array_map( 'absint', $input['spp_categories'] ) ) );
    } else {
        $validated['spp_categories'] = array();
    }

    // Validate logging option
    $validated['spp_enable_logging'] = isset( $input['spp_enable_logging'] ) ? 1 : 0;

    // Enforcement options (checkboxes: absent means unticked).
    $validated['spp_enforce_before_window'] = ! empty( $input['spp_enforce_before_window'] ) ? 1 : 0;
    $validated['spp_close_late_products']   = ! empty( $input['spp_close_late_products'] ) ? 1 : 0;

    return $validated;
}

function spp_window_render() {
    $options         = spp_get_settings();
    $timezone_string = wp_timezone_string();
    $start_value     = isset( $options['spp_start_datetime'] ) ? esc_attr( $options['spp_start_datetime'] ) : '';
    $end_value       = isset( $options['spp_end_datetime'] ) ? esc_attr( $options['spp_end_datetime'] ) : '';
    ?>
    <div style="display: flex; gap: 16px; align-items: flex-start; flex-wrap: wrap;">
        <div>
            <label for="spp_start_datetime"><strong><?php echo esc_html__( 'Start', 'scheduled-purchasable' ); ?></strong></label><br>
            <input id="spp_start_datetime" type="datetime-local" name="spp_settings[spp_start_datetime]" value="<?php echo $start_value; ?>">
            <p class="description">
                <?php
                echo esc_html(
                    sprintf(
                        __( 'Time zone: %s', 'scheduled-purchasable' ),
                        $timezone_string
                    )
                );
                ?>
            </p>
        </div>
        <div>
            <label for="spp_end_datetime"><strong><?php echo esc_html__( 'End', 'scheduled-purchasable' ); ?></strong></label><br>
            <input id="spp_end_datetime" type="datetime-local" name="spp_settings[spp_end_datetime]" value="<?php echo $end_value; ?>">
            <p class="description">
                <?php
                echo esc_html(
                    sprintf(
                        __( 'Time zone: %s', 'scheduled-purchasable' ),
                        $timezone_string
                    )
                );
                ?>
            </p>
        </div>
    </div>
    <?php
}

function spp_categories_render() {
    $options             = spp_get_settings();
    $selected_categories = isset( $options['spp_categories'] ) && is_array( $options['spp_categories'] )
        ? array_map( 'absint', $options['spp_categories'] )
        : array();

    spp_render_category_checkboxes(
        $selected_categories,
        'spp_settings[spp_categories][]',
        false,
        'spp-settings-categories',
        true
    );

    if ( ! empty( $selected_categories ) ) {
        $product_count = count( spp_get_products_by_categories( $selected_categories ) );
        echo '<p class="description">';
        echo esc_html(
            sprintf(
                /* translators: %d: product count */
                _n( '%d product in selected categories.', '%d products in selected categories.', $product_count, 'scheduled-purchasable' ),
                (int) $product_count
            )
        );
        echo '</p>';
    }
}

/**
 * Render product category checkboxes.
 *
 * @param int[]  $selected_categories Category IDs to pre-select.
 * @param string $name_attr           Checkbox name attribute.
 * @param bool   $inline              Whether to render inline labels.
 * @param string $container_id        Optional container ID for JS behaviors.
 * @param bool   $show_controls       Whether to show select all/deselect all links.
 * @return void
 */
function spp_render_category_checkboxes( $selected_categories, $name_attr, $inline = false, $container_id = '', $show_controls = false ) {
    $selected_categories = array_map( 'absint', (array) $selected_categories );

    $args       = array(
        'taxonomy'   => 'product_cat',
        'hide_empty' => false,
    );
    $categories = get_terms( $args );

    if ( is_wp_error( $categories ) ) {
        spp_custom_log( 'Failed to load product categories: ' . $categories->get_error_message() );
        echo esc_html__( 'Failed to load product categories.', 'scheduled-purchasable' );
        return;
    }

    $id_attr = '' !== $container_id ? ' id="' . esc_attr( $container_id ) . '"' : '';

    if ( $show_controls && '' !== $container_id ) {
        echo '<p class="description" style="margin: 0 0 8px 0;">';
        echo '<a href="#" class="spp-select-all" data-target="' . esc_attr( $container_id ) . '">' . esc_html__( 'Select All', 'scheduled-purchasable' ) . '</a>';
        echo ' / ';
        echo '<a href="#" class="spp-deselect-all" data-target="' . esc_attr( $container_id ) . '">' . esc_html__( 'Deselect All', 'scheduled-purchasable' ) . '</a>';
        echo '</p>';
    }

    echo '<div class="spp-category-container"' . $id_attr . '>';
    foreach ( $categories as $category ) {
        $label_style = $inline ? ' style="display: inline-block; margin-right: 12px;"' : '';
        ?>
        <label<?php echo $label_style; ?>>
            <input
                type="checkbox"
                name="<?php echo esc_attr( $name_attr ); ?>"
                value="<?php echo esc_attr( $category->term_id ); ?>"
                <?php checked( in_array( (int) $category->term_id, $selected_categories, true ) ); ?>
            >
            <?php echo esc_html( $category->name ); ?>
        </label><?php echo $inline ? '' : '<br>'; ?>
        <?php
    }
    echo '</div>';
}

/**
 * Render category checkboxes for manual actions without writing settings.
 *
 * @param int[] $selected_categories Category IDs to pre-select.
 */
function spp_manual_categories_render( $selected_categories ) {
    spp_render_category_checkboxes(
        $selected_categories,
        'spp_manual_categories[]',
        true,
        'spp-manual-categories',
        true
    );
}

/**
 * Get all product category IDs.
 *
 * @return int[]
 */
function spp_get_all_product_category_ids() {
    if ( ! taxonomy_exists( 'product_cat' ) ) {
        return array();
    }

    $category_ids = get_terms(
        array(
            'taxonomy'   => 'product_cat',
            'hide_empty' => false,
            'fields'     => 'ids',
        )
    );

    if ( is_wp_error( $category_ids ) ) {
        spp_custom_log( 'Failed to load all product category IDs: ' . $category_ids->get_error_message() );
        return array();
    }

    return array_values( array_filter( array_map( 'absint', $category_ids ) ) );
}

/**
 * Get counts of enforced purchasable states for the given categories.
 *
 * @param int[] $category_ids Category IDs in scope.
 * @return array<string,int>
 */
function spp_get_enforced_state_counts( $category_ids ) {
    $category_ids = array_values( array_filter( array_map( 'absint', (array) $category_ids ) ) );

    if ( empty( $category_ids ) ) {
        return array(
            'total'         => 0,
            'purchasable'   => 0,
            'unpurchasable' => 0,
            'unset'         => 0,
        );
    }

    $products = spp_get_products_by_categories( $category_ids );
    $counts   = array(
        'total'         => count( $products ),
        'purchasable'   => 0,
        'unpurchasable' => 0,
        'unset'         => 0,
    );

    foreach ( spp_get_status_map( $products ) as $status ) {
        if ( in_array( $status, array( 'true', 'yes', '1' ), true ) ) {
            $counts['purchasable']++;
        } elseif ( in_array( $status, array( 'false', 'no', '0' ), true ) ) {
            $counts['unpurchasable']++;
        }
    }
    $counts['unset'] = $counts['total'] - $counts['purchasable'] - $counts['unpurchasable'];

    return $counts;
}

/**
 * Build a schedule/status snapshot for the admin UI.
 *
 * @return array<string,mixed>
 */
function spp_get_schedule_snapshot() {
    $options             = spp_get_settings();
    $timezone            = wp_timezone();
    $now                 = time();
    $start_raw           = isset( $options['spp_start_datetime'] ) ? (string) $options['spp_start_datetime'] : '';
    $end_raw             = isset( $options['spp_end_datetime'] ) ? (string) $options['spp_end_datetime'] : '';
    $last_run            = get_option( 'spp_last_run', array() );
    $selected_categories = isset( $options['spp_categories'] ) && is_array( $options['spp_categories'] )
        ? array_values( array_filter( array_map( 'absint', $options['spp_categories'] ) ) )
        : array();
    $state_counts        = spp_get_enforced_state_counts( $selected_categories );

    $start_dt = '' !== $start_raw ? DateTime::createFromFormat( '!Y-m-d\TH:i', $start_raw, $timezone ) : false;
    $end_dt   = '' !== $end_raw ? DateTime::createFromFormat( '!Y-m-d\TH:i', $end_raw, $timezone ) : false;

    $start_ts = $start_dt ? $start_dt->getTimestamp() : null;
    $end_ts   = $end_dt ? $end_dt->getTimestamp() : null;

    $inside_window = ( null !== $start_ts && null !== $end_ts && $start_ts <= $now && $end_ts > $now );

    return array(
        'now'                  => $now,
        'start_raw'            => $start_raw,
        'end_raw'              => $end_raw,
        'start_ts'             => $start_ts,
        'end_ts'               => $end_ts,
        'inside_window'        => $inside_window,
        'next_purchasable_ts'  => wp_next_scheduled( 'spp_make_products_purchasable' ),
        'next_unpurchasable_ts'=> wp_next_scheduled( 'spp_make_products_unpurchasable' ),
        'last_run'             => is_array( $last_run ) ? $last_run : array(),
        'selected_categories'  => $selected_categories,
        'state_counts'         => $state_counts,
    );
}

/**
 * Keep in-scope products unpurchasable before the window starts? Default: off.
 */
function spp_opt_enforce_before( $options = null ) {
    $options = null === $options ? spp_get_settings() : $options;
    return ! empty( $options['spp_enforce_before_window'] );
}

/**
 * Close products that join a scoped category (or get published) after the window
 * has ended? Default: on (also for settings saved before this option existed).
 */
function spp_opt_close_late( $options = null ) {
    $options = null === $options ? spp_get_settings() : $options;
    return ! isset( $options['spp_close_late_products'] ) || ! empty( $options['spp_close_late_products'] );
}

function spp_enforcement_render() {
    $options = spp_get_settings();
    ?>
    <label>
        <input type="checkbox" id="spp_enforce_before_window" name="spp_settings[spp_enforce_before_window]" value="1" <?php checked( spp_opt_enforce_before( $options ) ); ?>>
        <?php esc_html_e( 'Keep products unpurchasable before the window starts', 'scheduled-purchasable' ); ?>
    </label>
    <p class="description" style="margin: 0 0 8px 24px;">
        <?php esc_html_e( 'When ticked, products in the selected categories are made unpurchasable as soon as a future window is saved, and open at the start time. When unticked, they keep their current state until the start time.', 'scheduled-purchasable' ); ?>
    </p>
    <label>
        <input type="checkbox" id="spp_close_late_products" name="spp_settings[spp_close_late_products]" value="1" <?php checked( spp_opt_close_late( $options ) ); ?>>
        <?php esc_html_e( 'Also close products added to these categories after the window has ended', 'scheduled-purchasable' ); ?>
    </label>
    <p class="description" style="margin: 0 0 0 24px;">
        <?php esc_html_e( 'Covers products moved into a selected category, or published, after the end time. Products you open with "Make Purchasable Now" stay open.', 'scheduled-purchasable' ); ?>
    </p>
    <?php
}

function spp_enable_logging_render() {
    $options = spp_get_settings();
    $enabled = isset( $options['spp_enable_logging'] ) ? (int) $options['spp_enable_logging'] : 0;
    ?>
    <input type="checkbox" id="spp_enable_logging" name="spp_settings[spp_enable_logging]" value="1" <?php checked( 1 === $enabled ); ?>>
    <label for="spp_enable_logging"><?php esc_html_e( 'Enable plugin logging', 'scheduled-purchasable' ); ?></label>
    <?php
}

function spp_settings_section_callback() {
    $timezone_string = wp_timezone_string();
    $message         = sprintf(
        __( 'Configure the start and end date/time in the format YYYY-MM-DD HH:MM, select categories, and enable logging if needed. Current WordPress time zone: %s.', 'scheduled-purchasable' ),
        esc_html( $timezone_string )
    );
    echo esc_html( $message );
}

function spp_options_page() {
    if ( ! spp_is_woocommerce_active() ) {
        echo '<div class="notice notice-error"><p>';
        echo esc_html__( 'WooCommerce is not active. This plugin is disabled.', 'scheduled-purchasable' );
        echo '</p></div>';
        return;
    }

    $options             = spp_get_settings();
    $logging_enabled     = isset( $options['spp_enable_logging'] ) ? ( 1 === (int) $options['spp_enable_logging'] ) : false;
    $selected_categories = isset( $options['spp_categories'] ) && is_array( $options['spp_categories'] )
        ? array_map( 'absint', $options['spp_categories'] )
        : array();
    $schedule            = spp_get_schedule_snapshot();
    $log_count           = spp_log_count();

    ?>
    <div class="wrap">
    <h2><?php echo esc_html__( 'WooWindow Settings', 'scheduled-purchasable' ); ?></h2>
    <?php settings_errors( 'spp_messages' ); ?>
    <div class="notice notice-info inline">
        <p>
            <?php
            echo esc_html__(
                'Tip: use the Immediate Actions section below to change purchasability now without changing the schedule.',
                'scheduled-purchasable'
            );
            ?>
        </p>
    </div>
    <form action="options.php" method="post">
        <?php
        settings_fields( 'spp_settings_group' );
        do_settings_sections( 'spp_settings_group' );
        submit_button();
        ?>
    </form>
    <hr>
    <h3><?php echo esc_html__( 'Schedule Status', 'scheduled-purchasable' ); ?></h3>
    <p>
        <?php
        echo esc_html__( 'Current WordPress time:', 'scheduled-purchasable' ) . ' ';
        echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $schedule['now'] ) );
        ?>
    </p>
    <p>
        <?php
        echo esc_html__( 'Current window status:', 'scheduled-purchasable' ) . ' ';
        echo esc_html( $schedule['inside_window'] ? __( 'Inside window', 'scheduled-purchasable' ) : __( 'Outside window', 'scheduled-purchasable' ) );
        ?>
    </p>
    <p>
        <?php
        $state_counts = isset( $schedule['state_counts'] ) && is_array( $schedule['state_counts'] ) ? $schedule['state_counts'] : array();
        $total_count  = isset( $state_counts['total'] ) ? (int) $state_counts['total'] : 0;
        $p_count      = isset( $state_counts['purchasable'] ) ? (int) $state_counts['purchasable'] : 0;
        $u_count      = isset( $state_counts['unpurchasable'] ) ? (int) $state_counts['unpurchasable'] : 0;
        $unset_count  = isset( $state_counts['unset'] ) ? (int) $state_counts['unset'] : 0;

        $status_label = __( 'Unknown', 'scheduled-purchasable' );
        $status_style = 'background:#6b7280;color:#fff;padding:2px 8px;border-radius:999px;font-weight:600;';

        if ( $total_count > 0 && 0 === $unset_count && $p_count === $total_count ) {
            $status_label = __( 'Purchasable', 'scheduled-purchasable' );
            $status_style = 'background:#15803d;color:#fff;padding:2px 8px;border-radius:999px;font-weight:600;';
        } elseif ( $total_count > 0 && 0 === $unset_count && $u_count === $total_count ) {
            $status_label = __( 'Unpurchasable', 'scheduled-purchasable' );
            $status_style = 'background:#b91c1c;color:#fff;padding:2px 8px;border-radius:999px;font-weight:600;';
        } elseif ( $total_count > 0 ) {
            $status_label = __( 'Mixed / Partial', 'scheduled-purchasable' );
            $status_style = 'background:#b45309;color:#fff;padding:2px 8px;border-radius:999px;font-weight:600;';
        }

        echo esc_html__( 'Current enforced status:', 'scheduled-purchasable' ) . ' ';
        echo '<span style="' . esc_attr( $status_style ) . '">' . esc_html( $status_label ) . '</span>';

        if ( $total_count > 0 ) {
            echo ' — ';
            echo esc_html(
                sprintf(
                    /* translators: 1: purchasable count, 2: unpurchasable count, 3: unset count, 4: total count */
                    __( '%1$d purchasable, %2$d unpurchasable, %3$d unset (total: %4$d)', 'scheduled-purchasable' ),
                    $p_count,
                    $u_count,
                    $unset_count,
                    $total_count
                )
            );
        }
        ?>
    </p>
    <p>
        <?php
        echo esc_html__( 'Next scheduled purchasable event:', 'scheduled-purchasable' ) . ' ';
        echo esc_html( $schedule['next_purchasable_ts'] ? wp_date( 'Y-m-d H:i:s', (int) $schedule['next_purchasable_ts'] ) : __( 'None', 'scheduled-purchasable' ) );
        ?>
    </p>
    <p>
        <?php
        echo esc_html__( 'Next scheduled unpurchasable event:', 'scheduled-purchasable' ) . ' ';
        echo esc_html( $schedule['next_unpurchasable_ts'] ? wp_date( 'Y-m-d H:i:s', (int) $schedule['next_unpurchasable_ts'] ) : __( 'None', 'scheduled-purchasable' ) );
        ?>
    </p>
    <p>
        <?php
        $last_run       = isset( $schedule['last_run'] ) && is_array( $schedule['last_run'] ) ? $schedule['last_run'] : array();
        $last_run_time  = isset( $last_run['time'] ) ? (int) $last_run['time'] : 0;
        $last_run_action = isset( $last_run['action'] ) ? (string) $last_run['action'] : '';
        $last_run_context = isset( $last_run['context'] ) ? (string) $last_run['context'] : '';
        $last_run_products = isset( $last_run['product_count'] ) ? (int) $last_run['product_count'] : 0;
        $last_run_categories = isset( $last_run['category_count'] ) ? (int) $last_run['category_count'] : 0;

        echo esc_html__( 'Last job run:', 'scheduled-purchasable' ) . ' ';
        if ( $last_run_time > 0 ) {
            $action_label  = ( 'purchasable' === $last_run_action ) ? __( 'made products purchasable', 'scheduled-purchasable' ) : __( 'made products unpurchasable', 'scheduled-purchasable' );
            $context_label = $last_run_context ? sprintf( __( 'via %s', 'scheduled-purchasable' ), $last_run_context ) : __( 'via unknown context', 'scheduled-purchasable' );
            echo esc_html( wp_date( 'Y-m-d H:i:s', $last_run_time ) );
            echo ' — ';
            echo esc_html( $action_label );
            echo ' ';
            echo esc_html( $context_label );
            if ( $last_run_products > 0 ) {
                echo ' — ';
                echo esc_html(
                    sprintf(
                        /* translators: 1: product count, 2: category count */
                        __( '%1$d products across %2$d categories', 'scheduled-purchasable' ),
                        $last_run_products,
                        $last_run_categories
                    )
                );
            }
        } else {
            echo esc_html__( 'Never', 'scheduled-purchasable' );
        }
        ?>
    </p>
    <p>
        <?php
        echo esc_html__( 'Log:', 'scheduled-purchasable' ) . ' ';
        if ( $log_count > 0 ) {
            $download_url = wp_nonce_url( admin_url( 'admin-post.php?action=spp_download_log' ), 'spp_download_log' );
            $clear_url    = wp_nonce_url( admin_url( 'admin-post.php?action=spp_clear_log' ), 'spp_clear_log' );
            echo esc_html(
                sprintf(
                    /* translators: %d: number of log entries */
                    _n( '%d entry', '%d entries', $log_count, 'scheduled-purchasable' ),
                    $log_count
                )
            ) . ' ';
            echo '<a class="button button-secondary" href="' . esc_url( $download_url ) . '">' . esc_html__( 'Download Log', 'scheduled-purchasable' ) . '</a> ';
            echo '<a class="button button-link-delete" href="' . esc_url( $clear_url ) . '" onclick="return confirm(\'' . esc_js( __( 'Delete all log entries?', 'scheduled-purchasable' ) ) . '\');">' . esc_html__( 'Clear Log', 'scheduled-purchasable' ) . '</a>';
            if ( ! $logging_enabled ) {
                echo ' <span class="description">' . esc_html__( '(logging is currently disabled)', 'scheduled-purchasable' ) . '</span>';
            }
        } elseif ( $logging_enabled ) {
            echo esc_html__( 'Logging is enabled; no entries yet.', 'scheduled-purchasable' );
        } else {
            echo esc_html__( 'Logging is disabled.', 'scheduled-purchasable' );
        }
        echo '<br><span class="description">' . esc_html__( 'Stored in the database (not a file), so it can only be read here by administrators.', 'scheduled-purchasable' ) . '</span>';
        ?>
    </p>
    <hr>
    <h3><?php echo esc_html__( 'Immediate Actions (No Schedule Changes)', 'scheduled-purchasable' ); ?></h3>
    <form method="post" style="margin-top: 12px;">
        <?php wp_nonce_field( 'spp_manual_action', 'spp_manual_action_nonce' ); ?>
        <input type="hidden" name="spp_manual_categories_submitted" value="1">
        <p>
            <label>
                <input type="checkbox" id="spp_manual_all_categories" name="spp_manual_all_categories" value="1">
                <?php echo esc_html__( 'Apply to all product categories', 'scheduled-purchasable' ); ?>
            </label>
        </p>
        <p class="description" style="margin-top: -4px;">
            <?php echo esc_html__( 'When "all categories" is checked, the selections below are ignored.', 'scheduled-purchasable' ); ?>
        </p>
        <p><?php echo esc_html__( 'Or select categories for this immediate action:', 'scheduled-purchasable' ); ?></p>
        <div style="margin-bottom: 12px;">
            <?php spp_manual_categories_render( array() ); ?>
        </div>
        <input type="submit" name="spp_make_purchasable_now" class="button button-primary" value="<?php esc_attr_e( 'Make Purchasable Now', 'scheduled-purchasable' ); ?>">
        <input type="submit" name="spp_make_unpurchasable_now" class="button button-secondary" value="<?php esc_attr_e( 'Make Unpurchasable Now', 'scheduled-purchasable' ); ?>">
    </form>
    <script>
    (function() {
        function setContainerEnabled(container, enabled) {
            if (!container) {
                return;
            }
            var inputs = container.querySelectorAll('input[type="checkbox"]');
            inputs.forEach(function(input) {
                input.disabled = !enabled;
            });
            container.style.opacity = enabled ? '1' : '0.6';
        }

        function toggleManualCategories() {
            var allToggle = document.getElementById('spp_manual_all_categories');
            var manualContainer = document.getElementById('spp-manual-categories');
            if (!allToggle || !manualContainer) {
                return;
            }
            setContainerEnabled(manualContainer, !allToggle.checked);
        }

        function handleSelectLinks(event) {
            var target = event.target;
            if (!target) {
                return;
            }
            if (!target.classList.contains('spp-select-all') && !target.classList.contains('spp-deselect-all')) {
                return;
            }
            event.preventDefault();
            var containerId = target.getAttribute('data-target');
            var container = containerId ? document.getElementById(containerId) : null;
            if (!container) {
                return;
            }
            var shouldCheck = target.classList.contains('spp-select-all');
            var inputs = container.querySelectorAll('input[type="checkbox"]');
            inputs.forEach(function(input) {
                if (!input.disabled) {
                    input.checked = shouldCheck;
                }
            });
        }

        document.addEventListener('click', handleSelectLinks);
        document.addEventListener('change', function(event) {
            if (event.target && event.target.id === 'spp_manual_all_categories') {
                toggleManualCategories();
            }
        });
        toggleManualCategories();
    })();
    </script>
    </div>
    <?php
}

// Handle manual actions
add_action( 'admin_init', 'spp_handle_manual_actions' );

function spp_handle_manual_actions() {
    if ( ! spp_is_woocommerce_active() ) {
        return;
    }

    $manual_action_requested = isset( $_POST['spp_make_purchasable_now'] ) || isset( $_POST['spp_make_unpurchasable_now'] );

    if ( ! $manual_action_requested ) {
        return;
    }

    if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'spp_manual_action', 'spp_manual_action_nonce' ) ) {
        return;
    }

    $options               = spp_get_settings();
    $saved_category_ids    = isset( $options['spp_categories'] ) && is_array( $options['spp_categories'] )
        ? array_map( 'absint', $options['spp_categories'] )
        : array();
    $manual_submitted      = isset( $_POST['spp_manual_categories_submitted'] );
    $manual_all_categories = $manual_submitted && isset( $_POST['spp_manual_all_categories'] );
    $manual_category_ids   = $manual_submitted && isset( $_POST['spp_manual_categories'] ) && is_array( $_POST['spp_manual_categories'] )
        ? array_values( array_filter( array_map( 'absint', $_POST['spp_manual_categories'] ) ) )
        : array();

    if ( $manual_all_categories ) {
        $category_ids = spp_get_all_product_category_ids();
    } elseif ( $manual_submitted && ! empty( $manual_category_ids ) ) {
        $category_ids = $manual_category_ids;
    } else {
        $category_ids = $saved_category_ids;
    }

    if ( empty( $category_ids ) ) {
        add_settings_error( 'spp_messages', 'spp_message', __( 'No categories selected for the immediate action.', 'scheduled-purchasable' ), 'error' );
        return;
    }

    if (
        isset( $_POST['spp_make_purchasable_now'] )
    ) {
        spp_make_products_purchasable_or_unpurchasable( true, $category_ids );
        add_settings_error( 'spp_messages', 'spp_message', __( 'Products have been set to purchasable immediately.', 'scheduled-purchasable' ), 'updated' );
    }

    if (
        isset( $_POST['spp_make_unpurchasable_now'] )
    ) {
        spp_make_products_purchasable_or_unpurchasable( false, $category_ids );
        add_settings_error( 'spp_messages', 'spp_message', __( 'Products have been set to unpurchasable immediately.', 'scheduled-purchasable' ), 'updated' );
    }
}

/**
 * Record the last job run for admin visibility.
 *
 * @param bool   $purchasable   Whether products were made purchasable.
 * @param string $context       Context string (scheduled/manual/schedule).
 * @param int[]  $category_ids  Category IDs in scope.
 * @param int    $product_count Number of products affected.
 * @return void
 */
function spp_record_last_run( $purchasable, $context, $category_ids, $product_count ) {
    $payload = array(
        'time'          => time(),
        'action'        => $purchasable ? 'purchasable' : 'unpurchasable',
        'context'       => (string) $context,
        'category_count'=> count( array_filter( array_map( 'absint', (array) $category_ids ) ) ),
        'product_count' => max( 0, (int) $product_count ),
    );

    update_option( 'spp_last_run', $payload, false );
}

// Define the function to update purchasable status
function spp_make_products_purchasable_or_unpurchasable( $purchasable, $category_ids = null, $context = 'manual' ) {
    if ( ! spp_is_woocommerce_active() ) {
        return;
    }

    if ( null === $category_ids ) {
        $options      = spp_get_settings();
        $category_ids = isset( $options['spp_categories'] ) ? $options['spp_categories'] : array();
    }

    $category_ids = array_values( array_filter( array_map( 'absint', (array) $category_ids ) ) );

    if ( ! empty( $category_ids ) ) {
        $products = spp_get_products_by_categories( $category_ids );
        $status   = $purchasable ? 'yes' : 'no';
        $current  = spp_get_status_map( $products );
        $changed  = array();

        foreach ( $products as $product_id ) {
            if ( isset( $current[ $product_id ] ) && $current[ $product_id ] === $status ) {
                continue; // Already in the target state: no write, no purge.
            }
            update_post_meta( $product_id, '_spp_purchasable_status', $status );
            $changed[] = $product_id;
        }

        spp_custom_log(
            sprintf(
                'Set %d of %d products to %s (%s).',
                count( $changed ),
                count( $products ),
                $purchasable ? 'purchasable' : 'unpurchasable',
                (string) $context
            )
        );

        // Manual actions purge everything in scope (the admin may be fixing a
        // stale page); scheduled runs only purge what actually changed.
        $to_purge = ( 'manual' === $context ) ? $products : $changed;
        if ( ! empty( $to_purge ) ) {
            spp_purge_litespeed_cache_targeted( $to_purge, $category_ids );
        }
        spp_record_last_run( (bool) $purchasable, (string) $context, $category_ids, count( $products ) );
    }
}

/**
 * Current _spp_purchasable_status for many products in a few queries.
 *
 * @param int[] $product_ids Product IDs.
 * @return array<int,string> product_id => meta value (only products that have one).
 */
function spp_get_status_map( $product_ids ) {
    global $wpdb;
    $map = array();
    foreach ( array_chunk( array_map( 'intval', (array) $product_ids ), 1000 ) as $chunk ) {
        if ( empty( $chunk ) ) {
            continue;
        }
        $ids = implode( ',', $chunk ); // ints only.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_spp_purchasable_status' AND post_id IN ({$ids})" );
        foreach ( (array) $rows as $row ) {
            $map[ (int) $row->post_id ] = strtolower( (string) $row->meta_value );
        }
    }
    return $map;
}

/**
 * Apply the product state a window phase dictates, and remember it so a missed
 * cron event can be detected and caught up by spp_reconcile().
 *
 * @param string $phase   'before' | 'inside' | 'after'
 * @param string $context Context for the last-run record.
 * @return void
 */
function spp_apply_phase( $phase, $context ) {
    // Serialise with other cron runs / reconciles. Wait up to 30s: a scheduled
    // event should still run (it is idempotent) even if the lock is stuck.
    $locked = spp_acquire_lock( 30 );
    if ( 'inside' === $phase ) {
        spp_make_products_purchasable_or_unpurchasable( true, null, $context );
    } elseif ( 'after' === $phase ) {
        spp_make_products_purchasable_or_unpurchasable( false, null, $context );
    } elseif ( 'before' === $phase && spp_opt_enforce_before() ) {
        spp_make_products_purchasable_or_unpurchasable( false, null, $context );
    }
    spp_record_applied_phase( $phase );
    if ( $locked ) {
        spp_release_lock();
    }
}

/**
 * MySQL named lock: atomic across processes, released automatically if the
 * process dies, and re-entrant within one connection (MySQL 5.7+/MariaDB).
 */
function spp_acquire_lock( $wait_seconds = 0 ) {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', spp_lock_name(), (int) $wait_seconds ) );
}

function spp_release_lock() {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', spp_lock_name() ) );
}

function spp_lock_name() {
    global $wpdb;
    return substr( DB_NAME . '.' . $wpdb->prefix . 'spp_apply', 0, 64 );
}

/**
 * Read the applied-phase record straight from the DB (bypassing any cached
 * copy another process may have just superseded).
 */
function spp_read_applied_state_fresh() {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'spp_applied_state' ) );
    return null === $raw ? null : maybe_unserialize( $raw );
}

/**
 * Undo "before window" enforcement: remove the closed state we set on in-scope
 * products so they fall back to their normal WooCommerce purchasability.
 */
function spp_release_before_window_state() {
    $options = spp_get_settings();
    $cats    = isset( $options['spp_categories'] ) ? array_filter( array_map( 'absint', (array) $options['spp_categories'] ) ) : array();
    if ( empty( $cats ) ) {
        return;
    }
    $products = spp_get_products_by_categories( $cats );
    foreach ( $products as $product_id ) {
        delete_post_meta( (int) $product_id, '_spp_purchasable_status', 'no' );
    }
    spp_purge_litespeed_cache_targeted( $products, $cats );
    spp_custom_log( 'Before-window enforcement turned off; released ' . count( $products ) . ' products.' );
}

/**
 * Parse the configured window into timestamps.
 *
 * @param array|null $options Settings array (defaults to saved settings).
 * @return array{0:int,1:int}|null [start_ts, end_ts] or null when not configured.
 */
function spp_get_window( $options = null ) {
    if ( null === $options ) {
        $options = spp_get_settings();
    }
    $start_raw = isset( $options['spp_start_datetime'] ) ? (string) $options['spp_start_datetime'] : '';
    $end_raw   = isset( $options['spp_end_datetime'] ) ? (string) $options['spp_end_datetime'] : '';
    if ( '' === $start_raw || '' === $end_raw ) {
        return null;
    }
    $tz    = wp_timezone();
    $start = DateTime::createFromFormat( '!Y-m-d\TH:i', $start_raw, $tz );
    $end   = DateTime::createFromFormat( '!Y-m-d\TH:i', $end_raw, $tz );
    if ( ! $start || ! $end ) {
        return null;
    }
    return array( $start->getTimestamp(), $end->getTimestamp() );
}

/**
 * Which phase of the window are we in right now?
 *
 * @return string 'none' | 'before' | 'inside' | 'after'
 */
function spp_get_current_phase( $options = null ) {
    $window = spp_get_window( $options );
    if ( null === $window ) {
        return 'none';
    }
    $now = time();
    if ( $now < $window[0] ) {
        return 'before';
    }
    return ( $now < $window[1] ) ? 'inside' : 'after';
}

/**
 * Identify the window so the applied-phase record resets when dates change.
 */
function spp_window_key( $options = null ) {
    $window = spp_get_window( $options );
    return null === $window ? '' : $window[0] . '-' . $window[1];
}

function spp_record_applied_phase( $phase ) {
    update_option(
        'spp_applied_state',
        array(
            'window' => spp_window_key(),
            'phase'  => (string) $phase,
        ),
        true
    );
}

/**
 * Catch up on a missed start/end event.
 *
 * WP-Cron only runs when a request reaches PHP. With a full-page cache
 * (LiteSpeed) anonymous visitors are served from cache, so the end event can
 * be hours late. Any uncached request (admin, cart, checkout, add-to-cart,
 * Woo AJAX) runs this cheap check and applies the phase if it was missed.
 *
 * @return bool Whether a state change was applied.
 */
function spp_reconcile() {
    static $done = false;
    // Inside WP-Cron the due start/end event itself is about to run; let it.
    if ( $done || ! spp_is_woocommerce_active() || wp_doing_cron() ) {
        return false;
    }
    $done = true;

    $phase = spp_get_current_phase();
    if ( 'none' === $phase || ( 'before' === $phase && ! spp_opt_enforce_before() ) ) {
        return false;
    }

    $applied = get_option( 'spp_applied_state', null );
    if ( ! is_array( $applied ) ) {
        // First run after upgrading: assume the current state is correct rather
        // than overwriting any manual overrides.
        spp_record_applied_phase( $phase );
        return false;
    }

    $key = spp_window_key();
    if ( isset( $applied['window'], $applied['phase'] ) && $applied['window'] === $key && $applied['phase'] === $phase ) {
        return false;
    }

    // Something needs doing. Only one process may do it: concurrent shopper
    // requests (and our own LSCache loopback) just skip if the lock is taken.
    if ( ! spp_acquire_lock( 0 ) ) {
        return false;
    }
    $applied = spp_read_applied_state_fresh();
    if ( is_array( $applied ) && isset( $applied['window'], $applied['phase'] ) && $applied['window'] === $key && $applied['phase'] === $phase ) {
        spp_release_lock();
        return false; // Another process finished it while we waited.
    }

    spp_custom_log( 'Reconcile: window phase is "' . $phase . '" but it was not applied (missed cron event); applying now.' );
    spp_apply_phase( $phase, 'reconcile' );
    if ( 'after' === $phase ) {
        wp_clear_scheduled_hook( 'spp_make_products_purchasable' );
        wp_clear_scheduled_hook( 'spp_make_products_unpurchasable' );
    } elseif ( 'inside' === $phase ) {
        wp_clear_scheduled_hook( 'spp_make_products_purchasable' );
    }
    spp_release_lock();
    return true;
}
add_action( 'init', 'spp_reconcile', 20 );

/**
 * (Re)create the cron events for the saved window without changing product state.
 */
function spp_sync_cron_events() {
    wp_clear_scheduled_hook( 'spp_make_products_purchasable' );
    wp_clear_scheduled_hook( 'spp_make_products_unpurchasable' );
    $window = spp_get_window();
    if ( null === $window ) {
        return;
    }
    $now = time();
    if ( $window[0] > $now ) {
        wp_schedule_single_event( $window[0], 'spp_make_products_purchasable' );
    }
    if ( $window[1] > $now ) {
        wp_schedule_single_event( $window[1], 'spp_make_products_unpurchasable' );
    }
}

// Consolidated settings-update hook.
add_action( 'update_option_spp_settings', 'spp_on_settings_update', 10, 2 );
// update_option() calls add_option() (and fires add_option_* instead) the very
// first time the settings are saved, so listen for that too.
add_action( 'add_option_spp_settings', 'spp_on_settings_add', 10, 2 );
add_action( 'admin_post_spp_download_log', 'spp_handle_log_download' );

function spp_on_settings_add( $option, $value ) {
    spp_on_settings_update( array(), $value );
}

function spp_on_settings_update( $old_value, $new_value ) {
    spp_reset_settings_cache();
    spp_clear_product_transients( true );
    spp_custom_log( 'Cleared product transients after settings update.' );
    spp_cleanup_meta_on_settings_update( $old_value, $new_value );
    spp_schedule_events( $old_value, $new_value );
    spp_apply_phase_to_added_categories( $old_value, $new_value );
    spp_on_enforce_before_toggle( $old_value, $new_value );
    spp_on_close_late_toggle( $old_value, $new_value );
}

/**
 * Changing "Also close products added after the window has ended" flips, at
 * render time, products that carry no explicit status. Nothing is written for
 * them, so purge their cached pages here or LSCache keeps serving the old state.
 */
function spp_on_close_late_toggle( $old_value, $new_value ) {
    $old_on = spp_opt_close_late( is_array( $old_value ) ? $old_value : array() );
    $new_on = spp_opt_close_late( $new_value );
    if ( $old_on === $new_on || 'after' !== spp_get_current_phase( $new_value ) ) {
        return;
    }
    $cats = isset( $new_value['spp_categories'] ) ? array_filter( array_map( 'absint', (array) $new_value['spp_categories'] ) ) : array();
    if ( empty( $cats ) ) {
        return;
    }
    $products = spp_get_products_by_categories( $cats );
    $status   = spp_get_status_map( $products );
    $affected = array();
    foreach ( $products as $product_id ) {
        if ( ! isset( $status[ (int) $product_id ] ) || '' === $status[ (int) $product_id ] ) {
            $affected[] = (int) $product_id;
        }
    }
    if ( empty( $affected ) ) {
        return;
    }
    spp_purge_litespeed_cache_targeted( $affected, $cats );
    spp_custom_log( sprintf( 'Close-late option turned %s; purged %d products without an explicit status.', $new_on ? 'on' : 'off', count( $affected ) ) );
}

/**
 * Ticking/unticking "Keep products unpurchasable before the window starts"
 * while the window is still in the future takes effect immediately.
 */
function spp_on_enforce_before_toggle( $old_value, $new_value ) {
    $old_on = spp_opt_enforce_before( is_array( $old_value ) ? $old_value : array() );
    $new_on = spp_opt_enforce_before( $new_value );
    if ( $old_on === $new_on || 'before' !== spp_get_current_phase( $new_value ) ) {
        return;
    }
    $old_start = isset( $old_value['spp_start_datetime'] ) ? (string) $old_value['spp_start_datetime'] : '';
    $old_end   = isset( $old_value['spp_end_datetime'] ) ? (string) $old_value['spp_end_datetime'] : '';
    if ( $new_on && ( $old_start !== $new_value['spp_start_datetime'] || $old_end !== $new_value['spp_end_datetime'] ) ) {
        return; // spp_schedule_events() already applied the before-window state.
    }
    if ( $new_on ) {
        spp_apply_phase( 'before', 'schedule' );
    } else {
        spp_release_before_window_state();
        spp_record_applied_phase( 'before' );
    }
}

/**
 * When categories are added to the scope while the dates stay the same, give
 * the newly covered products the state the window currently dictates.
 */
function spp_apply_phase_to_added_categories( $old_value, $new_value ) {
    $old_start = isset( $old_value['spp_start_datetime'] ) ? (string) $old_value['spp_start_datetime'] : '';
    $old_end   = isset( $old_value['spp_end_datetime'] ) ? (string) $old_value['spp_end_datetime'] : '';
    $new_start = isset( $new_value['spp_start_datetime'] ) ? (string) $new_value['spp_start_datetime'] : '';
    $new_end   = isset( $new_value['spp_end_datetime'] ) ? (string) $new_value['spp_end_datetime'] : '';
    if ( $old_start !== $new_start || $old_end !== $new_end ) {
        return; // spp_schedule_events() already applied the state to the whole scope.
    }

    $phase = spp_get_current_phase( $new_value );
    if ( 'inside' !== $phase && 'after' !== $phase && ! ( 'before' === $phase && spp_opt_enforce_before( $new_value ) ) ) {
        return;
    }

    $old_cats = isset( $old_value['spp_categories'] ) ? array_filter( array_map( 'absint', (array) $old_value['spp_categories'] ) ) : array();
    $new_cats = isset( $new_value['spp_categories'] ) ? array_filter( array_map( 'absint', (array) $new_value['spp_categories'] ) ) : array();
    $added    = array_values( array_diff( $new_cats, $old_cats ) );
    if ( empty( $added ) ) {
        return;
    }

    $old_products = empty( $old_cats ) ? array() : spp_get_products_by_categories( $old_cats );
    $new_products = array_values( array_diff( spp_get_products_by_categories( $added ), $old_products ) );
    if ( empty( $new_products ) ) {
        return;
    }

    $status = ( 'inside' === $phase ) ? 'yes' : 'no';
    foreach ( $new_products as $product_id ) {
        update_post_meta( (int) $product_id, '_spp_purchasable_status', $status );
    }
    spp_purge_litespeed_cache_targeted( $new_products, $added );
    spp_custom_log( 'Applied "' . $phase . '" state to ' . count( $new_products ) . ' products in newly added categories.' );
}

/**
 * Handle authenticated log downloads from the admin UI.
 *
 * @return void
 */
function spp_handle_log_download() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have permission to download this log.', 'scheduled-purchasable' ), 403 );
    }

    check_admin_referer( 'spp_download_log' );

    if ( spp_log_count() < 1 ) {
        wp_die( esc_html__( 'The log is empty.', 'scheduled-purchasable' ) );
    }

    while ( ob_get_level() > 0 ) {
        ob_end_clean();
    }
    nocache_headers();
    header( 'Content-Type: text/plain; charset=utf-8' );
    header( 'X-Content-Type-Options: nosniff' );
    header( 'Content-Disposition: attachment; filename="woowindow-' . gmdate( 'Ymd-His' ) . '.log"' );

    global $wpdb;
    $table   = spp_log_table();
    $last_id = 0;
    do {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, logged_at, message FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT 1000", $last_id ) );
        foreach ( (array) $rows as $row ) {
            echo '[' . $row->logged_at . '] ' . $row->message . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/plain download.
            $last_id = (int) $row->id;
        }
    } while ( ! empty( $rows ) );
    exit;
}

add_action( 'admin_post_spp_clear_log', 'spp_handle_log_clear' );

function spp_handle_log_clear() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have permission to clear this log.', 'scheduled-purchasable' ), 403 );
    }
    check_admin_referer( 'spp_clear_log' );
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $wpdb->query( 'TRUNCATE TABLE ' . spp_log_table() );
    wp_safe_redirect( admin_url( 'options-general.php?page=scheduled-purchasable' ) );
    exit;
}

/**
 * Clean up purchasable-status meta for products that are no longer in scope
 * after category selection changes.
 */
function spp_cleanup_meta_on_settings_update( $old_value, $new_value ) {
    $old_categories = isset( $old_value['spp_categories'] ) && is_array( $old_value['spp_categories'] )
        ? array_map( 'absint', $old_value['spp_categories'] )
        : array();
    $new_categories = isset( $new_value['spp_categories'] ) && is_array( $new_value['spp_categories'] )
        ? array_map( 'absint', $new_value['spp_categories'] )
        : array();

    if ( empty( $old_categories ) ) {
        return;
    }

    sort( $old_categories, SORT_NUMERIC );
    sort( $new_categories, SORT_NUMERIC );

    // Determine the full product set before and after the change.
    $old_products = spp_get_products_by_categories( $old_categories );
    $new_products = ! empty( $new_categories ) ? spp_get_products_by_categories( $new_categories ) : array();

    if ( empty( $old_products ) ) {
        return;
    }

    $products_to_cleanup = array_diff( $old_products, $new_products );

    if ( empty( $products_to_cleanup ) ) {
        return;
    }

    foreach ( $products_to_cleanup as $product_id ) {
        delete_post_meta( (int) $product_id, '_spp_purchasable_status' );
    }

    spp_custom_log(
        'Cleaned up purchasable-status meta for products no longer in scope: ' . count( $products_to_cleanup )
    );
}

function spp_schedule_events( $old_value, $new_value ) {
    if ( ! spp_is_woocommerce_active() ) {
        return;
    }

    $old_start = isset( $old_value['spp_start_datetime'] ) ? (string) $old_value['spp_start_datetime'] : '';
    $old_end   = isset( $old_value['spp_end_datetime'] ) ? (string) $old_value['spp_end_datetime'] : '';
    $new_start = isset( $new_value['spp_start_datetime'] ) ? (string) $new_value['spp_start_datetime'] : '';
    $new_end   = isset( $new_value['spp_end_datetime'] ) ? (string) $new_value['spp_end_datetime'] : '';

    // Avoid clearing/re-scheduling when dates did not actually change.
    if ( $old_start === $new_start && $old_end === $new_end ) {
        spp_custom_log( 'Dates unchanged; skipping event re-scheduling.' );
        return;
    }

    $start_value = isset( $new_value['spp_start_datetime'] ) ? (string) $new_value['spp_start_datetime'] : '';
    $end_value   = isset( $new_value['spp_end_datetime'] ) ? (string) $new_value['spp_end_datetime'] : '';

    if ( '' === $start_value || '' === $end_value ) {
        spp_custom_log( 'Start or end date is missing; skipping scheduling.' );
        return;
    }

    // Get a safe DateTimeZone instance from WordPress.
    $timezone = wp_timezone();

    // Parse start and end times in WordPress time zone.
    $start_datetime = DateTime::createFromFormat( '!Y-m-d\TH:i', $start_value, $timezone );
    $end_datetime   = DateTime::createFromFormat( '!Y-m-d\TH:i', $end_value, $timezone );

    if ( ! $start_datetime || ! $end_datetime ) {
        spp_custom_log( 'Invalid start or end date; skipping scheduling.' );
        return;
    }

    // Clear existing scheduled events only after validation succeeds.
    wp_clear_scheduled_hook( 'spp_make_products_purchasable' );
    wp_clear_scheduled_hook( 'spp_make_products_unpurchasable' );

    $start_timestamp = $start_datetime->getTimestamp();
    $end_timestamp   = $end_datetime->getTimestamp();
    spp_custom_log( 'Parsed start datetime: ' . $start_datetime->format( 'Y-m-d H:i:s' ) . ' (Timestamp: ' . $start_timestamp . ')' );
    spp_custom_log( 'Parsed end datetime: ' . $end_datetime->format( 'Y-m-d H:i:s' ) . ' (Timestamp: ' . $end_timestamp . ')' );

    $now = time();

    // Handle the "inside the window" case explicitly for reliability.
    if ( $start_timestamp <= $now && $end_timestamp > $now ) {
        spp_custom_log( 'Current time is within the scheduled window; applying purchasable state immediately.' );
        spp_apply_phase( 'inside', 'schedule' );
        wp_schedule_single_event( $end_timestamp, 'spp_make_products_unpurchasable' );
        spp_custom_log( 'Scheduled unpurchasable event at ' . wp_date( 'Y-m-d H:i:s', $end_timestamp ) );
        return;
    }

    // If the window has already ended, enforce the end state.
    if ( $end_timestamp <= $now ) {
        spp_custom_log( 'Scheduled window is entirely in the past; applying unpurchasable state immediately.' );
        spp_apply_phase( 'after', 'schedule' );
        return;
    }

    // Window is in the future: optionally close products until it starts.
    if ( spp_opt_enforce_before( $new_value ) ) {
        spp_custom_log( 'Window is in the future and before-window enforcement is on; applying unpurchasable state now.' );
    }
    spp_apply_phase( 'before', 'schedule' );

    // Schedule start event.
    if ( $start_timestamp > $now ) {
        wp_schedule_single_event( $start_timestamp, 'spp_make_products_purchasable' );
        spp_custom_log( 'Scheduled purchasable event at ' . wp_date( 'Y-m-d H:i:s', $start_timestamp ) );
    } else {
        spp_custom_log( 'Start timestamp is not set or in the past. Event not scheduled.' );
    }

    // Schedule end event.
    if ( $end_timestamp > $now ) {
        wp_schedule_single_event( $end_timestamp, 'spp_make_products_unpurchasable' );
        spp_custom_log( 'Scheduled unpurchasable event at ' . wp_date( 'Y-m-d H:i:s', $end_timestamp ) );
    } else {
        spp_custom_log( 'End timestamp is not set or in the past. Event not scheduled.' );
    }
}

// Add action hooks for scheduled events
add_action( 'spp_make_products_purchasable', 'spp_scheduled_make_products_purchasable' );
add_action( 'spp_make_products_unpurchasable', 'spp_scheduled_make_products_unpurchasable' );

// Scheduled start event callback
function spp_scheduled_make_products_purchasable() {
    spp_custom_log( 'Executing scheduled spp_make_products_purchasable at ' . wp_date( 'Y-m-d H:i:s' ) );
    spp_apply_phase( 'inside', 'scheduled' );
}

// Scheduled end event callback
function spp_scheduled_make_products_unpurchasable() {
    spp_custom_log( 'Executing scheduled spp_make_products_unpurchasable at ' . wp_date( 'Y-m-d H:i:s' ) );
    spp_apply_phase( 'after', 'scheduled' );
}

// Filter to control purchasable status
add_filter( 'woocommerce_is_purchasable', 'spp_control_purchasable_status', 10, 2 );

function spp_control_purchasable_status( $is_purchasable, $product ) {
    if ( ! spp_is_woocommerce_active() || ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
        return $is_purchasable;
    }

    $product_id = $product->get_id();

    // For variations, check the parent product's status.
    if ( method_exists( $product, 'is_type' ) && $product->is_type( 'variation' ) && method_exists( $product, 'get_parent_id' ) ) {
        $parent_id = (int) $product->get_parent_id();
        if ( $parent_id > 0 ) {
            $product_id = $parent_id;
        }
    }

    $status_raw = get_post_meta( $product_id, '_spp_purchasable_status', true );

    if ( '' === $status_raw || null === $status_raw ) {
        // No explicit state: a product that joined a scoped category (or was
        // published) after the window closed must still be closed.
        $phase = spp_get_current_phase();
        $close = ( 'after' === $phase && spp_opt_close_late() )
            || ( 'before' === $phase && spp_opt_enforce_before() );
        if ( $close && spp_is_product_in_scope( $product_id ) ) {
            return false;
        }
        return $is_purchasable;
    }

    $status = strtolower( (string) $status_raw );

    // Support both legacy ('true'/'false') and Woo-style ('yes'/'no') values.
    // "Open" never forces true: WooCommerce's own checks (published/viewable,
    // has a price) must still apply, otherwise private/draft/price-less products
    // become buyable by anyone who guesses their ID.
    if ( in_array( $status, array( 'true', 'yes', '1' ), true ) ) {
        return $is_purchasable;
    } elseif ( in_array( $status, array( 'false', 'no', '0' ), true ) ) {
        return false;
    }

    // If status is not set, return the original value
    return $is_purchasable;
}

/**
 * Targeted LSCache purging for scheduled state changes.
 *
 * This aims to avoid any need for manual purges during go-live windows
 * without using expensive full-cache purges.
 *
 * @param int[] $product_ids  Product IDs that were updated.
 * @param int[] $category_ids Category IDs in scope.
 */
function spp_purge_litespeed_cache_targeted( $product_ids, $category_ids ) {
    $product_ids = array_values( array_filter( array_map( 'absint', (array) $product_ids ) ) );
    $category_ids = array_values( array_filter( array_map( 'absint', (array) $category_ids ) ) );
    $tag_prefix   = defined( 'LITESPEED_CACHE_TAG_PREFIX' ) ? (string) LITESPEED_CACHE_TAG_PREFIX : '';
    $litespeed_on = spp_is_litespeed_active();

    $purge_tag = static function( $tag ) use ( $tag_prefix ) {
        $tag = (string) $tag;
        do_action( 'litespeed_purge', $tag );
        do_action( 'litespeed_purge_private', $tag );
        if ( '' !== $tag_prefix ) {
            do_action( 'litespeed_purge', $tag_prefix . $tag );
            do_action( 'litespeed_purge_private', $tag_prefix . $tag );
        }
    };

    // Always clear WooCommerce and core caches for updated products.
    foreach ( $product_ids as $product_id ) {
        if ( function_exists( 'wc_delete_product_transients' ) ) {
            wc_delete_product_transients( $product_id );
        }
        clean_post_cache( $product_id ); // Also clears 'posts' and 'post_meta'.

        // WooCommerce product object cache (separate from core post cache).
        wp_cache_delete( 'product-' . $product_id, 'products' );
        wp_cache_delete( $product_id, 'products' );
        wp_cache_delete( 'wc_product_' . $product_id, 'products' );
    }

    // Invalidate the WooCommerce products cache group when available.
    if ( class_exists( 'WC_Cache_Helper' ) && method_exists( 'WC_Cache_Helper', 'invalidate_cache_group' ) ) {
        WC_Cache_Helper::invalidate_cache_group( 'products' );
    }

    if ( ! $litespeed_on ) {
        spp_custom_log( 'LiteSpeed Cache not active; skipped LSCache purges (Woo/cache cleared only).' );
        return;
    }

    // Large changes: one full page-cache purge is far cheaper than thousands
    // of per-product purges (each fires ~20 hooks plus a permalink lookup).
    $threshold = (int) apply_filters( 'spp_full_purge_threshold', 300 );
    if ( count( $product_ids ) > $threshold ) {
        do_action( 'litespeed_purge', '*' );
        spp_custom_log( 'Changed ' . count( $product_ids ) . ' products (> ' . $threshold . '): purged the whole LSCache page cache once.' );
        if ( ( wp_doing_cron() || headers_sent() ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            spp_kick_litespeed_purge_queue();
        }
        return;
    }

    // Catalogue-wide tags: once, not once per product.
    $purge_tag( 'product' );
    $purge_tag( 'product_cat' );

    // Purge by post ID/tag when supported by LSCache.
    foreach ( $product_ids as $product_id ) {
        do_action( 'litespeed_purge_post', $product_id );
        $product_url = get_permalink( $product_id );
        if ( $product_url ) {
            do_action( 'litespeed_purge_url', $product_url );
        }

        // Purge multiple LSCache tag styles to be robust across configurations.
        $purge_tag( 'P.' . $product_id );
        $purge_tag( 'Po.' . $product_id );

        // Purge by LSCache URL tag when possible (URL.{md5}).
        if ( $product_url ) {
            $url_tag = 'URL.' . md5( $product_url );
            $purge_tag( $url_tag );
        }
    }

    // Purge relevant product categories by term when supported.
    foreach ( $category_ids as $category_id ) {
        do_action( 'litespeed_purge_term', $category_id );
        $category_link = get_term_link( (int) $category_id, 'product_cat' );
        if ( ! is_wp_error( $category_link ) ) {
            do_action( 'litespeed_purge_url', $category_link );
            $url_tag = 'URL.' . md5( $category_link );
            $purge_tag( $url_tag );
        }

        // Purge multiple LSCache term tag styles.
        $purge_tag( 'T.' . $category_id );
        $purge_tag( 'Term.' . $category_id );
    }

    // Purge the shop page by post/tag when possible.
    if ( function_exists( 'wc_get_page_id' ) ) {
        $shop_page_id = (int) wc_get_page_id( 'shop' );
        if ( $shop_page_id > 0 ) {
            do_action( 'litespeed_purge_post', $shop_page_id );
            $shop_url = get_permalink( $shop_page_id );
            if ( $shop_url ) {
                do_action( 'litespeed_purge_url', $shop_url );
            }

            $purge_tag( 'P.' . $shop_page_id );
            $purge_tag( 'Po.' . $shop_page_id );
            $purge_tag( 'shop' );

            if ( $shop_url ) {
                $url_tag = 'URL.' . md5( $shop_url );
                $purge_tag( $url_tag );
            }
        }
    }

    // NOTE: we deliberately do NOT fire `litespeed_purge_all_object` here. It
    // flushes the entire Redis/Memcached object cache, which also deletes
    // WP-Cron's `doing_cron` lock and makes wp-cron.php abort every remaining
    // due event (e.g. the end event when start+end are both overdue). The
    // targeted deletes above are sufficient.

    // Inside WP-Cron (and other requests whose headers are already sent)
    // LSCache cannot emit the X-LiteSpeed-Purge header; it stores the purge in
    // a DB queue that is only sent on the *next request that reaches PHP*. On a
    // page-cached site that can be hours away, so kick the queue now with an
    // uncached loopback request, the same way LSCache does for WP-CLI.
    if ( ( wp_doing_cron() || headers_sent() ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
        spp_kick_litespeed_purge_queue();
    }

    spp_custom_log( 'Performed targeted LSCache purge for updated products/categories.' );
}

/**
 * Deliver LSCache's stored purge queue immediately.
 *
 * @return void
 */
function spp_kick_litespeed_purge_queue() {
    if ( class_exists( '\LiteSpeed\Core' ) && method_exists( '\LiteSpeed\Core', 'kick_purge_queue' ) ) {
        \LiteSpeed\Core::kick_purge_queue();
        spp_custom_log( 'Kicked LSCache purge queue via LiteSpeed\\Core::kick_purge_queue().' );
        return;
    }

    // Older LSCache versions: any uncached request to PHP sends the queue.
    $response = wp_remote_get(
        admin_url( 'admin-ajax.php' ),
        array(
            'timeout'   => 10,
            'blocking'  => true,
            'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
        )
    );
    spp_custom_log( 'Kicked LSCache purge queue via loopback (' . ( is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_response_code( $response ) ) . ').' );
}

// Helper function to get products by categories with transient caching
function spp_get_products_by_categories( $category_ids ) {
    if ( ! taxonomy_exists( 'product_cat' ) ) {
        return array();
    }

    $category_ids = array_filter( array_map( 'absint', (array) $category_ids ) );
    if ( empty( $category_ids ) ) {
        return array();
    }

    sort( $category_ids, SORT_NUMERIC );

    // Apply a pending (debounced) invalidation from earlier in this request.
    spp_flush_products_cache_if_dirty();

    // The generation number is part of the key so invalidation works with any
    // object cache backend (Redis/Memcached keep transients outside wp_options).
    $generation    = preg_replace( '/[^A-Za-z0-9]/', '', (string) get_option( 'spp_products_cache_gen', '0' ) );
    $transient_key = 'spp_products_' . $generation . '_' . md5( implode( '_', $category_ids ) );
    $product_ids   = get_transient( $transient_key );

    if ( false === $product_ids || ! is_array( $product_ids ) ) {
        $args = array(
            'post_type'        => 'product',
            // Include unpublished products so they already carry the right state
            // when they are published later. Cron runs logged-out, so WP_Query's
            // default would be "publish" only.
            'post_status'      => array( 'publish', 'private', 'draft', 'pending', 'future' ),
            'posts_per_page'   => -1,
            'fields'           => 'ids',
            'no_found_rows'    => true,
            'suppress_filters' => true,
            'tax_query'      => array(
                array(
                    'taxonomy'         => 'product_cat',
                    'field'            => 'term_id',
                    'terms'            => $category_ids,
                    'include_children' => true, // Include child categories
                ),
            ),
        );

        $query       = new WP_Query( $args );
        $product_ids = array_map( 'intval', $query->posts );
        set_transient( $transient_key, $product_ids, HOUR_IN_SECONDS );
    }

    return array_map( 'intval', $product_ids );
}

/**
 * Is the product in one of the scheduled categories (including child categories)?
 *
 * @param int $product_id Product (parent) ID.
 * @return bool
 */
function spp_is_product_in_scope( $product_id ) {
    $scope = spp_get_scope_term_set();
    if ( empty( $scope ) ) {
        return false;
    }
    $term_ids = function_exists( 'wc_get_product_term_ids' )
        ? wc_get_product_term_ids( (int) $product_id, 'product_cat' )
        : wp_get_post_terms( (int) $product_id, 'product_cat', array( 'fields' => 'ids' ) );
    foreach ( (array) $term_ids as $term_id ) {
        if ( isset( $scope[ (int) $term_id ] ) ) {
            return true;
        }
    }
    return false;
}

/**
 * Selected categories plus all their descendants, as a lookup set. Uses the
 * cached term hierarchy, so it is cheap enough for the purchasable filter.
 *
 * @return array<int,true>
 */
function spp_get_scope_term_set() {
    static $cache = array();
    $options = spp_get_settings();
    $cats    = isset( $options['spp_categories'] ) ? array_filter( array_map( 'absint', (array) $options['spp_categories'] ) ) : array();
    $key     = implode( ',', $cats );
    if ( isset( $cache[ $key ] ) ) {
        return $cache[ $key ];
    }
    $set = array();
    foreach ( $cats as $cat ) {
        $set[ $cat ] = true;
        $children    = get_term_children( $cat, 'product_cat' );
        if ( ! is_wp_error( $children ) ) {
            foreach ( $children as $child ) {
                $set[ (int) $child ] = true;
            }
        }
    }
    $cache[ $key ] = $set;
    return $set;
}

/**
 * Invalidate every cached product list (works with any object cache backend,
 * because the generation number is part of the cache key).
 *
 * @param bool $sweep Also delete stale rows from wp_options (only relevant
 *                    without an external object cache; done on settings save).
 */
function spp_clear_product_transients( $sweep = false ) {
    global $wpdb;

    spp_products_cache_dirty( false );
    // A unique token, not "current + 1": a request still holding an old
    // generation would otherwise write a value another request has already
    // used (and cached a list under), leaving that stale list in place.
    // update_option() also updates this request's cache, so the next lookup
    // here uses the new token.
    update_option( 'spp_products_cache_gen', str_replace( '.', '', uniqid( '', true ) ) . wp_rand( 100, 999 ), false );

    if ( ! $sweep || wp_using_ext_object_cache() || ! isset( $wpdb ) || ! $wpdb instanceof wpdb ) {
        return;
    }

    $transient_like         = $wpdb->esc_like( '_transient_spp_products_' ) . '%';
    $transient_timeout_like = $wpdb->esc_like( '_transient_timeout_spp_products_' ) . '%';

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $transient_like ) );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $transient_timeout_like ) );
}

/**
 * Debounce: product saves/imports only mark the list dirty; the generation is
 * bumped once at shutdown (or right before the list is next read).
 *
 * @param bool|null $set true = mark dirty, false = clear, null = query.
 * @return bool Whether the list is dirty.
 */
function spp_products_cache_dirty( $set = null ) {
    static $dirty = false, $hooked = false;
    if ( true === $set ) {
        $dirty = true;
        if ( ! $hooked ) {
            $hooked = true;
            add_action( 'shutdown', 'spp_flush_products_cache_if_dirty' );
        }
    } elseif ( false === $set ) {
        $dirty = false;
    }
    return $dirty;
}

function spp_flush_products_cache_if_dirty() {
    if ( spp_products_cache_dirty() ) {
        spp_clear_product_transients();
    }
}

// Invalidate cached product lists when a product's categories actually change.
add_action( 'set_object_terms', 'spp_invalidate_transients_on_term_set', 10, 6 );

function spp_invalidate_transients_on_term_set( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
    if ( 'product_cat' !== $taxonomy || 'product' !== get_post_type( (int) $object_id ) ) {
        return;
    }
    $new = array_map( 'intval', (array) $tt_ids );
    $old = array_map( 'intval', (array) $old_tt_ids );
    sort( $new );
    sort( $old );
    if ( $new === $old ) {
        return;
    }
    spp_products_cache_dirty( true );
}

// Invalidate when a product enters/leaves the statuses the list covers.
add_action( 'transition_post_status', 'spp_invalidate_transients_on_status_change', 10, 3 );

function spp_invalidate_transients_on_status_change( $new_status, $old_status, $post ) {
    if ( $new_status === $old_status || ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
        return;
    }
    spp_products_cache_dirty( true );
}

/*
 * Logging.
 *
 * Log lines are stored in a dedicated database table, never in a file, so
 * there is no URL that can serve them (nginx ignores .htaccess, uploads are
 * public, and scanners probe for *.log). They can only be read through the
 * capability- and nonce-checked download on the settings page.
 */

define( 'SPP_DB_VERSION', '2' );
define( 'SPP_LOG_MAX_ROWS', 5000 );

function spp_log_table() {
    global $wpdb;
    return $wpdb->prefix . 'spp_log';
}

/**
 * Create/upgrade the log table and remove the legacy web-accessible log files.
 */
function spp_maybe_install() {
    if ( SPP_DB_VERSION === get_option( 'spp_db_version' ) ) {
        return;
    }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table   = spp_log_table();
    $charset = $wpdb->get_charset_collate();
    dbDelta(
        "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            logged_at datetime NOT NULL,
            message text NOT NULL,
            PRIMARY KEY  (id)
        ) {$charset};"
    );
    spp_remove_legacy_log_files();
    update_option( 'spp_db_version', SPP_DB_VERSION, true );
}
add_action( 'admin_init', 'spp_maybe_install', 5 );

/**
 * Versions <= 1.11 wrote logs to wp-content/uploads/spp-logs/. Delete them.
 */
function spp_remove_legacy_log_files() {
    $uploads = wp_upload_dir( null, false );
    if ( empty( $uploads['basedir'] ) ) {
        return;
    }
    $dir = trailingslashit( $uploads['basedir'] ) . 'spp-logs';
    if ( ! is_dir( $dir ) ) {
        return;
    }
    foreach ( (array) glob( $dir . '/{,.}*', GLOB_BRACE ) as $file ) {
        if ( is_file( $file ) ) {
            @unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
    }
    @rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
}

// Custom logging function
function spp_custom_log( $message ) {
    $options = spp_get_settings();
    $enabled = isset( $options['spp_enable_logging'] ) ? (int) $options['spp_enable_logging'] : 0;
    if ( 1 !== $enabled ) {
        return;
    }

    global $wpdb;
    spp_maybe_install(); // First log line after an upgrade may come from cron.

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
    $ok = $wpdb->insert(
        spp_log_table(),
        array(
            'logged_at' => current_time( 'mysql' ),
            'message'   => substr( (string) $message, 0, 2000 ),
        ),
        array( '%s', '%s' )
    );
    if ( false === $ok ) {
        error_log( '[scheduled-purchasable] Failed to write log entry.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        return;
    }

    // Hard cap on the table size: every 100th row, drop everything older than
    // the newest SPP_LOG_MAX_ROWS (a primary-key range delete). The table can
    // therefore never exceed SPP_LOG_MAX_ROWS + 100 rows x 2000 bytes, no
    // matter what triggers the writes.
    if ( 0 === ( (int) $wpdb->insert_id % 100 ) ) {
        spp_prune_log( (int) $wpdb->insert_id );
    }
}

function spp_prune_log( $max_id = 0 ) {
    global $wpdb;
    $table = spp_log_table();
    if ( $max_id < 1 ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $max_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
    }
    if ( $max_id > SPP_LOG_MAX_ROWS ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $max_id - SPP_LOG_MAX_ROWS ) );
    }
}

/**
 * Number of stored log entries (0 if the table does not exist yet).
 */
function spp_log_count() {
    global $wpdb;
    $table = spp_log_table();
    $wpdb->suppress_errors( true );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
    $wpdb->suppress_errors( false );
    return $count;
}

// Activation and deactivation hooks
register_activation_hook( __FILE__, 'spp_plugin_activate' );
register_deactivation_hook( __FILE__, 'spp_plugin_deactivate' );

function spp_plugin_activate() {
    spp_maybe_install();

    if ( ! spp_is_woocommerce_active() ) {
        return;
    }

    // Purge cache on activation using the targeted purger.
    $options      = spp_get_settings();
    $category_ids = isset( $options['spp_categories'] ) ? array_map( 'absint', (array) $options['spp_categories'] ) : array();
    if ( ! empty( $category_ids ) ) {
        $products = spp_get_products_by_categories( $category_ids );
        spp_purge_litespeed_cache_targeted( $products, $category_ids );
    }

    // Deactivation clears the cron events; restore them for the saved window
    // and catch up if a boundary passed while the plugin was inactive.
    spp_sync_cron_events();
    spp_reconcile();

    spp_custom_log( 'Plugin activated, cache purged and schedule restored.' );
}

function spp_plugin_deactivate() {
    // Clear scheduled events on deactivation
    wp_clear_scheduled_hook( 'spp_make_products_purchasable' );
    wp_clear_scheduled_hook( 'spp_make_products_unpurchasable' );

    spp_custom_log( 'Plugin deactivated and scheduled events cleared' );
}
