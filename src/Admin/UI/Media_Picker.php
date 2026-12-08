<?php
/**
 * Copy and endpoints for the shared media picker.
 *
 * Two screens open the picker (the Zibll space packages and the lottery pool
 * rows). Their payloads stay independent — this class is the single source for
 * both, so the wording cannot drift between them.
 *
 * @package Sakura_Image_Optimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Admin\UI;

defined( 'ABSPATH' ) || exit;

/**
 * Strings and route table for the shared cabinet picker
 * (`assets/ui/src/shared/cabinet/index.jsx`, surface=picker).
 */
final class Media_Picker {

	/**
	 * Named endpoints. `url` is absolute, per the payload contract.
	 *
	 * @return array<string,array{url:string}>
	 */
	public static function rest(): array {
		return array(
			'folders' => array( 'url' => esc_url_raw( rest_url( 'sakura-tools/v1/media/folders' ) ) ),
			'foldersCreate' => array( 'url' => esc_url_raw( rest_url( 'sufm/v1/folders' ) ) ),
			'items'   => array( 'url' => esc_url_raw( rest_url( 'sakura-tools/v1/media/items' ) ) ),
			'summary' => array( 'url' => esc_url_raw( rest_url( 'sakura-tools/v1/media/summary' ) ) ),
			'capacity' => array( 'url' => esc_url_raw( rest_url( 'sakura-tools/v1/media/capacity' ) ) ),
			// Uploads keep using the cabinet endpoint: quota, sanctions and the
			// folder target all live there already.
			'upload'  => array( 'url' => esc_url_raw( rest_url( 'sufm/v1/uploads' ) ) ),
			// 「在媒体库中打开」：上传/编辑仍走 WordPress 自己的界面。
			'library' => array( 'url' => esc_url_raw( admin_url( 'upload.php?mode=list' ) ) ),
			// 文件操作复用前端文件空间的接口；`{id}` 由前端一次性替换。
			'folderPatch' => self::templated( 'sufm/v1/folders/{id}' ),
			'filePatch'   => self::templated( 'sufm/v1/files/{id}' ),
			'batch'       => array( 'url' => esc_url_raw( rest_url( 'sufm/v1/batch' ) ) ),
			// 后台只有管理员：删除直接生效（走插件删除内核），不提交申请。
			'delete'      => array( 'url' => esc_url_raw( rest_url( 'sakura-tools/v1/media/delete' ) ) ),
		);
	}

	/**
	 * Folder glyph palette and shape, mirroring the files page appearance card.
	 *
	 * The picker draws folders with the same glyph and the same two colours the
	 * media library tree uses, so a site that picked Finder + blue sees blue
	 * hollow folders here too.
	 *
	 * @return array{style:string,ink:string,fill:string}
	 */
	public static function look(): array {
		$palette = array(
			''       => array( '#c8932b', '#f7dc9a' ),
			'amber'  => array( '#c8932b', '#f7dc9a' ),
			'blue'   => array( '#3b7dd8', '#cfe0f7' ),
			'green'  => array( '#3f9b6d', '#cfe9db' ),
			'violet' => array( '#7a5bd0', '#ddd3f6' ),
			'rose'   => array( '#d4547f', '#f8d7e2' ),
			'slate'  => array( '#5c6675', '#dde1e7' ),
		);
		$accent  = \Nboke\UserFiles\Settings::folder_accent();
		$style   = \Nboke\UserFiles\Settings::tree_style();
		$pair    = isset( $palette[ $accent ] ) ? $palette[ $accent ] : array( $accent, self::tint( $accent ) );

		return array(
			'style' => 'mac' === $style ? 'mac' : 'windows',
			'ink'   => $pair[0],
			'fill'  => 'mac' === $style ? 'none' : $pair[1],
		);
	}

	/**
	 * Upload policy for the picker's own upload button.
	 *
	 * The cabinet hides upload/new-folder affordances when it has no policy;
	 * handing it the same document the front end uses keeps the button and the
	 * limits in agreement.
	 *
	 * @return array<string,mixed>
	 */
	public static function policy(): array {
		return \Nboke\UserFiles\Support\Client_Policy::build( \Nboke\UserFiles\Settings::get() );
	}

	/**
	 * File-type icon URLs shared with the front-end cabinet.
	 *
	 * @return array<string,string>
	 */
	public static function icons(): array {
		return ( new \Nboke\UserFiles\Frontend\Tab() )->ui_icons();
	}

	/**
	 * Expansion entry for the picker toolbar.
	 *
	 * The admin picker does not load the front-end space panel; the button opens
	 * the user-centre files tab, where the panel and its purchase flow already
	 * live. The URL comes from the theme, never from a hard-coded path.
	 *
	 * @return array{canExpand:bool,url:string}
	 */
	public static function expand(): array {
		$url = function_exists( 'zib_get_user_center_url' ) ? (string) zib_get_user_center_url( 'files' ) : '';

		return array(
			'canExpand' => '' !== $url && \Nboke\UserFiles\Space_Panel::has_panel(),
			'url'       => esc_url_raw( $url ),
		);
	}

	/**
	 * Mix a hex colour 28% towards white, like Settings::mix_hex().
	 *
	 * @param string $hex Hex colour.
	 * @return string
	 */
	private static function tint( string $hex ): string {
		$hex = ltrim( $hex, '#' );

		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return '#f7dc9a';
		}

		$out = '#';

		for ( $i = 0; $i < 3; $i++ ) {
			$channel = hexdec( substr( $hex, $i * 2, 2 ) );
			$out    .= str_pad( dechex( (int) round( $channel + ( 255 - $channel ) * 0.28 ) ), 2, '0', STR_PAD_LEFT );
		}

		return $out;
	}

	/**
	 * An absolute route that still carries its `{id}` slot.
	 *
	 * esc_url_raw() may drop braces, so the slot travels as `__ID__` and is
	 * restored afterwards — the client only ever substitutes, never concatenates.
	 *
	 * @param string $path Route path below rest_url().
	 * @return array{url:string}
	 */
	private static function templated( string $path ): array {
		$url = (string) rest_url( str_replace( '{id}', '__ID__', $path ) );

		return array( 'url' => str_replace( '__ID__', '{id}', esc_url_raw( $url ) ) );
	}

	/**
	 * Copy.
	 *
	 * @return array<string,string>
	 */
	public static function strings(): array {
		$cabinet = ( new \Nboke\UserFiles\Frontend\Tab() )->ui_strings();

		// The picker keeps the cabinet's wording, with three deliberate changes:
		// it is a picker (选中, not 插入), it deletes for real instead of filing
		// a request, and it explains that the click selects while double-click
		// previews.
		$overrides = array(
			'select'       => __( '选中', 'sakura-imgopt' ),
			'pickHint'     => __( '单击选择，双击预览', 'sakura-imgopt' ),
			'pickSelected' => __( '选中', 'sakura-imgopt' ),
			'pickNone'     => __( '尚未选择文件', 'sakura-imgopt' ),
			'delete'       => __( '删除', 'sakura-imgopt' ),
			'batchDelete'  => __( '删除', 'sakura-imgopt' ),
		);

		return $overrides + array(
			'mediaTitle'       => __( '选择文件', 'sakura-imgopt' ),
			'mediaAll'         => __( '全部文件', 'sakura-imgopt' ),
			'mediaSearch'      => __( '搜索文件名…', 'sakura-imgopt' ),
			'mediaKindAll'     => __( '全部类型', 'sakura-imgopt' ),
			'mediaKindImage'   => __( '图片', 'sakura-imgopt' ),
			'mediaKindVideo'   => __( '视频', 'sakura-imgopt' ),
			'mediaKindAudio'   => __( '音频', 'sakura-imgopt' ),
			'mediaKindFile'    => __( '文档', 'sakura-imgopt' ),
			'mediaUpload'      => __( '上传文件', 'sakura-imgopt' ),
			'mediaUploading'   => __( '上传中…', 'sakura-imgopt' ),
			'mediaLoading'     => __( '读取中…', 'sakura-imgopt' ),
			'mediaEmpty'       => __( '没有匹配的文件。', 'sakura-imgopt' ),
			/* translators: %d: number of selected files. */
			'mediaPickMany'    => __( '已选 %d 项', 'sakura-imgopt' ),
			'mediaInsert'      => __( '插入', 'sakura-imgopt' ),
			'mediaCancel'      => __( '取消', 'sakura-imgopt' ),
			'mediaClose'       => __( '关闭', 'sakura-imgopt' ),
			'deleteDirectTitle' => __( '删除文件', 'sakura-imgopt' ),
			'deleteDirectIntro' => __( '删除后不可恢复，确认删除以下内容？', 'sakura-imgopt' ),
			'deleteList'        => __( '待删除内容', 'sakura-imgopt' ),
			/* translators: %s: number of items in the delete dialog */
			'deleteCount'       => __( '共 %s 项', 'sakura-imgopt' ),
			'mediaCloud'       => __( '云', 'sakura-imgopt' ),
			'mediaLocal'       => __( '本地', 'sakura-imgopt' ),
			'mediaCloudHint'   => __( '插入使用云端地址，缩略图取自本地副本', 'sakura-imgopt' ),
			/* translators: %d: number of files in the cabinet. */
			'mediaTotal'       => __( '共 %d 项', 'sakura-imgopt' ),
			'mediaFailed'      => __( '读取失败，请重试。', 'sakura-imgopt' ),
			/* translators: %s: error message from the upload endpoint. */
			'mediaUploadFail'  => __( '上传失败：%s', 'sakura-imgopt' ),
			'mediaOpenLibrary' => __( '在媒体库中打开', 'sakura-imgopt' ),
			'mediaFolderLabel' => __( '文件夹', 'sakura-imgopt' ),
			'mediaCurrentLabel' => __( '当前', 'sakura-imgopt' ),
			'mediaNoPick'      => __( '还没有选择文件', 'sakura-imgopt' ),
			/* translators: %d: number of items inside a folder. */
			'mediaItemsCount'  => __( '%d 项', 'sakura-imgopt' ),
			'mediaNewFolder'   => __( '新建文件夹', 'sakura-imgopt' ),
			'mediaRename'      => __( '重命名', 'sakura-imgopt' ),
			'mediaMove'        => __( '移动', 'sakura-imgopt' ),
			'mediaDelete'      => __( '删除', 'sakura-imgopt' ),
			'mediaSelectAll'   => __( '全选', 'sakura-imgopt' ),
			'mediaSelectNone'  => __( '取消选择', 'sakura-imgopt' ),
			'mediaRefresh'     => __( '刷新', 'sakura-imgopt' ),
			'mediaView'        => __( '展示方式', 'sakura-imgopt' ),
			'mediaViewCard'    => __( '卡片', 'sakura-imgopt' ),
			'mediaViewList'    => __( '列表', 'sakura-imgopt' ),
			'mediaConfirm'     => __( '确定', 'sakura-imgopt' ),
			'mediaFolderName'  => __( '文件夹名称', 'sakura-imgopt' ),
			'mediaMoved'       => __( '已移动。', 'sakura-imgopt' ),
			'mediaMoveFail'    => __( '移动失败，请检查权限后重试。', 'sakura-imgopt' ),
			'mediaMoveLoop'    => __( '不能移动到自身或其子文件夹。', 'sakura-imgopt' ),
			'mediaDeleteSent'  => __( '已删除。', 'sakura-imgopt' ),
			/* translators: %d: number of selected items. */
			'mediaDeleteAsk'   => __( '删除所选 %d 项？此操作不可恢复。', 'sakura-imgopt' ),
			'mediaExpand'      => __( '展开文件夹', 'sakura-imgopt' ),
			'mediaCollapse'    => __( '折叠文件夹', 'sakura-imgopt' ),
			'mediaPrev'        => __( '上一页', 'sakura-imgopt' ),
			'mediaNext'        => __( '下一页', 'sakura-imgopt' ),
		) + $cabinet;
	}
}
