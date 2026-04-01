<?php
/**
 * CPT Creator — cpt-for-wpmm
 *
 * Provides a wp-admin UI for defining custom post types, taxonomies, and meta
 * fields without touching code. All definitions are stored in wp_options under
 * `wpmm_registered_cpts` and dynamically registered on every init.
 *
 * DESIGN NOTES
 * ─────────────────────────────────────────────────────────────────────────────
 * REWRITE FLUSH TIMING
 *   flush_rewrite_rules() is called once via a transient (`wpmm_flush_rewrite`)
 *   that is set after a save/delete redirect and consumed on the next init run.
 *   Flushing on every init adds ~50 ms to every request and is a known WP
 *   performance mistake — we avoid it entirely.
 *
 * BRICKS BUILDER COMPAT
 *   init priority 5  → register rest_pre_insert_post filter (strip Bricks keys)
 *   init priority 10 → register CPTs / taxonomies / meta (also guards Bricks keys)
 *   init priority 20 → Bricks dynamic tag registration (wpmm-bricks-compat.php)
 *
 * OPTION STRUCTURE
 *   wpmm_registered_cpts is keyed by slug so edits merge cleanly without
 *   duplicating entries.
 * ─────────────────────────────────────────────────────────────────────────────
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Allowed field types — single source of truth used by the UI, save handler,
 * and manifest builder.
 *
 * @return list<string>
 */
function wpmm_allowed_field_types(): array {
	return array( 'text', 'textarea', 'url', 'number', 'boolean', 'image', 'gallery', 'date', 'select' );
}

/**
 * Retrieve all CPT definitions stored by the CPT Creator.
 *
 * @return array<string, array<string, mixed>>
 */
function wpmm_get_registered_cpts(): array {
	$data = get_option( 'wpmm_registered_cpts', array() );
	return is_array( $data ) ? $data : array();
}

/**
 * Meta keys belonging to Bricks Builder that must never be registered with
 * show_in_rest: true or overwritten via the REST API.
 *
 * @return list<string>
 */
function wpmm_cpt_creator_bricks_protected_keys(): array {
	return array( '_bricks_page_content_2', '_bricks_page_header', '_bricks_page_footer' );
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Bricks Builder meta protection — init priority 5
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Register the REST filter that strips Bricks layout keys from incoming writes.
 * Runs at priority 5 so it is in place before CPT registration at priority 10.
 */
function wpmm_protect_builder_meta(): void {
	// Bricks Builder compat: prevent REST API from overwriting Bricks layout meta.
	// The app must never be able to corrupt {_bricks_page_content_2} et al., even
	// if a client sends them explicitly in a PUT/POST request body.
	add_filter(
		'rest_pre_insert_post',
		function ( $prepared_post, WP_REST_Request $request ) {
			$meta = $request->get_param( 'meta' );
			if ( is_array( $meta ) ) {
				foreach ( wpmm_cpt_creator_bricks_protected_keys() as $key ) {
					unset( $meta[ $key ] );
				}
				$request->set_param( 'meta', $meta );
			}
			return $prepared_post;
		},
		10,
		2
	);
}
add_action( 'init', 'wpmm_protect_builder_meta', 5 );

// ─────────────────────────────────────────────────────────────────────────────
// 2. Dynamic registration — init priority 10
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Register all CPTs, taxonomies, and meta fields from wpmm_registered_cpts.
 * After looping, consume the one-shot flush transient if present.
 */
function wpmm_cpt_creator_register_all(): void {
	$cpts = wpmm_get_registered_cpts();

	foreach ( $cpts as $slug => $config ) {
		wpmm_register_single_cpt( (string) $slug, $config );
	}

	// Consume the one-shot rewrite flush flag set after a save/delete redirect.
	// We check it here — after all CPTs are registered — so the flush sees the
	// final rewrite rule set. The transient TTL (60 s) is a safety net only.
	if ( get_transient( 'wpmm_flush_rewrite' ) ) {
		delete_transient( 'wpmm_flush_rewrite' );
		flush_rewrite_rules();
	}
}
add_action( 'init', 'wpmm_cpt_creator_register_all', 10 );

/**
 * Register a single CPT and its associated taxonomies and meta fields.
 *
 * @param string               $slug   CPT slug.
 * @param array<string, mixed> $config CPT config from wpmm_registered_cpts.
 */
function wpmm_register_single_cpt( string $slug, array $config ): void {
	$label          = $config['label']          ?? $slug;
	$label_singular = $config['label_singular'] ?? $label;
	$supports       = $config['supports']       ?? array( 'title', 'editor', 'thumbnail' );

	// custom-fields must always be present so REST meta endpoints work.
	if ( ! in_array( 'custom-fields', $supports, true ) ) {
		$supports[] = 'custom-fields';
	}

	register_post_type(
		$slug,
		array(
			'label'                 => $label,
			'labels'                => wpmm_build_cpt_labels( $label, $label_singular ),
			'public'                => true,
			'has_archive'           => true,
			'show_in_rest'          => true,
			'rest_base'             => $slug,
			'rest_controller_class' => 'WP_REST_Posts_Controller',
			'supports'              => $supports,
			'menu_icon'             => $config['menu_icon'] ?? 'dashicons-admin-post',
		)
	);

	if ( ! empty( $config['classic_editor'] ) ) {
		add_filter( 'use_block_editor_for_post_type', function ( bool $use, string $post_type ) use ( $slug ): bool {
			return $post_type === $slug ? false : $use;
		}, 10, 2 );
	}

	// Register / attach taxonomies.
	if ( ! empty( $config['taxonomies'] ) && is_array( $config['taxonomies'] ) ) {
		foreach ( $config['taxonomies'] as $tax ) {
			if ( empty( $tax['slug'] ) ) {
				continue;
			}
			$tax_slug = (string) $tax['slug'];

			if ( ! empty( $tax['is_new'] ) ) {
				if ( ! taxonomy_exists( $tax_slug ) ) {
					register_taxonomy(
						$tax_slug,
						$slug,
						array(
							'label'        => $tax['label']        ?? $tax_slug,
							'labels'       => wpmm_build_tax_labels(
								$tax['label']          ?? $tax_slug,
								$tax['label_singular'] ?? $tax_slug
							),
							'hierarchical' => (bool) ( $tax['hierarchical'] ?? false ),
							'show_in_rest' => true,
							'rest_base'    => $tax['rest_base'] ?? $tax_slug,
							'public'       => true,
						)
					);
				} else {
					// Already registered by a previous CPT in this loop — just attach.
					register_taxonomy_for_object_type( $tax_slug, $slug );
				}
			} else {
				// Existing taxonomy (is_new === false): attach without registering.
				if ( taxonomy_exists( $tax_slug ) ) {
					register_taxonomy_for_object_type( $tax_slug, $slug );
				}
			}
		}
	}

	// Register meta fields.
	if ( ! empty( $config['fields'] ) && is_array( $config['fields'] ) ) {
		$protected = wpmm_cpt_creator_bricks_protected_keys();

		foreach ( $config['fields'] as $field ) {
			if ( empty( $field['key'] ) ) {
				continue;
			}

			// Bricks Builder compat: never expose Bricks internal layout meta via REST.
			if ( in_array( $field['key'], $protected, true ) ) {
				continue;
			}

			wpmm_register_single_meta_field( $slug, $field );
		}
	}
}

/**
 * Register a single meta field via register_post_meta().
 * Re-uses wpmm_manifest_type_to_wp_type() from wpmm-meta.php.
 *
 * @param string               $post_type CPT slug.
 * @param array<string, mixed> $field     Field config.
 */
function wpmm_register_single_meta_field( string $post_type, array $field ): void {
	$manifest_type = $field['type'] ?? 'text';
	$wp_type       = function_exists( 'wpmm_manifest_type_to_wp_type' )
		? wpmm_manifest_type_to_wp_type( $manifest_type )
		: 'string';

	$args = array(
		'type'          => $wp_type,
		'single'        => true,
		'show_in_rest'  => true,
		'auth_callback' => function ( $allowed, $meta_key, $object_id ) {
			return current_user_can( 'edit_post', (int) $object_id );
		},
	);

	// Gallery fields store an ordered array of attachment IDs; WP requires an
	// explicit REST schema for array-typed meta.
	if ( 'array' === $wp_type ) {
		$args['show_in_rest'] = array(
			'schema' => array(
				'type'  => 'array',
				'items' => array( 'type' => 'integer' ),
			),
		);
	}

	register_post_meta( $post_type, (string) $field['key'], $args );
}

/**
 * Build the labels array for register_post_type().
 *
 * @param string $plural   Plural label.
 * @param string $singular Singular label.
 * @return array<string, string>
 */
function wpmm_build_cpt_labels( string $plural, string $singular ): array {
	return array(
		'name'               => $plural,
		'singular_name'      => $singular,
		'add_new'            => 'Add New',
		'add_new_item'       => 'Add New ' . $singular,
		'edit_item'          => 'Edit ' . $singular,
		'new_item'           => 'New ' . $singular,
		'view_item'          => 'View ' . $singular,
		'search_items'       => 'Search ' . $plural,
		'not_found'          => 'No ' . strtolower( $plural ) . ' found',
		'not_found_in_trash' => 'No ' . strtolower( $plural ) . ' found in Trash',
		'all_items'          => 'All ' . $plural,
		'menu_name'          => $plural,
	);
}

/**
 * Build the labels array for register_taxonomy().
 *
 * @param string $plural   Plural label.
 * @param string $singular Singular label.
 * @return array<string, string>
 */
function wpmm_build_tax_labels( string $plural, string $singular ): array {
	return array(
		'name'          => $plural,
		'singular_name' => $singular,
		'search_items'  => 'Search ' . $plural,
		'all_items'     => 'All ' . $plural,
		'edit_item'     => 'Edit ' . $singular,
		'update_item'   => 'Update ' . $singular,
		'add_new_item'  => 'Add New ' . $singular,
		'new_item_name' => 'New ' . $singular . ' Name',
		'menu_name'     => $plural,
	);
}

// ─────────────────────────────────────────────────────────────────────────────
// 3. Admin menu — registration is handled entirely by wpmm-admin.php
// ─────────────────────────────────────────────────────────────────────────────
// The "CPT for WPMM" top-level menu (slug: wpmm-post-types) and its submenus
// (Post Types + Overview) are registered in wpmm_register_admin_menu() at
// admin_menu priority 9.  Nothing to register here.

// ─────────────────────────────────────────────────────────────────────────────
// 4. Asset enqueueing — scoped to our own pages only
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Enqueue CPT Creator assets only on the Post Types admin screen.
 * Since `wpmm-post-types` is the top-level menu slug, the hook suffix is
 * `toplevel_page_wpmm-post-types`.
 *
 * @param string $hook Current admin page hook suffix.
 */
function wpmm_cpt_creator_enqueue_assets( string $hook ): void {
	if ( 'toplevel_page_wpmm-post-types' !== $hook ) {
		return;
	}

	// jQuery UI Sortable is bundled with WP core — declare as dependency only.
	wp_enqueue_script(
		'wpmm-cpt-admin',
		WPMM_PLUGIN_URL . 'assets/wpmm-admin.js',
		array( 'jquery', 'jquery-ui-sortable' ),
		WPMM_VERSION,
		true
	);

	// Pass data to JS: existing REST taxonomies for "Attach Existing" dropdown,
	// and a nonce for the Bricks notice dismiss AJAX call.
	$existing_taxes = get_taxonomies( array( 'show_in_rest' => true ), 'objects' );
	$tax_list       = array();
	foreach ( $existing_taxes as $tax ) {
		$tax_list[] = array(
			'slug'  => $tax->name,
			'label' => $tax->label,
		);
	}

	wp_localize_script(
		'wpmm-cpt-admin',
		'wpmmAdmin',
		array(
			'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
			'dismissNonce'       => wp_create_nonce( 'wpmm_dismiss_bricks_notice' ),
			'existingTaxonomies' => $tax_list,
		)
	);

	wp_add_inline_style( 'wp-admin', wpmm_cpt_creator_inline_css() );
}
add_action( 'admin_enqueue_scripts', 'wpmm_cpt_creator_enqueue_assets' );

// ─────────────────────────────────────────────────────────────────────────────
// 5. Request handlers — run on admin_init before any output
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Route admin_init POST requests to the correct handler.
 * Must run before any output so we can wp_safe_redirect() cleanly.
 */
function wpmm_cpt_creator_handle_requests(): void {
	if ( ! is_admin() || empty( $_POST['wpmm_action'] ) ) {
		return;
	}

	$action = sanitize_key( wp_unslash( $_POST['wpmm_action'] ) );

	if ( 'save_cpt' === $action ) {
		wpmm_process_save_cpt();
	} elseif ( 'delete_cpt' === $action ) {
		wpmm_process_delete_cpt();
	}
}
add_action( 'admin_init', 'wpmm_cpt_creator_handle_requests' );

/**
 * AJAX handler — persist per-user Bricks notice dismissal.
 * Fired by wpmm-admin.js when the notice dismiss button is clicked.
 */
function wpmm_ajax_dismiss_bricks_notice(): void {
	check_ajax_referer( 'wpmm_dismiss_bricks_notice' );

	$slug = sanitize_key( wp_unslash( $_POST['cpt_slug'] ?? '' ) );
	if ( $slug ) {
		// Store dismissal in user meta keyed by CPT slug so each admin can
		// dismiss independently and different CPTs get independent notices.
		update_user_meta( get_current_user_id(), 'wpmm_bricks_notice_dismissed_' . $slug, '1' );
	}

	wp_send_json_success();
}
add_action( 'wp_ajax_wpmm_dismiss_bricks_notice', 'wpmm_ajax_dismiss_bricks_notice' );

/**
 * Process the CPT save form.
 */
function wpmm_process_save_cpt(): void {
	if (
		! isset( $_POST['wpmm_save_cpt_nonce'] ) ||
		! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['wpmm_save_cpt_nonce'] ) ),
			'wpmm_save_cpt_nonce'
		)
	) {
		wp_die( esc_html__( 'Security check failed.', 'cpt-for-wpmm' ) );
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Insufficient permissions.', 'cpt-for-wpmm' ) );
	}

	$existing_cpts = wpmm_get_registered_cpts();
	$original_slug = sanitize_key( wp_unslash( $_POST['original_slug'] ?? '' ) );
	$is_edit       = ! empty( $original_slug ) && isset( $existing_cpts[ $original_slug ] );

	// ── Sanitise ─────────────────────────────────────────────────────────────
	$label          = sanitize_text_field( wp_unslash( $_POST['cpt_label']          ?? '' ) );
	$label_singular = sanitize_text_field( wp_unslash( $_POST['cpt_label_singular'] ?? '' ) );
	$raw_icon       = sanitize_text_field( wp_unslash( $_POST['cpt_menu_icon']      ?? '' ) );
	// Allow only valid dashicons-* slugs or an empty string (= use WP default).
	$menu_icon = ( '' !== $raw_icon && preg_match( '/^dashicons-[a-z0-9-]+$/', $raw_icon ) )
		? $raw_icon
		: '';

	// On edit the slug is read-only in the UI; use original to prevent swapping.
	$slug = $is_edit
		? $original_slug
		: sanitize_key( wp_unslash( $_POST['cpt_slug'] ?? '' ) );

	// ── Validate ─────────────────────────────────────────────────────────────
	$errors = array();

	if ( empty( $slug ) ) {
		$errors[] = __( 'Slug is required.', 'cpt-for-wpmm' );
	} elseif ( strlen( $slug ) > 20 ) {
		$errors[] = __( 'Slug must be 20 characters or fewer (WordPress limit).', 'cpt-for-wpmm' );
	}
	if ( empty( $label ) ) {
		$errors[] = __( 'Post Type Name (plural) is required.', 'cpt-for-wpmm' );
	}
	if ( empty( $label_singular ) ) {
		$errors[] = __( 'Singular Name is required.', 'cpt-for-wpmm' );
	}

	if ( ! $is_edit && empty( $errors ) ) {
		if ( isset( $existing_cpts[ $slug ] ) ) {
			$errors[] = __( 'A post type with this slug already exists in CPT for WPMM.', 'cpt-for-wpmm' );
		} elseif ( post_type_exists( $slug ) ) {
			$errors[] = __( 'A post type with this slug is already registered by WordPress or another plugin.', 'cpt-for-wpmm' );
		}
	}

	if ( ! empty( $errors ) ) {
		$redirect_args = array(
			'page'      => 'wpmm-post-types',
			'action'    => $is_edit ? 'edit' : 'add',
			'cpt_slug'  => $original_slug,
			// base64 lets us pass multiple error sentences through a query string safely.
			'wpmm_error' => base64_encode( implode( '||', $errors ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);
		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	// ── Supports ─────────────────────────────────────────────────────────────
	$allowed_supports = array( 'title', 'editor', 'thumbnail', 'excerpt', 'custom-fields' );
	$raw_supports     = isset( $_POST['cpt_supports'] ) && is_array( $_POST['cpt_supports'] )
		? array_map( 'sanitize_key', wp_unslash( $_POST['cpt_supports'] ) )
		: array();
	$supports = array_values( array_intersect( $raw_supports, $allowed_supports ) );
	if ( ! in_array( 'custom-fields', $supports, true ) ) {
		$supports[] = 'custom-fields';
	}

	// ── Taxonomies ────────────────────────────────────────────────────────────
	$taxonomies = array();
	$raw_taxes  = isset( $_POST['taxonomies'] ) && is_array( $_POST['taxonomies'] )
		? wp_unslash( $_POST['taxonomies'] )
		: array();

	foreach ( $raw_taxes as $raw_tax ) {
		if ( ! is_array( $raw_tax ) || empty( $raw_tax['slug'] ) ) {
			continue;
		}
		$tax_slug = sanitize_key( $raw_tax['slug'] ?? '' );
		if ( '' === $tax_slug || strlen( $tax_slug ) > 32 ) {
			continue;
		}
		$taxonomies[] = array(
			'slug'           => $tax_slug,
			'label'          => sanitize_text_field( $raw_tax['label']          ?? '' ),
			'label_singular' => sanitize_text_field( $raw_tax['label_singular'] ?? '' ),
			'rest_base'      => sanitize_key( $raw_tax['rest_base']             ?? $tax_slug ),
			'hierarchical'   => ! empty( $raw_tax['hierarchical'] ),
			'is_new'         => ! empty( $raw_tax['is_new'] ),
		);
	}

	// ── Fields ────────────────────────────────────────────────────────────────
	$fields        = array();
	$raw_fields    = isset( $_POST['fields'] ) && is_array( $_POST['fields'] )
		? wp_unslash( $_POST['fields'] )
		: array();
	$allowed_types = wpmm_allowed_field_types();
	$seen_keys     = array();

	foreach ( $raw_fields as $raw_field ) {
		if ( ! is_array( $raw_field ) || empty( $raw_field['key'] ) ) {
			continue;
		}
		$key = sanitize_key( $raw_field['key'] );
		if ( empty( $key ) || in_array( $key, $seen_keys, true ) ) {
			continue; // Skip empty or duplicate keys.
		}
		$seen_keys[] = $key;

		$type = in_array( $raw_field['type'] ?? '', $allowed_types, true )
			? $raw_field['type']
			: 'text';

		$field = array(
			'key'      => $key,
			'label'    => sanitize_text_field( $raw_field['label'] ?? '' ),
			'type'     => $type,
			'required' => ! empty( $raw_field['required'] ),
		);

		if ( 'select' === $type && ! empty( $raw_field['options'] ) && is_array( $raw_field['options'] ) ) {
			$field['options'] = array();
			foreach ( $raw_field['options'] as $opt ) {
				if ( ! is_array( $opt ) ) {
					continue;
				}
				$opt_value = sanitize_text_field( $opt['value'] ?? '' );
				$opt_label = sanitize_text_field( $opt['label'] ?? '' );
				if ( '' !== $opt_value ) {
					$field['options'][] = array(
						'value' => $opt_value,
						'label' => $opt_label ?: $opt_value,
					);
				}
			}
		}

		$fields[] = $field;
	}

	// ── Build and persist config ──────────────────────────────────────────────
	$classic_editor = ! empty( $_POST['cpt_classic_editor'] );

	$new_config = array(
		'slug'           => $slug,
		'label'          => $label,
		'label_singular' => $label_singular,
		'menu_icon'      => $menu_icon,
		'supports'       => $supports,
		'classic_editor' => $classic_editor,
		'taxonomies'     => $taxonomies,
		'fields'         => $fields,
	);

	// On edit: merge so that any keys not managed by this form are preserved.
	if ( $is_edit && isset( $existing_cpts[ $original_slug ] ) ) {
		$new_config = array_merge( $existing_cpts[ $original_slug ], $new_config );
	}

	$existing_cpts[ $slug ] = $new_config;
	update_option( 'wpmm_registered_cpts', $existing_cpts );

	// Signal the next init run to flush rewrite rules once.
	set_transient( 'wpmm_flush_rewrite', true, 60 );

	wp_safe_redirect(
		add_query_arg(
			array( 'page' => 'wpmm-post-types', 'wpmm_saved' => '1' ),
			admin_url( 'admin.php' )
		)
	);
	exit;
}

/**
 * Process a CPT delete POST request.
 */
function wpmm_process_delete_cpt(): void {
	if (
		! isset( $_POST['wpmm_delete_nonce'] ) ||
		! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['wpmm_delete_nonce'] ) ),
			'wpmm_delete_cpt'
		)
	) {
		wp_die( esc_html__( 'Security check failed.', 'cpt-for-wpmm' ) );
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Insufficient permissions.', 'cpt-for-wpmm' ) );
	}

	$slug = sanitize_key( wp_unslash( $_POST['cpt_slug'] ?? '' ) );
	if ( empty( $slug ) ) {
		wp_safe_redirect( add_query_arg( array( 'page' => 'wpmm-post-types' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	$cpts = wpmm_get_registered_cpts();
	unset( $cpts[ $slug ] );
	update_option( 'wpmm_registered_cpts', $cpts );

	set_transient( 'wpmm_flush_rewrite', true, 60 );

	wp_safe_redirect(
		add_query_arg(
			array( 'page' => 'wpmm-post-types', 'wpmm_deleted' => '1' ),
			admin_url( 'admin.php' )
		)
	);
	exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// 6. Meta boxes — render and save custom fields in the post edit screen
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Register a meta box for each CPT that has custom fields defined.
 */
function wpmm_cpt_creator_add_meta_boxes(): void {
	$cpts = wpmm_get_registered_cpts();

	foreach ( $cpts as $slug => $config ) {
		if ( empty( $config['fields'] ) || ! is_array( $config['fields'] ) ) {
			continue;
		}

		add_meta_box(
			'wpmm_custom_fields_' . $slug,
			__( 'Custom Fields', 'cpt-for-wpmm' ),
			'wpmm_cpt_creator_render_meta_box',
			$slug,
			'normal',
			'high',
			array( 'fields' => $config['fields'] )
		);
	}
}
add_action( 'add_meta_boxes', 'wpmm_cpt_creator_add_meta_boxes' );

/**
 * Render the meta box HTML for a CPT's custom fields.
 *
 * @param WP_Post              $post    Current post object.
 * @param array<string, mixed> $metabox Meta box data (args key holds field config).
 */
function wpmm_cpt_creator_render_meta_box( WP_Post $post, array $metabox ): void {
	$fields = $metabox['args']['fields'] ?? array();

	wp_nonce_field( 'wpmm_save_meta_' . $post->post_type, 'wpmm_meta_nonce' );

	echo '<table class="form-table" style="width:100%;">';

	foreach ( $fields as $field ) {
		$key   = $field['key']   ?? '';
		$label = $field['label'] ?? $key;
		$type  = $field['type']  ?? 'text';

		if ( '' === $key ) {
			continue;
		}

		$value = get_post_meta( $post->ID, $key, true );

		echo '<tr>';
		echo '<th style="width:200px;padding:10px 10px 10px 0;vertical-align:top;">';
		echo '<label for="wpmm_meta_' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label>';
		echo '</th>';
		echo '<td style="padding:10px 0;">';

		switch ( $type ) {
			case 'textarea':
				echo '<textarea id="wpmm_meta_' . esc_attr( $key ) . '" name="wpmm_meta[' . esc_attr( $key ) . ']" rows="4" style="width:100%;">' . esc_textarea( (string) $value ) . '</textarea>';
				break;

			case 'number':
				echo '<input type="number" id="wpmm_meta_' . esc_attr( $key ) . '" name="wpmm_meta[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $value ) . '" style="width:100%;">';
				break;

			case 'boolean':
				$checked = filter_var( $value, FILTER_VALIDATE_BOOLEAN );
				echo '<input type="checkbox" id="wpmm_meta_' . esc_attr( $key ) . '" name="wpmm_meta[' . esc_attr( $key ) . ']" value="1"' . checked( $checked, true, false ) . '>';
				break;

			case 'select':
				$options = $field['options'] ?? array();
				echo '<select id="wpmm_meta_' . esc_attr( $key ) . '" name="wpmm_meta[' . esc_attr( $key ) . ']" style="width:100%;">';
				echo '<option value="">' . esc_html__( '— Select —', 'cpt-for-wpmm' ) . '</option>';
				foreach ( $options as $opt ) {
					$opt_value = is_array( $opt ) ? ( $opt['value'] ?? '' ) : $opt;
					$opt_label = is_array( $opt ) ? ( $opt['label'] ?? $opt_value ) : $opt;
					echo '<option value="' . esc_attr( $opt_value ) . '"' . selected( $value, $opt_value, false ) . '>' . esc_html( $opt_label ) . '</option>';
				}
				echo '</select>';
				break;

			case 'date':
				echo '<input type="date" id="wpmm_meta_' . esc_attr( $key ) . '" name="wpmm_meta[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $value ) . '" style="width:100%;">';
				break;

			case 'url':
				echo '<input type="url" id="wpmm_meta_' . esc_attr( $key ) . '" name="wpmm_meta[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $value ) . '" style="width:100%;">';
				break;

			case 'image':
				$attachment_id = (int) $value;
				$img_src       = $attachment_id ? wp_get_attachment_image_src( $attachment_id, 'thumbnail' ) : false;
				echo '<div class="wpmm-image-field" data-key="' . esc_attr( $key ) . '">';
				echo '<input type="hidden" id="wpmm_meta_' . esc_attr( $key ) . '" name="wpmm_meta[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $attachment_id ) . '">';
				if ( $img_src ) {
					echo '<img src="' . esc_url( $img_src[0] ) . '" style="max-width:150px;display:block;margin-bottom:8px;">';
				}
				echo '<button type="button" class="button wpmm-image-select">' . esc_html__( 'Select Image', 'cpt-for-wpmm' ) . '</button>';
				if ( $attachment_id ) {
					echo ' <button type="button" class="button wpmm-image-remove">' . esc_html__( 'Remove', 'cpt-for-wpmm' ) . '</button>';
				}
				echo '</div>';
				break;

			case 'gallery':
				$ids = is_array( $value ) ? $value : array();
				echo '<div class="wpmm-gallery-field" data-key="' . esc_attr( $key ) . '">';
				echo '<input type="hidden" id="wpmm_meta_' . esc_attr( $key ) . '" name="wpmm_meta[' . esc_attr( $key ) . ']" value="' . esc_attr( implode( ',', array_map( 'intval', $ids ) ) ) . '">';
				echo '<div class="wpmm-gallery-previews" style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:8px;">';
				foreach ( $ids as $img_id ) {
					$src = wp_get_attachment_image_src( (int) $img_id, 'thumbnail' );
					if ( $src ) {
						echo '<img src="' . esc_url( $src[0] ) . '" style="width:80px;height:80px;object-fit:cover;">';
					}
				}
				echo '</div>';
				echo '<button type="button" class="button wpmm-gallery-select">' . esc_html__( 'Manage Gallery', 'cpt-for-wpmm' ) . '</button>';
				echo '</div>';
				break;

			default: // text
				echo '<input type="text" id="wpmm_meta_' . esc_attr( $key ) . '" name="wpmm_meta[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $value ) . '" style="width:100%;">';
				break;
		}

		echo '</td>';
		echo '</tr>';
	}

	echo '</table>';

	// Inline JS for image/gallery pickers (only output once via wp_add_inline_script workaround).
	static $media_js_added = false;
	if ( ! $media_js_added ) {
		$media_js_added = true;
		add_action( 'admin_footer', 'wpmm_cpt_meta_box_media_js' );
	}
}

/**
 * Output inline JS for image/gallery media pickers in the post edit screen.
 * Hooked to admin_footer once per page load.
 */
function wpmm_cpt_meta_box_media_js(): void {
	?>
	<script type="text/javascript">
	(function($){
		// Single image picker
		$(document).on('click', '.wpmm-image-select', function(e){
			e.preventDefault();
			var $wrap = $(this).closest('.wpmm-image-field');
			var frame = wp.media({ title: 'Select Image', multiple: false, library: { type: 'image' } });
			frame.on('select', function(){
				var att = frame.state().get('selection').first().toJSON();
				$wrap.find('input[type=hidden]').val(att.id);
				var src = att.sizes && att.sizes.thumbnail ? att.sizes.thumbnail.url : att.url;
				$wrap.find('img').remove();
				$wrap.prepend('<img src="'+src+'" style="max-width:150px;display:block;margin-bottom:8px;">');
				if(!$wrap.find('.wpmm-image-remove').length){
					$wrap.find('.wpmm-image-select').after(' <button type="button" class="button wpmm-image-remove"><?php echo esc_js( __( 'Remove', 'cpt-for-wpmm' ) ); ?></button>');
				}
			});
			frame.open();
		});

		$(document).on('click', '.wpmm-image-remove', function(e){
			e.preventDefault();
			var $wrap = $(this).closest('.wpmm-image-field');
			$wrap.find('input[type=hidden]').val('');
			$wrap.find('img').remove();
			$(this).remove();
		});

		// Gallery picker
		$(document).on('click', '.wpmm-gallery-select', function(e){
			e.preventDefault();
			var $wrap = $(this).closest('.wpmm-gallery-field');
			var currentIds = $wrap.find('input[type=hidden]').val().split(',').filter(Boolean).map(Number);
			var frame = wp.media({
				title: 'Manage Gallery',
				multiple: true,
				library: { type: 'image' },
				selection: currentIds
			});
			frame.on('select', function(){
				var ids = frame.state().get('selection').map(function(a){ return a.id; });
				$wrap.find('input[type=hidden]').val(ids.join(','));
				var $previews = $wrap.find('.wpmm-gallery-previews').empty();
				frame.state().get('selection').each(function(att){
					var src = att.attributes.sizes && att.attributes.sizes.thumbnail ? att.attributes.sizes.thumbnail.url : att.attributes.url;
					$previews.append('<img src="'+src+'" style="width:80px;height:80px;object-fit:cover;">');
				});
			});
			frame.open();
		});
	})(jQuery);
	</script>
	<?php
}

/**
 * Save custom meta field values when a post is saved.
 *
 * @param int $post_id The post being saved.
 */
function wpmm_cpt_creator_save_meta( int $post_id ): void {
	// Bail on auto-saves and revisions.
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( wp_is_post_revision( $post_id ) ) {
		return;
	}

	$post_type = get_post_type( $post_id );
	if ( ! $post_type ) {
		return;
	}

	// Nonce check.
	if (
		! isset( $_POST['wpmm_meta_nonce'] ) ||
		! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['wpmm_meta_nonce'] ) ),
			'wpmm_save_meta_' . $post_type
		)
	) {
		return;
	}

	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	$cpts = wpmm_get_registered_cpts();
	if ( ! isset( $cpts[ $post_type ] ) ) {
		return;
	}

	$fields   = $cpts[ $post_type ]['fields'] ?? array();
	$raw_meta = isset( $_POST['wpmm_meta'] ) && is_array( $_POST['wpmm_meta'] )
		? wp_unslash( $_POST['wpmm_meta'] )
		: array();

	foreach ( $fields as $field ) {
		$key  = $field['key']  ?? '';
		$type = $field['type'] ?? 'text';

		if ( '' === $key ) {
			continue;
		}

		switch ( $type ) {
			case 'number':
				$value = isset( $raw_meta[ $key ] ) ? (float) $raw_meta[ $key ] : 0;
				break;

			case 'boolean':
				$value = ! empty( $raw_meta[ $key ] );
				break;

			case 'url':
				$value = isset( $raw_meta[ $key ] ) ? esc_url_raw( $raw_meta[ $key ] ) : '';
				break;

			case 'image':
				$value = isset( $raw_meta[ $key ] ) ? (int) $raw_meta[ $key ] : 0;
				break;

			case 'gallery':
				$raw = isset( $raw_meta[ $key ] ) ? $raw_meta[ $key ] : '';
				$ids = array_filter( array_map( 'intval', explode( ',', (string) $raw ) ) );
				$value = array_values( $ids );
				break;

			default:
				$value = isset( $raw_meta[ $key ] ) ? sanitize_text_field( $raw_meta[ $key ] ) : '';
				break;
		}

		update_post_meta( $post_id, $key, $value );
	}
}
add_action( 'save_post', 'wpmm_cpt_creator_save_meta' );

// ─────────────────────────────────────────────────────────────────────────────
// 7. Page router
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Main page callback — routes to list or edit screen based on ?action= param.
 */
function wpmm_render_cpt_creator_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to view this page.', 'cpt-for-wpmm' ) );
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
	$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : 'list';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$slug = isset( $_GET['cpt_slug'] ) ? sanitize_key( $_GET['cpt_slug'] ) : '';

	if ( 'edit' === $action || 'add' === $action ) {
		wpmm_render_cpt_edit_screen( $slug );
	} else {
		wpmm_render_cpt_list_screen();
	}
}

// ─────────────────────────────────────────────────────────────────────────────
// 7. List screen
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Render the CPT list table.
 */
function wpmm_render_cpt_list_screen(): void {
	$cpts          = wpmm_get_registered_cpts();
	$add_url       = add_query_arg( array( 'page' => 'wpmm-post-types', 'action' => 'add' ), admin_url( 'admin.php' ) );
	$bricks_active = defined( 'BRICKS_VERSION' );

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$saved   = isset( $_GET['wpmm_saved'] );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$deleted = isset( $_GET['wpmm_deleted'] );
	?>
	<div class="wrap wpmm-page">

		<div class="wpmm-header">
			<div class="wpmm-header-left">
				<h1><?php esc_html_e( 'Post Types', 'cpt-for-wpmm' ); ?></h1>
			</div>
			<a href="<?php echo esc_url( $add_url ); ?>" class="wpmm-btn primary">
				+ <?php esc_html_e( 'Add New', 'cpt-for-wpmm' ); ?>
			</a>
		</div>

		<?php if ( $saved ) : ?>
			<div class="notice notice-success is-dismissible wpmm-notice"><p><?php esc_html_e( 'Post type saved successfully.', 'cpt-for-wpmm' ); ?></p></div>
		<?php endif; ?>
		<?php if ( $deleted ) : ?>
			<div class="notice notice-success is-dismissible wpmm-notice"><p><?php esc_html_e( 'Post type deleted.', 'cpt-for-wpmm' ); ?></p></div>
		<?php endif; ?>

		<?php if ( empty( $cpts ) ) : ?>
			<div class="wpmm-table-wrap">
				<div class="wpmm-empty">
					<p style="margin:0 0 16px;"><?php esc_html_e( 'No post types defined yet.', 'cpt-for-wpmm' ); ?></p>
					<a href="<?php echo esc_url( $add_url ); ?>" class="wpmm-btn primary">
						+ <?php esc_html_e( 'Create Your First Post Type', 'cpt-for-wpmm' ); ?>
					</a>
				</div>
			</div>
		<?php else : ?>
			<div class="wpmm-table-wrap">
				<table class="wpmm-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Name', 'cpt-for-wpmm' ); ?></th>
							<th><?php esc_html_e( 'Slug', 'cpt-for-wpmm' ); ?></th>
							<th><?php esc_html_e( 'Fields', 'cpt-for-wpmm' ); ?></th>
							<th><?php esc_html_e( 'Taxonomies', 'cpt-for-wpmm' ); ?></th>
							<th><?php esc_html_e( 'Bricks', 'cpt-for-wpmm' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $cpts as $cpt_slug => $cpt ) :
							$edit_url    = add_query_arg(
								array( 'page' => 'wpmm-post-types', 'action' => 'edit', 'cpt_slug' => $cpt_slug ),
								admin_url( 'admin.php' )
							);
							$field_count = count( $cpt['fields']     ?? array() );
							$tax_count   = count( $cpt['taxonomies'] ?? array() );
							$icon        = $cpt['menu_icon']         ?? 'dashicons-admin-post';
							?>
							<tr>
								<td>
									<div class="wpmm-cpt-name-cell">
										<div>
											<strong>
												<a href="<?php echo esc_url( $edit_url ); ?>" class="wpmm-row-title">
													<?php echo esc_html( $cpt['label'] ?? $cpt_slug ); ?>
												</a>
											</strong>
											<div class="wpmm-row-actions">
												<span><a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'cpt-for-wpmm' ); ?></a></span>
												<span class="wpmm-row-action-sep"> | </span>
												<span class="wpmm-row-action-delete">
													<form method="post" style="display:inline;"
														onsubmit="return confirm('<?php echo esc_js( __( 'Delete this post type? Existing posts will remain but lose their type. This cannot be undone.', 'cpt-for-wpmm' ) ); ?>');">
														<?php wp_nonce_field( 'wpmm_delete_cpt', 'wpmm_delete_nonce' ); ?>
														<input type="hidden" name="wpmm_action" value="delete_cpt">
														<input type="hidden" name="cpt_slug" value="<?php echo esc_attr( $cpt_slug ); ?>">
														<button type="submit" class="wpmm-row-action-btn"><?php esc_html_e( 'Delete', 'cpt-for-wpmm' ); ?></button>
													</form>
												</span>
											</div>
										</div>
									</div>
								</td>
								<td><span class="wpmm-tag"><?php echo esc_html( $cpt_slug ); ?></span></td>
								<td><?php echo esc_html( (string) $field_count ); ?></td>
								<td><?php echo esc_html( (string) $tax_count ); ?></td>
								<td>
									<?php if ( $bricks_active ) : ?>
										<span class="wpmm-badge yes"><?php esc_html_e( 'Active', 'cpt-for-wpmm' ); ?></span>
									<?php else : ?>
										<span style="color:#bbb;">—</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>

	</div>
	<?php
}

// ─────────────────────────────────────────────────────────────────────────────
// 8. Edit / Add screen
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Render the Add / Edit CPT form.
 *
 * @param string $slug Slug of the CPT being edited, or empty for Add New.
 */
function wpmm_render_cpt_edit_screen( string $slug ): void {
	$cpts    = wpmm_get_registered_cpts();
	$is_edit = ! empty( $slug ) && isset( $cpts[ $slug ] );
	$config  = $is_edit ? $cpts[ $slug ] : array();

	$label          = $config['label']          ?? '';
	$label_singular = $config['label_singular'] ?? '';
	$supports       = $config['supports']       ?? array( 'title', 'editor', 'thumbnail', 'excerpt', 'custom-fields' );
	$classic_editor = $config['classic_editor'] ?? false;
	$taxonomies     = $config['taxonomies']     ?? array();
	$fields         = $config['fields']         ?? array();
	$menu_icon      = $config['menu_icon']      ?? '';
	$list_url       = add_query_arg( array( 'page' => 'wpmm-post-types' ), admin_url( 'admin.php' ) );

	// Decode any validation errors passed back via query arg.
	$error_lines = array();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! empty( $_GET['wpmm_error'] ) ) {
		$raw     = sanitize_text_field( wp_unslash( $_GET['wpmm_error'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$decoded = base64_decode( $raw, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false !== $decoded ) {
			$error_lines = array_filter( explode( '||', $decoded ) );
		}
	}

	$existing_taxes = get_taxonomies( array( 'show_in_rest' => true ), 'objects' );

	// Bricks notice: only render if Bricks is active, the user hasn't dismissed
	// it for this specific CPT slug, and we are on the edit screen (slug known).
	$show_bricks_notice = defined( 'BRICKS_VERSION' )
		&& $is_edit
		&& ! get_user_meta( get_current_user_id(), 'wpmm_bricks_notice_dismissed_' . $slug, true );
	?>
	<div class="wrap wpmm-page">

		<div class="wpmm-header">
			<div class="wpmm-header-left">
				<a href="<?php echo esc_url( $list_url ); ?>" class="wpmm-back-link">
					← <?php esc_html_e( 'Post Types', 'cpt-for-wpmm' ); ?>
				</a>
				<h1>
					<?php echo $is_edit
						? esc_html__( 'Edit Post Type', 'cpt-for-wpmm' )
						: esc_html__( 'Add New Post Type', 'cpt-for-wpmm' );
					?>
				</h1>
			</div>
			<button type="submit" form="wpmm-cpt-form" class="wpmm-btn primary">
				<?php echo $is_edit
					? esc_html__( 'Update Post Type', 'cpt-for-wpmm' )
					: esc_html__( 'Create Post Type', 'cpt-for-wpmm' );
				?>
			</button>
		</div>

		<?php if ( ! empty( $error_lines ) ) : ?>
			<div class="notice notice-error">
				<?php foreach ( $error_lines as $line ) : ?>
					<p><?php echo esc_html( $line ); ?></p>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php if ( $show_bricks_notice ) :
			// Bricks Builder compat: guide admins to enable the CPT in Bricks settings
			// so Bricks templates can be assigned to it. The app manages content;
			// Bricks manages appearance — both tools coexist on the same site.
			$bricks_settings_url = admin_url( 'admin.php?page=bricks-settings' );
			$dismissed_label     = esc_html__( 'Dismiss', 'cpt-for-wpmm' );
			?>
			<div class="notice notice-info is-dismissible"
				data-wpmm-dismiss-slug="<?php echo esc_attr( $slug ); ?>"
				data-dismiss-nonce="<?php echo esc_attr( wp_create_nonce( 'wpmm_dismiss_bricks_notice' ) ); ?>">
				<p>
					<strong><?php esc_html_e( 'Bricks Builder detected', 'cpt-for-wpmm' ); ?></strong>
				</p>
				<p>
					<?php
					printf(
						/* translators: 1: post type label, 2: opening link tag, 3: closing link tag */
						esc_html__( 'This post type (%1$s) will be available for front-end template design in Bricks Builder. To enable it: go to %2$sBricks → Settings → Post Types%3$s and check "%1$s".', 'cpt-for-wpmm' ),
						'<strong>' . esc_html( $label ?: $slug ) . '</strong>',
						'<a href="' . esc_url( $bricks_settings_url ) . '">',
						'</a>'
					);
					?>
				</p>
				<p>
					<?php esc_html_e( 'Your app manages content. Bricks manages appearance. Custom fields registered here will appear under "CPT for WPMM" in the Bricks Dynamic Data dropdown.', 'cpt-for-wpmm' ); ?>
				</p>
			</div>
		<?php endif; ?>

		<form method="post" id="wpmm-cpt-form">
			<?php wp_nonce_field( 'wpmm_save_cpt_nonce', 'wpmm_save_cpt_nonce' ); ?>
			<input type="hidden" name="wpmm_action" value="save_cpt">
			<input type="hidden" name="original_slug" value="<?php echo esc_attr( $slug ); ?>">

			<!-- ── Section A: Basic Labels ───────────────────────────────────── -->
			<div class="wpmm-section">
				<h2><?php esc_html_e( 'Basic Labels', 'cpt-for-wpmm' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="cpt_label">
								<?php esc_html_e( 'Post Type Name (plural)', 'cpt-for-wpmm' ); ?>
								<span aria-hidden="true" style="color:#d63638;">*</span>
							</label>
						</th>
						<td>
							<input type="text" id="cpt_label" name="cpt_label"
								value="<?php echo esc_attr( $label ); ?>"
								class="regular-text" required
								placeholder="<?php esc_attr_e( 'e.g. Portfolio Items', 'cpt-for-wpmm' ); ?>">
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="cpt_label_singular">
								<?php esc_html_e( 'Singular Name', 'cpt-for-wpmm' ); ?>
								<span aria-hidden="true" style="color:#d63638;">*</span>
							</label>
						</th>
						<td>
							<input type="text" id="cpt_label_singular" name="cpt_label_singular"
								value="<?php echo esc_attr( $label_singular ); ?>"
								class="regular-text" required
								placeholder="<?php esc_attr_e( 'e.g. Portfolio Item', 'cpt-for-wpmm' ); ?>">
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="cpt_slug">
								<?php esc_html_e( 'Slug', 'cpt-for-wpmm' ); ?>
								<span aria-hidden="true" style="color:#d63638;">*</span>
							</label>
						</th>
						<td>
							<?php if ( $is_edit ) : ?>
								<input type="text" id="cpt_slug" name="cpt_slug"
									value="<?php echo esc_attr( $slug ); ?>"
									class="regular-text" readonly aria-describedby="cpt-slug-note">
								<p class="description" id="cpt-slug-note" style="color:#d63638;">
									<?php esc_html_e( 'The slug cannot be changed after creation — doing so would break existing content URLs.', 'cpt-for-wpmm' ); ?>
								</p>
							<?php else : ?>
								<input type="text" id="cpt_slug" name="cpt_slug"
									value="<?php echo esc_attr( $slug ); ?>"
									class="regular-text" required maxlength="20"
									pattern="[a-z0-9_]+"
									aria-describedby="cpt-slug-desc"
									placeholder="<?php esc_attr_e( 'e.g. portfolio', 'cpt-for-wpmm' ); ?>">
								<p class="description" id="cpt-slug-desc">
									<?php esc_html_e( 'Lowercase letters, numbers, underscores only. Max 20 characters. Auto-generated from name above.', 'cpt-for-wpmm' ); ?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<!-- ── Icon picker ────────────────────────────────────────── -->
					<tr>
						<th scope="row">
							<label><?php esc_html_e( 'Menu Icon', 'cpt-for-wpmm' ); ?></label>
						</th>
						<td>
							<?php
							$current_icon = $menu_icon ?: 'dashicons-admin-post';
							$icon_label   = $menu_icon
								? str_replace( 'dashicons-', '', $menu_icon )
								: esc_html__( 'default', 'cpt-for-wpmm' );
							$dashicons    = array(
								'dashicons-admin-post', 'dashicons-admin-page', 'dashicons-admin-media',
								'dashicons-admin-comments', 'dashicons-format-standard', 'dashicons-format-image',
								'dashicons-format-gallery', 'dashicons-format-video', 'dashicons-format-audio',
								'dashicons-format-quote', 'dashicons-format-aside', 'dashicons-tag',
								'dashicons-category', 'dashicons-archive', 'dashicons-admin-appearance',
								'dashicons-admin-plugins', 'dashicons-admin-users', 'dashicons-admin-tools',
								'dashicons-admin-settings', 'dashicons-admin-site', 'dashicons-admin-generic',
								'dashicons-admin-home', 'dashicons-cart', 'dashicons-store', 'dashicons-money-alt',
								'dashicons-businessman', 'dashicons-groups', 'dashicons-id', 'dashicons-id-alt',
								'dashicons-nametag', 'dashicons-email-alt', 'dashicons-share-alt',
								'dashicons-megaphone', 'dashicons-rss', 'dashicons-search', 'dashicons-visibility',
								'dashicons-lock', 'dashicons-unlock', 'dashicons-edit', 'dashicons-trash',
								'dashicons-info', 'dashicons-warning', 'dashicons-yes-alt', 'dashicons-marker',
								'dashicons-calendar-alt', 'dashicons-clock', 'dashicons-location',
								'dashicons-location-alt', 'dashicons-camera', 'dashicons-images-alt',
								'dashicons-video-alt3', 'dashicons-playlist-audio', 'dashicons-playlist-video',
								'dashicons-desktop', 'dashicons-tablet', 'dashicons-smartphone',
								'dashicons-database', 'dashicons-download', 'dashicons-upload',
								'dashicons-backup', 'dashicons-paperclip', 'dashicons-clipboard',
								'dashicons-chart-bar', 'dashicons-chart-pie', 'dashicons-analytics',
								'dashicons-performance', 'dashicons-star-filled', 'dashicons-heart',
								'dashicons-flag', 'dashicons-thumbs-up', 'dashicons-awards',
								'dashicons-portfolio', 'dashicons-book', 'dashicons-book-alt',
								'dashicons-lightbulb', 'dashicons-smiley', 'dashicons-building',
								'dashicons-hammer', 'dashicons-art', 'dashicons-carrot',
								'dashicons-tickets-alt', 'dashicons-layout', 'dashicons-slides',
								'dashicons-list-view', 'dashicons-grid-view', 'dashicons-code-standards',
							);
							?>
							<div class="wpmm-icon-picker">
								<div class="wpmm-icon-preview">
									<span class="dashicons wpmm-preview-icon <?php echo esc_attr( $current_icon ); ?>"></span>
									<span class="wpmm-icon-label"><?php echo esc_html( $icon_label ); ?></span>
									<button type="button" class="wpmm-icon-clear">
										<?php esc_html_e( 'Clear', 'cpt-for-wpmm' ); ?>
									</button>
								</div>
								<div class="wpmm-icon-grid">
									<?php foreach ( $dashicons as $ic ) : ?>
										<button type="button"
											class="wpmm-icon-btn<?php echo $menu_icon === $ic ? ' is-selected' : ''; ?>"
											data-icon="<?php echo esc_attr( $ic ); ?>"
											title="<?php echo esc_attr( str_replace( 'dashicons-', '', $ic ) ); ?>">
											<span class="dashicons <?php echo esc_attr( $ic ); ?>"></span>
										</button>
									<?php endforeach; ?>
								</div>
								<input type="hidden" name="cpt_menu_icon" id="cpt_menu_icon"
									value="<?php echo esc_attr( $menu_icon ); ?>">
							</div>
							<p class="description" style="margin-top:8px;">
								<?php esc_html_e( 'Dashicons are built into WordPress — no downloads required.', 'cpt-for-wpmm' ); ?>
							</p>
						</td>
					</tr>
				</table>
			</div>

			<!-- ── Section B: Supported Features ────────────────────────────── -->
			<div class="wpmm-section">
				<h2><?php esc_html_e( 'Supported Features', 'cpt-for-wpmm' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Supports', 'cpt-for-wpmm' ); ?></th>
						<td>
							<?php
							$support_options = array(
								'title'         => __( 'Title', 'cpt-for-wpmm' ),
								'editor'        => __( 'Content / Editor', 'cpt-for-wpmm' ),
								'thumbnail'     => __( 'Featured Image', 'cpt-for-wpmm' ),
								'excerpt'       => __( 'Excerpt', 'cpt-for-wpmm' ),
								'custom-fields' => __( 'Custom Fields', 'cpt-for-wpmm' ),
							);
							foreach ( $support_options as $val => $support_label ) :
								$is_forced   = 'custom-fields' === $val;
								$is_checked  = in_array( $val, $supports, true ) || $is_forced;
								$tooltip_msg = $is_forced
									? __( 'Required for the CPT for WPMM app to read and write custom fields.', 'cpt-for-wpmm' )
									: '';
								?>
								<label style="display:block;margin-bottom:6px;">
									<input type="checkbox"
										name="cpt_supports[]"
										value="<?php echo esc_attr( $val ); ?>"
										<?php checked( $is_checked ); ?>
										<?php if ( $is_forced ) : ?>
											disabled
											onclick="return false;"
										<?php endif; ?>
									>
									<?php echo esc_html( $support_label ); ?>
									<?php if ( $is_forced ) : ?>
										<span title="<?php echo esc_attr( $tooltip_msg ); ?>" style="cursor:help;color:#666;">ⓘ</span>
										<?php // Force custom-fields into POST even when the checkbox is disabled. ?>
										<input type="hidden" name="cpt_supports[]" value="custom-fields">
									<?php endif; ?>
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Editor', 'cpt-for-wpmm' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="cpt_classic_editor" value="1" <?php checked( $classic_editor ); ?>>
								<?php esc_html_e( 'Use Classic Editor instead of Gutenberg', 'cpt-for-wpmm' ); ?>
							</label>
						</td>
					</tr>
				</table>
			</div>

			<!-- ── Section C: Taxonomies ─────────────────────────────────────── -->
			<div class="wpmm-section">
				<h2><?php esc_html_e( 'Taxonomies', 'cpt-for-wpmm' ); ?></h2>

				<div id="wpmm-taxonomies-list">
					<?php foreach ( $taxonomies as $i => $tax ) :
						wpmm_render_taxonomy_row( $i, $tax, $existing_taxes );
					endforeach; ?>
				</div>

				<div style="margin-top:8px;display:flex;gap:8px;">
					<button type="button" id="wpmm-add-new-tax" class="button">
						+ <?php esc_html_e( 'Add New Taxonomy', 'cpt-for-wpmm' ); ?>
					</button>
					<button type="button" id="wpmm-attach-existing-tax" class="button">
						+ <?php esc_html_e( 'Attach Existing Taxonomy', 'cpt-for-wpmm' ); ?>
					</button>
				</div>

				<?php // Hidden template rows — cloned and index-replaced by JS. ?>
				<div id="wpmm-tax-new-template" style="display:none;" aria-hidden="true">
					<?php wpmm_render_taxonomy_row( '__IDX__', array( 'is_new' => true ), $existing_taxes, true ); ?>
				</div>
				<div id="wpmm-tax-existing-template" style="display:none;" aria-hidden="true">
					<?php wpmm_render_taxonomy_row( '__IDX__', array( 'is_new' => false ), $existing_taxes, true ); ?>
				</div>
			</div>

			<!-- ── Section D: Custom Fields ──────────────────────────────────── -->
			<div class="wpmm-section">
				<h2><?php esc_html_e( 'Custom Fields (Meta)', 'cpt-for-wpmm' ); ?></h2>
				<p class="description" style="margin-bottom:12px;">
					<?php esc_html_e( 'Drag rows to reorder. Order is preserved in the app.', 'cpt-for-wpmm' ); ?>
				</p>

				<div id="wpmm-fields-list">
					<?php foreach ( $fields as $i => $field ) :
						wpmm_render_field_row( $i, $field );
					endforeach; ?>
				</div>

				<button type="button" id="wpmm-add-field" class="button" style="margin-top:8px;">
					+ <?php esc_html_e( 'Add Field', 'cpt-for-wpmm' ); ?>
				</button>

				<?php // Hidden field template row — cloned by JS. ?>
				<div id="wpmm-field-template" style="display:none;" aria-hidden="true">
					<?php wpmm_render_field_row( '__IDX__', array(), true ); ?>
				</div>
			</div>

			<div class="wpmm-submit-row">
				<button type="submit" class="wpmm-btn primary">
					<?php echo $is_edit
						? esc_html__( 'Update Post Type', 'cpt-for-wpmm' )
						: esc_html__( 'Create Post Type', 'cpt-for-wpmm' );
					?>
				</button>
				<a href="<?php echo esc_url( $list_url ); ?>" class="wpmm-btn">
					<?php esc_html_e( 'Cancel', 'cpt-for-wpmm' ); ?>
				</a>
			</div>
		</form>
	</div>
	<?php
}

// ─────────────────────────────────────────────────────────────────────────────
// 9. Repeatable row renderers
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Render a single taxonomy row for the Taxonomies repeatable section.
 *
 * @param int|string           $index         Row index or placeholder for JS templates.
 * @param array<string, mixed> $tax           Taxonomy config.
 * @param array<string, mixed> $existing_taxes All REST-exposed taxonomies (WP_Taxonomy objects).
 * @param bool                 $is_template   True when rendering a hidden JS template row.
 */
function wpmm_render_taxonomy_row( $index, array $tax, array $existing_taxes, bool $is_template = false ): void {
	$is_new         = (bool) ( $tax['is_new']         ?? true );
	$tax_slug       = $tax['slug']           ?? '';
	$label          = $tax['label']          ?? '';
	$label_singular = $tax['label_singular'] ?? '';
	$rest_base      = $tax['rest_base']      ?? '';
	$hierarchical   = (bool) ( $tax['hierarchical'] ?? false );
	$idx            = $is_template ? '__IDX__' : (int) $index;
	$pfx            = "taxonomies[{$idx}]";
	?>
	<div class="wpmm-repeatable-row" data-index="<?php echo esc_attr( (string) $idx ); ?>">
		<span class="wpmm-row-handle" aria-label="<?php esc_attr_e( 'Drag to reorder', 'cpt-for-wpmm' ); ?>">⠿</span>

		<input type="hidden" name="<?php echo esc_attr( $pfx ); ?>[is_new]"
			value="<?php echo $is_new ? '1' : '0'; ?>" class="wpmm-is-new-flag">

		<div class="wpmm-row-body">
			<?php if ( $is_new ) : ?>
				<div class="wpmm-field-col">
					<label><?php esc_html_e( 'Label (plural)', 'cpt-for-wpmm' ); ?></label>
					<input type="text" name="<?php echo esc_attr( $pfx ); ?>[label]"
						value="<?php echo esc_attr( $label ); ?>"
						class="regular-text wpmm-tax-label"
						placeholder="<?php esc_attr_e( 'e.g. Genres', 'cpt-for-wpmm' ); ?>">
				</div>
				<div class="wpmm-field-col">
					<label><?php esc_html_e( 'Singular Label', 'cpt-for-wpmm' ); ?></label>
					<input type="text" name="<?php echo esc_attr( $pfx ); ?>[label_singular]"
						value="<?php echo esc_attr( $label_singular ); ?>"
						class="regular-text">
				</div>
				<div class="wpmm-field-col">
					<label><?php esc_html_e( 'Slug', 'cpt-for-wpmm' ); ?></label>
					<input type="text" name="<?php echo esc_attr( $pfx ); ?>[slug]"
						value="<?php echo esc_attr( $tax_slug ); ?>"
						class="regular-text wpmm-tax-slug" maxlength="32"
						placeholder="<?php esc_attr_e( 'e.g. genre', 'cpt-for-wpmm' ); ?>">
				</div>
				<div class="wpmm-field-col">
					<label><?php esc_html_e( 'REST Base', 'cpt-for-wpmm' ); ?></label>
					<input type="text" name="<?php echo esc_attr( $pfx ); ?>[rest_base]"
						value="<?php echo esc_attr( $rest_base ); ?>"
						class="regular-text wpmm-tax-rest-base"
						placeholder="<?php esc_attr_e( 'e.g. genres', 'cpt-for-wpmm' ); ?>">
				</div>
			<?php else : ?>
				<div class="wpmm-field-col" style="flex:2;">
					<label><?php esc_html_e( 'Attach Existing Taxonomy', 'cpt-for-wpmm' ); ?></label>
					<select name="<?php echo esc_attr( $pfx ); ?>[slug]" class="regular-text">
						<option value=""><?php esc_html_e( '— Select taxonomy —', 'cpt-for-wpmm' ); ?></option>
						<?php foreach ( $existing_taxes as $et ) : ?>
							<option value="<?php echo esc_attr( $et->name ); ?>"
								<?php selected( $tax_slug, $et->name ); ?>>
								<?php echo esc_html( $et->label . ' (' . $et->name . ')' ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>
				<?php // Hidden fields so the save handler receives label/rest_base for existing taxes. ?>
				<input type="hidden" name="<?php echo esc_attr( $pfx ); ?>[label]"
					value="<?php echo esc_attr( $label ); ?>">
				<input type="hidden" name="<?php echo esc_attr( $pfx ); ?>[label_singular]"
					value="<?php echo esc_attr( $label_singular ); ?>">
				<input type="hidden" name="<?php echo esc_attr( $pfx ); ?>[rest_base]"
					value="<?php echo esc_attr( $rest_base ); ?>">
			<?php endif; ?>

			<div class="wpmm-field-col">
				<label>
					<input type="checkbox"
						name="<?php echo esc_attr( $pfx ); ?>[hierarchical]"
						value="1"
						<?php checked( $hierarchical ); ?>>
					<?php esc_html_e( 'Hierarchical', 'cpt-for-wpmm' ); ?>
				</label>
				<p class="description">
					<?php esc_html_e( 'On: renders as nested checklist in app. Off: renders as tag input in app.', 'cpt-for-wpmm' ); ?>
				</p>
			</div>
		</div>

		<button type="button" class="wpmm-remove-row button-link"
			title="<?php esc_attr_e( 'Remove', 'cpt-for-wpmm' ); ?>">✕</button>
	</div>
	<?php
}

/**
 * Render a single custom field row for the Fields repeatable section.
 *
 * @param int|string           $index       Row index or placeholder for JS templates.
 * @param array<string, mixed> $field       Field config.
 * @param bool                 $is_template True when rendering a hidden JS template row.
 */
function wpmm_render_field_row( $index, array $field, bool $is_template = false ): void {
	$key      = $field['key']      ?? '';
	$label    = $field['label']    ?? '';
	$type     = $field['type']     ?? 'text';
	$required = (bool) ( $field['required'] ?? false );
	$options  = $field['options']  ?? array();
	$idx      = $is_template ? '__IDX__' : (int) $index;
	$pfx      = "fields[{$idx}]";
	$types    = wpmm_allowed_field_types();
	?>
	<div class="wpmm-repeatable-row" data-index="<?php echo esc_attr( (string) $idx ); ?>">
		<span class="wpmm-row-handle" aria-label="<?php esc_attr_e( 'Drag to reorder', 'cpt-for-wpmm' ); ?>">⠿</span>

		<div class="wpmm-row-body">
			<div class="wpmm-field-col">
				<label><?php esc_html_e( 'Label', 'cpt-for-wpmm' ); ?></label>
				<input type="text" name="<?php echo esc_attr( $pfx ); ?>[label]"
					value="<?php echo esc_attr( $label ); ?>"
					class="regular-text wpmm-field-label"
					placeholder="<?php esc_attr_e( 'e.g. Project URL', 'cpt-for-wpmm' ); ?>">
			</div>
			<div class="wpmm-field-col">
				<label><?php esc_html_e( 'Key', 'cpt-for-wpmm' ); ?></label>
				<input type="text" name="<?php echo esc_attr( $pfx ); ?>[key]"
					value="<?php echo esc_attr( $key ); ?>"
					class="regular-text wpmm-field-key"
					placeholder="<?php esc_attr_e( 'e.g. project_url', 'cpt-for-wpmm' ); ?>">
			</div>
			<div class="wpmm-field-col">
				<label><?php esc_html_e( 'Type', 'cpt-for-wpmm' ); ?></label>
				<select name="<?php echo esc_attr( $pfx ); ?>[type]" class="wpmm-field-type">
					<?php foreach ( $types as $t ) : ?>
						<option value="<?php echo esc_attr( $t ); ?>" <?php selected( $type, $t ); ?>>
							<?php echo esc_html( ucfirst( $t ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="wpmm-field-col" style="justify-content:flex-end;">
				<label>
					<input type="checkbox"
						name="<?php echo esc_attr( $pfx ); ?>[required]"
						value="1"
						<?php checked( $required ); ?>>
					<?php esc_html_e( 'Required', 'cpt-for-wpmm' ); ?>
				</label>
			</div>

			<?php // Options sub-section — JS shows/hides this based on type selection. ?>
			<div class="wpmm-field-options" style="width:100%;<?php echo 'select' !== $type ? 'display:none;' : ''; ?>">
				<label style="font-weight:600;font-size:12px;">
					<?php esc_html_e( 'Options', 'cpt-for-wpmm' ); ?>
				</label>
				<div class="wpmm-options-list" style="margin:6px 0;">
					<?php foreach ( $options as $oi => $opt ) : ?>
						<div class="wpmm-option-row" style="display:flex;gap:6px;margin-bottom:4px;align-items:center;">
							<input type="text"
								name="<?php echo esc_attr( $pfx ); ?>[options][<?php echo esc_attr( (string) $oi ); ?>][value]"
								value="<?php echo esc_attr( $opt['value'] ?? '' ); ?>"
								class="small-text"
								placeholder="<?php esc_attr_e( 'Value', 'cpt-for-wpmm' ); ?>">
							<input type="text"
								name="<?php echo esc_attr( $pfx ); ?>[options][<?php echo esc_attr( (string) $oi ); ?>][label]"
								value="<?php echo esc_attr( $opt['label'] ?? '' ); ?>"
								class="regular-text"
								placeholder="<?php esc_attr_e( 'Label', 'cpt-for-wpmm' ); ?>">
							<button type="button" class="button-link wpmm-remove-option"
								title="<?php esc_attr_e( 'Remove option', 'cpt-for-wpmm' ); ?>">✕</button>
						</div>
					<?php endforeach; ?>
				</div>
				<button type="button" class="button button-small wpmm-add-option">
					+ <?php esc_html_e( 'Add Option', 'cpt-for-wpmm' ); ?>
				</button>
			</div>
		</div>

		<button type="button" class="wpmm-remove-row button-link"
			title="<?php esc_attr_e( 'Remove field', 'cpt-for-wpmm' ); ?>">✕</button>
	</div>
	<?php
}

// ─────────────────────────────────────────────────────────────────────────────
// 10. Inline CSS (scoped to our admin pages)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Returns the CSS string injected only on the Post Types admin page.
 *
 * @return string
 */
function wpmm_cpt_creator_inline_css(): string {
	return '
		/* ── Page wrapper ─────────────────────────────────────────────────── */
		.wpmm-page {
			padding: 20px 24px 40px 0;
			font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
			color: #333;
		}

		/* ── Page header ──────────────────────────────────────────────────── */
		.wpmm-header {
			display: flex;
			align-items: center;
			justify-content: space-between;
			margin-bottom: 32px;
		}
		.wpmm-header-left {
			display: flex;
			align-items: center;
			gap: 12px;
		}
		.wpmm-header h1 {
			font-size: 22px;
			font-weight: 700;
			margin: 0;
			padding: 0;
			line-height: 1;
			color: #333;
		}
		.wpmm-back-link {
			font-size: 12px;
			color: #888;
			text-decoration: none;
			white-space: nowrap;
		}
		.wpmm-back-link:hover { color: #2271b1; text-decoration: underline; }

		/* ── Cards / sections ─────────────────────────────────────────────── */
		.wpmm-section {
			background: #fff;
			border: 1px solid #e0e0e0;
			border-radius: 10px;
			padding: 20px 24px;
			margin-bottom: 20px;
		}
		.wpmm-section h2 {
			font-size: 11px;
			font-weight: 700;
			text-transform: uppercase;
			letter-spacing: .6px;
			color: #999;
			margin: 0 0 16px;
			padding: 0;
			border: none;
		}

		/* ── Form table overrides ─────────────────────────────────────────── */
		.wpmm-section .form-table { margin: 0; }
		.wpmm-section .form-table th {
			font-size: 13px;
			font-weight: 600;
			color: #333;
			width: 190px;
			padding: 14px 16px 14px 0;
			vertical-align: top;
		}
		.wpmm-section .form-table td {
			padding: 10px 0;
			vertical-align: top;
		}
		.wpmm-section input[type="text"],
		.wpmm-section input[type="email"],
		.wpmm-section input[type="url"],
		.wpmm-section select {
			border: 1px solid #e0e0e0;
			border-radius: 7.5px;
			padding: 8px 12px;
			font-size: 13px;
			color: #333;
			background: #fff;
			transition: border-color .12s, box-shadow .12s;
		}
		.wpmm-section input[type="text"]:focus,
		.wpmm-section select:focus {
			border-color: #2271b1;
			box-shadow: 0 0 0 1px #2271b1;
			outline: none;
		}
		.wpmm-section input[readonly] { background: #f8f8f8; color: #777; }
		.wpmm-section .description { font-size: 12px; color: #888; margin: 6px 0 0; }

		/* ── Buttons ──────────────────────────────────────────────────────── */
		.wpmm-btn {
			display: inline-flex;
			align-items: center;
			gap: 6px;
			font-size: 13px;
			font-weight: 600;
			padding: 8px 16px;
			border-radius: 7.5px;
			border: 1px solid #e0e0e0;
			background: #fff;
			color: #333;
			cursor: pointer;
			white-space: nowrap;
			text-decoration: none;
			line-height: 1.4;
			transition: background .12s, border-color .12s;
		}
		.wpmm-btn:hover { background: #f0f0f0; border-color: #bbb; color: #333; }
		.wpmm-btn.primary { background: #2271b1; border-color: #2271b1; color: #fff; }
		.wpmm-btn.primary:hover { background: #135e96; border-color: #135e96; color: #fff; }
		.wpmm-btn-sm { font-size: 12px; padding: 5px 12px; }
		.wpmm-btn-danger { color: #d63638; border-color: #d63638; background: #fff; }
		.wpmm-btn-danger:hover { background: #fdf0f0; border-color: #d63638; color: #d63638; }

		/* ── Submit row ───────────────────────────────────────────────────── */
		.wpmm-submit-row {
			display: flex;
			align-items: center;
			gap: 10px;
			padding-top: 8px;
		}

		/* ── List table ───────────────────────────────────────────────────── */
		.wpmm-table-wrap {
			background: #fff;
			border: 1px solid #e0e0e0;
			border-radius: 10px;
			overflow: hidden;
		}
		.wpmm-table { width: 100%; border-collapse: collapse; font-size: 13px; }
		.wpmm-table thead tr { background: #f8f8f8; border-bottom: 1px solid #e0e0e0; }
		.wpmm-table thead th {
			padding: 10px 16px;
			text-align: left;
			font-size: 11px;
			font-weight: 700;
			text-transform: uppercase;
			letter-spacing: .5px;
			color: #888;
			white-space: nowrap;
		}
		.wpmm-table tbody tr { border-bottom: 1px solid #f0f0f0; }
		.wpmm-table tbody tr:last-child { border-bottom: none; }
		.wpmm-table tbody td { padding: 12px 16px; vertical-align: top; }
		.wpmm-table tbody tr:hover td { background: #f6f7f7; }
		.wpmm-tag {
			display: inline-block;
			font-size: 11px;
			font-family: "SFMono-Regular", Consolas, monospace;
			background: #f0f0f0;
			border: 1px solid #e0e0e0;
			border-radius: 5px;
			padding: 2px 7px;
			color: #555;
		}
		.wpmm-badge { display: inline-block; font-size: 11px; font-weight: 600; border-radius: 20px; padding: 2px 8px; }
		.wpmm-badge.yes { background: #e0f5e9; color: #2d862d; }
		.wpmm-badge.no  { background: #f5f5f5; color: #bbb; }
		.wpmm-empty { padding: 48px 24px; text-align: center; color: #aaa; font-size: 13px; }

		/* ── CPT name cell with icon + row actions ───────────────────────── */
		.wpmm-cpt-name-cell {
			display: flex;
			align-items: flex-start;
			gap: 10px;
		}
		.wpmm-cpt-list-icon {
			font-size: 20px;
			width: 20px;
			height: 20px;
			color: #666;
			flex-shrink: 0;
			margin-top: 1px;
		}
		.wpmm-row-title {
			text-decoration: none;
			color: #2c3338;
			font-weight: 600;
		}
		.wpmm-row-title:hover { color: #2271b1; }
		.wpmm-row-actions {
			font-size: 12px;
			color: #888;
			visibility: hidden;
			margin-top: 3px;
		}
		.wpmm-row-actions a,
		.wpmm-row-action-btn {
			color: #2271b1;
			text-decoration: none;
			background: none;
			border: none;
			padding: 0;
			font-size: 12px;
			cursor: pointer;
		}
		.wpmm-row-actions a:hover { text-decoration: underline; }
		.wpmm-row-action-delete .wpmm-row-action-btn { color: #d63638; }
		.wpmm-row-action-delete .wpmm-row-action-btn:hover { text-decoration: underline; }
		.wpmm-table tbody tr:hover .wpmm-row-actions { visibility: visible; }

		/* ── Icon picker ──────────────────────────────────────────────────── */
		.wpmm-icon-preview {
			display: flex;
			align-items: center;
			gap: 12px;
			padding: 10px 14px;
			background: #f8f8f8;
			border: 1px solid #e0e0e0;
			border-radius: 7.5px;
			margin-bottom: 8px;
			max-width: 360px;
		}
		.wpmm-preview-icon {
			font-size: 22px;
			width: 22px;
			height: 22px;
			color: #444;
			flex-shrink: 0;
		}
		.wpmm-icon-label {
			font-size: 12px;
			color: #666;
			font-family: "SFMono-Regular", Consolas, monospace;
			flex: 1;
		}
		.wpmm-icon-clear {
			font-size: 11px;
			color: #888;
			background: none;
			border: none;
			cursor: pointer;
			padding: 2px 6px;
			border-radius: 4px;
		}
		.wpmm-icon-clear:hover { color: #d63638; background: #fdf0f0; }
		.wpmm-icon-grid {
			display: grid;
			grid-template-columns: repeat(auto-fill, 36px);
			gap: 3px;
			max-height: 192px;
			overflow-y: auto;
			padding: 8px;
			border: 1px solid #e0e0e0;
			border-radius: 7.5px;
			background: #fff;
			max-width: 360px;
		}
		.wpmm-icon-btn {
			width: 36px;
			height: 36px;
			display: flex;
			align-items: center;
			justify-content: center;
			border: 1px solid transparent;
			border-radius: 5px;
			cursor: pointer;
			background: none;
			padding: 0;
			color: #555;
			transition: background .1s, border-color .1s;
		}
		.wpmm-icon-btn:hover { background: #f0f0f0; border-color: #ccc; }
		.wpmm-icon-btn.is-selected { background: #e8f0fe; border-color: #2271b1; color: #2271b1; }
		.wpmm-icon-btn .dashicons { font-size: 18px; width: 18px; height: 18px; }

		/* ── Repeatable rows ──────────────────────────────────────────────── */
		.wpmm-repeatable-row {
			display: flex;
			align-items: flex-start;
			gap: 10px;
			padding: 12px;
			border: 1px solid #e0e0e0;
			border-radius: 7.5px;
			margin-bottom: 8px;
			background: #fafafa;
		}
		.wpmm-row-handle {
			cursor: grab;
			color: #bbb;
			font-size: 18px;
			padding-top: 4px;
			flex-shrink: 0;
		}
		.wpmm-row-body {
			display: flex;
			flex-wrap: wrap;
			gap: 10px;
			flex: 1;
		}
		.wpmm-field-col {
			display: flex;
			flex-direction: column;
			gap: 4px;
			min-width: 140px;
		}
		.wpmm-field-col label {
			font-size: 12px;
			font-weight: 600;
			color: #555;
		}
		.wpmm-remove-row {
			flex-shrink: 0;
			color: #d63638 !important;
			font-size: 16px;
			padding-top: 4px;
		}
		.wpmm-remove-row:hover { color: #9e1b1b !important; }
		.wpmm-field-options {
			border-top: 1px dashed #e0e0e0;
			padding-top: 8px;
			margin-top: 4px;
		}
		#wpmm-fields-list .ui-sortable-helper { box-shadow: 0 4px 14px rgba(0,0,0,.12); }
		#wpmm-fields-list .ui-sortable-placeholder {
			border: 2px dashed #c3c4c7;
			background: #f6f7f7;
			visibility: visible !important;
		}
	';
}
