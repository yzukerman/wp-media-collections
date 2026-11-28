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
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_on_upload_screen' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'render_list_view_filter' ) );
	}

	/**
	 * Ensures assets load on upload.php even in List View where wp_enqueue_media may not run.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public static function maybe_enqueue_on_upload_screen( string $hook_suffix ): void {
		if ( 'upload.php' === $hook_suffix ) {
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

		$deps = array_unique( array_merge( $asset['dependencies'], array( 'media-views' ) ) );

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
}
