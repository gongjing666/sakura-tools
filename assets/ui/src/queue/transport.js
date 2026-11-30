/**
 * JSON transport for the delete-queue island.
 *
 * Snapshot reads and row actions both come back in the shape the server
 * snapshot uses, so a response can be merged into state without a second
 * request. Failure copy comes from the payload so the client carries no
 * sentences of its own.
 */

/**
 * Decode one response, turning a transport error into Error(message).
 *
 * @param {Response} response Fetch response.
 * @param {Object}   strings  Payload strings, for the generic failure line.
 * @return {Promise<Object>} Decoded body.
 */
async function decode( response, strings ) {
	let payload = null;

	try {
		payload = await response.json();
	} catch ( error ) {
		payload = null;
	}

	if ( ! response.ok ) {
		const message = payload && payload.message ? String( payload.message ) : ( strings.failed || '' );

		throw new Error( message );
	}

	return payload || {};
}

/**
 * Fetch one live snapshot.
 *
 * @param {Object}   rest    Payload rest block.
 * @param {Object}   params  state / page / per_page.
 * @param {Object}   strings Payload strings.
 * @param {AbortSignal} signal Abort signal.
 * @return {Promise<Object>} Snapshot.
 */
export async function fetchSnapshot( rest, params, strings, signal ) {
	const query = new URLSearchParams();

	// Upload pager state travels with the delete poll so one request refreshes
	// both blocks; the server only wraps the response when these are present.
	if ( params.upage ) {
		query.set( 'upage', String( params.upage ) );
	}

	if ( params.uper_page ) {
		query.set( 'uper_page', String( params.uper_page ) );
	}

	if ( params.uresult ) {
		query.set( 'uresult', String( params.uresult ) );
	}

	if ( params.uq ) {
		query.set( 'uq', String( params.uq ) );
	}

	if ( params.utype ) {
		query.set( 'utype', String( params.utype ) );
	}

	if ( params.udays ) {
		query.set( 'udays', String( params.udays ) );
	}

	if ( params.usort ) {
		query.set( 'usort', String( params.usort ) );
		query.set( 'udir', String( params.udir || 'desc' ) );
	}

	query.set( 'state', params.state || 'all' );
	query.set( 'page', String( params.page || 1 ) );
	query.set( 'per_page', String( params.per_page || 25 ) );

	if ( params.sort ) {
		query.set( 'sort', String( params.sort ) );
	}

	if ( params.dir ) {
		query.set( 'dir', String( params.dir ) );
	}

	const response = await fetch( rest.url + '?' + query.toString(), {
		method: 'GET',
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': rest.nonce },
		signal,
	} );

	return decode( response, strings );
}

/**
 * POST one row action.
 *
 * @param {Object}   rest    Payload rest block.
 * @param {string}   action  retry | drop | dispatch.
 * @param {Object}   body    Body.
 * @param {Object}   strings Payload strings.
 * @param {AbortSignal} signal Abort signal.
 * @return {Promise<Object>} Decoded answer.
 */
export async function postAction( rest, action, body, strings, signal ) {
	const response = await fetch( rest.url + '/' + action, {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			'Content-Type': 'application/json',
			'X-WP-Nonce': rest.nonce,
		},
		body: JSON.stringify( body || {} ),
		signal,
	} );

	return decode( response, strings );
}

/**
 * Release one held reservation.
 *
 * Only the exact (resource, token) pair the page displayed is sent; there is
 * no bulk release, because a reservation has no TTL and HEAD is not proof
 * that a sent request stopped.
 *
 * @param {Object} rest    Payload rest block.
 * @param {string} resource Resource hash.
 * @param {string} token   Reservation token.
 * @param {Object} strings Payload strings.
 * @return {Promise<Object>} Decoded answer.
 */
export async function postRelease( rest, resource, token, strings ) {
	const response = await fetch( rest.url + '/release', {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			'Content-Type': 'application/json',
			'X-WP-Nonce': rest.nonce,
		},
		body: JSON.stringify( { resource, token } ),
	} );

	return decode( response, strings );
}

/**
 * Resend failed uploads through the sync retry route.
 *
 * Uploads and deletes are separate engines; this must not reuse the delete
 * retry path, which only rearranges sio_s3_deletes rows.
 *
 * @param {string} url    Absolute retry route from the payload.
 * @param {Array}  ids    Attachment ids.
 * @param {Object} strings Payload strings.
 * @param {string} nonce  REST nonce.
 * @return {Promise<Object>} Decoded answer.
 */
export async function postUploadRetry( url, ids, strings, nonce ) {

	if ( ! url ) {
		throw new Error( strings.failed || '请求失败，请稍后重试。' );
	}

	const response = await fetch( url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			'Content-Type': 'application/json',
			'X-WP-Nonce': nonce,
		},
		body: JSON.stringify( { attachment_id: ids[0] } ),
	} );

	return decode( response, strings );
}

/**
 * Export URL for the selected rows; an empty selection exports everything.
 *
 * @param {string} base Absolute URL from the payload.
 * @param {Array}  ids  Selected row ids.
 * @return {string} URL.
 */
export function exportHref( base, ids ) {
	if ( ! base || ! ids || ! ids.length ) {
		return base;
	}

	return base + '&ids=' + encodeURIComponent( ids.join( ',' ) );
}
