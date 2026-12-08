/**
 * Shared pieces for the lottery records and audit ledgers.
 *
 * Both pages use the production plugin's block geometry: range buttons,
 * a six-column filter panel, five statistics, a full-width scrollable table
 * and a pagination bar. Only the rows and filters differ.
 */

import { useCallback, useRef, useState } from 'react';
import { DateTimeRangeDialog } from '../lottery/datetime.jsx';

export const RANGES = [
	{ value: 'today', label: 'labelToday' },
	{ value: '7d', label: 'label7d' },
	{ value: '30d', label: 'label30d' },
	{ value: 'all', label: 'labelAll' },
];

export const PER_PAGES = [ 20, 50, 100 ];

export function options( list, strings ) {
	return list.map( ( item ) => (
		<option key={ item.value } value={ item.value }>{ strings[ item.label ] || item.value }</option>
	) );
}

export function fill( template, ...values ) {
	let out = String( template || '' );

	values.forEach( ( value, index ) => {
		out = out.split( '%' + ( index + 1 ) + '$s' ).join( String( value ) );
	} );

	values.forEach( ( value ) => {
		out = out.replace( '%s', String( value ) );
	} );

	return out;
}

export function queryString( filters ) {
	const params = new URLSearchParams();
	Object.keys( filters ).forEach( ( key ) => {
		const value = filters[ key ];
		if ( '' !== value && null !== value && undefined !== value && false !== value ) {
			params.set( key, String( value ) );
		}
	} );

	return params.toString();
}

export function pageNumbers( page, pages ) {
	const numbers = new Set( [ 1, pages ] );

	for ( let index = Math.max( 1, page - 2 ); index <= Math.min( pages, page + 2 ); index += 1 ) {
		numbers.add( index );
	}

	return Array.from( numbers ).sort( ( a, b ) => a - b );
}

export function statusTone( status ) {
	if ( [ 'awarded', 'card_ready', 'coupon_ready', 'fulfilled', 'success' ].includes( status ) ) {
		return 'success';
	}

	if ( [ 'failed', 'bad' ].includes( status ) ) {
		return 'danger';
	}

	if ( [ 'coupon_pending', 'pending_claim', 'claim_submitted', 'manual_pending', 'processing', 'warning' ].includes( status ) ) {
		return 'warning';
	}

	return '';
}

/** '不限' when one side is empty, so a custom filter always reads as a range. */
function customWindowText( start, end, strings ) {
	if ( ! start && ! end ) {
		return '';
	}

	const none = strings.windowUnlimited || '不限';

	return ( start || none ) + ' ~ ' + ( end || none );
}

/**
 * Time-range filter for the two ledgers.
 *
 * Presets apply immediately. 「自定义」 opens the same activity-window dialog the
 * rules card uses, so one dialog picks both sides; the picked timestamps go to
 * the REST list unchanged (the service accepts date or Y-m-d H:i).
 *
 * @param {Object}   props          Props.
 * @param {string}   props.value    Applied range id (today|7d|30d|all|custom).
 * @param {string}   props.start    Custom window start.
 * @param {string}   props.end      Custom window end.
 * @param {Function} props.onChange Receives (range, window).
 * @param {Object}   props.strings  Payload strings.
 * @return {JSX.Element} Range row plus its dialog.
 */
export function RangeButtons( { value, start, end, onChange, strings } ) {
	const [ open, setOpen ] = useState( false );
	const trigger = useRef( null );

	// Stable: Dialog keys its focus timer on onClose.
	const close = useCallback( () => {
		setOpen( false );

		window.setTimeout( () => {
			if ( trigger.current ) {
				trigger.current.focus( { preventScroll: true } );
			}
		}, 0 );
	}, [] );

	const apply = ( next ) => {
		close();

		const empty = ! ( next && ( next.start || next.end ) );

		// 清空两侧等于不限时间，回落到「全部时间」而不是留一个空的自定义。
		onChange( empty ? 'all' : 'custom', empty ? { start: '', end: '' } : next );
	};

	const window_ = { start: start || '', end: end || '' };
	const custom = 'custom' === value ? customWindowText( window_.start, window_.end, strings ) : '';

	return (
		<div className="lottery-ledger__range">
			<span>{ strings.range }</span>
			{ RANGES.map( ( range ) => (
				<button
					key={ range.value }
					type="button"
					className={ 'btn btn--ghost btn--small' + ( value === range.value ? ' is-active' : '' ) }
					aria-pressed={ value === range.value }
					onClick={ () => onChange( range.value, { start: '', end: '' } ) }
				>
					{ strings[ range.label ] }
				</button>
			) ) }
			<button
				type="button"
				ref={ trigger }
				className={ 'btn btn--ghost btn--small' + ( 'custom' === value ? ' is-active' : '' ) }
				aria-pressed={ 'custom' === value }
				aria-haspopup="dialog"
				aria-expanded={ open ? 'true' : 'false' }
				onClick={ () => setOpen( true ) }
			>
				{ strings.labelCustom || '自定义' }
			</button>
			{ custom ? <span className="lottery-ledger__range-window">{ custom }</span> : null }

			{ open ? (
				<DateTimeRangeDialog
					idBase="lottery-range"
					value={ window_ }
					strings={ strings }
					onApply={ apply }
					onClose={ close }
					returnFocus={ trigger }
					endOfDay
				/>
			) : null }
		</div>
	);
}

export function Pager( { page, pages, total, busy, onPage, strings } ) {
	const jumpRef = useRef( null );

	if ( pages <= 1 ) {
		return null;
	}

	const numbers = pageNumbers( page, pages );
	let previous = 0;
	const jump = () => {
		const target = Number( jumpRef.current && jumpRef.current.value );

		if ( target >= 1 && target <= pages ) {
			onPage( target );
		}
	};

	return (
		<nav className="lottery-ledger__pager" aria-label={ strings.results }>
			<span>{ fill( strings.pageOf, page, pages, total ) }</span>
			<div className="lottery-ledger__pager-buttons">
				<button type="button" className="btn btn--ghost btn--small" disabled={ busy || page <= 1 } onClick={ () => onPage( 1 ) }>{ strings.first }</button>
				<button type="button" className="btn btn--ghost btn--small" disabled={ busy || page <= 1 } onClick={ () => onPage( page - 1 ) }>{ strings.prev }</button>
				{ numbers.map( ( number ) => {
					const gap = previous && number > previous + 1;
					previous = number;

					return (
						<span className="lottery-ledger__page-group" key={ number }>
							{ gap ? <i className="lottery-ledger__ellipsis" aria-hidden="true">…</i> : null }
							<button
								type="button"
								className={ 'btn btn--small ' + ( number === page ? 'btn--primary' : 'btn--ghost' ) }
								disabled={ busy }
								aria-current={ number === page ? 'page' : undefined }
								onClick={ () => onPage( number ) }
							>
								{ number }
							</button>
						</span>
					);
				} ) }
				<button type="button" className="btn btn--ghost btn--small" disabled={ busy || page >= pages } onClick={ () => onPage( page + 1 ) }>{ strings.next }</button>
				<button type="button" className="btn btn--ghost btn--small" disabled={ busy || page >= pages } onClick={ () => onPage( pages ) }>{ strings.last }</button>
				<label className="lottery-ledger__jump">
					<span>{ strings.jumpTo }</span>
					<input
						key={ page }
						ref={ jumpRef }
						type="number"
						min="1"
						max={ pages }
						defaultValue={ page }
						aria-label={ strings.jumpTo }
						disabled={ busy }
						onKeyDown={ ( event ) => { if ( 'Enter' === event.key ) { event.preventDefault(); jump(); } } }
					/>
					<button type="button" className="btn btn--ghost btn--small" disabled={ busy } onClick={ jump }>{ strings.jump }</button>
				</label>
			</div>
		</nav>
	);
}

export function StatGrid( { items, label } ) {
	return (
		<section className="lottery-ledger__stats" aria-label={ label }>
			{ items.map( ( item ) => (
				<div key={ item.label } className={ 'lottery-ledger__stat' + ( item.tone ? ' is-' + item.tone : '' ) }>
					<span>{ item.label }</span>
					<strong>{ item.value }</strong>
					{ item.note ? <small>{ item.note }</small> : null }
				</div>
			) ) }
		</section>
	);
}

export function SectionTitle( { title, note, aside } ) {
	return (
		<div className="lottery-ledger__section-title">
			<div>
				<h3>{ title }</h3>
				{ note ? <p>{ note }</p> : null }
			</div>
			{ aside ? <p>{ aside }</p> : null }
		</div>
	);
}

export function StatusPill( { tone, children } ) {
	return <span className={ 'lottery-ledger__pill' + ( tone ? ' is-' + tone : '' ) }>{ children }</span>;
}
