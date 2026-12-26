/**
 * Browser-side diagnostics shared by the shell, error boundaries and REST calls.
 *
 * User-facing copy stays short and Chinese; the console record keeps the
 * operation, safe request context, HTTP status / server reference and the
 * original error chain. Nonces, cookies, request bodies and response bodies are
 * deliberately never included.
 */

/** Maximum nested `cause` levels retained in one console record. */
const MAX_CAUSE_DEPTH = 4;

/**
 * Convert an unknown thrown value into a JSON-safe diagnostic object.
 *
 * @param {*}      error Thrown value.
 * @param {number} depth Current cause depth.
 * @return {Object} Safe diagnostic object.
 */
export function describeError( error, depth = 0 ) {
	if ( depth > MAX_CAUSE_DEPTH ) {
		return { truncated: true };
	}

	if ( error instanceof Error ) {
		const record = {
			name: error.name,
			message: error.message,
		};

		if ( error.stack ) {
			record.stack = error.stack;
		}

		for ( const key of [ 'code', 'status', 'reference', 'userMessage' ] ) {
			if ( undefined !== error[ key ] ) {
				record[ key ] = error[ key ];
			}
		}

		if ( undefined !== error.details ) {
			record.details = error.details;
		}

		if ( undefined !== error.cause ) {
			record.cause = describeError( error.cause, depth + 1 );
		}

		return record;
	}

	if ( null === error || undefined === error ) {
		return { value: String( error ) };
	}

	if ( 'object' === typeof error ) {
		/*
		 * A thrown plain object may be a response payload or request object.
		 * Keep its shape for diagnosis, never its values.
		 */
		return {
			valueType: Object.prototype.toString.call( error ),
			keys: Object.keys( error ).slice( 0, 20 ),
		};
	}

	return { value: String( error ) };
}

/**
 * Build an Error that keeps machine-readable diagnostics and optional UI copy.
 *
 * @param {string} message Developer-facing message.
 * @param {Object} options Error options.
 * @return {Error} Structured error.
 */
export function createDiagnosticError( message, options = {} ) {
	const error = new Error( message, options.cause ? { cause: options.cause } : undefined );

	error.name = options.name || 'SakuraDiagnosticError';

	for ( const key of [ 'code', 'status', 'reference', 'userMessage', 'details' ] ) {
		if ( undefined !== options[ key ] ) {
			error[ key ] = options[ key ];
		}
	}

	return error;
}

/**
 * Throw a payload-contract error naming the exact missing path.
 *
 * @param {string} context Operation context.
 * @param {string} path    Missing or invalid payload path.
 * @param {Object} details Additional safe context.
 * @return {Error} Structured contract error.
 */
export function contractError( context, path, details = {} ) {
	return createDiagnosticError(
		`[sakura-tools][${ context }] invalid payload path: ${ path }`,
		{
			name: 'SakuraContractError',
			code: 'invalid_payload',
			details: { path, ...details },
		}
	);
}

/**
 * Current admin page id printed on the plugin root.
 *
 * @return {string} Page id or an empty string.
 */
export function currentPage() {
	return document.querySelector( '.sakura-admin' )?.getAttribute( 'data-sakura-page' ) || '';
}

/**
 * Keep only the endpoint shape needed for diagnostics.
 *
 * @param {string} value Absolute or relative endpoint.
 * @return {string} Path plus the plain-permalink `rest_route` value.
 */
export function safeEndpoint( value ) {
	try {
		const url = new URL( String( value || '' ), window.location.href );
		const route = url.searchParams.get( 'rest_route' );

		return route ? `${ url.pathname }?rest_route=${ route }` : url.pathname;
	} catch ( error ) {
		return '';
	}
}

/**
 * Write one structured console record.
 *
 * @param {string} context Stable operation id.
 * @param {*}      error   Thrown value.
 * @param {Object} details Safe diagnostic context.
 * @return {void}
 */
export function logError( context, error, details = {} ) {
	window.console.error( `[sakura-tools][${ context }]`, {
		page: currentPage(),
		...details,
		error: describeError( error ),
	} );
}

/**
 * Read a JSON response without swallowing parse failures.
 *
 * @param {Response} response Fetch response.
 * @param {string}   context  Operation context.
 * @return {Promise<Object|null>} Parsed payload, or null for an empty body.
 */
export async function readJsonResponse( response, context ) {
	let text;

	try {
		text = await response.text();
	} catch ( cause ) {
		throw createDiagnosticError(
			`[sakura-tools][${ context }] response body could not be read`,
			{
				name: 'SakuraResponseReadError',
				code: 'response_read_failed',
				status: response.status,
				userMessage: '网络请求失败，服务器响应不完整。',
				cause,
				details: {
					endpoint: safeEndpoint( response.url ),
					status: response.status,
					statusText: response.statusText,
				},
			}
		);
	}

	if ( '' === text ) {
		return null;
	}

	try {
		return JSON.parse( text );
	} catch ( cause ) {
		throw createDiagnosticError(
			`[sakura-tools][${ context }] response body is not valid JSON`,
			{
				name: 'SakuraResponseParseError',
				code: 'invalid_json',
				status: response.status,
				userMessage: '服务器返回了无法解析的数据，请稍后重试。',
				cause,
				details: {
					endpoint: safeEndpoint( response.url ),
					status: response.status,
					statusText: response.statusText,
					contentType: response.headers.get( 'content-type' ) || '',
					bodyLength: text.length,
				},
			}
		);
	}
}

/**
 * Build an HTTP error that keeps status, WordPress code and server reference.
 *
 * @param {string}   responseContext Operation context.
 * @param {Response} response        Fetch response.
 * @param {Object}   payload         Parsed error payload.
 * @return {Error} Structured HTTP error.
 */
export function httpError( responseContext, response, payload ) {
	const message = payload && payload.message ? String( payload.message ) : '';
	const data = payload && payload.data && 'object' === typeof payload.data ? payload.data : {};

	return createDiagnosticError(
		`[sakura-tools][${ responseContext }] HTTP ${ response.status } ${ response.statusText }`.trim(),
		{
			name: 'SakuraHttpError',
			code: payload && payload.code ? String( payload.code ) : 'http_error',
			status: response.status,
			reference: data.reference || data.request_id || undefined,
			userMessage: message || `服务器返回 ${ response.status }，请稍后重试。`,
			details: {
				endpoint: safeEndpoint( response.url ),
				status: response.status,
				statusText: response.statusText,
				code: payload && payload.code ? String( payload.code ) : '',
				reference: data.reference || data.request_id || '',
			},
		}
	);
}
