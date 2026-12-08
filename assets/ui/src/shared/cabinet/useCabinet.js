/**
 * 文件柜状态机。
 *
 * 组件只负责画，这里负责：当前目录、类型页签、搜索、分页、选择、配额、上传队列，
 * 以及所有写操作（上传/改名/移动/删除）之后的重新拉取。
 *
 * 传输细节全在 Api 适配器里，这里只认方法名。
 *
 * @package Sakura_Image_Optimizer
 */

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';

/* summary 返回 { total }，items 返回 { quota }；两个请求谁后到谁覆盖，
 * Shell 只读 total，所以这里统一成 total，避免存储卡停在加载态。 */
function selectionKey( kind, id ) {
	return kind + ':' + id;
}

function normalizeQuota( raw ) {
	if ( ! raw ) {
		return null;
	}

	if ( 'undefined' !== typeof raw.total || 'undefined' === typeof raw.quota ) {
		return raw;
	}

	return { ...raw, total: raw.quota };
}

/**
 * 默认视图：≥1200px 用桌面工作区，否则列表。
 *
 * @param {string|undefined} initial 外部指定值。
 * @return {string} desk | list | grid。
 */
function defaultView( initial ) {
	if ( initial ) {
		return initial;
	}

	/* 宽屏默认卡片，手机默认列表。 */
	if ( 'undefined' !== typeof window && window.matchMedia && window.matchMedia( '(min-width: 1200px)' ).matches ) {
		return 'grid';
	}

	return 'list';
}

/**
 * 上传前的客户端预检。
 *
 * 服务端仍会再校验一次；这里只避免把明显不合法的文件排进队列、再等一次网络往返。
 *
 * @param {File}   file      文件。
 * @param {Object} policy    服务端策略。
 * @param {number|null} left 本批剩余可用字节。
 * @param {Object} strings   文案。
 * @return {string} 错误文案，空串表示通过。
 */
function precheck( file, policy, left, strings ) {
	const size = Number( file.size ) || 0;

	if ( size <= 0 ) {
		return strings.uploadPrecheckEmpty || '不能上传空文件';
	}

	const extensions = policy && Array.isArray( policy.extensions )
		? policy.extensions.map( ( ext ) => String( ext ).toLowerCase() )
		: [];
	const ext = String( file.name || '' ).split( '.' ).pop().toLowerCase();

	if ( extensions.length && ! extensions.includes( ext ) ) {
		return strings.uploadPrecheckType || '文件类型不支持';
	}

	const max = policy && policy.max_file_bytes ? Number( policy.max_file_bytes ) : 0;

	if ( max > 0 && size > max ) {
		return strings.uploadPrecheckSize || '超过单文件大小限制';
	}

	if ( null !== left && size > left ) {
		return strings.uploadPrecheckQuota || '剩余空间不足';
	}

	return '';
}

/**
 * @param {Object} api     适配器（createSufmApi / createMediaApi）。
 * @param {Object} options 选项。
 * @param {string} options.initialView 初始视图。
 * @param {number} options.perPage     每页数量。
 * @param {Object} options.strings     服务端文案。
 * @return {Object} state + actions。
 */
export default function useCabinet( api, { initialView, perPage = 40, strings = {}, policy: bootPolicy = null } = {} ) {
	const [ folder, setFolder ] = useState( 0 );
	const [ filter, setFilterState ] = useState( 'all' );
	const [ search, setSearchState ] = useState( '' );
	const [ searchInput, setSearchInput ] = useState( '' );
	const searchTimer = useRef( 0 );
	const [ view, setView ] = useState( () => defaultView( initialView ) );
	const [ files, setFiles ] = useState( [] );
	const [ folderRows, setFolderRows ] = useState( [] );
	const [ breadcrumb, setBreadcrumb ] = useState( [] );
	const [ scope, setScope ] = useState( 'folder' );
	const [ next, setNext ] = useState( 0 );
	const [ total, setTotal ] = useState( 0 );
	const [ quota, setQuota ] = useState( null );
	const [ counts, setCounts ] = useState( null );
	const [ policy, setPolicy ] = useState( bootPolicy || null );
	const [ tree, setTree ] = useState( [] );
	const [ queue, setQueue ] = useState( [] );
	const uploadTimers = useRef( new Map() );

	useEffect( () => () => {
		uploadTimers.current.forEach( ( timer ) => window.clearInterval( timer ) );
		uploadTimers.current.clear();
	}, [] );
	const [ capacity, setCapacity ] = useState( null );
	const [ capacityLoading, setCapacityLoading ] = useState( false );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );
	const [ selection, setSelection ] = useState( [] );
	const [ folderSelection, setFolderSelection ] = useState( [] );
	const [ reload, setReload ] = useState( 0 );
	const [ requests, setRequests ] = useState( { rows: [], total: 0, page: 0, loading: false } );
	const token = useRef( 0 );
	const summaryToken = useRef( 0 );
	const anchor = useRef( null );

	/* 文件夹与文件共用一条可见顺序：桌面列表/网格都是先文件夹后文件。 */
	const visibleEntries = useMemo( () => {
		const entries = [];

		folderRows.forEach( ( folder ) => {
			if ( ! folder.locked ) {
				entries.push( { kind: 'folder', id: folder.id } );
			}
		} );
		files.forEach( ( file ) => {
			if ( ! file.locked ) {
				entries.push( { kind: 'file', id: file.id } );
			}
		} );

		return entries;
	}, [ folderRows, files ] );

	/* 删除申请是另一条分页协议（page/per_page），单独拉。 */
	const loadRequests = useCallback( async ( page = 1 ) => {
		if ( ! api.deleteRequests ) {
			return;
		}

		setRequests( ( current ) => ( { ...current, loading: true } ) );

		try {
			const payload = await api.deleteRequests( { page, perPage: 20 } );
			const rows = ( payload && payload.rows ) || [];

			setRequests( ( current ) => ( {
				rows: 1 === page ? rows : current.rows.concat( rows ),
				total: ( payload && payload.total ) || 0,
				page,
				loading: false,
			} ) );
		} catch ( failure ) {
			setError( ( failure && failure.message ) || strings.loadFailed || '申请列表加载失败。' );
			setRequests( ( current ) => ( { ...current, loading: false } ) );
		}
	}, [ api, strings.loadFailed ] );

	const withdraw = useCallback( async ( id ) => {
		if ( ! api.withdrawRequest ) {
			return;
		}

		try {
			await api.withdrawRequest( id );
			setCounts( ( current ) => {
				if ( ! current ) {
					return current;
				}

				return { ...current, pending: Math.max( 0, ( Number( current.pending ) || 0 ) - 1 ) };
			} );
			setNotice( strings.withdrawDone || '已撤回申请。' );
			await loadRequests( 1 );
		} catch ( failure ) {
			setError( ( failure && failure.message ) || strings.actionFailed || '撤回失败。' );
		}
	}, [ api, loadRequests, strings.withdrawDone, strings.actionFailed ] );

	/* 配额、计数与策略都是账号级的，切换目录/筛选不会改变它们。列表响应自带一份
	 * 新的 quota，日常翻页直接用它；只有写操作后的 reload 才重新拉 summary。 */
	useEffect( () => {
		if ( ! api.summary ) {
			return undefined;
		}

		const mine = ++summaryToken.current;

		api.summary().then( ( payload ) => {
			if ( mine !== summaryToken.current || ! payload ) {
				return;
			}

			setQuota( normalizeQuota( payload.quota ) );
			setCounts( payload.counts || null );

			// The first-paint bootstrap already carries a policy; a failed summary
			// must not blank it out. Only a successful response replaces it.
			if ( payload.policy ) {
				setPolicy( payload.policy );
			}
		} ).catch( () => {
			/* 列表请求的错误已经会上报；这里只是账号级摘要，失败不重复弹。 */
		} );

		return () => {
			summaryToken.current++;
		};
	}, [ api, reload ] );

	/* 409 之后只刷新策略，不重载列表：弹窗保持打开，用户可以直接再提交。 */
	const refreshPolicy = useCallback( async () => {
		if ( ! api.summary ) {
			return null;
		}

		try {
			const payload = await api.summary();

			if ( payload && payload.policy ) {
				setPolicy( payload.policy );

				return payload.policy;
			}
		} catch ( failure ) {
			/* 保留当前策略；调用方负责提示。 */
		}

		return null;
	}, [ api ] );

	/* 第一页。token 防止旧请求盖掉新目录。 */
	useEffect( () => {
		const mine = ++token.current;

		setLoading( true );
		setError( '' );

		if ( 'requests' === filter ) {
			setLoading( false );
			setSelection( [] );
			setFolderSelection( [] );
			setFolderRows( [] );
			setFiles( [] );
			loadRequests( 1 );

			return;
		}

		api.items( { folderId: folder, type: filter, search, cursor: 0, perPage } )
			.then( ( list ) => {
				if ( mine !== token.current ) {
					return;
				}

				setFiles( ( list && list.files ) || [] );
				setFolderRows( ( list && list.folders ) || [] );
				setBreadcrumb( ( list && list.breadcrumb ) || [] );
				setScope( ( list && list.scope ) || 'folder' );
				setNext( ( list && list.next ) || 0 );
				setTotal( ( list && list.total ) || 0 );
				setSelection( [] );
				setFolderSelection( [] );
				anchor.current = null;

				if ( list && list.quota ) {
					setQuota( normalizeQuota( list.quota ) );
				}
			} )
			.catch( ( failure ) => {
				if ( mine === token.current ) {
					setError( ( failure && failure.message ) || strings.loadFailed || '加载失败。' );
					setFiles( [] );
					setFolderRows( [] );
				}
			} )
			.finally( () => {
				if ( mine === token.current ) {
					setLoading( false );
				}
			} );
	}, [ api, folder, filter, search, perPage, reload, loadRequests, strings.loadFailed ] );

	const refresh = useCallback( () => setReload( ( value ) => value + 1 ), [] );

	/* type 非空时服务端返回 scope=all 且忽略 folder_id，所以进目录要把页签复位。 */
	const enterFolder = useCallback( ( id ) => {
		setSearchState( '' );
		setSearchInput( '' );
		window.clearTimeout( searchTimer.current );
		setFilterState( 'all' );
		setFolder( Number( id ) || 0 );
	}, [] );

	const goRoot = useCallback( () => {
		setSearchState( '' );
		setSearchInput( '' );
		window.clearTimeout( searchTimer.current );
		setFilterState( 'all' );
		setFolder( 0 );
	}, [] );

	const setFilter = useCallback( ( value ) => {
		setSearchState( '' );
		setSearchInput( '' );
		window.clearTimeout( searchTimer.current );
		setFilterState( value );
	}, [] );

	/* 输入即时回显，生效值 320ms 防抖（旧实现同）。 */
	const setSearch = useCallback( ( value ) => {
		setSearchInput( value );

		if ( '' !== value ) {
			setFilterState( 'all' );
		}

		window.clearTimeout( searchTimer.current );
		searchTimer.current = window.setTimeout( () => setSearchState( value.trim() ), 320 );
	}, [] );

	/* keyset 追加：cursor 取上一页最后一个 id。 */
	const loadMore = useCallback( () => {
		if ( ! next ) {
			return Promise.resolve();
		}

		return api.items( { folderId: folder, type: filter, search, cursor: next, perPage } ).then( ( list ) => {
			setFiles( ( current ) => current.concat( ( list && list.files ) || [] ) );
			setNext( ( list && list.next ) || 0 );
		} ).catch( ( failure ) => setError( ( failure && failure.message ) || strings.loadFailed || '加载失败。' ) );
	}, [ api, folder, filter, search, next, perPage, strings.loadFailed ] );

	/* Windows 资源管理器模型：普通点击=单选，Ctrl/⌘=切换，Shift=从锚点连选，
	 * Ctrl+Shift=把区间并入当前选择。文件夹与文件共用 visibleEntries。 */
	const selectEntry = useCallback( ( kind, id, { shift = false, toggle = false } = {} ) => {
		const key = selectionKey( kind, id );
		const idx = visibleEntries.findIndex( ( entry ) => entry.kind === kind && entry.id === id );

		if ( idx < 0 ) {
			return;
		}

		const single = () => {
			setSelection( 'file' === kind ? [ id ] : [] );
			setFolderSelection( 'folder' === kind ? [ id ] : [] );
		};

		if ( shift ) {
			const from = anchor.current ? visibleEntries.findIndex( ( entry ) => selectionKey( entry.kind, entry.id ) === anchor.current ) : -1;

			if ( -1 === from ) {
				anchor.current = key;
				single();
				return;
			}

			const range = visibleEntries.slice( Math.min( from, idx ), Math.max( from, idx ) + 1 );
			const nextFiles = range.filter( ( entry ) => 'file' === entry.kind ).map( ( entry ) => entry.id );
			const nextFolders = range.filter( ( entry ) => 'folder' === entry.kind ).map( ( entry ) => entry.id );

			if ( toggle ) {
				setSelection( ( current ) => Array.from( new Set( current.concat( nextFiles ) ) ) );
				setFolderSelection( ( current ) => Array.from( new Set( current.concat( nextFolders ) ) ) );
			} else {
				setSelection( nextFiles );
				setFolderSelection( nextFolders );
			}

			return;
		}

		anchor.current = key;

		if ( toggle ) {
			if ( 'file' === kind ) {
				setSelection( ( current ) => current.includes( id ) ? current.filter( ( entry ) => entry !== id ) : current.concat( [ id ] ) );
			} else {
				setFolderSelection( ( current ) => current.includes( id ) ? current.filter( ( entry ) => entry !== id ) : current.concat( [ id ] ) );
			}

			return;
		}

		single();
	}, [ visibleEntries ] );

	const toggleSelect = useCallback( ( id, { shift = false, checked } = {} ) => {
		if ( shift ) {
			selectEntry( 'file', id, { shift: true, toggle: true } );
			return;
		}

		anchor.current = selectionKey( 'file', id );

		if ( false === checked ) {
			setSelection( ( current ) => current.filter( ( entry ) => entry !== id ) );
			return;
		}

		setSelection( ( current ) => current.includes( id ) ? current : current.concat( [ id ] ) );
	}, [ selectEntry ] );

	const selectOnly = useCallback( ( id ) => selectEntry( 'file', id ), [ selectEntry ] );
	const selectRange = useCallback( ( id ) => selectEntry( 'file', id, { shift: true } ), [ selectEntry ] );
	const selectFolderOnly = useCallback( ( id ) => selectEntry( 'folder', id ), [ selectEntry ] );
	const toggleFolder = useCallback( ( id ) => selectEntry( 'folder', id, { toggle: true } ), [ selectEntry ] );
	const selectAll = useCallback( () => {
		setSelection( visibleEntries.filter( ( entry ) => 'file' === entry.kind ).map( ( entry ) => entry.id ) );
		setFolderSelection( visibleEntries.filter( ( entry ) => 'folder' === entry.kind ).map( ( entry ) => entry.id ) );
		anchor.current = visibleEntries.length ? selectionKey( visibleEntries[0].kind, visibleEntries[0].id ) : null;
	}, [ visibleEntries ] );

	const clearSelection = useCallback( () => {
		setSelection( [] );
		setFolderSelection( [] );
		anchor.current = null;
	}, [] );

	/* 写操作统一收口：跑完刷新 + 提示，失败抛给调用方弹错误。 */
	const run = useCallback( async ( work, message ) => {
		try {
			const result = await work();

			setNotice( message );
			refresh();

			return result;
		} catch ( failure ) {
			setNotice( '' );
			setError( ( failure && failure.message ) || strings.actionFailed || '操作失败。' );
			throw failure;
		}
	}, [ refresh ] );

	const loadTree = useCallback( async () => {
		try {
			const payload = await api.folders();
			const nodes = ( payload && payload.tree ) || [];

			setTree( nodes );

			return nodes;
		} catch ( failure ) {
			setError( ( failure && failure.message ) || strings.loadFailed || '文件夹读取失败。' );

			return [];
		}
	}, [ api, strings.loadFailed ] );

	const openCapacity = useCallback( async () => {
		if ( ! api.capacity ) {
			return;
		}

		setCapacityLoading( true );

		try {
			setCapacity( await api.capacity() );
		} catch ( failure ) {
			setError( ( failure && failure.message ) || strings.loadFailed || '容量读取失败。' );
		} finally {
			setCapacityLoading( false );
		}
	}, [ api, strings.loadFailed ] );

	/* 上传：先本地预检，再逐条发送（与 WordPress 媒体库一致，不做并发）。
	 *
	 * 进度分三段：浏览器字节（2–55%）→ 请求体已发完、服务端写媒体库 / S3 回写（62–95%）
	 * → 响应返回（完成/警告）。只把 XHR 的 0..1 直接铺满会让 S3 回写阶段看起来停在 100%。 */
	const uploadFiles = useCallback( async ( fileList ) => {
		const list = Array.from( fileList || [] );

		if ( ! list.length ) {
			return;
		}

		if ( policy && Array.isArray( policy.extensions ) && ! policy.extensions.length ) {
			setNotice( strings.noTypesAllowed || '当前未开放任何文件类型' );

			return;
		}

		if ( quota && Number( quota.available ) <= 0 ) {
			setNotice( strings.spaceFull || strings.quotaExceeded || '空间已满，请申请管理员清理' );

			return;
		}

		const cloud         = policy && policy.cloud ? policy.cloud : {};
		const cloudEnabled  = Boolean( cloud.enabled );
		const cloudReady    = Boolean( cloud.active );
		const stamp         = Date.now();
		const queueRows     = [];
		const tasks         = [];
		let left            = quota && undefined !== quota.available ? Number( quota.available ) : null;

		list.forEach( ( file, index ) => {
			const key = 'u' + stamp + '-' + index;
			const problem = precheck( file, policy, left, strings );

			if ( problem ) {
				queueRows.push( { key, name: file.name, state: 'error', phase: 'error', progress: 0, detail: problem, error: problem } );

				return;
			}

			if ( null !== left ) {
				left -= Number( file.size ) || 0;
			}

			queueRows.push( { key, name: file.name, state: 'pending', phase: 'pending', progress: 0, detail: '' } );
			tasks.push( { key, file } );
		} );

		setQueue( ( current ) => current.concat( queueRows ) );

		if ( ! tasks.length ) {
			return;
		}

		const patch = ( key, changes ) => setQueue( ( current ) => current.map( ( row ) => ( row.key === key ? { ...row, ...changes } : row ) ) );
		const stopTimer = ( key ) => {
			const timer = uploadTimers.current.get( key );

			if ( timer ) {
				window.clearInterval( timer );
				uploadTimers.current.delete( key );
			}
		};
		let completed = 0;
		let warnings = 0;
		let failed = 0;
		let firstError = '';

		/* 一条一条传，和 WordPress 媒体库（Plupload）一致：
		 * 下一个文件必须等上一个结束，成功失败都继续。 */
		while ( tasks.length ) {
			const task = tasks.shift();
			let processing = false;

			const startProcessing = () => {
				if ( processing ) {
					return;
				}

				processing = true;
				stopTimer( task.key );

				const startedAt = Date.now();
				const slowAfter = cloudEnabled ? 16000 : 5000;
				const cap       = cloudEnabled ? ( cloudReady ? 94 : 90 ) : 96;
				const label     = cloudEnabled
					? ( cloudReady ? '正在写入云端' : '云端配置不完整，正在保存到本地' )
					: '正在写入媒体库';

				patch( task.key, { state: 'uploading', phase: 'process', progress: 62, detail: label } );

				const timer = window.setInterval( () => {
					const elapsed  = Date.now() - startedAt;
					const progress = Math.min( cap, Math.round( 62 + ( cap - 62 ) * ( 1 - Math.exp( -elapsed / ( cloudEnabled ? 12000 : 2200 ) ) ) ) );
					let detail = label;

					if ( elapsed > slowAfter ) {
						detail = cloudEnabled
							? ( cloudReady ? '云端回写较慢，仍在处理…' : '云端配置不完整，仍在保存本地…' )
							: '媒体库写入较慢，仍在处理…';
					}

					patch( task.key, { state: 'uploading', phase: 'process', progress, detail } );
				}, 300 );

				uploadTimers.current.set( task.key, timer );
			};

			patch( task.key, { state: 'uploading', phase: 'upload', progress: 2, detail: cloudEnabled ? '准备上传到服务器' : '准备上传' } );

			try {
				const result = await api.upload( {
					file: task.file,
					folderId: folder,
					onProgress: ( value ) => {
						const progress = Math.max( 2, Math.min( 55, Math.round( Number( value || 0 ) * 55 ) ) );

						patch( task.key, { state: 'uploading', phase: 'upload', progress, detail: cloudEnabled ? '正在上传到服务器' : '正在上传' } );
					},
					onUploaded: startProcessing,
				} );

				stopTimer( task.key );

				const uploaded = result && result.file ? result.file : result;
				const storage  = uploaded && uploaded.storage ? uploaded.storage : null;

				if ( storage && 'cloud' === storage.mode ) {
					if ( 'synced' === storage.status ) {
						completed++;
						patch( task.key, { state: 'done', phase: 'done', progress: 100, detail: storage.message || '已写入云端', error: '' } );
					} else if ( 'failed' === storage.status ) {
						warnings++;
						const reason = String( storage.message || '' ).trim();
						patch( task.key, {
							state: 'warning',
							phase: 'done',
							progress: 100,
							detail: '已保存到本地，云端回写失败' + ( reason ? '：' + reason.slice( 0, 80 ) : '' ),
							error: reason || '云端回写失败，文件已保留在本地。',
						} );
					} else {
						warnings++;
						patch( task.key, {
							state: 'warning',
							phase: 'done',
							progress: 100,
							detail: storage.message || '已保存到本地，等待云端同步',
							error: storage.message || '已保存到本地，云端状态未知。',
						} );
					}
				} else {
					completed++;
					patch( task.key, { state: 'done', phase: 'done', progress: 100, detail: storage && storage.message ? storage.message : '已保存到本地媒体库', error: '' } );
				}
			} catch ( failure ) {
				stopTimer( task.key );
				failed++;

				let message = ( failure && failure.message ) || strings.uploadFailed || '上传失败';

				if ( failure && ( 'network' === failure.code || 0 === failure.status ) ) {
					message = '网络中断，文件可能未上传完成，请检查网络后重试。';
				} else if ( failure && 413 === failure.status ) {
					/* Keep the server's specific reason (theme role limit, plugin max,
					 * PHP upload limit); only fall back when the body had no message. */
					message = ( failure.message || '' ).trim() || '文件超过服务器允许的上传大小。';
				} else if ( failure && failure.status >= 500 ) {
					message = '服务器处理失败，文件可能未保存，请稍后重试。';
				}

				if ( ! firstError ) {
					firstError = message;
				}

				patch( task.key, { state: 'error', phase: 'error', progress: 0, detail: message, error: message } );
			}
		}

		if ( warnings || failed ) {
			let summary = `${completed + warnings} 个文件已保存`;

			if ( warnings ) {
				summary += `，其中 ${warnings} 个云端回写失败或待确认，请检查存储配置或同步中心`;
			}

			if ( failed ) {
				const detail = firstError.replace( /[。.!！]+$/, '' );
				summary += `，${failed} 个上传失败` + ( detail ? `：${detail}` : '' );
			}

			setNotice( summary + '。' );
		} else {
			setNotice( ( strings.uploadAllDone || '%s 个文件上传完成' ).replace( '%s', String( completed ) ) );
		}

		refresh();
	}, [ api, folder, refresh, policy, quota, strings ] );

	const deleteSelection = useCallback( async ( reason = '' ) => {
		if ( ! selection.length && ! folderSelection.length ) {
			return;
		}

		if ( api.deleteFiles ) {
			await run( () => api.deleteFiles( selection, folderSelection ), strings.deleted || '已删除。' );

			return;
		}

		if ( ! policy || ! policy.notice_version ) {
			throw new Error( strings.policyStale || '页面数据已过期，请刷新后再试。' );
		}

		try {
			await run( () => api.submitDeleteRequest( {
				items: selection.map( ( id ) => ( { type: 'file', id } ) ).concat( folderSelection.map( ( id ) => ( { type: 'folder', id } ) ) ),
				reason,
				idempotency_key: 'r-' + Date.now() + '-' + Math.random().toString( 16 ).slice( 2 ),
				notice_version: policy.notice_version,
				confirmed: true,
			} ), strings.requestSubmitted || '已提交删除申请。' );
		} catch ( failure ) {
			if ( failure && ( 'sufm_notice_version' === failure.code || 'sufm_notice_version_missing' === failure.code ) ) {
				await refreshPolicy();
			}

			throw failure;
		}

		setSearchState( '' );
		setSearchInput( '' );
		setFilterState( 'requests' );
	}, [ api, selection, folderSelection, run, policy, refreshPolicy, strings.requestSubmitted, strings.deleted, strings.policyStale ] );

	return {
		state: {
			folder, filter, search, searchInput, view, files, folderRows, breadcrumb, scope, total, next, folderSelection,
			quota, counts, policy, tree, queue, capacity, capacityLoading, requests,
			loading, error, notice, selection,
		},
		enterFolder,
		goRoot,
		setFilter,
		setSearch,
		setView,
		loadMore,
		refresh,
		toggleSelect,
		selectOnly,
		selectRange,
		toggleFolder,
		selectFolderOnly,
		selectAll,
		selectEntry,
		clearSelection,
		run,
		loadTree,
		loadRequests,
		withdraw,
		openCapacity,
		uploadFiles,
		deleteSelection,
		dismissQueue: () => setQueue( [] ),
		notify: ( message ) => setNotice( message ),
		clearNotice: () => setNotice( '' ),
		renameFile: ( id, name ) => run( () => api.renameFile( id, name ), strings.renamed || '已重命名。' ),
		renameFolder: ( id, name ) => run( () => api.renameFolder( id, name ), strings.renamed || '已重命名。' ),
		moveFiles: ( ids, folderId ) => run( async () => {
			const result = api.moveFiles
				? await api.moveFiles( ids, folderId )
				: await Promise.all( ids.map( ( id ) => api.moveFile( id, folderId ) ) );

			if ( result && Array.isArray( result.skipped ) && result.skipped.length ) {
				const done = Array.isArray( result.done ) ? result.done.length : 0;

				if ( ! done ) {
					throw new Error( strings.moveFailed || '移动失败：文件可能已被删除或不属于当前账号。' );
				}
			}

			return result;
		}, strings.moved || '已移动。' ),
		moveFolder: ( id, parentId ) => run( () => api.moveFolder( id, parentId ), strings.moved || '已移动。' ),
		createFolder: ( name ) => run( () => api.createFolder( { name, parentId: folder } ), strings.folderCreated || '已创建文件夹。' ),
	};
}
