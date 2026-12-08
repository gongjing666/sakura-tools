/**
 * 经济自检：三种玩法的期望与返还率 + 骰子棋盘仿真分布。
 *
 * 行文案由服务端拼好（成本、期望、返还率、判定），重新测算后服务端回传
 * sections 与新的页头状态，前端直接替换，不在本地复算。
 */
import { useRef, useState } from 'react';
import { BusyLabel, Card, PageHead, Prompt } from '../shared/ui.jsx';
import RowsList from '../lottery/rows.jsx';
import { errorMessage, promptFor, request } from '../lottery/transport.js';

function cardById( cards, id ) {
	return ( Array.isArray( cards ) ? cards : [] ).find( ( card ) => card.id === id ) || {};
}

export default function App( { boot } ) {
	const cards = boot.cards || [];
	const strings = boot.strings || {};
	const rest = boot.rest || {};
	const initialGames = cardById( cards, 'econ-games' );
	const initialDice = cardById( cards, 'econ-dice' );

	const [ head, setHead ] = useState( boot.head );
	const [ games, setGames ] = useState( {
		rows: initialGames.rows || [],
		issues: initialGames.issues || [],
		pass: Boolean( initialGames.pass ),
	} );
	const [ dice, setDice ] = useState( {
		rows: initialDice.rows || [],
		distribution: initialDice.distribution || [],
		unavailable: initialDice.unavailable || '',
	} );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const [ error, setError ] = useState( '' );
	const titleRef = useRef( null );

	const refresh = async () => {
		setBusy( true );
		setError( '' );
		const result = await request( rest.recalc, rest.nonce, 'POST', {} );
		setBusy( false );

		if ( ! result.ok ) {
			setError( errorMessage( result, strings ) );

			return;
		}

		const sections = result.payload.sections || {};
		if ( sections[ 'econ-games' ] ) {
			setGames( {
				rows: sections[ 'econ-games' ].rows || [],
				issues: sections[ 'econ-games' ].issues || [],
				pass: Boolean( sections[ 'econ-games' ].pass ),
			} );
		}

		if ( sections[ 'econ-dice' ] ) {
			setDice( {
				rows: sections[ 'econ-dice' ].rows || [],
				distribution: sections[ 'econ-dice' ].distribution || [],
				unavailable: sections[ 'econ-dice' ].unavailable || '',
			} );
		}

		if ( result.payload.head ) {
			setHead( result.payload.head );
		}

		setNotice( promptFor( strings, 'ok', strings.refreshed, ( result.payload.notice && result.payload.notice.text ) || strings.refreshed ) );
	};

	return (
		<>
			<PageHead head={ head } />
			<div className="card-grid" data-sakura-layout={ boot.page && boot.page.id } data-sakura-group="main">
				<Card
					titleRef={ titleRef }
					card={ cardById( cards, 'econ-games' ) }
					actions={
						<button
							type="button"
							className="btn btn--ghost btn--small"
							aria-busy={ busy ? 'true' : undefined }
							disabled={ busy }
							onClick={ refresh }
						>
							<BusyLabel idle={ strings.refresh } active={ strings.refreshing } busy={ busy } />
						</button>
					}
				>
					<RowsList rows={ games.rows } strings={ strings } />

					{ games.issues.length ? (
						<div className="lottery-issues">
							<ul>
								{ games.issues.map( ( issue, index ) => <li key={ index }>{ issue }</li> ) }
							</ul>
						</div>
					) : (
						<div className="lottery-issues lottery-issues--ok">
							<ul>
								<li>{ strings.healthy }</li>
							</ul>
						</div>
					) }

					{ error ? <p className="lottery-note" role="alert">{ error }</p> : null }
				</Card>

				<Card card={ cardById( cards, 'econ-dice' ) }>
					{ dice.unavailable ? (
						<p className="lottery-note">{ dice.unavailable }</p>
					) : null }

					<RowsList rows={ dice.rows } strings={ strings } />

					{ dice.distribution.length ? (
						<details className="lottery-details" open>
							<summary>{ strings.distribution || strings.name }</summary>
							<div className="table-scroll">
								<table className="table table--responsive">
									<thead>
										<tr>
											<th scope="col">{ strings.index }</th>
											<th scope="col">{ strings.name }</th>
											<th scope="col">{ strings.hits }</th>
											<th scope="col">{ strings.share }</th>
										</tr>
									</thead>
									<tbody>
										{ dice.distribution.map( ( row ) => (
											<tr key={ row.index }>
												<td data-label={ strings.index }>{ row.index }</td>
												<td data-label={ strings.name }>{ row.name }</td>
												<td data-label={ strings.hits }>{ Number( row.hits ).toLocaleString() }</td>
												<td data-label={ strings.share }>{ row.share }</td>
											</tr>
										) ) }
									</tbody>
								</table>
							</div>
						</details>
					) : null }
				</Card>
			</div>

			{ notice ? <Prompt notice={ notice } onClose={ () => setNotice( null ) } returnFocus={ titleRef } /> : null }
		</>
	);
}
