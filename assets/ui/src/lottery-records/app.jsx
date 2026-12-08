/**
 * 中奖记录：筛选、人工发放与分页。
 *
 * 页面按生产旧插件的区块顺序组织：时间范围、六列筛选、五列统计、
 * 满宽可横滚表格和分页；只把视觉语言换成樱花 V2 令牌。
 */
import { useRef, useState } from 'react';
import { Card, PageHead, Prompt } from '../shared/ui.jsx';
import { Dialog } from '../shared/Dialog.jsx';
import { errorMessage, promptFor, request } from '../lottery/transport.js';
import {
	fill,
	options,
	queryString,
	RangeButtons,
	Pager,
	SectionTitle,
	StatGrid,
	StatusPill,
	statusTone,
} from '../lottery-ledger/shared.jsx';

const GAMES = [
	{ value: 'wheel', label: 'gameWheel' },
	{ value: 'scratch', label: 'gameScratch' },
	{ value: 'dice', label: 'gameDice' },
];

const STATUSES = [
	{ value: 'pending_claim', label: 'statusPendingClaim' },
	{ value: 'claim_submitted', label: 'statusClaimSubmitted' },
	{ value: 'shipped', label: 'statusShipped' },
	{ value: 'manual_pending', label: 'statusManualPending' },
	{ value: 'awarded', label: 'statusAwarded' },
	{ value: 'card_ready', label: 'statusCardReady' },
	{ value: 'coupon_pending', label: 'statusCouponPending' },
	{ value: 'coupon_ready', label: 'statusCouponReady' },
	{ value: 'processing', label: 'statusProcessing' },
	{ value: 'fulfilled', label: 'statusFulfilled' },
	{ value: 'failed', label: 'statusFailed' },
	{ value: 'cancelled', label: 'statusCancelled' },
];

const PRIZE_TYPES = [
	{ value: 'points', label: 'typePoints' },
	{ value: 'balance', label: 'typeBalance' },
	{ value: 'zib_card_pass', label: 'typeCard' },
	{ value: 'virtual', label: 'typeVirtual' },
	{ value: 'physical', label: 'typePhysical' },
	{ value: 'coupon', label: 'typeCoupon' },
];

const DEFAULTS = {
	range: '7d',
	start: '',
	end: '',
	game: '',
	status: '',
	prize_type: '',
	user: '',
	request: '',
	anomaly: false,
	per_page: 50,
	page: 1,
};

function statusLabel( status, strings ) {
	const hit = STATUSES.find( ( item ) => item.value === status );
	return hit ? ( strings[ hit.label ] || status ) : status;
}

function actionsFor( status ) {
	if ( [ 'claim_submitted', 'shipped', 'manual_pending' ].includes( status ) ) {
		return [ 'fulfilled', 'cancelled' ];
	}

	if ( 'pending_claim' === status ) {
		return [ 'cancelled' ];
	}

	return [];
}

function RecordsPage( { card, rest, strings } ) {
	const initial = card.records || { items: [], total: 0, pages: 1, page: 1, per_page: 50, stats: {} };
	const [ data, setData ] = useState( initial );
	const [ draft, setDraft ] = useState( DEFAULTS );
	const [ applied, setApplied ] = useState( DEFAULTS );
	const [ busy, setBusy ] = useState( false );
	const [ pending, setPending ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ error, setError ] = useState( '' );
	const openerRef = useRef( null );
	const titleRef = useRef( null );

	const fetchPage = async ( next ) => {
		setBusy( true );
		setError( '' );
		const result = await request( rest.records + '?' + queryString( next ), rest.nonce );
		setBusy( false );

		if ( ! result.ok ) {
			setError( errorMessage( result, strings ) );

			return;
		}

		setData( result.payload.data || { items: [], total: 0, pages: 1, page: 1, per_page: 50, stats: {} } );
		setApplied( next );
		setDraft( next );
	};

	const apply = () => fetchPage( { ...draft, page: 1 } );

	const reset = () => {
		const next = { ...DEFAULTS };
		setDraft( next );
		fetchPage( next );
	};

	const changeRange = ( range, window ) => {
		const next = {
			...draft,
			range,
			start: ( window && window.start ) || '',
			end: ( window && window.end ) || '',
			page: 1,
		};
		setDraft( next );
		fetchPage( next );
	};

	const toggleAnomaly = () => {
		const next = { ...draft, anomaly: ! draft.anomaly, page: 1 };
		setDraft( next );
		fetchPage( next );
	};

	const goPage = ( page ) => fetchPage( { ...applied, page } );

	const confirm = async () => {
		const target = pending;
		setPending( null );
		setBusy( true );
		setError( '' );
		const result = await request( rest.records + '/' + target.id, rest.nonce, 'POST', { status: target.status } );
		setBusy( false );

		if ( ! result.ok ) {
			setError( 409 === result.status ? strings.transitionInvalid : errorMessage( result, strings ) );

			return;
		}

		setNotice( promptFor( strings, 'ok', strings.updated, strings.updated ) );
		await fetchPage( { ...applied, page: data.page } );
	};

	const stats = data.stats || {};
	const items = data.items || [];
	const total = Number( data.total || 0 );
	const pages = Math.max( 1, Number( data.pages || 1 ) );
	const page = Number( data.page || 1 );
	const perPage = Number( data.per_page || applied.per_page || 50 );
	const filtered = Number( stats.filtered ?? total );
	const anomaly = Number( stats.anomaly ?? 0 );
	const normal = Number( stats.normal ?? Math.max( 0, filtered - anomaly ) );
	const pendingManual = Number( stats.pending_manual ?? 0 );
	const anomalyRate = ( Number( stats.anomaly_rate || 0 ) * 100 ).toFixed( 1 );
	const normalRate = filtered ? ( normal * 100 / filtered ).toFixed( 1 ) : '0.0';
	const rangeStart = total ? ( page - 1 ) * perPage + 1 : 0;
	const rangeEnd = Math.min( page * perPage, total );

	const statsItems = [
		{ label: strings.filtered, value: filtered, note: strings.currentFilter },
		{ label: strings.normal, value: normal, note: normalRate + '%', tone: 'success' },
		{ label: strings.anomaly, value: anomaly, note: strings.anomalyNote, tone: anomaly ? 'danger' : '' },
		{ label: strings.anomalyRate, value: anomalyRate + '%', note: strings.byCurrent, tone: anomaly ? 'danger' : '' },
		{ label: strings.pending, value: pendingManual, note: strings.pendingNote, tone: pendingManual ? 'warning' : '' },
	];

	return (
		<Card
			card={ card }
			titleRef={ titleRef }
			className="lottery-ledger-card"
			actions={ <span className="lottery-ledger__count">{ fill( strings.total, total ) }</span> }
		>
			<div className="lottery-ledger">
				<RangeButtons value={ draft.range } start={ draft.start } end={ draft.end } onChange={ changeRange } strings={ strings } />

				<div className="lottery-ledger__filters">
					<div className="lottery-ledger__grid">
						<label className="lottery-ledger__field">
							<span>{ strings.game }</span>
							<select value={ draft.game } onChange={ ( event ) => setDraft( { ...draft, game: event.target.value } ) }>
								<option value="">{ strings.all }</option>
								{ options( GAMES, strings ) }
							</select>
						</label>
						<label className="lottery-ledger__field">
							<span>{ strings.status }</span>
							<select value={ draft.status } onChange={ ( event ) => setDraft( { ...draft, status: event.target.value } ) }>
								<option value="">{ strings.all }</option>
								{ options( STATUSES, strings ) }
							</select>
						</label>
						<label className="lottery-ledger__field">
							<span>{ strings.user }</span>
							<input type="search" value={ draft.user } placeholder={ strings.searchUser } onChange={ ( event ) => setDraft( { ...draft, user: event.target.value } ) } onKeyDown={ ( event ) => { if ( 'Enter' === event.key ) { apply(); } } } />
						</label>
						<label className="lottery-ledger__field">
							<span>{ strings.request }</span>
							<input type="search" value={ draft.request } placeholder={ strings.searchRequest } onChange={ ( event ) => setDraft( { ...draft, request: event.target.value } ) } onKeyDown={ ( event ) => { if ( 'Enter' === event.key ) { apply(); } } } />
						</label>
						<label className="lottery-ledger__field">
							<span>{ strings.type }</span>
							<select value={ draft.prize_type } onChange={ ( event ) => setDraft( { ...draft, prize_type: event.target.value } ) }>
								<option value="">{ strings.all }</option>
								{ options( PRIZE_TYPES, strings ) }
							</select>
						</label>
						<label className="lottery-ledger__field">
							<span>{ strings.perPage }</span>
							<select value={ draft.per_page } onChange={ ( event ) => setDraft( { ...draft, per_page: Number( event.target.value ) } ) }>
								<option value={ 20 }>{ strings.per20 }</option>
								<option value={ 50 }>{ strings.per50 }</option>
								<option value={ 100 }>{ strings.per100 }</option>
							</select>
						</label>
					</div>
					<div className="lottery-ledger__actions">
						<button type="button" className="btn btn--primary" disabled={ busy } onClick={ apply }>{ strings.filter }</button>
						<button type="button" className="btn btn--ghost" disabled={ busy } onClick={ reset }>{ strings.reset }</button>
						<button type="button" className={ 'btn btn--ghost' + ( draft.anomaly ? ' is-active' : '' ) } aria-pressed={ Boolean( draft.anomaly ) } disabled={ busy } onClick={ toggleAnomaly }>{ strings.onlyAnomaly }</button>
						<span className="lottery-ledger__match">{ strings.match } <strong>{ total }</strong> { strings.rows }</span>
					</div>
				</div>

				<StatGrid items={ statsItems } label={ strings.statsLabel } />

				<section className="lottery-ledger__section">
					<SectionTitle
						title={ strings.results }
						note={ fill( strings.showing, rangeStart, rangeEnd, total ) }
						aside={ strings.sortNote }
					/>
					<div className="lottery-ledger__table-scroll">
						<table className="lottery-ledger__table is-records">
							<thead>
								<tr>
									<th scope="col">{ strings.timeRequest }</th>
									<th scope="col">{ strings.user }</th>
									<th scope="col">{ strings.game }</th>
									<th scope="col">{ strings.prize }</th>
									<th scope="col">{ strings.cost }</th>
									<th scope="col">{ strings.status }</th>
									<th scope="col">{ strings.action }</th>
								</tr>
							</thead>
							<tbody>
								{ items.length ? items.map( ( row ) => (
									<tr key={ row.id }>
										<td data-label={ strings.time }>
											<span className="lottery-ledger__primary">{ row.created_at }</span>
											<code className="lottery-ledger__code" title={ row.request_uuid }>{ String( row.request_uuid || '' ).slice( 0, 8 ) }</code>
										</td>
										<td data-label={ strings.user }><span className="lottery-ledger__primary">{ '#' + row.user_id }</span></td>
										<td data-label={ strings.game }>{ 'wheel' === row.game ? strings.gameWheel : ( 'scratch' === row.game ? strings.gameScratch : strings.gameDice ) }</td>
										<td data-label={ strings.prize }>
											<span className="lottery-ledger__primary">{ row.prize_name }</span>
											{ row.prize_type ? <span className="lottery-ledger__sub">{ row.prize_type }</span> : null }
										</td>
										<td data-label={ strings.cost }>{ row.cost_type } { row.cost_amount }</td>
										<td data-label={ strings.status }>
											<StatusPill tone={ statusTone( row.award_status ) }>{ statusLabel( row.award_status, strings ) }</StatusPill>
										</td>
										<td data-label={ strings.action }>
											<div className="lottery-ledger__row-actions">
												{ actionsFor( row.award_status ).map( ( status ) => (
													<button
														key={ status }
														type="button"
														className={ 'btn btn--small ' + ( 'cancelled' === status ? 'btn--danger' : 'btn--ghost' ) }
														disabled={ busy }
														onClick={ ( event ) => {
															openerRef.current = event.currentTarget;
															setPending( { id: row.id, status } );
														} }
													>
														{ 'fulfilled' === status ? strings.grant : strings.cancelAction }
													</button>
												) ) }
											</div>
										</td>
									</tr>
								) ) : (
									<tr><td className="lottery-ledger__empty" colSpan={ 7 }>{ strings.empty }</td></tr>
								) }
							</tbody>
						</table>
					</div>
				</section>

				<Pager page={ page } pages={ pages } total={ total } busy={ busy } onPage={ goPage } strings={ strings } />

				{ error ? <p className="lottery-note" role="alert">{ error }</p> : null }
			</div>

			{ pending ? (
				<Dialog
					tone={ 'cancelled' === pending.status ? 'bad' : 'info' }
					title={ 'cancelled' === pending.status ? strings.cancelAction : strings.grant }
					message={ strings.confirmBody }
					mascot={ strings.mascot }
					confirmLabel={ strings.confirm }
					cancelLabel={ strings.cancel }
					confirmVariant={ 'cancelled' === pending.status ? 'danger' : 'primary' }
					busy={ busy }
					onConfirm={ confirm }
					onClose={ () => setPending( null ) }
					returnFocus={ openerRef }
				/>
			) : null }

			{ notice ? <Prompt notice={ notice } onClose={ () => setNotice( null ) } returnFocus={ titleRef } /> : null }
		</Card>
	);
}

export default function App( { boot } ) {
	const cards = boot.cards || [];
	const strings = boot.strings || {};
	const rest = boot.rest || {};
	const page = boot.page || {};

	return (
		<>
			<PageHead head={ boot.head } />
			<div className="card-grid" data-sakura-layout={ page.id } data-sakura-group="main">
				{ cards.map( ( card ) => <RecordsPage key={ card.id } card={ card } rest={ rest } strings={ strings } /> ) }
			</div>
		</>
	);
}
