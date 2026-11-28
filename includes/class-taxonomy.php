<?php
/**
 * Registers the wpmc_collection taxonomy, term meta, and sync hooks.
 *
 * @package WPMC
 */

namespace WPMC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the wpmc_collection taxonomy and keeps wpmc_collection_items in sync.
 */
class Taxonomy {

	public const TAXONOMY = 'wpmc_collection';

	public const META_VISIBILITY          = 'wpmc_visibility';
	public const META_COVER_ATTACHMENT_ID = 'wpmc_cover_attachment_id';
	public const META_COLOR               = 'wpmc_color';
	public const META_COLLECTION_TYPE     = 'wpmc_collection_type';
	public const META_SMART_RULES         = 'wpmc_smart_rules';
	public const META_OWNER_ID            = 'wpmc_owner_id';

	/**
	 * Guards against re-entrant sync calls.
	 *
	 * @var bool
	 */
	private static bool $syncing = false;

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_taxonomy' ) );
		add_action( 'init', array( __CLASS__, 'register_term_meta' ) );

		add_action( 'set_object_terms', array( __CLASS__, 'on_set_object_terms' ), 10, 6 );
		add_action( 'deleted_term_relationships', array( __CLASS__, 'on_deleted_term_relationships' ), 10, 3 );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete_attachment' ), 10, 1 );
		add_action( 'delete_term', array( __CLASS__, 'on_delete_term' ), 10, 4 );
		add_action( 'add_attachment', array( __CLASS__, 'on_add_attachment' ), 10, 1 );
	}

	/**
	 * Registers the hierarchical wpmc_collection taxonomy on attachments.
	 *
	 * @return void
	 */
	public static function register_taxonomy(): void {
		$labels = array(
			'name'          => __( 'Collections', 'wp-media-collections' ),
			'singular_name' => __( 'Collection', 'wp-media-collections' ),
			'search_items'  => __( 'Search Collections', 'wp-media-collections' ),
			'all_items'     => __( 'All Collections', 'wp-media-collections' ),
			'parent_item'   => __( 'Parent Collection', 'wp-media-collections' ),
			'edit_item'     => __( 'Edit Collection', 'wp-media-collections' ),
			'update_item'   => __( 'Update Collection', 'wp-media-collections' ),
			'add_new_item'  => __( 'Add New Collection', 'wp-media-collections' ),
			'new_item_name' => __( 'New Collection Name', 'wp-media-collections' ),
			'menu_name'     => __( 'Collections', 'wp-media-collections' ),
		);

		register_taxonomy(
			self::TAXONOMY,
			array( 'attachment' ),
			array(
				'labels'                => $labels,
				'hierarchical'          => true,
				'public'                => false,
				'show_ui'               => false,
				'show_in_menu'          => false,
				'show_admin_column'     => false,
				'show_in_nav_menus'     => false,
				'show_tagcloud'         => false,
				'show_in_rest'          => true,
				'rest_base'             => 'wpmc-collections',
				'rewrite'               => false,
				'query_var'             => false,
				'update_count_callback' => '_update_generic_term_count',
			)
		);
	}

	/**
	 * Registers term meta fields (including Phase 2 smart collection fields).
	 *
	 * @return void
	 */
	public static function register_term_meta(): void {
		$meta_defs = array(
			self::META_VISIBILITY          => array(
				'type'    => 'string',
				'default' => 'public',
			),
			self::META_COVER_ATTACHMENT_ID => array(
				'type'    => 'integer',
				'default' => 0,
			),
			self::META_COLOR               => array(
				'type'    => 'string',
				'default' => '',
			),
			self::META_COLLECTION_TYPE     => array(
				'type'    => 'string',
				'default' => 'static',
			),
			self::META_SMART_RULES         => array(
				'type'    => 'string',
				'default' => '{}',
			),
			self::META_OWNER_ID            => array(
				'type'    => 'integer',
				'default' => 0,
			),
		);

		foreach ( $meta_defs as $key => $config ) {
			register_term_meta(
				self::TAXONOMY,
				$key,
				array(
					'type'              => $config['type'],
					'single'            => true,
					'default'           => $config['default'],
					'show_in_rest'      => true,
					'sanitize_callback' => 'integer' === $config['type'] ? 'absint' : 'sanitize_text_field',
				)
			);
		}
	}

	/**
	 * Returns allowed MIME type patterns for collection items.
	 *
	 * @return string[]
	 */
	public static function get_allowed_mime_types(): array {
		return (array) apply_filters( 'wpmc_allowed_mime_types', array( 'image/*' ) );
	}

	/**
	 * Assigns attachments to a collection (appending without overwriting other collections).
	 *
	 * @param int   $collection_id  Collection term ID.
	 * @param int[] $attachment_ids Attachment post IDs.
	 * @return int[] Assigned attachment IDs.
	 */
	public static function add_items_to_collection( int $collection_id, array $attachment_ids ): array {
		$assigned = array();
		$user_id  = get_current_user_id();

		self::$syncing = true;
		try {
			foreach ( array_unique( array_map( 'absint', $attachment_ids ) ) as $attachment_id ) {
				if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
					continue;
				}
				$result = wp_set_object_terms( $attachment_id, array( $collection_id ), self::TAXONOMY, true );
				if ( ! is_wp_error( $result ) ) {
					$assigned[] = $attachment_id;
				}
			}

			if ( ! empty( $assigned ) ) {
				Schema::upsert_items( $collection_id, $assigned, $user_id );
				self::bump_cache_version();
			}
		} finally {
			self::$syncing = false;
		}

		return $assigned;
	}

	/**
	 * Removes attachments from a collection without deleting the attachment posts.
	 *
	 * @param int   $collection_id  Collection term ID.
	 * @param int[] $attachment_ids Attachment post IDs.
	 * @return int[] Removed attachment IDs.
	 */
	public static function remove_items_from_collection( int $collection_id, array $attachment_ids ): array {
		$removed = array();

		self::$syncing = true;
		try {
			foreach ( array_unique( array_map( 'absint', $attachment_ids ) ) as $attachment_id ) {
				if ( $attachment_id <= 0 ) {
					continue;
				}
				$result = wp_remove_object_terms( $attachment_id, $collection_id, self::TAXONOMY );
				if ( true === $result ) {
					$removed[] = $attachment_id;
				}
			}

			if ( ! empty( $removed ) ) {
				Schema::remove_items( $collection_id, $removed );
				self::bump_cache_version();
			}
		} finally {
			self::$syncing = false;
		}

		return $removed;
	}

	/**
	 * Non-destructively deletes a collection term and its membership rows.
	 * Never deletes attachment posts or media files.
	 *
	 * @param int  $collection_id     Collection term ID.
	 * @param bool $reassign_children Re-parent child collections to this collection's parent.
	 * @return bool|\WP_Error
	 */
	public static function delete_collection_non_destructive( int $collection_id, bool $reassign_children = false ) {
		$term = get_term( $collection_id, self::TAXONOMY );
		if ( ! $term || is_wp_error( $term ) ) {
			return new \WP_Error( 'wpmc_not_found', __( 'Collection not found.', 'wp-media-collections' ), array( 'status' => 404 ) );
		}

		if ( $reassign_children ) {
			$children = get_terms(
				array(
					'taxonomy'   => self::TAXONOMY,
					'hide_empty' => false,
					'parent'     => $collection_id,
				)
			);
			if ( is_array( $children ) ) {
				foreach ( $children as $child ) {
					wp_update_term( $child->term_id, self::TAXONOMY, array( 'parent' => (int) $term->parent ) );
				}
			}
		}

		$deleted = wp_delete_term( $collection_id, self::TAXONOMY );
		if ( is_wp_error( $deleted ) || false === $deleted ) {
			return is_wp_error( $deleted ) ? $deleted : new \WP_Error( 'wpmc_delete_failed', __( 'Could not delete collection.', 'wp-media-collections' ) );
		}

		Schema::delete_collection_items( $collection_id );
		self::bump_cache_version();

		return true;
	}

	/**
	 * Syncs wpmc_collection_items when terms are set via WP core APIs.
	 *
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      An array of object term IDs or slugs.
	 * @param array  $tt_ids     An array of term taxonomy IDs.
	 * @param string $taxonomy   Taxonomy slug.
	 * @param bool   $append     Whether to append terms.
	 * @param array  $old_tt_ids Old term taxonomy IDs.
	 * @return void
	 */
	public static function on_set_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void {
		if ( self::$syncing || self::TAXONOMY !== $taxonomy ) {
			return;
		}

		$object_id = absint( $object_id );
		if ( $object_id <= 0 ) {
			return;
		}

		$current_term_ids = wp_get_object_terms( $object_id, self::TAXONOMY, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $current_term_ids ) ) {
			return;
		}

		$current_term_ids = array_map( 'absint', $current_term_ids );
		foreach ( $current_term_ids as $term_id ) {
			Schema::upsert_items( $term_id, array( $object_id ) );
		}

		if ( ! $append && is_array( $old_tt_ids ) && ! empty( $old_tt_ids ) ) {
			$removed_tt_ids = array_diff( array_map( 'absint', $old_tt_ids ), array_map( 'absint', (array) $tt_ids ) );
			if ( ! empty( $removed_tt_ids ) ) {
				foreach ( $removed_tt_ids as $tt_id ) {
					$term = get_term_by( 'term_taxonomy_id', $tt_id, self::TAXONOMY );
					if ( $term && ! is_wp_error( $term ) ) {
						Schema::remove_items( (int) $term->term_id, array( $object_id ) );
					}
				}
			}
		}

		self::bump_cache_version();
	}

	/**
	 * Syncs deletions from wp_term_relationships.
	 *
	 * @param int    $object_id Object ID.
	 * @param array  $tt_ids    Deleted term taxonomy IDs.
	 * @param string $taxonomy  Taxonomy slug.
	 * @return void
	 */
	public static function on_deleted_term_relationships( $object_id, $tt_ids, $taxonomy ): void {
		if ( self::$syncing || self::TAXONOMY !== $taxonomy ) {
			return;
		}

		$object_id = absint( $object_id );
		foreach ( (array) $tt_ids as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', absint( $tt_id ), self::TAXONOMY );
			if ( $term && ! is_wp_error( $term ) ) {
				Schema::remove_items( (int) $term->term_id, array( $object_id ) );
			}
		}

		self::bump_cache_version();
	}

	/**
	 * Cleans up collection memberships when an attachment is permanently deleted.
	 *
	 * @param int $post_id Attachment post ID.
	 * @return void
	 */
	public static function on_delete_attachment( $post_id ): void {
		Schema::delete_attachment_items( absint( $post_id ) );
		self::bump_cache_version();
	}

	/**
	 * Cleans up wpmc_collection_items when a collection term is deleted directly.
	 *
	 * @param int    $term_id          Term ID.
	 * @param int    $tt_id            Term taxonomy ID.
	 * @param string $taxonomy         Taxonomy slug.
	 * @param mixed  $deleted_term     Deleted term object.
	 * @return void
	 */
	public static function on_delete_term( $term_id, $tt_id, $taxonomy, $deleted_term ): void {
		if ( self::TAXONOMY !== $taxonomy ) {
			return;
		}
		Schema::delete_collection_items( absint( $term_id ) );
		self::bump_cache_version();
	}

	/**
	 * Assigns newly uploaded attachments to an existing or newly created collection
	 * when wpmc_collection_id or wpmc_new_collection_name is provided in the upload request.
	 *
	 * @param int $attachment_id Newly created attachment post ID.
	 * @return void
	 */
	public static function on_add_attachment( int $attachment_id ): void {
		if ( ! Permissions::can_read_collections() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Handled by async-upload / media-new nonce.
		$collection_id = isset( $_REQUEST['wpmc_collection_id'] ) ? absint( $_REQUEST['wpmc_collection_id'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$new_name = isset( $_REQUEST['wpmc_new_collection_name'] )
			? trim( sanitize_text_field( wp_unslash( $_REQUEST['wpmc_new_collection_name'] ) ) )
			: '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$new_parent_id = isset( $_REQUEST['wpmc_new_collection_parent'] ) ? absint( $_REQUEST['wpmc_new_collection_parent'] ) : 0;

		if ( '' !== $new_name && mb_strlen( $new_name ) <= 120 && Permissions::can_create_collection() ) {
			if ( $new_parent_id > 0 && ( ! term_exists( $new_parent_id, self::TAXONOMY ) || self::get_depth_for_parent( $new_parent_id ) > 3 ) ) {
				$new_parent_id = 0;
			}

			$existing = term_exists( $new_name, self::TAXONOMY, $new_parent_id );
			if ( is_array( $existing ) && isset( $existing['term_id'] ) ) {
				$collection_id = (int) $existing['term_id'];
			} elseif ( is_int( $existing ) && $existing > 0 ) {
				$collection_id = $existing;
			} else {
				$inserted = wp_insert_term(
					$new_name,
					self::TAXONOMY,
					array( 'parent' => $new_parent_id )
				);
				if ( ! is_wp_error( $inserted ) && isset( $inserted['term_id'] ) ) {
					$collection_id = (int) $inserted['term_id'];
					update_term_meta( $collection_id, self::META_VISIBILITY, 'public' );
					update_term_meta( $collection_id, self::META_COLLECTION_TYPE, 'static' );
					update_term_meta( $collection_id, self::META_OWNER_ID, get_current_user_id() );
					self::bump_cache_version();
				}
			}
		}

		if ( $collection_id <= 0 ) {
			return;
		}

		if ( ! term_exists( $collection_id, self::TAXONOMY ) ) {
			return;
		}
		if ( 'smart' === get_term_meta( $collection_id, self::META_COLLECTION_TYPE, true ) ) {
			return;
		}
		if ( ! Permissions::can_curate_collection( $collection_id ) ) {
			return;
		}

		self::add_items_to_collection( $collection_id, array( $attachment_id ) );
	}

	/**
	 * Computes collection depth (1-based; top-level = 1).
	 *
	 * @param int $parent_id Parent term ID.
	 * @return int
	 */
	public static function get_depth_for_parent( int $parent_id ): int {
		$depth   = 1;
		$current = absint( $parent_id );

		while ( $current > 0 && $depth <= 5 ) {
			++$depth;
			$term = get_term( $current, self::TAXONOMY );
			if ( ! $term || is_wp_error( $term ) ) {
				break;
			}
			$current = (int) $term->parent;
		}

		return $depth;
	}

	/**
	 * Bumps cache version for collection count/tree invalidation.
	 *
	 * @return void
	 */
	public static function bump_cache_version(): void {
		$version = (int) wp_cache_get( 'wpmc_cache_version', 'wpmc' );
		wp_cache_set( 'wpmc_cache_version', $version + 1, 'wpmc' );
	}
}
