<?php
/**
 * PHPUnit bootstrap: minimal WordPress shims for pure helper tests.
 *
 * @package Sakura_Image_Optimizer
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

if ( ! defined( 'SAKURA_TOOLS_PATH' ) ) {
	define( 'SAKURA_TOOLS_PATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'SAKURA_TOOLS_INC' ) ) {
	define( 'SAKURA_TOOLS_INC', dirname( __DIR__ ) . '/includes/' );
}
if ( ! defined( 'SAKURA_TOOLS_URL' ) ) {
	define( 'SAKURA_TOOLS_URL', 'https://example.test/wp-content/plugins/sakura-tools/' );
}

require_once dirname( __DIR__ ) . '/src/Support/Table_Prefix.php';
require_once dirname( __DIR__ ) . '/src/Sync/Schema.php';
require_once dirname( __DIR__ ) . '/src/UserFiles/Schema.php';

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'KB_IN_BYTES' ) ) {
	define( 'KB_IN_BYTES', 1024 );
}
if ( ! defined( 'MB_IN_BYTES' ) ) {
	define( 'MB_IN_BYTES', 1048576 );
}
if ( ! defined( 'GB_IN_BYTES' ) ) {
	define( 'GB_IN_BYTES', 1073741824 );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}
if ( ! defined( 'OBJECT_K' ) ) {
	define( 'OBJECT_K', 'OBJECT_K' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'ARRAY_N' ) ) {
	define( 'ARRAY_N', 'ARRAY_N' );
}
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

if ( ! function_exists( 'sanitize_html_class' ) ) {
	/**
	 * Minimal WordPress class-name sanitiser used by the accent helpers.
	 *
	 * @param string $class_name Class name.
	 * @param string $fallback   Fallback.
	 * @return string
	 */
	function sanitize_html_class( $class_name, $fallback = '' ) {
		$class_name = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $class_name );

		return '' !== $class_name ? $class_name : (string) $fallback;
	}
}

if ( ! class_exists( 'WP_Error', false ) ) {
	/**
	 * Minimal WP_Error test double.
	 */
	class WP_Error {
		/** @var string */
		private $code;
		/** @var string */
		private $message;
		/** @var mixed */
		private $data;

		/**
		 * @param string $code    Error code.
		 * @param string $message Error message.
		 * @param mixed  $data    Optional error data.
		 */
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
			$this->data    = $data;
		}

		/**
		 * @return string
		 */
		public function get_error_message() {
			return $this->message;
		}

		/**
		 * @return string
		 */
		public function get_error_code() {
			return $this->code;
		}

		/**
		 * @return mixed
		 */
		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'add_action' ) ) {
	/**
	 * Minimal action shim: record registrations for assertions.
	 *
	 * @param string   $hook          Hook name.
	 * @param callable $callback      Callback.
	 * @param int      $priority      Priority.
	 * @param int      $accepted_args Accepted args.
	 */
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['sakura_test_hooks']['actions'][] = array( $hook, $callback, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	/**
	 * Minimal filter shim: record registrations for assertions.
	 *
	 * @param string   $hook          Hook name.
	 * @param callable $callback      Callback.
	 * @param int      $priority      Priority.
	 * @param int      $accepted_args Accepted args.
	 */
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['sakura_test_hooks']['filters'][] = array( $hook, $callback, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	/**
	 * Minimal filter removal shim: record calls for assertions.
	 *
	 * @param string   $hook     Hook name.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 * @return bool
	 */
	function remove_filter( $hook, $callback, $priority = 10 ) {
		$GLOBALS['sakura_test_hooks']['removed'][] = array( $hook, $callback, $priority );

		return true;
	}
}

if ( ! function_exists( 'user_can' ) ) {
	/**
	 * Capability shim for an arbitrary user.
	 *
	 * `$GLOBALS['sakura_test_user_can']` holds a per-capability override; a
	 * missing key allows, so tests only list what they deny.
	 *
	 * @param int    $user       User id.
	 * @param string $capability Capability name.
	 * @param mixed  ...$args    Object/extra args (ignored).
	 * @return bool
	 */
	function user_can( $user, $capability, ...$args ) {
		unset( $user, $args );

		$map = (array) ( $GLOBALS['sakura_test_user_can'] ?? array() );

		return array_key_exists( (string) $capability, $map ) ? (bool) $map[ (string) $capability ] : true;
	}
}

if ( ! function_exists( 'wp_delete_attachment' ) ) {
	/**
	 * Minimal wp_delete_attachment() shim.
	 *
	 * Removes the post from the test store and fires the two hooks the plugin
	 * observes. `$GLOBALS['sakura_test_refuse_attachment_delete']` keeps the
	 * post in place so the "attachment_kept" branch can be tested.
	 *
	 * @param int  $post_id      Attachment id.
	 * @param bool $force_delete Whether to bypass the trash.
	 * @return object|false
	 */
	function wp_delete_attachment( $post_id, $force_delete = false ) {
		$post_id = (int) $post_id;
		$GLOBALS['sakura_test_deleted_attachments'][] = array( $post_id, (bool) $force_delete );

		$post = get_post( $post_id );

		if ( ! $post ) {
			return false;
		}

		if ( ! empty( $GLOBALS['sakura_test_refuse_attachment_delete'] ) ) {
			return false;
		}

		unset( $GLOBALS['sakura_test_posts'][ $post_id ] );

		do_action( 'delete_attachment', $post_id );
		do_action( 'deleted_post', $post_id, $post );

		return $post;
	}
}

if ( ! function_exists( 'wp_parse_args' ) ) {
	/**
	 * Minimal wp_parse_args() shim.
	 *
	 * @param array|object $args     Arguments.
	 * @param array        $defaults Defaults.
	 * @return array
	 */
	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( $defaults, is_object( $args ) ? get_object_vars( $args ) : (array) $args );
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * Minimal translation shim.
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	/**
	 * Minimal postmeta shim.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param bool   $single  Single value.
	 * @return mixed
	 */
	function get_post_meta( $post_id, $key = '', $single = false ) {
		return $GLOBALS['sakura_test_post_meta'][ $post_id ][ $key ] ?? ( $single ? '' : array() );
	}
}

if ( ! function_exists( 'get_post_type' ) ) {
	/**
	 * Minimal post type shim.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	function get_post_type( $post_id ) {
		return $GLOBALS['sakura_test_post_types'][ $post_id ] ?? 'attachment';
	}
}
if ( ! function_exists( 'get_post' ) ) {
	/**
	 * Minimal post lookup shim.
	 *
	 * @param int $post_id Post ID.
	 * @return object|null
	 */
	function get_post( $post_id ) {
		return $GLOBALS['sakura_test_posts'][ $post_id ] ?? null;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Minimal option shim backed by a test global.
	 *
	 * @param string $name    Option name.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	function get_option( $name, $default = false ) {
		if ( isset( $GLOBALS['sakura_test_get_option_callback'] ) && is_callable( $GLOBALS['sakura_test_get_option_callback'] ) ) {
			return ( $GLOBALS['sakura_test_get_option_callback'] )( $name, $default );
		}

		$failures = $GLOBALS['sakura_test_get_option_throws'] ?? array();

		if ( isset( $failures[ $name ] ) && $failures[ $name ] > 0 ) {
			--$failures[ $name ];
			$GLOBALS['sakura_test_get_option_throws'] = $failures;

			throw new RuntimeException( 'get_option failed for ' . $name );
		}

		return $GLOBALS['sakura_test_options'][ $name ] ?? $default;
	}
}

if ( ! function_exists( 'wp_basename' ) ) {
	/**
	 * Minimal basename shim.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	function wp_basename( $path ) {
		return basename( (string) $path );
	}
}

if ( ! function_exists( 'sanitize_file_name' ) ) {
	/**
	 * Minimal sanitize_file_name shim.
	 *
	 * WordPress strips everything outside its allowlist and transliterates
	 * UTF-8 names; the pipeline only relies on that allowlist part, and every
	 * fixture here is ASCII, so a single character-class pass is faithful
	 * enough and keeps the shim honest about what it does not cover.
	 *
	 * @param string $filename File name.
	 * @return string
	 */
	function sanitize_file_name( $filename ) {
		return (string) preg_replace( '/[^A-Za-z0-9._-]+/', '-', (string) $filename );
	}
}

if ( ! function_exists( 'get_stylesheet' ) ) {
	/**
	 * Active stylesheet shim; tests switch themes via $GLOBALS['sakura_test_theme'].
	 *
	 * @return string
	 */
	function get_stylesheet() {
		return (string) ( $GLOBALS['sakura_test_theme'] ?? 'twentytwentyfive' );
	}
}

if ( ! function_exists( 'get_template' ) ) {
	/**
	 * Parent theme shim; follows the same test global as get_stylesheet().
	 *
	 * @return string
	 */
	function get_template() {
		return (string) ( $GLOBALS['sakura_test_theme'] ?? 'twentytwentyfive' );
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	/**
	 * Minimal trailing-slash shim.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	function trailingslashit( $value ) {
		return rtrim( (string) $value, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'wp_normalize_path' ) ) {
	/**
	 * Minimal path normalization shim.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	function wp_normalize_path( $path ) {
		return str_replace( '\\', '/', (string) $path );
	}
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
	/**
	 * Upload dir shim backed by a test global.
	 *
	 * @return array<string,string>
	 */
	function wp_upload_dir() {
		return array(
			'basedir' => $GLOBALS['sakura_test_upload_dir'] ?? sys_get_temp_dir(),
			'baseurl' => 'https://example.test/uploads',
		);
	}
}

if ( ! function_exists( 'wp_get_upload_dir' ) ) {
	/**
	 * Cached upload dir shim. Storage::drop_missing_candidates() reads this one
	 * because it wants the same base URL the rest of core caches.
	 *
	 * @return array<string,string>
	 */
	function wp_get_upload_dir() {
		return array(
			'basedir' => $GLOBALS['sakura_test_upload_dir'] ?? sys_get_temp_dir(),
			'baseurl' => $GLOBALS['sakura_test_upload_baseurl'] ?? '',
		);
	}
}

if ( ! function_exists( 'wp_check_filetype' ) ) {
	/**
	 * Minimal filetype shim.
	 *
	 * @param string $filename File.
	 * @return array<string,string|false>
	 */
	function wp_check_filetype( $filename ) {
		$ext = strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
		$map = array(
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'webp' => 'image/webp',
		);
		return array( 'ext' => $ext, 'type' => $map[ $ext ] ?? false );
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * Minimal WP_Error check.
	 *
	 * @param mixed $thing Value.
	 * @return bool
	 */
	function is_wp_error( $thing ) {
		return $thing instanceof \WP_Error;
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	/**
	 * Minimal postmeta write shim.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value.
	 * @return bool
	 */
	function update_post_meta( $post_id, $key, $value ) {
		$GLOBALS['sakura_test_post_meta'][ $post_id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	/**
	 * Minimal postmeta delete shim.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return bool
	 */
	function delete_post_meta( $post_id, $key ) {
		unset( $GLOBALS['sakura_test_post_meta'][ $post_id ][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	/**
	 * Minimal strip_tags shim.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	function wp_strip_all_tags( $text ) {
		return strip_tags( (string) $text );
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	/**
	 * Minimal transient read shim.
	 *
	 * @param string $name Name.
	 * @return mixed
	 */
	function get_transient( $name ) {
		return $GLOBALS['sakura_test_transients'][ $name ] ?? false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	/**
	 * Minimal transient write shim.
	 *
	 * @param string $name  Name.
	 * @param mixed  $value Value.
	 * @param int    $ttl   TTL.
	 * @return bool
	 */
	function set_transient( $name, $value, $ttl = 0 ) {
		$GLOBALS['sakura_test_transients'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	/**
	 * Minimal transient delete shim.
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	function delete_transient( $name ) {
		unset( $GLOBALS['sakura_test_transients'][ $name ] );
		return true;
	}
}

if ( ! class_exists( 'WP_Query', false ) ) {
	/**
	 * Minimal WP_Query test double for Sync_Status::failed_attachments().
	 */
	class WP_Query {
		/** @var int[] */
		public array $posts;

		/** @var int */
		public int $found_posts = 0;

		/** @param array<string,mixed> $args Query args. */
		public function __construct( $args = array() ) {
			unset( $args );
			$this->posts = array_map( 'intval', (array) ( $GLOBALS['sakura_test_failed_ids'] ?? array() ) );
		}
	}
}

if ( ! function_exists( 'wp_delete_file' ) ) {
	/**
	 * Minimal file deletion shim.
	 *
	 * @param string $file File path.
	 * @return bool
	 */
	function wp_delete_file( $file ) {
		return file_exists( $file ) ? unlink( $file ) : true;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	/**
	 * Minimal option write shim.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	function update_option( $name, $value, $autoload = null ) {
		$throws = $GLOBALS['sakura_test_update_option_throws'] ?? array();

		if ( isset( $throws[ $name ] ) && $throws[ $name ] > 0 ) {
			--$throws[ $name ];
			$GLOBALS['sakura_test_update_option_throws'] = $throws;

			throw new RuntimeException( 'update_option failed for ' . $name );
		}

		$failures = $GLOBALS['sakura_test_update_option_failures'] ?? array();

		if ( isset( $failures[ $name ] ) && $failures[ $name ] > 0 ) {
			--$failures[ $name ];
			$GLOBALS['sakura_test_update_option_failures'] = $failures;

			return false;
		}

		$GLOBALS['sakura_test_options'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	/**
	 * Deterministic salt shim for credential tests.
	 *
	 * @param string $scheme Salt scheme.
	 * @return string
	 */
	function wp_salt( $scheme = 'auth' ) {
		return 'sakura-test-salt-' . (string) $scheme;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Minimal filter shim: return the value unchanged.
	 *
	 * @param string $hook  Hook name.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	function apply_filters( $hook, $value, ...$args ) {
		unset( $hook, $args );

		return $value;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * Minimal wp_parse_url() shim.
	 *
	 * @param string $url       URL.
	 * @param int    $component Component.
	 * @return mixed
	 */
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}

if ( ! function_exists( 'current_time' ) ) {
	/**
	 * Minimal current_time() shim.
	 *
	 * @param string $type Output format.
	 * @param int    $gmt  Ignored.
	 * @return string
	 */
	function current_time( $type, $gmt = 0 ) {
		return gmdate( (string) $type );
	}
}

require_once dirname( __DIR__ ) . '/src/Upgrade_Guard.php';
require_once dirname( __DIR__ ) . '/src/Support/Text.php';
require_once dirname( __DIR__ ) . '/src/Support/Profiler.php';
require_once dirname( __DIR__ ) . '/src/Support/Hook_Loader.php';
require_once dirname( __DIR__ ) . '/src/Contracts/Module.php';
require_once dirname( __DIR__ ) . '/src/Contracts/Backup_Repository_Interface.php';
require_once dirname( __DIR__ ) . '/src/Contracts/Stats_Repository_Interface.php';
require_once dirname( __DIR__ ) . '/src/Contracts/Settings_Repository_Interface.php';
require_once dirname( __DIR__ ) . '/src/Contracts/File_System_Interface.php';
require_once dirname( __DIR__ ) . '/src/Backup/Backup_Repository.php';
require_once dirname( __DIR__ ) . '/src/Backup/Exposure_Probe.php';
require_once dirname( __DIR__ ) . '/src/Stats/Stats_Repository.php';
require_once dirname( __DIR__ ) . '/src/Settings/Settings_Repository.php';
require_once dirname( __DIR__ ) . '/src/Filesystem/File_System_Repository.php';
require_once dirname( __DIR__ ) . '/src/Image/Engine_Manager.php';
require_once dirname( __DIR__ ) . '/src/Image/File_Processor.php';
require_once dirname( __DIR__ ) . '/src/Uninstaller.php';
require_once dirname( __DIR__ ) . '/src/Image/Upload_Renamer.php';
require_once dirname( __DIR__ ) . '/src/Image/Upload_Backup.php';
require_once dirname( __DIR__ ) . '/src/Image/Metadata_Processor.php';
require_once dirname( __DIR__ ) . '/src/Image/Upload_Handler.php';
require_once dirname( __DIR__ ) . '/src/Image/Restore_Service.php';
require_once dirname( __DIR__ ) . '/src/Oss/Url_Rewriter.php';
require_once dirname( __DIR__ ) . '/src/S3/Providers.php';
require_once dirname( __DIR__ ) . '/src/S3/Credential_Cipher.php';
require_once dirname( __DIR__ ) . '/src/S3/Upload_URL.php';
require_once dirname( __DIR__ ) . '/src/S3/Options.php';
require_once dirname( __DIR__ ) . '/src/S3/Log.php';
require_once dirname( __DIR__ ) . '/src/S3/Error_Mapper.php';
require_once dirname( __DIR__ ) . '/src/S3/Connection_Probe.php';
require_once dirname( __DIR__ ) . '/src/S3/Object_Store.php';
require_once dirname( __DIR__ ) . '/src/S3/S3_Credential_Error.php';
require_once dirname( __DIR__ ) . '/src/S3/Client_Factory.php';
require_once dirname( __DIR__ ) . '/src/S3/Storage_Adapter.php';
require_once dirname( __DIR__ ) . '/src/S3/Restore_Plan.php';
require_once dirname( __DIR__ ) . '/src/S3/Sync_Status.php';
require_once dirname( __DIR__ ) . '/src/S3/Upload_Capabilities.php';
require_once dirname( __DIR__ ) . '/src/S3/Synchronous_Uploader.php';
require_once dirname( __DIR__ ) . '/src/S3/Storage.php';
require_once dirname( __DIR__ ) . '/src/S3/Migration_Service.php';
require_once dirname( __DIR__ ) . '/src/Image/Animation_Detector.php';
require_once dirname( __DIR__ ) . '/src/Stats/Stats.php';
require_once dirname( __DIR__ ) . '/src/Filesystem/File_System.php';
require_once dirname( __DIR__ ) . '/src/S3/Doge_Cloud.php';
require_once dirname( __DIR__ ) . '/src/Image/No_Gain_Guard.php';
require_once dirname( __DIR__ ) . '/src/Image/Handlers/GD_Handler.php';
require_once dirname( __DIR__ ) . '/src/Image/Handlers/Imagick_Handler.php';
require_once dirname( __DIR__ ) . '/src/Backup/Backup.php';
require_once dirname( __DIR__ ) . '/src/Image/Image_Processor.php';
require_once dirname( __DIR__ ) . '/src/Modules/Media_Library_Module.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Rendition.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Provider.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Providers/Bitiful.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Providers/Generic.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Settings.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Context.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Size_Catalog.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Policy.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Stats.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Decorator.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Theme_Bridge.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Theme_Cache.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/CLI.php';
require_once dirname( __DIR__ ) . '/src/Modules/Thumbnail_Optimizer_Module.php';
require_once dirname( __DIR__ ) . '/src/S3/Storage_Module.php';
require_once dirname( __DIR__ ) . '/src/Modules/Image_Optimizer_Module.php';
require_once dirname( __DIR__ ) . '/src/Thumbnail/Thumbnail_Manager.php';
require_once dirname( __DIR__ ) . '/src/Image/Size_Catalog.php';
require_once dirname( __DIR__ ) . '/src/Image/Crop_Config_Scanner.php';
require_once dirname( __DIR__ ) . '/src/Admin/Card_Form.php';
require_once dirname( __DIR__ ) . '/src/Zibll/License.php';
require_once dirname( __DIR__ ) . '/src/Zibll/Notices.php';
require_once dirname( __DIR__ ) . '/src/Zibll/Probe.php';
require_once dirname( __DIR__ ) . '/src/Zibll/License_Cache.php';
require_once dirname( __DIR__ ) . '/src/Zibll/Revalidate.php';
require_once dirname( __DIR__ ) . '/src/Zibll/Settings.php';
require_once dirname( __DIR__ ) . '/src/Zibll/Request_Guard.php';

if ( ! function_exists( 'untrailingslashit' ) ) {
	/**
	 * Minimal untrailingslashit shim.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	function untrailingslashit( $value ) {
		return rtrim( (string) $value, '/\\' );
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	/**
	 * Minimal delete_option shim.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	function delete_option( $name ) {
		unset( $GLOBALS['sakura_test_options'][ $name ] );
		return true;
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	if ( ! function_exists( 'wp_doing_cron' ) ) {
		/**
		 * Cron-context shim for tests.
		 *
		 * @return bool
		 */
		function wp_doing_cron() {
			return (bool) ( $GLOBALS['sakura_test_doing_cron'] ?? false );
		}
	}

	function wp_next_scheduled( $hook ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
		return false;
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
		return true;
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
		return true;
	}
}

/*
 * Every cron-removal shim appends the hook name to one global so a test can
 * assert exactly which events an uninstall or deactivation asked to drop.
 */
if ( ! function_exists( 'sakura_test_record_unscheduled' ) ) {
	/**
	 * Record one hook removal for the current test.
	 *
	 * @param string $hook Hook name.
	 * @return void
	 */
	function sakura_test_record_unscheduled( $hook ) {
		$GLOBALS['sakura_test_unscheduled'][] = $hook;
	}
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook, $args = array() ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
		sakura_test_record_unscheduled( $hook );
		return 0;
	}
}

if ( ! function_exists( 'wp_unschedule_hook' ) ) {
	function wp_unschedule_hook( $hook ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
		sakura_test_record_unscheduled( $hook );
		return 0;
	}
}

if ( ! function_exists( 'wp_unschedule_event' ) ) {
	function wp_unschedule_event( $timestamp, $hook, $args = array() ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
		sakura_test_record_unscheduled( $hook );
		return true;
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	/**
	 * Multisite switch for tests; off unless a test opts in.
	 *
	 * @return bool
	 */
	function is_multisite() {
		return (bool) ( $GLOBALS['sakura_test_is_multisite'] ?? false );
	}
}

if ( ! function_exists( 'get_sites' ) ) {
	/**
	 * Site-id list used by the multisite uninstall loop.
	 *
	 * @param array $args Query args; only 'fields' matters here.
	 * @return array<int,int>
	 */
	function get_sites( $args = array() ) {
		return $GLOBALS['sakura_test_site_ids'] ?? array( 1 );
	}
}

if ( ! function_exists( 'switch_to_blog' ) ) {
	/**
	 * Record the blog switch and adopt its table prefix.
	 *
	 * @param int $site_id Blog id.
	 * @return bool
	 */
	function switch_to_blog( $site_id ) {
		$GLOBALS['sakura_test_switched_to'][] = (int) $site_id;
		if ( isset( $GLOBALS['wpdb'] ) && isset( $GLOBALS['sakura_test_prefixes'][ $site_id ] ) ) {
			$GLOBALS['wpdb']->prefix = $GLOBALS['sakura_test_prefixes'][ $site_id ];
		}
		return true;
	}
}

if ( ! function_exists( 'restore_current_blog' ) ) {
	function restore_current_blog() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
		return true;
	}
}

if ( ! class_exists( 'Sakura_Test_Role' ) ) {
	/**
	 * Role double carrying the capability set a test seeds.
	 */
	final class Sakura_Test_Role {

		/**
		 * Capability map, cap => bool.
		 *
		 * @var array<string,bool>
		 */
		private array $caps;

		/**
		 * Public map, mirroring WP_Role::$capabilities for read-only callers.
		 *
		 * @var array<string,bool>
		 */
		public array $capabilities;

		/**
		 * Duplicate the roles so the WordPress storage can be inspected.
		 *
		 * @param mixed $role_name Role slug.
		 * @return static|null
		 */
		public static function for_name( $role_name ) {
			$roles = $GLOBALS['sakura_test_role_caps'] ?? array();
			if ( ! isset( $roles[ $role_name ] ) ) {
				return null;
			}
			return new self( (array) $roles[ $role_name ] );
		}

		/**
		 * @param array<string,bool> $caps Capability map.
		 */
		public function __construct( array $caps ) {
			$this->caps         = $caps;
			$this->capabilities = $caps;
		}

		/**
		 * @param string $cap Capability name.
		 * @return bool
		 */
		public function has_cap( $cap ) {
			return ! empty( $this->caps[ $cap ] );
		}

		/**
		 * @param string $cap Capability name.
		 * @return void
		 */
		public function remove_cap( $cap ) {
			unset( $this->caps[ $cap ], $this->capabilities[ $cap ] );
			foreach ( (array) ( $GLOBALS['sakura_test_role_caps'] ?? array() ) as $role_name => $role_caps ) {
				if ( isset( $role_caps[ $cap ] ) ) {
					unset( $GLOBALS['sakura_test_role_caps'][ $role_name ][ $cap ] );
				}
			}
		}

		/**
		 * @param string $cap  Capability name.
		 * @param bool   $grant Whether to grant it.
		 * @param array<int,string> $deps Dependencies, ignored.
		 * @return void
		 */
		public function add_cap( $cap, $grant = true, $deps = array() ) {
			unset( $deps );

			$this->caps[ $cap ]         = (bool) $grant;
			$this->capabilities[ $cap ] = (bool) $grant;

			foreach ( (array) ( $GLOBALS['sakura_test_role_caps'] ?? array() ) as $role_name => $role_caps ) {
				unset( $role_caps );

				if ( isset( $GLOBALS['sakura_test_role_caps'][ $role_name ] ) ) {
					$GLOBALS['sakura_test_role_caps'][ $role_name ][ $cap ] = (bool) $grant;
				}
			}
		}
	}
}

if ( ! function_exists( 'wp_roles' ) ) {
	/**
	 * Minimal wp_roles() double exposing the seeded role list.
	 *
	 * @return object
	 */
	function wp_roles() {
		$roles = $GLOBALS['sakura_test_role_caps'] ?? array();
		return (object) array( 'roles' => $roles );
	}
}

if ( ! function_exists( 'get_role' ) ) {
	/**
	 * @param string $role_name Role slug.
	 * @return Sakura_Test_Role|null
	 */
	function get_role( $role_name ) {
		return Sakura_Test_Role::for_name( $role_name );
	}
}

if ( ! class_exists( 'Sakura_Test_Wpdb', false ) ) {
	/**
	 * Recording $wpdb double for uninstall assertions.
	 *
	 * Rows are not stored: the point is to see which statements a cleanup
	 * routine issues, and which like patterns it feeds the transient sweep.
	 */
	final class Sakura_Test_Wpdb {

		/** @var string */
		public $prefix = 't_';

		/** @var string */
		public $options = 't_options';

		/** @var string */
		public $postmeta = 't_postmeta';

		/** @var string */
		public $usermeta = 't_usermeta';

		/** @var array<int,string> */
		public $queries = array();

		/** @var array<int,array{0:string,1:array<string,mixed>}> */
		public $deletes = array();

		/** @var array<int,mixed> */
		public $prepared = array();

		/** @var mixed */
		private $previous = null;

		/** @var bool */
		private $had_previous = false;

		/**
		 * Put this double in place of the real connection.
		 *
		 * @return void
		 */
		public function install(): void {
			$this->had_previous = array_key_exists( 'wpdb', $GLOBALS );
			$this->previous     = $GLOBALS['wpdb'] ?? null;
			$GLOBALS['wpdb']    = $this;
		}

		/**
		 * Restore whatever was there before.
		 *
		 * @return void
		 */
		public function restore(): void {
			if ( $this->had_previous ) {
				$GLOBALS['wpdb'] = $this->previous;
				return;
			}
			unset( $GLOBALS['wpdb'] );
		}

		/**
		 * @param string $text Raw pattern.
		 * @return string
		 */
		public function esc_like( $text ) {
			return addcslashes( (string) $text, '_%\\' );
		}

		/**
		 * @param string $query Query with placeholders.
		 * @param mixed  ...$args Values.
		 * @return string
		 */
		public function prepare( $query, ...$args ) {
			$this->prepared[] = $args[0] ?? null;
			return (string) $query;
		}

		/**
		 * @param string $sql Statement.
		 * @return bool
		 */
		public function query( $sql ) {
			$this->queries[] = (string) $sql;
			return true;
		}

		/**
		 * Baseline readers. They answer "nothing there" the way a real
		 * connection would when the row does not exist, so code that runs an
		 * optional lookup cannot blow up on the double's missing method.
		 *
		 * @param string $query Query.
		 * @param string $output Output format.
		 * @param int    $y Row index.
		 * @return object|null
		 */
		public function get_row( $query, $output = OBJECT, $y = 0 ) {
			$this->queries[] = (string) $query;
			return null;
		}

		/**
		 * @param string $query Query.
		 * @param int    $x Column index.
		 * @param int    $y Row index.
		 * @return string|null
		 */
		public function get_var( $query, $x = 0, $y = 0 ) {
			$this->queries[] = (string) $query;
			return null;
		}

		/**
		 * @param string $query Query.
		 * @param string $output Output format.
		 * @return array<int,mixed>
		 */
		public function get_results( $query, $output = OBJECT ) {
			$this->queries[] = (string) $query;
			return array();
		}

		/**
		 * @param string $query Query.
		 * @param int    $x Column index.
		 * @return array<int,string>
		 */
		public function get_col( $query = '', $x = 0 ) {
			$this->queries[] = (string) $query;
			return array();
		}

		/**
		 * @param string              $table Table name.
		 * @param array<string,mixed> $data  Columns.
		 * @return int|false
		 */
		public function insert( $table, $data ) {
			$this->queries[] = (string) $table;
			return false;
		}

		/**
		 * @param string              $table        Table name.
		 * @param array<string,mixed> $data         Columns.
		 * @param array<string,mixed> $where        Conditions.
		 * @return int|false
		 */
		public function update( $table, $data, $where ) {
			$this->queries[] = (string) $table;
			return 0;
		}

		/**
		 * @param string               $table Table name.
		 * @param array<string,mixed>  $where Column => value.
		 * @return int
		 */
		public function delete( $table, $where ) {
			$this->deletes[] = array( (string) $table, (array) $where );
			return 1;
		}

		/**
		 * LIKE operands handed to prepare(), unescaped so the assertion can be
		 * written with the real transient names.
		 *
		 * @return array<int,string>
		 */
		public function likes(): array {
			$patterns = array();
			foreach ( $this->prepared as $value ) {
				if ( ! is_string( $value ) ) {
					continue;
				}
				$patterns[] = str_replace( array( '\\_', '\\%' ), array( '_', '%' ), $value );
			}
			return $patterns;
		}

		/**
		 * Meta keys deleted from the usermeta table.
		 *
		 * @return array<int,string>
		 */
		public function usermeta_keys(): array {
			$keys = array();
			foreach ( $this->deletes as $delete ) {
				if ( $delete[0] !== $this->usermeta || ! isset( $delete[1]['meta_key'] ) ) {
					continue;
				}
				$keys[] = (string) $delete[1]['meta_key'];
			}
			return $keys;
		}

		/**
		 * Invoke a private Uninstaller method.
		 *
		 * @param string $method Method name.
		 * @return void
		 */
		public function invoke( $method ): void {
			$reflection = new ReflectionMethod( \Sakura\ImageOptimizer\Uninstaller::class, $method );
			$reflection->setAccessible( true );
			$reflection->invoke( null );
		}
	}
}

if ( ! function_exists( 'add_option' ) ) {
	/**
	 * Minimal add_option shim backed by a test global.
	 *
	 * Mirrors WordPress: an existing option is not overwritten and false is
	 * returned, which is what the upgrade lock relies on.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	function add_option( $name, $value ) {
		if ( array_key_exists( $name, $GLOBALS['sakura_test_options'] ?? array() ) ) {
			return false;
		}
		$GLOBALS['sakura_test_options'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	/**
	 * Minimal sanitize_key shim.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

if ( ! defined( 'SAKURA_TOOLS_VERSION' ) ) {
	define( 'SAKURA_TOOLS_VERSION', '1.6.5' );
}

if ( ! function_exists( 'absint' ) ) {
	/**
	 * Minimal absint shim.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	function absint( $value ) {
		return abs( (int) $value );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	/**
	 * Minimal esc_url_raw shim.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	function esc_url_raw( $url ) {
		return trim( (string) $url );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Minimal sanitize_text_field shim.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	function sanitize_text_field( $value ) {
		return trim( wp_strip_all_tags( (string) $value ) );
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	/**
	 * Minimal sanitize_textarea_field shim (keeps the same allowlist as text).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	function sanitize_textarea_field( $value ) {
		return trim( wp_strip_all_tags( (string) $value ) );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	/**
	 * Minimal wp_unslash shim.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	/**
	 * Minimal wp_strip_all_tags shim.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}

if ( ! function_exists( 'home_url' ) ) {
	/**
	 * Minimal home_url shim; tests move the site via $GLOBALS['sakura_test_home_url'].
	 *
	 * @param string $path Path.
	 * @return string
	 */
	function home_url( $path = '' ) {
		return (string) ( $GLOBALS['sakura_test_home_url'] ?? 'https://example.test' ) . $path;
	}
}

if ( ! function_exists( 'set_url_scheme' ) ) {
	/**
	 * Minimal set_url_scheme shim for payloads that publish an asset URL.
	 *
	 * @param string      $url    URL.
	 * @param string|null $scheme Scheme, or null to keep the URL as is.
	 * @return string
	 */
	function set_url_scheme( $url, $scheme = null ) {
		if ( null === $scheme ) {
			return (string) $url;
		}

		return (string) preg_replace( '#^https?://#', $scheme . '://', (string) $url );
	}
}

if ( ! function_exists( 'is_ssl' ) ) {
	/**
	 * The fake site is served over https.
	 *
	 * @return bool
	 */
	function is_ssl() {
		return true;
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	/**
	 * Minimal admin_url shim.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'rest_url' ) ) {
	/**
	 * Minimal REST base URL shim.
	 *
	 * @param string $path Route path.
	 * @return string
	 */
	function rest_url( $path = '' ) {
		return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
	}
}

if ( ! class_exists( 'WP_REST_Response', false ) ) {
	/**
	 * Minimal REST response double exposing the payload via get_data().
	 */
	class WP_REST_Response {
		/** @var mixed */
		private $data;

		/**
		 * @param mixed $data Response data.
		 */
		public function __construct( $data = null ) {
			$this->data = $data;
		}

		/**
		 * @return mixed
		 */
		public function get_data() {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'WP_CLI', false ) ) {
	/**
	 * Minimal WP-CLI shim so CLI boundary tests can assert the reported error.
	 */
	class WP_CLI {

		/**
		 * Record the CLI error and abort the test path.
		 *
		 * @param string $message Error message.
		 * @param bool   $exit    Whether to exit.
		 * @return void
		 */
		public static function error( $message, $exit = true ) {
			$GLOBALS['sakura_test_wp_cli_errors'][] = array(
				'message' => (string) $message,
				'exit'    => (bool) $exit,
			);

			if ( $exit ) {
				throw new RuntimeException( 'WP_CLI::error: ' . (string) $message );
			}
		}
	}
}

if ( ! function_exists( 'rest_ensure_response' ) ) {
	/**
	 * Wrap the payload like WordPress does.
	 *
	 * @param mixed $data Response data.
	 * @return WP_REST_Response
	 */
	function rest_ensure_response( $data ) {
		return new WP_REST_Response( $data );
	}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	/**
	 * Record registered routes for assertions.
	 *
	 * @param string $namespace Namespace.
	 * @param string $route     Route pattern.
	 * @param array  $args      Route arguments.
	 * @return bool
	 */
	function register_rest_route( $namespace, $route, $args = array() ) {
		$GLOBALS['sakura_test_rest_routes'][ $namespace . $route ] = $args;

		return true;
	}
}

if ( ! function_exists( 'get_bloginfo' ) ) {
	/**
	 * Minimal site-name shim for document titles.
	 *
	 * @param string $show Field.
	 * @return string
	 */
	function get_bloginfo( $show = '' ) {
		return 'name' === $show ? (string) ( $GLOBALS['sakura_test_blogname'] ?? 'Example Site' ) : '';
	}
}

if ( ! function_exists( 'wp_image_editor_supports' ) ) {
	/**
	 * Minimal image-editor capability shim with a controlled failure switch.
	 *
	 * @param array<string,mixed> $args Capability arguments.
	 * @return bool
	 */
	function wp_image_editor_supports( $args ) {
		$mime = isset( $args['mime_type'] ) ? (string) $args['mime_type'] : '';

		if ( in_array( $mime, (array) ( $GLOBALS['sakura_test_probe_throw_mimes'] ?? array() ), true ) ) {
			throw new RuntimeException( 'image editor probe failed for ' . $mime );
		}

		return false;
	}
}

if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
	/**
	 * Minimal REST boolean sanitiser for route callback tests.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	function rest_sanitize_boolean( $value ) {
		if ( is_string( $value ) ) {
			return ! in_array( strtolower( $value ), array( '', '0', 'false', 'no', 'off' ), true );
		}

		return (bool) $value;
	}
}

if ( ! class_exists( 'WP_REST_Request', false ) ) {
	/**
	 * Minimal request double for route callbacks.
	 */
	class WP_REST_Request implements ArrayAccess {

		/**
		 * Parameters.
		 *
		 * @var array<string,mixed>
		 */
		private $params;

		/**
		 * Constructor.
		 *
		 * @param array<string,mixed> $params Parameters.
		 */
		public function __construct( $params = array() ) {
			$this->params = (array) $params;
		}

		/**
		 * Read one parameter.
		 *
		 * @param string $key Parameter name.
		 * @return mixed
		 */
		public function get_param( $key ) {
			return $this->params[ $key ] ?? null;
		}

		/**
		 * @param mixed $offset Key.
		 * @return bool
		 */
		public function offsetExists( $offset ): bool {
			return array_key_exists( $offset, $this->params );
		}

		/**
		 * @param mixed $offset Key.
		 * @return mixed
		 */
		public function offsetGet( $offset ): mixed {
			return $this->params[ $offset ] ?? null;
		}

		/**
		 * @param mixed $offset Key.
		 * @param mixed $value  Value.
		 * @return void
		 */
		public function offsetSet( $offset, $value ): void {
			if ( null === $offset ) {
				$this->params[] = $value;
				return;
			}

			$this->params[ $offset ] = $value;
		}

		/**
		 * @param mixed $offset Key.
		 * @return void
		 */
		public function offsetUnset( $offset ): void {
			unset( $this->params[ $offset ] );
		}
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	/**
	 * Single-site shim.
	 *
	 * @return int
	 */
	function get_current_blog_id() {
		return 1;
	}
}

if ( ! function_exists( 'get_user_by' ) ) {
	/**
	 * Minimal user lookup: any positive id is a non-admin login "target".
	 *
	 * @param string $field Field name.
	 * @param mixed  $value Value.
	 * @return object|false
	 */
	function get_user_by( $field, $value ) {
		if ( 'id' !== $field || (int) $value <= 0 ) {
			return false;
		}

		return (object) array(
			'ID'           => (int) $value,
			'user_login'   => 'target',
			'user_email'   => 'target@example.test',
			'display_name' => 'Target',
		);
	}
}

if ( ! function_exists( 'sanitize_user' ) ) {
	/**
	 * Minimal sanitize_user shim.
	 *
	 * @param string $username Name.
	 * @param bool   $strict   Unused.
	 * @return string
	 */
	function sanitize_user( $username, $strict = false ) {
		unset( $strict );

		return trim( (string) $username );
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	/**
	 * Minimal add_query_arg shim.
	 *
	 * @param array<string,mixed> $args Args.
	 * @param string              $url  Base URL.
	 * @return string
	 */
	function add_query_arg( $args, $url ) {
		return $url . ( str_contains( (string) $url, '?' ) ? '&' : '?' ) . http_build_query( (array) $args );
	}
}

if ( ! function_exists( 'wp_generate_password' ) ) {
	/**
	 * Deterministic-ish password shim for token tests.
	 *
	 * @param int  $length Length.
	 * @param bool $special Special chars.
	 * @param bool $extra   Extra chars.
	 * @return string
	 */
	function wp_generate_password( $length = 12, $special = true, $extra = true ) {
		return substr( bin2hex( random_bytes( 64 ) ), 0, (int) $length );
	}
}

if ( ! function_exists( 'wp_remote_post' ) ) {
	/**
	 * HTTP stub; tests may override $GLOBALS['sakura_test_http_response'].
	 *
	 * @param string              $url  URL.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	function wp_remote_post( $url, $args = array() ) {
		$GLOBALS['sakura_test_last_http'] = array( $url, $args );
		return $GLOBALS['sakura_test_http_response'] ?? array(
			'response' => array( 'code' => 200 ),
			'body'     => 'ok',
		);
	}
}

if ( ! function_exists( 'wp_safe_remote_post' ) ) {
	/**
	 * Same stub as wp_remote_post: production uses the safe variant.
	 *
	 * @param string              $url  URL.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	function wp_safe_remote_post( $url, $args = array() ) {
		return wp_remote_post( $url, $args );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	/**
	 * Minimal body shim.
	 *
	 * @param array<string,mixed> $response Response.
	 * @return string
	 */
	function wp_remote_retrieve_body( $response ) {
		return (string) ( $response['body'] ?? '' );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Minimal JSON shim.
	 *
	 * @param mixed $value   Value.
	 * @param int   $options Flags.
	 * @param int   $depth   Depth.
	 * @return string|false
	 */
	function wp_json_encode( $value, $options = 0, $depth = 512 ) {
		return json_encode( $value, $options, $depth ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test shim.
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	/**
	 * Minimal response-code shim.
	 *
	 * @param array<string,mixed> $response Response.
	 * @return int
	 */
	function wp_remote_retrieve_response_code( $response ) {
		return (int) ( $response['response']['code'] ?? 0 );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	/**
	 * Minimal user id shim.
	 *
	 * @return int
	 */
	function get_current_user_id() {
		return 1;
	}
}

if ( ! function_exists( 'checked' ) ) {
	/**
	 * Minimal checked() shim.
	 *
	 * @param mixed $checked Value.
	 * @param mixed $current Current.
	 * @param bool  $display Echo flag.
	 * @return string
	 */
	function checked( $checked, $current = true, $display = true ) {
		$result = (string) $checked === (string) $current ? " checked='checked'" : '';
		if ( $display ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test shim.
		}
		return $result;
	}
}

require_once dirname( __DIR__ ) . '/src/S3/Profile_Manager.php';
require_once dirname( __DIR__ ) . '/src/S3/Settings_Saver.php';
require_once dirname( __DIR__ ) . '/src/S3/Upload_Metrics.php';
require_once dirname( __DIR__ ) . '/src/S3/Alerting.php';
require_once dirname( __DIR__ ) . '/src/S3/Prometheus.php';
require_once dirname( __DIR__ ) . '/src/S3/Monitoring_Panel.php';
require_once dirname( __DIR__ ) . '/src/Sync/Keyset_Cursor.php';
require_once dirname( __DIR__ ) . '/src/Sync/Fast_Search_Query.php';
require_once dirname( __DIR__ ) . '/src/Sync/Kind.php';
require_once dirname( __DIR__ ) . '/src/Sync/Search_Token.php';
require_once dirname( __DIR__ ) . '/src/Sync/Feature.php';
require_once dirname( __DIR__ ) . '/src/S3/Remote_Operation_Guard.php';
require_once dirname( __DIR__ ) . '/src/Sync/Index_Repository.php';
require_once dirname( __DIR__ ) . '/src/S3/Delete_Worker.php';
require_once dirname( __DIR__ ) . '/src/S3/Upload_Observer.php';
require_once dirname( __DIR__ ) . '/src/S3/Delete_Jobs.php';
require_once dirname( __DIR__ ) . '/src/S3/Upload_Verify.php';
require_once dirname( __DIR__ ) . '/src/S3/History_Migrator.php';

require_once dirname( __DIR__ ) . '/src/S3/Upload_Metrics.php';

require_once dirname( __DIR__ ) . '/src/Sync/Checksums.php';

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook_name, ...$args ) {
		$GLOBALS['sakura_test_actions'][] = array( $hook_name, $args );

		if ( isset( $GLOBALS['sakura_test_do_action_callback'] ) && is_callable( $GLOBALS['sakura_test_do_action_callback'] ) ) {
			( $GLOBALS['sakura_test_do_action_callback'] )( $hook_name, ...$args );
		}
	}
}

if ( ! function_exists( 'has_action' ) ) {
	/**
	 * Minimal has_action() shim over the recorded registrations.
	 *
	 * @param string        $hook_name Hook name.
	 * @param callable|bool $callback  Callback, or false to ask only whether anything is attached.
	 * @return int|bool Priority for a matching callback, true when any callback is attached, false otherwise.
	 */
	function has_action( $hook_name, $callback = false ) {
		$actions = (array) ( $GLOBALS['sakura_test_hooks']['actions'] ?? array() );

		foreach ( $actions as $registered ) {
			if ( (string) $registered[0] !== (string) $hook_name ) {
				continue;
			}

			if ( false === $callback ) {
				return true;
			}

			if ( $registered[1] === $callback ) {
				return (int) $registered[2];
			}
		}

		return false;
	}
}

if ( ! function_exists( 'did_action' ) ) {
	/**
	 * Minimal did_action() shim: how many times a hook has fired.
	 *
	 * @param string $hook_name Hook name.
	 * @return int
	 */
	function did_action( $hook_name ) {
		$count = 0;

		foreach ( (array) ( $GLOBALS['sakura_test_actions'] ?? array() ) as $entry ) {
			if ( (string) $entry[0] === (string) $hook_name ) {
				++$count;
			}
		}

		return $count;
	}
}

if ( ! function_exists( 'wp_cache_get' ) ) {
	$GLOBALS['sakura_test_cache'] = array();
	/**
	 * Minimal cache get shim.
	 *
	 * @param int|string $key   Cache key.
	 * @param string     $group Cache group.
	 * @param bool       $force Force flag.
	 * @param bool|null  $found Found flag.
	 * @return mixed
	 */
	function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
		$found = isset( $GLOBALS['sakura_test_cache'][ $group ][ $key ] );
		return $found ? $GLOBALS['sakura_test_cache'][ $group ][ $key ] : false;
	}

	/**
	 * Minimal cache set shim.
	 *
	 * @param int|string $key    Cache key.
	 * @param mixed      $value  Value.
	 * @param string     $group  Cache group.
	 * @param int        $expire Expiry.
	 * @return bool
	 */
	function wp_cache_set( $key, $value, $group = '', $expire = 0 ) {
		$GLOBALS['sakura_test_cache'][ $group ][ $key ] = $value;
		return true;
	}

	/**
	 * Minimal cache delete shim.
	 *
	 * @param int|string $key   Cache key.
	 * @param string     $group Cache group.
	 * @return bool
	 */
	function wp_cache_delete( $key, $group = '' ) {
		unset( $GLOBALS['sakura_test_cache'][ $group ][ $key ] );
		return true;
	}

	/**
	 * Minimal group flush shim.
	 *
	 * @param string $group Cache group.
	 * @return bool
	 */
	function wp_cache_flush_group( $group ) {
		$GLOBALS['sakura_test_flushed_groups'][] = $group;
		return true;
	}

	/**
	 * Force the persistent-object-cache branch in tests.
	 *
	 * @param bool|null $using Using flag.
	 * @return bool
	 */
	function wp_using_ext_object_cache( $using = null ) {
		return true;
	}
}

if ( ! function_exists( 'attachment_url_to_postid' ) ) {
	/**
	 * Minimal attachment URL resolver shim.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	function attachment_url_to_postid( $url ) {
		return str_contains( (string) $url, '/wp-content/uploads/' ) ? 1 : 0;
	}
}

if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
	/**
	 * Minimal attachment metadata shim.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array
	 */
	function wp_get_attachment_metadata( $attachment_id ) {
		return array( 'width' => 1200, 'height' => 800 );
	}
}

if ( ! function_exists( 'is_admin' ) ) {
	/**
	 * Admin-context shim; tests flip $GLOBALS['sakura_test_is_admin'].
	 *
	 * @return bool
	 */
	function is_admin() {
		return (bool) ( $GLOBALS['sakura_test_is_admin'] ?? false );
	}
}

if ( ! function_exists( 'wp_doing_ajax' ) ) {
	/**
	 * AJAX-context shim; tests flip $GLOBALS['sakura_test_doing_ajax'].
	 *
	 * @return bool
	 */
	function wp_doing_ajax() {
		return (bool) ( $GLOBALS['sakura_test_doing_ajax'] ?? false );
	}
}

if ( ! function_exists( 'wp_attachment_is_image' ) ) {
	/**
	 * Attachment-type shim; defaults to true, tests override per id.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	function wp_attachment_is_image( $attachment_id ) {
		$map = $GLOBALS['sakura_test_attachment_is_image'] ?? array();
		if ( is_array( $map ) && array_key_exists( $attachment_id, $map ) ) {
			return (bool) $map[ $attachment_id ];
		}

		return true;
	}
}

if ( ! function_exists( 'wp_get_attachment_url' ) ) {
	/**
	 * Attachment URL shim backed by $GLOBALS['sakura_test_attachment_urls'].
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|false
	 */
	function wp_get_attachment_url( $attachment_id ) {
		$urls = $GLOBALS['sakura_test_attachment_urls'] ?? array();
		return $urls[ $attachment_id ] ?? false;
	}
}

if ( ! function_exists( 'get_attached_file' ) ) {
	/**
	 * Attached-file shim backed by $GLOBALS['sakura_test_attached_files'].
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $unfiltered    Ignored.
	 * @return string|false
	 */
	function get_attached_file( $attachment_id, $unfiltered = false ) {
		unset( $unfiltered );
		$files = $GLOBALS['sakura_test_attached_files'] ?? array();
		return $files[ $attachment_id ] ?? '';
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	/**
	 * Capability shim; tests may set one boolean or a cap => bool map.
	 *
	 * @param string $capability Capability name.
	 * @return bool
	 */
	function current_user_can( $capability ) {
		$can = $GLOBALS['sakura_test_can'] ?? true;

		if ( is_array( $can ) ) {
			return array_key_exists( (string) $capability, $can )
				? (bool) $can[ (string) $capability ]
				: true;
		}

		return (bool) $can;
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	/**
	 * Minimal user meta shim backed by a test global.
	 *
	 * @param int    $user_id  User id.
	 * @param string $key      Meta key.
	 * @param bool   $single   Whether to return a single value.
	 * @return mixed
	 */
	function get_user_meta( $user_id, $key, $single = false ) {
		unset( $single );
		return $GLOBALS['sakura_test_user_meta'][ $user_id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'update_user_meta' ) ) {
	/**
	 * Minimal user meta writer.
	 *
	 * @param int    $user_id User id.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Meta value.
	 * @return bool
	 */
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['sakura_test_user_meta'][ $user_id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_user_meta' ) ) {
	/**
	 * Minimal user meta remover.
	 *
	 * @param int    $user_id User id.
	 * @param string $key     Meta key.
	 * @return bool
	 */
	function delete_user_meta( $user_id, $key ) {
		$existed = isset( $GLOBALS['sakura_test_user_meta'][ $user_id ][ $key ] );
		unset( $GLOBALS['sakura_test_user_meta'][ $user_id ][ $key ] );
		return $existed;
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	/**
	 * Deterministic nonce shim.
	 *
	 * @param string $action Nonce action.
	 * @return string
	 */
	function wp_create_nonce( $action ) {
		return 'nonce-' . (string) $action;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	/**
	 * Minimal escaping shim.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	/**
	 * Minimal attribute escaping shim.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	/**
	 * Minimal URL escaping shim.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	function esc_url( $url ) {
		return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'wp_kses' ) ) {
	/**
	 * Minimal kses shim: keep the allowed tags, drop everything else.
	 *
	 * @param string                            $content Content.
	 * @param array<string,array<string,mixed>> $allowed Allowed tags.
	 * @return string
	 */
	function wp_kses( $content, $allowed ) {
		$tags = array();

		foreach ( array_keys( (array) $allowed ) as $tag ) {
			$tags[] = '<' . (string) $tag . '>';
		}

		return strip_tags( (string) $content, implode( '', $tags ) );
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	/**
	 * Escaped translation shim.
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function esc_html__( $text, $domain = '' ) {
		unset( $domain );
		return esc_html( (string) $text );
	}
}

if ( ! function_exists( 'esc_attr_e' ) ) {
	/**
	 * Escaped translated-attribute shim.
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 * @return void
	 */
	function esc_attr_e( $text, $domain = '' ) {
		unset( $domain );
		echo esc_attr( (string) $text );
	}
}
if ( ! function_exists( 'esc_attr__' ) ) {
	/**
	 * Escaped translated-attribute shim (returns, does not echo).
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 * @return string
	 */
	function esc_attr__( $text, $domain = '' ) {
		unset( $domain );
		return esc_attr( (string) $text );
	}
}

if ( ! function_exists( 'wp_kses_post' ) ) {
	/**
	 * Post-content sanitizer shim.
	 *
	 * The real function runs a large allowed-tags filter; here it is enough
	 * that the value passes through a sanitizer, so the shim drops the tags
	 * admin markup never emits and returns everything else unchanged.
	 *
	 * @param string $text Input markup.
	 * @return string
	 */
	function wp_kses_post( $text ) {
		return (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', (string) $text );
	}
}

if ( ! function_exists( 'remove_action' ) ) {
	/**
	 * Minimal remove_action() shim over the recorded registrations.
	 *
	 * @param string          $hook_name Hook name.
	 * @param callable|string $callback  Callback.
	 * @param int             $priority  Priority.
	 * @return bool
	 */
	function remove_action( $hook_name, $callback, $priority = 10 ) {
		$actions = (array) ( $GLOBALS['sakura_test_hooks']['actions'] ?? array() );
		$kept    = array();

		foreach ( $actions as $registered ) {
			$matches = (string) $registered[0] === (string) $hook_name
				&& $registered[1] === $callback
				&& (int) $registered[2] === (int) $priority;

			if ( $matches ) {
				$GLOBALS['sakura_test_removed_actions'][] = array( (string) $hook_name, $callback, (int) $priority );
				continue;
			}

			$kept[] = $registered;
		}

		$GLOBALS['sakura_test_hooks']['actions'] = $kept;

		return true;
	}
}

if ( ! function_exists( 'register_setting' ) ) {
	/**
	 * Minimal register_setting() shim: records the registration.
	 *
	 * @param string $option_group Group.
	 * @param string $option_name  Option.
	 * @param array  $args         Arguments.
	 * @return void
	 */
	function register_setting( $option_group, $option_name, $args = array() ) {
		$GLOBALS['sakura_test_settings'][] = array( $option_group, $option_name, $args );
	}
}

if ( ! function_exists( 'add_settings_error' ) ) {
	/**
	 * Minimal add_settings_error() shim.
	 *
	 * @param string $setting Setting.
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param string $type    Type.
	 * @return void
	 */
	function add_settings_error( $setting, $code, $message, $type = 'error' ) {
		$GLOBALS['sakura_test_settings_errors'][] = array( (string) $setting, (string) $code, (string) $message, (string) $type );
	}
}

if ( ! function_exists( 'get_settings_errors' ) ) {
	/**
	 * Minimal get_settings_errors() shim reading the recorded errors.
	 *
	 * @param string $setting  Setting filter.
	 * @param bool   $sanitize Unused.
	 * @return array<int,array<string,string>>
	 */
	function get_settings_errors( $setting = '', $sanitize = false ) {
		unset( $sanitize );

		$errors = array();

		foreach ( (array) ( $GLOBALS['sakura_test_settings_errors'] ?? array() ) as $error ) {
			if ( '' !== (string) $setting && $error[0] !== (string) $setting ) {
				continue;
			}

			$errors[] = array(
				'setting' => $error[0],
				'code'    => $error[1],
				'message' => $error[2],
				'type'    => $error[3],
			);
		}

		return $errors;
	}
}

if ( ! function_exists( 'settings_errors' ) ) {
	/**
	 * Minimal settings_errors() shim.
	 *
	 * @param string $setting        Setting filter.
	 * @param bool   $sanitize       Unused.
	 * @param bool   $hide_on_update Unused.
	 * @return void
	 */
	function settings_errors( $setting = '', $sanitize = false, $hide_on_update = false ) {
		unset( $sanitize, $hide_on_update );

		foreach ( get_settings_errors( (string) $setting ) as $error ) {
			printf(
				'<div class="notice notice-%s"><p>%s</p></div>',
				esc_attr( $error['type'] ),
				esc_html( $error['message'] )
			);
		}
	}
}

if ( ! function_exists( 'wp_send_json_success' ) ) {
	/**
	 * Minimal wp_send_json_success() shim: records the payload.
	 *
	 * @param mixed $data        Payload.
	 * @param int   $status_code HTTP status.
	 * @return void
	 */
	function wp_send_json_success( $data = null, $status_code = null ) {
		$GLOBALS['sakura_test_json'][] = array( 'success' => true, 'data' => $data, 'status' => $status_code );
	}
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
	/**
	 * Minimal wp_send_json_error() shim: records the payload.
	 *
	 * @param mixed $data        Payload.
	 * @param int   $status_code HTTP status.
	 * @return void
	 */
	function wp_send_json_error( $data = null, $status_code = null ) {
		$GLOBALS['sakura_test_json'][] = array( 'success' => false, 'data' => $data, 'status' => $status_code );
	}
}

if ( ! function_exists( 'wp_die' ) ) {
	/**
	 * Minimal wp_die() shim: records the HTML failure and aborts the test path.
	 *
	 * WordPress exits the process here; throwing keeps the failure observable
	 * while still allowing tests to assert the reference in the message.
	 *
	 * @param string $message Message.
	 * @param string $title   Title.
	 * @param mixed  $args    Arguments.
	 * @return void
	 */
	function wp_die( $message = '', $title = '', $args = array() ) {
		$GLOBALS['sakura_test_wp_die'][] = array(
			'message' => (string) $message,
			'title'   => (string) $title,
			'args'    => $args,
		);

		throw new RuntimeException( 'wp_die: ' . wp_strip_all_tags( (string) $message ) );
	}
}

if ( ! function_exists( 'status_header' ) ) {
	/**
	 * Minimal status_header() shim.
	 *
	 * @param int $code HTTP status code.
	 * @return void
	 */
	function status_header( $code ) {
		$GLOBALS['sakura_test_status_headers'][] = (int) $code;
	}
}

if ( ! function_exists( 'current_action' ) ) {
	/**
	 * Minimal current_action() shim.
	 *
	 * @return string
	 */
	function current_action() {
		return (string) ( $GLOBALS['sakura_test_current_action'] ?? '' );
	}
}

if ( ! function_exists( 'check_ajax_referer' ) ) {
	/**
	 * Minimal check_ajax_referer() shim: records the checked action.
	 *
	 * @param string $action    Nonce action.
	 * @param string $query_arg Request key.
	 * @param bool   $stop      Whether to die.
	 * @return int
	 */
	function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) {
		unset( $query_arg, $stop );

		$GLOBALS['sakura_test_nonce_checks'][] = (string) $action;

		return 1;
	}
}

if ( ! class_exists( 'Sakura_Test_Theme' ) ) {
	/**
	 * Theme object stub for wp_get_theme().
	 */
	class Sakura_Test_Theme {

		/**
		 * Read a theme header value.
		 *
		 * @param string $key Header key.
		 * @return string
		 */
		public function get( $key ) {
			$values = (array) ( $GLOBALS['sakura_test_theme_headers'] ?? array() );

			return isset( $values[ (string) $key ] ) ? (string) $values[ (string) $key ] : '';
		}
	}
}

if ( ! function_exists( 'wp_get_theme' ) ) {
	/**
	 * Minimal wp_get_theme() shim; set $GLOBALS['sakura_test_theme_headers']['Version'].
	 *
	 * @param string $stylesheet Theme slug.
	 * @return Sakura_Test_Theme
	 */
	function wp_get_theme( $stylesheet = '' ) {
		unset( $stylesheet );

		return new Sakura_Test_Theme();
	}
}

// ── Additional core shims used by page payload builders ──────────────
if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number, $decimals = 0 ) {
		return number_format( (float) $number, (int) $decimals );
	}
}
if ( ! function_exists( 'size_format' ) ) {
	function size_format( $bytes, $decimals = 0 ) {
		return number_format( (float) $bytes / 1048576, (int) $decimals ) . ' MB';
	}
}
if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args = array() ) {
		return $GLOBALS['sakura_test_get_posts'] ?? array();
	}
}
if ( ! function_exists( 'wp_count_posts' ) ) {
	function wp_count_posts( $type = 'post' ) {
		return (object) array( 'publish' => 0 );
	}
}
if ( ! function_exists( 'wp_count_attachments' ) ) {
	function wp_count_attachments( $mime = '' ) {
		return (object) array( 'image/jpeg' => 0 );
	}
}
if ( ! function_exists( 'get_terms' ) ) {
	function get_terms( $args = array() ) {
		return array();
	}
}

if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( $queries = '' ) {
		return array();
	}
}

if ( ! function_exists( 'mysql2date' ) ) {
	/**
	 * Minimal mysql2date() shim for row formatting tests.
	 *
	 * @param string $format    Date format.
	 * @param string $date      MySQL date.
	 * @param bool   $translate Unused.
	 * @return string
	 */
	function mysql2date( $format, $date, $translate = true ) {
		unset( $translate );
		$time = strtotime( (string) $date );

		return false === $time ? '' : date( $format, $time );
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	/**
	 * Minimal wp_date() shim.
	 *
	 * @param string $format    Date format.
	 * @param int    $timestamp Timestamp.
	 * @return string
	 */
	function wp_date( $format, $timestamp = null ) {
		return gmdate( $format, null === $timestamp ? time() : (int) $timestamp );
	}
}

// ── Page-entry shims (lottery page template + shortcode) ─────────────
if ( ! function_exists( 'is_page' ) ) {
	/**
	 * Minimal is_page shim.
	 *
	 * @param mixed $page Page id/slug/array.
	 * @return bool
	 */
	function is_page( $page = '' ) {
		return (bool) ( $GLOBALS['sakura_test_is_page'] ?? false );
	}
}
if ( ! function_exists( 'is_singular' ) ) {
	/**
	 * Minimal is_singular shim.
	 *
	 * @param mixed $post_types Post types.
	 * @return bool
	 */
	function is_singular( $post_types = '' ) {
		return (bool) ( $GLOBALS['sakura_test_is_singular'] ?? false );
	}
}
if ( ! function_exists( 'get_queried_object_id' ) ) {
	/**
	 * Minimal queried object id shim.
	 *
	 * @return int
	 */
	function get_queried_object_id() {
		return (int) ( $GLOBALS['sakura_test_queried_id'] ?? 0 );
	}
}
if ( ! function_exists( 'get_page_template_slug' ) ) {
	/**
	 * Minimal page template slug shim.
	 *
	 * @param mixed $post Post id or object.
	 * @return string
	 */
	function get_page_template_slug( $post = 0 ) {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;

		return (string) ( $GLOBALS['sakura_test_page_templates'][ $id ] ?? '' );
	}
}
if ( ! function_exists( 'is_page_template' ) ) {
	/**
	 * Minimal is_page_template shim, read from the queried page.
	 *
	 * @param string $template Template file name.
	 * @return bool
	 */
	function is_page_template( $template = '' ) {
		$current = (string) ( $GLOBALS['sakura_test_page_templates'][ (int) ( $GLOBALS['sakura_test_queried_id'] ?? 0 ) ] ?? '' );

		return '' !== $current && basename( (string) $template ) === $current;
	}
}
if ( ! function_exists( 'get_post_status' ) ) {
	/**
	 * Minimal post status shim; unknown ids behave like a missing post.
	 *
	 * @param mixed $post Post id or object.
	 * @return string|false
	 */
	function get_post_status( $post = 0 ) {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;

		return $GLOBALS['sakura_test_post_status'][ $id ] ?? false;
	}
}
if ( ! function_exists( 'get_permalink' ) ) {
	/**
	 * Minimal permalink shim.
	 *
	 * @param mixed $post Post id or object.
	 * @return string
	 */
	function get_permalink( $post = 0 ) {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;

		return (string) ( $GLOBALS['sakura_test_permalinks'][ $id ] ?? home_url( '/?page_id=' . $id ) );
	}
}
if ( ! function_exists( 'get_page_by_path' ) ) {
	/**
	 * Minimal page-by-slug shim.
	 *
	 * @param string $page_path Page path.
	 * @param string $output    Output type.
	 * @param string $post_type Post type.
	 * @return object|null
	 */
	function get_page_by_path( $page_path, $output = 'OBJECT', $post_type = 'page' ) {
		return $GLOBALS['sakura_test_page_by_path'] ?? null;
	}
}

if ( ! class_exists( 'wpdb', false ) ) {
	/**
	 * Minimal global $wpdb double shared by tests that type-hint the class.
	 *
	 * Rows and scalars are canned by the test; only the members those tests
	 * touch are implemented.
	 */
	#[AllowDynamicProperties]
	final class wpdb { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Classes.ValidClassName.NotCamelCaps -- Mirrors the WordPress class name the adapters type-hint.

		/**
		 * Table prefix.
		 *
		 * @var string
		 */
		public $prefix = 'wp_';

		/**
		 * Statements seen so far.
		 *
		 * @var array<int,string>
		 */
		public array $queries = array();

		/**
		 * Round trips to the database.
		 *
		 * @var array<int,string>
		 */
		public array $exec = array();

		/**
		 * Rows returned by get_results().
		 *
		 * @var array<int,object>
		 */
		public array $rows = array();

		/**
		 * Number of get_results() calls (one per result-set read).
		 *
		 * @var int
		 */
		public int $result_reads = 0;

		/**
		 * Scalar returned by get_var().
		 *
		 * @var mixed
		 */
		public $var = null;

		/**
		 * Interpolate and record.
		 *
		 * @param string $query SQL.
		 * @param mixed  ...$args Values.
		 * @return string
		 */
		public function prepare( string $query, ...$args ): string {
			$this->queries[] = $query;

			return $query;
		}

		/**
		 * Canned rows.
		 *
		 * @param string $query SQL.
		 * @return array<int,object>
		 */
		public function get_results( string $query ): array {
			$this->queries[] = $query;
			$this->exec[]    = $query;
			++$this->result_reads;

			return $this->rows;
		}

		/**
		 * Canned scalar.
		 *
		 * @param string $query SQL.
		 * @param int    $x     Column index.
		 * @param int    $y     Row index.
		 * @return mixed
		 */
		public function get_var( string $query, $x = 0, $y = 0 ) {
			unset( $x, $y );
			$this->queries[] = $query;
			$this->exec[]    = $query;

			return $this->var;
		}
	}
}

if ( ! function_exists( 'wp_raise_memory_limit' ) ) {
	/**
	 * Record admin/image memory raises requested by the plugin.
	 *
	 * @param string $context admin|image|cron.
	 * @return bool
	 */
	function wp_raise_memory_limit( $context = 'admin' ) {
		$GLOBALS['sakura_test_memory_raises'][] = (string) $context;

		return true;
	}
}
