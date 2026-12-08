/**
 * The one fetch wrapper for every lottery admin page.
 *
 * Returns a result object instead of throwing, because every caller has to show
 * a Chinese message from the payload and none of them wants a try/catch around
 * each button. The REST response shape is always { data, notice?, head? }.
 */

export async function request( url, nonce, method = 'GET', body ) {
	const options = {
		method,
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': nonce },
	};

	if ( 'GET' !== method && body !== undefined ) {
		options.headers['Content-Type'] = 'application/json';
		options.body = JSON.stringify( body );
	}

	let response;

	try {
		response = await fetch( url, options );
	} catch ( error ) {
		return { ok: false, status: 0, payload: null, network: true };
	}

	let payload = null;

	try {
		payload = await response.json();
	} catch ( error ) {
		payload = null;
	}

	return { ok: response.ok, status: response.status, payload, network: false };
}

/**
 * Chinese error copy: server message first, then the two fixed sentences.
 *
 * @param {Object} result  Result from request().
 * @param {string} strings Page strings.
 * @return {string} Message.
 */
export function errorMessage( result, strings ) {
	if ( result && result.payload && typeof result.payload.message === 'string' && result.payload.message ) {
		return result.payload.message;
	}

	if ( result && result.network ) {
		return strings.networkFailed || '网络请求失败，服务器没有响应。';
	}

	if ( result && result.status ) {
		return ( strings.serverFailed || '服务器返回 %d，请稍后重试。' ).replace( '%d', String( result.status ) );
	}

	return strings.failed || '操作失败，请稍后重试。';
}

/**
 * Prompt payload from strings: every dialog needs the same four pieces.
 *
 * @param {Object} strings Page strings.
 * @param {string} tone    ok|warn|bad|info|neutral.
 * @param {string} title   Title.
 * @param {string} message Message.
 * @return {Object} Prompt props.
 */
export function promptFor( strings, tone, title, message ) {
	return {
		tone,
		kicker: strings.kicker || '',
		title,
		message,
		button: strings.button,
		closeLabel: strings.closeLabel,
		closeIcon: strings.closeIcon,
		mascot: strings.mascot,
	};
}
