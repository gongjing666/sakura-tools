/**
 * 审计日志：筛选、五列统计、业务事件表与详情。
 *
 * 与中奖记录共用旧插件的区块几何，但筛选、分页和详情请求完全独立。
 */
import { useRef, useState } from 'react';
import { Card, PageHead } from '../shared/ui.jsx';
import { Dialog } from '../shared/Dialog.jsx';
import { errorMessage, request } from '../lottery/transport.js';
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

const STATUSES = [
	{ value: 'success', label: 'ok' },
	{ value: 'failed', label: 'bad' },
	{ value: 'warning', label: 'warn' },
];

const DEFAULTS = {
	range: '7d',
	start: '',
	end: '',
	event: '',
	status: '',
	user: '',
	request: '',
	per_page: 50,
	page: 1,
};

function statusLabel( status, strings ) {
	const hit = STATUSES.find( ( item ) => item.value === status );
	return hit ? ( strings[ hit.label ] || status ) : status;
}

function formatContext( value ) {
	if ( ! value ) {
		return '—';
	}

	if ( 'string' === typeof value ) {
		try {
			return JSON.stringify( JSON.parse( value ), null, 2 );
		} catch ( error ) {
			return value;
		}
	}

	return JSON.stringify( value, null, 2 );
}

function AuditPage( { card, rest, strings } ) {
	const initial = card.audit || { items: [], total: 0, pages: 1, page: 1, per_page: 50, stats: {} };
	const [ data, setData ] = useState( initial );
	const [ draft, setDraft ] = useState( DEFAULTS );
	const [ applied, setApplied ] = useState( DEFAULTS );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ detail, setDetail ] = useState( null );
	const [ detailBusy, setDetailBusy ] = useState( false );
	const openerRef = useRef( null );

	const fetchPage = async ( next ) => {
		setBusy( true );
		setError( '' );
		const result = await request( rest.audit + '?' + queryString( next ), rest.nonce );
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

	const goPage = ( page ) => fetchPage( { ...applied, page } );

	const openDetail = async ( row, event ) => {
		openerRef.current = event.currentTarget;
		setDetailBusy( true );
		setError( '' );
		const result = await request( rest.audit + '/' + row.id, rest.nonce );
		setDetailBusy( false );

		if ( ! result.ok ) {
			setError( errorMessage( result, strings ) );

			return;
		}

		setDetail( ( result.payload.data && result.payload.data.audit ) || result.payload.data || null );
	};

	const stats = data.stats || {};
	const items = data.items || [];
	const total = Number( data.total || 0 );
	const pages = Math.max( 1, Number( data.pages || 1 ) );
	const page = Number( data.page || 1 );
	const perPage = Number( data.per_page || applied.per_page || 50 );
	const filtered = Number( stats.filtered ?? total );
	const successes = Number( stats.successes ?? 0 );
	const failures = Number( stats.failures ?? 0 );
	const eventTypes = Number( stats.event_types ?? 0 );
	const failureRate = ( Number( stats.failure_rate || 0 ) * 100 ).toFixed( 1 );
	const rangeStart = total ? ( page - 1 ) * perPage + 1 : 0;
	const rangeEnd = Math.min( page * perPage, total );

	const statsItems = [
		{ label: strings.filtered, value: filtered, note: strings.currentFilter },
		{ label: strings.successes, value: successes, note: ( filtered ? ( successes * 100 / filtered ).toFixed( 1 ) : '0.0' ) + '%', tone: 'success' },
		{ label: strings.failures, value: failures, note: strings.needsReview, tone: failures ? 'danger' : '' },
		{ label: strings.failureRate, value: failureRate + '%', note: strings.byCurrent, tone: failures ? 'danger' : '' },
		{ label: strings.eventTypes, value: eventTypes, note: strings.currentRange },
	];

	return (
		<Card
			card={ card }
			className="lottery-ledger-card"
			actions={ <span className="lottery-ledger__count">{ fill( strings.total, total ) }</span> }
		>
			<div className="lottery-ledger">
				<RangeButtons value={ draft.range } start={ draft.start } end={ draft.end } onChange={ changeRange } strings={ strings } />

				<div className="lottery-ledger__filters">
					<div className="lottery-ledger__grid">
						<label className="lottery-ledger__field">
							<span>{ strings.event }</span>
							<input type="search" value={ draft.event } placeholder={ strings.eventPlaceholder } onChange={ ( event ) => setDraft( { ...draft, event: event.target.value } ) } onKeyDown={ ( event ) => { if ( 'Enter' === event.key ) { apply(); } } } />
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
						<span className="lottery-ledger__match">{ strings.match } <strong>{ total }</strong> { strings.rows }</span>
					</div>
				</div>

				<StatGrid items={ statsItems } label={ strings.statsLabel } />

				<section className="lottery-ledger__section">
					<SectionTitle
						title={ strings.businessEvents }
						note={ fill( strings.showing, rangeStart, rangeEnd, total ) }
						aside={ strings.sortNote }
					/>
					<div className="lottery-ledger__table-scroll">
						<table className="lottery-ledger__table is-audit">
							<thead>
								<tr>
									<th scope="col">{ strings.time }</th>
									<th scope="col">{ strings.event }</th>
									<th scope="col">{ strings.status }</th>
									<th scope="col">{ strings.userRequest }</th>
									<th scope="col">{ strings.message }</th>
									<th scope="col">{ strings.action }</th>
								</tr>
							</thead>
							<tbody>
								{ items.length ? items.map( ( row ) => (
									<tr key={ row.id }>
										<td data-label={ strings.time }>{ row.created_at }</td>
										<td data-label={ strings.event }><span className="lottery-ledger__event">{ row.event_type }</span></td>
										<td data-label={ strings.status }><StatusPill tone={ statusTone( row.event_status ) }>{ statusLabel( row.event_status, strings ) }</StatusPill></td>
										<td data-label={ strings.userRequest }>
											<span className="lottery-ledger__primary">{ '#' + row.user_id }</span>
											{ row.request_uuid ? <code className="lottery-ledger__code" title={ row.request_uuid }>{ String( row.request_uuid ).slice( 0, 8 ) }</code> : null }
										</td>
										<td data-label={ strings.message }>{ row.message }</td>
										<td data-label={ strings.action }>
											<button type="button" className="btn btn--ghost btn--small" disabled={ busy || detailBusy } onClick={ ( event ) => openDetail( row, event ) }>{ strings.detail }</button>
										</td>
									</tr>
								) ) : (
									<tr><td className="lottery-ledger__empty" colSpan={ 6 }>{ strings.empty }</td></tr>
								) }
							</tbody>
						</table>
					</div>
				</section>

				<Pager page={ page } pages={ pages } total={ total } busy={ busy } onPage={ goPage } strings={ strings } />
				{ error ? <p className="lottery-note" role="alert">{ error }</p> : null }
			</div>

			{ detail ? (
				<Dialog
					tone="info"
					kicker="Audit"
					title={ strings.detailTitle }
					message={ '#' + detail.id }
					confirmLabel={ strings.closeLabel }
					mascot={ strings.mascot }
					onConfirm={ () => setDetail( null ) }
					onClose={ () => setDetail( null ) }
					returnFocus={ openerRef }
				>
					<dl className="lottery-ledger__detail">
						<div><dt>{ strings.time }</dt><dd>{ detail.created_at }</dd></div>
						<div><dt>{ strings.event }</dt><dd>{ detail.event_type }</dd></div>
						<div><dt>{ strings.status }</dt><dd>{ statusLabel( detail.event_status, strings ) }</dd></div>
						<div><dt>{ strings.user }</dt><dd>{ '#' + detail.user_id }</dd></div>
						<div><dt>{ strings.request }</dt><dd>{ detail.request_uuid || '—' }</dd></div>
						<div><dt>{ strings.message }</dt><dd>{ detail.message || '—' }</dd></div>
						<div><dt>{ strings.context }</dt><dd><pre>{ formatContext( detail.context ) }</pre></dd></div>
					</dl>
				</Dialog>
			) : null }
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
				{ cards.map( ( card ) => <AuditPage key={ card.id } card={ card } rest={ rest } strings={ strings } /> ) }
			</div>
		</>
	);
}
