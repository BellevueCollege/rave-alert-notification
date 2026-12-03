<?php
/**
 * In-memory stand-ins for the WordPress functions this plugin calls while
 * loading an alert and building more_info.
 *
 * Site options keep the stored array, including the identifier string.
 * WordPress 6.8.3 sanitize_option() has no case for bc_rave_alert
 * (wp-includes/formatting.php, the switch starting at the admin_email case
 * through the sanitize_option_{$option} filter), and get_site_option()
 * returns maybe_unserialize() of that stored value (wp-includes/option.php
 * get_network_option). Nothing in that path rewrites the identifier.
 *
 * network_site_url() follows WordPress 6.8.3 wp-includes/link-template.php:
 * scheme + network domain + network path, then the relative path.
 * get_blog_details()->path is the site path the plugin concatenates. The
 * main site path in multisite is "/".
 */

$wp_test_site_options = array();
$wp_test_transients = array();
$wp_test_blog_paths = array();
$wp_test_network_home = 'https://www.bellevuecollege.edu/';

if ( ! defined( 'SITE_ID_CURRENT_SITE' ) ) {
	define( 'SITE_ID_CURRENT_SITE', 1 );
}

function wp_test_reset_storage() {
	global $wp_test_site_options, $wp_test_transients;
	$wp_test_site_options = array();
	$wp_test_transients = array();
}

function get_site_option( $option, $default_value = false ) {
	global $wp_test_site_options;
	if ( array_key_exists( $option, $wp_test_site_options ) ) {
		return $wp_test_site_options[ $option ];
	}
	return $default_value;
}

function add_site_option( $option, $value ) {
	global $wp_test_site_options;
	if ( array_key_exists( $option, $wp_test_site_options ) ) {
		return false;
	}
	$wp_test_site_options[ $option ] = $value;
	return true;
}

function update_site_option( $option, $value ) {
	global $wp_test_site_options;
	$wp_test_site_options[ $option ] = $value;
	return true;
}

function get_transient( $key ) {
	global $wp_test_transients;
	if ( ! array_key_exists( $key, $wp_test_transients ) ) {
		return false;
	}
	return $wp_test_transients[ $key ];
}

function set_transient( $key, $value, $expiration ) {
	global $wp_test_transients;
	$wp_test_transients[ $key ] = $value;
	return true;
}

function delete_transient( $key ) {
	global $wp_test_transients;
	unset( $wp_test_transients[ $key ] );
}

function get_blog_details( $blog_id ) {
	global $wp_test_blog_paths;
	$path = $wp_test_blog_paths[ (string) $blog_id ] ?? '/';
	return (object) array( 'path' => $path );
}

function network_site_url( $path = '', $scheme = null ) {
	global $wp_test_network_home;
	return $wp_test_network_home . ltrim( (string) $path, '/' );
}

function is_main_site() {
	return true;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	return true;
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	return true;
}

function wp_next_scheduled( $hook ) {
	return true;
}

function wp_schedule_event( $timestamp, $recurrence, $hook ) {
	return true;
}

function wp_remote_get( $url, $args = array() ) {
	return array(
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'body'     => 'Cache has been cleared',
	);
}

function wp_remote_post( $url, $args = array() ) {
	return array(
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'body'     => '',
	);
}

function is_wp_error( $thing ) {
	return false;
}

function switch_to_blog( $blog_id ) {
	return true;
}

function restore_current_blog() {
	return true;
}

function wp_insert_post( $post ) {
	return 0;
}

class WP_Query {
	public $post_count = 1;

	public function __construct( $args = array() ) {
	}
}

/**
 * CAP feed body for simplexml_load_file(). The plugin appends ?t=<unix>
 * to the configured feed URL, so the wrapper ignores the query string.
 */
class Cap_Feed_Stream {
	public static $xml = '';
	private $position = 0;

	public function stream_open( $path, $mode, $options, &$opened_path ) {
		$this->position = 0;
		return true;
	}

	public function stream_read( $count ) {
		$chunk = substr( self::$xml, $this->position, $count );
		$this->position += strlen( $chunk );
		return $chunk;
	}

	public function stream_eof() {
		return $this->position >= strlen( self::$xml );
	}

	public function stream_stat() {
		return array();
	}

	public function stream_tell() {
		return $this->position;
	}

	public function url_stat( $path, $flags ) {
		$size = strlen( self::$xml );
		$stat = array(
			'dev'     => 0,
			'ino'     => 0,
			'mode'    => 0100644,
			'nlink'   => 1,
			'uid'     => 0,
			'gid'     => 0,
			'rdev'    => 0,
			'size'    => $size,
			'atime'   => 0,
			'mtime'   => 0,
			'ctime'   => 0,
			'blksize' => 0,
			'blocks'  => 0,
		);
		return array_merge( array_values( $stat ), $stat );
	}
}

stream_wrapper_register( 'cap', 'Cap_Feed_Stream' );
