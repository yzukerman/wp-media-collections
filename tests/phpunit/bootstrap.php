<?php
/**
 * Lightweight WordPress function & $wpdb test stubs for unit testing WPMC without a live WP DB.
 *
 * @package WPMC\Tests
 */

define( 'ABSPATH', '/tmp/wp-stub/' );

/**
 * In-memory fake store for WP terms, term meta, posts, relationships, and custom table rows.
 */
class WPMC_Test_Store {
	public static int $current_user_id = 1;
	public static array $user_caps = array(
		1 => array( 'upload_files' => true, 'edit_others_posts' => true ),
		2 => array( 'upload_files' => true, 'edit_others_posts' => false ),
		3 => array( 'upload_files' => false, 'edit_others_posts' => false ),
	);
	public static array $posts = array();
	public static array $post_meta = array();
	public static array $terms = array();
	public static array $term_meta = array();
	public static array $relationships = array();
	public static array $collection_items = array();
	public static int $next_term_id = 100;

	public static function reset(): void {
		self::$current_user_id  = 1;
		self::$posts            = array();
		self::$post_meta        = array();
		self::$terms            = array();
		self::$term_meta        = array();
		self::$relationships    = array();
		self::$collection_items = array();
		self::$next_term_id     = 100;
	}
}

class WP_Error {
	public string $code;
	public string $message;
	public array $data;
	public function __construct( string $code = '', string $message = '', $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = is_array( $data ) ? $data : array();
	}
	public function get_error_message(): string {
		return $this->message;
	}
}

class WP_Term {
	public int $term_id;
	public string $name;
	public string $slug;
	public string $description;
	public int $parent;
	public int $count;
	public function __construct( array $data ) {
		$this->term_id     = (int) ( $data['term_id'] ?? 0 );
		$this->name        = (string) ( $data['name'] ?? '' );
		$this->slug        = (string) ( $data['slug'] ?? '' );
		$this->description = (string) ( $data['description'] ?? '' );
		$this->parent      = (int) ( $data['parent'] ?? 0 );
		$this->count       = (int) ( $data['count'] ?? 0 );
	}
}

class WP_Post {
	public int $ID;
	public string $post_type = 'attachment';
	public function __construct( int $id ) {
		$this->ID = $id;
	}
}

class WP_Query {
	public array $query_vars = array();
	public function get( string $key ) {
		return $this->query_vars[ $key ] ?? '';
	}
	public function set( string $key, $value ): void {
		$this->query_vars[ $key ] = $value;
	}
	public function is_main_query(): bool {
		return true;
	}
}

class WP_REST_Controller {
	protected string $namespace = '';
	protected string $rest_base = '';
}

class WP_REST_Server {
	public const READABLE  = 'GET';
	public const CREATABLE = 'POST';
	public const EDITABLE  = 'POST, PUT, PATCH';
	public const DELETABLE = 'DELETE';
}

class WP_REST_Request implements \ArrayAccess {
	private array $params;
	public function __construct( array $params = array() ) {
		$this->params = $params;
	}
	public function get_param( string $key ) {
		return $this->params[ $key ] ?? null;
	}
	public function has_param( string $key ): bool {
		return array_key_exists( $key, $this->params );
	}
	public function offsetExists( $offset ): bool { return isset( $this->params[ $offset ] ); }
	public function offsetGet( $offset ): mixed { return $this->params[ $offset ] ?? null; }
	public function offsetSet( $offset, $value ): void { $this->params[ $offset ] = $value; }
	public function offsetUnset( $offset ): void { unset( $this->params[ $offset ] ); }
}

class WPMC_Fake_WPDB {
	public string $prefix = 'wp_';
	public string $posts = 'wp_posts';
	public string $term_relationships = 'wp_term_relationships';
	public string $term_taxonomy = 'wp_term_taxonomy';

	public function prepare( string $query, ...$args ): string {
		if ( count( $args ) === 1 && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		foreach ( $args as $arg ) {
			$val   = is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
			$query = preg_replace( '/%[ds]/', $val, $query, 1 );
		}
		return $query;
	}

	public function get_var( string $query ) {
		if ( preg_match( '/MAX\(sort_order\).*collection_id = (\d+)/', $query, $m ) ) {
			$cid = (int) $m[1];
			$max = 0;
			foreach ( WPMC_Test_Store::$collection_items as $row ) {
				if ( $row['collection_id'] === $cid && $row['sort_order'] > $max ) {
					$max = $row['sort_order'];
				}
			}
			return $max;
		}
		if ( preg_match( '/SELECT 1 FROM .*collection_id = (\d+) AND attachment_id = (\d+)/', $query, $m ) ) {
			$key = $m[1] . ':' . $m[2];
			return isset( WPMC_Test_Store::$collection_items[ $key ] ) ? 1 : null;
		}
		return 0;
	}

	public function insert( string $table, array $data, array $format = array() ) {
		$key = $data['collection_id'] . ':' . $data['attachment_id'];
		WPMC_Test_Store::$collection_items[ $key ] = $data;
		return 1;
	}

	public function update( string $table, array $data, array $where ) {
		$key = $where['collection_id'] . ':' . $where['attachment_id'];
		if ( isset( WPMC_Test_Store::$collection_items[ $key ] ) ) {
			WPMC_Test_Store::$collection_items[ $key ] = array_merge( WPMC_Test_Store::$collection_items[ $key ], $data );
			return 1;
		}
		return 0;
	}

	public function delete( string $table, array $where ) {
		$count = 0;
		foreach ( WPMC_Test_Store::$collection_items as $key => $row ) {
			$match = true;
			foreach ( $where as $col => $val ) {
				if ( (int) $row[ $col ] !== (int) $val ) {
					$match = false;
					break;
				}
			}
			if ( $match ) {
				unset( WPMC_Test_Store::$collection_items[ $key ] );
				++$count;
			}
		}
		return $count;
	}

	public function query( string $query ) {
		if ( preg_match( '/DELETE FROM .*collection_id = (\d+) AND attachment_id IN \(([^)]+)\)/', $query, $m ) ) {
			$cid   = (int) $m[1];
			$ids   = array_map( 'intval', explode( ',', $m[2] ) );
			$count = 0;
			foreach ( $ids as $aid ) {
				$key = $cid . ':' . $aid;
				if ( isset( WPMC_Test_Store::$collection_items[ $key ] ) ) {
					unset( WPMC_Test_Store::$collection_items[ $key ] );
					++$count;
				}
			}
			return $count;
		}
		return 0;
	}

	public function get_col( string $query ): array {
		if ( preg_match( '/collection_id = (\d+)/', $query, $m ) ) {
			$cid  = (int) $m[1];
			$rows = array_filter(
				WPMC_Test_Store::$collection_items,
				static fn( $r ) => (int) $r['collection_id'] === $cid
			);
			usort( $rows, static fn( $a, $b ) => $a['sort_order'] <=> $b['sort_order'] );
			return array_map( static fn( $r ) => $r['attachment_id'], $rows );
		}
		return array();
	}
}

$GLOBALS['wpdb'] = new WPMC_Fake_WPDB();

function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return 'http://example.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/'; }
function register_activation_hook(): void {}
function register_deactivation_hook(): void {}
function add_action(): void {}
function add_filter(): void {}
function apply_filters( string $tag, $value ) { return $value; }
function __( string $text ): string { return $text; }
function absint( $val ): int { return abs( (int) $val ); }
function sanitize_text_field( string $str ): string { return trim( strip_tags( $str ) ); }
function sanitize_textarea_field( string $str ): string { return trim( strip_tags( $str ) ); }
function sanitize_hex_color( string $color ): string { return preg_match( '/^#[0-9a-fA-F]{6}$/', $color ) ? $color : ''; }
function wp_unslash( $val ) { return $val; }
function current_time( string $type, bool $gmt = false ): string { return '2026-11-28 09:30:00'; }
function get_current_user_id(): int { return WPMC_Test_Store::$current_user_id; }
function user_can( int $user_id, string $cap ): bool { return ! empty( WPMC_Test_Store::$user_caps[ $user_id ][ $cap ] ); }
function is_admin(): bool { return true; }
function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function wp_cache_get( string $key, string $group = '' ) { return false; }
function wp_cache_set( string $key, $data, string $group = '', int $ttl = 0 ): bool { return true; }
function get_option( string $opt, $default = false ) { return $default; }
function update_option( string $opt, $val ): bool { return true; }
function wp_json_encode( $data ): string { return json_encode( $data ); }
function rest_ensure_response( $data ) { return $data; }

function get_post_type( int $post_id ) {
	return WPMC_Test_Store::$posts[ $post_id ]['post_type'] ?? false;
}
function get_term( int $term_id, string $taxonomy ) {
	return WPMC_Test_Store::$terms[ $term_id ] ?? null;
}
function get_term_by( string $field, $value, string $taxonomy ) {
	foreach ( WPMC_Test_Store::$terms as $term ) {
		if ( 'name' === $field && $term->name === (string) $value ) {
			return $term;
		}
	}
	return false;
}
function term_exists( $term, string $taxonomy = '', ?int $parent = null ) {
	if ( is_numeric( $term ) ) {
		$id = (int) $term;
		return isset( WPMC_Test_Store::$terms[ $id ] ) ? $id : null;
	}
	foreach ( WPMC_Test_Store::$terms as $t ) {
		if ( $t->name === (string) $term && ( null === $parent || $t->parent === (int) $parent ) ) {
			return array( 'term_id' => $t->term_id );
		}
	}
	return null;
}
function get_terms( array $args ) {
	$parent = $args['parent'] ?? null;
	$out    = array();
	foreach ( WPMC_Test_Store::$terms as $term ) {
		if ( null !== $parent && $term->parent !== (int) $parent ) {
			continue;
		}
		$out[] = $term;
	}
	return $out;
}
function wp_insert_term( string $name, string $taxonomy, array $args = array() ) {
	$id = ++WPMC_Test_Store::$next_term_id;
	WPMC_Test_Store::$terms[ $id ] = new WP_Term(
		array(
			'term_id'     => $id,
			'name'        => $name,
			'slug'        => strtolower( str_replace( ' ', '-', $name ) ),
			'description' => $args['description'] ?? '',
			'parent'      => $args['parent'] ?? 0,
			'count'       => 0,
		)
	);
	return array( 'term_id' => $id, 'term_taxonomy_id' => $id );
}
function wp_update_term( int $term_id, string $taxonomy, array $args ) {
	if ( ! isset( WPMC_Test_Store::$terms[ $term_id ] ) ) {
		return new WP_Error( 'not_found', 'Not found' );
	}
	foreach ( $args as $k => $v ) {
		WPMC_Test_Store::$terms[ $term_id ]->$k = $v;
	}
	return array( 'term_id' => $term_id );
}
function wp_delete_term( int $term_id, string $taxonomy ) {
	if ( ! isset( WPMC_Test_Store::$terms[ $term_id ] ) ) {
		return false;
	}
	unset( WPMC_Test_Store::$terms[ $term_id ], WPMC_Test_Store::$term_meta[ $term_id ] );
	foreach ( WPMC_Test_Store::$relationships as $pid => $tids ) {
		WPMC_Test_Store::$relationships[ $pid ] = array_values( array_diff( $tids, array( $term_id ) ) );
	}
	return true;
}
function get_term_meta( int $term_id, string $key, bool $single = false ) {
	return WPMC_Test_Store::$term_meta[ $term_id ][ $key ] ?? '';
}
function update_term_meta( int $term_id, string $key, $value ) {
	WPMC_Test_Store::$term_meta[ $term_id ][ $key ] = $value;
	return true;
}
function wp_set_object_terms( int $object_id, array $terms, string $taxonomy, bool $append = false ) {
	$existing = WPMC_Test_Store::$relationships[ $object_id ] ?? array();
	$merged   = $append ? array_values( array_unique( array_merge( $existing, $terms ) ) ) : $terms;
	WPMC_Test_Store::$relationships[ $object_id ] = $merged;
	return $merged;
}
function wp_remove_object_terms( int $object_id, $term, string $taxonomy ): bool {
	$existing = WPMC_Test_Store::$relationships[ $object_id ] ?? array();
	WPMC_Test_Store::$relationships[ $object_id ] = array_values( array_diff( $existing, array( (int) $term ) ) );
	return true;
}
function wp_get_object_terms( int $object_id, string $taxonomy, array $args = array() ): array {
	return WPMC_Test_Store::$relationships[ $object_id ] ?? array();
}
function wp_get_attachment_metadata( int $post_id ) {
	return array();
}
function update_post_meta( int $post_id, string $key, $value ) {
	WPMC_Test_Store::$post_meta[ $post_id ][ $key ] = $value;
	return true;
}
function delete_post_meta( int $post_id, string $key ) {
	unset( WPMC_Test_Store::$post_meta[ $post_id ][ $key ] );
	return true;
}

require_once dirname( __DIR__, 2 ) . '/wp-media-collections.php';
