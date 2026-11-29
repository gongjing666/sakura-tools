/**
 * The statistics tab: one ticket of six KPI cells, the recent-history table with its own
 * pagination, and the reset button. Paging asks the server for one page; the
 * document never navigates.
 */

import { useState } from 'react';
import { Badge, BusyLabel, Card } from '../shared/ui.jsx';
import { call } from './transport.js';

/**
 * One KPI cell, optionally with a progress bar.
 *
 * @param {Object} props Kpi.
 * @return {JSX.Element} Kpi.
 */
function Kpi( { kpi } ) {
	return (
		<article className="kpi">
			<span className="kpi__label">{ kpi.label }</span>
			<strong className="kpi__value">
				{ kpi.value }
				{ kpi.unit ? <small>{ kpi.unit }</small> : null }
			</strong>
			{ kpi.sub ? <span className="kpi__sub">{ kpi.sub }</span> : null }
			{ 'number' === typeof kpi.progress ? (
				<div className="kpi__progress">
					<div className="progress">
						<span className="progress__bar" style={ { width: `${ Math.min( 100, Math.max( 0, kpi.progress ) ) }%` } } />
					</div>
				</div>
			) : null }
		</article>
	);
}

/**
 * The history table plus its pagination footer.
 *
 * @param {Object} props Card, transport and callbacks.
 * @return {JSX.Element} Table.
 */
function History( { card, rest, strings, onError } ) {
	const [ rows, setRows ] = useState( card.rows || [] );
	const [ pagination, setPagination ] = useState( card.pagination );
	const [ sort, setSort ] = useState( card.sort || { key: 'time', dir: 'desc' } );
	const [ busy, setBusy ] = useState( false );

	const load = async ( page, perPage, nextSort = sort ) => {
		setBusy( true );
		onError( '' );

		try {
			const query = new URLSearchParams( {
				page: String( page ),
				per_page: String( perPage ),
				sort: nextSort.key,
				dir: nextSort.dir,
			} );
			const payload = await call( rest, strings, `?${ query.toString() }` );

			const historyPayload = payload.history || ( payload.data && payload.data.history );

			if ( historyPayload ) {
				setRows( historyPayload.rows || [] );
				setPagination( historyPayload.pagination );

				if ( historyPayload.sort ) {
					setSort( historyPayload.sort );
				}
			}
		} catch ( failure ) {
			onError( failure.message );
		} finally {
			setBusy( false );
		}
	};

	const { page, per_page: perPage, total, pages, options } = pagination;
	const columns = card.columns || [];
	const labels = columns.map( ( column ) => column.label );
	const sortableColumns = columns.filter( ( column ) => column.sortable );

	const applySort = ( next ) => {
		if ( busy ) {
			return;
		}

		setSort( next );
		load( 1, perPage, next );
	};

	const changeSort = ( key ) => {
		applySort( {
			key,
			dir: sort.key === key && 'asc' === sort.dir ? 'desc' : 'asc',
		} );
	};

	const changeDirection = () => {
		applySort( { ...sort, dir: 'asc' === sort.dir ? 'desc' : 'asc' } );
	};

	return (
		<>
			<div className="table-sort">
				<label className="table-sort__label" htmlFor="sakura-stats-sort">{ strings.sortLabel }</label>
				<select
					id="sakura-stats-sort"
					className="table-sort__select"
					value={ sort.key }
					onChange={ ( event ) => {
						if ( event.target.value !== sort.key ) {
							applySort( { key: event.target.value, dir: 'asc' } );
						}
					} }
					disabled={ busy }
				>
					{ sortableColumns.map( ( column ) => (
						<option key={ column.key } value={ column.key }>{ column.label }</option>
					) ) }
				</select>
				<button
					type="button"
					className="table-sort__direction"
					onClick={ changeDirection }
					disabled={ busy }
					aria-label={ strings.sortDirection }
				>
					<span aria-hidden="true">{ 'asc' === sort.dir ? '↑' : '↓' }</span>
					{ 'asc' === sort.dir ? strings.sortAscending : strings.sortDescending }
				</button>
			</div>
			<div className="table-scroll">
				<table className="table table--responsive" id="sakura-stats-history" aria-busy={ busy }>
					<thead>
						<tr>
							{ columns.map( ( column ) => {
								if ( ! column.sortable ) {
									return <th key={ column.key } scope="col">{ column.label }</th>;
								}

								const active = sort.key === column.key;
								const ariaSort = active ? ( 'asc' === sort.dir ? 'ascending' : 'descending' ) : 'none';
								const label = `${ strings.sortBy || '按列排序' }：${ column.label }`;
								return (
									<th key={ column.key } scope="col" aria-sort={ ariaSort }>
										<button
											type="button"
											className="table__sort"
											onClick={ () => changeSort( column.key ) }
											disabled={ busy }
											aria-label={ label }
											title={ label }
										>
											<span>{ column.label }</span>
											<span className={ 'table__sort-arrow' + ( active ? ' is-active' : '' ) } aria-hidden="true">
												{ active ? ( 'asc' === sort.dir ? '▲' : '▼' ) : '↕' }
											</span>
										</button>
									</th>
								);
							} ) }
						</tr>
					</thead>
					<tbody>
						{ rows.length === 0 ? (
							<tr className="stats-empty">
								<td colSpan={ columns.length }>{ card.empty }</td>
							</tr>
						) : (
							rows.map( ( row, index ) => (
								<tr key={ `${ row.time }|${ row.name }|${ index }` }>
									<td data-label={ labels[ 0 ] }>{ row.time }</td>
									<td data-label={ labels[ 1 ] }>
										{ row.url ? <a href={ row.url }>{ row.name }</a> : row.name }
									</td>
									<td data-label={ labels[ 2 ] }>{ row.format }</td>
									<td data-label={ labels[ 3 ] }>{ row.engine }</td>
									<td data-label={ labels[ 4 ] }>{ row.source }</td>
									<td data-label={ labels[ 5 ] }>{ row.size }</td>
									<td data-label={ labels[ 6 ] }>
										<Badge tone={ row.badge.tone } title={ row.badge.title || undefined }>
											{ row.badge.label }
										</Badge>
									</td>
								</tr>
							) )
						) }
					</tbody>
				</table>
			</div>
			<div className="pagination">
				<div className="pagination__sizes" role="group" aria-label={ strings.perPage }>
					<span>{ strings.perPage }</span>
					{ options.map( ( size ) => (
						<button
							key={ size }
							type="button"
							className={ 'pagination__link' + ( size === perPage ? ' is-current' : '' ) }
							disabled={ busy }
							onClick={ () => load( 1, size ) }
						>
							{ size }
						</button>
					) ) }
				</div>
				<span className="pagination__summary">
					{ strings.totalRows.replace( '%s', String( total ) ) }
				</span>
				<div className="pagination__pages">
					<button
						type="button"
						className="pagination__link"
						aria-label={ strings.prev }
						disabled={ busy || page <= 1 }
						onClick={ () => load( page - 1, perPage ) }
					>
						‹
					</button>
					<span>
						{ page } / { pages }
					</span>
					<button
						type="button"
						className="pagination__link"
						aria-label={ strings.next }
						disabled={ busy || page >= pages }
						onClick={ () => load( page + 1, perPage ) }
					>
						›
					</button>
				</div>
			</div>
		</>
	);
}

/**
 * Statistics tab body.
 *
 * @param {Object} props Boot payload and callbacks.
 * @return {JSX.Element} Body.
 */
export default function StatsPage( { boot, onError, onNotice, onHead } ) {
	const { strings, rest } = boot;
	const [ kpis, setKpis ] = useState( boot.data.kpis || [] );
	const [ history, setHistory ] = useState( boot.data.history );
	const [ resetting, setResetting ] = useState( false );

	const reset = async () => {
		if ( resetting ) {
			return;
		}

		if ( typeof window.confirm === 'function' && ! window.confirm( strings.resetConfirm ) ) {
			return;
		}

		setResetting( true );
		onError( '' );

		try {
			const payload = await call( rest, strings, '/reset', {} );

			if ( payload.payload ) {
				setKpis( payload.payload.data.kpis || [] );
				setHistory( payload.payload.data.history || history );

				if ( payload.payload.head && onHead ) {
					onHead( payload.payload.head );
				}
			}

			if ( payload.notice ) {
				onNotice( payload.notice );
			}
		} catch ( failure ) {
			onError( failure.message );
		} finally {
			setResetting( false );
		}
	};

	return (
		<>
			<section className="kpis kpis--ticket" aria-label={ boot.page.title }>
				{ kpis.map( ( kpi ) => (
					<Kpi key={ kpi.label } kpi={ kpi } />
				) ) }
			</section>
			<div className="card-grid" data-sakura-layout="stats">
				<Card card={ history }>
					<History card={ history } rest={ rest } strings={ strings } onError={ onError } />
				</Card>
			</div>
			<div className="page-savebar">
				<button
					type="button"
					className="btn btn--danger"
					disabled={ resetting }
					onClick={ reset }
				>
					<BusyLabel idle={ strings.reset } active={ strings.working } busy={ resetting } />
				</button>
			</div>
		</>
	);
}
