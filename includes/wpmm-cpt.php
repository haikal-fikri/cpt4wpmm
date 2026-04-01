<?php
/**
 * Custom Post Types — cpt-for-wpmm
 *
 * Register project-specific CPTs here. Set show_in_rest: true and
 * supports: ['custom-fields'] on each one so the REST API and manifest
 * pick them up automatically.
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Add register_post_type() calls inside this function.
function wpmm_register_cpts(): void {
}
add_action( 'init', 'wpmm_register_cpts' );
