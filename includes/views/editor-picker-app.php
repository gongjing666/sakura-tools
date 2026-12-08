<?php
/**
 * Editor file-panel host.
 *
 * Empty on purpose: the same React cabinet as the user centre
 * (assets/frontend/userfiles.js) mounts into #sufm-app with surface=editor.
 * The panel owns only the shell (placement, close button, sidebar entry card);
 * the card itself and its styles are shared with /user/files.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * View data from Tab::script_data().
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
<div data-sufm-surface="editor" class="<?php echo esc_attr( $app_classes ); ?>" id="sufm-app"<?php echo $app_style; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped when built. ?> data-sufm data-react="1" data-notice-version="<?php echo esc_attr( $notice_version ); ?>"></div>
<?php
// The space/expand dialog is rendered by Space_Panel itself and also enqueues
// its stylesheet and script, so 扩容 keeps working inside the editor panel.
if ( class_exists( '\Nboke\UserFiles\Space_Panel' ) ) {
	echo \Nboke\UserFiles\Space_Panel::markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped inside markup().
}
