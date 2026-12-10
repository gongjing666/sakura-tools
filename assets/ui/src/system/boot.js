/**
 * Bootstrap, REST access and the canvas variables for the system island.
 *
 * The server prints the first payload inline (see includes/views/system-settings.php),
 * so the island renders with the real values on its first tick and the network
 * is only used for saving. That keeps the page useful even when the REST route
 * is briefly unavailable.
 */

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
 * Flatten the layout fields into the shape the REST route and the canvas take.
 *
 * @param {Array<object>} fields Field descriptors.
 * @return {object} Draft values keyed by field key.
 */
export function draftFromFields( fields ) {
	const draft = {};

	fields.forEach( ( field ) => {
		draft[ field.key ] = String( field.value );
	} );

	return draft;
}

/**
 * Normalise the layout half of a REST response.
 *
 * @param {object} layout Server values.
 * @return {object} Draft values.
 */
export function normalizeLayout( layout ) {
	const gaps = layout && layout.gaps ? layout.gaps : {};
	const appearance = layout && layout.appearance ? layout.appearance : {};

	return {
		gapX: String( gaps.gapX ?? 16 ),
		gapY: String( gaps.gapY ?? 18 ),
		page_width: String( appearance.page_width ?? DEFAULTS.page_width ),
		border_width: String( appearance.border_width ?? DEFAULTS.border_width ),
		radius: String( appearance.radius ?? DEFAULTS.radius ),
		shadow: String( appearance.shadow ?? DEFAULTS.shadow ),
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
		// fetch only rejects on a transport failure; its message ("Failed to fetch")
		// is developer text, so say what actually happened in the operator's language.
		throw new Error( '网络请求失败，服务器没有响应。' );
	}

	const payload = await response.json().catch( () => null );

	if ( ! response.ok || ! payload ) {
		const message = payload && payload.message ? String( payload.message ) : '';

		throw new Error( message || `服务器返回 ${ response.status }，请稍后重试。` );
	}

	return payload;
}
