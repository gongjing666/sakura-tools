<?php
/**
 * User files tab view.
 *
 * Rendered by \Nboke\UserFiles\Frontend\Tab::content(). The shell is empty on
 * purpose: the React bundle (assets/frontend/userfiles.js) owns the whole
 * subtree — sprite, storage card, manager card and dialogs. Keeping the same
 * host element and classes means assets/userfiles.css, the `#sufm-app` id
 * contract and the theme hooks all keep working unchanged.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * View data from Tab::content().
 *
 * @var array{strings: array<string, string>, notice: array{version: string, text: string}} $data
 */
$strings = isset( $data['strings'] ) && is_array( $data['strings'] ) ? $data['strings'] : array();
$notice  = isset( $data['notice'] ) && is_array( $data['notice'] ) ? $data['notice'] : array();

$tree_style          = isset( $data['tree_style'] ) && 'mac' === $data['tree_style'] ? 'mac' : 'windows';
$folder_accent_class = isset( $data['folder_accent_class'] ) && is_string( $data['folder_accent_class'] ) ? $data['folder_accent_class'] : '';
$folder_accent_style = isset( $data['folder_accent_style'] ) && is_string( $data['folder_accent_style'] ) ? $data['folder_accent_style'] : '';
$app_classes         = 'sufm sufm-style-' . $tree_style . ( '' !== $folder_accent_class ? ' ' . $folder_accent_class : '' );
$app_style           = '' !== $folder_accent_style ? ' style="' . esc_attr( $folder_accent_style ) . '"' : '';

$notice_version = isset( $notice['version'] ) && is_string( $notice['version'] ) ? $notice['version'] : '';
?>
<div class="<?php echo esc_attr( $app_classes ); ?>" id="sufm-app"<?php echo $app_style; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped when built. ?> data-sufm data-react="1" data-notice-version="<?php echo esc_attr( $notice_version ); ?>"></div>
<?php
// 空间扩容弹窗由 Space_Panel 自己渲染（含配置 JSON），与文件柜无关，必须留在内容末尾。
if ( class_exists( '\Nboke\UserFiles\Space_Panel' ) ) {
	echo \Nboke\UserFiles\Space_Panel::markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped inside markup().
}