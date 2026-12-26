/**
 * Bootstrap, REST access and the canvas variables for the system island.
 *
 * The server prints the first payload inline (see includes/views/system-settings.php),
 * so the island renders with the real values on its first tick and the network
 * is only used for saving. That keeps the page useful even when the REST route
 * is briefly unavailable.
 */

import {
	contractError,
	createDiagnosticError,
	httpError,
	logError,
	readJsonResponse,
	safeEndpoint,
} from '../shared/diagnostics.js';

/*
 * 必须与 Appearance::DEFAULTS 和 tokens.css 逐项相等：applyCanvas() 用
 * 「等于默认值就 removeProperty」把令牌留在原位，一旦这里漂移，保存某个值之后
 * 当场不会生效（2026-12-10：令牌 22px、这里写 18，圆角 18 被当成默认删掉）。
 * tests/Admin/AppearanceTokenTest.php 会同时核对这一份。
 */
export const DEFAULTS = {
	page_width: 1480,
	border_width: 1,
	radius: 22,
	shadow: 'default',
	gapX: 20,
	gapY: 20,
};

/**
 * Validate the page contract before any hook or child component reads it.
 *
 * @param {Object} boot Page payload.
 * @return {Object} The same payload.
 */
export function assertSystemBoot( boot ) {
	if ( ! boot || 'object' !== typeof boot ) {
		throw contractError( 'system-settings/bootstrap', 'boot' );
	}

	if ( ! Array.isArray( boot.cards ) ) {
		throw contractError( 'system-settings/bootstrap', 'cards' );
	}

	const cards = Object.fromEntries( boot.cards.map( ( card ) => [ card && card.id, card ] ) );

	if ( ! cards.environment || 'object' !== typeof cards.environment ) {
		throw contractError( 'system-settings/bootstrap', 'cards.environment' );
	}

	if ( ! cards.layout || ! Array.isArray( cards.layout.fields ) ) {
		throw contractError( 'system-settings/bootstrap', 'cards.layout.fields' );
	}

	if ( ! boot.data || ! Array.isArray( boot.data.kpis ) || ! boot.data.score ) {
		throw contractError( 'system-settings/bootstrap', 'data.score|data.kpis' );
	}

	if ( ! boot.strings || 'object' !== typeof boot.strings ) {
		throw contractError( 'system-settings/bootstrap', 'strings' );
	}

	if ( ! boot.rest || ! boot.rest.url || ! boot.rest.nonce ) {
		throw contractError( 'system-settings/bootstrap', 'rest.url|rest.nonce' );
	}

	return boot;
}

/**
 * Parse one integer field without accepting values that `Number()` silently
 * coerces to zero (null, false, arrays and empty strings).
 *
 * @param {*}      value Candidate value.
 * @param {string} path  Payload path for diagnostics.
 * @param {Object} field Optional field descriptor carrying min / max.
 * @return {number} Validated integer.
 */
function integerValue( value, path, field = {} ) {
	const type = typeof value;
	const text = 'string' === type ? value.trim() : '';

	if ( 'number' !== type && ( 'string' !== type || ! /^-?\d+$/.test( text ) ) ) {
		throw contractError( 'system-settings/layout', path, { type } );
	}

	const number = Number( value );

	if ( ! Number.isInteger( number ) ) {
		throw contractError( 'system-settings/layout', path, { type } );
	}

	if ( undefined !== field.min && number < Number( field.min ) ) {
		throw contractError( 'system-settings/layout', path, { min: field.min } );
	}

	if ( undefined !== field.max && number > Number( field.max ) ) {
		throw contractError( 'system-settings/layout', path, { max: field.max } );
	}

	return number;
}


/**
 * Flatten the layout fields into the shape the REST route and the canvas take.
 *
 * @param {Array<object>} fields Field descriptors.
 * @return {object} Draft values keyed by field key.
 */
export function draftFromFields( fields ) {
	if ( ! Array.isArray( fields ) ) {
		throw contractError( 'system-settings/layout', 'cards.layout.fields' );
	}

	const draft = {};

	fields.forEach( ( field, index ) => {
		if ( ! field || 'string' !== typeof field.key || '' === field.key ) {
			throw contractError( 'system-settings/layout', `cards.layout.fields[${ index }].key` );
		}

		if ( undefined === field.value || null === field.value || 'object' === typeof field.value ) {
			throw contractError( 'system-settings/layout', `cards.layout.fields[${ index }].value`, {
				key: field.key,
			} );
		}

		if ( 'number' === field.type ) {
			integerValue( field.value, `cards.layout.fields[${ index }].value`, field );
		}

		draft[ field.key ] = String( field.value );
	} );

	return draft;
}

/**
 * Normalise the layout half of a REST response.
 *
 * @param {object} layout Server values.
 * @param {Array}  fields Layout field descriptors carrying the server ranges.
 * @return {object} Draft values.
 */
export function normalizeLayout( layout, fields = [] ) {
	if ( ! layout || 'object' !== typeof layout ) {
		throw contractError( 'system-settings/layout-response', 'layout' );
	}

	const gaps = layout.gaps;
	const appearance = layout.appearance;

	if ( ! gaps || 'object' !== typeof gaps ) {
		throw contractError( 'system-settings/layout-response', 'layout.gaps' );
	}

	if ( ! appearance || 'object' !== typeof appearance ) {
		throw contractError( 'system-settings/layout-response', 'layout.appearance' );
	}

	const numeric = {
		gapX: [ gaps, 'layout.gaps.gapX' ],
		gapY: [ gaps, 'layout.gaps.gapY' ],
		page_width: [ appearance, 'layout.appearance.page_width' ],
		border_width: [ appearance, 'layout.appearance.border_width' ],
		radius: [ appearance, 'layout.appearance.radius' ],
	};
	const values = {};
	const descriptors = Object.fromEntries(
		fields.map( ( field ) => [ field.key, field ] )
	);

	for ( const [ key, [ owner, path ] ] of Object.entries( numeric ) ) {
		values[ key ] = String( integerValue( owner[ key ], path, descriptors[ key ] || {} ) );
	}

	if ( ! [ 'default', 'none', 'soft', 'strong' ].includes( appearance.shadow ) ) {
		throw contractError( 'system-settings/layout-response', 'layout.appearance.shadow' );
	}

	return {
		...values,
		shadow: String( appearance.shadow ),
	};
}

/**
 * Write the canvas variables the same way Appearance::inline_style() does:
 * a value equal to the stylesheet default is removed, so the tokens stay in
 * charge instead of being pinned to a redundant inline declaration.
 *
 * @param {object} state Layout values.
 */
export function applyCanvas( state ) {
	const root = document.querySelector( '.sakura-admin' );

	if ( ! root ) {
		logError(
			'system-settings/canvas',
			createDiagnosticError( 'the .sakura-admin root is missing', {
				name: 'SakuraContractError',
				code: 'missing_root',
			} )
		);

		return;
	}

	const set = ( name, value ) => {
		if ( null === value || '' === value ) {
			root.style.removeProperty( name );
		} else {
			root.style.setProperty( name, value );
		}
	};

	/*
	 * 缺键就跳过，绝不写 `${ undefined }px`。
	 * 自定义属性接受任意 token，`--g-radius-card: undefinedpx` 是「合法」的，
	 * 但 `border-radius: var(--g-radius-card)` 在计算值阶段失效并回落到 0 ——
	 * 2026-12-10 的事故：概览页没有 layout 卡片（A 阶段拆页后），状态是空对象，
	 * 这里把五个变量全写成 undefinedpx，整站圆角/间隔/页宽当场归零，而且这个
	 * 行内样式会跟着 SPA 一路带下去，看起来就是「设置对全页面失效」。
	 */
	const px = ( value ) => {
		if ( undefined === value || null === value || '' === value ) {
			return undefined;
		}

		const n = Number( value );

		return Number.isFinite( n ) ? `${ n }px` : undefined;
	};

	const setPx = ( name, value, fallback ) => {
		const out = px( value );

		if ( undefined === out ) {
			if ( undefined !== value && null !== value && '' !== value ) {
				logError(
					'system-settings/canvas',
					createDiagnosticError( `invalid numeric canvas value for ${ name }`, {
						name: 'SakuraContractError',
						code: 'invalid_canvas_value',
						details: { property: name, value: String( value ) },
					} )
				);
			}

			return;
		}

		set( name, String( out ) === String( fallback ) ? null : out );
	};

	setPx( '--g-grid-gap-x', state.gapX, `${ DEFAULTS.gapX }px` );
	setPx( '--g-grid-gap-y', state.gapY, `${ DEFAULTS.gapY }px` );
	setPx( '--g-page-max', state.page_width, `${ DEFAULTS.page_width }px` );
	setPx( '--g-card-border-width', state.border_width, `${ DEFAULTS.border_width }px` );
	setPx( '--g-radius-card', state.radius, `${ DEFAULTS.radius }px` );

	if ( undefined === state.shadow ) {
		logError(
			'system-settings/canvas',
			createDiagnosticError( 'the canvas shadow value is missing', {
				name: 'SakuraContractError',
				code: 'missing_canvas_value',
				details: { property: '--g-shadow-card' },
			} )
		);

		return;
	}

	const shadow = {
		none: 'none',
		soft: 'var(--g-shadow-soft)',
		strong: 'var(--g-shadow-pop)',
	}[ state.shadow ];

	set( '--g-shadow-card', shadow || null );
}

/**
 * Save the layout through the REST route.
 *
 * @param {object} rest    { url, nonce } from the payload.
 * @param {object} draft   Draft values.
 * @return {Promise<object>} The parsed response.
 */
export async function saveLayout( rest, draft ) {
	let response;

	try {
		response = await fetch( rest.url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': rest.nonce,
				Accept: 'application/json',
			},
			body: JSON.stringify( {
				gapX: Number( draft.gapX ),
				gapY: Number( draft.gapY ),
				page_width: Number( draft.page_width ),
				border_width: Number( draft.border_width ),
				radius: Number( draft.radius ),
				shadow: String( draft.shadow ),
			} ),
		} );
	} catch ( error ) {
		throw createDiagnosticError(
			'[sakura-tools][system-settings/layout-save] request failed',
			{
				name: 'SakuraNetworkError',
				code: 'network_error',
				userMessage: '网络请求失败，服务器没有响应。',
				cause: error,
				details: {
					endpoint: safeEndpoint( rest && rest.url ),
				},
			}
		);
	}

	const payload = await readJsonResponse( response, 'system-settings/layout-save' );

	if ( ! response.ok ) {
		throw httpError( 'system-settings/layout-save', response, payload );
	}

	if ( ! payload || 'object' !== typeof payload ) {
		throw contractError( 'system-settings/layout-save', 'response', {
			endpoint: safeEndpoint( response.url ),
			status: response.status,
		} );
	}

	return payload;
}
