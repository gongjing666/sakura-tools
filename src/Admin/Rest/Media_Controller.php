<?php
/**
 * Read model for the admin media picker.
 *
 * The picker only ever shows the current user's own cabinet (folders + managed
 * attachments), which is what makes it fast on a library with thousands of
 * files: the WordPress modal lists everything, the cabinet lists what was filed.
 * Uploads reuse `sufm/v1/uploads` (quota, folder target and sanctions live there);
 * this controller is read-only.
 *
 * @package Sakura_Image_Optimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Admin\Rest;

use Nboke\UserFiles\Schema;
use Sakura\ImageOptimizer\Support\Rest_Route;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * GET /sakura-tools/v1/media/{folders,items}
 */
final class Media_Controller {

	/**
	 * Route namespace.
	 */
	private const NS = 'sakura-tools/v1';

	/**
	 * Items per page (the picker shows 5 columns).
	 */
	public const PER_PAGE = 25;

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		Rest_Route::register(
			self::NS,
			'/media/folders',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'folders' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/media/delete',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'delete' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/media/items',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'items' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/media/summary',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'summary' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
		Rest_Route::register(
			self::NS,
			'/media/capacity',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'capacity' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
			)
		);
	}

	/**
	 * Quota and counts for the picker's capacity band.
	 *
	 * Delegates to the user-files controller's single serializer; this route
	 * only has to bypass the front-end entry gate (the picker is admin UI).
	 *
	 * @return WP_REST_Response
	 */
	public static function summary(): WP_REST_Response {
		$controller = \Nboke\UserFiles\Rest\Controller::instance();

		if ( ! $controller ) {
			return new WP_REST_Response(
				array(
					'quota'  => array( 'total' => 0, 'used' => 0, 'reserved' => 0, 'available' => 0, 'over' => 1 ),
					'counts' => array( 'files' => 0, 'folders' => 0, 'pending' => 0, 'approved' => 0 ),
					'policy' => \Sakura\ImageOptimizer\Admin\UI\Media_Picker::policy(),
				)
			);
		}

		return $controller->summary();
	}

	/**
	 * Capacity breakdown for the picker's detail dialog.
	 *
	 * @return WP_REST_Response
	 */
	public static function capacity(): WP_REST_Response {
		$controller = \Nboke\UserFiles\Rest\Controller::instance();

		if ( ! $controller ) {
			return new WP_REST_Response( array( 'sources' => array(), 'expiring' => array() ) );
		}

		return $controller->capacity();
	}

	/**
	 * The picker needs the same capability the cabinet itself requires.
	 *
	 * @return bool
	 */
	public static function can_manage(): bool {
		return current_user_can( 'upload_files' );
	}

	/**
	 * Delete files and folders for real.
	 *
	 * The后台 is admin-only, so there is no approval round-trip here: the picker
	 * deletes straight away, through the plugin's own deletion kernel so quota,
	 * remote objects, lifecycle and the audit trail stay in one place.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function delete( WP_REST_Request $request ): WP_REST_Response {
		$owner = get_current_user_id();
		$raw   = $request->get_param( 'items' );
		$files = new \Nboke\UserFiles\Repositories\Files();
		$dirs  = new \Nboke\UserFiles\Repositories\Folders();
		$ids   = array();
		$gone  = array();

		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		foreach ( array_slice( $raw, 0, 200 ) as $entry ) {
			$type = sanitize_key( (string) ( is_array( $entry ) ? ( $entry['type'] ?? '' ) : '' ) );
			$id   = absint( is_array( $entry ) ? ( $entry['id'] ?? 0 ) : 0 );

			if ( $id <= 0 ) {
				continue;
			}

			if ( 'folder' === $type ) {
				// 只允许删自己名下的文件夹。
				if ( ! $dirs->get( $owner, $id ) ) {
					continue;
				}

				foreach ( $files->recursive_files( $owner, $id, $dirs ) as $row ) {
					$attachment = (int) ( $row->attachment_id ?? 0 );

					if ( $attachment > 0 ) {
						$ids[] = $attachment;
					}
				}

				$gone[] = array( 'folder' => $id );
				continue;
			}

			$file = $files->get_by_attachment( $id );

			if ( $file && (int) $file->owner_id === $owner ) {
				$ids[] = $id;
			}
		}

		if ( $ids ) {
			$deletion = new \Nboke\UserFiles\Services\Deletion( $files, new \Nboke\UserFiles\Services\Quota(), new \Nboke\UserFiles\Repositories\Events() );
			$deletion->delete(
				$ids,
				new \Nboke\UserFiles\Services\Deletion_Context(
					\Nboke\UserFiles\Services\Deletion_Context::MODE_FULL,
					$owner,
					\Nboke\UserFiles\Services\Deletion::REASON_OPERATOR,
					true,
					false,
					'media-picker'
				)
			);
		}

		foreach ( $gone as $folder ) {
			$dirs->delete( $owner, (int) $folder['folder'] );
		}

		return rest_ensure_response( array( 'deleted' => count( $ids ), 'folders' => count( $gone ) ) );
	}

	/**
	 * Folder tree with per-folder counts, for one owner.
	 *
	 * @return WP_REST_Response
	 */
	public static function folders(): WP_REST_Response {
		global $wpdb;

		$owner    = get_current_user_id();
		$folders  = Schema::table( 'folders' );
		$files    = Schema::table( 'files' );
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id,parent_id,name FROM {$folders} WHERE owner_id=%d AND lifecycle='active' ORDER BY parent_id,sort_order,id", $owner ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema::table().
		$counts   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT f.folder_id,COUNT(*) AS total FROM {$files} f INNER JOIN {$wpdb->posts} p ON p.ID=f.attachment_id AND p.post_type='attachment' AND p.post_status NOT IN ('trash','auto-draft') WHERE f.owner_id=%d AND f.lifecycle='active' GROUP BY f.folder_id", $owner ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names from Schema::table() and wpdb.
		$by_folder = array();
		$total     = 0;
		foreach ( $counts as $count ) {
			$by_folder[ (int) $count->folder_id ] = (int) $count->total;
			$total                               += (int) $count->total;
		}

		$nodes = array();
		foreach ( $rows as $row ) {
			$nodes[] = array(
				'id'        => (int) $row->id,
				'parent_id' => (int) $row->parent_id,
				'name'      => (string) $row->name,
				'count'     => $by_folder[ (int) $row->id ] ?? 0,
			);
		}

		return rest_ensure_response(
			array(
				'tree'     => self::tree( $nodes, 0 ),
				'total'    => $total,
				'root'     => $by_folder[0] ?? 0,
				'folders'  => count( $nodes ),
			)
		);
	}

	/**
	 * One page of managed attachments with the two URLs the picker needs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function items( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;

		$owner     = get_current_user_id();
		$folder_id = absint( $request->get_param( 'folder_id' ) );
		$search    = sanitize_text_field( (string) $request->get_param( 'search' ) );
		$type      = sanitize_key( (string) $request->get_param( 'type' ) );
		$page      = max( 1, absint( $request->get_param( 'page' ) ) );
		$per_page  = min( 100, max( 1, absint( $request->get_param( 'per_page' ) ) ?: self::PER_PAGE ) );
		$offset    = ( $page - 1 ) * $per_page;
		$files     = Schema::table( 'files' );

		$where  = array( 'f.owner_id = %d', "f.lifecycle = 'active'", "p.post_type = 'attachment'", "p.post_status NOT IN ('trash','auto-draft')" );
		$params = array( $owner );

		// 根目录（folder_id=0）只列未归档的文件；子文件夹里的内容只在进入后出现。
		$where[]  = 'f.folder_id = %d';
		$params[] = $folder_id;

		if ( '' !== $search ) {
			$where[]  = 'p.post_title LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$mimes = array(
			'image'    => 'image/',
			'video'    => 'video/',
			'audio'    => 'audio/',
			'document' => array( 'application/', 'text/' ),
			'archive'  => array( 'application/zip', 'application/x-zip-compressed', 'application/x-rar-compressed', 'application/gzip', 'application/x-7z-compressed', 'application/x-tar' ),
		);
		if ( isset( $mimes[ $type ] ) ) {
			$prefixes = (array) $mimes[ $type ];
			$like     = array();
			foreach ( $prefixes as $prefix ) {
				$like[]   = 'p.post_mime_type LIKE %s';
				$params[] = $wpdb->esc_like( $prefix ) . '%';
			}
			$where[] = '(' . implode( ' OR ', $like ) . ')';
		}

		$clause = implode( ' AND ', $where );
		$params[] = $per_page;
		$params[] = $offset;
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.ID,p.post_title,p.post_mime_type,f.folder_id,f.id AS file_id FROM {$files} f INNER JOIN {$wpdb->posts} p ON p.ID=f.attachment_id WHERE {$clause} ORDER BY p.ID DESC LIMIT %d OFFSET %d", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Table names from Schema::table(); placeholders are dynamic by design.

		$count_params = array_slice( $params, 0, -2 );
		$total        = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$files} f INNER JOIN {$wpdb->posts} p ON p.ID=f.attachment_id WHERE {$clause}", $count_params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Same clause as above.

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = self::item( (int) $row->ID, (int) $row->file_id, (int) $row->folder_id, (string) $row->post_title, (string) $row->post_mime_type );
		}

		return rest_ensure_response(
			array(
				'items'    => $items,
				'total'    => $total,
				'page'     => $page,
				'per_page' => $per_page,
				'pages'    => max( 1, (int) ceil( $total / $per_page ) ),
			)
		);
	}

	/**
	 * One attachment as the picker renders it.
	 *
	 * `thumb` always points at the site domain (the cabinet shows local files),
	 * `insert` is the canonical URL — which the storage layer may rewrite to the
	 * bucket domain. The badge in the UI is exactly that difference.
	 *
	 * @param int    $id     Attachment id (what gets inserted).
	 * @param int    $file   Ledger row id (what renames and moves).
	 * @param int    $folder Folder id.
	 * @param string $title  Title.
	 * @param string $mime   Mime type.
	 * @return array<string,mixed>
	 */
	private static function item( int $id, int $file, int $folder, string $title, string $mime ): array {
		$meta   = wp_get_attachment_metadata( $id );
		$path   = get_attached_file( $id );
		$local  = is_string( $path ) && '' !== $path && file_exists( $path );
		$insert = (string) wp_get_attachment_url( $id );
		$thumb  = '';

		if ( $local && 0 === strpos( $mime, 'image/' ) && is_array( $meta ) ) {
			$thumb = self::site_url_for( (string) $path );
			$sizes = isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ? $meta['sizes'] : array();
			foreach ( array( 'medium', 'thumbnail' ) as $size ) {
				if ( isset( $sizes[ $size ]['file'] ) ) {
					$thumb = self::site_url_for( trailingslashit( dirname( (string) $path ) ) . $sizes[ $size ]['file'] );
					break;
				}
			}
		}

		if ( '' === $thumb ) {
			$thumb = $insert;
		}

		$filename = basename( (string) $path );

		if ( '' === $filename ) {
			$url_path = (string) wp_parse_url( $insert, PHP_URL_PATH );
			$filename = '' !== $url_path ? basename( $url_path ) : '';
		}

		return array(
			'id'     => $id,
			'file'   => $file,
			'title'  => '' !== $title ? $title : basename( (string) $path ),
			'filename' => $filename,
			'mime'   => $mime,
			'kind'   => self::kind( $mime ),
			'size'   => $local ? (int) filesize( (string) $path ) : 0,
			'width'  => (int) ( $meta['width'] ?? 0 ),
			'height' => (int) ( $meta['height'] ?? 0 ),
			'thumb'  => $thumb,
			'insert' => $insert,
			'local'  => $local,
			'folder' => $folder,
		);
	}

	/**
	 * Map an absolute uploads path onto the site's own domain.
	 *
	 * `wp_upload_dir()['baseurl']` follows `upload_url_path`, which sites behind
	 * an offload plugin point at the bucket. The picker must keep showing the
	 * local copy, so the path is rebuilt against home_url() instead.
	 *
	 * @param string $path Absolute path inside uploads.
	 * @return string
	 */
	private static function site_url_for( string $path ): string {
		$uploads = wp_upload_dir();
		$base    = (string) ( $uploads['basedir'] ?? '' );
		$rel     = '';

		if ( '' !== $base && 0 === strpos( $path, $base ) ) {
			$rel = ltrim( substr( $path, strlen( $base ) ), '/\\' );
		}

		if ( '' === $rel ) {
			return '';
		}

		$url_path = (string) wp_parse_url( (string) ( $uploads['baseurl'] ?? '' ), PHP_URL_PATH );

		return home_url( trailingslashit( $url_path ) . $rel );
	}

	/**
	 * Coarse kind used for icons and filters.
	 *
	 * @param string $mime Mime type.
	 * @return string
	 */
	private static function kind( string $mime ): string {
		foreach ( array( 'image/', 'video/', 'audio/' ) as $prefix ) {
			if ( 0 === strpos( $mime, $prefix ) ) {
				return rtrim( $prefix, '/' );
			}
		}

		return 'file';
	}

	/**
	 * Nest flat rows.
	 *
	 * @param array<int,array<string,mixed>> $nodes Flat nodes.
	 * @param int                            $parent_id Parent folder id.
	 * @return array<int,array<string,mixed>>
	 */
	private static function tree( array $nodes, int $parent_id ): array {
		$out = array();
		foreach ( $nodes as $node ) {
			if ( (int) $node['parent_id'] !== $parent_id ) {
				continue;
			}
			$node['children'] = self::tree( $nodes, (int) $node['id'] );
			$out[]            = $node;
		}

		return $out;
	}
}
