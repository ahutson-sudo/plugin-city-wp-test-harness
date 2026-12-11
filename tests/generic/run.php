<?php
/**
 * Generic WordPress/WooCommerce/plugin smoke tests.
 *
 * Plugin-specific behaviour does not belong here.
 *
 * @package PluginCity\Harness
 */

require_once dirname( __DIR__ ) . '/helpers/load.php';

use function PluginCity\Harness\add_order_shipping;
use function PluginCity\Harness\admin_http;
use function PluginCity\Harness\assert_same;
use function PluginCity\Harness\assert_true;
use function PluginCity\Harness\clear_error_logs;
use function PluginCity\Harness\create_customer;
use function PluginCity\Harness\create_order;
use function PluginCity\Harness\create_simple_product;
use function PluginCity\Harness\create_variable_product;
use function PluginCity\Harness\ensure_basic_shipping;
use function PluginCity\Harness\error_log_contents;
use function PluginCity\Harness\finish;
use function PluginCity\Harness\hpos_mode_problems;
use function PluginCity\Harness\hpos_mode_summary;
use function PluginCity\Harness\hpos_order_storage;
use function PluginCity\Harness\requested_hpos_mode;
use function PluginCity\Harness\internal_http;
use function PluginCity\Harness\is_admin_screen;
use function PluginCity\Harness\logs_contain_fatal;
use function PluginCity\Harness\extra_plugin_slug;
use function PluginCity\Harness\mounted_plugin_slug;
use function PluginCity\Harness\plugin_basename_from_slug;
use function PluginCity\Harness\suite;

if ( ! function_exists( 'is_plugin_active' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

$slug     = mounted_plugin_slug();
$basename = plugin_basename_from_slug( $slug );
$hpos_mode = requested_hpos_mode();

suite( 'WordPress boots' );
assert_true( is_blog_installed(), 'WordPress is installed' );
assert_true( '' !== get_bloginfo( 'name' ), 'WordPress returns a site name' );
assert_true( false !== get_option( 'siteurl' ), 'siteurl option is readable' );

suite( 'WooCommerce activates' );
assert_true( class_exists( 'WooCommerce' ), 'WooCommerce class is available' );
assert_true( is_plugin_active( 'woocommerce/woocommerce.php' ), 'WooCommerce plugin is active' );
assert_true( function_exists( 'wc_create_order' ), 'WooCommerce order API is available' );

suite( 'Plugin is active' );
assert_true( is_plugin_active( $basename ), $slug . ' is active' );
assert_true( is_dir( WP_PLUGIN_DIR . '/' . $slug ) || file_exists( WP_PLUGIN_DIR . '/' . $basename ), 'Plugin files are mounted' );

$extra_slug = extra_plugin_slug();
if ( '' !== $extra_slug ) {
	$extra_basename = plugin_basename_from_slug( $extra_slug );
	assert_true( is_plugin_active( $extra_basename ), $extra_slug . ' extra plugin is active' );
	assert_true(
		is_dir( WP_PLUGIN_DIR . '/' . $extra_slug ) || file_exists( WP_PLUGIN_DIR . '/' . $extra_basename ),
		'Extra plugin files are mounted'
	);
}

suite( 'HPOS mode' );
$hpos_problems = hpos_mode_problems( $hpos_mode );
$hpos_label    = 'disabled' === $hpos_mode ? 'HPOS is disabled as requested' : 'HPOS is enabled as requested';
assert_true( ! $hpos_problems, $hpos_label . ( $hpos_problems ? ' (' . implode( '; ', $hpos_problems ) . ')' : '' ) );
echo '  INFO  ' . hpos_mode_summary( $hpos_mode ) . PHP_EOL;

suite( 'Admin and storefront HTTP' );
clear_error_logs();
$login = internal_http( '/wp-login.php' );
assert_true( ! $login['error'], 'wp-login.php request succeeded' . ( $login['message'] ? ' (' . $login['message'] . ')' : '' ) );
assert_same( 200, $login['code'], 'wp-login.php returns HTTP 200' );

$admin = internal_http( '/wp-admin/' );
assert_true( ! $admin['error'], 'wp-admin request succeeded' );
assert_true( in_array( $admin['code'], array( 200, 301, 302 ), true ), 'wp-admin responds (200 or redirect)' );

// Anonymously, the line above only ever gets the login redirect, so no admin
// screen is built and admin_notices never fires. Sign in so the admin-only
// hooks actually run.
//
// A freshly installed WooCommerce sends the first admin page view to its setup
// wizard, which is why the dashboard is allowed to redirect here. Clearing the
// transient removes the usual cause, but the exact behaviour moves between
// WooCommerce versions and the matrix spans several, so the strict "a real
// admin screen rendered" assertion goes on a screen WooCommerce leaves alone.
delete_transient( '_wc_activation_redirect' );

$dashboard = admin_http( '/wp-admin/' );
assert_true( ! $dashboard['error'], 'Signed-in dashboard request succeeded' . ( $dashboard['message'] ? ' (' . $dashboard['message'] . ')' : '' ) );
assert_true( in_array( $dashboard['code'], array( 200, 301, 302 ), true ), 'Dashboard responds for a signed-in admin (HTTP ' . $dashboard['code'] . ')' );

$plugins_screen = admin_http( '/wp-admin/plugins.php' );
assert_true( is_admin_screen( $plugins_screen ), 'Plugins screen renders for a signed-in admin (HTTP ' . $plugins_screen['code'] . ')' );

$settings_screen = admin_http( '/wp-admin/options-general.php' );
assert_true( is_admin_screen( $settings_screen ), 'Settings screen renders for a signed-in admin (HTTP ' . $settings_screen['code'] . ')' );

$home = internal_http( '/' );
assert_true( ! $home['error'], 'Storefront request succeeded' . ( $home['message'] ? ' (' . $home['message'] . ')' : '' ) );
assert_true( in_array( $home['code'], array( 200, 301, 302 ), true ), 'Storefront responds without a server error' );

suite( 'Bootstrap error log' );
assert_true( ! logs_contain_fatal(), 'No PHP fatal or parse error after HTTP bootstrap' );
$log = error_log_contents();
assert_true( ! str_contains( $log, 'Stack trace' ) || ! logs_contain_fatal(), 'Error log has no fatal stack traces' );

suite( 'WooCommerce order creation' );
$customer_id = create_customer();
assert_true( $customer_id > 0, 'Test customer created' );

$simple = create_simple_product(
	array(
		'name'  => 'Harness catalog item',
		'price' => '9.50',
	)
);
assert_true( $simple->get_id() > 0, 'Simple product created' );

$variable = create_variable_product( array( 'name' => 'Harness variable item' ) );
assert_true( $variable->get_id() > 0, 'Variable product created' );
assert_true( count( $variable->get_children() ) >= 2, 'Variable product has variations' );

$zone_id = ensure_basic_shipping();
assert_true( $zone_id > 0, 'Shipping zone created' );

$order = create_order(
	array(
		'product'     => $simple,
		'customer_id' => $customer_id,
		'status'      => 'processing',
	)
);
add_order_shipping( $order );
$order = wc_get_order( $order->get_id() );

assert_true( $order instanceof WC_Order, 'Order was created' );
assert_true( $order->get_id() > 0, 'Order has an id' );
assert_true( count( $order->get_items() ) > 0, 'Order contains a line item' );
assert_true( (float) $order->get_total() > 0, 'Order total is calculated' );

$reloaded = wc_get_order( $order->get_id() );
assert_true( $reloaded instanceof WC_Order, 'Order is readable through WooCommerce CRUD' );
assert_same( $order->get_id(), $reloaded->get_id(), 'Reloaded order matches the created id' );

// The first check ran before anything signed in to an admin screen or created
// an order, which is where WooCommerce's own first-run work happens. Ask again
// now, and ask the database where the order actually went.
suite( 'HPOS mode still holds' );
$hpos_problems = hpos_mode_problems( $hpos_mode );
assert_true( ! $hpos_problems, 'HPOS mode is still ' . $hpos_mode . ' after the admin requests and order creation' . ( $hpos_problems ? ' (' . implode( '; ', $hpos_problems ) . ')' : '' ) );

$hpos_storage = hpos_order_storage( $order->get_id() );
if ( 'disabled' === $hpos_mode ) {
	assert_same( 'posts', $hpos_storage, 'The order was stored in the posts tables only' );
} else {
	assert_true( in_array( $hpos_storage, array( 'hpos', 'both' ), true ), 'The order was stored in the HPOS tables (found: ' . $hpos_storage . ')' );
}

finish();
