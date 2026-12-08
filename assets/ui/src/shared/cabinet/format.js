/**
 * Shared byte formatting for the file cabinet.
 *
 * One rule for the list, the request rows and the capacity card: 1024-based,
 * one decimal below 10, none at or above 10. Before this file existed the
 * list rounded whole megabytes, so the same file could read "2 MB" in a row
 * and "1.5 MB" on the card.
 *
 * @package Sakura_Image_Optimizer
 */

/**
 * @param {number|string} value Byte count.
 * @return {string} Human readable size.
 */
export function bytes( value ) {
	const units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
	let size = Number( value ) || 0;
	let index = 0;

	while ( size >= 1024 && index < units.length - 1 ) {
		size = size / 1024;
		index++;
	}

	return ( 0 === index ? size : size.toFixed( size >= 10 ? 0 : 1 ) ) + ' ' + units[ index ];
}
