/**
 * 文件柜：前台用户中心、编辑器内嵌面板、后台选图弹窗共用的那一份实现。
 *
 * 差异只有两块：数据源（api 适配器）与表面能力（surface）。结构与 class 沿用旧实现，
 * 样式直接复用 assets/userfiles.css。
 *
 * @package Sakura_Image_Optimizer
 */

import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import Shell from './Shell.jsx';
import { bytes } from './format.js';
import { useMediaQuery } from './useMediaQuery.js';
import List from './List.jsx';
import Requests from './Requests.jsx';
import useCabinet from './useCabinet.js';
import {
	CapacityDialog,
	ContextMenu,
	DeleteDialog,
	Dialog,
	MoveDialog,
	PromptDialog,
	UploadQueue,
} from './Actions.jsx';

const FOLD_KEY = 'sufm_folders';

/* 弹窗内可聚焦元素；与 12 §7 的 Tab 循环约定一致。 */
const FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';

/**
 * 当前柜体的 DOM 宿主：后台选图器优先，其次前台/编辑页的 #sufm-app。
 *
 * 右键、Ctrl+A、Esc 都挂在这个宿主上，所以三个 surface 必须走同一个入口。
 *
 * @return {Element|null}
 */
function cabinetHost() {
	if ( 'undefined' === typeof document ) {
		return null;
	}

	return document.getElementById( 'sufm-picker-dialog' ) || document.getElementById( 'sufm-app' ) || document.getElementById( 'sufm-picker' );
}

/**
 * 选图弹窗只覆盖后台内容区：左侧菜单与顶栏保持可读，也避免被菜单裁掉。
 *
 * @return {{left:number,top:number,width:number,height:number}|null}
 */
function measurePickerShell() {
	if ( 'undefined' === typeof window ) {
		return null;
	}

	const frame = document.querySelector( '.sakura-admin' );
	const rect = frame ? frame.getBoundingClientRect() : null;
	const bar = document.getElementById( 'wpadminbar' );
	const left = rect ? Math.max( 0, Math.round( rect.left ) ) : 0;
	const top = bar ? Math.max( 0, Math.round( bar.getBoundingClientRect().bottom ) ) : 0;

	return {
		left,
		top,
		width: Math.max( 0, window.innerWidth - left ),
		height: Math.max( 0, window.innerHeight - top ),
	};
}

/**
 * Reads the saved folder-fold choice. Invalid values fall back to auto.
 *
 * @return {string|null} 'folded' | 'open' | null.
 */
function readFoldChoice() {
	try {
		const value = window.localStorage.getItem( FOLD_KEY );

		return 'folded' === value || 'open' === value ? value : null;
	} catch ( error ) {
		return null;
	}
}

const TABS = [
	{ id: 'all', key: 'allFiles', label: '全部文件' },
	{ id: 'image', key: 'images', label: '图片' },
	{ id: 'document', key: 'documents', label: '文档' },
	{ id: 'archive', key: 'archives', label: '压缩包' },
	{ id: 'video', key: 'videos', label: '视频' },
	{ id: 'audio', key: 'audio', label: '音频' },
];

/**
 * 组装文件柜。
 *
 * @param {Object} props           组件属性。
 * @param {Object} props.api       数据适配器。
 * @param {string} props.surface   'front' | 'panel' | 'picker'。
 * @param {Object} props.strings   文案。
 * @param {Object} props.notice    删除提示（仅前台）。
 * @param {Object} props.settings  站点设置。
 * @param {Object} props.icons     文件类型图标。
 * @param {string[]} [props.pickMimePrefixes] 页面级可挑选 MIME 前缀；省略 = 不限制。
 * @param {Function} props.onPick  选图表面：确认选中时回调（文件数组）。
 * @param {Function} props.onClose 选图表面：取消/关闭回调。
 * @param {Object}   props.look    文件夹样式（style/ink/fill），来自 Media_Picker::look()。
 * @return {JSX.Element} 文件柜。
 */
export default function Cabinet( { api, surface = 'front', strings = {}, notice = null, settings = {}, icons = null, look = null, pickMimePrefixes = null, onPick = null, onClose = null } ) {
	const cabinet = useCabinet( api, { strings, policy: ( settings && settings.policy ) || null } );
	const { state } = cabinet;
	const wide = useMediaQuery( '(min-width: 1200px)' );
	const narrow = useMediaQuery( '(max-width: 767px)' );
	const [ folded, setFolded ] = useState( () => {
		const saved = readFoldChoice();

		return null === saved ? ! wide : 'folded' === saved;
	} );
	const [ foldTouched, setFoldTouched ] = useState( () => null !== readFoldChoice() );

	// First visit on a narrow layout starts folded. Once the user toggles,
	// keep their explicit choice instead of overriding it on every resize.
	useEffect( () => {
		if ( ! foldTouched ) {
			setFolded( ! wide );
		}
	}, [ wide, foldTouched ] );

	const toggleFold = () => {
		const next = ! folded;

		setFolded( next );
		setFoldTouched( true );

		try {
			window.localStorage.setItem( FOLD_KEY, next ? 'folded' : 'open' );
		} catch ( error ) {
			// Private mode may reject storage; the in-memory state still works.
		}
	};
	const [ menu, setMenu ] = useState( null );
	const [ dialog, setDialog ] = useState( null );
	const [ dialogError, setDialogError ] = useState( '' );
	const [ toast, setToast ] = useState( '' );
	const stateRef = useRef( state );
	const cabinetRef = useRef( cabinet );
	const onPickRef = useRef( onPick );
	const closeRef = useRef( onClose );
	const dialogRef = useRef( null );
	const returnTo = useRef( null );
	const [ shell, setShell ] = useState( () => ( 'picker' === surface ? measurePickerShell() : null ) );

	stateRef.current = state;
	cabinetRef.current = cabinet;
	onPickRef.current = onPick;
	closeRef.current = onClose;

	const t = ( key, fallback ) => strings[ key ] || fallback;
	const isFront = 'front' === surface;
	const isEditor = 'editor' === surface;
	const isFrontLike = isFront || isEditor;
	const isPicker = 'picker' === surface;
	const featuredKind = () => {
		const node = document.querySelector( '.featured-edit' );

		if ( ! node ) {
			return '';
		}

		if ( node.classList.contains( 'video' ) ) {
			return 'video';
		}

		return node.classList.contains( 'image' ) ? 'image' : '';
	};
	const pickPrefixes = Array.isArray( pickMimePrefixes )
		? pickMimePrefixes.map( ( prefix ) => String( prefix || '' ).toLowerCase() ).filter( Boolean )
		: [];
	const isPickable = ( file ) => ! pickPrefixes.length || pickPrefixes.some( ( prefix ) => String( ( file && file.mime ) || '' ).toLowerCase().startsWith( prefix ) );
	const editorInsert = ( ids ) => document.dispatchEvent( new CustomEvent( 'sufm:editor-insert', { detail: { ids } } ) );
	/* 选图表面：确认选中。仍以数组回传，调用方与旧接口保持一致。 */
	const pick = ( files ) => {
		const rows = ( files || [] ).filter( ( file ) => file && ! file.locked && isPickable( file ) );

		if ( rows.length && 'function' === typeof onPickRef.current ) {
			onPickRef.current( rows );
		}
	};
	const openPreview = ( file, items, source ) => {
		const media = ( items || [] ).filter( ( item ) => /^(image|video)\//.test( String( item.mime || '' ) ) ).map( ( item ) => ( { id: item.id, file: item.file, url: item.url, insert: item.insert || item.url, mime: item.mime, name: item.name, title: item.title || item.name } ) );
		const current = { id: file.id, file: file.file, url: file.url, insert: file.insert || file.url, mime: file.mime, name: file.name, title: file.title || file.name };

		if ( ! media.some( ( item ) => item.url === current.url ) ) {
			media.unshift( current );
		}

		const detail = {
			file: current,
			items: media,
			/* 选图器只预览当前已加载页；跨页懒加载是相册页的能力，后台不接。 */
			source: isPicker ? { ...( source || {} ), next: 0 } : ( source || null ),
			mode: isPicker ? 'picker' : ( isEditor ? 'editor' : '' ),
			selectLabel: t( 'select', '选中' ),
			actions: isEditor,
		};

		if ( window.SUFMPreview ) {
			window.SUFMPreview.open( detail );

			return;
		}

		if ( isEditor ) {
			document.dispatchEvent( new CustomEvent( 'sufm:editor-preview', { detail } ) );

			return;
		}

		window.open( file.url, '_blank', 'noopener' );
	};


	const editorFeatured = ( type, file ) => document.dispatchEvent( new CustomEvent( 'sufm:editor-featured', { detail: { type, url: file.url, name: file.name } } ) );

	/* 选图弹窗：尺寸随窗口变化，关闭后把焦点还给触发按钮。 */
	useEffect( () => {
		if ( ! isPicker ) {
			return undefined;
		}

		const measure = () => setShell( measurePickerShell() );

		measure();
		window.addEventListener( 'resize', measure );

		return () => window.removeEventListener( 'resize', measure );
	}, [ isPicker ] );

	useEffect( () => {
		if ( ! isPicker ) {
			return undefined;
		}

		const root = document.documentElement;

		returnTo.current = document.activeElement;
		root.classList.add( 'sufm-picker-open' );

		const onKey = ( event ) => {
			/*
			 * 灯箱盖在弹窗上时，键盘归灯箱；关闭后台弹窗还在。灯箱在 window
			 * 捕获阶段就 stopImmediatePropagation 了，正常情况下这个监听器
			 * 收不到那次 Escape；is-open 只剩 rAF 加类前的一帧窗口，所以同时
			 * 认 defaultPrevented，任何顺序下都不会再一起关两层。
			 */
			if ( document.querySelector( '.sufm-preview.is-open' ) ) {
				return;
			}

			if ( 'Escape' === event.key ) {
				/*
				 * 灯箱已经处理过这一下（window 捕获先于 document），或者文件柜
				 * 自己又开了一层原生 <dialog>（重命名 / 删除确认等）：Esc 先关
				 * 最上面那一层，选图弹窗留着。
				 */
				if ( event.defaultPrevented || ( dialogRef.current && dialogRef.current.querySelector( 'dialog[open]' ) ) ) {
					return;
				}

				event.preventDefault();

				if ( closeRef.current ) {
					closeRef.current();
				}

				return;
			}

			if ( 'Tab' !== event.key || ! dialogRef.current ) {
				return;
			}

			const nodes = Array.from( dialogRef.current.querySelectorAll( FOCUSABLE ) ).filter( ( node ) => node.offsetParent !== null );

			if ( ! nodes.length ) {
				return;
			}

			const first = nodes[ 0 ];
			const last = nodes[ nodes.length - 1 ];

			if ( event.shiftKey && document.activeElement === first ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && document.activeElement === last ) {
				event.preventDefault();
				first.focus();
			}
		};

		document.addEventListener( 'keydown', onKey, true );

		const timer = window.setTimeout( () => {
			const first = dialogRef.current && dialogRef.current.querySelector( FOCUSABLE );

			if ( first ) {
				first.focus( { preventScroll: true } );
			}
		}, 40 );

		return () => {
			window.clearTimeout( timer );
			document.removeEventListener( 'keydown', onKey, true );
			root.classList.remove( 'sufm-picker-open' );

			const target = returnTo.current;

			if ( target && document.contains( target ) ) {
				target.focus( { preventScroll: true } );
			}
		};
	}, [ isPicker ] );

	useEffect( () => {
		if ( ! isEditor ) {
			return undefined;
		}

		const onInserted = () => cabinetRef.current.clearSelection();
		document.addEventListener( 'sufm:editor-inserted', onInserted );

		return () => document.removeEventListener( 'sufm:editor-inserted', onInserted );
	}, [ isEditor ] );

	/* 灯箱里的「选中」按钮通过 document 事件回到柜体；调用方拿到的仍是文件数组。 */
	useEffect( () => {
		if ( ! isPicker ) {
			return undefined;
		}

		const onSelect = ( event ) => {
			const file = event && event.detail ? event.detail.file : null;

			if ( file ) {
				pick( [ file ] );
			}
		};

		document.addEventListener( 'sufm:picker-select', onSelect );

		return () => document.removeEventListener( 'sufm:picker-select', onSelect );
	}, [ isPicker ] );

	const tabs = isFrontLike && api.deleteRequests
		? [ ...TABS, { id: 'requests', key: 'requests', label: t( 'requests', '删除申请' ) } ]
		: TABS;
	const policy = state.policy || ( settings && settings.policy ) || null;
	const extensions = policy && Array.isArray( policy.extensions ) ? policy.extensions : [];
	const accept = policy && policy.accept ? policy.accept : undefined;
	const canUpload = Boolean( policy && extensions.length );
	const maxFileLabel = policy && policy.max_file_bytes ? bytes( policy.max_file_bytes ) : undefined;
	const selectable = state.files.filter( ( file ) => ! file.locked ).length + state.folderRows.filter( ( folder ) => ! folder.locked ).length;
	const allSelected = selectable > 0 && state.selection.length + state.folderSelection.length >= selectable;
	const pickedFiles = state.files.filter( ( file ) => state.selection.includes( file.id ) && isPickable( file ) );
	const pickedNames = pickedFiles.map( ( file ) => file.name ).join( '、' );
	const folderStrip = wide && ! narrow && 'grid' !== state.view ? null : stripFolders( state, cabinet, t );

	/* 成功提示：所有写操作都只在 state.notice 里留一句话，这里负责显示与自动收起。 */
	useEffect( () => {
		const host = cabinetHost();

		if ( ! host ) {
			return undefined;
		}

		const root = host.closest( '.sufm' ) || host;
		root.classList.toggle( 'is-requests', 'requests' === state.filter );

		return () => root.classList.remove( 'is-requests' );
	}, [ state.filter ] );

	useEffect( () => {
		if ( ! state.notice ) {
			return undefined;
		}

		setToast( state.notice );

		const timer = window.setTimeout( () => setToast( '' ), 3200 );

		return () => window.clearTimeout( timer );
	}, [ state.notice ] );

	/* 右键：条目菜单与空白菜单都挂一个委托，卡片/列表/文件夹条一视同仁。 */
	useEffect( () => {
		const host = cabinetHost();

		if ( ! host ) {
			return undefined;
		}

		const onContext = ( event ) => {
			const live = stateRef.current;
			const node = event.target.closest( '[data-sufm-file], [data-sufm-open-folder]' );

			event.preventDefault();

			if ( node && node.hasAttribute( 'data-sufm-file' ) ) {
				const file = live.files.find( ( row ) => row.id === Number( node.getAttribute( 'data-sufm-file' ) ) );

				if ( file ) {
					if ( isEditor && ! live.selection.includes( file.id ) ) {
						cabinetRef.current.selectOnly( file.id );
					}

					setMenu( { kind: 'file', target: file, x: event.clientX, y: event.clientY } );
				}

				return;
			}

			if ( node ) {
				const folder = live.folderRows.find( ( row ) => row.id === Number( node.getAttribute( 'data-sufm-open-folder' ) ) );

				if ( folder ) {
					setMenu( { kind: 'folder', target: folder, x: event.clientX, y: event.clientY } );
				}

				return;
			}

			setMenu( { kind: 'blank', x: event.clientX, y: event.clientY } );
		};

		host.addEventListener( 'contextmenu', onContext );

		return () => host.removeEventListener( 'contextmenu', onContext );
	}, [] );

	const closeDialog = () => {
		setDialog( null );
		setDialogError( '' );
	};

	const guard = ( work ) => Promise.resolve( work() ).then( closeDialog ).catch( ( failure ) => setDialogError( ( failure && failure.message ) || t( 'actionFailed', '操作失败。' ) ) );

	const copyText = ( text, message ) => {
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then(
				() => cabinet.notify( message ),
				() => cabinet.notify( t( 'copyFailed', '复制失败，请手动复制链接。' ) )
			);

			return;
		}

		cabinet.notify( text );
	};

	const openUpload = () => {
		const input = document.getElementById( 'sufm-file-input' );

		if ( input ) {
			input.click();
		}
	};

	/* Right-click on a selected row keeps the current multi-selection; on an
	 * unselected row it falls back to that single row. Without this the menu
	 * always ran selectOnly() and the dialog only ever listed one item. */
	const openDelete = ( kind, id ) => {
		const selected = 'file' === kind ? state.selection.includes( id ) : state.folderSelection.includes( id );

		if ( ! selected ) {
			if ( 'file' === kind ) {
				cabinet.selectOnly( id );
			} else {
				cabinet.selectFolderOnly( id );
			}
		}

		setDialog( {
			type: 'delete',
			count: selected ? state.selection.length + state.folderSelection.length : 1,
		} );
	};

	const fileMenu = ( file, x, y ) => {
		const items = [];
		const isImage = /^image\//.test( String( file.mime || '' ) );
		const isVideo = /^video\//.test( String( file.mime || '' ) );
		const featured = isEditor ? featuredKind() : '';
		const featuredUi = isEditor && Boolean( document.querySelector( '.featured-edit' ) );
		const selected = isEditor ? state.files.filter( ( row ) => state.selection.includes( row.id ) ) : [];
		const multi = isEditor && selected.length > 1 && state.selection.includes( file.id );

		if ( isPicker && isPickable( file ) ) {
			const chosen = pickedFiles.some( ( row ) => row.id === file.id ) ? pickedFiles : [ file ];

			items.push( { id: 'pick', label: t( 'select', '选中' ), icon: 'check', run: () => pick( chosen ) } );
		}

		if ( multi ) {
			items.push( { id: 'insert', label: t( 'insertSelected', '插入选中的 %s 项' ).replace( '%s', String( selected.length ) ), icon: 'file-text', disabled: selected.some( ( row ) => row.locked ), run: () => editorInsert( selected.map( ( row ) => row.id ) ) } );
			items.push( { id: 'copy', label: t( 'copyLink', '复制链接' ), icon: 'external', run: () => {
				const urls = selected.filter( ( row ) => row.url ).map( ( row ) => row.url );

				if ( urls.length ) {
					copyText( urls.join( '\n' ), t( 'copiedLinks', '已复制 %s 个链接' ).replace( '%s', String( urls.length ) ) );
				}
			} } );
			items.push( { id: 'move', label: t( 'move', '移动到' ), icon: 'move', run: () => openMove( selected.map( ( row ) => row.id ) ) } );
			items.push( { id: 'cancel', label: t( 'batchCancel', '取消选择' ), icon: 'x', run: () => cabinet.clearSelection() } );

			return { x, y, items };
		}

		if ( isEditor ) {
			items.push( { id: 'insert', label: t( 'insertBody', '插入正文' ), icon: 'file-text', disabled: Boolean( file.locked ), run: () => editorInsert( [ file.id ] ) } );

			if ( featuredUi && isImage ) {
				items.push( { id: 'featured-image', label: featured === 'image' ? t( 'replaceFeatured', '更换特色图' ) : t( 'setFeatured', '设为特色图' ), icon: 'file-text', run: () => editorFeatured( 'image', file ) } );
			}

			if ( featuredUi && isVideo ) {
				items.push( { id: 'featured-video', label: featured === 'video' ? t( 'replaceFeaturedVideo', '更换特色视频' ) : t( 'setFeaturedVideo', '设为特色视频' ), icon: 'file-text', run: () => editorFeatured( 'video', file ) } );
			}

			if ( featuredUi && featured && ( isImage || isVideo ) ) {
				items.push( { id: 'featured-close', label: t( 'clearFeatured', '取消特色图/视频' ), icon: 'x', run: () => editorFeatured( 'close', file ) } );
			}
		}

		if ( file.url ) {
			items.push( { id: 'open', label: t( 'open', '打开' ), icon: 'external', run: () => window.open( file.url, '_blank', 'noopener' ) } );
			items.push( { id: 'download', label: t( 'downloadFile', '下载' ), icon: 'download', run: () => {
				const a = document.createElement( 'a' );
				a.href = file.url;
				a.download = file.name || '';
				document.body.appendChild( a );
				a.click();
				a.remove();
			} } );
			items.push( { id: 'copy', label: t( 'copyLink', '复制链接' ), icon: 'external', run: () => copyText( file.url, t( 'copiedLinks', '已复制 %s 个链接' ).replace( '%s', '1' ) ) } );
		}

		items.push( { id: 'rename', label: t( 'rename', '重命名' ), icon: 'file-text', run: () => setDialog( { type: 'rename-file', id: file.id, name: file.name } ) } );
		items.push( { id: 'move', label: t( 'move', '移动到' ), icon: 'move', run: () => openMove( [ file.id ] ) } );

		if ( state.folder > 0 ) {
			const parent = state.breadcrumb.length > 1 ? state.breadcrumb[ state.breadcrumb.length - 2 ].id : 0;

			items.push( { id: 'up', label: t( 'upOne', '移到上一级' ), icon: 'move', run: () => cabinet.moveFiles( [ file.id ], parent ) } );
		}

		items.push( { id: 'delete', label: isPicker ? t( 'delete', '删除' ) : t( 'requestDelete', '申请删除' ), icon: 'trash', danger: true, run: () => openDelete( 'file', file.id ) } );

		return { x, y, items };
	};

	const folderMenu = ( folder, x, y ) => ( {
		x,
		y,
		items: [
			{ id: 'fopen', label: t( 'open', '打开' ), icon: 'folder', run: () => cabinet.enterFolder( folder.id ) },
			{ id: 'new', label: t( 'newSubfolder', '新建子文件夹' ), icon: 'folder-plus', run: () => setDialog( { type: 'new-folder', parent: folder.id } ) },
			{ id: 'frename', label: t( 'rename', '重命名' ), icon: 'file-text', run: () => setDialog( { type: 'rename-folder', id: folder.id, name: folder.name } ) },
			{ id: 'fmove', label: t( 'move', '移动到' ), icon: 'move', run: () => openMoveFolder( folder.id ) },
			{ id: 'fdelete', label: isPicker ? t( 'delete', '删除' ) : t( 'requestDelete', '申请删除' ), icon: 'trash', danger: true, run: () => openDelete( 'folder', folder.id ) },
		],
	} );

	const blankMenu = ( x, y ) => ( {
		x,
		y,
		items: [
			{ id: 'new', label: t( 'newFolder', '新建文件夹' ), icon: 'folder-plus', run: () => setDialog( { type: 'new-folder', parent: state.folder } ) },
			{ id: 'upload', label: t( 'upload', '上传文件' ), icon: 'upload', run: openUpload },
			{ id: 'all', label: t( 'selectAllShort', '全选' ), icon: 'check', run: () => cabinet.selectAll() },
			{ id: 'none', label: t( 'batchCancel', '取消选择' ), icon: 'x', run: () => cabinet.clearSelection() },
			{ id: 'reload', label: t( 'refresh', '刷新' ), icon: 'refresh', run: () => cabinet.refresh() },
		],
	} );

	const flattenFolderTree = ( tree ) => {
		const out = [];
		const walk = ( list ) => {
			( list || [] ).forEach( ( node ) => {
				out.push( node );
				walk( node.children || [] );
			} );
		};

		walk( tree );

		return out;
	};

	/* Flatten the whole tree for display, skipping blocked subtrees. */
	const visibleFolderTree = ( tree, blocked ) => {
		const out = [];
		const walk = ( list, depth ) => {
			( list || [] ).forEach( ( node ) => {
				if ( blocked.has( Number( node.id ) ) ) {
					return;
				}

				out.push( { ...node, depth } );
				walk( node.children || [], depth + 1 );
			} );
		};

		walk( tree, 0 );

		return out;
	};

	const openMove = async ( ids, folderIds = [] ) => {
		const tree = await cabinet.loadTree();
		const all = flattenFolderTree( tree );
		const blocked = new Set( folderIds.map( Number ) );
		let changed = true;

		/* 选中文件夹及其后代不能当目标，否则服务端会因为环而逐项失败。 */
		while ( changed ) {
			changed = false;
			all.forEach( ( node ) => {
				if ( blocked.has( Number( node.parent_id ) ) && ! blocked.has( Number( node.id ) ) ) {
					blocked.add( Number( node.id ) );
					changed = true;
				}
			} );
		}

		setDialog( { type: 'move', ids, folderIds, nodes: visibleFolderTree( tree, blocked ) } );
	};

	const openMoveFolder = async ( id ) => {
		const tree = await cabinet.loadTree();

		setDialog( { type: 'move-folder', id, nodes: visibleFolderTree( tree, new Set( [ Number( id ) ] ) ) } );
	};

	/* 申请删除弹窗里列出的对象名，与旧实现一致。 */
	const deleteItems = () => {
		const files = state.files.filter( ( file ) => state.selection.includes( file.id ) ).map( ( file ) => file.name );
		const folders = state.folderRows.filter( ( folder ) => state.folderSelection.includes( folder.id ) ).map( ( folder ) => folder.name );

		return files.concat( folders );
	};

	const batch = ( action ) => {
		if ( 'insert' === action ) {
			if ( state.selection.length ) {
				document.dispatchEvent( new CustomEvent( 'sufm:editor-insert', { detail: { ids: state.selection.slice() } } ) );
			}

			return;
		}

		if ( 'pick' === action ) {
			pick( pickedFiles );

			return;
		}

		if ( 'cancel' === action ) {
			cabinet.clearSelection();

			return;
		}

		if ( 'copy' === action ) {
			if ( state.folderSelection.length ) {
				cabinet.notify( t( 'copyFoldersUnsupported', '文件夹不能复制链接，请只选择文件。' ) );

				return;
			}

			const urls = state.files.filter( ( file ) => state.selection.includes( file.id ) && file.url ).map( ( file ) => file.url );

			if ( ! urls.length ) {
				cabinet.notify( t( 'copyFailed', '没有可复制的链接。' ) );

				return;
			}

			copyText( urls.join( String.fromCharCode( 10 ) ), t( 'copiedLinks', '已复制 %s 个链接' ).replace( '%s', String( urls.length ) ) );

			return;
		}

		if ( 'move' === action ) {
			openMove( state.selection, state.folderSelection );

			return;
		}

		if ( 'up' === action ) {
			const parent = state.breadcrumb.length > 1 ? state.breadcrumb[ state.breadcrumb.length - 2 ].id : 0;
			const jobs = [];

			if ( state.selection.length ) {
				jobs.push( cabinet.moveFiles( state.selection, parent ) );
			}

			state.folderSelection.forEach( ( id ) => jobs.push( cabinet.moveFolder( id, parent ) ) );
			Promise.all( jobs ).catch( () => {} );

			return;
		}

		if ( 'delete' === action ) {
			setDialog( { type: 'delete', count: state.selection.length + state.folderSelection.length } );
		}
	};

	/* Ctrl/⌘+A 全选、Esc 取消；只在指针/焦点落在文件柜里时生效，别抢主题的快捷键。 */
	useEffect( () => {
		const onKey = ( event ) => {
			const host = cabinetHost();
			const live = cabinetRef.current;

			if ( ! host || ( ! host.contains( document.activeElement ) && ! host.matches( ':hover' ) ) ) {
				return;
			}

			if ( ( event.ctrlKey || event.metaKey ) && ! event.altKey && 'a' === event.key.toLowerCase() ) {
				event.preventDefault();
				live.selectAll();

				return;
			}

			if ( 'Escape' === event.key ) {
				live.clearSelection();
				setMenu( null );
			}
		};

		document.addEventListener( 'keydown', onKey );

		return () => document.removeEventListener( 'keydown', onKey );
	}, [] );

	const toggleAll = () => {
		if ( allSelected ) {
			cabinet.clearSelection();

			return;
		}

		cabinet.selectAll();
	};

	const dropItem = ( item, folderId ) => {
		if ( ! item ) {
			return;
		}

		if ( 'file' === item.kind ) {
			const ids = state.selection.includes( item.id ) && state.selection.length ? state.selection : [ item.id ];

			cabinet.moveFiles( ids, folderId ).catch( () => {} );

			return;
		}

		cabinet.moveFolder( item.id, folderId ).catch( () => {} );
	};

	const content = (
		<>
			<Shell
				strings={ strings }
				look={ { compact: 'panel' === surface, canExpand: Boolean( settings.canExpand ), desk: wide, editor: isEditor, picker: isPicker } }
				quota={ state.quota || {} }
				counts={ state.counts || {} }
				selectable={ selectable }
				tabs={ tabs }
				filter={ state.filter }
				onFilter={ cabinet.setFilter }
				view={ state.view }
				onView={ cabinet.setView }
				search={ state.searchInput }
				onSearch={ cabinet.setSearch }
				breadcrumb={ state.breadcrumb }
				scope={ state.scope }
				folder={ state.folder }
				folders={ folderStrip }
				folderCount={ state.folderRows.length }
				folded={ folded }
				onToggleFold={ toggleFold }
				onEnterFolder={ cabinet.enterFolder }
				onGoRoot={ cabinet.goRoot }
				selectionCount={ state.selection.length + state.folderSelection.length }
				onSelectAll={ toggleAll }
				onClearSelection={ cabinet.clearSelection }
				onBatch={ batch }
				alert={ state.error }
				onRetry={ cabinet.refresh }
				onFilesPicked={ cabinet.uploadFiles }
				onDropFiles={ cabinet.uploadFiles }
				onNewFolder={ () => setDialog( { type: 'new-folder', parent: state.folder } ) }
				onCapacityOpen={ ( isFrontLike || isPicker ) && api.capacity ? () => { setDialog( { type: 'capacity' } ); cabinet.openCapacity(); } : undefined }
				onSpaceOpen={ isPicker && settings.expandUrl ? () => window.open( settings.expandUrl, '_blank', 'noopener' ) : undefined }
				accept={ accept }
				canUpload={ canUpload }
				maxFileLabel={ maxFileLabel }
				busy={ state.loading }
			>
				{ isFrontLike && 'requests' === state.filter ? (
					<Requests
						rows={ state.requests.rows }
						total={ state.requests.total }
						loading={ state.requests.loading }
						strings={ strings }
						onWithdraw={ ( id ) => setDialog( { type: 'withdraw', id } ) }
						onMore={ () => cabinet.loadRequests( state.requests.page + 1 ) }
						onBack={ () => cabinet.setFilter( 'all' ) }
					/>
				) : (
					<List
						view={ state.view }
						narrow={ narrow }
						desktop={ wide }
						editor={ isEditor }
						icons={ icons }
						files={ state.files }
						folders={ state.folderRows }
						selection={ state.selection }
						folderSelection={ state.folderSelection }
						onSelectOnly={ cabinet.selectOnly }
						onRange={ cabinet.selectRange }
						onToggleFolder={ cabinet.toggleFolder }
						onSelectFolderOnly={ cabinet.selectFolderOnly }
						onSelectEntry={ cabinet.selectEntry }
						loading={ state.loading }
						strings={ strings }
						onToggle={ cabinet.toggleSelect }
						onToggleAll={ toggleAll }
						allSelected={ allSelected }
						onOpen={ ( entry ) => {
							if ( 'folder' === entry.kind ) {
								cabinet.enterFolder( entry.id );

								return;
							}

							const media = state.files.filter( ( row ) => /^(image|video)\//.test( String( row.mime || '' ) ) );

							openPreview( entry.file || entry, media, {
								folder: state.folder,
								filter: state.filter,
								search: state.search,
								next: state.next,
							} );
						} }
						onMenu={ ( entry ) => setMenu( {
							kind: entry.kind,
							target: 'folder' === entry.kind
							? ( entry.folder || state.folderRows.find( ( row ) => row.id === entry.id ) || { id: entry.id, name: '' } )
							: entry.file,
							x: entry.x || 0,
							y: entry.y || 0,
						} ) }
						onUpload={ openUpload }
						onMore={ cabinet.loadMore }
						hasMore={ Boolean( state.next ) }
						onDropItem={ dropItem }
						search={ state.search }
						filter={ state.filter }
						folder={ state.folder }
						onBack={ () => cabinet.setFilter( 'all' ) }
					/>
				) }
			</Shell>

			{ isPicker ? (
				<div className="sufm-pickbar" role="group" aria-label={ t( 'select', '选中' ) }>
					<span className="sufm-pickbar__hint">{ t( 'pickHint', '单击选择，双击预览' ) }</span>
					<span className="sufm-pickbar__picked" title={ pickedNames }>{ pickedNames || t( 'pickNone', '尚未选择文件' ) }</span>
					<div className="sufm-pickbar__actions">
						{ onClose ? <button type="button" className="btn btn--ghost" onClick={ onClose }>{ t( 'cancel', '取消' ) }</button> : null }
						<button type="button" className="btn btn--primary" disabled={ ! pickedFiles.length } onClick={ () => pick( pickedFiles ) }>{ t( 'select', '选中' ) }</button>
					</div>
				</div>
			) : null }

			<ContextMenu
				menu={ menu ? {
					x: menu.x,
					y: menu.y,
					items: 'blank' === menu.kind
						? blankMenu( menu.x, menu.y ).items
						: ( 'file' === menu.kind
							? fileMenu( menu.target, menu.x, menu.y )
							: folderMenu( menu.target, menu.x, menu.y ) ).items,
				} : null }
				onClose={ () => setMenu( null ) }
			/>

			<UploadQueue rows={ state.queue } onClear={ cabinet.dismissQueue } strings={ strings } />

			{ toast ? <div className="sufm-toast" id="sufm-toast" role="status">{ toast }</div> : null }

			{ dialog && 'new-folder' === dialog.type ? (
				<PromptDialog
					strings={ strings }
					title={ t( 'newFolderTitle', '新建文件夹' ) }
					label={ t( 'folderName', '文件夹名称' ) }
					confirm={ t( 'create', '创建' ) }
					placeholder={ t( 'folderNamePlaceholder', '例如：设计稿' ) }
					error={ dialogError }
					onClose={ closeDialog }
					onSubmit={ ( name ) => guard( () => cabinet.createFolder( name ) ) }
				/>
			) : null }

			{ dialog && 'rename-file' === dialog.type ? (
				<PromptDialog
					strings={ strings }
					title={ t( 'renameFileTitle', '重命名文件' ) }
					label={ t( 'newName', '新名称' ) }
					confirm={ t( 'save', '保存' ) }
					hint={ t( 'renameHint', '文件类型由内容识别，显示名不需要带扩展名。' ) }
					initial={ dialog.name }
					error={ dialogError }
					onClose={ closeDialog }
					onSubmit={ ( name ) => guard( () => cabinet.renameFile( dialog.id, name ) ) }
				/>
			) : null }

			{ dialog && 'rename-folder' === dialog.type ? (
				<PromptDialog
					strings={ strings }
					title={ t( 'renameFolderTitle', '重命名文件夹' ) }
					label={ t( 'folderName', '文件夹名称' ) }
					confirm={ t( 'save', '保存' ) }
					initial={ dialog.name }
					error={ dialogError }
					onClose={ closeDialog }
					onSubmit={ ( name ) => guard( () => cabinet.renameFolder( dialog.id, name ) ) }
				/>
			) : null }

			{ dialog && 'move' === dialog.type ? (
				<MoveDialog
					strings={ strings }
					nodes={ dialog.nodes }
					count={ dialog.ids.length + ( dialog.folderIds || [] ).length }
					error={ dialogError }
					onClose={ closeDialog }
					onPick={ ( target ) => guard( async () => {
						if ( dialog.ids.length ) {
							await cabinet.moveFiles( dialog.ids, target );
						}

						for ( const folderId of dialog.folderIds || [] ) {
							await cabinet.moveFolder( folderId, target );
						}
					} ) }
				/>
			) : null }

			{ dialog && 'move-folder' === dialog.type ? (
				<MoveDialog
					strings={ strings }
					nodes={ dialog.nodes }
					exclude={ dialog.id }
					error={ dialogError }
					onClose={ closeDialog }
					onPick={ ( target ) => guard( () => cabinet.moveFolder( dialog.id, target ) ) }
				/>
			) : null }

			{ dialog && 'delete' === dialog.type ? (
				<DeleteDialog
					strings={ strings }
					direct={ isPicker }
					count={ dialog.count }
					items={ deleteItems() }
					notice={ isPicker ? '' : ( ( policy && policy.notice_text ) || ( notice && notice.text ) ) }
					error={ dialogError }
					onClose={ closeDialog }
					onSubmit={ ( reason ) => guard( () => cabinet.deleteSelection( reason ) ) }
				/>
			) : null }

			{ dialog && 'withdraw' === dialog.type ? (
				<Dialog
					strings={ strings }
					title={ t( 'withdrawTitle', '撤回删除申请' ) }
					error={ dialogError }
					onClose={ closeDialog }
					confirmLabel={ t( 'withdraw', '撤回' ) }
					onConfirm={ () => guard( () => cabinet.withdraw( dialog.id ) ) }
				>
					<p className="sufm-dialog-copy">{ t( 'withdrawHelp', '撤回后恢复相关文件的修改权限，不影响文件内容和空间。' ) }</p>
				</Dialog>
			) : null }

			{ dialog && 'capacity' === dialog.type ? (
				<CapacityDialog
					strings={ strings }
					data={ state.capacity }
					loading={ state.capacityLoading }
					error={ dialogError || state.error }
					canExpand={ Boolean( settings.canExpand ) }
					onRetry={ cabinet.openCapacity }
					onExpand={ () => {
						closeDialog();
						const trigger = document.getElementById( 'sufm-space-open' );

						if ( trigger ) {
							trigger.click();
						}
					} }
					onClose={ closeDialog }
				/>
			) : null }
		</>
	);

	if ( ! isPicker ) {
		return content;
	}

	if ( ! shell ) {
		return null;
	}

	const host = 'undefined' === typeof document ? null : ( document.querySelector( '.sakura-admin' ) || document.body );

	if ( ! host ) {
		return null;
	}

	const style = {};

	if ( look && look.ink ) {
		style[ '--sufm-folder-ink' ] = look.ink;
	}

	if ( look && look.fill && 'none' !== look.fill ) {
		style[ '--sufm-folder-fill' ] = look.fill;
	}

	return createPortal(
		<div
			className="sufm-picker-modal"
			style={ { left: shell.left, top: shell.top, width: shell.width, height: shell.height } }
			onMouseDown={ ( event ) => {
				if ( event.target === event.currentTarget && closeRef.current ) {
					closeRef.current();
				}
			} }
		>
			<div
				id="sufm-picker-dialog"
				ref={ dialogRef }
				className={ 'sufm sufm-picker-dialog ' + ( look && 'mac' === look.style ? 'sufm-style-mac' : 'sufm-style-windows' ) }
				style={ style }
				role="dialog"
				aria-modal="true"
				aria-label={ t( 'mediaTitle', '选择文件' ) }
			>
				<header className="sufm-picker-head">
					<h2>{ t( 'mediaTitle', '选择文件' ) }</h2>
					<button type="button" className="sufm-picker-close" aria-label={ t( 'mediaClose', '关闭' ) } onClick={ () => closeRef.current && closeRef.current() }>✕</button>
				</header>
				{ content }
			</div>
		</div>,
		host
	);
}

/**
 * 非桌面视图里文件夹单独一条（旧实现的 #sufm-folders）。
 *
 * @param {Object} state   状态。
 * @param {Object} cabinet 动作。
 * @param {Function} t     文案取值。
 * @return {JSX.Element|null} 元素。
 */
function stripFolders( state, cabinet, t ) {
	if ( ! state.folderRows.length ) {
		return null;
	}

	return (
		<>
			{ state.folderRows.map( ( folder ) => (
				<button
					key={ 'strip-' + folder.id }
					type="button"
					className={ 'sufm-folder' + ( state.folderSelection.includes( folder.id ) ? ' is-selected' : '' ) }
					data-sufm-open-folder={ folder.id }
					onClick={ ( event ) => {
						if ( event.shiftKey || event.ctrlKey || event.metaKey ) {
							cabinet.selectEntry( 'folder', folder.id, { shift: event.shiftKey, toggle: event.ctrlKey || event.metaKey } );
						} else {
							cabinet.enterFolder( folder.id );
						}
					} }
				>
					<span className="sufm-folder-art" aria-hidden="true">
						<svg viewBox="0 0 24 24" focusable="false"><path d="M3 7V5a2 2 0 0 1 2-2h5l3 4h6a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z" /></svg>
					</span>
					<span className="sufm-folder-name">{ folder.name }</span>
					<span className="sufm-folder-count">{ t( 'filesCount', '%s 个文件' ).replace( '%s', String( folder.total ?? folder.count ?? 0 ) ) }</span>
				</button>
			) ) }
		</>
	);
}
