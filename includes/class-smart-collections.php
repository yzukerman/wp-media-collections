<?php
/**
 * Smart (Automatic) Collections: EXIF Date Taken indexing and dynamic query resolution.
 *
 * @package WPMC
 */

namespace WPMC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Indexes EXIF date_taken and resolves smart collection rules into WP_Query args.
 */
class Smart_Collections {

	public const META_DATE_TAKEN       = '_wpmc_date_taken';
	public const BACKFILL_OPTION       = 'wpmc_date_taken_backfilled';

	/**
	 * Registers hooks for metadata indexing and smart query resolution.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_generate_metadata' ), 10, 2 );
		add_filter( 'wpmc_resolve_smart_collection_query', array( __CLASS__, 'resolve_query' ), 10, 4 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_backfill_existing_attachments' ) );
	}

	/**
	 * Extracts and stores _wpmc_date_taken (Y-m-d) when attachment metadata is generated.
	 *
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment post ID.
	 * @return array
	 */
	public static function on_generate_metadata( array $metadata, int $attachment_id ): array {
		self::index_attachment_date_taken( $attachment_id, $metadata );
		return $metadata;
	}

	/**
	 * Indexes EXIF created_timestamp into _wpmc_date_taken post meta.
	 *
	 * @param int   $attachment_id Attachment post ID.
	 * @param array $metadata      Optional attachment metadata array.
	 * @return string|null Indexed Y-m-d date or null if unavailable.
	 */
	public static function index_attachment_date_taken( int $attachment_id, array $metadata = array() ): ?string {
		if ( empty( $metadata ) ) {
			$meta = wp_get_attachment_metadata( $attachment_id );
			if ( is_array( $meta ) ) {
				$metadata = $meta;
			}
		}

		$timestamp = isset( $metadata['image_meta']['created_timestamp'] )
			? (int) $metadata['image_meta']['created_timestamp']
			: 0;

		if ( $timestamp <= 0 ) {
			delete_post_meta( $attachment_id, self::META_DATE_TAKEN );
			return null;
		}

		$date_str = gmdate( 'Y-m-d', $timestamp );
		update_post_meta( $attachment_id, self::META_DATE_TAKEN, $date_str );
		return $date_str;
	}

	/**
	 * One-time backfill for existing image attachments in the Media Library.
	 *
	 * @return void
	 */
	public static function maybe_backfill_existing_attachments(): void {
		if ( get_option( self::BACKFILL_OPTION ) ) {
			return;
		}
		self::backfill_date_taken();
		update_option( self::BACKFILL_OPTION, '1' );
	}

	/**
	 * Backfills _wpmc_date_taken for existing image attachments lacking it.
	 *
	 * @param int $limit Max attachments to process per run.
	 * @return int Number of attachments indexed.
	 */
	public static function backfill_date_taken( int $limit = 500 ): int {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => $limit,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array(
					array(
						'key'     => self::META_DATE_TAKEN,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		$indexed = 0;
		foreach ( $ids as $attachment_id ) {
			if ( null !== self::index_attachment_date_taken( (int) $attachment_id ) ) {
				++$indexed;
			}
		}

		return $indexed;
	}

	/**
	 * Sanitizes smart collection rules payload.
	 *
	 * @param mixed $raw_rules Raw rules array or JSON string.
	 * @return array
	 */
	public static function sanitize_rules( $raw_rules ): array {
		if ( is_string( $raw_rules ) ) {
			$decoded   = json_decode( $raw_rules, true );
			$raw_rules = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $raw_rules ) ) {
			$raw_rules = array();
		}

		$date_field = isset( $raw_rules['date_field'] ) && 'date_taken' === $raw_rules['date_field']
			? 'date_taken'
			: 'upload_date';

		$allowed_ops = array( 'last_days', 'between', 'after', 'before' );
		$operator    = isset( $raw_rules['operator'] ) && in_array( $raw_rules['operator'], $allowed_ops, true )
			? $raw_rules['operator']
			: 'last_days';

		$days       = isset( $raw_rules['days'] ) ? max( 1, absint( $raw_rules['days'] ) ) : 30;
		$start_date = self::sanitize_ymd( (string) ( $raw_rules['start_date'] ?? '' ) );
		$end_date   = self::sanitize_ymd( (string) ( $raw_rules['end_date'] ?? '' ) );

		return array(
			'date_field' => $date_field,
			'operator'   => $operator,
			'days'       => $days,
			'start_date' => $start_date,
			'end_date'   => $end_date,
		);
	}

	/**
	 * Validates a YYYY-MM-DD date string.
	 *
	 * @param string $value Raw date string.
	 * @return string Valid YYYY-MM-DD string or empty string.
	 */
	private static function sanitize_ymd( string $value ): string {
		$value = trim( $value );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
	}

	/**
	 * Resolves a smart collection into WP_Query args when a single smart collection is selected.
	 *
	 * @param array|null $resolved     Previously resolved args.
	 * @param int[]      $viewable_ids Accessible collection term IDs.
	 * @param array      $query_args   Original WP_Query args.
	 * @param string     $raw_operator 'IN' or 'AND'.
	 * @return array|null
	 */
	public static function resolve_query( $resolved, array $viewable_ids, array $query_args, string $raw_operator ) {
		if ( is_array( $resolved ) || 1 !== count( $viewable_ids ) ) {
			return $resolved;
		}

		$term_id = (int) $viewable_ids[0];
		$type    = get_term_meta( $term_id, Taxonomy::META_COLLECTION_TYPE, true );
		if ( 'smart' !== $type ) {
			return null;
		}

		$rules = self::sanitize_rules( get_term_meta( $term_id, Taxonomy::META_SMART_RULES, true ) );
		return self::apply_rules_to_query( $query_args, $rules );
	}

	/**
	 * Applies sanitized smart rules to WP_Query arguments.
	 *
	 * @param array $query_args Existing WP_Query args.
	 * @param array $rules      Sanitized smart rules.
	 * @return array
	 */
	public static function apply_rules_to_query( array $query_args, array $rules ): array {
		$rules = self::sanitize_rules( $rules );

		if ( 'date_taken' === $rules['date_field'] ) {
			$meta_query = isset( $query_args['meta_query'] ) && is_array( $query_args['meta_query'] )
				? $query_args['meta_query']
				: array();

			$clause = self::build_date_taken_meta_clause( $rules );
			if ( ! empty( $clause ) ) {
				$meta_query[]             = $clause;
				$query_args['meta_query'] = $meta_query;
			}
			return $query_args;
		}

		$date_query = isset( $query_args['date_query'] ) && is_array( $query_args['date_query'] )
			? $query_args['date_query']
			: array();

		$clause = self::build_upload_date_clause( $rules );
		if ( ! empty( $clause ) ) {
			$date_query[]             = $clause;
			$query_args['date_query'] = $date_query;
		}

		return $query_args;
	}

	/**
	 * Builds a WP_Query date_query clause for upload_date (post_date).
	 *
	 * @param array $rules Sanitized smart rules.
	 * @return array
	 */
	private static function build_upload_date_clause( array $rules ): array {
		$clause = array( 'inclusive' => true );

		switch ( $rules['operator'] ) {
			case 'last_days':
				$clause['after'] = gmdate( 'Y-m-d', strtotime( '-' . (int) $rules['days'] . ' days' ) );
				return $clause;
			case 'after':
				if ( '' !== $rules['start_date'] ) {
					$clause['after'] = $rules['start_date'];
					return $clause;
				}
				return array();
			case 'before':
				if ( '' !== $rules['end_date'] ) {
					$clause['before'] = $rules['end_date'];
					return $clause;
				}
				return array();
			case 'between':
				if ( '' !== $rules['start_date'] && '' !== $rules['end_date'] ) {
					$clause['after']  = $rules['start_date'];
					$clause['before'] = $rules['end_date'];
					return $clause;
				}
				return array();
		}

		return array();
	}

	/**
	 * Builds a WP_Query meta_query clause for _wpmc_date_taken.
	 *
	 * @param array $rules Sanitized smart rules.
	 * @return array
	 */
	private static function build_date_taken_meta_clause( array $rules ): array {
		switch ( $rules['operator'] ) {
			case 'last_days':
				return array(
					'key'     => self::META_DATE_TAKEN,
					'value'   => gmdate( 'Y-m-d', strtotime( '-' . (int) $rules['days'] . ' days' ) ),
					'compare' => '>=',
					'type'    => 'DATE',
				);
			case 'after':
				if ( '' !== $rules['start_date'] ) {
					return array(
						'key'     => self::META_DATE_TAKEN,
						'value'   => $rules['start_date'],
						'compare' => '>=',
						'type'    => 'DATE',
					);
				}
				return array();
			case 'before':
				if ( '' !== $rules['end_date'] ) {
					return array(
						'key'     => self::META_DATE_TAKEN,
						'value'   => $rules['end_date'],
						'compare' => '<=',
						'type'    => 'DATE',
					);
				}
				return array();
			case 'between':
				if ( '' !== $rules['start_date'] && '' !== $rules['end_date'] ) {
					return array(
						'key'     => self::META_DATE_TAKEN,
						'value'   => array( $rules['start_date'], $rules['end_date'] ),
						'compare' => 'BETWEEN',
						'type'    => 'DATE',
					);
				}
				return array();
		}

		return array();
	}

	/**
	 * Computes the matching attachment count for a smart collection.
	 *
	 * @param int $term_id Collection term ID.
	 * @return int
	 */
	public static function count_matching_items( int $term_id ): int {
		$rules = self::sanitize_rules( get_term_meta( $term_id, Taxonomy::META_SMART_RULES, true ) );
		$args  = self::apply_rules_to_query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			),
			$rules
		);

		$query = new \WP_Query( $args );
		return (int) $query->found_posts;
	}
}
