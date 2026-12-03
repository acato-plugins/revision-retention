<?php
// Just enough WordPress to exercise the plugin's own logic outside a site.

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'MONTH_IN_SECONDS', 2592000 );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['t_options']      = array();
$GLOBALS['t_site_options'] = array();
$GLOBALS['t_multisite']    = false;
$GLOBALS['t_caps']         = array( 'manage_options', 'manage_network_options', 'activate_plugins' );
$GLOBALS['t_filters']      = array();
$GLOBALS['t_deleted']      = array();
// Feature support per post type, so post_type_supports() can tell 'editor'
// from 'revisions' the way WordPress does.
$GLOBALS['t_supports'] = array(
	'post'      => array( 'editor', 'revisions' ),
	'page'      => array( 'editor', 'revisions' ),
	'product'   => array( 'editor' ),
	'ledger'    => array( 'title', 'custom-fields' ),
	'revision'  => array( 'editor' ),
);

function is_multisite() { return (bool) $GLOBALS['t_multisite']; }
// Capabilities the current user has; a super admin holds manage_network_options.
function current_user_can( $cap ) { return in_array( $cap, $GLOBALS['t_caps'] ?? array(), true ); }
function get_option( $k, $d = false ) { return $GLOBALS['t_options'][ $k ] ?? $d; }
function update_option( $k, $v ) { $GLOBALS['t_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['t_options'][ $k ] ); return true; }
function get_site_option( $k, $d = false ) { return $GLOBALS['t_site_options'][ $k ] ?? $d; }
function update_site_option( $k, $v ) { $GLOBALS['t_site_options'][ $k ] = $v; return true; }
function delete_site_option( $k ) { unset( $GLOBALS['t_site_options'][ $k ] ); return true; }
function add_site_option( $k, $v ) {
	if ( array_key_exists( $k, $GLOBALS['t_site_options'] ) ) { return false; }
	$GLOBALS['t_site_options'][ $k ] = $v;
	return true;
}
function get_current_network_id() { return 1; }
function get_current_blog_id() { return 1; }
function add_filter( $h, $cb, $p = 10, $a = 1 ) { $GLOBALS['t_filters'][ $h ][] = $cb; }
function add_action( $h, $cb, $p = 10, $a = 1 ) {}
function do_action( $h, ...$args ) { $GLOBALS['t_actions'][] = array( $h, $args ); }
function has_filter( $h ) { return ! empty( $GLOBALS["t_filters"][ $h ] ); }
function apply_filters( $h, $v, ...$rest ) {
	foreach ( $GLOBALS['t_filters'][ $h ] ?? array() as $cb ) { $v = $cb( $v, ...$rest ); }
	return $v;
}
function __( $s, $d = null ) { return $s; }
function _n( $s, $p, $n, $d = null ) { return 1 === $n ? $s : $p; }
// The plugin uses the context carrying variants throughout.
function _x( $s, $c, $d = null ) { return $s; }
function _ex( $s, $c, $d = null ) { echo $s; }
function esc_html_x( $s, $c, $d = null ) { return $s; }
function esc_attr_x( $s, $c, $d = null ) { return $s; }
function _nx( $s, $p, $n, $c, $d = null ) { return 1 === $n ? $s : $p; }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $s ) ); }
function post_type_exists( $t ) { return array_key_exists( $t, $GLOBALS['t_supports'] ); }
function post_type_supports( $t, $f ) { return in_array( $f, $GLOBALS['t_supports'][ $t ] ?? array(), true ); }
function add_post_type_support( $t, $f ) { $GLOBALS['t_supports'][ $t ][] = $f; }
function is_wp_error( $v ) { return false; }
function wp_cache_delete( $k, $g = '' ) { return true; }
// A revision listed in t_undeletable is one WordPress refuses to delete.
function wp_delete_post_revision( $id ) {
	if ( in_array( (int) $id, $GLOBALS['t_undeletable'] ?? array(), true ) ) { return false; }
	$GLOBALS['t_deleted'][] = (int) $id;
	if ( isset( $GLOBALS['t_on_delete'] ) ) { ( $GLOBALS['t_on_delete'] )(); }
	return true;
}
function add_option( $k, $v = '', $d = '', $a = null ) {
	if ( array_key_exists( $k, $GLOBALS['t_options'] ) ) { return false; }
	$GLOBALS['t_options'][ $k ]  = $v;
	$GLOBALS['t_autoload'][ $k ] = $a;
	return true;
}
// The cron queue as hook => timestamp, which is all the scheduler books.
function wp_next_scheduled( $h ) { return $GLOBALS['t_cron'][ $h ] ?? false; }
function wp_schedule_single_event( $t, $h ) { $GLOBALS['t_cron'][ $h ] = (int) $t; return true; }
function wp_clear_scheduled_hook( $h ) { unset( $GLOBALS['t_cron'][ $h ] ); return 0; }
function _get_cron_array() { return array_flip( $GLOBALS['t_cron'] ?? array() ); }
function get_transient( $k ) { return $GLOBALS['t_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $e = 0 ) { $GLOBALS['t_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['t_transients'][ $k ] ); return true; }
function get_site_transient( $k ) { return $GLOBALS['t_site_transients'][ $k ] ?? false; }
function set_site_transient( $k, $v, $e = 0 ) { $GLOBALS['t_site_transients'][ $k ] = $v; return true; }
function delete_site_transient( $k ) { unset( $GLOBALS['t_site_transients'][ $k ] ); return true; }
function get_current_user_id() { return 1; }
function get_user_meta( $id, $k, $single = false ) { return $GLOBALS['t_user_meta'][ $k ] ?? ''; }
function current_time( $type, $gmt = false ) { return gmdate( 'Y-m-d H:i:s' ); }
function wp_timezone() { return new DateTimeZone( $GLOBALS['t_timezone'] ?? 'UTC' ); }
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function plugin_dir_url( $file ) { return 'https://example.test/wp-content/plugins/revision-retention/'; }
function plugin_basename( $file ) { return 'revision-retention/' . basename( $file ); }
function add_query_arg( $k, $v, $url ) { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $k . '=' . rawurlencode( (string) $v ); }
function get_sites( $args = array() ) { return array_keys( $GLOBALS['t_sites'] ?? array() ); }
function get_blog_option( $id, $k, $d = false ) { return $GLOBALS['t_sites'][ $id ][ $k ] ?? $d; }
function _prime_post_caches( $ids, $terms = true, $meta = true ) {}
function get_post( $id ) {
	$post            = new WP_Post();
	$post->ID        = (int) $id;
	$post->post_type = 'post';
	return $post;
}
// WordPress texturises titles, so entities are what the sweep actually sees.
function get_the_title( $post ) { return 'Post &#8211; ' . ( is_object( $post ) ? $post->ID : $post ); }
function get_edit_post_link( $id, $context = 'display' ) { return $GLOBALS['t_edit_link'] ?? ( 'https://example.test/edit?post=' . (int) $id ); }
function sanitize_url( $url ) {
	// Mirrors the part of esc_url_raw() that matters here: only these schemes survive.
	return preg_match( '#^(https?|ftps?|mailto):#i', (string) $url ) ? $url : '';
}
function get_post_type_object( $name ) {
	$o         = new stdClass();
	$o->name   = $name;
	$o->labels = (object) array( 'singular_name' => ucfirst( $name ) );
	return $o;
}
function get_post_types( $args = array(), $output = 'names' ) {
	$types = array();
	foreach ( array( 'post' => 'Posts', 'page' => 'Pages', 'product' => 'Products', 'ledger' => 'Ledger entries', 'revision' => 'Revisions' ) as $name => $label ) {
		$o          = new stdClass();
		$o->name    = $name;
		$o->public  = true;
		$o->show_ui = true;
		$o->labels  = (object) array( 'name' => $label );
		$types[ $name ] = $o;
	}
	return $types;
}

class WP_Post { public $ID = 0; public $post_type = 'post'; }
class WP_Post_Type { public $name = ''; public $labels; }

/**
 * A wpdb that answers from fixtures instead of MySQL, so the sweep's own
 * selection logic (the keep floor and the age cutoff) can be exercised.
 *
 * @author Paul van Impelen <paul@acato.nl>
 */
class Test_WPDB {
	public $prefix = 'wp_';
	public $base_prefix = 'wp_';
	public $posts = 'wp_posts';
	public $candidates = array();
	public $revisions = array();
	public function esc_like( $t ) { return addcslashes( $t, '_%\\' ); }
	public $updates = array();
	public $row = null;
	public function update( $table, $data, $where, $format = null, $where_format = null ) { $this->updates[] = array( $data, $where ); return 1; }
	public function get_row( $q, $output = null ) { return $this->row; }
	// The sweep lock: a row in the options table, claimed with INSERT IGNORE.
	public $lock = null;
	public $lock_released_meanwhile = false;
	public $options = 'wp_options';
	public $sitemeta = 'wp_sitemeta';
	public function get_col( $q ) { return array(); }
	public function query( $q ) {
		$sql  = is_array( $q ) ? $q['query'] : $q;
		$args = is_array( $q ) ? $q['args'] : array();
		// The running totals: an UPDATE that adds to a stored number, which
		// finds no row while the option is not there yet.
		if ( str_contains( $sql, 'CAST(' ) ) {
			$store = 'wp_sitemeta' === $args[0] ? 't_site_options' : 't_options';
			if ( ! array_key_exists( $args[2], $GLOBALS[ $store ] ) ) { return 0; }
			$GLOBALS[ $store ][ $args[2] ] = (int) $GLOBALS[ $store ][ $args[2] ] + (int) $args[1];
			return 1;
		}
		// A LIKE '%:token' match, the way the lock names its owner.
		$owns = fn( $like ) => null !== $this->lock && str_ends_with( $this->lock, substr( stripslashes( $like ), 1 ) );
		if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
			// A lock that was let go of between the INSERT and the SELECT.
			if ( $this->lock_released_meanwhile ) { $this->lock_released_meanwhile = false; $this->lock = null; return 0; }
			if ( null !== $this->lock ) { return 0; }
			$this->lock = (string) $args[1];
			return 1;
		}
		if ( str_starts_with( $sql, 'DELETE' ) ) {
			if ( str_contains( $sql, 'LIKE' ) && ! $owns( $args[1] ) ) { return 0; }
			$this->lock = null;
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE' ) ) {
			$match = str_contains( $sql, 'LIKE' ) ? $owns( $args[2] ) : ( null !== $this->lock && $this->lock === $args[2] );
			if ( ! $match ) { return 0; }
			$this->lock = (string) $args[0];
			return 1;
		}
		return 1;
	}
	public function get_var( $q ) {
		$sql = is_array( $q ) ? $q['query'] : $q;
		if ( str_contains( $sql, 'option_value' ) ) { return $this->lock; }
		return null;
	}
	public $queries = array();
	public function prepare( $q, ...$a ) {
		if ( 1 === count( $a ) && is_array( $a[0] ) ) { $a = $a[0]; }
		$this->queries[] = array( 'query' => $q, 'args' => $a );
		return array( 'query' => $q, 'args' => $a );
	}
	public function get_results( $q, $output = null ) {
		$sql = $q['query'];
		if ( str_contains( $sql, 'GROUP BY r.post_parent' ) ) {
			$cursor = 0;
			$limit  = (int) end( $q['args'] );
			foreach ( $q['args'] as $i => $arg ) { if ( is_int( $arg ) && $i === 2 ) { $cursor = $arg; } }
			$rows = array_values( array_filter( $this->candidates, fn( $r ) => $r['parent_id'] > $cursor ) );
			return array_slice( $rows, 0, $limit );
		}
		if ( str_contains( $sql, 'post_parent IN' ) ) {
			$rows = array();
			foreach ( array_slice( $q['args'], 0, -1 ) as $parent ) {
				foreach ( $this->revisions[ (int) $parent ] ?? array() as $row ) {
					$rows[] = $row + array( 'post_parent' => (int) $parent );
				}
			}
			return $rows;
		}
		return array();
	}
}
$GLOBALS['wpdb'] = new Test_WPDB();

// The same mapping as rvrt_autoload() in the bootstrap, which cannot be
// loaded here without booting the whole plugin.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Acato\\RevisionRetention\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$parts = explode( '\\', strtolower( substr( $class_name, strlen( $prefix ) ) ) );
		$name  = array_pop( $parts );
		$file  = __DIR__ . '/../' . implode( '/', $parts ) . '/class-' . $name . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

define( 'RVRT_PLUGIN_FILE', __DIR__ . '/../revision-retention.php' );
define( 'RVRT_VERSION', '1.8.0' );
