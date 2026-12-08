/**
 * 环境自检：依赖检查、版本标识与一键修复。
 *
 * 检查结果全部由服务端算好（label/value/tone/note/fix），前端只负责显示、
 * 发起修复动作并合并服务端回传的新结果与页头状态。
 */
import { useRef, useState } from 'react';
import { BusyLabel, Card, PageHead, Prompt } from '../shared/ui.jsx';
import { Dialog } from '../shared/Dialog.jsx';
import RowsList from '../lottery/rows.jsx';
import { errorMessage, promptFor, request } from '../lottery/transport.js';

function cardById( cards, id ) {
	return ( Array.isArray( cards ) ? cards : [] ).find( ( card ) => card.id === id ) || { rows: [] };
}

export default function App( { boot } ) {
	const strings = boot.strings || {};
	const rest = boot.rest || {};
	const cards = boot.cards || [];
	const actions = cardById( cards, 'env-repair' ).actions || [];
	const notes = cardById( cards, 'env-repair' ).notes || [];

	const [ head, setHead ] = useState( boot.head );
	const [ checks, setChecks ] = useState( cardById( cards, 'env-checks' ).rows || [] );
	const [ summary, setSummary ] = useState( cardById( cards, 'env-checks' ).summary || {} );
	const [ versions, setVersions ] = useState( cardById( cards, 'env-versions' ).rows || [] );
	const [ busy, setBusy ] = useState( '' );
	const [ checking, setChecking ] = useState( false );
	const [ confirm, setConfirm ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ error, setError ] = useState( '' );
	const openerRef = useRef( null );
	const checksTitleRef = useRef( null );

	const apply = ( payload ) => {
		const data = payload && payload.data;
		if ( ! data ) {
			return;
		}

		if ( Array.isArray( data.checks ) ) {
			setChecks( data.checks );
		}

		if ( Array.isArray( data.versions ) ) {
			setVersions( data.versions );
		}

		if ( data.summary ) {
			setSummary( data.summary );
		}

		if ( payload.head ) {
			setHead( payload.head );
		}
	};

	const recheck = async ( keepMessage = false ) => {
		setChecking( true );

		if ( ! keepMessage ) {
			setError( '' );
		}

		const result = await request( rest.health, rest.nonce );
		setChecking( false );

		if ( ! result.ok ) {
			setError( errorMessage( result, strings ) );

			return;
		}

		apply( result.payload );
	};

	const runStep = async ( step ) => {
		setConfirm( null );
		setBusy( step );
		setError( '' );
		const result = await request( rest.repair, rest.nonce, 'POST', { step } );
		setBusy( '' );

		if ( ! result.ok ) {
			setError( errorMessage( result, strings ) );
			// Refresh the table without wiping the message we just set.
			recheck( true );

			return;
		}

		apply( result.payload );
		setNotice(
			promptFor(
				strings,
				'ok',
				strings.repaired,
				( result.payload.notice && result.payload.notice.text ) || strings.repaired
			)
		);
	};

	const checksCard = cardById( cards, 'env-checks' );
	const versionsCard = cardById( cards, 'env-versions' );
	const repairCard = cardById( cards, 'env-repair' );

	return (
		<>
			<PageHead head={ head } />
			<div className="card-grid" data-sakura-layout={ boot.page && boot.page.id } data-sakura-group="main">
				<Card
					titleRef={ checksTitleRef }
					card={ checksCard }
					actions={
						<button
							type="button"
							className="btn btn--ghost btn--small"
							aria-busy={ checking ? 'true' : undefined }
							disabled={ checking || Boolean( busy ) }
							onClick={ recheck }
						>
							<BusyLabel idle={ strings.recheck } active={ strings.checking } busy={ checking } />
						</button>
					}
				>
					<RowsList
						rows={ checks }
						strings={ strings }
						compact={ Boolean( checksCard.compact ) }
						busy={ Boolean( busy ) || checking }
						onFix={ ( step, element ) => {
							if ( element ) {
								openerRef.current = element;
							}

							setConfirm( actions.find( ( action ) => action.key === step ) || { key: step, label: step } );
						} }
					/>
					{ error ? (
						<p className="lottery-note" role="alert">{ error }</p>
					) : null }
				</Card>

				<Card card={ versionsCard }>
					<RowsList
						rows={ versions }
						strings={ strings }
						compact={ Boolean( versionsCard.compact ) }
						split={ Boolean( versionsCard.split ) }
					/>
				</Card>

				<Card card={ repairCard }>
					<div className="lottery-repair">
						{ actions.map( ( action ) => (
							<div className="lottery-repair__item" key={ action.key }>
								<button
									type="button"
									className={ 'primary' === action.variant ? 'btn btn--primary' : 'btn' }
									aria-busy={ busy === action.key ? 'true' : undefined }
									disabled={ Boolean( busy ) || checking }
									onClick={ ( event ) => {
										openerRef.current = event.currentTarget;
										setConfirm( action );
									} }
								>
									<BusyLabel idle={ action.label } active={ strings.running } busy={ busy === action.key } />
								</button>
								{ action.hint ? <p>{ action.hint }</p> : null }
							</div>
						) ) }
					</div>
					{ notes.length ? (
						<ul className="lottery-note">
							{ notes.map( ( line, index ) => <li key={ index }>{ line }</li> ) }
						</ul>
					) : null }
				</Card>
			</div>

			{ confirm ? (
				<Dialog
					tone="warn"
					title={ strings.confirmTitle }
					message={ strings.confirmBody }
					mascot={ strings.mascot }
					confirmLabel={ strings.confirm }
					cancelLabel={ strings.cancel }
					busy={ Boolean( busy ) }
					onConfirm={ () => runStep( confirm.key ) }
					onClose={ () => setConfirm( null ) }
					returnFocus={ openerRef }
				/>
			) : null }

			{ notice ? (
				<Prompt notice={ notice } onClose={ () => setNotice( null ) } returnFocus={ checksTitleRef } />
			) : null }
		</>
	);
}
