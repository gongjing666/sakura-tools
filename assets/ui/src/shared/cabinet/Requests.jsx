/**
 * 删除申请列表。
 *
 * 最新一条用卡片展示，其余压缩成列表行；同一时间只展开一张卡片。
 * 结构与 class 延续 assets/userfiles.css 里的 .sufm-request*。
 *
 * @package Sakura_Image_Optimizer
 */

import { useEffect, useState } from 'react';
import { bytes } from './format.js';

const STATUS = {
	pending_review: [ 'statusPending', '待审核' ],
	approved: [ 'statusApproved', '已批准' ],
	rejected: [ 'statusRejected', '已驳回' ],
	withdrawn: [ 'statusWithdrawn', '已撤回' ],
	revoked: [ 'statusRevoked', '已撤销' ],
	needs_review: [ 'statusNeedsReview', '需核实' ],
	queued: [ 'statusQueued', '排队中' ],
	executing: [ 'statusExecuting', '执行中' ],
	completed: [ 'statusCompleted', '已完成' ],
	partial_failed: [ 'statusPartialFailed', '部分失败' ],
	failed: [ 'statusFailed', '失败' ],
	stopped: [ 'statusStopped', '已停止' ],
	done: [ 'statusCompleted', '已清理' ],
	purged: [ 'statusCompleted', '已清理' ],
	deleting: [ 'statusExecuting', '删除中' ],
	skipped: [ 'statusUnknown', '已跳过' ],
	active: [ 'statusPending', '正常' ],
};

const QUIET = [ 'withdrawn', 'rejected', 'revoked', 'stopped' ];
const NEEDS_APPROVAL = [ 'pending_review', 'needs_review' ];

function fill( template, value ) {
	return String( template == null ? '' : template ).replace( '%s', String( value ) );
}

function label( status, strings ) {
	const row = STATUS[ status ];

	return row ? ( strings[ row[ 0 ] ] || row[ 1 ] ) : status;
}

function date( value ) {
	return String( value || '' ).slice( 0, 10 ) || '—';
}

function orderedRows( rows ) {
	return ( Array.isArray( rows ) ? rows : [] ).slice().sort( ( left, right ) => {
		const byDate = String( right.created_at || '' ).localeCompare( String( left.created_at || '' ) );

		return 0 !== byDate ? byDate : Number( right.id ) - Number( left.id );
	} );
}

function statusMeta( row, strings ) {
	// 主动撤回/驳回/撤销/停止是终态，不应再显示“尚未批准”。
	if ( QUIET.includes( row.status ) ) {
		return label( row.status, strings );
	}

	if ( row.approval_revision ) {
		return fill( strings.requestApproval || '授权修订 %s', row.approval_revision );
	}

	if ( row.status && ! NEEDS_APPROVAL.includes( row.status ) ) {
		return label( row.status, strings );
	}

	return strings.requestNotApproved || '尚未批准';
}

function countsLabel( row, strings ) {
	return String( strings.requestCounts || '%s 项 · %s' )
		.replace( '%s', String( row.item_count || 0 ) )
		.replace( '%s', bytes( row.bytes ) );
}

/**
 * 展开的卡片详情。
 *
 * @param {Object} props 属性。
 * @return {JSX.Element} 卡片。
 */
function RequestCard( { row, strings, onWithdraw } ) {
	const quiet = QUIET.includes( row.status );
	const items = row.items || [];

	return (
		<article className="sufm-request is-expanded" data-status={ row.status }>
			<div className="sufm-request-main">
				<header className="sufm-request-head">
					<span className="sufm-request-id">{ fill( strings.requestCardTitle || '删除申请 #%s', row.id ) }</span>
					<span className="sufm-request-status" data-status={ row.status }>{ label( row.status, strings ) }</span>
				</header>
				{ row.reason ? <p className="sufm-request-reason"><b>{ strings.requestReasonLabel || '理由' }</b>{ row.reason }</p> : null }
				{ items.length ? (
					<ul className="sufm-request-items">
						{ items.map( ( item, index ) => {
							const isFolder = 'folder' === item.type;
							const name = item.name || ( isFolder ? '文件夹 #' + item.object_id : '文件 #' + item.object_id );

							return (
								<li key={ row.id + '-' + index } className="sufm-request-item">
									<span className={ 'sufm-request-item-icon' + ( isFolder ? ' is-folder' : '' ) }>
										<svg className="sufm-icon" aria-hidden="true"><use href={ '#sufm-i-' + ( isFolder ? 'folder' : 'file-text' ) } /></svg>
									</span>
									<span className="sufm-request-item-name" title={ name }>{ name }</span>
									<span className="sufm-request-item-state" data-state={ quiet ? 'cancelled' : item.state }>{ quiet ? ( strings.requestNotDeleted || '未删除' ) : label( item.state, strings ) }</span>
								</li>
							);
						} ) }
					</ul>
				) : null }
			</div>
			<aside className="sufm-request-aside">
				<time className="sufm-request-date">{ date( row.created_at ) }</time>
				<span className="sufm-request-count">{ countsLabel( row, strings ) }</span>
				<span className="sufm-request-meta">{ statusMeta( row, strings ) }</span>
				{ 'pending_review' === row.status && onWithdraw ? (
					<div className="sufm-request-actions">
						<button type="button" className="sufm-btn sufm-btn-sm sufm-btn-ghost" onClick={ () => onWithdraw( row.id ) }>{ strings.withdraw || '撤回申请' }</button>
					</div>
				) : null }
			</aside>
		</article>
	);
}

/**
 * 折叠后的紧凑列表行。
 *
 * @param {Object} props 属性。
 * @return {JSX.Element} 列表行。
 */
function RequestLine( { row, strings, onExpand } ) {
	const title = fill( strings.requestCardTitle || '删除申请 #%s', row.id );
	const reason = row.reason || countsLabel( row, strings );

	return (
		<button
			type="button"
			className="sufm-request-row"
			data-status={ row.status }
			aria-expanded="false"
			title={ title }
			onClick={ onExpand }
		>
			<span className="sufm-request-row-id">#{ row.id }</span>
			<span className="sufm-request-status" data-status={ row.status }>{ label( row.status, strings ) }</span>
			<span className="sufm-request-row-sub" title={ reason }>{ reason }</span>
			<span className="sufm-request-row-meta">{ date( row.created_at ) } · { countsLabel( row, strings ) }</span>
			<svg className="sufm-request-row-chev" viewBox="0 0 16 16" aria-hidden="true" focusable="false">
				<path d="M3.8 6.2 8 10.4l4.2-4.2" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
			</svg>
		</button>
	);
}

/**
 * 申请列表本体。
 *
 * @param {Object} props 属性。
 * @return {JSX.Element} 元素。
 */
export default function Requests( { rows = [], total = 0, loading = false, strings = {}, onWithdraw, onMore, onBack } ) {
	const ordered = orderedRows( rows );
	const [ expanded, setExpanded ] = useState( () => ( ordered.length ? ordered[ 0 ].id : null ) );

	useEffect( () => {
		if ( ! ordered.length ) {
			setExpanded( null );
			return;
		}

		setExpanded( ( current ) => ( ordered.some( ( row ) => row.id === current ) ? current : ordered[ 0 ].id ) );
	}, [ rows ] );

	if ( ! rows.length ) {
		return (
			<div className="sufm-empty">
				<svg className="sufm-icon" aria-hidden="true"><use href="#sufm-i-file-text" /></svg>
				<p><b>{ loading ? ( strings.loading || '正在加载申请…' ) : ( strings.requestsEmptyTitle || '还没有删除申请' ) }</b></p>
				<p>{ strings.requestsEmptyHint || '在文件或文件夹菜单中选择“申请删除”，填写原因后提交管理员。' }</p>
				<button type="button" className="sufm-btn sufm-btn-sm" onClick={ onBack }>{ strings.allFiles || '回到全部文件' }</button>
			</div>
		);
	}

	return (
		<>
			<div className="sufm-requests">
				{ ordered.map( ( row ) => (
					row.id === expanded
						? <RequestCard key={ row.id } row={ row } strings={ strings } onWithdraw={ onWithdraw } />
						: <RequestLine key={ row.id } row={ row } strings={ strings } onExpand={ () => setExpanded( row.id ) } />
				) ) }
			</div>
			{ strings.requestHelp ? <p className="sufm-requests-help sufm-hint sufm-muted">{ strings.requestHelp }</p> : null }
			{ total > rows.length ? (
				<div className="sufm-more-wrap">
					<button type="button" className="sufm-btn sufm-btn-sm" onClick={ onMore }>{ strings.loadMore || '加载更多' }</button>
				</div>
			) : null }
		</>
	);
}
