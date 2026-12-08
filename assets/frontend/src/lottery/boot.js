/**
 * Read the server-rendered bootstrap.
 *
 * The shell prints one JSON script tag; the island never reads PHP-rendered
 * business markup, so the first paint and GET /lottery/page share one shape.
 */

export function readBootstrap() {
	const node = document.getElementById( 'sakura-lottery-bootstrap' );

	if ( ! node ) {
		return null;
	}

	try {
		const data = JSON.parse( node.textContent || '' );

		return data && 'object' === typeof data ? data : null;
	} catch ( error ) {
		return null;
	}
}

export function isUsable( data ) {
	return Boolean(
		data &&
			data.rest &&
			data.rest.draw &&
			data.rest.claim &&
			data.strings &&
			data.prizes &&
			Array.isArray( data.games ) &&
			data.settings &&
			data.settings.animation
	);
}
