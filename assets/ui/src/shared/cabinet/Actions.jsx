/**
 * 文件柜的浮层：右键菜单、五个弹窗、上传队列。
 *
 * 全部用既有的 .sufm-* 类，结构照旧实现（原生 <dialog>、body 级菜单层）。
 *
 * @package Sakura_Image_Optimizer
 */

import { useEffect, useRef, useState } from 'react';

const ICON = ( name ) => (
	<svg className="sufm-icon" aria-hidden="true"><use href={ '#sufm-i-' + name } /></svg>
);

const MASCOT = (
	<span className="sufm-dialog-mascot" aria-hidden="true">
		<svg width="38" height="38" viewBox="0 0 46 46" focusable="false">
			<circle cx="23" cy="24" r="17" fill="#ffd9e6" />
			<path d="M9 15c2 2 4 3.2 6.5 3.4C18 11 28 11 30.5 18.4 33 18.2 35 17 37 15c1.4 2.2 1.8 4.6 1.4 7-2.6-.6-4.8-.2-6.6 1.2.7 6.7-4.4 12.4-11.3 12.4S8.9 30.1 9.6 23.4c-1.8-1.4-4-1.8-6.6-1.2-.4-2.4 0-4.8 1.4-7z" fill="#ffb3d1" />
			<circle cx="18.4" cy="24" r="1.9" fill="#3a2333" /><circle cx="27.6" cy="24" r="1.9" fill="#3a2333" />
			<path d="M20.4 28.6c1.7 1.5 3.5 1.5 5.2 0" stroke="#3a2333" strokeWidth="1.6" fill="none" strokeLinecap="round" />
			<circle cx="15.2" cy="27.4" r="2.4" fill="#ff8fb8" opacity=".55" /><circle cx="30.8" cy="27.4" r="2.4" fill="#ff8fb8" opacity=".55" />
		</svg>
	</span>
);

function splitSize( human ) {
	const text = String( human || '' );
	const at = text.lastIndexOf( ' ' );

	if ( at < 1 ) {
		return { value: text, unit: '' };
	}

	return { value: text.slice( 0, at ), unit: text.slice( at + 1 ) };
}

/**
 * 弹窗外壳：原生 dialog，Esc、遮罩点击与关闭按钮都走 onClose；卸载时把焦点还给触发元素。
 *
 * @param {Object} props 属性。
 * @return {JSX.Element} 元素。
 */
export function Dialog( {
	id,
	title,
	head,
	error,
	onClose,
	onConfirm,
	confirmLabel,
	cancelLabel,
	children,
	actions,
	className = '',
	confirmDisabled = false,
	hideConfirm = false,
	strings = {},
} ) {
	const ref = useRef( null );
	const closeRef = useRef( onClose );

	closeRef.current = onClose;

	useEffect( () => {
		const node = ref.current;
		const previous = document.activeElement;

		if ( ! node ) {
			return undefined;
		}

		if ( ! node.open && node.showModal ) {
			node.showModal();
		}

		const onCancel = ( event ) => {
			event.preventDefault();
			closeRef.current();
		};

		node.addEventListener( 'cancel', onCancel );

		return () => {
			node.removeEventListener( 'cancel', onCancel );

			if ( previous && previous.focus ) {
				previous.focus( { preventScroll: true } );
			}
		};
	}, [] );

	const backdrop = ( event ) => {
		if ( event.target === ref.current ) {
			onClose();
		}
	};

	return (
		<dialog
			className={ 'sufm-dialog' + ( className ? ' ' + className : '' ) }
			id={ id }
			ref={ ref }
			aria-labelledby={ id ? id + '-title' : undefined }
			onClick={ backdrop }
		>
			<form method="dialog" className="sufm-dialog-form" onSubmit={ ( event ) => { event.preventDefault(); if ( onConfirm ) { onConfirm(); } } }>
				{ head || (
					<header className="sufm-dialog-head">
						{ MASCOT }
						<h2 id={ id ? id + '-title' : undefined }>{ title }</h2>
						<button type="button" className="sufm-icon-btn" aria-label={ strings.close || '关闭' } onClick={ onClose }>{ ICON( 'x' ) }</button>
					</header>
				) }
				<div className="sufm-dialog-body">
					{ error ? <p className="sufm-dialog-error" role="alert">{ error }</p> : null }
					{ children }
				</div>
				{ actions || (
					<footer className="sufm-dialog-actions">
						<button type="button" className="sufm-btn" onClick={ onClose }>{ cancelLabel || strings.cancel || '取消' }</button>
						{ hideConfirm ? null : <button type="submit" className="sufm-btn sufm-btn-primary" disabled={ confirmDisabled }>{ confirmLabel || strings.confirm || '确定' }</button> }
					</footer>
				) }
			</form>
		</dialog>
	);
}

export function ContextMenu( { menu, onClose } ) {
	const box = useRef( null );

	useEffect( () => {
		if ( ! menu ) {
			return undefined;
		}

		const onDown = ( event ) => {
			if ( box.current && box.current.contains( event.target ) ) {
				return;
			}

			onClose();
		};
		const onKey = ( event ) => {
			if ( 'Escape' === event.key ) {
				onClose();
			}
		};

		document.addEventListener( 'mousedown', onDown );
		document.addEventListener( 'keydown', onKey );

		return () => {
			document.removeEventListener( 'mousedown', onDown );
			document.removeEventListener( 'keydown', onKey );
		};
	}, [ menu, onClose ] );

	if ( ! menu ) {
		return null;
	}

	const height = menu.items.length * 40 + 16;
	const left = Math.max( 8, Math.min( menu.x, window.innerWidth - 168 ) );
	const top = Math.max( 8, Math.min( menu.y, window.innerHeight - height ) );

	return (
		<div className="sufm-menu-layer" ref={ box }>
			<div className="sufm-menu" role="menu" style={ { left, top } }>
				{ menu.items.map( ( item ) => (
					<button
						key={ item.id }
						type="button"
						role="menuitem"
						className={ ( item.danger ? 'is-danger' : '' ) + ( item.disabled ? ' is-disabled' : '' ) }
						disabled={ Boolean( item.disabled ) }
						onClick={ () => { if ( item.disabled ) { return; } onClose(); item.run(); } }
					>
						{ item.icon ? ICON( item.icon ) : null }
						<span>{ item.label }</span>
					</button>
				) ) }
			</div>
		</div>
	);
}

export function PromptDialog( { strings = {}, title, label, initial = '', placeholder = '', hint = '', confirm, error, onSubmit, onClose } ) {
	const [ value, setValue ] = useState( initial );
	const input = useRef( null );

	useEffect( () => {
		if ( input.current ) {
			input.current.focus();
			input.current.select();
		}
	}, [] );

	return (
		<Dialog strings={ strings } title={ title } error={ error } onClose={ onClose } confirmLabel={ confirm } onConfirm={ () => { if ( value.trim() ) { onSubmit( value.trim() ); } } }>
			<label className="sufm-field-label" htmlFor="sufm-prompt-input">{ label }</label>
			<input
				id="sufm-prompt-input"
				ref={ input }
				className="sufm-field"
				value={ value }
				placeholder={ placeholder }
				onChange={ ( event ) => setValue( event.target.value ) }
				maxLength={ 120 }
			/>
			{ hint ? <p className="sufm-hint sufm-muted">{ hint }</p> : null }
		</Dialog>
	);
}

export function DeleteDialog( { strings = {}, count, items = [], notice, error, direct = false, onSubmit, onClose } ) {
	const [ reason, setReason ] = useState( '' );
	const [ checked, setChecked ] = useState( false );
	const [ localError, setLocalError ] = useState( '' );
	const names = ( items.length ? items : [ fill( strings.requestCounts || '%s 项', count ) ] );
	const summary = (
		<div className="sufm-detail-summary">
			<span>{ strings.deleteList || '待删除内容' }</span>
			<span className="sufm-detail-count">{ fill( strings.deleteCount || '共 %s 项', String( names.length ) ) }</span>
		</div>
	);

	if ( direct ) {
		return (
			<Dialog
				strings={ strings }
				title={ strings.deleteDirectTitle || '删除文件' }
				error={ error }
				onClose={ onClose }
				confirmLabel={ strings.delete || '删除' }
				onConfirm={ () => onSubmit( '' ) }
			>
				<p className="sufm-dialog-copy">{ strings.deleteDirectIntro || '删除后不可恢复，确认删除以下内容？' }</p>
				{ summary }
				<ul className="sufm-detail-list">
					{ names.map( ( name, index ) => <li key={ index } title={ String( name ) }>{ name }</li> ) }
				</ul>
			</Dialog>
		);
	}

	return (
		<Dialog
			strings={ strings }
			title={ strings.deleteRequestTitle || '申请删除' }
			error={ localError || error }
			onClose={ onClose }
			confirmLabel={ strings.submitRequest || '提交申请' }
			onConfirm={ () => {
				if ( ! checked ) {
					setLocalError( strings.referenceRequired || '请先勾选确认引用影响。' );

					return;
				}

				onSubmit( reason.trim() );
			} }
		>
			<p className="sufm-dialog-copy">{ strings.deleteIntro || '将把这些内容提交给管理员审核：' }</p>
			{ summary }
			<ul className="sufm-detail-list">
				{ names.map( ( name, index ) => <li key={ index } title={ String( name ) }>{ name }</li> ) }
			</ul>
			<div className="sufm-notice-box">{ notice || '删除后文章、商品、头像等位置的链接可能失效，请自行确认后再提交。' }</div>
			<label className="sufm-field-label" htmlFor="sufm-reason" style={ { marginTop: 14 } }>{ strings.deleteReasonOptional || '申请理由（可选）' }</label>
			<textarea id="sufm-reason" className="sufm-field" rows={ 2 } maxLength={ 300 } placeholder={ strings.deleteReasonPlaceholder || '' } value={ reason } onChange={ ( event ) => setReason( event.target.value ) } />
			<label className="sufm-check-line" style={ { marginTop: 12 } }>
				<input type="checkbox" className="sufm-check" checked={ checked } onChange={ ( event ) => { setChecked( event.target.checked ); setLocalError( '' ); } } />
				<span>{ strings.referenceConfirm || '我已自行确认引用影响，申请删除所选内容' }</span>
			</label>
			<p className="sufm-hint sufm-muted">{ strings.deleteAfterReview || '通过审核不代表立即删除：管理员仍需在后台再次确认执行。' }</p>
		</Dialog>
	);
}

export function CapacityDialog( { strings = {}, data, loading, error, canExpand, onRetry, onExpand, onClose } ) {
	const total = splitSize( data && data.total && data.total.human );
	const percent = data && data.used && data.used.percent ? Number( data.used.percent ) : 0;
	const width = Math.max( 0, Math.min( 100, percent ) );
	const sources = ( data && data.sources ) || [];
	const expiring = ( data && data.expiring ) || {};

	const head = (
		<header className="sufm-capacity-head">
			<span className="sufm-capacity-mark" aria-hidden="true">{ ICON( 'pie' ) }</span>
			<div className="sufm-capacity-heading">
				<h2 id="sufm-capacity-title">{ strings.capacityTitle || '容量详情' }</h2>
				<p>{ strings.capacitySubtitle || '查看容量构成与到期时间' }</p>
			</div>
			<button type="button" className="sufm-icon-btn" aria-label={ strings.close || '关闭' } onClick={ onClose }>{ ICON( 'x' ) }</button>
		</header>
	);

	const foot = (
		<footer className="sufm-capacity-foot">
			{ error && onRetry ? <button type="button" className="sufm-btn" onClick={ onRetry }>{ strings.retry || '重试' }</button> : null }
			<button type="button" className="sufm-btn" onClick={ onClose }>{ strings.close || '关闭' }</button>
			{ canExpand ? <button type="button" className="sufm-btn sufm-btn-primary" onClick={ onExpand }>{ strings.capacityExpand || '扩容容量' }</button> : null }
		</footer>
	);

	return (
		<Dialog strings={ strings } id="sufm-capacity-dialog" head={ head } actions={ foot } onClose={ onClose } className="sufm-capacity" hideConfirm>
			<div className="sufm-capacity-body" aria-busy={ loading ? 'true' : 'false' }>
				{ loading && ! data ? (
					<div className="sufm-capacity-loading">
						<span className="sufm-capacity-spin" aria-hidden="true" />
						<p>{ strings.capacityLoading || '正在读取容量明细…' }</p>
					</div>
				) : null }
				{ error ? <div className="sufm-capacity-error" role="alert"><p>{ error }</p></div> : null }
				{ data ? (
					<div className="sufm-capacity-content">
						<div className="sufm-capacity-hero">
							<div className="sufm-capacity-total">
								<span>{ strings.capacityTotal || '总容量' }</span>
								<strong>{ total.value }<small>{ total.unit }</small></strong>
							</div>
							<dl className="sufm-capacity-stats">
								<div><dt>{ strings.capacityUsed || '已用' }</dt><dd>{ data.used ? data.used.human : '—' }</dd></div>
								<div><dt>{ strings.capacityFree || '可用' }</dt><dd>{ data.free ? data.free.human : '—' }</dd></div>
							</dl>
						</div>
						<div className="sufm-capacity-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow={ Math.round( percent ) }>
							<i style={ { width: ( width > 0 ? Math.max( 1, width ) : 0 ) + '%' } } />
						</div>
						<div className="sufm-capacity-track-foot">
							<span>{ data.used ? data.used.percent_label : '' }</span>
							<span>{ data.files_label || '' }</span>
						</div>
						<div className="sufm-capacity-section">
							<div className="sufm-capacity-section-head">
								<h3>{ strings.capacitySources || '容量来源' }</h3>
								<span>{ sources.length ? fill( strings.capacitySourceCount || '共 %s 项', sources.length ) : '' }</span>
							</div>
							<ul className="sufm-capacity-list">
								{ sources.map( ( row, index ) => (
									<li key={ row.label + index } className="sufm-capacity-row" data-kind={ row.kind || 'base' }>
										<span className="sufm-capacity-dot" aria-hidden="true" />
										<div className="sufm-capacity-row-main">
											<span className="sufm-capacity-row-name">{ row.label }</span>
											<span className="sufm-capacity-row-meta">{ [ row.tag, row.note, row.expiry, row.days_label ].filter( Boolean ).join( ' · ' ) }</span>
										</div>
										<span className="sufm-capacity-row-size">{ row.human }{ row.share > 0 ? <small>{ row.share + '%' }</small> : null }</span>
									</li>
								) ) }
							</ul>
						</div>
						{ expiring.count > 0 && expiring.text ? (
							<div className="sufm-capacity-note">
								{ ICON( 'clock' ) }
								<p>{ expiring.text }</p>
							</div>
						) : null }
					</div>
				) : null }
			</div>
		</Dialog>
	);
}

export function MoveDialog( { strings = {}, nodes = [], count, exclude = 0, error, onClose, onPick } ) {
	return (
		<Dialog
			className="sufm-dialog-move"
			strings={ strings }
			title={ fill( strings.moveCount || '移动 %s 项', count ) }
			error={ error }
			onClose={ onClose }
			actions={ (
				<footer className="sufm-dialog-actions">
					<button type="button" className="sufm-btn" onClick={ onClose }>{ strings.cancel || '取消' }</button>
				</footer>
			) }
		>
			<div className="sufm-move-list">
				<button type="button" className="sufm-move-row" style={ { paddingLeft: 12 } } onClick={ () => onPick( 0 ) }>
					{ ICON( 'folder' ) }
					<span>{ strings.moveRoot || '全部文件' }</span>
				</button>
				{ nodes.filter( ( node ) => Number( node.id ) !== Number( exclude ) ).map( ( node ) => (
					<button
						key={ node.id }
						type="button"
						className="sufm-move-row"
						style={ { paddingLeft: 12 + ( node.depth || 0 ) * 18 } }
						onClick={ () => onPick( node.id ) }
					>
						{ ICON( 'folder' ) }
						<span>{ node.name }</span>
					</button>
				) ) }
				{ ! nodes.length ? <p className="sufm-move-empty">{ strings.moveEmpty || '这里没有子文件夹' }</p> : null }
			</div>
		</Dialog>
	);
}

export function UploadQueue( { rows = [], onClear, strings = {} } ) {
	const clear = useRef( onClear );
	const allDone = rows.length > 0 && rows.every( ( row ) => 'done' === row.state || 'warning' === row.state || 'error' === row.state );
	const hasWarning = rows.some( ( row ) => 'warning' === row.state );

	clear.current = onClear;

	useEffect( () => {
		if ( ! allDone ) {
			return undefined;
		}

		const timer = window.setTimeout( () => {
			if ( clear.current ) {
				clear.current();
			}
		}, hasWarning ? 7000 : 2400 );

		return () => window.clearTimeout( timer );
	}, [ allDone, hasWarning ] );

	if ( ! rows.length ) {
		return null;
	}

	const label = ( row ) => {
		if ( 'done' === row.state ) {
			return row.detail || strings.uploadDone || '已上传';
		}

		if ( 'warning' === row.state ) {
			return row.detail || '已保存到本地，云端回写失败';
		}

		if ( 'error' === row.state ) {
			return row.error || strings.uploadFailed || '上传失败';
		}

		if ( 'uploading' === row.state ) {
			const percent = Math.round( row.progress || 0 );
			const prefix = row.detail || ( 'process' === row.phase
				? '正在处理文件'
				: ( strings.uploading || '上传中' ) );

			return prefix + ' ' + percent + '%';
		}

		return strings.uploadWaiting || '等待上传';
	};

	return (
		<div className="sufm-queue">
			{ rows.map( ( row ) => {
				const percent = Math.round( row.progress || 0 );

				return (
					<div
						key={ row.key }
						className={ 'sufm-queue-row' + ( 'done' === row.state ? ' is-done' : '' ) + ( 'warning' === row.state ? ' is-warning' : '' ) + ( 'error' === row.state ? ' is-error' : '' ) }
						data-queue={ row.key }
					>
						<div className="sufm-queue-name">
							<strong>{ row.name }</strong>
							<small title={ row.error || row.detail || '' }>{ label( row ) }</small>
						</div>
						<div className="sufm-queue-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow={ percent }>
							<i style={ { width: percent + '%' } } />
						</div>
					</div>
				);
			} ) }
		</div>
	);
}

function fill( template, value ) {
	return String( template == null ? '' : template ).replace( '%s', String( value ) );
}
