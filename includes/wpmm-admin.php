<?php
/**
 * Admin menu — cpt-for-wpmm
 *
 * Adds a top-level "Mobile Manager" menu item with a styled status page.
 * Design tokens match the site's Modern Admin Dashboard mu-plugin:
 * bg #ffffff · text #333333 · border #e0e0e0 · radius 10px cards / 7.5px inputs
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register the top-level admin menu page.
 */
function wpmm_register_admin_menu(): void {
	add_menu_page(
		__( 'CPT for WPMM', 'cpt-for-wpmm' ),
		__( 'CPT for WPMM', 'cpt-for-wpmm' ),
		'manage_options',
		'wpmm-post-types',
		'wpmm_render_cpt_creator_page',
		'dashicons-smartphone',
		30
	);
	// Explicit label for the first submenu item (overrides the auto-generated
	// "CPT for WPMM" mirror that WordPress creates for the top-level page).
	add_submenu_page(
		'wpmm-post-types',
		__( 'Custom Post Manager', 'cpt-for-wpmm' ),
		__( 'Custom Post Manager', 'cpt-for-wpmm' ),
		'manage_options',
		'wpmm-post-types',
		'wpmm_render_cpt_creator_page'
	);
	// Mobile Manager: manifest endpoint URL and site capabilities dashboard.
	add_submenu_page(
		'wpmm-post-types',
		__( 'Mobile Manager', 'cpt-for-wpmm' ),
		__( 'Mobile Manager', 'cpt-for-wpmm' ),
		'manage_options',
		'wpmm-overview',
		'wpmm_render_admin_page'
	);
}
add_action( 'admin_menu', 'wpmm_register_admin_menu', 9 );

/**
 * Enqueue page-scoped styles and scripts only on our screen.
 */
function wpmm_enqueue_admin_assets( string $hook ): void {
	if ( 'cpt-for-wpmm_page_wpmm-overview' !== $hook ) {
		return;
	}

	// Scoped CSS — uses the same design tokens as modern-admin-dashboard.php.
	$css = '
		.wpmm-page { padding: 24px 24px 24px 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; color: #333; }

		/* Page header */
		.wpmm-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 28px; }
		.wpmm-header-left { display: flex; align-items: center; gap: 12px; }
		.wpmm-header h1 { font-size: 22px; font-weight: 700; margin: 0; padding: 0; line-height: 1; color: #333; }
		.wpmm-version { display: inline-block; font-size: 11px; font-weight: 600; color: #666; background: #f0f0f0; border: 1px solid #e0e0e0; border-radius: 20px; padding: 3px 10px; letter-spacing: .3px; }
		.wpmm-header p { margin: 4px 0 0; font-size: 13px; color: #666; }

		/* Section label */
		.wpmm-section-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .6px; color: #999; margin: 0 0 10px; }

		/* Card */
		.wpmm-card { background: #fff; border: 1px solid #e0e0e0; border-radius: 10px; padding: 20px 24px; margin-bottom: 20px; }
		.wpmm-card-title { font-size: 13px; font-weight: 700; color: #333; margin: 0 0 14px; }

		/* Manifest URL row */
		.wpmm-url-row { display: flex; align-items: center; gap: 8px; }
		.wpmm-url-field { flex: 1; font-size: 13px; font-family: "SFMono-Regular", Consolas, monospace; background: #f8f8f8; border: 1px solid #e0e0e0; border-radius: 7.5px; padding: 9px 14px; color: #333; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; cursor: text; user-select: all; }
		.wpmm-btn { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; padding: 8px 14px; border-radius: 7.5px; border: 1px solid #e0e0e0; background: #fff; color: #333; cursor: pointer; white-space: nowrap; text-decoration: none; transition: background .12s, border-color .12s; }
		.wpmm-btn:hover { background: #e0e0e0; border-color: #999; color: #333; }
		.wpmm-btn.primary { background: #2271b1; border-color: #2271b1; color: #fff; }
		.wpmm-btn.primary:hover { background: #135e96; border-color: #135e96; color: #fff; }
		.wpmm-btn.copied { background: #e0f5e9; border-color: #46b450; color: #2d862d; }
		.wpmm-url-hint { font-size: 12px; color: #888; margin: 8px 0 0; }
		.wpmm-url-hint a { color: #2271b1; text-decoration: none; }
		.wpmm-url-hint a:hover { text-decoration: underline; }

		/* Capabilities grid */
		.wpmm-caps-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 12px; }
		.wpmm-cap-card { background: #fff; border: 1px solid #e0e0e0; border-radius: 10px; padding: 16px 18px; }
		.wpmm-cap-label { font-size: 12px; color: #888; margin: 0 0 6px; }
		.wpmm-cap-value { font-size: 14px; font-weight: 700; margin: 0; }
		.wpmm-cap-value.yes { color: #2d862d; }
		.wpmm-cap-value.no  { color: #bbb; }
		.wpmm-cap-value.info { color: #333; }

		/* Post types table */
		.wpmm-table { width: 100%; border-collapse: collapse; font-size: 13px; }
		.wpmm-table thead tr { background: #f8f8f8; border-bottom: 1px solid #e0e0e0; }
		.wpmm-table thead th { padding: 10px 14px; text-align: left; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .5px; color: #888; white-space: nowrap; }
		.wpmm-table tbody tr { border-bottom: 1px solid #f0f0f0; }
		.wpmm-table tbody tr:last-child { border-bottom: none; }
		.wpmm-table tbody td { padding: 11px 14px; vertical-align: middle; }
		.wpmm-table tbody tr:hover td { background: #fafafa; }
		.wpmm-tag { display: inline-block; font-size: 11px; font-family: "SFMono-Regular", Consolas, monospace; background: #f0f0f0; border: 1px solid #e0e0e0; border-radius: 5px; padding: 2px 7px; color: #555; }
		.wpmm-badge { display: inline-block; font-size: 11px; font-weight: 600; border-radius: 20px; padding: 2px 8px; }
		.wpmm-badge.yes { background: #e0f5e9; color: #2d862d; }
		.wpmm-badge.no  { background: #f5f5f5; color: #bbb; }
		.wpmm-link { color: #2271b1; text-decoration: none; font-size: 12px; }
		.wpmm-link:hover { text-decoration: underline; }

		/* Empty state */
		.wpmm-empty { padding: 32px 0; text-align: center; color: #aaa; font-size: 13px; }
	';

	wp_add_inline_style( 'wp-admin', $css );

	// Clipboard JS — only ~20 lines, no external dep needed.
	$js = '
		document.addEventListener("DOMContentLoaded", function () {
			var btn = document.getElementById("wpmm-copy-btn");
			var field = document.getElementById("wpmm-manifest-url");
			if (!btn || !field) return;
			btn.addEventListener("click", function () {
				navigator.clipboard.writeText(field.textContent.trim()).then(function () {
					btn.textContent = "Copied!";
					btn.classList.add("copied");
					btn.classList.remove("primary");
					setTimeout(function () {
						btn.textContent = "Copy URL";
						btn.classList.remove("copied");
						btn.classList.add("primary");
					}, 2000);
				});
			});
		});
	';

	wp_add_inline_script( 'jquery', $js );
}
add_action( 'admin_enqueue_scripts', 'wpmm_enqueue_admin_assets' );

/**
 * Render the admin page.
 * All output is escaped. No user-supplied input is processed here.
 */
function wpmm_render_admin_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to view this page.', 'cpt-for-wpmm' ) );
	}

	$manifest_url   = rest_url( 'wpmm/v1/config' );
	$app_pw_url     = admin_url( 'profile.php#application-passwords-section' );
	$rest_cpts      = get_post_types( array( 'show_in_rest' => true ), 'objects' );
	$woo_active     = class_exists( 'WooCommerce' );
	$woo_version    = $woo_active && defined( 'WC_VERSION' ) ? WC_VERSION : null;
	$acf_active     = class_exists( 'ACF' );
	$app_pw_active  = function_exists( 'wp_is_application_passwords_available' )
		&& wp_is_application_passwords_available();
	?>
	<div class="wrap wpmm-page">

		<!-- Header -->
		<div class="wpmm-header">
			<div class="wpmm-header-left">
				<h1><?php esc_html_e( 'Mobile Manager', 'cpt-for-wpmm' ); ?></h1>
				<span class="wpmm-version">v<?php echo esc_html( WPMM_VERSION ); ?></span>
			</div>
		</div>

		<!-- Manifest endpoint -->
		<p class="wpmm-section-label"><?php esc_html_e( 'Manifest Endpoint', 'cpt-for-wpmm' ); ?></p>
		<div class="wpmm-card">
			<div class="wpmm-url-row">
				<span class="wpmm-url-field" id="wpmm-manifest-url"><?php echo esc_url( $manifest_url ); ?></span>
				<button type="button" id="wpmm-copy-btn" class="wpmm-btn primary">
					<?php esc_html_e( 'Copy URL', 'cpt-for-wpmm' ); ?>
				</button>
				<a href="<?php echo esc_url( $manifest_url ); ?>" target="_blank" rel="noopener noreferrer" class="wpmm-btn">
					<?php esc_html_e( 'Open', 'cpt-for-wpmm' ); ?>
					<span class="dashicons dashicons-external" style="font-size:14px;width:14px;height:14px;margin-top:1px;"></span>
				</a>
			</div>
			<p class="wpmm-url-hint">
				<?php
				printf(
					/* translators: %s: link to application passwords section */
					esc_html__( 'Authenticate with an Application Password. %s', 'cpt-for-wpmm' ),
					'<a href="' . esc_url( $app_pw_url ) . '">' . esc_html__( 'Generate one →', 'cpt-for-wpmm' ) . '</a>'
				);
				?>
			</p>
		</div>

		<!-- Capabilities -->
		<p class="wpmm-section-label"><?php esc_html_e( 'Site Capabilities', 'cpt-for-wpmm' ); ?></p>
		<div class="wpmm-caps-grid" style="margin-bottom:20px;">
			<?php
			$caps = array(
				array(
					'label' => __( 'Application Passwords', 'cpt-for-wpmm' ),
					'value' => $app_pw_active ? __( 'Active', 'cpt-for-wpmm' ) : __( 'Inactive', 'cpt-for-wpmm' ),
					'state' => $app_pw_active ? 'yes' : 'no',
				),
				array(
					'label' => __( 'WooCommerce', 'cpt-for-wpmm' ),
					'value' => $woo_active
						? ( $woo_version ? 'v' . $woo_version : __( 'Active', 'cpt-for-wpmm' ) )
						: __( 'Not installed', 'cpt-for-wpmm' ),
					'state' => $woo_active ? 'yes' : 'no',
				),
				array(
					'label' => __( 'ACF', 'cpt-for-wpmm' ),
					'value' => $acf_active ? __( 'Active', 'cpt-for-wpmm' ) : __( 'Not installed', 'cpt-for-wpmm' ),
					'state' => $acf_active ? 'yes' : 'no',
				),
				array(
					'label' => __( 'REST API', 'cpt-for-wpmm' ),
					'value' => __( 'Enabled', 'cpt-for-wpmm' ),
					'state' => 'yes',
				),
				array(
					'label' => __( 'Media Uploads', 'cpt-for-wpmm' ),
					'value' => current_user_can( 'upload_files' )
						? __( 'Allowed', 'cpt-for-wpmm' )
						: __( 'Restricted', 'cpt-for-wpmm' ),
					'state' => current_user_can( 'upload_files' ) ? 'yes' : 'no',
				),
			);
			foreach ( $caps as $cap ) :
				?>
				<div class="wpmm-cap-card">
					<p class="wpmm-cap-label"><?php echo esc_html( $cap['label'] ); ?></p>
					<p class="wpmm-cap-value <?php echo esc_attr( $cap['state'] ); ?>"><?php echo esc_html( $cap['value'] ); ?></p>
				</div>
			<?php endforeach; ?>
		</div>

		<!-- REST-exposed post types -->
		<p class="wpmm-section-label"><?php esc_html_e( 'REST-Exposed Post Types', 'cpt-for-wpmm' ); ?></p>
		<div class="wpmm-card" style="padding: 0; overflow: hidden;">
			<?php if ( empty( $rest_cpts ) ) : ?>
				<div class="wpmm-empty">
					<?php esc_html_e( 'No REST-exposed post types found.', 'cpt-for-wpmm' ); ?>
				</div>
			<?php else : ?>
				<table class="wpmm-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Post Type', 'cpt-for-wpmm' ); ?></th>
							<th><?php esc_html_e( 'Slug', 'cpt-for-wpmm' ); ?></th>
							<th><?php esc_html_e( 'REST Base', 'cpt-for-wpmm' ); ?></th>
							<th><?php esc_html_e( 'Editor', 'cpt-for-wpmm' ); ?></th>
							<th><?php esc_html_e( 'Thumbnail', 'cpt-for-wpmm' ); ?></th>
							<th><?php esc_html_e( 'Endpoint', 'cpt-for-wpmm' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rest_cpts as $pt ) :
							$rest_base     = $pt->rest_base ?: $pt->name;
							$has_editor    = post_type_supports( $pt->name, 'editor' );
							$has_thumbnail = post_type_supports( $pt->name, 'thumbnail' );
							$endpoint_url  = rest_url( 'wp/v2/' . $rest_base );
							?>
							<tr>
								<td style="font-weight:600;"><?php echo esc_html( $pt->labels->singular_name ); ?></td>
								<td><span class="wpmm-tag"><?php echo esc_html( $pt->name ); ?></span></td>
								<td><span class="wpmm-tag"><?php echo esc_html( $rest_base ); ?></span></td>
								<td>
									<span class="wpmm-badge <?php echo $has_editor ? 'yes' : 'no'; ?>">
										<?php echo $has_editor ? esc_html__( 'Yes', 'cpt-for-wpmm' ) : esc_html__( 'No', 'cpt-for-wpmm' ); ?>
									</span>
								</td>
								<td>
									<span class="wpmm-badge <?php echo $has_thumbnail ? 'yes' : 'no'; ?>">
										<?php echo $has_thumbnail ? esc_html__( 'Yes', 'cpt-for-wpmm' ) : esc_html__( 'No', 'cpt-for-wpmm' ); ?>
									</span>
								</td>
								<td>
									<a href="<?php echo esc_url( $endpoint_url ); ?>" target="_blank" rel="noopener noreferrer" class="wpmm-link">
										/wp/v2/<?php echo esc_html( $rest_base ); ?> ↗
									</a>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>

	</div>
	<?php
}
