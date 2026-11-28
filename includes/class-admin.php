<?php
/**
 * Admin script/style enqueuing and Media Library List View integration.
 *
 * @package WPMC
 */

namespace WPMC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integrates WPMC assets and List View filters into wp-admin.
 */
class Admin {

	/**
	 * Registers admin hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_enqueue_media', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_on_upload_screen' ), 20 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'render_list_view_filter' ) );
		add_action( 'pre-upload-ui', array( __CLASS__, 'render_media_new_upload_selector' ) );
	}

	/**
	 * Ensures assets load on upload.php and media-new.php even where wp_enqueue_media may not run.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public static function maybe_enqueue_on_upload_screen( string $hook_suffix ): void {
		if ( in_array( $hook_suffix, array( 'upload.php', 'media-new.php' ), true ) ) {
			self::enqueue_assets();
		}
	}

	/**
	 * Enqueues the compiled JS/CSS bundle and localizes configuration.
	 *
	 * @return void
	 */
	public static function enqueue_assets(): void {
		if ( ! Permissions::can_read_collections() ) {
			return;
		}

		if ( wp_script_is( 'wpmc-admin', 'enqueued' ) ) {
			return;
		}

		$asset_file = WPMC_PLUGIN_DIR . 'build/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: array(
				'dependencies' => array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n', 'media-views' ),
				'version'      => WPMC_VERSION,
			);

		global $pagenow;
		$deps = $asset['dependencies'];
		if ( 'media-new.php' === $pagenow ) {
			$deps = array_unique( array_merge( $deps, array( 'plupload-handlers' ) ) );
		} else {
			$deps = array_unique( array_merge( $deps, array( 'media-views' ) ) );
		}

		wp_enqueue_style( 'wp-components' );

		if ( file_exists( WPMC_PLUGIN_DIR . 'build/style-index.css' ) ) {
			wp_enqueue_style(
				'wpmc-admin',
				WPMC_PLUGIN_URL . 'build/style-index.css',
				array( 'wp-components' ),
				$asset['version']
			);
		}

		if ( file_exists( WPMC_PLUGIN_DIR . 'build/index.js' ) ) {
			wp_enqueue_script(
				'wpmc-admin',
				WPMC_PLUGIN_URL . 'build/index.js',
				$deps,
				$asset['version'],
				true
			);

			$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			$is_upload = $screen && 'upload' === $screen->id;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$mode = isset( $_GET['mode'] ) && 'list' === $_GET['mode'] ? 'list' : 'grid';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$active_collection = isset( $_GET['wpmc_collection'] ) ? sanitize_text_field( wp_unslash( $_GET['wpmc_collection'] ) ) : '';

			wp_localize_script(
				'wpmc-admin',
				'wpmcData',
				array(
					'restUrl'          => esc_url_raw( rest_url( 'wpmc/v1' ) ),
					'nonce'            => wp_create_nonce( 'wp_rest' ),
					'isMediaLibrary'   => $is_upload,
					'mediaMode'        => $mode,
					'activeCollection' => $active_collection,
					'canCreate'        => Permissions::can_create_collection(),
					'uploadUrl'        => esc_url_raw( admin_url( 'upload.php' ) ),
				)
			);
		}
	}

	/**
	 * Renders the collection filter dropdown in Media Library List View.
	 *
	 * @param string $post_type Current post type.
	 * @return void
	 */
	public static function render_list_view_filter( string $post_type ): void {
		if ( 'attachment' !== $post_type || ! Permissions::can_read_collections() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$selected = isset( $_GET['wpmc_collection'] ) ? sanitize_text_field( wp_unslash( $_GET['wpmc_collection'] ) ) : '';

		$terms = get_terms(
			array(
				'taxonomy'   => Taxonomy::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);

		echo '<label for="wpmc-list-filter" class="screen-reader-text">' . esc_html__( 'Filter by collection', 'wp-media-collections' ) . '</label>';
		echo '<select name="wpmc_collection" id="wpmc-list-filter">';
		echo '<option value="">' . esc_html__( 'All Collections', 'wp-media-collections' ) . '</option>';
		echo '<option value="unassigned"' . selected( $selected, 'unassigned', false ) . '>' . esc_html__( 'Uncategorized', 'wp-media-collections' ) . '</option>';

		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( ! Permissions::can_view_collection( (int) $term->term_id ) ) {
					continue;
				}
				$is_smart = 'smart' === get_term_meta( (int) $term->term_id, Taxonomy::META_COLLECTION_TYPE, true );
				$count    = $is_smart
					? Smart_Collections::count_matching_items( (int) $term->term_id )
					: (int) $term->count;
				printf(
					'<option value="%d"%s>%s%s (%d)</option>',
					(int) $term->term_id,
					selected( $selected, (string) $term->term_id, false ),
					$is_smart ? '⚡ ' : '',
					esc_html( $term->name ),
					$count
				);
			}
		}

		echo '</select>';
	}

	/**
	 * Renders the collection destination selector on media-new.php.
	 *
	 * @return void
	 */
	public static function render_media_new_upload_selector(): void {
		global $pagenow;
		if ( 'media-new.php' !== $pagenow || ! Permissions::can_read_collections() ) {
			return;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => Taxonomy::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);

		$static_options = '';
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( ! Permissions::can_curate_collection( (int) $term->term_id ) ) {
					continue;
				}
				if ( 'smart' === get_term_meta( (int) $term->term_id, Taxonomy::META_COLLECTION_TYPE, true ) ) {
					continue;
				}
				$static_options .= sprintf(
					'<option value="%d">%s</option>',
					(int) $term->term_id,
					esc_html( $term->name )
				);
			}
		}

		echo '<div class="wpmc-upload-target wpmc-upload-target--media-new">';
		echo '<div class="wpmc-upload-target__row">';
		echo '<label for="wpmc-upload-collection-select">' . esc_html__( 'Add uploads to collection:', 'wp-media-collections' ) . '</label> ';
		echo '<select id="wpmc-upload-collection-select" class="wpmc-upload-target__select">';
		echo '<option value="">' . esc_html__( 'None (Uncategorized)', 'wp-media-collections' ) . '</option>';
		echo $static_options; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.

		if ( Permissions::can_create_collection() ) {
			echo '<option value="__new__">+ ' . esc_html__( 'Create new collection…', 'wp-media-collections' ) . '</option>';
		}
		echo '</select>';
		echo '<input type="text" class="wpmc-upload-target__new-name" placeholder="' . esc_attr__( 'New collection name…', 'wp-media-collections' ) . '" maxlength="120" style="display:none;" />';
		echo '<select class="wpmc-upload-target__parent" aria-label="' . esc_attr__( 'Parent collection', 'wp-media-collections' ) . '" style="display:none;">';
		echo '<option value="0">' . esc_html__( 'No parent (Top level)', 'wp-media-collections' ) . '</option>';
		echo $static_options; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		echo '</select>';
		echo '</div>';
		echo '<div class="wpmc-upload-target__hint"></div>';
		echo '</div>';
	}
}
