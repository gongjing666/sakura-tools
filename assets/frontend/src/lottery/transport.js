/**
 * REST transport for the lottery page.
 *
 * Every request sends the wp_rest nonce; the caller handles the one allowed
 * 403 retry after refreshing /config. Errors carry code/status/message so the
 * UI can distinguish "please log in" from "activity closed" without parsing
 * prose.
 */

export async function request( url, options = {} ) {
	const {
		method = 'GET',
		body = null,
		nonce = '',
	} = options;

	const headers = { Accept: 'application/json' };

	if ( body ) {
		headers['Content-Type'] = 'application/json';
	}

	if ( nonce ) {
		headers['X-WP-Nonce'] = nonce;
	}

	let response;

	try {
		response = await fetch( url, {
			method,
			credentials: 'same-origin',
			headers,
			body: body ? JSON.stringify( body ) : undefined,
		} );
	} catch ( error ) {
		const failure = new Error( error && error.message ? error.message : 'network' );

		failure.code = 'network_error';
		failure.status = 0;

		throw failure;
	}

	let payload = null;

	try {
		payload = await response.json();
	} catch ( error ) {
		payload = null;
	}

	if ( ! response.ok || ! payload || payload.code ) {
		const failure = new Error( ( payload && payload.message ) || '' );

		failure.code = ( payload && payload.code ) || 'http_' + response.status;
		failure.status = response.status;
		failure.data = ( payload && payload.data ) || {};

		throw failure;
	}

	return payload;
}

export function isNonceFailure( error ) {
	return Boolean(
		error &&
			( 'rest_cookie_invalid_nonce' === error.code ||
				'rest_nonce_invalid' === error.code ) &&
			403 === error.status
	);
}

export function isLoginFailure( error ) {
	return Boolean(
		error &&
			401 === error.status &&
			( 'rest_not_logged_in' === error.code ||
				'login_required' === error.code )
	);
}
