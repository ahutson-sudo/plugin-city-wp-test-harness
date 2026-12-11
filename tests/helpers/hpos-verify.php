<?php
/**
 * Check that the site is still in HPOS_MODE. Loaded with: wp eval-file
 *
 * Prints one line either way and exits non-zero on a mismatch. The harness runs
 * it between phases, so a job that quietly left the requested mode fails with
 * the phase that did it, instead of passing as a different configuration.
 *
 * Usage: wp eval-file hpos-verify.php [label]
 *
 * @package PluginCity\Harness
 */

require_once __DIR__ . '/load.php';

$pc_label = isset( $args[0] ) ? (string) $args[0] : 'check';

if ( ! class_exists( 'WooCommerce' ) ) {
	fwrite( STDERR, "HPOS MODE UNVERIFIED ({$pc_label}): WooCommerce is not active.\n" );
	exit( 1 );
}

try {
	$pc_problems = PluginCity\Harness\hpos_mode_problems();
	$pc_summary  = PluginCity\Harness\hpos_mode_summary();
} catch ( \Throwable $e ) {
	fwrite( STDERR, "HPOS MODE UNVERIFIED ({$pc_label}): " . $e->getMessage() . PHP_EOL );
	exit( 1 );
}

if ( $pc_problems ) {
	fwrite( STDERR, "HPOS MODE VIOLATED ({$pc_label}): " . implode( '; ', $pc_problems ) . " [{$pc_summary}]" . PHP_EOL );
	exit( 1 );
}

echo "HPOS mode holds ({$pc_label}): {$pc_summary}" . PHP_EOL;
