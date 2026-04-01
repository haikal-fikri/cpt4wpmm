<?php
/**
 * Manifest endpoint — cpt-for-wpmm
 *
 * Registers: GET /wp-json/wpmm/v1/config
 *
 * DESIGN NOTES
 * ─────────────────────────────────────────────────────────────────────────────
 * NO NONCE CHECK — intentional.
 *   WP REST routes authenticated via Application Passwords (or OAuth) send
 *   credentials in the Authorization header, not cookies. Adding a nonce
 *   requirement would break every non-browser client because nonces are tied
 *   to the cookie session. WP_REST_Server already validates the auth header
 *   before permission_callback fires, so we only need a capability check here.
 *
 * post_types vs discovered_post_types
 *   `post_types` contains only CPTs explicitly created via the WPMM CPT
 *   Creator (stored in wpmm_registered_cpts). These are fully managed: the
 *   app gets rich field metadata, required flags, and correct field ordering.
 *
 *   `discovered_post_types` contains every other REST-enabled CPT found on the
 *   site (registered by themes or third-party plugins). These are exposed as
 *   read-only, unmanaged CPTs with no custom field metadata. The app can
 *   display them but cannot assume anything about their field structure.
 *
 *   This split prevents the app from accidentally exposing CPTs the admin never
 *   intended to manage via mobile, while still giving designers visibility into
 *   the full REST surface of the site.
 *
 * Field groups for managed CPTs
 *   We use the stored wpmm_registered_cpts config (not get_registered_meta_keys)
 *   so that field order, labels, required flags, and select options are all
 *   preserved exactly as the admin defined them in the CPT Creator.
 * ─────────────────────────────────────────────────────────────────────────────
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register the manifest REST route on rest_api_init (not init) so that the
 * WP REST Server is fully initialised before we add routes to it.
 */
function wpmm_register_manifest_route(): void {
	register_rest_route(
		'wpmm/v1',
		'/config',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'wpmm_manifest_response',
			// See file header: no nonce, Application Password compatible.
			'permission_callback' => 'wpmm_manifest_permission',
		)
	);
}
add_action( 'rest_api_init', 'wpmm_register_manifest_route' );

/**
 * Permission callback — require at minimum the 'edit_posts' capability.
 *
 * This gates the endpoint to Editors, Authors, and Administrators.
 * Subscribers and unauthenticated visitors receive a 403.
 * Returning WP_Error (not false) gives the client a useful JSON error body.
 *
 * @return true|WP_Error
 */
function wpmm_manifest_permission() {
	if ( ! current_user_can( 'edit_posts' ) ) {
		return new WP_Error(
			'wpmm_forbidden',
			__( 'You do not have permission to access this endpoint.', 'cpt-for-wpmm' ),
			array( 'status' => 403 )
		);
	}

	return true;
}

/**
 * Build and return the full manifest response.
 *
 * @param  WP_REST_Request $request Incoming REST request (unused but required by signature).
 * @return WP_REST_Response
 */
function wpmm_manifest_response( WP_REST_Request $request ): WP_REST_Response {
	// Build managed and discovered post type lists separately so the app can
	// treat them with different levels of trust and UI support.
	$managed_post_types    = wpmm_build_managed_post_types_data();
	$discovered_post_types = wpmm_build_discovered_post_types_data( $managed_post_types );

	$data = array(
		'plugin_version'        => WPMM_VERSION,
		'min_app_version'       => '1.0.0',
		// get_bloginfo() already returns a UTF-8 string; esc_html is for safety.
		'site_name'             => esc_html( get_bloginfo( 'name' ) ),
		'capabilities'          => wpmm_build_capabilities(),
		// array_values ensures the response is a JSON array, not an object.
		'image_sizes'           => array_values( get_intermediate_image_sizes() ),
		'post_types'            => $managed_post_types,
		// Unmanaged REST CPTs — read-only, no WPMM field metadata.
		'discovered_post_types' => $discovered_post_types,
		'taxonomies'            => wpmm_build_taxonomies_data(),
	);

	return new WP_REST_Response( $data, 200 );
}

// ─────────────────────────────────────────────────────────────────────────────
// Capabilities
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Build the capabilities object reflecting the current site and user context.
 *
 * Bricks Builder compat: bricks_active and bricks_version are added so the
 * app can surface guidance (e.g. "front-end templates available") when Bricks
 * is installed. The app ignores unknown keys, so this is non-breaking.
 *
 * @return array<string, mixed>
 */
function wpmm_build_capabilities(): array {
	$woo_active  = class_exists( 'WooCommerce' );
	$woo_version = $woo_active && defined( 'WC_VERSION' ) ? WC_VERSION : null;

	return array(
		// We're responding via REST, so REST is obviously enabled.
		'rest_enabled'          => true,
		// wp_is_application_passwords_available() is available since WP 5.6 (our minimum).
		'application_passwords' => (bool) wp_is_application_passwords_available(),
		// Media upload capability is user-specific.
		'media_uploads'         => current_user_can( 'upload_files' ),
		// Optional integration detection — no hard dependency on any of these.
		'acf_active'            => class_exists( 'ACF' ),
		'woocommerce_active'    => $woo_active,
		'woocommerce_version'   => $woo_version,
		// Bricks Builder compat: lets the app know a page builder is active so it
		// can inform users that front-end templates exist for WPMM-managed CPTs.
		'bricks_active'         => defined( 'BRICKS_VERSION' ),
		'bricks_version'        => defined( 'BRICKS_VERSION' ) ? BRICKS_VERSION : null,
	);
}

// ─────────────────────────────────────────────────────────────────────────────
// Post types — managed
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Build the post_types array from CPTs explicitly registered via WPMM CPT Creator.
 *
 * Using stored config (not live WP registry) gives the app:
 *   - field order as defined by the admin
 *   - required flags
 *   - select options
 *   - human labels
 *
 * CPTs present in wpmm_registered_cpts but not yet registered in WP (edge case:
 * plugin load order race) are silently skipped.
 *
 * @return list<array<string, mixed>>
 */
function wpmm_build_managed_post_types_data(): array {
	$stored_cpts = function_exists( 'wpmm_get_registered_cpts' ) ? wpmm_get_registered_cpts() : array();
	$result      = array();

	foreach ( $stored_cpts as $slug => $config ) {
		// Only expose CPTs that are actually registered in WP at this point.
		if ( ! post_type_exists( $slug ) ) {
			continue;
		}

		$pt = get_post_type_object( $slug );
		if ( null === $pt ) {
			continue;
		}

		$result[] = array(
			'slug'               => esc_attr( $slug ),
			'label'              => esc_html( $config['label']          ?? $pt->label ),
			'label_singular'     => esc_html( $config['label_singular'] ?? $pt->labels->singular_name ),
			'rest_base'          => esc_attr( $pt->rest_base ?: $slug ),
			'supports_editor'    => (bool) post_type_supports( $slug, 'editor' ),
			'supports_thumbnail' => (bool) post_type_supports( $slug, 'thumbnail' ),
			'supports_title'     => (bool) post_type_supports( $slug, 'title' ),
			'taxonomies'         => wpmm_get_rest_taxonomy_slugs( $slug ),
			'block_types_allowed' => wpmm_post_type_uses_block_editor( $slug ),
			// Field groups built directly from stored config so order and metadata
			// are preserved exactly as the admin specified in the CPT Creator.
			'field_groups'       => wpmm_build_managed_field_groups( $config['fields'] ?? array() ),
		);
	}

	return $result;
}

/**
 * Build the field_groups list from the CPT Creator stored config.
 *
 * This is the managed equivalent of wpmm_build_field_groups() — it reads
 * directly from the stored array rather than from get_registered_meta_keys(),
 * so field order, required flags, and select options are all preserved.
 *
 * @param  list<array<string, mixed>> $fields Fields array from wpmm_registered_cpts.
 * @return list<array<string, mixed>>
 */
function wpmm_build_managed_field_groups( array $fields ): array {
	$result = array();

	foreach ( $fields as $field ) {
		if ( empty( $field['key'] ) ) {
			continue;
		}

		$entry = array(
			'key'      => esc_attr( $field['key'] ),
			'type'     => esc_attr( $field['type']  ?? 'text' ),
			'label'    => esc_html( $field['label'] ?? $field['key'] ),
			'required' => (bool) ( $field['required'] ?? false ),
		);

		// The app uses the options array to render a picker for select fields.
		if ( 'select' === $entry['type'] && ! empty( $field['options'] ) && is_array( $field['options'] ) ) {
			$entry['options'] = array_map(
				function ( array $opt ): array {
					return array(
						'value' => esc_attr( $opt['value'] ?? '' ),
						'label' => esc_html( $opt['label'] ?? $opt['value'] ?? '' ),
					);
				},
				$field['options']
			);
		}

		$result[] = $entry;
	}

	return $result;
}

// ─────────────────────────────────────────────────────────────────────────────
// Post types — discovered (unmanaged)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Build the discovered_post_types array — REST-enabled CPTs not managed by WPMM.
 *
 * These are registered by themes or third-party plugins. The app can display
 * them as read-only CPTs but should not assume any custom field structure.
 * Returning them under a separate key (not `post_types`) makes the distinction
 * explicit in the JSON contract.
 *
 * @param  list<array<string, mixed>> $managed_post_types Already-built managed list (used to exclude slugs).
 * @return list<array<string, mixed>>
 */
function wpmm_build_discovered_post_types_data( array $managed_post_types ): array {
	// Collect slugs already in the managed list so we don't duplicate them.
	$managed_slugs = array_column( $managed_post_types, 'slug' );

	$all_rest_pts = get_post_types( array( 'show_in_rest' => true ), 'objects' );
	$result       = array();

	foreach ( $all_rest_pts as $pt ) {
		$slug = $pt->name;

		if ( in_array( $slug, $managed_slugs, true ) ) {
			continue; // Already in post_types; don't duplicate.
		}

		$result[] = array(
			'slug'               => esc_attr( $slug ),
			'label'              => esc_html( $pt->label ),
			'label_singular'     => esc_html( $pt->labels->singular_name ),
			'rest_base'          => esc_attr( $pt->rest_base ?: $slug ),
			'supports_editor'    => (bool) post_type_supports( $slug, 'editor' ),
			'supports_thumbnail' => (bool) post_type_supports( $slug, 'thumbnail' ),
			'supports_title'     => (bool) post_type_supports( $slug, 'title' ),
			'taxonomies'         => wpmm_get_rest_taxonomy_slugs( $slug ),
			'block_types_allowed' => wpmm_post_type_uses_block_editor( $slug ),
			// No field_groups for unmanaged CPTs — the app treats these as read-only.
			'field_groups'       => array(),
		);
	}

	return $result;
}

// ─────────────────────────────────────────────────────────────────────────────
// Post type helpers (shared between managed and discovered builders)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Return slugs of REST-exposed taxonomies registered to a given post type.
 *
 * @param  string $post_type_slug CPT slug.
 * @return list<string>
 */
function wpmm_get_rest_taxonomy_slugs( string $post_type_slug ): array {
	$taxonomies = get_object_taxonomies( $post_type_slug, 'objects' );
	$slugs      = array();

	foreach ( $taxonomies as $tax ) {
		if ( $tax->show_in_rest ) {
			$slugs[] = esc_attr( $tax->name );
		}
	}

	return $slugs;
}

/**
 * Determine whether a post type uses the block editor.
 *
 * use_block_editor_for_post_type() is the canonical check — it respects the
 * Classic Editor plugin, per-type overrides, and the gutenberg filter.
 * We fall back to post_type_supports('editor') in the unlikely case the
 * function doesn't exist (shouldn't happen on WP 5.6+).
 *
 * @param  string $post_type_slug CPT slug.
 * @return bool
 */
function wpmm_post_type_uses_block_editor( string $post_type_slug ): bool {
	if ( function_exists( 'use_block_editor_for_post_type' ) ) {
		return (bool) use_block_editor_for_post_type( $post_type_slug );
	}

	return (bool) post_type_supports( $post_type_slug, 'editor' );
}

// ─────────────────────────────────────────────────────────────────────────────
// Taxonomies
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Build the taxonomies array from WP's own registry.
 *
 * Each taxonomy appears once. post_types lists only the REST-exposed CPTs it
 * is connected to (non-REST CPTs aren't useful to the mobile client).
 *
 * @return list<array<string, mixed>>
 */
function wpmm_build_taxonomies_data(): array {
	// Pre-collect REST-exposed CPT slugs for the cross-reference filter below.
	$rest_cpt_slugs = array_keys( get_post_types( array( 'show_in_rest' => true ), 'objects' ) );
	$taxonomies     = get_taxonomies( array( 'show_in_rest' => true ), 'objects' );
	$result         = array();

	foreach ( $taxonomies as $tax ) {
		// Only list associated post types that are themselves REST-accessible.
		$associated = array_values( array_intersect( $tax->object_type, $rest_cpt_slugs ) );

		$result[] = array(
			'slug'                  => esc_attr( $tax->name ),
			'label'                 => esc_html( $tax->label ),
			'label_singular'        => esc_html( $tax->labels->singular_name ),
			'rest_base'             => esc_attr( $tax->rest_base ?: $tax->name ),
			'hierarchical'          => (bool) $tax->hierarchical,
			// manage_terms is the capability required to create new terms.
			// Using the taxonomy's own cap object handles built-ins correctly
			// (e.g. 'category' maps manage_terms → 'manage_categories').
			'user_can_create_terms' => current_user_can( $tax->cap->manage_terms ),
			'post_types'            => array_map( 'esc_attr', $associated ),
		);
	}

	return $result;
}

// ─────────────────────────────────────────────────────────────────────────────
// Field groups — legacy helper (used by discovered post types indirectly
// and kept for any code that calls wpmm_build_field_groups() directly)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Build the field_groups list for a post type from WP's meta registry.
 *
 * This function is retained for backwards compatibility and for any CPT not
 * managed by the WPMM CPT Creator. For managed CPTs, the manifest builder
 * calls wpmm_build_managed_field_groups() instead.
 *
 * @param  string $post_type_slug CPT slug.
 * @return list<array<string, mixed>>
 */
function wpmm_build_field_groups( string $post_type_slug ): array {
	$registered = get_registered_meta_keys( 'post', $post_type_slug );

	if ( empty( $registered ) ) {
		return array();
	}

	// Pull WPMM's type/label/options hints. Third-party keys won't have hints
	// and will fall back gracefully to type inference from the WP meta type.
	$registry        = function_exists( 'wpmm_get_meta_registry' ) ? wpmm_get_meta_registry() : array();
	$registry_fields = $registry[ $post_type_slug ] ?? array();
	$fields          = array();

	foreach ( $registered as $key => $wp_meta_config ) {
		$hints = $registry_fields[ $key ] ?? array();

		// Prefer the explicit manifest type from the registry; otherwise infer
		// from the WP meta type (e.g. 'integer' → 'number', 'boolean' → 'boolean').
		$manifest_type = isset( $hints['type'] )
			? $hints['type']
			: wpmm_wp_type_to_manifest_type( $wp_meta_config['type'] ?? 'string' );

		// Generate a human label: registry hint > title-cased key.
		$label = isset( $hints['label'] )
			? $hints['label']
			: ucwords( str_replace( '_', ' ', $key ) );

		$field = array(
			'key'      => esc_attr( $key ),
			'type'     => esc_attr( $manifest_type ),
			'label'    => esc_html( $label ),
			'required' => false,
		);

		// options is mandatory for 'select' — the app uses it to render a picker.
		if ( 'select' === $manifest_type && ! empty( $hints['options'] ) ) {
			$field['options'] = array_map( 'esc_attr', (array) $hints['options'] );
		}

		$fields[] = $field;
	}

	return $fields;
}

/**
 * Map a WP meta type string to the manifest type vocabulary.
 *
 * This is the inverse of wpmm_manifest_type_to_wp_type() in wpmm-meta.php and
 * is used only for meta keys registered by third-party plugins (which don't
 * have a WPMM registry entry).
 *
 * @param  string $wp_type e.g. 'string', 'integer', 'number', 'boolean', 'array'.
 * @return string Manifest type string.
 */
function wpmm_wp_type_to_manifest_type( string $wp_type ): string {
	$map = array(
		'string'  => 'text',
		'integer' => 'number',
		'number'  => 'number',
		'boolean' => 'boolean',
		// 'array' could be gallery or something else; default to gallery since
		// that's the only array-type field in our vocabulary.
		'array'   => 'gallery',
	);

	return $map[ $wp_type ] ?? 'text';
}
