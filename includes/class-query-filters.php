<?php
/**
 * Query filtering and custom sort-order SQL integration across Media Library,
 * wp.media Modal, and REST /wp/v2/media.
 *
 * @package WPMC
 */

namespace WPMC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooks into WP_Query, AJAX attachment queries, and REST attachment queries.
 */
class Query_Filters {

	/**
	 * Registers query and attachment preparation hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'filter_ajax_query_attachments' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_pre_get_posts' ) );
		add_filter( 'rest_attachment_query', array( __CLASS__, 'filter_rest_attachment_query' ), 10, 2 );
		add_filter( 'posts_clauses', array( __CLASS__, 'filter_posts_clauses' ), 10, 2 );
		add_filter( 'wp_prepare_attachment_for_js', array( __CLASS__, 'prepare_attachment_for_js' ), 10, 3 );
	}

	/**
	 * Filters wp.media Grid View & Modal AJAX queries (including Gallery picker).
	 *
	 * @param array $query Query args passed to WP_Query.
	 * @return array
	 */
	public static function filter_ajax_query_attachments( array $query ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Handled by wp_ajax_query_attachments().
		$raw_collection = isset( $_REQUEST['query']['wpmc_collection'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['query']['wpmc_collection'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_operator = isset( $_REQUEST['query']['wpmc_operator'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['query']['wpmc_operator'] ) ) : 'IN';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$orderby = isset( $_REQUEST['query']['orderby'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['query']['orderby'] ) ) : '';

		if ( '' === $raw_collection && isset( $query['wpmc_collection'] ) ) {
			$raw_collection = sanitize_text_field( (string) $query['wpmc_collection'] );
		}
		if ( isset( $query['wpmc_operator'] ) ) {
			$raw_operator = sanitize_text_field( (string) $query['wpmc_operator'] );
		}
		if ( '' === $orderby && isset( $query['orderby'] ) ) {
			$orderby = sanitize_text_field( (string) $query['orderby'] );
		}

		return self::apply_collection_query_args( $query, $raw_collection, $raw_operator, $orderby );
	}

	/**
	 * Filters Media Library List View (upload.php?mode=list) and direct WP_Query calls.
	 *
	 * @param \WP_Query $wp_query Query instance.
	 * @return void
	 */
	public static function filter_pre_get_posts( \WP_Query $wp_query ): void {
		if ( ! is_admin() || ! $wp_query->is_main_query() ) {
			return;
		}

		if ( 'attachment' !== $wp_query->get( 'post_type' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Standard admin list table GET filter.
		$raw_collection = isset( $_GET['wpmc_collection'] ) ? sanitize_text_field( wp_unslash( $_GET['wpmc_collection'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw_operator = isset( $_GET['wpmc_operator'] ) ? sanitize_text_field( wp_unslash( $_GET['wpmc_operator'] ) ) : 'IN';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) ? sanitize_text_field( wp_unslash( $_GET['orderby'] ) ) : '';

		if ( '' === $raw_collection ) {
			return;
		}

		$updated = self::apply_collection_query_args( $wp_query->query_vars, $raw_collection, $raw_operator, $orderby );
		foreach ( $updated as $key => $value ) {
			$wp_query->set( $key, $value );
		}
	}

	/**
	 * Filters /wp/v2/media REST API queries (used by Gutenberg Media Picker).
	 *
	 * @param array            $args    WP_Query arguments.
	 * @param \WP_REST_Request $request REST request.
	 * @return array
	 */
	public static function filter_rest_attachment_query( array $args, \WP_REST_Request $request ): array {
		$raw_collection = sanitize_text_field( (string) $request->get_param( 'wpmc_collection' ) );
		$raw_operator   = sanitize_text_field( (string) ( $request->get_param( 'wpmc_operator' ) ?? 'IN' ) );
		$orderby        = sanitize_text_field( (string) ( $request->get_param( 'orderby' ) ?? '' ) );

		return self::apply_collection_query_args( $args, $raw_collection, $raw_operator, $orderby );
	}

	/**
	 * Resolves collection filter & custom order parameters into WP_Query args.
	 *
	 * @param array  $query_args     Existing WP_Query args.
	 * @param string $raw_collection Comma-separated term IDs or 'unassigned'.
	 * @param string $raw_operator   'IN' or 'AND'.
	 * @param string $orderby        Optional orderby value.
	 * @return array
	 */
	public static function apply_collection_query_args(
		array $query_args,
		string $raw_collection,
		string $raw_operator = 'IN',
		string $orderby = ''
	): array {
		$raw_collection = trim( $raw_collection );
		if ( '' === $raw_collection ) {
			return $query_args;
		}

		$tax_query = isset( $query_args['tax_query'] ) && is_array( $query_args['tax_query'] )
			? $query_args['tax_query']
			: array();

		if ( 'unassigned' === $raw_collection ) {
			$tax_query[] = array(
				'taxonomy' => Taxonomy::TAXONOMY,
				'operator' => 'NOT EXISTS',
			);
			$query_args['tax_query'] = $tax_query;
			return $query_args;
		}

		$requested_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', explode( ',', $raw_collection ) )
				)
			)
		);

		if ( empty( $requested_ids ) ) {
			return $query_args;
		}

		$viewable_ids = Permissions::filter_viewable_ids( $requested_ids );
		if ( empty( $viewable_ids ) ) {
			$query_args['post__in'] = array( 0 );
			return $query_args;
		}

		/**
		 * Phase 2 extension point for Smart / Automatic Collections.
		 *
		 * @param array|null $resolved_args Null to fall back to static taxonomy query.
		 * @param int[]      $viewable_ids  Accessible collection term IDs.
		 * @param array      $query_args    Original WP_Query args.
		 * @param string     $raw_operator  'IN' or 'AND'.
		 */
		$smart_args = apply_filters( 'wpmc_resolve_smart_collection_query', null, $viewable_ids, $query_args, $raw_operator );
		if ( is_array( $smart_args ) ) {
			return $smart_args;
		}

		$operator = 'AND' === strtoupper( $raw_operator ) ? 'AND' : 'IN';

		if ( 'AND' === $operator && count( $viewable_ids ) > 1 ) {
			$and_group = array( 'relation' => 'AND' );
			foreach ( $viewable_ids as $term_id ) {
				$and_group[] = array(
					'taxonomy' => Taxonomy::TAXONOMY,
					'field'    => 'term_id',
					'terms'    => array( $term_id ),
					'operator' => 'IN',
				);
			}
			$tax_query[] = $and_group;
		} else {
			$tax_query[] = array(
				'taxonomy' => Taxonomy::TAXONOMY,
				'field'    => 'term_id',
				'terms'    => $viewable_ids,
				'operator' => 'IN',
			);
		}

		$query_args['tax_query'] = $tax_query;

		if ( 'wpmc_collection_order' === $orderby && 1 === count( $viewable_ids ) ) {
			$query_args['wpmc_order_collection_id'] = $viewable_ids[0];
			$query_args['orderby']                  = 'wpmc_collection_order';
		}

		return $query_args;
	}

	/**
	 * Joins wpmc_collection_items when ordering by wpmc_collection_order.
	 *
	 * @param array     $clauses  SQL clauses.
	 * @param \WP_Query $wp_query Query instance.
	 * @return array
	 */
	public static function filter_posts_clauses( array $clauses, \WP_Query $wp_query ): array {
		global $wpdb;

		$collection_id = absint( $wp_query->get( 'wpmc_order_collection_id' ) );
		if ( $collection_id <= 0 || 'wpmc_collection_order' !== $wp_query->get( 'orderby' ) ) {
			return $clauses;
		}

		$table = Schema::table_name();
		$clauses['join'] .= $wpdb->prepare(
			" LEFT JOIN {$table} AS wpmc_ci ON (wpmc_ci.attachment_id = {$wpdb->posts}.ID AND wpmc_ci.collection_id = %d)",
			$collection_id
		);
		$clauses['orderby'] = "COALESCE(wpmc_ci.sort_order, 2147483647) ASC, {$wpdb->posts}.post_date DESC";

		return $clauses;
	}

	/**
	 * Exposes collection IDs on attachment JS models used by wp.media.
	 *
	 * @param array      $response   Prepared attachment data.
	 * @param \WP_Post   $attachment Attachment post.
	 * @param array|bool $meta       Attachment metadata.
	 * @return array
	 */
	public static function prepare_attachment_for_js( array $response, \WP_Post $attachment, $meta ): array {
		$term_ids = wp_get_object_terms( $attachment->ID, Taxonomy::TAXONOMY, array( 'fields' => 'ids' ) );
		$response['wpmc_collection_ids'] = is_wp_error( $term_ids )
			? array()
			: Permissions::filter_viewable_ids( array_map( 'absint', $term_ids ) );

		return $response;
	}
}
