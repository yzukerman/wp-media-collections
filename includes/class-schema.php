<?php
/**
 * Database schema, activation, and relational item table helpers.
 *
 * @package WPMC
 */

namespace WPMC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the custom wpmc_collection_items table.
 */
class Schema {

	public const DB_VERSION = '1.0.0';
	public const DB_OPTION  = 'wpmc_db_version';

	/**
	 * Returns the full table name for collection items.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'wpmc_collection_items';
	}

	/**
	 * Plugin activation handler.
	 *
	 * @return void
	 */
	public static function activate(): void {
		self::create_tables();
		update_option( self::DB_OPTION, self::DB_VERSION );
		Taxonomy::register_taxonomy();
		flush_rewrite_rules();
	}

	/**
	 * Plugin deactivation handler (non-destructive).
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		flush_rewrite_rules();
	}

	/**
	 * Runs table upgrades when DB_VERSION changes.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		$installed = get_option( self::DB_OPTION, '' );
		if ( self::DB_VERSION !== $installed ) {
			self::create_tables();
			update_option( self::DB_OPTION, self::DB_VERSION );
		}
	}

	/**
	 * Creates or updates the custom relational table via dbDelta().
	 *
	 * @return void
	 */
	public static function create_tables(): void {
		global $wpdb;

		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			collection_id BIGINT(20) UNSIGNED NOT NULL,
			attachment_id BIGINT(20) UNSIGNED NOT NULL,
			sort_order INT(10) UNSIGNED NOT NULL DEFAULT 0,
			added_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (collection_id, attachment_id),
			KEY idx_collection_order (collection_id, sort_order),
			KEY idx_attachment (attachment_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Inserts missing items into a collection, appending after the current max sort_order.
	 *
	 * @param int   $collection_id  Collection term ID.
	 * @param int[] $attachment_ids Attachment post IDs.
	 * @param int   $user_id        Acting user ID.
	 * @return int Number of newly inserted rows.
	 */
	public static function upsert_items( int $collection_id, array $attachment_ids, int $user_id = 0 ): int {
		global $wpdb;

		$collection_id  = absint( $collection_id );
		$attachment_ids = array_values( array_unique( array_filter( array_map( 'absint', $attachment_ids ) ) ) );

		if ( $collection_id <= 0 || empty( $attachment_ids ) ) {
			return 0;
		}

		$table = self::table_name();
		$max   = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(MAX(sort_order), 0) FROM {$table} WHERE collection_id = %d",
				$collection_id
			)
		);

		$inserted = 0;
		$now      = current_time( 'mysql', true );
		$user_id  = $user_id > 0 ? $user_id : get_current_user_id();

		foreach ( $attachment_ids as $attachment_id ) {
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM {$table} WHERE collection_id = %d AND attachment_id = %d LIMIT 1",
					$collection_id,
					$attachment_id
				)
			);

			if ( $exists ) {
				continue;
			}

			++$max;
			$result = $wpdb->insert(
				$table,
				array(
					'collection_id' => $collection_id,
					'attachment_id' => $attachment_id,
					'sort_order'    => $max,
					'added_by'      => $user_id,
					'added_at'      => $now,
				),
				array( '%d', '%d', '%d', '%d', '%s' )
			);

			if ( false !== $result ) {
				++$inserted;
			}
		}

		return $inserted;
	}

	/**
	 * Removes specific attachments from a collection.
	 *
	 * @param int   $collection_id  Collection term ID.
	 * @param int[] $attachment_ids Attachment post IDs.
	 * @return int Number of deleted rows.
	 */
	public static function remove_items( int $collection_id, array $attachment_ids ): int {
		global $wpdb;

		$collection_id  = absint( $collection_id );
		$attachment_ids = array_values( array_unique( array_filter( array_map( 'absint', $attachment_ids ) ) ) );

		if ( $collection_id <= 0 || empty( $attachment_ids ) ) {
			return 0;
		}

		$table        = self::table_name();
		$placeholders = implode( ',', array_fill( 0, count( $attachment_ids ), '%d' ) );
		$params       = array_merge( array( $collection_id ), $attachment_ids );

		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE collection_id = %d AND attachment_id IN ({$placeholders})",
				$params
			)
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Removes all item rows for a deleted collection.
	 *
	 * @param int $collection_id Collection term ID.
	 * @return int Number of deleted rows.
	 */
	public static function delete_collection_items( int $collection_id ): int {
		global $wpdb;

		$collection_id = absint( $collection_id );
		if ( $collection_id <= 0 ) {
			return 0;
		}

		$deleted = $wpdb->delete(
			self::table_name(),
			array( 'collection_id' => $collection_id ),
			array( '%d' )
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Removes all collection memberships for a deleted attachment.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return int Number of deleted rows.
	 */
	public static function delete_attachment_items( int $attachment_id ): int {
		global $wpdb;

		$attachment_id = absint( $attachment_id );
		if ( $attachment_id <= 0 ) {
			return 0;
		}

		$deleted = $wpdb->delete(
			self::table_name(),
			array( 'attachment_id' => $attachment_id ),
			array( '%d' )
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Persists custom sort_order for a collection's items.
	 *
	 * @param int   $collection_id Collection term ID.
	 * @param int[] $ordered_ids   Attachment IDs in desired order.
	 * @return void
	 */
	public static function set_collection_order( int $collection_id, array $ordered_ids ): void {
		global $wpdb;

		$collection_id = absint( $collection_id );
		$ordered_ids   = array_values( array_unique( array_filter( array_map( 'absint', $ordered_ids ) ) ) );

		if ( $collection_id <= 0 || empty( $ordered_ids ) ) {
			return;
		}

		$table    = self::table_name();
		$position = 1;

		foreach ( $ordered_ids as $attachment_id ) {
			$wpdb->update(
				$table,
				array( 'sort_order' => $position ),
				array(
					'collection_id' => $collection_id,
					'attachment_id' => $attachment_id,
				),
				array( '%d' ),
				array( '%d', '%d' )
			);
			++$position;
		}
	}

	/**
	 * Returns attachment IDs for a collection ordered by sort_order ASC.
	 *
	 * @param int $collection_id Collection term ID.
	 * @return int[]
	 */
	public static function get_collection_item_ids( int $collection_id ): array {
		global $wpdb;

		$collection_id = absint( $collection_id );
		if ( $collection_id <= 0 ) {
			return array();
		}

		$table = self::table_name();
		$rows  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT attachment_id FROM {$table} WHERE collection_id = %d ORDER BY sort_order ASC, added_at ASC",
				$collection_id
			)
		);

		return array_map( 'absint', is_array( $rows ) ? $rows : array() );
	}
}
