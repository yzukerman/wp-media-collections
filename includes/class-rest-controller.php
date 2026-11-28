<?php
/**
 * REST API controller for /wp-json/wpmc/v1/collections.
 *
 * @package WPMC
 */

namespace WPMC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles CRUD, item assignment, and ordering for collections.
 */
class REST_Controller extends \WP_REST_Controller {

	/**
	 * Registers REST routes on rest_api_init.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action(
			'rest_api_init',
			static function (): void {
				$controller = new self();
				$controller->register_routes();
			}
		);
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->namespace = 'wpmc/v1';
		$this->rest_base = 'collections';
	}

	/**
	 * Registers all collection endpoints.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'read_permission_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_permission_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'modify_permission_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'modify_permission_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)/items',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_items' ),
					'permission_callback' => array( $this, 'curate_permission_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_items' ),
					'permission_callback' => array( $this, 'curate_permission_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)/order',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_order' ),
					'permission_callback' => array( $this, 'curate_permission_check' ),
				),
			)
		);
	}

	/**
	 * Permission check for reading collections.
	 *
	 * @return bool
	 */
	public function read_permission_check(): bool {
		return Permissions::can_read_collections();
	}

	/**
	 * Permission check for creating a collection.
	 *
	 * @return bool
	 */
	public function create_permission_check(): bool {
		return Permissions::can_create_collection();
	}

	/**
	 * Permission check for modifying or deleting a collection.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool
	 */
	public function modify_permission_check( \WP_REST_Request $request ): bool {
		return Permissions::can_modify_collection( absint( $request['id'] ) );
	}

	/**
	 * Permission check for adding/removing/reordering items in a collection.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool
	 */
	public function curate_permission_check( \WP_REST_Request $request ): bool {
		return Permissions::can_curate_collection( absint( $request['id'] ) );
	}

	/**
	 * Lists accessible collections plus total/unassigned media counts.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		$search     = sanitize_text_field( (string) ( $request->get_param( 'search' ) ?? '' ) );
		$orderby    = sanitize_text_field( (string) ( $request->get_param( 'orderby' ) ?? 'name' ) );
		$visibility = sanitize_text_field( (string) ( $request->get_param( 'visibility' ) ?? '' ) );
		$parent     = $request->get_param( 'parent' );

		$args = array(
			'taxonomy'   => Taxonomy::TAXONOMY,
			'hide_empty' => false,
			'orderby'    => in_array( $orderby, array( 'name', 'count', 'id' ), true ) ? $orderby : 'name',
			'order'      => 'count' === $orderby ? 'DESC' : 'ASC',
		);

		if ( '' !== $search ) {
			$args['search'] = $search;
		}
		if ( null !== $parent && '' !== $parent ) {
			$args['parent'] = absint( $parent );
		}

		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}

		$collections = array();
		foreach ( $terms as $term ) {
			if ( ! Permissions::can_view_collection( (int) $term->term_id ) ) {
				continue;
			}
			$item = $this->format_collection( $term );
			if ( '' !== $visibility && $item['visibility'] !== $visibility ) {
				continue;
			}
			$collections[] = $item;
		}

		return rest_ensure_response(
			array(
				'collections' => $collections,
				'counts'      => self::get_media_summary_counts(),
			)
		);
	}

	/**
	 * Creates a new collection.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$name = sanitize_text_field( (string) $request->get_param( 'name' ) );
		$name = trim( $name );

		if ( '' === $name || mb_strlen( $name ) > 120 ) {
			return new \WP_Error(
				'wpmc_invalid_name',
				__( 'Collection name is required and must be 120 characters or fewer.', 'wp-media-collections' ),
				array( 'status' => 400 )
			);
		}

		$parent_id = absint( $request->get_param( 'parent_id' ) ?? 0 );
		if ( $parent_id > 0 ) {
			if ( ! term_exists( $parent_id, Taxonomy::TAXONOMY ) ) {
				return new \WP_Error( 'wpmc_invalid_parent', __( 'Parent collection does not exist.', 'wp-media-collections' ), array( 'status' => 400 ) );
			}
			if ( Taxonomy::get_depth_for_parent( $parent_id ) > 3 ) {
				return new \WP_Error( 'wpmc_max_depth', __( 'Collections can be nested up to 3 levels deep.', 'wp-media-collections' ), array( 'status' => 400 ) );
			}
		}

		if ( term_exists( $name, Taxonomy::TAXONOMY, $parent_id ) ) {
			return new \WP_Error(
				'wpmc_duplicate_name',
				__( 'A collection with that name already exists.', 'wp-media-collections' ),
				array( 'status' => 400 )
			);
		}

		$description = sanitize_textarea_field( (string) ( $request->get_param( 'description' ) ?? '' ) );
		$result      = wp_insert_term(
			$name,
			Taxonomy::TAXONOMY,
			array(
				'description' => $description,
				'parent'      => $parent_id,
			)
		);

		if ( is_wp_error( $result ) ) {
			return new \WP_Error( 'wpmc_create_failed', $result->get_error_message(), array( 'status' => 400 ) );
		}

		$term_id         = (int) $result['term_id'];
		$visibility      = 'private' === $request->get_param( 'visibility' ) ? 'private' : 'public';
		$color           = sanitize_hex_color( (string) ( $request->get_param( 'color' ) ?? '' ) ) ?: '';
		$collection_type = 'smart' === $request->get_param( 'collection_type' ) ? 'smart' : 'static';
		$smart_rules     = $request->get_param( 'smart_rules' );

		$smart_rules_json = '{}';
		if ( 'smart' === $collection_type ) {
			$smart_rules_json = wp_json_encode( Smart_Collections::sanitize_rules( $smart_rules ) );
		} elseif ( is_array( $smart_rules ) ) {
			$smart_rules_json = wp_json_encode( $smart_rules );
		}

		update_term_meta( $term_id, Taxonomy::META_VISIBILITY, $visibility );
		update_term_meta( $term_id, Taxonomy::META_COLOR, $color );
		update_term_meta( $term_id, Taxonomy::META_COLLECTION_TYPE, $collection_type );
		update_term_meta( $term_id, Taxonomy::META_OWNER_ID, get_current_user_id() );
		update_term_meta( $term_id, Taxonomy::META_SMART_RULES, $smart_rules_json );

		$term = get_term( $term_id, Taxonomy::TAXONOMY );
		return rest_ensure_response( $this->format_collection( $term ) );
	}

	/**
	 * Updates collection metadata or parent.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$term_id = absint( $request['id'] );
		$term    = get_term( $term_id, Taxonomy::TAXONOMY );
		if ( ! $term || is_wp_error( $term ) ) {
			return new \WP_Error( 'wpmc_not_found', __( 'Collection not found.', 'wp-media-collections' ), array( 'status' => 404 ) );
		}

		$target_parent = $request->has_param( 'parent_id' )
			? absint( $request->get_param( 'parent_id' ) )
			: (int) $term->parent;

		$update_args = array();
		if ( $request->has_param( 'name' ) ) {
			$name = trim( sanitize_text_field( (string) $request->get_param( 'name' ) ) );
			if ( '' === $name || mb_strlen( $name ) > 120 ) {
				return new \WP_Error( 'wpmc_invalid_name', __( 'Collection name must be 1–120 characters.', 'wp-media-collections' ), array( 'status' => 400 ) );
			}
			$existing    = term_exists( $name, Taxonomy::TAXONOMY, $target_parent );
			$existing_id = is_array( $existing ) ? (int) ( $existing['term_id'] ?? 0 ) : (int) $existing;
			if ( strtolower( $name ) !== strtolower( $term->name ) && $existing_id > 0 && $existing_id !== $term_id ) {
				return new \WP_Error( 'wpmc_duplicate_name', __( 'A collection with that name already exists.', 'wp-media-collections' ), array( 'status' => 400 ) );
			}
			$update_args['name'] = $name;
		}
		if ( $request->has_param( 'description' ) ) {
			$update_args['description'] = sanitize_textarea_field( (string) $request->get_param( 'description' ) );
		}
		if ( $request->has_param( 'parent_id' ) ) {
			$parent_id = absint( $request->get_param( 'parent_id' ) );
			if ( $parent_id === $term_id ) {
				return new \WP_Error( 'wpmc_invalid_parent', __( 'A collection cannot be its own parent.', 'wp-media-collections' ), array( 'status' => 400 ) );
			}
			if ( $parent_id > 0 && Taxonomy::get_depth_for_parent( $parent_id ) > 3 ) {
				return new \WP_Error( 'wpmc_max_depth', __( 'Collections can be nested up to 3 levels deep.', 'wp-media-collections' ), array( 'status' => 400 ) );
			}
			$update_args['parent'] = $parent_id;
		}

		if ( ! empty( $update_args ) ) {
			$updated = wp_update_term( $term_id, Taxonomy::TAXONOMY, $update_args );
			if ( is_wp_error( $updated ) ) {
				return new \WP_Error( 'wpmc_update_failed', $updated->get_error_message(), array( 'status' => 400 ) );
			}
		}

		if ( $request->has_param( 'visibility' ) ) {
			update_term_meta( $term_id, Taxonomy::META_VISIBILITY, 'private' === $request->get_param( 'visibility' ) ? 'private' : 'public' );
		}
		if ( $request->has_param( 'color' ) ) {
			update_term_meta( $term_id, Taxonomy::META_COLOR, sanitize_hex_color( (string) $request->get_param( 'color' ) ) ?: '' );
		}
		if ( $request->has_param( 'cover_attachment_id' ) ) {
			update_term_meta( $term_id, Taxonomy::META_COVER_ATTACHMENT_ID, absint( $request->get_param( 'cover_attachment_id' ) ) );
		}
		if ( $request->has_param( 'smart_rules' ) ) {
			$sanitized_rules = Smart_Collections::sanitize_rules( $request->get_param( 'smart_rules' ) );
			update_term_meta( $term_id, Taxonomy::META_SMART_RULES, wp_json_encode( $sanitized_rules ) );
		}

		return rest_ensure_response( $this->format_collection( get_term( $term_id, Taxonomy::TAXONOMY ) ) );
	}

	/**
	 * Deletes a collection without touching attachment posts or files.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$term_id           = absint( $request['id'] );
		$reassign_children = (bool) $request->get_param( 'reassign_children' );
		$result            = Taxonomy::delete_collection_non_destructive( $term_id, $reassign_children );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'deleted' => true,
				'id'      => $term_id,
				'counts'  => self::get_media_summary_counts(),
			)
		);
	}

	/**
	 * Assigns attachments to a collection.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_items( \WP_REST_Request $request ) {
		$term_id = absint( $request['id'] );
		if ( ! term_exists( $term_id, Taxonomy::TAXONOMY ) ) {
			return new \WP_Error( 'wpmc_not_found', __( 'Collection not found.', 'wp-media-collections' ), array( 'status' => 404 ) );
		}
		if ( 'smart' === get_term_meta( $term_id, Taxonomy::META_COLLECTION_TYPE, true ) ) {
			return new \WP_Error( 'wpmc_smart_readonly', __( 'Cannot manually add items to an automatic collection.', 'wp-media-collections' ), array( 'status' => 400 ) );
		}

		$attachment_ids = (array) $request->get_param( 'attachment_ids' );
		$assigned       = Taxonomy::add_items_to_collection( $term_id, $attachment_ids );

		return rest_ensure_response(
			array(
				'collection_id' => $term_id,
				'assigned_ids'  => $assigned,
				'collection'    => $this->format_collection( get_term( $term_id, Taxonomy::TAXONOMY ) ),
				'counts'        => self::get_media_summary_counts(),
			)
		);
	}

	/**
	 * Removes attachments from a collection.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function remove_items( \WP_REST_Request $request ) {
		$term_id = absint( $request['id'] );
		if ( ! term_exists( $term_id, Taxonomy::TAXONOMY ) ) {
			return new \WP_Error( 'wpmc_not_found', __( 'Collection not found.', 'wp-media-collections' ), array( 'status' => 404 ) );
		}
		if ( 'smart' === get_term_meta( $term_id, Taxonomy::META_COLLECTION_TYPE, true ) ) {
			return new \WP_Error( 'wpmc_smart_readonly', __( 'Cannot manually remove items from an automatic collection.', 'wp-media-collections' ), array( 'status' => 400 ) );
		}

		$attachment_ids = (array) $request->get_param( 'attachment_ids' );
		$removed        = Taxonomy::remove_items_from_collection( $term_id, $attachment_ids );

		return rest_ensure_response(
			array(
				'collection_id' => $term_id,
				'removed_ids'   => $removed,
				'collection'    => $this->format_collection( get_term( $term_id, Taxonomy::TAXONOMY ) ),
				'counts'        => self::get_media_summary_counts(),
			)
		);
	}

	/**
	 * Persists manual sort_order for items in a collection.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_order( \WP_REST_Request $request ) {
		$term_id = absint( $request['id'] );
		if ( ! term_exists( $term_id, Taxonomy::TAXONOMY ) ) {
			return new \WP_Error( 'wpmc_not_found', __( 'Collection not found.', 'wp-media-collections' ), array( 'status' => 404 ) );
		}

		$ordered_ids = (array) $request->get_param( 'ordered_ids' );
		Schema::set_collection_order( $term_id, $ordered_ids );

		return rest_ensure_response(
			array(
				'collection_id' => $term_id,
				'ordered_ids'   => Schema::get_collection_item_ids( $term_id ),
			)
		);
	}

	/**
	 * Formats a WP_Term into a clean API representation.
	 *
	 * @param \WP_Term $term Collection term.
	 * @return array
	 */
	public function format_collection( \WP_Term $term ): array {
		$collection_type = get_term_meta( $term->term_id, Taxonomy::META_COLLECTION_TYPE, true ) ?: 'static';
		$smart_rules_raw = get_term_meta( $term->term_id, Taxonomy::META_SMART_RULES, true );
		$smart_rules     = json_decode( (string) $smart_rules_raw, true );
		$count           = 'smart' === $collection_type
			? Smart_Collections::count_matching_items( (int) $term->term_id )
			: (int) $term->count;

		return array(
			'id'                  => (int) $term->term_id,
			'name'                => $term->name,
			'slug'                => $term->slug,
			'description'         => $term->description,
			'parent_id'           => (int) $term->parent,
			'count'               => $count,
			'visibility'          => get_term_meta( $term->term_id, Taxonomy::META_VISIBILITY, true ) ?: 'public',
			'color'               => (string) get_term_meta( $term->term_id, Taxonomy::META_COLOR, true ),
			'cover_attachment_id' => (int) get_term_meta( $term->term_id, Taxonomy::META_COVER_ATTACHMENT_ID, true ),
			'collection_type'     => $collection_type,
			'smart_rules'         => is_array( $smart_rules ) ? $smart_rules : new \stdClass(),
			'owner_id'            => (int) get_term_meta( $term->term_id, Taxonomy::META_OWNER_ID, true ),
		);
	}

	/**
	 * Computes total and unassigned media counts (cached via wp_cache).
	 *
	 * @return array{total:int,unassigned:int}
	 */
	public static function get_media_summary_counts(): array {
		global $wpdb;

		$version   = (int) wp_cache_get( 'wpmc_cache_version', 'wpmc' );
		$cache_key = 'summary_counts_' . $version;
		$cached    = wp_cache_get( $cache_key, 'wpmc' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$total = (int) $wpdb->get_var(
			"SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit'"
		);

		$assigned = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID)
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
				INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
				WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND tt.taxonomy = %s",
				Taxonomy::TAXONOMY
			)
		);

		$counts = array(
			'total'      => $total,
			'unassigned' => max( 0, $total - $assigned ),
		);
		wp_cache_set( $cache_key, $counts, 'wpmc', 300 );

		return $counts;
	}
}
