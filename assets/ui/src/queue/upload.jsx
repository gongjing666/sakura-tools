/**
 * The upload-queue block.
 *
 * Two lists, one owner each: held reservations first (they block every later
 * write for their key, so they outrank everything else), then attachments
 * that failed and are waiting to be resent. Releasing a lock never resends;
 * that stays a separate, explicit action on the row below it.
 */
import { useState } from 'react';
import { Dialog } from '../shared/Dialog.jsx';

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
export default function UploadQueue( { upload, strings, onRelease, onRetry, busy, upPerPage, onUploadPage, onUploadPerPage, onUploadFilter } ) {
	const copy = strings.upload || {};
	const held = upload.held || [];
	const failed = upload.failed || [];
	const activity = upload.activity || {};
	const counts = upload.counts || {};
	const [ confirm, setConfirm ] = useState( null );

	return (
		<>
			<div className="queue-upload__summary">
				<span className="badge badge--warn">{ ( copy.heldBadge || '待核对 %s' ).replace( '%s', String( counts.held || 0 ) ) }</span>
				<span className="badge badge--neutral">{ ( copy.failedBadge || '待重传 %s' ).replace( '%s', String( counts.failed || 0 ) ) }</span>
			</div>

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

			<section className="queue-upload__section">
				<h3 className="queue-upload__title">{ copy.failedTitle || '失败的上传' }</h3>
				{ failed.length ? (
					<table className="queue-table">
						<thead>
							<tr>
								<th>{ copy.colObject || '对象' }</th>
								<th>{ copy.colSize || '大小' }</th>
								<th>{ copy.colState || '状态' }</th>
								<th>{ copy.colError || '原因' }</th>
								<th>{ copy.colAction || '操作' }</th>
							</tr>
						</thead>
						<tbody>
							{ failed.map( ( row ) => (
								<tr key={ row.attachment_id }>
									<td><code>{ row.title }</code></td>
									<td>{ row.size_label }</td>
									<td><span className={ 'badge badge--' + ( row.tone || 'warn' ) }>{ row.state_label }</span></td>
									<td className="queue-table__error">{ row.error || '—' }</td>
									<td>
										<button
											type="button"
											className="btn btn--ghost btn--small"
											disabled={ !! busy }
											onClick={ () => onRetry( [ row.attachment_id ] ) }
										>
											{ copy.retry || '重传' }
										</button>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				) : (
					<p className="queue-empty">{ copy.empty || '没有失败的上传。' }</p>
				) }
			</section>


			<section className="queue-upload__section">
				<div className="queue-upload__head">
					<h3 className="queue-upload__title">
						{ copy.activityTitle || '最近上传' }
					<span className="queue-upload__count">
						{ fill( copy.activityTotal || '共 %1$s 条 · 成功 %2$s · 失败 %3$s', [
							activity.total || 0,
							activity.ok || 0,
							activity.fail || 0,
						] ) }
					</span>
					</h3>
				</div>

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

				{ activity.rows && activity.rows.length ? (
					<table className="queue-table">
						<thead>
							<tr>
								<th>{ copy.colObject || '对象' }</th>
								<th>{ copy.colSize || '大小' }</th>
								<th>{ copy.colType || '类型' }</th>
								<th>{ copy.colState || '状态' }</th>
								<th>{ copy.colDuration || '耗时' }</th>
								<th>{ copy.colTime || '时间' }</th>
							</tr>
						</thead>
						<tbody>
							{ activity.rows.map( ( row ) => (
								<tr key={ row.id }>
									<td>
										<code title={ row.key }>{ row.name }</code>
										{ row.result !== 'ok' && row.error ? <span className="queue-table__sub">{ row.error }</span> : null }
									</td>
									<td>{ row.size_label }</td>
									<td className="queue-table__type">{ row.type }</td>
									<td><span className={ 'badge badge--' + ( row.tone || 'neutral' ) }>{ row.result_label }</span></td>
									<td>{ row.duration_label }</td>
									<td>{ row.time_label }</td>
								</tr>
							) ) }
						</tbody>
					</table>
				) : (
					<p className="queue-empty">{ copy.activityEmpty || '还没有上传记录。' }</p>
				) }
			</section>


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