/**
 * 文件柜外壳：前台「文件管理」的静态骨架。
 *
 * 结构与 includes/views/userfiles-tab.php 逐字对应：容量卡 + 配额警示条 +
 * 文件管理卡（命令带 / 工具栏 / 面包屑 / 提示条 / 拖放区 / 页脚），中间的
 * `.sufm-files` 留给 List.jsx 渲染四种分支。class 一个都不改 ——
 * assets/userfiles.css 是既有的、不可改的样式表，只有 DOM 与它一一对应才有样式。
 *
 * 边界：
 * - 不渲染 `.sufm` 根。根（`sufm sufm-style-{mac|windows}` + `sufm-accent-*`）
 *   由调用方包在外面：`.sufm-dialog` / `.sufm-toast` / `.sufm-queue` 这些浮层
 *   也必须落在根里（`--sufm-*` 变量只定义在 `.sufm` 上）。
 * - 不发请求、不读 window.sufmData；数据走 props，交互走回调。
 * - 图标 sprite 在这里渲染一次（所有图标都是 `<use href="#sufm-i-*">`）。
 * - `data-sufm-*` 钩子原样保留：CSS 里有 47 条属性选择器依赖它们，宿主也可以
 *   继续用事件委托接动作。
 *
 * 文案约定：优先用 Tab.php strings() 里同义的键（服务端文案只有一个出处），
 * 没有对应键的沿用前台原字面量。
 *
 * @package Sakura_Image_Optimizer
 */

import { Fragment, useEffect, useRef, useState } from 'react';
import { bytes } from './format.js';
import Sprite from './Sprite.jsx';

/**
 * 桌面三段式布局的断点，与 CSS 的 `@media (min-width: 1200px)` 对齐。
 */
const DESK_QUERY = '(min-width: 1200px)';

/**
 * 类型页签的固定顺序与文案键（与 PHP 骨架的七个按钮一致）。
 */
const TAB_LIST = [
	{ id: 'all', key: 'allFiles', label: '全部文件' },
	{ id: 'image', key: 'images', label: '图片' },
	{ id: 'document', key: 'documents', label: '文档' },
	{ id: 'archive', key: 'archives', label: '压缩包' },
	{ id: 'video', key: 'videos', label: '视频' },
	{ id: 'audio', key: 'audio', label: '音频' },
	{ id: 'requests', key: 'requests', label: '删除申请' },
];

/**
 * 批量条按钮的固定顺序；`folderOnly` 只在子目录里出现，`frontOnly` 是前台独有
 * （编辑器内嵌的 compact 宿主没有「申请删除」）。
 */
const BATCH_LIST = [
	{ id: 'pick', key: 'pickSelected', label: '选中', pickerOnly: true },
	{ id: 'insert', key: 'insertSelected', label: '插入到正文', editorOnly: true },
	{ id: 'up', key: 'batchUp', label: '移到上一级', folderOnly: true },
	{ id: 'move', key: 'batchMove', label: '移动到' },
	{ id: 'copy', key: 'batchCopy', label: '复制链接' },
	{ id: 'delete', key: 'batchDelete', frontOnly: true },
	{ id: 'cancel', key: 'batchCancel', label: '取消选择' },
];

/**
 * 日期只取前 10 位（服务端给的是 `Y-m-d H:i:s`）。
 *
 * @param {string} value 日期串。
 * @return {string} 日期或占位符。
 */
export function dateLabel( value ) {
	return value ? String( value ).slice( 0, 10 ) : '—';
}

/**
 * 替换模板里的第一个 `%s`（服务端文案用这种占位）。
 *
 * @param {string} template 带 `%s` 的模板。
 * @param {*}      value    替换值。
 * @return {string} 结果串。
 */
export function format( template, value ) {
	return String( template == null ? '' : template ).replace( '%s', String( value ) );
}

/**
 * 是否桌面三段式布局。
 *
 * 调用方给了 `look.desk` 就照用（布局由宿主决定），没给才自己订阅视口；
 * compact 宿主恒为 false —— 前台脚本里 compact 会把 deskMedia 置空。
 *
 * @param {Object} look 外观与布局标记。
 * @return {boolean} 是否桌面布局。
 */
export function useDeskLayout( look ) {
	const given = look && 'boolean' === typeof look.desk ? look.desk : null;
	const [ matches, setMatches ] = useState( false );

	useEffect( () => {
		if ( null !== given || 'undefined' === typeof window || ! window.matchMedia ) {
			return undefined;
		}

		const media = window.matchMedia( DESK_QUERY );
		const sync = () => setMatches( media.matches );

		sync();
		media.addEventListener( 'change', sync );

		return () => media.removeEventListener( 'change', sync );
	}, [ given ] );

	if ( look && look.compact ) {
		return false;
	}

	return null === given ? matches : given;
}

/**
 * 一个 sprite 图标（symbol 由 Sprite 渲染）。
 *
 * @param {Object} props      组件属性。
 * @param {string} props.name symbol 名，不含 `sufm-i-` 前缀。
 * @return {JSX.Element} svg 元素。
 */
export function Icon( { name } ) {
	return (
		<svg className="sufm-icon" aria-hidden="true">
			<use href={ '#sufm-i-' + name } />
		</svg>
	);
}

/**
 * 内联容量计：前台放在 `.sufm-toolbar-main` 里，compact 宿主放进 `.sufm-brand`。
 *
 * @param {Object} props 组件属性。
 * @return {JSX.Element} 容量计。
 */
function Meter( props ) {
	const percent = Number( props.percent ) || 0;

	return (
		<span className="sufm-meter">
			<span className="sufm-meter-label">
				<b id="sufm-used-mini">{ bytes( props.used ) }</b>
				<i>{ ' / ' }</i>
				<span id="sufm-quota-mini">{ bytes( props.total ) }</span>
			</span>
			<span
				className={ 'sufm-meter-track' + ( percent >= 80 ? ' is-warning' : '' ) }
				id="sufm-track-mini"
				role="progressbar"
				aria-label={ props.label }
				aria-valuemin="0"
				aria-valuemax="100"
				aria-valuenow={ percent }
			>
				<i id="sufm-progress-mini" style={ { width: percent + '%' } } />
			</span>
		</span>
	);
}

/**
 * 没传 tabs 时的默认页签；compact 宿主没有「删除申请」。
 *
 * @param {Object}  strings 服务端文案。
 * @param {boolean} compact 是否 compact 宿主。
 * @return {Array} 页签数组。
 */
function defaultTabs( strings, compact ) {
	return TAB_LIST
		.filter( ( tab ) => ! ( compact && 'requests' === tab.id ) )
		.map( ( tab ) => ( { id: tab.id, label: strings[ tab.key ] || tab.label } ) );
}

/**
 * 这次拖拽带的是操作系统文件（而不是行拖拽）。
 *
 * @param {Event} event 拖拽事件。
 * @return {boolean} 是否文件拖入。
 */
function hasFiles( event ) {
	const types = event.dataTransfer && event.dataTransfer.types;

	if ( ! types ) {
		return false;
	}

	return Array.from( types ).includes( 'Files' );
}

/**
 * 文件柜外壳。
 *
 * @param {Object} props 组件属性（见 cabinet-views.md 的 Shell 契约）。
 * @return {JSX.Element} 容量卡 + 文件管理卡。
 */
export default function Shell( props ) {
	const strings = props.strings || {};
	const look = props.look || {};
	const quota = props.quota || {};
	const counts = props.counts || {};
	const compact = Boolean( look.compact );
	const desk = useDeskLayout( look );
	const tabs = Array.isArray( props.tabs ) && props.tabs.length ? props.tabs : defaultTabs( strings, compact );
	const filter = props.filter || 'all';
	const view = props.view || 'list';
	const search = 'string' === typeof props.search ? props.search : '';
	const breadcrumb = Array.isArray( props.breadcrumb ) ? props.breadcrumb : [];
	const scope = props.scope || 'folder';
	const folder = Number( props.folder ) || 0;
	const selectionCount = Number( props.selectionCount ) || 0;
	const total = Number( quota.total ) || 0;
	const used = Number( quota.used ) || 0;
	const free = Math.max( 0, total - used );
	const loaded = null !== quota.total && undefined !== quota.total;
	const percent = total > 0 ? Math.min( 100, Math.round( ( used / total ) * 100 ) ) : 0;
	const warning = percent >= 80;
	const overQuota = Boolean( quota.over ) || ( total > 0 && used >= total );
	const quotaText = strings.quotaExceeded || '已使用容量超过上限，请联系网站管理员扩容或删除多余文件！';
	const requestCount = Number( counts.pending ) || 0;
	const countLabel = counts.label || format( strings.filesCount || '%s 个文件', Number( counts.files ) || 0 );
	const storageCount = format( strings.filesCount || '%s 个文件', undefined !== quota.files ? quota.files : counts.files || 0 );
	const alertMessage = 'string' === typeof props.alert ? props.alert : ( props.alert && props.alert.message ) || '';
	const selectable = Number( props.selectable ?? counts.selectable ?? counts.files ) || 0;
	const allPicked = selectable > 0 && selectionCount >= selectable;
	const fileInput = useRef( null );
	const searchInput = useRef( null );
	const [ draft, setDraft ] = useState( search );
	const [ over, setOver ] = useState( false );

	useEffect( () => {
		setDraft( search );
	}, [ search ] );

	const actions = ( Array.isArray( props.batchActions ) ? props.batchActions : BATCH_LIST )
		.filter( ( action ) => ! ( action.pickerOnly && ! ( props.look && props.look.picker ) ) )
		.filter( ( action ) => ! ( action.editorOnly && ! ( props.look && props.look.editor ) ) )
		.filter( ( action ) => ! ( action.frontOnly && compact ) )
		.filter( ( action ) => ! ( action.folderOnly && folder <= 0 ) )
		.map( ( action ) => ( { id: action.id, label: action.label || strings[ action.key ] || action.id } ) );

	const showBatch = selectionCount > 0 && false !== props.batchActions && actions.length > 0;
	const activeTab = tabs.find( ( tab ) => tab.id === filter );
	const scopeLabel = search
		? ( strings.searchScope || '搜索' ) + '「' + search + '」'
		: ( activeTab && activeTab.label ) || strings.allFiles || '全部文件';

	const changeView = ( next ) => {
		if ( props.onView ) {
			props.onView( next );
		}
	};

	const enterFolder = ( id ) => {
		if ( props.onEnterFolder ) {
			props.onEnterFolder( id );
		}
	};

	const goRoot = () => {
		if ( props.onGoRoot ) {
			props.onGoRoot();
		}
	};

	const toggleAll = () => {
		if ( allPicked && props.onClearSelection ) {
			props.onClearSelection();
			return;
		}

		if ( props.onSelectAll ) {
			props.onSelectAll();
		}
	};

	const runBatch = ( id ) => {
		if ( 'cancel' === id && props.onClearSelection ) {
			props.onClearSelection();

			return;
		}

		if ( props.onBatch ) {
			props.onBatch( id );
		}
	};

	const changeSearch = ( value ) => {
		setDraft( value );

		if ( props.onSearch ) {
			props.onSearch( value );
		}
	};

	const clearSearch = ( event ) => {
		event.preventDefault();
		event.stopPropagation();

		if ( '' === draft ) {
			return;
		}

		changeSearch( '' );

		if ( searchInput.current ) {
			searchInput.current.focus();
		}
	};

	const escapeSearch = ( event ) => {
		if ( 'Escape' === event.key && '' !== draft ) {
			event.stopPropagation();
			changeSearch( '' );
		}
	};

	const openPicker = () => {
		if ( ! props.canUpload ) {
			return;
		}

		if ( fileInput.current ) {
			fileInput.current.click();
		}
	};

	const pickedFiles = ( event ) => {
		const picked = event.target.files ? Array.from( event.target.files ) : [];

		if ( picked.length && props.onFilesPicked ) {
			props.onFilesPicked( picked );
		}

		event.target.value = '';
	};

	const dragOver = ( event ) => {
		if ( ! hasFiles( event ) ) {
			return;
		}

		event.preventDefault();
		setOver( true );
	};

	const dragLeave = ( event ) => {
		if ( ! hasFiles( event ) ) {
			return;
		}

		setOver( false );
	};

	const dropFiles = ( event ) => {
		if ( ! hasFiles( event ) ) {
			return;
		}

		event.preventDefault();
		setOver( false );

		if ( props.onDropFiles && event.dataTransfer && event.dataTransfer.files ) {
			props.onDropFiles( Array.from( event.dataTransfer.files ) );
		}
	};

	return (
		<>
			<Sprite />

			<section className="sufm-card sufm-storage" aria-labelledby="sufm-title">
				<div className="sufm-storage-head">
					<div className="sufm-storage-title">
						<span className="sufm-storage-icon" aria-hidden="true"><Icon name="folder" /></span>
						<div>
							<h2 id="sufm-title">{ strings.managerTitle || '文件管理' }</h2>
							<p>{ strings.managerSubtitle || '整理你的文件，让每一份灵感井井有条' }</p>
						</div>
					</div>
					<span className="sufm-badge">{ strings.mySpace || '我的空间' }</span>
				</div>

				<div className="sufm-space-info">
					<div className="sufm-space-used">
						<strong id="sufm-used">{ loaded ? bytes( used ) : '—' }</strong>
						<span className="sufm-muted">
							{ ' / ' }
							<span id="sufm-quota">{ loaded ? bytes( total ) : '—' }</span>
						</span>
					</div>
					<div className="sufm-space-free">
						{ strings.remaining || '剩余' }
						{ ' ' }
						<b id="sufm-free">{ loaded ? bytes( free ) : '—' }</b>
					</div>
				</div>

				<div
					className={ 'sufm-track' + ( warning ? ' is-warning' : '' ) }
					id="sufm-track"
					role="progressbar"
					aria-label={ strings.usedTrack || '空间已使用' }
					aria-valuemin="0"
					aria-valuemax="100"
					aria-valuenow={ percent }
				>
					<i id="sufm-progress" style={ { width: percent + '%' } } />
				</div>

				<div className="sufm-space-foot">
					<span id="sufm-counts">{ loaded ? storageCount : ( strings.storageLoading || '正在加载空间…' ) }</span>
					<span>{ strings.pendingSpace || '待处理申请仍占用空间' }</span>
				</div>
			</section>

			{ overQuota ? (
				<div className="sufm-quota-warn" id="sufm-quota-warn" role="status">
					<Icon name="shield" />
					<span id="sufm-quota-warn-text">{ quotaText }</span>
				</div>
			) : null }

			<section className="sufm-card sufm-manager" aria-label="文件管理">
				<div className="sufm-head">
					<span className="sufm-brand" aria-hidden="true">
						<span className="sufm-brand-icon"><Icon name="folder" /></span>
						<span className="sufm-brand-title">文件管理</span>
						{ compact ? <Meter used={ used } total={ total } percent={ percent } label={ strings.usedTrack || '空间已使用' } /> : null }
					</span>

					<div className="sufm-tabs" role="tablist" aria-label={ strings.fileTypeLabel || '文件类型' }>
						{ tabs.map( ( tab ) => {
							const on = tab.id === filter;
							const pending = 'requests' === tab.id ? ( undefined !== tab.count ? tab.count : requestCount ) : 0;
							const label = (
								<button
									key={ tab.id }
									type="button"
									className={ 'sufm-tab' + ( 'requests' === tab.id ? ' sufm-trash-tab' : '' ) + ( on ? ' is-active' : '' ) }
									role="tab"
									aria-selected={ on ? 'true' : 'false' }
									tabIndex={ on ? 0 : -1 }
									data-sufm-filter={ tab.id }
									onClick={ props.onFilter ? () => props.onFilter( tab.id ) : undefined }
								>
									{ 'requests' === tab.id ? <Icon name="file-text" /> : null }
									{ 'requests' === tab.id ? <span>{ tab.label }</span> : tab.label }
									{ 'requests' === tab.id && pending > 0 ? <span className="sufm-tab-count" id="sufm-request-count">{ pending }</span> : null }
								</button>
							);

							return label;
						} ) }
					</div>

					<div className="sufm-toolbar">
						<div className="sufm-toolbar-main sufm-upload-right">
							{ compact ? null : <Meter used={ used } total={ total } percent={ percent } label={ strings.usedTrack || '空间已使用' } /> }
							<span className="sufm-toolbar-count" id="sufm-path-count">{ countLabel }</span>
							{ look.canExpand ? (
								<button type="button" className="sufm-btn" id="sufm-space-open" onClick={ props.onSpaceOpen }>{ strings.expand || '扩容' }</button>
							) : null }
							<button
								type="button"
								className="sufm-btn sufm-btn-capacity"
								id="sufm-capacity-open"
								aria-haspopup="dialog"
								aria-controls="sufm-capacity-dialog"
								aria-label="容量详情"
								onClick={ props.onCapacityOpen }
							>
								<Icon name="pie" />
								<span className="sufm-capacity-label">{ strings.capacityLabel || '容量详情' }</span>
							</button>
							<button
								type="button"
								className={ 'sufm-btn sufm-btn-primary' + ( overQuota || ! props.canUpload ? ' is-disabled' : '' ) }
								id="sufm-upload"
								disabled={ overQuota || ! props.canUpload }
								title={ ! props.canUpload ? ( strings.noTypesAllowed || '当前未开放任何文件类型' ) : ( overQuota ? quotaText : undefined ) }
								onClick={ openPicker }
							>
								<Icon name="upload" />
								{ strings.upload || '上传文件' }
							</button>
							<button type="button" className="sufm-btn" id="sufm-new-folder" onClick={ props.onNewFolder }>
								<Icon name="folder-plus" />
								{ strings.newFolder || '新建文件夹' }
							</button>
							<input
								type="file"
								id="sufm-file-input"
								className="sufm-sr-only"
								multiple
								accept={ props.accept }
								ref={ fileInput }
								onChange={ pickedFiles }
							/>
						</div>

						<div className="sufm-toolbar-view">
							<label className="sufm-search">
								<Icon name="search" />
								<input
									type="search"
									id="sufm-search"
									ref={ searchInput }
									value={ draft }
									placeholder={ strings.searchPlaceholder || '搜索我的文件' }
									aria-label={ strings.searchPlaceholder || '搜索我的文件' }
									autoComplete="off"
									onChange={ ( event ) => changeSearch( event.target.value ) }
									onKeyDown={ escapeSearch }
								/>
								{ '' !== draft ? (
									<button
										type="button"
										className="sufm-search-clear"
										data-sufm-search-clear
										aria-label={ strings.clearSearch || '清空搜索' }
										title={ strings.clearSearch || '清空搜索' }
										onClick={ clearSearch }
									>
										<Icon name="x" />
									</button>
								) : null }
							</label>
							<div className="sufm-view" role="group" aria-label={ strings.viewSwitch || '视图切换' }>
								<button
									type="button"
									className={ 'grid' === view ? undefined : 'is-active' }
									data-sufm-view="list"
									aria-label={ strings.listView || '列表视图' }
									aria-pressed={ 'grid' === view ? 'false' : 'true' }
									onClick={ () => changeView( 'list' ) }
								>
									<Icon name="list" />
								</button>
								<button
									type="button"
									className={ 'grid' === view ? 'is-active' : undefined }
									data-sufm-view="grid"
									aria-label={ strings.gridView || '网格视图' }
									aria-pressed={ 'grid' === view ? 'true' : 'false' }
									onClick={ () => changeView( 'grid' ) }
								>
									<Icon name="grid" />
								</button>
							</div>
						</div>
					</div>

					<div className="sufm-path" title={ strings.selectHint || undefined }>
						<nav className="sufm-crumbs" id="sufm-crumbs" aria-label={ strings.currentFolder || '当前位置' }>
							<button type="button" className="sufm-crumb" data-sufm-folder="0" onClick={ goRoot }>
								{ strings.allFiles || '全部文件' }
							</button>
							{ breadcrumb.map( ( item ) => (
								<Fragment key={ 'crumb-' + item.id }>
									<span className="sufm-crumb-sep">/</span>
									<button
										type="button"
										className="sufm-crumb"
										data-sufm-folder={ item.id }
										onClick={ () => enterFolder( item.id ) }
									>
										{ item.name }
									</button>
								</Fragment>
							) ) }
							{ 'all' === scope && ( '' !== search || 'all' !== filter ) ? (
								<Fragment>
									<span className="sufm-crumb-sep">/</span>
									<span className="sufm-crumb is-scope">{ scopeLabel }</span>
								</Fragment>
							) : null }
						</nav>
						<span className="sufm-path-tools">
							{ selectable > 0 ? (
								<button
									type="button"
									className="sufm-btn sufm-btn-sm sufm-select-all"
									data-sufm-select-all
									aria-pressed={ allPicked ? 'true' : 'false' }
									onClick={ toggleAll }
								>
									{ allPicked ? ( strings.selectNoneShort || '取消全选' ) : ( strings.selectAllShort || '全选' ) }
								</button>
							) : null }
						</span>
					</div>

					{ '' !== alertMessage ? (
						<div className="sufm-alert" id="sufm-alert" role="alert">
							<span id="sufm-alert-text">{ alertMessage }</span>
							{ props.onRetry ? (
								<button type="button" className="sufm-btn sufm-btn-sm" id="sufm-alert-retry" onClick={ props.onRetry }>
									{ strings.retry || '重试' }
								</button>
							) : null }
						</div>
					) : null }

					{ showBatch ? (
						<div className="sufm-batch" id="sufm-batch">
							<span id="sufm-batch-label">{ format( strings.selected || '已选择 %s 项', selectionCount ) }</span>
							<div className="sufm-batch-actions">
								{ actions.map( ( action ) => (
									<button
										key={ action.id }
										type="button"
										className="sufm-btn sufm-btn-sm"
										data-sufm-batch={ action.id }
										onClick={ () => runBatch( action.id ) }
									>
										{ action.label }
									</button>
								) ) }
							</div>
						</div>
					) : null }

					{ props.folders ? (
						<div className="sufm-folders" id="sufm-folders">
							{ desk ? null : <button
								type="button"
								className="sufm-fold"
								data-sufm-fold="1"
								aria-expanded={ props.folded ? 'false' : 'true' }
								title={ props.folded ? ( strings.foldersShow || '展开子文件夹' ) : ( strings.foldersHide || '收起子文件夹' ) }
								onClick={ props.onToggleFold }
							>
								<svg className="sufm-fold-chev" viewBox="0 0 16 16" aria-hidden="true" focusable="false">
									<path d="M3.8 6.2 8 10.4l4.2-4.2" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
								</svg>
								<span className="sufm-fold-label">{ strings.foldersToggle || '子文件夹' }</span>
								<span className="sufm-fold-count">{ Number( props.folderCount ) || 0 }</span>
							</button> }
							{ ! desk && props.folded ? null : props.folders }
						</div>
					) : null }
				</div>

				<div className={ 'sufm-files' + ( desk ? ' is-desk-scroll' : '' ) } id="sufm-files" aria-busy={ props.busy ? 'true' : 'false' }>
					{ props.children }
				</div>

				<div
					className={ 'sufm-drop' + ( over ? ' is-over' : '' ) + ( overQuota || ! props.canUpload ? ' is-disabled' : '' ) }
					id="sufm-drop"
					onDragOver={ dragOver }
					onDragLeave={ dragLeave }
					onDrop={ dropFiles }
				>
					<Icon name="upload" />
					<p>
						{ strings.dropHint || '拖拽文件到这里，或' }
						{ ' ' }
						<button type="button" id="sufm-drop-select" onClick={ openPicker }>
							{ strings.pickFiles || '选择文件' }
						</button>
					</p>
					<small>
						{ strings.maxFileLead || '单个文件最大' }
						{ ' ' }
						<span id="sufm-max-file">{ props.maxFileLabel || '—' }</span>
						{ strings.maxFileTail || '，支持图片、文档、压缩包及音视频' }
					</small>
				</div>

				<div className="sufm-filefoot">
					<span className="sufm-filefoot-hint">
						<Icon name="cloud" />
						{ strings.footerNote || '媒体文件可通过链接访问，请勿上传敏感资料' }
					</span>
					<span className="sufm-filefoot-side">
						<span id="sufm-footer-count">{ countLabel }</span>
						<span className="sufm-filefoot-owner">
							<Icon name="shield" />
							{ strings.footerOwner || '文件按账号独立管理，管理员可在网站媒体库中维护。' }
						</span>
					</span>
				</div>
			</section>
		</>
	);
}
