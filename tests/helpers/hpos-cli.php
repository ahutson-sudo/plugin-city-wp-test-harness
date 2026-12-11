<?php
/**
 * Apply HPOS_MODE during install. Loaded with: wp eval-file
 *
 * Exits non-zero when the mode cannot be applied, so install stops before any
 * test runs against the wrong order storage.
 *
 * @package PluginCity\Harness
 */

require_once __DIR__ . '/load.php';

if ( ! class_exists( 'WooCommerce' ) ) {
	fwrite( STDERR, "WooCommerce is not active; cannot apply HPOS mode.\n" );
	exit( 1 );
}

try {
	PluginCity\Harness\apply_hpos_mode();
} catch ( \Throwable $e ) {
	fwrite( STDERR, 'HPOS MODE NOT APPLIED: ' . $e->getMessage() . PHP_EOL );
	exit( 1 );
}

echo 'HPOS ' . ( PluginCity\Harness\hpos_is_enabled() ? 'enabled' : 'disabled' ) . ' (' . PluginCity\Harness\hpos_mode_summary() . ')' . PHP_EOL;
