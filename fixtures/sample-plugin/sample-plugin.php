<?php
/**
 * Plugin Name: Sample Plugin
 * Description: Fixture plugin used to self-test the Plugin City harness.
 * Version: 1.0.0
 * Requires PHP: 8.1
 */

defined( 'ABSPATH' ) || exit;

// Real plugins declare this, and it is what lets WooCommerce switch HPOS on by
// itself for a shop it considers new. The fixture does the same so the harness
// is tested against that behaviour rather than around it.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);
