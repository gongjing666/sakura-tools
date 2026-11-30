/**
 * The upload-queue block.
 *
 * Two lists, one owner each: held reservations first (they block every later
 * write for their key, so they outrank everything else), then attachments
 * that failed and are waiting to be resent. Releasing a lock never resends;
 * that stays a separate, explicit action on the row below it.
 */
import { useEffect, useRef, useState } from 'react';
import { Dialog } from '../shared/Dialog.jsx';
import LivePanel from './live.jsx';

/**
 * Substitute positional placeholders (%1$s, %2$s …).
 *
 * The payload keeps gettext's numbered placeholders because the server also
 * writes them for translators; a plain sequential replace would leave the
 * literal %1$s on screen, which is exactly what a naive replace already did.
 *
 * @param {string} text   Template.
 * @param {Array}  values Values in positional order.
 * @return {string} Filled text.
 */
function fill( text, values ) {
	return String( text ).replace( /%(\d+)\$s/g, ( match, index ) => {
		const value = values[ Number( index ) - 1 ];

		return value === undefined ? match : String( value );
	} );
}

/**
 * One held reservation.
 *
 * @param {Object}   props        Props.
 * @param {Object}   props.row    Held row.
 * @param {Function} props.onAsk  Ask to release this row.
 * @param {Object}   props.strings Payload strings.
 * @return {JSX.Element} Row.
 */
function HeldRow( { row, onAsk, strings } ) {
	const copy = strings.upload || {};

	return (
		<div className="queue-held" data-tone={ row.tone || 'warn' }>
			<div className="queue-held__main">
				<code className="queue-held__key" title={ row.key }>{ row.key }</code>
				<div className="queue-held__meta">
					<span className="badge badge--warn">{ row.state_label }</span>
					<span>{ row.action_label } · { row.created_label }</span>
				</div>
				{ row.error ? <p className="queue-held__error">{ row.error }</p> : null }
			</div>
			<div className="queue-held__actions">
				{ row.releasable ? (
					<button
						type="button"
						className="btn btn--ghost btn--small"
						onClick={ () => onAsk( row ) }
					>
						{ copy.release || '已确认停止，解除' }
					</button>
				) : (
					<span className="queue-held__note">{ copy.inflightHint || '仍在执行中，等它自己结束' }</span>
				) }
			</div>
		</div>
	);
}

/**
 * Upload block.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.upload   Upload snapshot.
 * @param {Object}   props.strings  Payload strings.
 * @param {Function} props.onRelease Release one held row.
 * @param {Function} props.onRetry   Re-send one attachment.
 * @param {string}   props.busy     Busy action name.
 * @return {JSX.Element} Block.
 */
export default function UploadQueue( { upload, strings, onRelease, onRetry, busy, upPerPage, onUploadPage, onUploadPerPage, onUploadFilter, onUploadSearch, onUploadType, onUploadDays, auto, onToggleAuto, onRefresh, baseline, selected, onToggle, onToggleAll, onUploadSort, onUploadRetry, exportHref } ) {
	const copy = strings.upload || {};
	const held = upload.held || [];
	const failed = upload.failed || [];
	const activity = upload.activity || {};
	const counts = upload.counts || {};
	const selectedMap = {};
	( selected || [] ).forEach( ( id ) => {
		selectedMap[ id ] = true;
	} );

	const rows = activity.rows || [];
	const visibleSelected = rows.filter( ( row ) => selectedMap[ row.id ] );
	const allChecked = rows.length > 0 && visibleSelected.length === rows.length;
	const someChecked = visibleSelected.length > 0 && visibleSelected.length < rows.length;
	const selectAllRef = useRef( null );

	useEffect( () => {
		if ( selectAllRef.current ) {
			selectAllRef.current.indeterminate = someChecked;
		}
	}, [ someChecked ] );

	const activeSort = activity.sort || { key: '', dir: 'desc' };
	// Only rows still worth re-sending: failed, not superseded, with an attachment.
	const retryableSelected = visibleSelected.filter( ( row ) => row.result !== 'ok' && ! row.superseded && row.attachment_id );

	// Clicking a header sorts ascending; clicking the active one flips direction,
	// matching the delete queue's behaviour.
	const sortableHead = ( key, label ) => (
		<th scope="col" aria-sort={ activeSort.key === key ? ( 'asc' === activeSort.dir ? 'ascending' : 'descending' ) : 'none' }>
			<button
				type="button"
				className="table__sort"
				disabled={ !! busy }
				onClick={ () => onUploadSort( key, activeSort.key === key && 'asc' === activeSort.dir ? 'desc' : 'asc' ) }
				aria-label={ ( copy.sortBy || '按列排序' ) + '：' + label }
				title={ ( copy.sortBy || '按列排序' ) + '：' + label }
			>
				<span>{ label }</span>
				<span className={ 'table__sort-arrow' + ( activeSort.key === key ? ' is-active' : '' ) } aria-hidden="true">
					{ activeSort.key === key ? ( 'asc' === activeSort.dir ? '▲' : '▼' ) : '↕' }
				</span>
			</button>
		</th>
	);
	const [ confirm, setConfirm ] = useState( null );
	// Kept local: the server only hears about it on Enter, so typing does not
	// fire a request per keystroke.
	const [ search, setSearch ] = useState( activity.q || '' );

	return (
		<>
			{ held.length ? (
				<section className="queue-upload__section">
					<h3 className="queue-upload__title">{ copy.heldTitle || '待核对（会挡掉该对象之后的写入）' }</h3>
					{ held.map( ( row ) => (
						<HeldRow
							key={ row.hash }
							row={ row }
							strings={ strings }
							onAsk={ ( item ) => setConfirm( item ) }
						/>
					) ) }
				</section>
			) : null }

			<LivePanel
				snapshot={ upload.activity || {} }
				labels={ strings.uploadLive || strings.live }
				strings={ strings }
				auto={ auto }
				busy={ busy }
				onToggle={ onToggleAuto }
				onRefresh={ onRefresh }
				baseline={ baseline }
			/>

			<section className="queue-upload__section">
				<div className="queue-upload__bar">
				<div className="filter-chips" role="tablist" aria-label={ copy.filterAria || '上传结果筛选' }>
					{ [ [ 'all', copy.filterAll || '全部' ], [ 'ok', copy.filterOk || '成功' ], [ 'fail', copy.filterFail || '失败' ] ].map( ( [ value, label ] ) => (
						<button
							key={ value }
							type="button"
							role="tab"
							aria-selected={ ( activity.filter || 'all' ) === value }
							className={ 'filter-chip' + ( ( activity.filter || 'all' ) === value ? ' is-active' : '' ) }
							onClick={ () => onUploadFilter( value ) }
						>
							{ label }
							<span className="filter-chip__count">
								{ 'all' === value ? ( activity.ok || 0 ) + ( activity.fail || 0 ) : ( 'ok' === value ? ( activity.ok || 0 ) : ( activity.fail || 0 ) ) }
							</span>
						</button>
					) ) }
				</div>

				<div className="queue-upload__tools">
					<label className="queue-upload__search">
						<span className="screen-reader-text">{ copy.searchLabel || '搜索对象名' }</span>
						<input
							type="search"
							value={ search }
							placeholder={ copy.searchPlaceholder || '搜索文件名或路径，如：20261129' }
							onChange={ ( event ) => setSearch( event.target.value ) }
							onKeyDown={ ( event ) => {
								if ( 'Enter' === event.key ) {
									onUploadSearch( event.currentTarget.value );
								}
							} }
						/>
					</label>

					<label className="screen-reader-text" htmlFor="queue-upload-type">{ copy.typeLabel || '文件类型' }</label>
					<select
						id="queue-upload-type"
						value={ activity.type || '' }
						onChange={ ( event ) => onUploadType( event.target.value ) }
					>
						<option value="">{ copy.allTypes || '全部类型' }</option>
						{ ( activity.types || [] ).map( ( item ) => (
							<option key={ item.value } value={ item.value }>{ item.label }</option>
						) ) }
					</select>

					<label className="screen-reader-text" htmlFor="queue-upload-days">{ copy.dateLabel || '时间范围' }</label>
					<select
						id="queue-upload-days"
						value={ String( activity.days || 0 ) }
						onChange={ ( event ) => onUploadDays( event.target.value ) }
					>
						<option value="0">{ copy.allDates || '全部时间' }</option>
						<option value="7">{ copy.last7 || '近 7 天' }</option>
						<option value="30">{ copy.last30 || '近 30 天' }</option>
						<option value="90">{ copy.last90 || '近 90 天' }</option>
					</select>
				</div>
				</div>

				{ activity.rows && activity.rows.length ? (
					<div className="queue-table-scroll">
					<table className="queue-table">
						<thead>
							<tr>
								<th scope="col" className="cell-select">
									<input
										type="checkbox"
										checked={ allChecked }
										ref={ selectAllRef }
										onChange={ ( event ) => onToggleAll( event.target.checked ) }
										aria-label={ copy.selectAll || '全选当前页' }
									/>
								</th>
								{ sortableHead( 'id', copy.colId || 'ID' ) }
								<th scope="col">{ copy.colObject || '对象' }</th>
								{ sortableHead( 'bytes', copy.colSize || '大小' ) }
								<th scope="col">{ copy.colType || '类型' }</th>
								<th scope="col">{ copy.colState || '状态' }</th>
								<th scope="col">{ copy.colReason || '失败原因' }</th>
								{ sortableHead( 'duration_ms', copy.colDuration || '耗时' ) }
								{ sortableHead( 'created_at', copy.colTime || '时间' ) }
							</tr>
						</thead>
						<tbody>
							{ activity.rows.map( ( row ) => (
								<tr key={ row.id }>
									<td className="cell-select">
										<input
											type="checkbox"
											className="row-select"
											value={ row.id }
											checked={ !! selectedMap[ row.id ] }
											onChange={ () => onToggle( row.id ) }
											aria-label={ ( copy.selectRow || '选择 %s' ).replace( '%s', row.name ) }
										/>
									</td>
									<td className="queue-id">#{ row.id }</td>
									<td className="queue-object-cell">
										<code className="queue-object-name" title={ row.key }>{ row.name }</code>
									</td>
									<td>{ row.size_label }</td>
									<td className="queue-table__type">{ row.type }</td>
									<td className="queue-state-cell">
										<span className={ 'badge badge--' + ( row.tone || 'neutral' ) }>{ row.result_label }</span>
										{ row.superseded ? <span className="queue-table__superseded">{ copy.superseded || '已补上' }</span> : null }
									</td>
									<td className="queue-reason-cell">
										{ row.result !== 'ok' && row.error
											? <span className="queue-object-error" title={ row.error }>{ row.error }</span>
											: '—' }
									</td>
									<td>{ row.duration_label }</td>
									<td>{ row.time_label }</td>
								</tr>
							) ) }						</tbody>
					</table>
					</div>
				) : (
					<p className="queue-empty">{ copy.activityEmpty || '还没有上传记录。' }</p>
				) }
			</section>

			<div className="card__savebar queue-savebar">
				<span className="queue-savebar__note">
					{ visibleSelected.length > 0
						? ( copy.selected || '已选 %s 项' ).replace( '%s', String( visibleSelected.length ) )
						: ( copy.exportHint || '未选择时导出全部记录。' ) }
				</span>
				<div className="button-row">
					<button
						type="button"
						className="btn btn--primary btn--small"
						disabled={ retryableSelected.length === 0 || busy === 'upload-retry' }
						onClick={ () => onUploadRetry( retryableSelected.map( ( row ) => row.attachment_id ) ) }
						title={ copy.retryHint || '只重排仍可重传的失败记录。' }
					>
						{ copy.retrySelected || '重传选中' }
					</button>
					<a className="btn btn--ghost btn--small" href={ exportHref }>
						{ copy.export || '导出 CSV' }
					</a>
				</div>
			</div>
			{ activity.total > 0 ? (
				<div className="pagination">
					<div className="pagination__sizes" role="group" aria-label={ ( strings.pagination || {} ).perPage || '每页' }>
						<span>{ ( strings.pagination || {} ).perPage || '每页' }</span>
						{ [ 25, 50, 100 ].map( ( size ) => (
							<button
								key={ size }
								type="button"
								className={ 'pagination__link' + ( Number( upPerPage ) === size ? ' is-current' : '' ) }
								onClick={ () => onUploadPerPage( size ) }
							>
								{ size }
							</button>
						) ) }
					</div>
					<span className="pagination__summary">
						{ fill( ( strings.pagination || {} ).summary || '显示 %1$s–%2$s 项，共 %3$s 项', [
							activity.from || 0,
							activity.to || 0,
							activity.total || 0,
						] ) }
					</span>
					<div className="pagination__pages" aria-label={ ( strings.pagination || {} ).label || '分页' }>
						<button type="button" className="pagination__link" disabled={ ( activity.page || 1 ) <= 1 } onClick={ () => onUploadPage( ( activity.page || 1 ) - 1 ) } aria-label={ ( strings.pagination || {} ).prev || '上一页' }>‹</button>
						<span className="pagination__link is-current">{ activity.page || 1 } / { activity.pages || 1 }</span>
						<button type="button" className="pagination__link" disabled={ ( activity.page || 1 ) >= ( activity.pages || 1 ) } onClick={ () => onUploadPage( ( activity.page || 1 ) + 1 ) } aria-label={ ( strings.pagination || {} ).next || '下一页' }>›</button>
					</div>
				</div>
			) : null }

			{ confirm ? (
				<Dialog
					tone="warn"
					kicker={ copy.kicker || 'RELEASE' }
					title={ copy.releaseTitle || '解除这道锁' }
					message={ copy.releaseBody || '只有在确认旧请求已经停止时才解除。解除只清除这道闸，不会重传；之后请回到上面点重传。' }
					confirmLabel={ copy.releaseConfirm || '确认解除' }
					cancelLabel={ strings.cancel || '取消' }
					busy={ busy === 'release' }
					onConfirm={ () => { const item = confirm; setConfirm( null ); onRelease( item ); } }
					onClose={ () => setConfirm( null ) }
				/>
			) : null }
		</>
	);
}