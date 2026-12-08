/**
 * 文件类型图标表。
 *
 * 图标本身是插件自带的 assets/file-icons/*.svg，由 PHP 的
 * Tab::file_icons() 生成 URL 后通过 sufmData.fileIcons 下发；这里只负责
 * 「这个文件该用哪一张」，不新增任何图标资源。
 *
 * @package Sakura_Image_Optimizer
 */

const BY_EXT = {
	pdf: 'pdf',
	png: 'image', webp: 'image', gif: 'image', jpg: 'image', jpeg: 'image', jpe: 'image',
	avif: 'avif', heic: 'image', heif: 'image', tiff: 'image', tif: 'image', bmp: 'image', ico: 'image',
	doc: 'word', docx: 'word', odt: 'word', rtf: 'word',
	xls: 'excel', xlsx: 'excel', ods: 'excel', csv: 'csv',
	ppt: 'powerpoint', pptx: 'powerpoint', pot: 'powerpoint', pps: 'powerpoint', odp: 'powerpoint',
	txt: 'text', srt: 'text', log: 'text', ini: 'text',
	md: 'markdown', markdown: 'markdown',
	zip: 'zip', rar: 'zip', '7z': 'zip', tar: 'zip', gz: 'zip', gzip: 'zip', tgz: 'zip', bz2: 'zip', xz: 'zip',
	mp3: 'audio', wav: 'audio', 'x-wav': 'audio', flac: 'audio', aac: 'audio', ogg: 'audio', oga: 'audio', m4a: 'audio', m4b: 'audio', wma: 'audio', mka: 'audio',
	mp4: 'video', m4v: 'video', mov: 'video', qt: 'video', avi: 'video', mkv: 'video', webm: 'video', ogv: 'video', flv: 'video', wmv: 'video', mpeg: 'video', mpg: 'video', mpe: 'video', '3gp': 'video', '3gpp': 'video',
	psd: 'photoshop', psb: 'photoshop',
	php: 'php',
	js: 'js', mjs: 'js', cjs: 'js',
	ts: 'typescript', tsx: 'typescript',
	css: 'css', scss: 'css', less: 'css',
	html: 'html', htm: 'html',
	json: 'json', xml: 'xml', sql: 'sql', py: 'python',
	apk: 'android',
	exe: 'binary', msi: 'binary', dll: 'binary', so: 'binary', bin: 'binary',
};

const BY_MIME = {
	'application/pdf': 'pdf',
	'application/msword': 'word',
	'application/vnd.openxmlformats-officedocument.wordprocessingml.document': 'word',
	'application/rtf': 'word',
	'application/vnd.oasis.opendocument.text': 'word',
	'application/vnd.ms-excel': 'excel',
	'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': 'excel',
	'application/vnd.oasis.opendocument.spreadsheet': 'excel',
	'application/vnd.ms-powerpoint': 'powerpoint',
	'application/vnd.openxmlformats-officedocument.presentationml.presentation': 'powerpoint',
	'application/vnd.oasis.opendocument.presentation': 'powerpoint',
	'application/zip': 'zip',
	'application/x-zip-compressed': 'zip',
	'application/x-rar-compressed': 'zip',
	'application/x-7z-compressed': 'zip',
	'application/gzip': 'zip',
	'application/x-tar': 'zip',
	'application/json': 'json',
	'application/xml': 'xml',
	'text/xml': 'xml',
	'text/plain': 'text',
	'text/markdown': 'markdown',
	'text/csv': 'csv',
	'text/html': 'html',
	'text/css': 'css',
	'application/javascript': 'js',
	'text/javascript': 'js',
	'application/x-httpd-php': 'php',
	'application/x-php': 'php',
	'text/x-php': 'php',
	'application/x-sql': 'sql',
	'text/x-sql': 'sql',
	'application/vnd.android.package-archive': 'android',
};

/**
 * 扩展名。
 *
 * @param {string} name 文件名。
 * @return {string} 小写扩展名。
 */
function extension( name ) {
	const parts = String( name || '' ).split( '.' );

	return parts.length > 1 ? parts.pop().toLowerCase() : '';
}

/**
 * 这个文件用哪张图标。
 *
 * 文件名不可靠（扫描件可能存成「扫描全能王 2026-11-18 18.58」），所以先看扩展名，
 * 再看 WordPress 从字节里识别出的 mime，两个都没有就交给调用方兜底。
 *
 * @param {string} name 文件名。
 * @param {string} mime MIME。
 * @return {string} 图标键，未知返回空串。
 */
export function iconKey( name, mime ) {
	const byExt = BY_EXT[ extension( name ) ];

	if ( byExt ) {
		return byExt;
	}

	return BY_MIME[ String( mime || '' ).toLowerCase() ] || '';
}

/**
 * 图标 URL。
 *
 * @param {Object} icons fileIcons 映射。
 * @param {string} name 文件名。
 * @param {string} mime MIME。
 * @return {string} URL，没有返回空串。
 */
export function iconUrl( icons, name, mime ) {
	const key = iconKey( name, mime );

	return ( key && icons && icons[ key ] ) || '';
}
