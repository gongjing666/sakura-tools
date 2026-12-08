/**
 * 文件与文件夹列表：三种布局共用一个组件。
 *
 * 结构、class 全部照抄旧实现（assets/userfiles.js 的 renderFiles）。
 *
 * @package Sakura_Image_Optimizer
 */

import { useEffect, useRef, useState } from 'react';
import { bytes } from './format.js';
import { iconUrl } from './icons.js';

const GROUP = { image: 'image', document: 'document', archive: 'archive', video: 'video', audio: 'audio' };

const pad = ( value ) => String( value ).padStart( 2, '0' );

function dateLabel( value ) {
	if ( ! value ) {
		return '—';
	}

	const date = new Date( String( value ).replace( ' ', 'T' ) );

	if ( Number.isNaN( date.getTime() ) ) {
		return String( value ).slice( 0, 10 );
	}

	return date.getFullYear() + '-' + pad( date.getMonth() + 1 ) + '-' + pad( date.getDate() );
}

function displayName( name ) {
	const text = String( name || '' );
	const dot = text.lastIndexOf( '.' );

	return dot > 0 ? text.slice( 0, dot ) : text;
}

function groupFor( mime ) {
	const type = String( mime || '' );

	if ( 0 === type.indexOf( 'image/' ) ) {
		return 'image';
	}

	if ( 0 === type.indexOf( 'video/' ) ) {
		return 'video';
	}

	if ( 0 === type.indexOf( 'audio/' ) ) {
		return 'audio';
	}

	if ( 0 === type.indexOf( 'application/zip' ) || 0 === type.indexOf( 'application/x-rar' ) || 0 === type.indexOf( 'application/x-7z' ) ) {
		return 'archive';
	}

	return 'document';
}

function shortType( mime, strings ) {
	const map = {
		image: strings.groupImage || '图片',
		document: strings.groupDocument || '文档',
		archive: strings.groupArchive || '压缩包',
		video: strings.groupVideo || '视频',
		audio: strings.groupAudio || '音频',
	};

	return map[ groupFor( mime ) ] || strings.groupFile || '其他';
}

function fill( template, value ) {
	return String( template == null ? '' : template ).replace( '%s', String( value ) );
}

function FolderArt() {
	return (
		<span className="sufm-folder-art" aria-hidden="true">
			<svg viewBox="0 0 24 24" focusable="false">
				<path d="M3 7V5a2 2 0 0 1 2-2h5l3 4h6a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z" />
			</svg>
		</span>
	);
}

function FileMark( { file, className, icons, strings } ) {
	if ( 'image' === groupFor( file.mime ) && ( file.url || file.thumb ) ) {
		return <img className={ className || 'sufm-cell-thumb' } src={ file.thumb || file.url } alt="" loading="lazy" decoding="async" />;
	}

	const url = iconUrl( icons, file.name, file.mime );

	if ( url ) {
		return <img className="sufm-fileicon" src={ url } alt="" loading="lazy" decoding="async" />;
	}

	return <span className="sufm-type" data-group={ GROUP[ groupFor( file.mime ) ] || 'document' }>{ shortType( file.mime, strings ) }</span>;
}

function Empty( { strings, search, filter, folder, onUpload, onBack } ) {
	const searching = '' !== search;
	const typed = 'all' !== filter;
	const inFolder = Number( folder ) > 0;
	const title = searching
		? ( strings.emptySearchTitle || '没有找到相关文件' )
		: ( typed ? ( strings.emptyTypeTitle || '这个分类下还没有文件' ) : ( inFolder ? ( strings.emptyFolderTitle || '此文件夹还是空的' ) : ( strings.emptyTitle || '这里还没有文件' ) ) );
	const hint = searching
		? ( strings.emptySearchHint || '试试其他关键词或切换分类' )
		: ( typed ? ( strings.emptyTypeHint || '上传文件后会自动出现在对应分类中' ) : ( inFolder ? ( strings.emptyFolderHint || '上传文件或新建子文件夹，开始整理这个文件夹' ) : ( strings.emptyHint || '拖拽文件到下方区域，或点击上传按钮。' ) ) );
	const label = searching || typed ? ( strings.allFiles || '全部文件' ) : ( strings.emptyCta || strings.upload || '上传文件' );

	return (
		<div className="sufm-empty">
			<svg className="sufm-icon" aria-hidden="true"><use href="#sufm-i-folder" /></svg>
			<p><b>{ title }</b></p>
			<p>{ hint }</p>
			{ searching || typed ? (
				<button type="button" className="sufm-btn sufm-btn-sm" onClick={ onBack }>{ label }</button>
			) : (
				<button type="button" className="sufm-btn sufm-btn-sm" onClick={ onUpload }>{ label }</button>
			) }
		</div>
	);
}

function Skeleton() {
	return (
		<div className="sufm-skeleton" aria-hidden="true">
			{ [ 0, 1, 2, 3, 4 ].map( ( index ) => (
				<div className="sufm-skel-row" key={ index }>
					<span className="sufm-sk sufm-sk-check" />
					<span className="sufm-sk sufm-sk-tile" />
					<span className="sufm-sk sufm-sk-name" />
					<span className="sufm-sk sufm-sk-size" />
					<span className="sufm-sk sufm-sk-date" />
					<span className="sufm-sk sufm-sk-more" />
				</div>
			) ) }
		</div>
	);
}

export { FolderArt, FileMark, bytes, dateLabel, displayName, shortType, groupFor };

export default function List( {
	view,
	narrow,
	desktop = false,
	editor = false,
	icons = null,
	files = [],
	folders = [],
	selection = [],
	folderSelection = [],
	loading = false,
	strings = {},
	onToggle,
	onToggleAll,
	allSelected = false,
	onSelectOnly,
	onSelectFolderOnly,
	onRange,
	onToggleFolder,
	onSelectEntry,
	onOpen,
	onMenu,
	onUpload,
	onMore,
	hasMore = false,
	onDropItem,
	search = '',
	filter = 'all',
	folder = 0,
	onBack,
} ) {
	const pressTimer = useRef( 0 );
	const longPressed = useRef( false );
	const lastTap = useRef( { key: '', at: 0 } );
	const [ dragging, setDragging ] = useState( null );
	const [ overFolder, setOverFolder ] = useState( 0 );

	useEffect( () => () => window.clearTimeout( pressTimer.current ), [] );

	const entryFrom = ( event ) => {
		const node = event.target.closest( '[data-sufm-file], [data-sufm-open-folder]' );

		if ( ! node ) {
			return null;
		}

		if ( node.hasAttribute( 'data-sufm-file' ) ) {
			const id = Number( node.getAttribute( 'data-sufm-file' ) );
			const file = files.find( ( row ) => row.id === id );

			return file ? { kind: 'file', id, file } : null;
		}

		const folderId = Number( node.getAttribute( 'data-sufm-open-folder' ) );
		const found = folders.find( ( row ) => row.id === folderId );

		return found ? { kind: 'folder', id: folderId, folder: found } : null;
	};

	const touchStart = ( event ) => {
		const entry = entryFrom( event );
		const touch = event.touches && event.touches[ 0 ];

		if ( ! entry || ! touch ) {
			return;
		}

		const x = touch.clientX;
		const y = touch.clientY;

		window.clearTimeout( pressTimer.current );
		pressTimer.current = window.setTimeout( () => {
			longPressed.current = true;
			onMenu( { ...entry, x, y } );
		}, 500 );
	};

	const touchEnd = ( event ) => {
		window.clearTimeout( pressTimer.current );

		if ( longPressed.current ) {
			longPressed.current = false;

			return;
		}

		const entry = entryFrom( event );

		if ( ! entry ) {
			return;
		}

		const key = entry.kind + ':' + entry.id;
		const now = Date.now();
		const double = lastTap.current.key === key && now - lastTap.current.at < 300;

		lastTap.current = double ? { key: '', at: 0 } : { key, at: now };

		if ( double ) {
			onOpen( entry );
		} else if ( onSelectEntry ) {
			onSelectEntry( entry.kind, entry.id );
		} else if ( 'folder' === entry.kind ) {
			onSelectFolderOnly( entry.id );
		} else {
			onSelectOnly( entry.id );
		}
	};

	const clickProps = {
		onClick: ( event ) => {
			if ( event.target.closest( '.sufm-check, .sufm-more, a, input, [data-sufm-menu], [data-sufm-act]' ) ) {
				return;
			}

			const fileNode = event.target.closest( '[data-sufm-file]' );
			const folderNode = event.target.closest( '[data-sufm-open-folder]' );
			const mods = { shift: event.shiftKey, toggle: event.ctrlKey || event.metaKey };
			const choose = ( kind, id ) => {
				if ( onSelectEntry ) {
					onSelectEntry( kind, id, mods );

					return;
				}

				if ( 'folder' === kind ) {
					( mods.shift || mods.toggle ) ? onToggleFolder( id ) : onSelectFolderOnly( id );

					return;
				}

				if ( mods.shift ) {
					onRange( id );
				} else if ( mods.toggle ) {
					onToggle( id );
				} else {
					onSelectOnly( id );
				}
			};

			if ( folderNode ) {
				choose( 'folder', Number( folderNode.getAttribute( 'data-sufm-open-folder' ) ) );

				return;
			}

			if ( fileNode ) {
				choose( 'file', Number( fileNode.getAttribute( 'data-sufm-file' ) ) );
			}
		},
		onDoubleClick: ( event ) => {
			if ( event.target.closest( '.sufm-check, .sufm-more, a, input, [data-sufm-act]' ) ) {
				return;
			}

			const folderNode = event.target.closest( '[data-sufm-open-folder]' );

			if ( folderNode ) {
				onOpen( { kind: 'folder', id: Number( folderNode.getAttribute( 'data-sufm-open-folder' ) ) } );

				return;
			}

			const node = event.target.closest( '[data-sufm-file]' );
			const file = node ? files.find( ( row ) => row.id === Number( node.getAttribute( 'data-sufm-file' ) ) ) : null;

			if ( file ) {
				onOpen( { kind: 'file', id: file.id, file } );
			}
		},
	};

	const touchProps = { onTouchStart: touchStart, onTouchEnd: touchEnd, onTouchMove: () => window.clearTimeout( pressTimer.current ) };

	const chosen = ( id ) => selection.includes( id );
	const folderChosen = ( id ) => ( folderSelection || [] ).includes( id );
	const desk = desktop;
	const grid = 'grid' === view;
	const table = desktop && ! grid && ! narrow;

	const selectLabel = ( name ) => fill( strings.selectFile || '选择 %s', displayName( name ) );
	const actionLabel = ( name, isFolder ) => fill( isFolder ? ( strings.folderActions || '%s的操作' ) : ( strings.fileActions || '%s的操作' ), name || '' );
	const fileCount = ( count ) => fill( strings.filesCount || '%s 个文件', Number( count ) || 0 );
	const fileProblem = strings.statusPending || '待审核';

	const startDrag = ( event, item ) => {
		if ( ! desk ) {
			return;
		}

		const ids = 'file' === item.kind && selection.includes( item.id ) && selection.length ? selection : [ item.id ];

		setDragging( { kind: item.kind, id: item.id, ids } );
		event.dataTransfer.effectAllowed = editor && 'file' === item.kind ? 'copy' : 'move';
		event.dataTransfer.setData( 'text/plain', String( item.id ) );

		if ( editor && 'file' === item.kind ) {
			document.dispatchEvent( new CustomEvent( 'sufm:drag-files', { detail: { targets: ids.map( ( id ) => ( { id } ) ) } } ) );
		}
	};

	const dragOver = ( event, folderId ) => {
		if ( ! dragging || ( 'folder' === dragging.kind && dragging.id === folderId ) ) {
			return;
		}

		event.preventDefault();
		event.dataTransfer.dropEffect = 'move';
		setOverFolder( folderId );
	};

	const drop = ( event, folderId ) => {
		if ( ! dragging ) {
			return;
		}

		event.preventDefault();
		setOverFolder( 0 );
		onDropItem( dragging, folderId );
		setDragging( null );
	};

	const dragEnd = () => {
		setDragging( null );
		setOverFolder( 0 );

		if ( editor ) {
			document.dispatchEvent( new CustomEvent( 'sufm:drag-end' ) );
		}
	};

	const checkbox = ( file ) => (
		<input
			type="checkbox"
			className="sufm-check"
			checked={ chosen( file.id ) }
			disabled={ Boolean( file.locked ) }
			onChange={ ( event ) => onToggle( file.id, { shift: event.shiftKey, checked: event.target.checked } ) }
			aria-label={ selectLabel( file.name ) }
		/>
	);

	if ( loading && ! files.length && ! folders.length ) {
		return <Skeleton />;
	}

	if ( ! files.length && ! ( desk && folders.length ) ) {
		return <Empty strings={ strings } search={ search } filter={ filter } folder={ folder } onUpload={ onUpload } onBack={ onBack } />;
	}

	const folderArt = <FolderArt />;

	const folderRow = ( item ) => (
		<div
			key={ 'folder-' + item.id }
			className={ 'sufm-folder sufm-folder-row' + ( folderChosen( item.id ) ? ' is-selected' : '' ) + ( overFolder === item.id ? ' is-drop-target' : '' ) }
			role="button"
			tabIndex={ 0 }
			data-sufm-open-folder={ item.id }
			data-sufm-drag={ desk && ! item.locked ? 'folder' : undefined }
			draggable={ desk && ! item.locked }
			onDragStart={ ( event ) => startDrag( event, { kind: 'folder', id: item.id } ) }
			onDragEnd={ dragEnd }
			onDragOver={ ( event ) => dragOver( event, item.id ) }
			onDragLeave={ () => setOverFolder( 0 ) }
			onDrop={ ( event ) => drop( event, item.id ) }
			onKeyDown={ ( event ) => {
				if ( ' ' === event.key ) {
					event.preventDefault();
					if ( onSelectEntry ) { onSelectEntry( 'folder', item.id, { toggle: event.ctrlKey || event.metaKey } ); } else { onToggleFolder( item.id ); }
				} else if ( 'Enter' === event.key ) {
					onOpen( { kind: 'folder', id: item.id } );
				}
			} }
		>
			<span className="sufm-row-check" />
			<span className="sufm-cell-name">
				{ folderArt }
				<span className="sufm-cell-text">
					<span className="sufm-folder-name">{ item.name }</span>
					<span className="sufm-cell-sub">{ fileCount( item.total ?? item.count ) }</span>
				</span>
			</span>
			<span className="sufm-cell-size">{ item.bytes > 0 ? bytes( item.bytes ) : '—' }</span>
			<span className="sufm-cell-date">{ dateLabel( item.updated_at ) }</span>
			<span className="sufm-row-side">
				<button type="button" className="sufm-more" aria-label={ actionLabel( item.name, true ) } aria-haspopup="true" onClick={ ( event ) => onMenu( { kind: 'folder', id: item.id, x: event.clientX, y: event.clientY } ) }>
					<svg className="sufm-icon" aria-hidden="true"><use href="#sufm-i-dots" /></svg>
				</button>
			</span>
		</div>
	);

	const narrowRow = ( file ) => (
		<div
			key={ file.id }
			className={ 'sufm-row' + ( chosen( file.id ) ? ' is-selected' : '' ) }
			data-sufm-file={ file.id }
			data-sufm-drag={ desk && ! file.locked ? 'file' : undefined }
			draggable={ desk && ! file.locked }
			onDragStart={ ( event ) => startDrag( event, { kind: 'file', id: file.id } ) }
			onDragEnd={ dragEnd }
		>
			<span className="sufm-row-check">{ checkbox( file ) }</span>
			<FileMark file={ file } icons={ icons } strings={ strings } />
			<span className="sufm-row-text">
				<span className="sufm-row-name" title={ file.name } role="button" tabIndex={ 0 } onKeyDown={ ( event ) => { if ( 'Enter' === event.key ) { onOpen( { kind: 'file', id: file.id, file } ); } } }>{ displayName( file.name ) }</span>
				<span className="sufm-row-meta">
					{ bytes( file.bytes ) }<i>·</i>{ dateLabel( file.created_at ) }<i>·</i>{ file.locked ? fileProblem : shortType( file.mime, strings ) }
					{ file.folder ? <><i>·</i><span className="sufm-in-folder">{ file.folder }</span></> : null }
				</span>
			</span>
			<span className="sufm-row-side">
				<button type="button" className="sufm-more" aria-label={ actionLabel( file.name, false ) } aria-haspopup="menu" onClick={ ( event ) => onMenu( { kind: 'file', id: file.id, file, x: event.clientX, y: event.clientY } ) }>
					<svg className="sufm-icon" aria-hidden="true"><use href="#sufm-i-dots" /></svg>
				</button>
			</span>
		</div>
	);

	const deskRow = ( file ) => (
		<div
			key={ file.id }
			className={ 'sufm-row' + ( chosen( file.id ) ? ' is-selected' : '' ) }
			data-sufm-file={ file.id }
			data-sufm-drag={ desk && ! file.locked ? 'file' : undefined }
			draggable={ desk && ! file.locked }
			onDragStart={ ( event ) => startDrag( event, { kind: 'file', id: file.id } ) }
			onDragEnd={ dragEnd }
		>
			<span className="sufm-row-check">{ checkbox( file ) }</span>
			<span className="sufm-cell-name">
				<FileMark file={ file } icons={ icons } strings={ strings } />
				<span className="sufm-cell-text">
					<span className="sufm-row-name" title={ file.name } role="button" tabIndex={ 0 } onKeyDown={ ( event ) => { if ( 'Enter' === event.key ) { onOpen( { kind: 'file', id: file.id, file } ); } } }>{ displayName( file.name ) }</span>
					{ file.locked
						? <span className="sufm-cell-sub is-warn">{ fileProblem }，{ strings.folderLocked || '暂不可操作' }</span>
						: ( file.folder ? <span className="sufm-cell-sub sufm-in-folder">{ file.folder }</span> : null ) }
				</span>
			</span>
			<span className="sufm-cell-size">{ file.locked ? '—' : bytes( file.bytes ) }</span>
			<span className="sufm-cell-date">{ dateLabel( file.created_at ) }</span>
			<span className="sufm-row-side">
				<button type="button" className="sufm-more" aria-label={ actionLabel( file.name, false ) } aria-haspopup="menu" onClick={ ( event ) => onMenu( { kind: 'file', id: file.id, file, x: event.clientX, y: event.clientY } ) }>
					<svg className="sufm-icon" aria-hidden="true"><use href="#sufm-i-dots" /></svg>
				</button>
			</span>
		</div>
	);

	const card = ( file ) => (
		<article
			key={ file.id }
			className={ 'sufm-file-card' + ( chosen( file.id ) ? ' is-selected' : '' ) }
			data-sufm-file={ file.id }
			data-sufm-drag={ desk && ! file.locked ? 'file' : undefined }
			draggable={ desk && ! file.locked }
			onDragStart={ ( event ) => startDrag( event, { kind: 'file', id: file.id } ) }
			onDragEnd={ dragEnd }
		>
			<label className="sufm-grid-check">{ checkbox( file ) }</label>
			<div className="sufm-grid-preview">
				<FileMark file={ file } icons={ icons } strings={ strings } />
			</div>
			<span className="sufm-grid-name" title={ file.name } role="button" tabIndex={ 0 } onKeyDown={ ( event ) => { if ( 'Enter' === event.key ) { onOpen( { kind: 'file', id: file.id, file } ); } } }>{ displayName( file.name ) }</span>
			<span className="sufm-grid-sub">
				{ file.locked ? fileProblem : bytes( file.bytes ) }
				<i>·</i>{ dateLabel( file.created_at ) }
				{ file.folder ? <><i>·</i>{ file.folder }</> : null }
			</span>
			<button type="button" className="sufm-more sufm-grid-more" aria-label={ actionLabel( file.name, false ) } aria-haspopup="menu" onClick={ ( event ) => onMenu( { kind: 'file', id: file.id, file, x: event.clientX, y: event.clientY } ) }>
				<svg className="sufm-icon" aria-hidden="true"><use href="#sufm-i-dots" /></svg>
			</button>
		</article>
	);

	const tile = ( item ) => (
		<article
			key={ 'folder-' + item.id }
			className={ 'sufm-file-card sufm-folder-tile' + ( folderChosen( item.id ) ? ' is-selected' : '' ) + ( overFolder === item.id ? ' is-drop-target' : '' ) }
			role="button"
			tabIndex={ 0 }
			data-sufm-open-folder={ item.id }
			data-sufm-drag={ desk && ! item.locked ? 'folder' : undefined }
			draggable={ desk && ! item.locked }
			onDragStart={ ( event ) => startDrag( event, { kind: 'folder', id: item.id } ) }
			onDragEnd={ dragEnd }
			onDragOver={ ( event ) => dragOver( event, item.id ) }
			onDragLeave={ () => setOverFolder( 0 ) }
			onDrop={ ( event ) => drop( event, item.id ) }
			onKeyDown={ ( event ) => { if ( 'Enter' === event.key ) { onOpen( { kind: 'folder', id: item.id } ); } } }
		>
			<span className="sufm-folder-tile-art" aria-hidden="true">{ folderArt }</span>
			<span className="sufm-folder-name sufm-folder-tile-name">{ item.name }</span>
			<span className="sufm-grid-sub">{ fileCount( item.total ?? item.count ) }{ item.bytes > 0 ? ' · ' + bytes( item.bytes ) : '' }</span>
			<button type="button" className="sufm-more sufm-grid-more" aria-label={ actionLabel( item.name, true ) } aria-haspopup="true" onClick={ ( event ) => { event.stopPropagation(); onMenu( { kind: 'folder', id: item.id, x: event.clientX, y: event.clientY } ); } }>
				<svg className="sufm-icon" aria-hidden="true"><use href="#sufm-i-dots" /></svg>
			</button>
		</article>
	);

	const head = ( wideCols ) => (
		<div className="sufm-list-head" key="head">
			<span className="sufm-head-name">{ strings.sortName || '文件名' }</span>
			{ wideCols ? <span className="sufm-head-size">{ strings.sortSize || '文件大小' }</span> : null }
			{ wideCols ? <span className="sufm-head-date">{ strings.sortDate || '上传时间' }</span> : null }
			<span className="sufm-head-side">{ strings.actions || '操作' }</span>
		</div>
	);

	let body;

	if ( grid ) {
		body = (
			<div className="sufm-cards" { ...touchProps } { ...clickProps }>
				{ desk ? folders.map( tile ) : null }
				{ files.map( card ) }
			</div>
		);
	} else if ( table ) {
		body = (
			<div className="sufm-list sufm-list-desk" { ...touchProps } { ...clickProps }>
				{ head( true ) }
				{ folders.map( folderRow ) }
				{ files.map( deskRow ) }
			</div>
		);
	} else {
		body = (
			<div className="sufm-list" { ...touchProps } { ...clickProps }>
				{ head( false ) }
				{ files.map( narrowRow ) }
			</div>
		);
	}

	return (
		<>
			{ body }
			{ hasMore ? (
				<div className="sufm-more-wrap">
					<button type="button" className="sufm-btn sufm-btn-sm" onClick={ onMore }>{ strings.loadMore || '加载更多' }</button>
				</div>
			) : null }
		</>
	);
}
