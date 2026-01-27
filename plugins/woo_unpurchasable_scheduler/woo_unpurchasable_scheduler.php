<?php
/**
 * Plugin Name: WooWindow
 * Description: Schedule when WooCommerce products are purchasable by category. Set a time window, and products automatically become purchasable/unpurchasable. Includes LiteSpeed Cache purging.
 * Version: 1.10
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

    $start_dt = '' !== $start_value ? DateTime::createFromFormat( 'Y-m-d\TH:i', $start_value, $timezone ) : false;
    $end_dt   = '' !== $end_value ? DateTime::createFromFormat( 'Y-m-d\TH:i', $end_value, $timezone ) : false;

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

    foreach ( $products as $product_id ) {
        $status_raw = get_post_meta( (int) $product_id, '_spp_purchasable_status', true );

        if ( '' === $status_raw || null === $status_raw ) {
            $counts['unset']++;
            continue;
        }

        $status = strtolower( (string) $status_raw );

        if ( in_array( $status, array( 'true', 'yes', '1' ), true ) ) {
            $counts['purchasable']++;
        } elseif ( in_array( $status, array( 'false', 'no', '0' ), true ) ) {
            $counts['unpurchasable']++;
        } else {
            $counts['unset']++;
        }
    }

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

    $start_dt = '' !== $start_raw ? DateTime::createFromFormat( 'Y-m-d\TH:i', $start_raw, $timezone ) : false;
    $end_dt   = '' !== $end_raw ? DateTime::createFromFormat( 'Y-m-d\TH:i', $end_raw, $timezone ) : false;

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
    $log_file            = spp_get_log_file_path();
    $log_exists          = $logging_enabled && is_string( $log_file ) && '' !== $log_file && file_exists( $log_file );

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
        echo esc_html__( 'Log file:', 'scheduled-purchasable' ) . ' ';
        if ( $log_exists ) {
            $download_url = wp_nonce_url(
                admin_url( 'admin-post.php?action=spp_download_log' ),
                'spp_download_log'
            );
            echo esc_html__( 'Available', 'scheduled-purchasable' ) . ' ';
            echo '<a class="button button-secondary" href="' . esc_url( $download_url ) . '">' . esc_html__( 'Download Log', 'scheduled-purchasable' ) . '</a>';
        } elseif ( $logging_enabled ) {
            echo esc_html__( 'Logging is enabled but no log file was found yet.', 'scheduled-purchasable' );
        } else {
            echo esc_html__( 'Logging is disabled.', 'scheduled-purchasable' );
        }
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

        foreach ( $products as $product_id ) {
            // Use WooCommerce-style values but keep backward compatibility in the reader.
            $status = $purchasable ? 'yes' : 'no';
            update_post_meta( $product_id, '_spp_purchasable_status', $status );
            $action = $purchasable ? 'purchasable' : 'unpurchasable';
            spp_custom_log( 'Product ID ' . $product_id . ' set to ' . $action . '.' );
        }

        // Purge LSCache in a targeted way so scheduled changes are visible immediately.
        spp_purge_litespeed_cache_targeted( $products, $category_ids );
        spp_record_last_run( (bool) $purchasable, (string) $context, $category_ids, count( $products ) );
    }
}

// Consolidated settings-update hook.
add_action( 'update_option_spp_settings', 'spp_on_settings_update', 10, 2 );
add_action( 'admin_post_spp_download_log', 'spp_handle_log_download' );

function spp_on_settings_update( $old_value, $new_value ) {
    spp_reset_settings_cache();
    spp_clear_product_transients();
    spp_custom_log( 'Cleared product transients after settings update.' );
    spp_cleanup_meta_on_settings_update( $old_value, $new_value );
    spp_schedule_events( $old_value, $new_value );
}

/**
 * Handle authenticated log downloads from the admin UI.
 *
 * @return void
 */
function spp_handle_log_download() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have permission to download this log.', 'scheduled-purchasable' ) );
    }

    check_admin_referer( 'spp_download_log' );

    $log_file = spp_get_log_file_path();

    if ( ! is_string( $log_file ) || '' === $log_file || ! file_exists( $log_file ) ) {
        wp_die( esc_html__( 'Log file not found.', 'scheduled-purchasable' ) );
    }

    nocache_headers();
    header( 'Content-Type: text/plain; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="woowindow.log"' );
    header( 'Content-Length: ' . (string) filesize( $log_file ) );

    readfile( $log_file );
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
    $start_datetime = DateTime::createFromFormat( 'Y-m-d\TH:i', $start_value, $timezone );
    $end_datetime   = DateTime::createFromFormat( 'Y-m-d\TH:i', $end_value, $timezone );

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
        spp_make_products_purchasable_or_unpurchasable( true, null, 'schedule' );
        wp_schedule_single_event( $end_timestamp, 'spp_make_products_unpurchasable' );
        spp_custom_log( 'Scheduled unpurchasable event at ' . wp_date( 'Y-m-d H:i:s', $end_timestamp ) );
        return;
    }

    // If the window has already ended, enforce the end state.
    if ( $end_timestamp <= $now ) {
        spp_custom_log( 'Scheduled window is entirely in the past; applying unpurchasable state immediately.' );
        spp_make_products_purchasable_or_unpurchasable( false, null, 'schedule' );
        return;
    }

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
    spp_make_products_purchasable_or_unpurchasable( true, null, 'scheduled' );
}

// Scheduled end event callback
function spp_scheduled_make_products_unpurchasable() {
    spp_custom_log( 'Executing scheduled spp_make_products_unpurchasable at ' . wp_date( 'Y-m-d H:i:s' ) );
    spp_make_products_purchasable_or_unpurchasable( false, null, 'scheduled' );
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
        return $is_purchasable;
    }

    $status = strtolower( (string) $status_raw );

    // Support both legacy ('true'/'false') and Woo-style ('yes'/'no') values.
    if ( in_array( $status, array( 'true', 'yes', '1' ), true ) ) {
        return true;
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
        clean_post_cache( $product_id );
        wp_cache_delete( $product_id, 'posts' );
        wp_cache_delete( $product_id, 'post_meta' );
        update_meta_cache( 'post', array( $product_id ) );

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
        $purge_tag( 'product' );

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
        $purge_tag( 'product_cat' );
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

    // Purge LSCache object cache entries. On some installations, the UI button
    // appears to use direct class calls rather than action hooks, so we do both.
    spp_diag_log( 'litespeed_purge_all_object listeners: ' . (int) has_action( 'litespeed_purge_all_object' ) );
    do_action( 'litespeed_purge_all_object' );

    spp_custom_log( 'Performed targeted LSCache purge for updated products/categories.' );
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

    $transient_key = 'spp_products_' . md5( implode( '_', $category_ids ) );
    $product_ids = get_transient( $transient_key );

    if ( false === $product_ids ) {
        $args = array(
            'post_type'      => 'product',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'tax_query'      => array(
                array(
                    'taxonomy'         => 'product_cat',
                    'field'            => 'term_id',
                    'terms'            => $category_ids,
                    'include_children' => true, // Include child categories
                ),
            ),
        );

        $query = new WP_Query( $args );
        $product_ids = $query->posts;
        set_transient( $transient_key, $product_ids, HOUR_IN_SECONDS );
    }

    return $product_ids;
}

/**
 * Clear all cached product query transients for this plugin.
 *
 * These are stored as options with names like:
 * - _transient_spp_products_<hash>
 * - _transient_timeout_spp_products_<hash>
 */
function spp_clear_product_transients() {
    global $wpdb;

    if ( ! isset( $wpdb ) || ! $wpdb instanceof wpdb ) {
        return;
    }

    $transient_like         = $wpdb->esc_like( '_transient_spp_products_' ) . '%';
    $transient_timeout_like = $wpdb->esc_like( '_transient_timeout_spp_products_' ) . '%';

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $transient_like ) );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $transient_timeout_like ) );
}

// Invalidate cached product lists when product categories change.
add_action( 'set_object_terms', 'spp_invalidate_transients_on_term_set', 10, 6 );

function spp_invalidate_transients_on_term_set( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
    if ( 'product_cat' !== $taxonomy ) {
        return;
    }

    if ( 'product' !== get_post_type( (int) $object_id ) ) {
        return;
    }

    spp_clear_product_transients();
    spp_custom_log( 'Cleared product transients after product_cat term set for product ID ' . (int) $object_id . '.' );
}

// Invalidate cached product lists when products are saved.
add_action( 'save_post_product', 'spp_invalidate_transients_on_product_save', 10, 3 );

function spp_invalidate_transients_on_product_save( $post_id, $post, $update ) {
    if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
        return;
    }

    spp_clear_product_transients();
    spp_custom_log( 'Cleared product transients after saving product ID ' . (int) $post_id . '.' );
}

// Custom logging function
function spp_custom_log( $message ) {
    $options = spp_get_settings();
    $enabled = isset( $options['spp_enable_logging'] ) ? (int) $options['spp_enable_logging'] : 0;

    // Check if logging is enabled
    if ( 1 === $enabled ) {
        $log_dir  = spp_get_log_dir();
        $log_file = spp_get_log_file_path();

        if ( ! is_string( $log_dir ) || '' === $log_dir || ! wp_mkdir_p( $log_dir ) ) {
            error_log( '[scheduled-purchasable] Failed to create log directory: ' . $log_dir ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return;
        }

        // Reduce the chance of direct access on Apache-based hosts.
        $htaccess_path = trailingslashit( $log_dir ) . '.htaccess';
        if ( ! file_exists( $htaccess_path ) ) {
            file_put_contents( $htaccess_path, "Deny from all\n", LOCK_EX );
        }

        // Prevent directory listing.
        $index_path = trailingslashit( $log_dir ) . 'index.php';
        if ( ! file_exists( $index_path ) ) {
            file_put_contents( $index_path, "<?php\n// Silence is golden.\n", LOCK_EX );
        }

        // Simple rotation: keep the main log under ~5MB.
        if ( is_string( $log_file ) && '' !== $log_file && file_exists( $log_file ) && filesize( $log_file ) > 5 * MB_IN_BYTES ) {
            $rotated = trailingslashit( $log_dir ) . 'spp-' . wp_hash( 'spp_log_salt' ) . '-' . wp_date( 'Ymd-His' ) . '.log';
            @rename( $log_file, $rotated );
        }

        // Create a timestamp using WordPress time zone.
        $time_stamp = wp_date( 'Y-m-d H:i:s' );

        // Format the log message.
        $log_message = '[' . $time_stamp . '] ' . $message . PHP_EOL;

        // Append the log message to the log file.
        $result = ( is_string( $log_file ) && '' !== $log_file )
            ? file_put_contents( $log_file, $log_message, FILE_APPEND | LOCK_EX )
            : false;

        if ( false === $result ) {
            error_log( '[scheduled-purchasable] Failed to write to log file: ' . $log_file ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }
}

/**
 * Get the log directory path.
 *
 * @return string
 */
function spp_get_log_dir() {
    $uploads = wp_upload_dir();
    return trailingslashit( $uploads['basedir'] ) . 'spp-logs';
}

/**
 * Get the salted log file path.
 *
 * @return string
 */
function spp_get_log_file_path() {
    $log_dir = spp_get_log_dir();
    return trailingslashit( $log_dir ) . 'spp-' . wp_hash( 'spp_log_salt' ) . '.log';
}

// Activation and deactivation hooks
register_activation_hook( __FILE__, 'spp_plugin_activate' );
register_deactivation_hook( __FILE__, 'spp_plugin_deactivate' );

function spp_plugin_activate() {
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
    spp_custom_log( 'Plugin activated and cache purged.' );
}

function spp_plugin_deactivate() {
    // Clear scheduled events on deactivation
    wp_clear_scheduled_hook( 'spp_make_products_purchasable' );
    wp_clear_scheduled_hook( 'spp_make_products_unpurchasable' );

    spp_custom_log( 'Plugin deactivated and scheduled events cleared' );
}
