/**
 * 发货与物流：实物填运单、虚拟发内容，领取信息随行可见。
 *
 * 队列的形状全部由服务端决定（每行的 actions/waiting），页面只负责渲染与
 * 收集输入，避免出现状态机不允许的按钮。
 */
import { useMemo, useState } from 'react';
import { Card, PageHead, Prompt } from '../shared/ui.jsx';
import { Dialog } from '../shared/Dialog.jsx';
import { errorMessage, promptFor, request } from '../lottery/transport.js';
import Cabinet from '../shared/cabinet/index.jsx';
import { createMediaApi } from '../shared/cabinet/Api.js';
import { fill, options, queryString } from '../lottery-ledger/shared.jsx';

const TYPES = [
	{ value: 'physical', label: 'typePhysical' },
	{ value: 'virtual', label: 'typeVirtual' },
];

const STATUSES = [
	{ value: 'open', label: 'statusOpen' },
	{ value: 'pending_claim', label: 'statusPendingClaim' },
	{ value: 'manual_pending', label: 'statusManualPending' },
	{ value: 'claim_submitted', label: 'statusClaimSubmitted' },
	{ value: 'shipped', label: 'statusShipped' },
	{ value: 'fulfilled', label: 'statusFulfilled' },
	{ value: 'cancelled', label: 'statusCancelled' },
];

const RANGES = [
	{ value: 'today', label: 'labelToday' },
	{ value: '7d', label: 'label7d' },
	{ value: '30d', label: 'label30d' },
	{ value: 'all', label: 'labelAll' },
];

const DEFAULTS = {
	type: '',
	status: 'open',
	range: 'all',
	keyword: '',
	per_page: 20,
	page: 1,
};

const WAITING_LABEL = {
	user: 'waitingUser',
	admin: 'waitingAdmin',
	transit: 'waitingTransit',
	done: 'waitingDone',
	closed: 'waitingDone',
};

/**
 * Copy text through the clipboard API with a textarea fallback (http origins).
 *
 * @param {string} value Text to copy.
 * @return {Promise<boolean>} Copied?
 */
async function copyText( value ) {
	if ( ! value ) {
		return false;
	}

	try {
		if ( navigator.clipboard && window.isSecureContext ) {
			await navigator.clipboard.writeText( value );

			return true;
		}
	} catch ( error ) {
		// Fall through to the textarea path.
	}

	const area = document.createElement( 'textarea' );
	area.value = value;
	area.setAttribute( 'readonly', 'readonly' );
	area.style.position = 'fixed';
	area.style.opacity = '0';
	document.body.appendChild( area );
	area.select();

	let ok = false;
	try {
		ok = document.execCommand( 'copy' );
	} catch ( error ) {
		ok = false;
	}
	document.body.removeChild( area );

	return ok;
}

/**
 * One stat tile.
 *
 * @param {Object} props Tile props.
 * @return {JSX.Element} Tile.
 */
function StatTile( { label, value, note, tone } ) {
	return (
		<div className={ 'lf-stat' + ( tone ? ' is-' + tone : '' ) }>
			<span className="lf-stat__label">{ label }</span>
			<strong className="lf-stat__value">{ value }</strong>
			<span className="lf-stat__note">{ note }</span>
		</div>
	);
}

/**
 * Queue page.
 *
 * @param {Object} props Page props.
 * @return {JSX.Element} Page.
 */
function FulfillmentPage( { card, rest, strings, mediaLook, mediaPolicy, mediaStrings, mediaExpand, mediaIcons } ) {
	const initial = card.queue || { items: [], total: 0, pages: 0, page: 1, per_page: 20, stats: {} };
	const [ data, setData ] = useState( initial );
	const [ draft, setDraft ] = useState( DEFAULTS );
	const [ applied, setApplied ] = useState( DEFAULTS );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const [ detail, setDetail ] = useState( null );
	const [ view, setView ] = useState( null );
	const [ form, setForm ] = useState( { company: '', companyName: '', number: '', note: '' } );
	const [ deliver, setDeliver ] = useState( { mode: 'recharge', content: '', note: '' } );
	const [ formError, setFormError ] = useState( '' );
	const [ proof, setProof ] = useState( null );
	const [ confirm, setConfirm ] = useState( null );
	const [ copied, setCopied ] = useState( '' );

	const express = card.express || [];
	const [ mediaPickOpen, setMediaPickOpen ] = useState( false );
	const mediaApi = useMemo(
		() => createMediaApi( { rest: ( rest && rest.media ) || {}, nonce: ( rest && rest.nonce ) || '' } ),
		[ rest ]
	);

	const fetchQueue = async ( filters ) => {
		setBusy( true );
		setError( '' );
		const result = await request( rest.url + '?' + queryString( filters ), rest.nonce );
		setBusy( false );

		if ( ! result.ok ) {
			setError( errorMessage( result, strings ) );

			return;
		}

		setData( result.payload.data || initial );
		setApplied( filters );
		setDraft( filters );
	};

	const openItem = async ( item, kind ) => {
		setCopied( '' );
		setFormError( '' );
		setView( { kind, item } );
		setDetail( null );
		setForm( { company: '', companyName: '', number: '', note: '' } );
		setDeliver( { mode: 'recharge', content: '', note: '' } );
		setProof( null );

		const result = await request( rest.url + '?id=' + item.id, rest.nonce );

		if ( ! result.ok ) {
			setView( null );
			setError( errorMessage( result, strings ) );

			return;
		}

		setDetail( result.payload.data );
	};

	const closeView = () => {
		setView( null );
		setDetail( null );
		setFormError( '' );
	};

	const runAction = async ( id, body ) => {
		setBusy( true );
		setFormError( '' );
		const result = await request( rest.url, rest.nonce, 'POST', { id, ...body } );
		setBusy( false );

		if ( ! result.ok ) {
			setFormError( errorMessage( result, strings ) );

			return false;
		}

		setNotice( promptFor( strings, 'ok', result.payload.notice ? result.payload.notice.text : strings.updated, strings.updated ) );
		closeView();
		setConfirm( null );
		await fetchQueue( applied );

		return true;
	};

	const submitShip = async () => {
		if ( ! view ) {
			return;
		}

		const picked = express.find( ( item ) => item.code === form.company );
		const companyName = 'other' === form.company ? form.companyName.trim() : ( picked && picked.name ) || '';
		const number = form.number.trim();

		if ( ! companyName || ! number ) {
			setFormError( strings.shipMissing );

			return;
		}

		await runAction( view.item.id, {
			action: 'ship',
			company_code: 'other' === form.company ? '' : form.company,
			company_name: companyName,
			number,
			note: form.note.trim(),
		} );
	};

	const submitDeliver = async () => {
		if ( ! view ) {
			return;
		}

		// 主字段必填、备注可选：标签与校验保持一致，不能再出现「标着可选却不通过」。
		if ( ! deliver.content.trim() ) {
			setFormError( strings.deliverMissing );

			return;
		}

		await runAction( view.item.id, {
			action: 'deliver',
			mode: deliver.mode,
			content: deliver.content.trim(),
			note: deliver.note.trim(),
			proof_id: proof ? proof.id : 0,
		} );
	};

	const confirmAction = () => {
		if ( ! confirm ) {
			return;
		}

		runAction( confirm.item.id, { action: confirm.action } );
	};

	const copy = async ( key, value ) => {
		const ok = await copyText( value );
		setCopied( ok ? key : '' );

		if ( ok ) {
			window.setTimeout( () => setCopied( ( current ) => ( current === key ? '' : current ) ), 1600 );
		}
	};

	const stats = data.stats || {};
	const items = data.items || [];
	const total = Number( data.total || 0 );
	const pages = Math.max( 1, Number( data.pages || 0 ) );
	const page = Number( data.page || 1 );
	const perPage = Number( data.per_page || applied.per_page || 20 );

	const statTiles = [
		{ key: 'pending_ship', label: strings.statPendingShip, note: strings.statNoteShip, tone: 'warn' },
		{ key: 'pending_deliver', label: strings.statPendingDeliver, note: strings.statNoteDeliver, tone: 'warn' },
		{ key: 'shipped', label: strings.statShipped, note: strings.statNoteShipped, tone: 'info' },
		{ key: 'awaiting_user', label: strings.statAwaitingUser, note: strings.statNoteUser, tone: '' },
		{ key: 'fulfilled', label: strings.statFulfilled, note: strings.statNoteDone, tone: 'ok' },
		{ key: 'today_shipped', label: strings.statToday, note: strings.statNoteToday, tone: 'ok' },
	];

	const actionLabel = ( action ) => {
		if ( 'detail' === action ) {
			return strings.viewInfo;
		}
		if ( 'ship' === action ) {
			return strings.shipAction;
		}
		if ( 'deliver' === action ) {
			return strings.deliverAction;
		}
		if ( 'complete' === action ) {
			return strings.completeAction;
		}

		return strings.cancelAction;
	};

	const claimLines = detail && detail.claim ? detail.claim.fields || [] : [];

	return (
		<>
			<Card
				card={ card }
				className="lottery-fulfillment-card"
				actions={ <span className="lf-count">{ fill( strings.total, total ) }</span> }
			>
				<div className="lf">
					<div className="lf-stats" role="list">
						{ statTiles.map( ( tile ) => (
							<StatTile
								key={ tile.key }
								label={ tile.label }
								value={ Number( stats[ tile.key ] || 0 ) }
								note={ tile.note }
								tone={ tile.tone }
							/>
						) ) }
					</div>

					<div className="lf-toolbar">
						<div className="lf-filters">
							<label className="lf-field">
								<span>{ strings.type }</span>
								<select value={ draft.type } onChange={ ( event ) => setDraft( { ...draft, type: event.target.value, page: 1 } ) }>
									<option value="">{ strings.all }</option>
									{ options( TYPES, strings ) }
								</select>
							</label>
							<label className="lf-field">
								<span>{ strings.status }</span>
								<select value={ draft.status } onChange={ ( event ) => setDraft( { ...draft, status: event.target.value, page: 1 } ) }>
									<option value="">{ strings.all }</option>
									{ options( STATUSES, strings ) }
								</select>
							</label>
							<label className="lf-field lf-field--wide">
								<span>{ strings.keyword }</span>
								<input
									type="search"
									value={ draft.keyword }
									placeholder={ strings.keywordHint }
									onChange={ ( event ) => setDraft( { ...draft, keyword: event.target.value } ) }
									onKeyDown={ ( event ) => {
										if ( 'Enter' === event.key ) {
											fetchQueue( { ...draft, page: 1 } );
										}
									} }
								/>
							</label>
							<label className="lf-field">
								<span>{ strings.perPage }</span>
								<select value={ draft.per_page } onChange={ ( event ) => setDraft( { ...draft, per_page: Number( event.target.value ), page: 1 } ) }>
									<option value={ 20 }>{ strings.per20 }</option>
									<option value={ 50 }>{ strings.per50 }</option>
									<option value={ 100 }>{ strings.per100 }</option>
								</select>
							</label>
						</div>
						<div className="lf-toolbar__actions">
							<div className="lf-ranges" role="group" aria-label={ strings.range }>
								{ RANGES.map( ( range ) => (
									<button
										key={ range.value }
										type="button"
										className={ 'lf-range' + ( draft.range === range.value ? ' is-active' : '' ) }
										aria-pressed={ draft.range === range.value }
										onClick={ () => fetchQueue( { ...draft, range: range.value, page: 1 } ) }
									>
										{ strings[ range.label ] }
									</button>
								) ) }
							</div>
							<button type="button" className="btn btn--primary" disabled={ busy } onClick={ () => fetchQueue( { ...draft, page: 1 } ) }>{ strings.filter }</button>
							<button
								type="button"
								className="btn btn--ghost"
								disabled={ busy }
								onClick={ () => fetchQueue( { ...DEFAULTS } ) }
							>
								{ strings.reset }
							</button>
						</div>
					</div>

					<div className="lf-table-wrap">
						<table className="lf-table">
							<thead>
								<tr>
									<th scope="col">{ strings.user }</th>
									<th scope="col">{ strings.prize }</th>
									<th scope="col">{ strings.claimInfo }</th>
									<th scope="col">{ strings.time }</th>
									<th scope="col">{ strings.status }</th>
									<th scope="col">{ strings.action }</th>
								</tr>
							</thead>
							<tbody>
								{ items.length ? items.map( ( item ) => (
									<tr key={ item.id }>
										<td data-label={ strings.user }>
											<span className="lf-strong">{ item.user_name }</span>
											<span className="lf-sub">#{ item.user_id }</span>
										</td>
										<td data-label={ strings.prize }>
											<span className="lf-strong">{ item.prize_name }</span>
											<span className={ 'lf-type is-' + item.prize_type }>{ item.type_label }</span>
										</td>
										<td data-label={ strings.claimInfo }>
											{ item.claim_at ? (
												<span className="lf-claim is-done">{ strings.claimSubmitted } · { item.claim_at }</span>
											) : (
												<span className="lf-claim">{ strings[ WAITING_LABEL[ item.waiting ] ] || strings.claimMissing }</span>
											) }
											{ item.tracking && item.tracking.number ? (
												<span className="lf-sub">{ item.tracking.company_name } { item.tracking.number }</span>
											) : null }
											{ item.tracking && 'virtual' === item.tracking.kind && item.tracking.content ? (
												<span className="lf-sub">{ item.tracking.content.slice( 0, 24 ) }</span>
											) : null }
										</td>
										<td data-label={ strings.time }>{ item.created_at }</td>
										<td data-label={ strings.status }>
											<span className={ 'lf-status is-' + item.status_tone }>{ item.status_label }</span>
										</td>
										<td data-label={ strings.action }>
											<div className="lf-actions">
												{ ( item.actions || [] ).map( ( action ) => (
													<button
														key={ action }
														type="button"
														className={ 'btn btn--small ' + ( [ 'ship', 'deliver', 'complete' ].includes( action ) ? 'btn--primary' : 'btn--ghost' ) }
														disabled={ busy }
														onClick={ () => {
															if ( 'cancel' === action || 'complete' === action ) {
																setConfirm( { action, item } );

																return;
															}
															openItem( item, 'ship' === action ? 'ship' : ( 'deliver' === action ? 'deliver' : 'claim' ) );
														} }
													>
														{ actionLabel( action ) }
													</button>
												) ) }
											</div>
										</td>
									</tr>
								) ) : (
									<tr><td className="lf-empty" colSpan={ 6 }>{ strings.emptyQueue }</td></tr>
								) }
							</tbody>
						</table>
					</div>

					<div className="lf-pager">
						<span className="lf-pager__note">{ fill( strings.pageOf, page, pages, total ) }</span>
						<div className="lf-pager__actions">
							<button type="button" className="btn btn--ghost btn--small" disabled={ busy || page <= 1 } onClick={ () => fetchQueue( { ...applied, page: 1 } ) }>{ strings.first }</button>
							<button type="button" className="btn btn--ghost btn--small" disabled={ busy || page <= 1 } onClick={ () => fetchQueue( { ...applied, page: page - 1 } ) }>{ strings.prev }</button>
							<button type="button" className="btn btn--ghost btn--small" disabled={ busy || page >= pages } onClick={ () => fetchQueue( { ...applied, page: page + 1 } ) }>{ strings.next }</button>
							<button type="button" className="btn btn--ghost btn--small" disabled={ busy || page >= pages } onClick={ () => fetchQueue( { ...applied, page: pages } ) }>{ strings.last }</button>
						</div>
						<span className="lf-pager__count">{ fill( strings.showing, items.length ? ( page - 1 ) * perPage + 1 : 0, Math.min( page * perPage, total ), total ) }</span>
					</div>

					{ error ? <p className="lf-error" role="alert">{ error }</p> : null }
				</div>
			</Card>

			{ view && 'claim' === view.kind ? (
				<Dialog
					tone="info"
					title={ strings.claimTitle }
					message={ detail ? view.item.prize_name : '' }
					confirmLabel={ copied === 'all' ? strings.copied : strings.copyAll }
					cancelLabel={ strings.close }
					busy={ busy || ! detail }
					onConfirm={ () => copy( 'all', detail && detail.claim ? detail.claim.copy : '' ) }
					onClose={ closeView }
				>
					{ ! detail ? <p className="lf-muted">{ strings.claimEmpty }</p> : null }
					{ detail && ! claimLines.length ? (
						<p className="lf-muted">{ detail.claim && detail.claim.error ? strings.claimBroken : strings.claimEmpty }</p>
					) : null }
					{ claimLines.length ? (
						<dl className="lf-claim-list">
							{ claimLines.map( ( field ) => (
								<div className="lf-claim-row" key={ field.key }>
									<dt>{ field.label }</dt>
									<dd>{ field.value }</dd>
									<button
										type="button"
										className="btn btn--ghost btn--small"
										onClick={ () => copy( field.key, field.value ) }
									>
										{ copied === field.key ? strings.copied : strings.copy }
									</button>
								</div>
							) ) }
						</dl>
					) : null }
					{ detail && detail.tracking && detail.tracking.number ? (
						<div className="lf-tracking">
							<span className="lf-tracking__title">{ strings.trackingTitle }</span>
							<span>{ strings.trackingCarrier }：{ detail.tracking.company_name }</span>
							<span>{ strings.trackingNumber }：{ detail.tracking.number }</span>
							{ detail.tracking.note ? <span>{ strings.trackingNote }：{ detail.tracking.note }</span> : null }
							{ detail.tracking.proof && detail.tracking.proof.url ? (
								<a className="lf-proof__link" href={ detail.tracking.proof.url } target="_blank" rel="noreferrer">
									<img className="lf-proof__thumb" src={ detail.tracking.proof.thumb || detail.tracking.proof.url } alt={ strings.proofTitle } />
									<span>{ strings.proofTitle }</span>
								</a>
							) : null }
						</div>
					) : null }
					{ detail && detail.tracking && detail.tracking.kind === 'virtual' ? (
						<div className="lf-tracking">
							<span className="lf-tracking__title">{ strings.deliveryTitle }</span>
							{ detail.delivery ? <span>{ strings.deliverMode }：{ detail.delivery }</span> : null }
							{ detail.tracking.content ? <span>{ strings.deliveryContent }：{ detail.tracking.content }</span> : null }
							{ detail.tracking.note ? <span>{ strings.trackingNote }：{ detail.tracking.note }</span> : null }
						</div>
					) : null }
					{ 'all' === copied ? <p className="lf-muted">{ strings.copiedAll }</p> : null }
				</Dialog>
			) : null }

			{ view && 'claim' !== view.kind ? (
				<Dialog
					tone="info"
					title={ 'ship' === view.kind ? strings.shipTitle : strings.deliverTitle }
					message={ 'ship' === view.kind ? strings.shipBody : strings.deliverBody }
					confirmLabel={ 'ship' === view.kind ? strings.shipSubmit : strings.deliverSubmit }
					cancelLabel={ strings.cancel }
					busy={ busy || ! detail }
					onConfirm={ 'ship' === view.kind ? submitShip : submitDeliver }
					onClose={ closeView }
				>
					<div className="lf-recipient">
						<span className="lf-recipient__title">{ strings.recipient }</span>
						{ detail && claimLines.length ? (
							<ul className="lf-recipient__list">
								{ claimLines.map( ( field ) => (
									<li key={ field.key }>
										<span className="lf-recipient__label">{ field.label }</span>
										<span className="lf-recipient__value">{ field.value }</span>
									</li>
								) ) }
							</ul>
						) : (
							<p className="lf-muted">{ detail ? strings.claimEmpty : '' }</p>
						) }
						{ detail && claimLines.length ? (
							<button type="button" className="btn btn--ghost btn--small" onClick={ () => copy( 'all', detail.claim.copy ) }>
								{ copied === 'all' ? strings.copied : strings.copyAll }
							</button>
						) : null }
					</div>

					{ 'ship' === view.kind ? (
						<div className="field-list field-list--single">
							<div className="field field--text">
								<div className="field__main">
									<label className="field__label" htmlFor="lf-company">{ strings.shipCompany }</label>
								</div>
								<div className="field__control">
									<select id="lf-company" value={ form.company } onChange={ ( event ) => setForm( { ...form, company: event.target.value } ) }>
										<option value="">{ strings.shipCompanyPick }</option>
										{ express.map( ( item ) => (
											<option key={ item.code } value={ item.code }>{ item.name }</option>
										) ) }
										<option value="other">{ strings.shipCompanyOther }</option>
									</select>
								</div>
							</div>
							{ 'other' === form.company ? (
								<div className="field field--text">
									<div className="field__main">
										<label className="field__label" htmlFor="lf-company-name">{ strings.shipCompanyCustom }</label>
									</div>
									<div className="field__control">
										<input id="lf-company-name" type="text" maxLength={ 40 } value={ form.companyName } onChange={ ( event ) => setForm( { ...form, companyName: event.target.value } ) } />
									</div>
								</div>
							) : null }
							<div className="field field--text">
								<div className="field__main">
									<label className="field__label" htmlFor="lf-number">{ strings.shipNumber }</label>
								</div>
								<div className="field__control">
									<input id="lf-number" type="text" maxLength={ 40 } autoComplete="off" placeholder={ strings.shipNumberInput } value={ form.number } onChange={ ( event ) => setForm( { ...form, number: event.target.value } ) } />
								</div>
							</div>
							<div className="field field--text">
								<div className="field__main">
									<label className="field__label" htmlFor="lf-note">{ strings.shipNote }</label>
								</div>
								<div className="field__control">
									<input id="lf-note" type="text" maxLength={ 200 } placeholder={ strings.shipNoteInput } value={ form.note } onChange={ ( event ) => setForm( { ...form, note: event.target.value } ) } />
								</div>
							</div>
						</div>
					) : (
						<div className="field-list field-list--single">
							<div className="field field--text">
								<div className="field__main">
									<span className="field__label">{ strings.deliverMode }</span>
								</div>
								<div className="field__control">
									<div className="lf-modes" role="group" aria-label={ strings.deliverMode }>
										{ [ [ 'recharge', strings.deliverModeRecharge ], [ 'code', strings.deliverModeCode ], [ 'note', strings.deliverModeNote ] ].map( ( [ value, label ] ) => (
											<button
												key={ value }
												type="button"
												className={ 'lf-mode' + ( deliver.mode === value ? ' is-active' : '' ) }
												aria-pressed={ deliver.mode === value }
												onClick={ () => setDeliver( { ...deliver, mode: value } ) }
											>
												{ label }
											</button>
										) ) }
									</div>
								</div>
							</div>
							<div className="field field--text">
								<div className="field__main">
									<label className="field__label" htmlFor="lf-content">
										{ 'code' === deliver.mode ? strings.deliverCodeLabel : ( 'recharge' === deliver.mode ? strings.deliverRechargeLabel : strings.deliverNoteLabel ) }
									</label>
								</div>
								<div className="field__control">
									<textarea
										id="lf-content"
										rows={ 3 }
										maxLength={ 500 }
										placeholder={ 'code' === deliver.mode ? strings.deliverCodeInput : ( 'recharge' === deliver.mode ? strings.deliverRechargeInput : strings.deliverNoteInput ) }
										value={ deliver.content }
										onChange={ ( event ) => setDeliver( { ...deliver, content: event.target.value } ) }
									/>
								</div>
							</div>
							<div className="field field--text">
								<div className="field__main">
									<label className="field__label" htmlFor="lf-deliver-note">{ strings.deliverNote }</label>
								</div>
								<div className="field__control">
									<input id="lf-deliver-note" type="text" maxLength={ 200 } value={ deliver.note } onChange={ ( event ) => setDeliver( { ...deliver, note: event.target.value } ) } />
								</div>
							</div>
							<div className="field field--text">
								<div className="field__main">
									<span className="field__label">{ strings.proofLabel }</span>
								</div>
								<div className="field__control">
									<div className="lf-proof">
										{ proof ? (
											<a className="lf-proof__preview" href={ proof.url } target="_blank" rel="noreferrer">
												<img src={ proof.thumb || proof.url } alt={ strings.proofTitle } />
											</a>
										) : null }
										<button type="button" className="btn btn--ghost btn--small" onClick={ () => setMediaPickOpen( true ) }>
											{ proof ? strings.proofReplace : strings.proofPick }
										</button>
										{ proof ? (
											<button type="button" className="btn btn--ghost btn--small" onClick={ () => setProof( null ) }>{ strings.proofRemove }</button>
										) : null }
									</div>
								</div>
								<div className="field__notes">
									<p className="field__hint">{ strings.proofHint }</p>
								</div>
							</div>
						</div>
					) }

					{ formError ? <p className="lf-error" role="alert">{ formError }</p> : null }
				</Dialog>
			) : null }

			{ confirm ? (
				<Dialog
					tone={ 'cancel' === confirm.action ? 'bad' : 'ok' }
					title={ 'cancel' === confirm.action ? strings.confirmCancelTitle : strings.confirmCompleteTitle }
					message={ 'cancel' === confirm.action ? strings.confirmCancelBody : strings.confirmCompleteBody }
					confirmLabel={ strings.confirm }
					cancelLabel={ strings.cancel }
					confirmVariant={ 'cancel' === confirm.action ? 'danger' : 'primary' }
					busy={ busy }
					onConfirm={ confirmAction }
					onClose={ () => setConfirm( null ) }
				/>
			) : null }

			{ mediaPickOpen ? (
				<Cabinet
					api={ mediaApi }
					surface="picker"
					pickMimePrefixes={ [ 'image/' ] }
					strings={ mediaStrings || strings }
					look={ mediaLook }
					icons={ mediaIcons || null }
					settings={ {
						policy: mediaPolicy || null,
						canExpand: Boolean( mediaExpand && mediaExpand.canExpand ),
						expandUrl: ( mediaExpand && mediaExpand.url ) || '',
					} }
					onClose={ () => setMediaPickOpen( false ) }
					onPick={ ( picked ) => {
						setMediaPickOpen( false );
						const file = picked && picked[ 0 ];

						if ( file ) {
							setProof( { id: file.id, url: file.url || file.insert, thumb: file.thumb || file.url || file.insert } );
						}
					} }
				/>
			) : null }

			{ notice ? <Prompt notice={ notice } onClose={ () => setNotice( null ) } /> : null }
		</>
	);
}

export default function App( { boot } ) {
	const cards = boot.cards || [];
	const strings = boot.strings || {};
	const rest = boot.rest || {};
	const page = boot.page || {};
	const media = boot.data || {};

	return (
		<>
			<PageHead head={ boot.head } />
			<div className="card-grid" data-sakura-layout={ page.id } data-sakura-group="main">
				{ cards.map( ( card ) => (
					<FulfillmentPage
						key={ card.id }
						card={ card }
						rest={ rest }
						strings={ strings }
						mediaLook={ media.mediaLook }
						mediaPolicy={ media.mediaPolicy }
						mediaStrings={ media.mediaStrings }
						mediaExpand={ media.mediaExpand }
						mediaIcons={ media.mediaIcons }
					/>
				) ) }
			</div>
		</>
	);
}
