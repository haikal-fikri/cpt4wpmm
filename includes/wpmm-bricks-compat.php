<?php
/**
 * Bricks Builder compatibility — cpt-for-wpmm
 *
 * Only loaded when BRICKS_VERSION is defined (see cpt-for-wpmm.php).
 *
 * WHAT THIS FILE DOES
 * ─────────────────────────────────────────────────────────────────────────────
 * Bricks Builder already reads post meta via {cf_<key>} dynamic data tags
 * natively — any meta key stored via get_post_meta() works automatically.
 *
 * What this file adds is *discoverability*: WPMM-managed fields are formally
 * registered in the Bricks Dynamic Data tag list under the group
 * "CPT for WPMM", so they appear by name in the Bricks builder dropdown
 * instead of requiring the designer to know the exact meta key.
 *
 * CONTEXT VALUES
 *   `text`  — most field types; Bricks renders the stored value as a string.
 *   `image` — image and gallery field types; Bricks treats the value as an
 *             attachment ID and renders the full <img> element.
 *
 * HOOK TIMING
 *   Priority 20 on `init` — after CPT/meta registration at priority 10, so the
 *   field definitions in wpmm_registered_cpts are already in place when we
 *   iterate them here.
 * ─────────────────────────────────────────────────────────────────────────────
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register WPMM-managed fields as Bricks dynamic data tags.
 *
 * Hooked at init priority 20 so CPTs and meta are already registered (priority 10).
 * The `bricks/dynamic_tags_list` filter is Bricks' public API for adding custom
 * tags to the Dynamic Data picker; `{cf_*}` tags are natively rendered by Bricks
 * so no render filter is needed here.
 *
 * Bricks Builder compat: adds WPMM field definitions to the Dynamic Data
 * dropdown under the "CPT for WPMM" group, making them discoverable for
 * designers without requiring knowledge of the raw meta key names.
 */
function wpmm_register_bricks_dynamic_tags(): void {
	// Guard: this function is only registered when BRICKS_VERSION is defined,
	// but the double-check is cheap defensive programming.
	if ( ! defined( 'BRICKS_VERSION' ) ) {
		return;
	}

	add_filter(
		'bricks/dynamic_tags_list',
		function ( array $tags ): array {
			$cpts = function_exists( 'wpmm_get_registered_cpts' ) ? wpmm_get_registered_cpts() : array();

			foreach ( $cpts as $cpt_slug => $cpt_config ) {
				$fields = $cpt_config['fields'] ?? array();

				foreach ( $fields as $field ) {
					if ( empty( $field['key'] ) ) {
						continue;
					}

					// image and gallery fields contain attachment IDs. Registering
					// them with context 'image' tells Bricks to render them via its
					// image pipeline (<img> with srcset) rather than as a raw number.
					$context = in_array( $field['type'] ?? 'text', array( 'image', 'gallery' ), true )
						? 'image'
						: 'text';

					$tags[] = array(
						// {cf_<key>} is Bricks' built-in prefix for custom field values.
						'name'    => '{cf_' . $field['key'] . '}',
						'label'   => ! empty( $field['label'] ) ? $field['label'] : $field['key'],
						'group'   => __( 'CPT for WPMM', 'cpt-for-wpmm' ),
						'context' => $context,
					);
				}
			}

			return $tags;
		}
	);
}
add_action( 'init', 'wpmm_register_bricks_dynamic_tags', 20 );
