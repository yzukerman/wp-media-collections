<?php
/**
 * Unit test runner for WPMC Phase 1 core logic.
 *
 * @package WPMC\Tests
 */

require_once __DIR__ . '/bootstrap.php';

$passed = 0;
$failed = 0;

function wpmc_assert_true( bool $condition, string $label ): void {
	global $passed, $failed;
	if ( $condition ) {
		++$passed;
		echo "[PASS] {$label}\n";
	} else {
		++$failed;
		echo "[FAIL] {$label}\n";
	}
}

function wpmc_assert_equals( $expected, $actual, string $label ): void {
	global $passed, $failed;
	if ( $expected === $actual ) {
		++$passed;
		echo "[PASS] {$label}\n";
	} else {
		++$failed;
		echo "[FAIL] {$label} — expected " . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . "\n";
	}
}

// 1. Permissions & Private Collection Isolation.
WPMC_Test_Store::reset();
wp_insert_term( 'Public Collection', WPMC\Taxonomy::TAXONOMY ); // term_id 101
update_term_meta( 101, WPMC\Taxonomy::META_VISIBILITY, 'public' );
update_term_meta( 101, WPMC\Taxonomy::META_OWNER_ID, 1 );

wp_insert_term( 'Private Admin Collection', WPMC\Taxonomy::TAXONOMY ); // term_id 102
update_term_meta( 102, WPMC\Taxonomy::META_VISIBILITY, 'private' );
update_term_meta( 102, WPMC\Taxonomy::META_OWNER_ID, 1 );

WPMC_Test_Store::$current_user_id = 2; // Author: upload_files=true, edit_others_posts=false.
wpmc_assert_true( WPMC\Permissions::can_read_collections(), 'Author can read collections' );
wpmc_assert_true( WPMC\Permissions::can_view_collection( 101 ), 'Author can view public collection' );
wpmc_assert_true( ! WPMC\Permissions::can_view_collection( 102 ), 'Author cannot view another user private collection' );
wpmc_assert_true( ! WPMC\Permissions::can_modify_collection( 101 ), 'Author cannot modify another user collection' );
wpmc_assert_equals( array( 101 ), WPMC\Permissions::filter_viewable_ids( array( 101, 102 ) ), 'filter_viewable_ids strips private collection' );

WPMC_Test_Store::$current_user_id = 3; // Subscriber: upload_files=false.
wpmc_assert_true( ! WPMC\Permissions::can_read_collections(), 'User without upload_files cannot read collections' );

// 2. Query Filters (Unassigned, IN, AND, Private Leak Prevention, Custom Order).
WPMC_Test_Store::$current_user_id = 2;
$unassigned_q = WPMC\Query_Filters::apply_collection_query_args( array(), 'unassigned' );
wpmc_assert_equals( 'NOT EXISTS', $unassigned_q['tax_query'][0]['operator'], 'unassigned sets NOT EXISTS tax_query' );

$private_leak_q = WPMC\Query_Filters::apply_collection_query_args( array(), '102' );
wpmc_assert_equals( array( 0 ), $private_leak_q['post__in'], 'inaccessible private collection forces post__in => [0]' );

WPMC_Test_Store::$current_user_id = 1;
$and_q = WPMC\Query_Filters::apply_collection_query_args( array(), '101,102', 'AND' );
wpmc_assert_equals( 'AND', $and_q['tax_query'][0]['relation'], 'AND operator sets relation => AND for multiple collections' );

$ordered_q = WPMC\Query_Filters::apply_collection_query_args( array(), '101', 'IN', 'wpmc_collection_order' );
wpmc_assert_equals( 101, $ordered_q['wpmc_order_collection_id'], 'custom order sets wpmc_order_collection_id' );

$wp_query = new WP_Query();
$wp_query->set( 'wpmc_order_collection_id', 101 );
$wp_query->set( 'orderby', 'wpmc_collection_order' );
$clauses = WPMC\Query_Filters::filter_posts_clauses( array( 'join' => '', 'orderby' => '' ), $wp_query );
wpmc_assert_true( str_contains( $clauses['join'], 'wp_wpmc_collection_items AS wpmc_ci' ), 'filter_posts_clauses adds LEFT JOIN on collection_items' );
wpmc_assert_true( str_contains( $clauses['orderby'], 'wpmc_ci.sort_order' ), 'filter_posts_clauses orders by sort_order' );

// 3. Multi-Collection Integrity, Custom Ordering & Non-Destructive Delete.
WPMC_Test_Store::$posts[501] = array( 'post_type' => 'attachment' );
WPMC_Test_Store::$posts[502] = array( 'post_type' => 'attachment' );

WPMC\Taxonomy::add_items_to_collection( 101, array( 501, 502 ) );
WPMC\Taxonomy::add_items_to_collection( 102, array( 502, 501 ) );

wpmc_assert_equals( array( 501, 502 ), WPMC\Schema::get_collection_item_ids( 101 ), 'Collection 101 preserves [501, 502] order' );
wpmc_assert_equals( array( 502, 501 ), WPMC\Schema::get_collection_item_ids( 102 ), 'Collection 102 preserves independent [502, 501] order' );

WPMC\Schema::set_collection_order( 101, array( 502, 501 ) );
wpmc_assert_equals( array( 502, 501 ), WPMC\Schema::get_collection_item_ids( 101 ), 'set_collection_order updates Collection 101 order' );

WPMC\Taxonomy::remove_items_from_collection( 101, array( 502 ) );
wpmc_assert_equals( array( 501 ), WPMC\Schema::get_collection_item_ids( 101 ), 'remove_items_from_collection removes 502 from 101' );
wpmc_assert_true( isset( WPMC_Test_Store::$posts[502] ), 'removing from collection does not delete attachment post' );

$deleted = WPMC\Taxonomy::delete_collection_non_destructive( 101 );
wpmc_assert_true( true === $deleted, 'delete_collection_non_destructive returns true' );
wpmc_assert_true( ! isset( WPMC_Test_Store::$terms[101] ), 'collection term 101 is deleted' );
wpmc_assert_equals( array(), WPMC\Schema::get_collection_item_ids( 101 ), 'collection 101 item rows are deleted' );
wpmc_assert_true( isset( WPMC_Test_Store::$posts[501] ) && isset( WPMC_Test_Store::$posts[502] ), 'non-destructive delete leaves all attachment posts intact' );
wpmc_assert_equals( array( 502, 501 ), WPMC\Schema::get_collection_item_ids( 102 ), 'deleting collection 101 leaves collection 102 intact' );

// 4. Nesting Depth Check (max 3 levels).
$l1 = wp_insert_term( 'Level 1', WPMC\Taxonomy::TAXONOMY );
$l2 = wp_insert_term( 'Level 2', WPMC\Taxonomy::TAXONOMY, array( 'parent' => $l1['term_id'] ) );
$l3 = wp_insert_term( 'Level 3', WPMC\Taxonomy::TAXONOMY, array( 'parent' => $l2['term_id'] ) );
wpmc_assert_equals( 3, WPMC\Taxonomy::get_depth_for_parent( $l2['term_id'] ), 'Level 3 child has depth 3' );
wpmc_assert_equals( 4, WPMC\Taxonomy::get_depth_for_parent( $l3['term_id'] ), 'Level 4 child reports depth 4 (exceeds max 3)' );

// 5. Phase 2 Smart (Automatic) Collections.
$sanitized = WPMC\Smart_Collections::sanitize_rules(
	array(
		'date_field' => 'date_taken',
		'operator'   => 'between',
		'start_date' => '2026-10-01',
		'end_date'   => '2026-10-31',
	)
);
wpmc_assert_equals( 'date_taken', $sanitized['date_field'], 'sanitize_rules preserves valid date_taken field' );
wpmc_assert_equals( 'between', $sanitized['operator'], 'sanitize_rules preserves valid between operator' );

$upload_q = WPMC\Smart_Collections::apply_rules_to_query(
	array(),
	array(
		'date_field' => 'upload_date',
		'operator'   => 'between',
		'start_date' => '2026-11-01',
		'end_date'   => '2026-11-28',
	)
);
wpmc_assert_equals( '2026-11-01', $upload_q['date_query'][0]['after'], 'upload_date between sets date_query after' );
wpmc_assert_equals( '2026-11-28', $upload_q['date_query'][0]['before'], 'upload_date between sets date_query before' );

$taken_q = WPMC\Smart_Collections::apply_rules_to_query(
	array(),
	array(
		'date_field' => 'date_taken',
		'operator'   => 'between',
		'start_date' => '2026-10-01',
		'end_date'   => '2026-10-31',
	)
);
wpmc_assert_equals( WPMC\Smart_Collections::META_DATE_TAKEN, $taken_q['meta_query'][0]['key'], 'date_taken sets _wpmc_date_taken meta_query' );
wpmc_assert_equals( 'BETWEEN', $taken_q['meta_query'][0]['compare'], 'date_taken between sets BETWEEN compare' );

$indexed_date = WPMC\Smart_Collections::index_attachment_date_taken(
	501,
	array( 'image_meta' => array( 'created_timestamp' => 1791936000 ) ) // 2026-10-14 UTC
);
wpmc_assert_equals( '2026-10-14', $indexed_date, 'index_attachment_date_taken formats EXIF timestamp to Y-m-d' );
wpmc_assert_equals( '2026-10-14', WPMC_Test_Store::$post_meta[501][ WPMC\Smart_Collections::META_DATE_TAKEN ], 'index_attachment_date_taken stores _wpmc_date_taken meta' );

// 6. Upload directly to existing or new collection.
WPMC_Test_Store::$current_user_id = 1;
WPMC_Test_Store::$posts[601]      = array( 'post_type' => 'attachment' );
WPMC_Test_Store::$posts[602]      = array( 'post_type' => 'attachment' );

$_REQUEST = array( 'wpmc_collection_id' => '102' );
WPMC\Taxonomy::on_add_attachment( 601 );
wpmc_assert_true( in_array( 601, WPMC\Schema::get_collection_item_ids( 102 ), true ), 'on_add_attachment assigns upload to existing collection' );

$_REQUEST = array( 'wpmc_new_collection_name' => 'Uploaded Set' );
WPMC\Taxonomy::on_add_attachment( 601 );
WPMC\Taxonomy::on_add_attachment( 602 );
$uploaded_term = get_term_by( 'name', 'Uploaded Set', WPMC\Taxonomy::TAXONOMY );
wpmc_assert_true( $uploaded_term instanceof WP_Term, 'on_add_attachment creates new collection by name' );
wpmc_assert_equals( array( 601, 602 ), WPMC\Schema::get_collection_item_ids( $uploaded_term->term_id ), 'on_add_attachment reuses newly created collection for batch uploads' );

$_REQUEST = array(
	'wpmc_new_collection_name'   => 'Uploaded Child',
	'wpmc_new_collection_parent' => '102',
);
WPMC\Taxonomy::on_add_attachment( 601 );
$uploaded_child = get_term_by( 'name', 'Uploaded Child', WPMC\Taxonomy::TAXONOMY );
wpmc_assert_true( $uploaded_child instanceof WP_Term && 102 === $uploaded_child->parent, 'on_add_attachment assigns parent_id to newly created collection' );
$_REQUEST = array();

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
