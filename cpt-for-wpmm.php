<?php
/**
 * Plugin Name:       CPT for WPMM
 * Plugin URI:        https://example.com
 * Description:       Exposes CPTs, taxonomies, and meta to the WP REST API and serves a dynamic manifest for React Native app discovery.
 * Version:           1.0.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:
 * License:           GPL-2.0-or-later
 * Text Domain:       cpt-for-wpmm
 */

declare( strict_types=1 );

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPMM_VERSION', '1.0.0' );
define( 'WPMM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPMM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Main plugin class — singleton loader.
 *
 * Loaded on plugins_loaded so optional integrations (WooCommerce, ACF) are
 * already registered before we snapshot capabilities in the manifest.
 */
final class WPMM_Plugin {

	private static ?WPMM_Plugin $instance = null;

	/**
	 * Entry point — called by the plugins_loaded action.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->load_includes();
		$this->register_hooks();
	}

	/**
	 * Require each concern's file. Each file is responsible for its own hook
	 * registrations; this method is purely a loader.
	 */
	private function load_includes(): void {
		require_once WPMM_PLUGIN_DIR . 'includes/wpmm-cpt.php';
		require_once WPMM_PLUGIN_DIR . 'includes/wpmm-taxonomies.php';
		require_once WPMM_PLUGIN_DIR . 'includes/wpmm-meta.php';
		// CPT Creator: dynamic registration + admin UI for wpmm_registered_cpts.
		// Must load before the manifest so wpmm_get_registered_cpts() is available.
		require_once WPMM_PLUGIN_DIR . 'includes/wpmm-cpt-creator.php';
		require_once WPMM_PLUGIN_DIR . 'includes/wpmm-manifest.php';
		require_once WPMM_PLUGIN_DIR . 'includes/wpmm-admin.php';
		// Bricks Builder compat: only load when Bricks is active.
		// BRICKS_VERSION is defined in Bricks' main plugin file, which is included
		// before plugins_loaded fires (plugin files load alphabetically and 'bricks'
		// precedes 'cpt-for-wpmm'), so this check is reliable here.
		if ( defined( 'BRICKS_VERSION' ) ) {
			require_once WPMM_PLUGIN_DIR . 'includes/wpmm-bricks-compat.php';
		}
	}

	/**
	 * Register plugin-level hooks that don't belong in any single concern file.
	 */
	private function register_hooks(): void {
		add_filter( 'upload_mimes', 'wpmm_allowed_mime_types' );
	}
}

/**
 * Filter allowed MIME types to ensure standard image formats are always
 * permitted for users who have file upload capability.
 *
 * Hooked to upload_mimes — only modifies the list for users with upload_files.
 *
 * @param  array<string,string> $mimes Existing mime-type map.
 * @return array<string,string>
 */
function wpmm_allowed_mime_types( array $mimes ): array {
	if ( ! current_user_can( 'upload_files' ) ) {
		return $mimes;
	}

	$mimes['jpg|jpeg|jpe'] = 'image/jpeg';
	$mimes['png']          = 'image/png';
	$mimes['webp']         = 'image/webp';
	$mimes['gif']          = 'image/gif';

	return $mimes;
}

add_action(
	'plugins_loaded',
	function () {
		WPMM_Plugin::instance();
	}
);
