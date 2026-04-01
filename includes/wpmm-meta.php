<?php
/**
 * Meta field registration — cpt-for-wpmm
 *
 * Add field definitions to wpmm_get_meta_registry() below. Each entry is
 * automatically registered via register_post_meta() and surfaced in the
 * manifest endpoint — no further wiring needed.
 *
 * Supported 'type' values (manifest vocabulary):
 *   text | textarea | url | number | boolean | image | gallery | date | select
 *
 * For 'select', include an 'options' array.
 * For 'image', the stored value is a single attachment ID (integer).
 * For 'gallery', the stored value is an ordered array of attachment IDs.
 *
 * Example entry:
 *
 *   'my_cpt' => array(
 *       'project_url' => array(
 *           'type'     => 'url',
 *           'sanitize' => 'esc_url_raw',
 *           'label'    => __( 'Project URL', 'cpt-for-wpmm' ),
 *       ),
 *       'status' => array(
 *           'type'     => 'select',
 *           'sanitize' => 'sanitize_text_field',
 *           'label'    => __( 'Status', 'cpt-for-wpmm' ),
 *           'options'  => array( 'draft', 'active', 'archived' ),
 *       ),
 *   ),
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Return the canonical meta registry keyed by post type, then by meta key.
 * Both wpmm_register_meta() and the manifest builder read from this function.
 *
 * @return array<string, array<string, array<string, mixed>>>
 */
function wpmm_get_meta_registry(): array {
	return array(
		// 'your_post_type' => array( ... ),
	);
}

/**
 * Register all meta fields from the registry via register_post_meta().
 */
function wpmm_register_meta(): void {
	$registry = wpmm_get_meta_registry();

	foreach ( $registry as $post_type => $fields ) {
		foreach ( $fields as $key => $config ) {
			$wp_type = wpmm_manifest_type_to_wp_type( $config['type'] );

			$args = array(
				'type'              => $wp_type,
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => wpmm_resolve_sanitize_callback( $config ),
				'auth_callback'     => function ( $allowed, $meta_key, $object_id ) {
					return current_user_can( 'edit_post', (int) $object_id );
				},
			);

			// Array-typed meta requires an explicit REST schema for the items.
			if ( 'array' === $wp_type ) {
				$args['show_in_rest'] = array(
					'schema' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
				);
			}

			register_post_meta( (string) $post_type, (string) $key, $args );
		}
	}
}
add_action( 'init', 'wpmm_register_meta' );

/**
 * Resolve the sanitize callable from a field config entry.
 *
 * @param  array<string, mixed> $config Field config from wpmm_get_meta_registry().
 * @return callable
 */
function wpmm_resolve_sanitize_callback( array $config ): callable {
	if ( isset( $config['sanitize'] ) && is_callable( $config['sanitize'] ) ) {
		return $config['sanitize'];
	}

	return 'sanitize_text_field';
}

/**
 * Map a manifest-level type to the WP meta type used by register_post_meta().
 *
 * @param  string $manifest_type e.g. 'url', 'text', 'select', 'number', 'image', 'gallery'.
 * @return string WP meta type: 'string' | 'integer' | 'number' | 'boolean' | 'array'.
 */
function wpmm_manifest_type_to_wp_type( string $manifest_type ): string {
	$map = array(
		'text'     => 'string',
		'textarea' => 'string',
		'url'      => 'string',
		'select'   => 'string',
		'date'     => 'string',
		'number'   => 'number',
		'boolean'  => 'boolean',
		'image'    => 'integer',
		'gallery'  => 'array',
	);

	return $map[ $manifest_type ] ?? 'string';
}
