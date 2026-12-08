/**
 * 文件柜数据适配器。
 *
 * 同一个 React 组件要在三个地方跑，而三处的 REST 契约并不一样：
 *   前台用户中心  → sufm/v1 用户路由（有配额、删除申请、容量）
 *   后台选图弹窗  → sakura-tools/v1/media/*（有云域名插入链接、站点域名缩略图、本地标记）
 *
 * 所以把传输层做成可注入的：组件只认识这里的方法名，不关心走哪个命名空间。
 * 不支持的能力返回 undefined，组件据此隐藏对应的 UI（配额、申请、容量）。
 *
 * @package Sakura_Image_Optimizer
 */

const FALLBACK_MESSAGE = '请求失败，请稍后重试。';

/**
 * 解析响应体，并保证失败时抛出「人能读」的错误。
 *
 * 旧脚本的坑：先 json() 再判 ok，PHP fatal 的 HTML 页会让 json() 自己炸成
 * `Unexpected token <` 直接怼到界面。这里统一兜底。
 *
 * @param {Response} response fetch 响应。
 * @return {Promise<Object>} 响应体。
 */
async function readBody( response ) {
	const text = await response.text();
	let payload = null;

	if ( '' !== text ) {
		try {
			payload = JSON.parse( text );
		} catch ( error ) {
			payload = null;
		}
	}

	if ( ! response.ok ) {
		const message = ( payload && payload.message ) || FALLBACK_MESSAGE;
		const failure = new Error( message );

		failure.payload = payload;
		failure.status = response.status;
		failure.code = ( payload && payload.code ) || '';

		throw failure;
	}

	if ( null === payload ) {
		throw new Error( FALLBACK_MESSAGE );
	}

	return payload;
}

/**
 * 造一个带 nonce 的 JSON 请求器。
 *
 * @param {Object} config         配置。
 * @param {string} config.restUrl REST 基址（末尾带斜杠）。
 * @param {string} config.nonce   wp_rest nonce。
 * @return {Function} ( path, { method, body } ) => Promise<Object>。
 */
function jsonClient( { restUrl, nonce } ) {
	return async ( path, options = {} ) => {
		const init = {
			method: options.method || 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': nonce },
		};

		if ( undefined !== options.body ) {
			init.headers['Content-Type'] = 'application/json';
			init.body = JSON.stringify( options.body );
		}

		const response = await fetch( restUrl + path, init );

		return readBody( response );
	};
}

/**
 * 查询串：undefined / 空串一律不写进 URL。
 *
 * @param {Object} params 参数表。
 * @return {string} 以 `?` 开头的查询串，或空串。
 */
function query( params, base = '' ) {
	const search = new URLSearchParams();

	Object.keys( params ).forEach( ( key ) => {
		const value = params[ key ];

		if ( undefined === value || null === value || '' === value ) {
			return;
		}

		search.set( key, String( value ) );
	} );

	const text = search.toString();

	if ( ! text ) {
		return '';
	}

	/* 纯静态 permalink 下基址本身带 ?rest_route=…，这里必须用 & 续接。 */
	return ( -1 === base.indexOf( '?' ) ? '?' : '&' ) + text;
}

/**
 * 幂等键：每次尝试都必须是新的，服务端对重复键返回 409。
 *
 * @return {string} 键。
 */
function newKey() {
	if ( 'undefined' !== typeof crypto && crypto.randomUUID ) {
		return crypto.randomUUID();
	}

	return 'u-' + Date.now() + '-' + Math.random().toString( 16 ).slice( 2 );
}

/**
 * XHR 上传：fetch 拿不到进度，这里只能用它。
 *
 * @param {Object} config      配置。
 * @param {string} config.url  上传端点。
 * @param {string} config.nonce wp_rest nonce。
	* @param {Object} args        请求参数。
	* @param {File}   args.file   文件。
	* @param {number} args.folderId 目标文件夹。
	* @param {Function} args.onProgress 上传字节进度回调 0..1。
	* @param {Function} args.onUploaded 请求体发完、等待服务端处理时回调。
	* @return {Promise<Object>} 响应体。
	*/
function xhrUpload( { url, nonce }, { file, folderId, onProgress, onUploaded } ) {
	return new Promise( ( resolve, reject ) => {
		const form = new FormData();

		form.append( 'file', file );
		form.append( 'folder_id', String( folderId || 0 ) );
		form.append( 'idempotency_key', newKey() );

		const request = new XMLHttpRequest();

		request.open( 'POST', url, true );
		request.setRequestHeader( 'X-WP-Nonce', nonce );
		request.upload.addEventListener( 'progress', ( event ) => {
			if ( event.lengthComputable && 'function' === typeof onProgress ) {
				onProgress( event.loaded / event.total );
			}
		} );
		request.upload.addEventListener( 'load', () => {
			if ( 'function' === typeof onUploaded ) {
				onUploaded();
			}
		} );
		request.addEventListener( 'load', () => {
			let payload = null;

			try {
				payload = JSON.parse( request.responseText );
			} catch ( error ) {
				payload = null;
			}

			if ( request.status >= 200 && request.status < 300 ) {
				resolve( payload || {} );

				return;
			}

			const failure = new Error( ( payload && payload.message ) || FALLBACK_MESSAGE );

			failure.payload = payload;
			failure.status = request.status;
			reject( failure );
		} );
		request.addEventListener( 'error', () => {
			const failure = new Error( '网络错误' );

			failure.code = 'network';
			failure.status = 0;
			reject( failure );
		} );
		request.addEventListener( 'abort', () => reject( new Error( '已取消' ) ) );
		request.send( form );
	} );
}

export { readBody, query, newKey, jsonClient, xhrUpload, FALLBACK_MESSAGE };
/**
 * 前台：sufm/v1 用户路由。
 *
 * @param {Object} config         配置。
 * @param {string} config.restUrl rest_url( 'sufm/v1/' )。
 * @param {string} config.nonce   wp_rest nonce。
 * @return {Object} 适配器。
 */
export function createSufmApi( { restUrl, nonce } ) {
	const call = jsonClient( { restUrl, nonce } );

	return {
		paging: 'cursor',

		summary() {
			return call( 'summary' );
		},

		items( { folderId = 0, type = 'all', search = '', cursor = 0, perPage = 40 } = {} ) {
			return call( 'items' + query( {
				folder_id: folderId,
				type: 'all' === type ? '' : type,
				search,
				per_page: perPage,
				cursor: cursor || '',
			}, restUrl ) );
		},

		folders() {
			return call( 'folders' );
		},

		createFolder( { name, parentId = 0 } ) {
			return call( 'folders', { method: 'POST', body: { name, parent_id: parentId } } );
		},

		renameFile( id, name ) {
			return call( 'files/' + id, { method: 'PATCH', body: { name } } );
		},

		moveFile( id, folderId ) {
			return call( 'files/' + id, { method: 'PATCH', body: { folder_id: folderId } } );
		},

		moveFiles( ids, folderId ) {
			return call( 'batch', { method: 'POST', body: { action: 'move', items: ids.map( ( id ) => ( { id } ) ), folder_id: folderId } } );
		},

		renameFolder( id, name ) {
			return call( 'folders/' + id, { method: 'PATCH', body: { name } } );
		},

		moveFolder( id, parentId ) {
			return call( 'folders/' + id, { method: 'PATCH', body: { parent_id: parentId } } );
		},

		upload( { file, folderId, onProgress, onUploaded } ) {
			return xhrUpload( { url: restUrl + 'uploads', nonce }, { file, folderId, onProgress, onUploaded } );
		},

		deleteRequests( { page = 1, perPage = 20 } = {} ) {
			return call( 'delete-requests' + query( { page, per_page: perPage }, restUrl ) );
		},

		submitDeleteRequest( payload ) {
			return call( 'delete-requests', { method: 'POST', body: payload } );
		},

		withdrawRequest( id ) {
			return call( 'delete-requests/' + id + '/withdraw', { method: 'POST', body: {} } );
		},

		capacity() {
			return call( 'capacity' );
		},
	};
}

/**
 * 后台选图：sakura-tools/v1/media/* + 复用 sufm 的写接口。
 *
 * 端点表来自 Media_Picker::rest()：它给的是绝对 URL，所以这里直接按名字取。
 *
 * @param {Object} config       配置。
 * @param {Object} config.rest  端点表（folders/items/... 各含 url）。
	* @param {string} config.nonce wp_rest nonce。
	* @return {Object} 适配器。
	*/
export function createMediaApi( { rest, nonce } ) {
	const get = async ( endpoint ) => readBody( await fetch( endpoint, { credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } } ) );
	const send = async ( endpoint, method, body ) => readBody( await fetch( endpoint, {
		method,
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
		body: JSON.stringify( body || {} ),
	} ) );
	const url = ( key ) => ( rest[ key ] && rest[ key ].url ) || '';
	const ledger = new Map();
	let tree = null;
	let loading = null;

	/* 媒体接口给的是直接计数；柜体要 total（含后代），在这一层补。 */
	const decorate = ( nodes ) => ( Array.isArray( nodes ) ? nodes : [] ).map( ( node ) => {
		const children = decorate( node.children || [] );
		const count = Number( node.count ) || 0;

		return {
			...node,
			count,
			total: count + children.reduce( ( sum, child ) => sum + child.total, 0 ),
			bytes: Number( node.bytes ) || 0,
			locked: Boolean( node.locked ),
			children,
		};
	} );

	const loadTree = ( force = false ) => {
		if ( ! force && tree ) {
			return Promise.resolve( tree );
		}

		if ( ! force && loading ) {
			return loading;
		}

		loading = get( url( 'folders' ) ).then( ( payload ) => {
			tree = decorate( payload && payload.tree ? payload.tree : [] );

			return tree;
		} ).finally( () => {
			loading = null;
		} );

		return loading;
	};

	const invalidate = () => {
		tree = null;
		loading = null;
	};

	const find = ( nodes, id ) => {
		for ( const node of nodes ) {
			if ( Number( node.id ) === Number( id ) ) {
				return node;
			}

			const found = find( node.children || [], id );

			if ( found ) {
				return found;
			}
		}

		return null;
	};

	const path = ( nodes, id, trail = [] ) => {
		for ( const node of nodes ) {
			const next = trail.concat( [ { id: Number( node.id ), name: node.name } ] );

			if ( Number( node.id ) === Number( id ) ) {
				return next;
			}

			const found = path( node.children || [], id, next );

			if ( found.length ) {
				return found;
			}
		}

		return [];
	};

	const mapItem = ( item ) => {
		const id = Number( item.id );
		const file = Number( item.file );

		if ( id ) {
			ledger.set( id, file );
		}

		return {
			id,
			file,
			/* 图标按扩展名匹配；附件标题常常没有扩展名，必须用原始文件名。 */
			name: item.filename || item.title || '',
			bytes: Number( item.size ) || 0,
			mime: item.mime || '',
			url: item.insert || '',
			insert: item.insert || '',
			thumb: item.thumb || '',
			kind: item.kind || '',
			local: Boolean( item.local ),
			folder_id: Number( item.folder ) || 0,
			folder: '',
			created_at: '',
			locked: false,
		};
	};

	const ledgerId = ( id ) => ledger.get( Number( id ) ) || Number( id );
	const typeFor = ( type ) => ( [ 'image', 'video', 'audio', 'document', 'archive' ].includes( type ) ? type : '' );

	return {
		paging: 'page',

		items( { folderId = 0, type = 'all', search = '', cursor = 0, perPage = 40 } = {} ) {
			const page = Math.max( 1, Number( cursor ) || 1 );
			const scope = '' !== search || 'all' !== type;

			return Promise.all( [
				get( url( 'items' ) + query( {
					folder_id: folderId,
					search,
					type: typeFor( type ),
					page,
					per_page: perPage,
				}, url( 'items' ) ) ),
				loadTree().catch( () => [] ),
			] ).then( ( [ payload, nodes ] ) => {
				const pages = Math.max( 1, Number( payload.pages ) || 1 );
				const folder = Number( folderId ) || 0;
				const current = folder > 0 ? find( nodes, folder ) : null;
				const folders = scope ? [] : ( folder > 0 ? ( current && current.children ) || [] : nodes );

				return {
					files: ( payload.items || [] ).map( mapItem ),
					folders,
					breadcrumb: scope || folder <= 0 ? [] : path( nodes, folder ),
					scope: scope ? 'all' : 'folder',
					total: Number( payload.total ) || 0,
					next: page < pages ? page + 1 : 0,
					page,
					pages,
					quota: null,
				};
			} );
		},

		summary() {
			return get( url( 'summary' ) );
		},

		capacity() {
			return get( url( 'capacity' ) );
		},

		folders() {
			return loadTree( true ).then( ( nodes ) => ( { tree: nodes } ) );
		},

		createFolder( { name, parentId = 0 } ) {
			return send( url( 'foldersCreate' ), 'POST', { name, parent_id: parentId } ).then( ( result ) => {
				invalidate();

				return result;
			} );
		},

		renameFile( id, name ) {
			return send( url( 'filePatch' ).replace( '{id}', String( ledgerId( id ) ) ), 'PATCH', { name } ).then( ( result ) => {
				invalidate();

				return result;
			} );
		},

		moveFiles( ids, folderId ) {
			return send( url( 'batch' ), 'POST', { action: 'move', items: ids.map( ( id ) => ( { id: ledgerId( id ) } ) ), folder_id: folderId } ).then( ( result ) => {
				invalidate();

				return result;
			} );
		},

		renameFolder( id, name ) {
			return send( url( 'folderPatch' ).replace( '{id}', String( id ) ), 'PATCH', { name } ).then( ( result ) => {
				invalidate();

				return result;
			} );
		},

		moveFolder( id, parentId ) {
			return send( url( 'folderPatch' ).replace( '{id}', String( id ) ), 'PATCH', { parent_id: parentId } ).then( ( result ) => {
				invalidate();

				return result;
			} );
		},

		upload( { file, folderId, onProgress, onUploaded } ) {
			return xhrUpload( { url: url( 'upload' ), nonce }, { file, folderId, onProgress, onUploaded } ).then( ( result ) => {
				invalidate();

				return result;
			} );
		},

		deleteFiles( attachments, folders = [] ) {
			const items = ( attachments || [] ).map( ( id ) => ( { type: 'file', id } ) ).concat( ( folders || [] ).map( ( id ) => ( { type: 'folder', id } ) ) );

			return send( url( 'delete' ), 'POST', { items } ).then( ( result ) => {
				invalidate();

				return result;
			} );
		},
	};
}
