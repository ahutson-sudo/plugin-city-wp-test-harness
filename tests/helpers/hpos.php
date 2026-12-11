<?php
/**
 * High-Performance Order Storage helpers.
 *
 * HPOS_MODE is a promise about which table orders live in. These helpers set it
 * explicitly, and read it back from the database rather than from anything
 * WooCommerce caches, so a run can say whether the promise held.
 *
 * @package PluginCity\Harness
 */

namespace PluginCity\Harness;

/**
 * Enable HPOS using WooCommerce options.
 */
function enable_hpos(): void {
	update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
	update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
	update_option( 'woocommerce_feature_custom_order_tables_enabled', 'yes' );
}

/**
 * Disable HPOS using WooCommerce options.
 */
function disable_hpos(): void {
	update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
	update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
	update_option( 'woocommerce_feature_custom_order_tables_enabled', 'no' );
}

/**
 * Whether HPOS is currently in use.
 */
function hpos_is_enabled(): bool {
	if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) ) {
		return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	return 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' );
}

/**
 * Normalise a requested mode. An empty request means the default, "enabled";
 * anything else that is not a known mode is an error, not a silent "enabled".
 *
 * @param string|null $mode Requested mode, or null to read HPOS_MODE.
 * @throws \InvalidArgumentException For an unknown mode.
 */
function requested_hpos_mode( ?string $mode = null ): string {
	$mode = trim( $mode ?? (string) getenv( 'HPOS_MODE' ) );
	if ( '' === $mode ) {
		return 'enabled';
	}
	if ( 'enabled' !== $mode && 'disabled' !== $mode ) {
		throw new \InvalidArgumentException( "HPOS_MODE must be 'enabled' or 'disabled' (got '{$mode}')." );
	}

	return $mode;
}

/**
 * A raw option value, straight from the database.
 *
 * get_option() answers from the object cache and from alloptions, and the
 * question here is what WooCommerce will read on the next request.
 *
 * @param string $name Option name.
 * @return string|null Null when the option row does not exist.
 */
function hpos_raw_option( string $name ): ?string {
	global $wpdb;

	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return null === $value ? null : (string) $value;
}

/**
 * Where an order actually lives right now.
 *
 * @param int $order_id Order id.
 * @return string "hpos" (custom table only), "posts" (posts table only),
 *                "both" (synced to both), or "none".
 */
function hpos_order_storage( int $order_id ): string {
	global $wpdb;

	$table = $wpdb->prefix . 'wc_orders';
	$in_hpos = false;
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$in_hpos = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d", $order_id ) ) > 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	$in_posts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID = %d AND post_type = 'shop_order'", $order_id ) ) > 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	if ( $in_hpos && $in_posts ) {
		return 'both';
	}
	if ( $in_hpos ) {
		return 'hpos';
	}

	return $in_posts ? 'posts' : 'none';
}

/**
 * Why the running site is not in the requested mode. Empty means it is.
 *
 * Checks what is stored and what WooCommerce believes it is doing; the two
 * disagreeing is itself a problem worth reporting.
 *
 * @param string|null $mode Requested mode, or null to read HPOS_MODE.
 * @return string[]
 */
function hpos_mode_problems( ?string $mode = null ): array {
	$mode     = requested_hpos_mode( $mode );
	$expected = 'enabled' === $mode ? 'yes' : 'no';
	$problems = array();

	$stored = hpos_raw_option( 'woocommerce_custom_orders_table_enabled' );
	if ( $expected !== $stored ) {
		$problems[] = "woocommerce_custom_orders_table_enabled is " . var_export( $stored, true ) . ", expected '{$expected}'";
	}

	if ( hpos_is_enabled() !== ( 'enabled' === $mode ) ) {
		$problems[] = 'WooCommerce reports order storage as ' . ( hpos_is_enabled() ? 'HPOS' : 'legacy posts' ) . ", expected " . ( 'enabled' === $mode ? 'HPOS' : 'legacy posts' );
	}

	if ( 'disabled' === $mode ) {
		$sync = hpos_raw_option( 'woocommerce_custom_orders_table_data_sync_enabled' );
		if ( 'yes' === $sync ) {
			$problems[] = 'woocommerce_custom_orders_table_data_sync_enabled is yes while HPOS is off';
		}
	}

	return $problems;
}

/**
 * One line that says what was asked for and what is true, for the log.
 *
 * @param string|null $mode Requested mode, or null to read HPOS_MODE.
 */
function hpos_mode_summary( ?string $mode = null ): string {
	return sprintf(
		'requested=%s woocommerce_custom_orders_table_enabled=%s data_sync=%s woocommerce_reports=%s',
		requested_hpos_mode( $mode ),
		var_export( hpos_raw_option( 'woocommerce_custom_orders_table_enabled' ), true ),
		var_export( hpos_raw_option( 'woocommerce_custom_orders_table_data_sync_enabled' ), true ),
		hpos_is_enabled() ? 'HPOS' : 'legacy posts'
	);
}

/**
 * Run WooCommerce's pending "newly installed" work now.
 *
 * A fresh WooCommerce install queues woocommerce_newly_installed for the first
 * admin_init, and one of its handlers turns HPOS on for a new shop whose
 * plugins all declare compatibility. Which request is "first" depends on the
 * WP-CLI version, so the mode used to be set before or after WooCommerce
 * overwrote it, depending on the image tag. Running it here, before the mode is
 * applied, makes the order the same everywhere.
 *
 * @param string $mode Requested mode.
 */
function settle_new_install_hooks( string $mode ): void {
	if ( ! class_exists( '\WC_Install' ) || 'yes' !== hpos_raw_option( 'woocommerce_newly_installed' ) ) {
		return;
	}

	// Belt and braces: the handler is about to run on a shop that is being told
	// to be legacy, so say so rather than rely on the writes below winning.
	if ( 'disabled' === $mode ) {
		add_filter( 'woocommerce_enable_hpos_by_default_for_new_shops', '__return_false' );
	}
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'woocommerce_newly_installed', 'options' );
	\WC_Install::newly_installed();
	if ( 'disabled' === $mode ) {
		remove_filter( 'woocommerce_enable_hpos_by_default_for_new_shops', '__return_false' );
	}
}

/**
 * Apply HPOS_MODE from the environment, then prove it took.
 *
 * @param string|null $mode Requested mode, or null to read HPOS_MODE.
 * @throws \RuntimeException When the site is not in the requested mode afterwards.
 */
function apply_hpos_mode( ?string $mode = null ): void {
	$mode = requested_hpos_mode( $mode );

	settle_new_install_hooks( $mode );

	if ( 'disabled' === $mode ) {
		disable_hpos();
	} else {
		enable_hpos();
	}

	wp_cache_delete( 'alloptions', 'options' );
	$problems = hpos_mode_problems( $mode );
	if ( $problems ) {
		throw new \RuntimeException( "HPOS mode '{$mode}' did not take: " . implode( '; ', $problems ) );
	}
}
