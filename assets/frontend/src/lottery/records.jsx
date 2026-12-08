/**
 * Recent-win table. Status text comes from the server so a new award status
 * never falls back to an English slug.
 */

import { memo } from 'react';

import { SectionHeading } from './components.jsx';

export const RecordsTable = memo( function RecordsTable( { loggedIn, records, strings } ) {
	if ( ! loggedIn ) {
		return <div className="sakura-lottery-empty-line">{ strings.recordsLogin }</div>;
	}

	if ( ! records || ! records.items || ! records.items.length ) {
		return <div className="sakura-lottery-empty-line">{ strings.recordsEmpty }</div>;
	}

	return (
		<div className="sakura-lottery-record-table" role="table">
			<div className="sakura-lottery-record-row is-head" role="row">
				<span>{ strings.time }</span>
				<span>{ strings.game }</span>
				<span>{ strings.prize }</span>
				<span>{ strings.status }</span>
			</div>
			{ records.items.map( ( item ) => (
				<div
					key={ item.id }
					className="sakura-lottery-record-row"
					role="row"
					data-request-id={ item.id }
				>
					<span>{ item.time }</span>
					<span>{ item.game_label }</span>
					<strong>{ item.prize }</strong>
					<span className="sakura-lottery-status">{ item.status }</span>
				</div>
			) ) }
		</div>
	);
} );

/*
 * 记录卡片。records 是 App 的独立 state（中奖动画结束才 addRecord），所以它必须
 * 作为 prop 传进来；引用一变，memo 就会重渲染，追加记录不会丢。
 */
export const RecordsCard = memo( function RecordsCard( { loggedIn, records, strings } ) {
	return (
		<section className="sakura-lottery-section-card sakura-lottery-records">
			<SectionHeading
				title={ strings.recordsTitle }
				action={
					records?.view_url ? (
						<a href={ records.view_url }>{ strings.viewAll }</a>
					) : null
				}
			/>
			<div data-records-list>
				<RecordsTable loggedIn={ loggedIn } records={ records } strings={ strings } />
			</div>
		</section>
	);
} );
