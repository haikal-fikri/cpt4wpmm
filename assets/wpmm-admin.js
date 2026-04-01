/* global jQuery, wpmmAdmin */
/**
 * WP Mobile Manager — CPT Creator admin JS
 *
 * Handles:
 *  - CPT slug auto-generation from the plural name field
 *  - jQuery UI Sortable on the custom fields list (drag-to-reorder)
 *  - Add / remove repeatable rows for fields and taxonomies
 *  - Taxonomy slug + REST base auto-generation from taxonomy label
 *  - Field key auto-generation from field label
 *  - Conditional Options sub-section visibility (shown only for type=select)
 *  - Bricks Builder notice dismissal via AJAX (persisted in user meta)
 *
 * No inline JavaScript anywhere in the plugin — this file is the single JS
 * entry point, enqueued only on the WPMM Post Types admin screen.
 */
( function ( $ ) {
	'use strict';

	// ── String helpers ────────────────────────────────────────────────────────

	/**
	 * Convert a string to a WP-style slug (lowercase, underscores, max 20 chars).
	 * Used for CPT slug auto-generation.
	 *
	 * @param  {string} str
	 * @return {string}
	 */
	function toCptSlug( str ) {
		return str
			.toLowerCase()
			.replace( /\s+/g, '_' )
			.replace( /[^a-z0-9_]/g, '' )
			.substring( 0, 20 );
	}

	/**
	 * Convert a string to a taxonomy slug (lowercase, underscores, max 32 chars).
	 *
	 * @param  {string} str
	 * @return {string}
	 */
	function toTaxSlug( str ) {
		return str
			.toLowerCase()
			.replace( /\s+/g, '_' )
			.replace( /[^a-z0-9_]/g, '' )
			.substring( 0, 32 );
	}

	/**
	 * Naively pluralise a slug by appending 's' when it doesn't already end in 's'.
	 * Good enough for REST base auto-generation; users can always override it.
	 *
	 * @param  {string} slug
	 * @return {string}
	 */
	function pluralise( slug ) {
		return slug && slug.slice( -1 ) !== 's' ? slug + 's' : slug;
	}

	// ── Name-attribute re-indexer ─────────────────────────────────────────────

	/**
	 * Re-index all rows inside a container so PHP receives a clean 0-based array.
	 * jQuery UI Sortable moves DOM nodes but does not update [index] in name attrs.
	 *
	 * @param {jQuery} $container  The list container (#wpmm-fields-list etc.)
	 * @param {string} nameBase    The PHP array name: 'fields' or 'taxonomies'.
	 */
	function reIndexRows( $container, nameBase ) {
		$container.children( '.wpmm-repeatable-row' ).each( function ( i ) {
			$( this ).attr( 'data-index', i );
			$( this ).find( '[name]' ).each( function () {
				var current = $( this ).attr( 'name' );
				// Replace nameBase[OLD][...] with nameBase[NEW][...]
				var updated = current.replace(
					new RegExp( '^' + nameBase.replace( /[-[\]{}()*+?.,\\^$|#\s]/g, '\\$&' ) + '\\[[^\\]]+\\]' ),
					nameBase + '[' + i + ']'
				);
				if ( updated !== current ) {
					$( this ).attr( 'name', updated );
				}
			} );
		} );
	}

	// ── CPT slug auto-generation ──────────────────────────────────────────────

	$( '#cpt_label' ).on( 'input.wpmm', function () {
		var $slugField = $( '#cpt_slug' );
		// Only auto-fill when the field is editable (Add screen). On Edit the
		// slug input is readonly so this block is silently skipped.
		if ( $slugField.prop( 'readonly' ) ) {
			return;
		}
		// Don't clobber a value the user has manually typed into the slug field.
		if ( $slugField.data( 'user-edited' ) ) {
			return;
		}
		$slugField.val( toCptSlug( $( this ).val() ) );
	} );

	$( '#cpt_slug' ).on( 'input.wpmm', function () {
		// Mark as manually edited so the auto-fill above stops overwriting it.
		$( this ).data( 'user-edited', true );
	} );

	// ── jQuery UI Sortable on fields list ─────────────────────────────────────

	var $fieldsList = $( '#wpmm-fields-list' );
	if ( $fieldsList.length ) {
		$fieldsList.sortable( {
			handle:      '.wpmm-row-handle',
			axis:        'y',
			placeholder: 'wpmm-repeatable-row ui-sortable-placeholder',
			stop: function () {
				// Re-index after every sort so name attrs stay contiguous.
				reIndexRows( $fieldsList, 'fields' );
			},
		} );
	}

	// ── Add / remove field rows ───────────────────────────────────────────────

	$( '#wpmm-add-field' ).on( 'click.wpmm', function () {
		var $list     = $( '#wpmm-fields-list' );
		var nextIndex = $list.children( '.wpmm-repeatable-row' ).length;
		var template  = $( '#wpmm-field-template' ).html();
		if ( ! template ) {
			return;
		}
		// Replace every occurrence of the placeholder index in one pass.
		var html = template.replace( /__IDX__/g, String( nextIndex ) );
		$list.append( html );
	} );

	// ── Add taxonomy rows (new or existing) ───────────────────────────────────

	$( '#wpmm-add-new-tax' ).on( 'click.wpmm', function () {
		addTaxRow( '#wpmm-tax-new-template', 'taxonomies' );
	} );

	$( '#wpmm-attach-existing-tax' ).on( 'click.wpmm', function () {
		addTaxRow( '#wpmm-tax-existing-template', 'taxonomies' );
	} );

	/**
	 * Clone a hidden taxonomy template, assign the next index, and append.
	 *
	 * @param {string} templateSelector CSS selector for the hidden template div.
	 * @param {string} nameBase         PHP array name ('taxonomies').
	 */
	function addTaxRow( templateSelector, nameBase ) {
		var $list     = $( '#wpmm-taxonomies-list' );
		var nextIndex = $list.children( '.wpmm-repeatable-row' ).length;
		var template  = $( templateSelector ).html();
		if ( ! template ) {
			return;
		}
		var html = template.replace( /__IDX__/g, String( nextIndex ) );
		$list.append( html );
	}

	// ── Remove any repeatable row ─────────────────────────────────────────────

	$( document ).on( 'click.wpmm', '.wpmm-remove-row', function () {
		var $row       = $( this ).closest( '.wpmm-repeatable-row' );
		var $container = $row.closest( '#wpmm-fields-list, #wpmm-taxonomies-list' );
		var nameBase   = $container.attr( 'id' ) === 'wpmm-fields-list' ? 'fields' : 'taxonomies';
		$row.remove();
		reIndexRows( $container, nameBase );
	} );

	// ── Field label → auto-fill key ───────────────────────────────────────────

	$( document ).on( 'input.wpmm', '.wpmm-field-label', function () {
		var $row = $( this ).closest( '.wpmm-repeatable-row' );
		var $key = $row.find( '.wpmm-field-key' );
		if ( ! $key.data( 'user-edited' ) ) {
			$key.val( toCptSlug( $( this ).val() ) );
		}
	} );

	$( document ).on( 'input.wpmm', '.wpmm-field-key', function () {
		$( this ).data( 'user-edited', true );
	} );

	// ── Taxonomy label → auto-fill slug and REST base ─────────────────────────

	$( document ).on( 'input.wpmm', '.wpmm-tax-label', function () {
		var $row      = $( this ).closest( '.wpmm-repeatable-row' );
		var $slug     = $row.find( '.wpmm-tax-slug' );
		var $restBase = $row.find( '.wpmm-tax-rest-base' );
		if ( ! $slug.data( 'user-edited' ) ) {
			var slugVal = toTaxSlug( $( this ).val() );
			$slug.val( slugVal );
			if ( ! $restBase.data( 'user-edited' ) ) {
				$restBase.val( pluralise( slugVal ) );
			}
		}
	} );

	$( document ).on( 'input.wpmm', '.wpmm-tax-slug', function () {
		$( this ).data( 'user-edited', true );
		var $row      = $( this ).closest( '.wpmm-repeatable-row' );
		var $restBase = $row.find( '.wpmm-tax-rest-base' );
		if ( ! $restBase.data( 'user-edited' ) ) {
			$restBase.val( pluralise( $( this ).val() ) );
		}
	} );

	$( document ).on( 'input.wpmm', '.wpmm-tax-rest-base', function () {
		$( this ).data( 'user-edited', true );
	} );

	// ── Field type → show/hide Options sub-section ────────────────────────────

	$( document ).on( 'change.wpmm', '.wpmm-field-type', function () {
		var $options = $( this ).closest( '.wpmm-row-body' ).find( '.wpmm-field-options' );
		if ( 'select' === $( this ).val() ) {
			$options.show();
		} else {
			$options.hide();
		}
	} );

	// ── Options sub-section: add / remove option rows ─────────────────────────

	$( document ).on( 'click.wpmm', '.wpmm-add-option', function () {
		var $optList    = $( this ).siblings( '.wpmm-options-list' );
		var $fieldRow   = $( this ).closest( '.wpmm-repeatable-row' );
		var fieldIndex  = $fieldRow.data( 'index' );
		var optionIndex = $optList.children( '.wpmm-option-row' ).length;
		var base        = 'fields[' + fieldIndex + '][options][' + optionIndex + ']';

		var html = '<div class="wpmm-option-row" style="display:flex;gap:6px;margin-bottom:4px;align-items:center;">' +
			'<input type="text" name="' + base + '[value]" class="small-text" placeholder="Value">' +
			'<input type="text" name="' + base + '[label]" class="regular-text" placeholder="Label">' +
			'<button type="button" class="button-link wpmm-remove-option" ' +
				'title="Remove option" style="color:#d63638;">\u2715</button>' +
			'</div>';
		$optList.append( html );
	} );

	$( document ).on( 'click.wpmm', '.wpmm-remove-option', function () {
		$( this ).closest( '.wpmm-option-row' ).remove();
	} );

	// ── Icon picker ───────────────────────────────────────────────────────────

	$( document ).on( 'click.wpmm', '.wpmm-icon-btn', function () {
		var $btn  = $( this );
		var icon  = String( $btn.data( 'icon' ) );
		var label = icon.replace( 'dashicons-', '' );

		$( '.wpmm-icon-btn' ).removeClass( 'is-selected' );
		$btn.addClass( 'is-selected' );

		$( '#cpt_menu_icon' ).val( icon );
		$( '.wpmm-preview-icon' )
			.removeClass()
			.addClass( 'dashicons wpmm-preview-icon ' + icon );
		$( '.wpmm-icon-label' ).text( label );
	} );

	$( document ).on( 'click.wpmm', '.wpmm-icon-clear', function () {
		$( '.wpmm-icon-btn' ).removeClass( 'is-selected' );
		$( '#cpt_menu_icon' ).val( '' );
		$( '.wpmm-preview-icon' )
			.removeClass()
			.addClass( 'dashicons wpmm-preview-icon dashicons-admin-post' );
		$( '.wpmm-icon-label' ).text( 'default' );
	} );

	// ── Auto-dismiss inline notices after 5 s ────────────────────────────────

	var $inlineNotice = $( '.wpmm-notice' );
	if ( $inlineNotice.length ) {
		setTimeout( function () {
			$inlineNotice.fadeOut( 400, function () { $( this ).remove(); } );
		}, 5000 );
	}

	// ── Bricks notice dismiss (persist via AJAX → user meta) ──────────────────

	/**
	 * When the admin clicks the WP core dismiss (×) button on a WPMM Bricks
	 * notice, fire an AJAX call so the dismissal is saved per-user in user meta.
	 * WP's admin.js hides the notice immediately on click — we just need to
	 * persist that choice so it won't re-appear next time the page loads.
	 *
	 * Bricks Builder compat: the notice guides admins to enable the CPT in
	 * Bricks Settings. Persisting the dismiss prevents it from being annoying
	 * after the admin has already acted on it.
	 */
	$( document ).on( 'click.wpmm', '.notice[data-wpmm-dismiss-slug] .notice-dismiss', function () {
		var $notice = $( this ).closest( '.notice[data-wpmm-dismiss-slug]' );
		var slug    = $notice.data( 'wpmm-dismiss-slug' );
		var nonce   = $notice.data( 'dismiss-nonce' );

		if ( ! slug || ! nonce ) {
			return;
		}

		$.post(
			( wpmmAdmin && wpmmAdmin.ajaxUrl ) ? wpmmAdmin.ajaxUrl : ajaxurl, // ajaxurl is a global set by WP
			{
				action:    'wpmm_dismiss_bricks_notice',
				_ajax_nonce: nonce,
				cpt_slug:  slug,
			}
		);
		// No success/error handling needed — WP admin.js already hides the
		// notice visually. If the AJAX call fails, worst case is the notice
		// reappears on the next page load.
	} );

}( jQuery ) );
