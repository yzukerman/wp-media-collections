<?php
/**
 * Capability and collection visibility enforcement.
 *
 * @package WPMC
 */

namespace WPMC;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Centralizes permission checks for collections and items.
 */
class Permissions {

	/**
	 * Whether the user can read/use collections in the Media Library.
	 *
	 * @param int|null $user_id Optional user ID (defaults to current user).
	 * @return bool
	 */
	public static function can_read_collections( ?int $user_id = null ): bool {
		$user_id = null === $user_id ? get_current_user_id() : $user_id;
		return $user_id > 0 && user_can( $user_id, 'upload_files' );
	}

	/**
	 * Whether the user can create a new collection.
	 *
	 * @param int|null $user_id Optional user ID (defaults to current user).
	 * @return bool
	 */
	public static function can_create_collection( ?int $user_id = null ): bool {
		return self::can_read_collections( $user_id );
	}

	/**
	 * Whether the user can view/filter by a specific collection.
	 *
	 * @param int      $term_id Collection term ID.
	 * @param int|null $user_id Optional user ID (defaults to current user).
	 * @return bool
	 */
	public static function can_view_collection( int $term_id, ?int $user_id = null ): bool {
		$user_id = null === $user_id ? get_current_user_id() : $user_id;
		if ( ! self::can_read_collections( $user_id ) ) {
			return false;
		}

		$visibility = get_term_meta( $term_id, Taxonomy::META_VISIBILITY, true );
		if ( 'private' !== $visibility ) {
			return true;
		}

		$owner_id = (int) get_term_meta( $term_id, Taxonomy::META_OWNER_ID, true );
		return $owner_id === $user_id || user_can( $user_id, 'edit_others_posts' );
	}

	/**
	 * Whether the user can edit, delete, or change items in a specific collection.
	 *
	 * @param int      $term_id Collection term ID.
	 * @param int|null $user_id Optional user ID (defaults to current user).
	 * @return bool
	 */
	public static function can_modify_collection( int $term_id, ?int $user_id = null ): bool {
		$user_id = null === $user_id ? get_current_user_id() : $user_id;
		if ( ! self::can_read_collections( $user_id ) ) {
			return false;
		}

		$owner_id = (int) get_term_meta( $term_id, Taxonomy::META_OWNER_ID, true );
		return $owner_id === $user_id || user_can( $user_id, 'edit_others_posts' );
	}

	/**
	 * Whether the user can add/remove/reorder items in a specific collection.
	 * Public collections can be curated by any user with upload_files; private
	 * collections are restricted to owner or edit_others_posts.
	 *
	 * @param int      $term_id Collection term ID.
	 * @param int|null $user_id Optional user ID (defaults to current user).
	 * @return bool
	 */
	public static function can_curate_collection( int $term_id, ?int $user_id = null ): bool {
		return self::can_view_collection( $term_id, $user_id );
	}

	/**
	 * Filters a list of collection term IDs to those visible to the user.
	 *
	 * @param int[]    $term_ids Collection term IDs.
	 * @param int|null $user_id  Optional user ID.
	 * @return int[]
	 */
	public static function filter_viewable_ids( array $term_ids, ?int $user_id = null ): array {
		$viewable = array();
		foreach ( $term_ids as $term_id ) {
			$term_id = absint( $term_id );
			if ( $term_id > 0 && self::can_view_collection( $term_id, $user_id ) ) {
				$viewable[] = $term_id;
			}
		}
		return $viewable;
	}
}
