<?php
/**
 * Taxonomies — cpt-for-wpmm
 *
 * Register project-specific taxonomies here. Set show_in_rest: true on each
 * one so the REST API and manifest pick them up automatically.
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Add register_taxonomy() calls inside this function.
function wpmm_register_taxonomies(): void {
}
add_action( 'init', 'wpmm_register_taxonomies' );
