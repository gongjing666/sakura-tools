/**
 * The queue-control island.
 *
 * Two blocks: the upload queue (held reservations + failed attachments) and
 * the delete queue (everything that was already there). Each block owns its
 * own actions; releasing a lock never resends, and retrying a delete never
 * touches uploads.
 *
 * The first paint comes from the PHP bootstrap; every later number comes from
 * the polling snapshot. The server owns all derived values (states, rates,
 * ETAs, labels), this component owns selection, dialogs and the polling loop.
 *
 * The payload is the six-key page contract: boot.cards[0] is the queue card,
 * boot.data carries the snapshot, the polling cadence and the export URL, and
 * boot.rest is the base of the write routes.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { Dialog } from '../shared/Dialog.jsx';
import { Card, PageHead, Prompt } from '../shared/ui.jsx';
import DispatchCard from './dispatch.jsx';
import LivePanel from './live.jsx';
import QueueTable from './table.jsx';
import UploadQueue from './upload.jsx';
import { exportHref, fetchSnapshot, postAction, postRelease, postUploadRetry } from './transport.js';

export default function App( { boot } ) {
	const data = boot.data || {};
	const strings = boot.strings || {};
	const rest = boot.rest || {};
	const initial = data.snapshot || {};
	const cards = Array.isArray( boot.cards ) ? boot.cards : [];
	const notices = strings.notices || {};
	const [ head, setHead ] = useState( boot.head );
	const [ snapshot, setSnapshot ] = useState( initial );
	const [ state, setState ] = useState( initial.state || 'all' );
	const [ page, setPage ] = useState( ( initial.pagination || {} ).page || 1 );
	const [ perPage, setPerPage ] = useState( ( initial.pagination || {} ).per_page || data.per_page || 25 );
	const [ sort, setSort ] = useState( initial.sort || { key: '', dir: 'desc' } );
	const [ auto, setAuto ] = useState( true );
	const [ busy, setBusy ] = useState( '' );
	const [ selected, setSelected ] = useState( [] );
	const [ notice, setNotice ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ failures, setFailures ] = useState( 0 );
	const [ upload, setUpload ] = useState( data.upload || {} );
	const [ upPerPage, setUpPerPage ] = useState( ( ( data.upload || {} ).activity || {} ).per_page || 25 );
	const [ uploadSelected, setUploadSelected ] = useState( [] );
	const [ dropIds, setDropIds ] = useState( null );
	const baseline = useRef( {
		done: ( initial.counts || {} ).done || 0,
		pending: ( ( initial.counts || {} ).queued || 0 ) + ( ( initial.counts || {} ).running || 0 ),
	} );
	const latest = useRef( { state, page } );
	const uploadRef = useRef( upload );
	// Completed count when the card first rendered, so the live panel can show
	// progress since the operator started watching — same idea as the delete queue.
	const uploadBaseline = useRef( {
		done: ( ( ( data.upload || {} ).counts ) || {} ).ok || 0,
		pending: 0,
	} );
	const inflight = useRef( null );
	const timer = useRef( null );
	const alive = useRef( true );
	const firstEffect = useRef( true );

	latest.current = { state, page, sort };
	uploadRef.current = upload;

	const apply = useCallback( ( next ) => {
		if ( ! next ) {
			return;
		}

		// The poll answers with the delete snapshot, plus an upload slice when the
		// request carried pager params. Both blocks stay on one tick.
		if ( next.upload ) {
			setUpload( next.upload );
			setSnapshot( next.snapshot || {} );
		} else {
			setSnapshot( next );
		}

		const status = next.status || ( next.snapshot || {} ).status;

		if ( status ) {
			setHead( ( current ) => ( { ...current, status: { ...current.status, ...status } } ) );
		}

		setFailures( 0 );
		setError( '' );
	}, [] );

	const load = useCallback( async ( overrides ) => {
		if ( inflight.current ) {
			return;
		}

		const controller = new AbortController();
		inflight.current = controller;

		try {
			const next = await fetchSnapshot(
				rest,
				{
					state: latest.current.state,
					page: latest.current.page,
					per_page: perPage,
					sort: latest.current.sort.key,
					dir: latest.current.sort.dir,
					upage: ( overrides && overrides.upage ) || ( uploadRef.current.activity || {} ).page || 1,
					uper_page: ( overrides && overrides.uper_page ) || upPerPage,
					uresult: ( overrides && overrides.uresult ) || ( uploadRef.current.activity || {} ).filter || 'all',
					usort: ( overrides && overrides.usort ) || ( uploadRef.current.activity || {} ).sort?.key || '',
					udir: ( overrides && overrides.udir ) || ( uploadRef.current.activity || {} ).sort?.dir || 'desc',
					uq: ( overrides && undefined !== overrides.uq ) ? overrides.uq : ( ( uploadRef.current.activity || {} ).q || '' ),
					utype: ( overrides && undefined !== overrides.utype ) ? overrides.utype : ( ( uploadRef.current.activity || {} ).type || '' ),
					udays: ( overrides && undefined !== overrides.udays ) ? overrides.udays : ( ( uploadRef.current.activity || {} ).days || 0 ),
				},
				strings,
				controller.signal
			);

			if ( alive.current ) {
				apply( next );
			}
		} catch ( failure ) {
			if ( failure && 'AbortError' === failure.name ) {
				return;
			}

			if ( ! alive.current ) {
				return;
			}

			setFailures( ( count ) => count + 1 );
			setError( notices.refreshFail || '自动刷新失败，正在重试。' );
		} finally {
			if ( inflight.current === controller ) {
				inflight.current = null;
			}
		}
	}, [ apply, perPage, upPerPage, rest, notices.refreshFail, strings ] );

	useEffect( () => {
		alive.current = true;

		return () => {
			alive.current = false;

			if ( inflight.current ) {
				inflight.current.abort();
			}

			if ( timer.current ) {
				window.clearTimeout( timer.current );
			}
		};
	}, [] );

	useEffect( () => {
		if ( firstEffect.current ) {
			firstEffect.current = false;
			return;
		}

		load();
	}, [ state, page, sort, load ] );

	useEffect( () => {
		if ( ! auto || ( typeof document !== 'undefined' && document.hidden ) ) {
			return undefined;
		}

		const pending = ( snapshot.counts || {} ).queued || 0;
		const running = ( snapshot.counts || {} ).running || 0;
		const base = pending + running > 0 ? ( data.poll || {} ).active : ( data.poll || {} ).idle;
		const cap = ( data.poll || {} ).max || 30000;
		const delay = Math.min( cap, ( base || 15000 ) * Math.pow( 2, Math.min( 3, failures ) ) );

		timer.current = window.setTimeout( load, delay );

		return () => {
			if ( timer.current ) {
				window.clearTimeout( timer.current );
			}
		};
	}, [ auto, snapshot, failures, load, data.poll ] );

	useEffect( () => {
		const onVisibility = () => {
			if ( ! document.hidden && auto ) {
				load();
			}
		};

		document.addEventListener( 'visibilitychange', onVisibility );

		return () => document.removeEventListener( 'visibilitychange', onVisibility );
	}, [ auto, load ] );

	useEffect( () => {
		const url = new URL( window.location.href );

		if ( 'all' === state ) {
			url.searchParams.delete( 'state' );
		} else {
			url.searchParams.set( 'state', state );
		}

		if ( page <= 1 ) {
			url.searchParams.delete( 'paged' );
		} else {
			url.searchParams.set( 'paged', String( page ) );
		}

		/*
		 * Upload filters live in the URL too. They are a different slice of the
		 * same screen, so they get their own prefixed keys and are dropped when
		 * they sit at their default: a shared link should stay clean.
		 */
		const activity = upload.activity || {};
		const urlParams = [
			[ 'uresult', activity.filter && 'all' !== activity.filter ? activity.filter : '' ],
			[ 'uq', activity.q || '' ],
			[ 'utype', activity.type || '' ],
			[ 'udays', activity.days ? String( activity.days ) : '' ],
			[ 'upage', ( activity.page || 1 ) > 1 ? String( activity.page ) : '' ],
			[ 'uper_page', ( activity.per_page || 25 ) !== 25 ? String( activity.per_page ) : '' ],
		];

		urlParams.forEach( ( [ key, value ] ) => {
			if ( value ) {
				url.searchParams.set( key, String( value ) );
			} else {
				url.searchParams.delete( key );
			}
		} );

		window.history.replaceState( window.history.state, '', url.toString() );
	}, [ state, page, upload ] );

	const changeState = ( next ) => {
		if ( next === state ) {
			return;
		}

		setState( next );
		setPage( 1 );
		setSelected( [] );
	};

	const changePage = ( next ) => {
		if ( next === page ) {
			return;
		}

		setPage( next );
		setSelected( [] );
	};

	const changeSort = ( next ) => {
		setSort( next );
		setPage( 1 );
		setSelected( [] );
	};
	const toggle = ( id, checked ) => {
		setSelected( ( current ) => {
			if ( checked ) {
				return current.indexOf( id ) >= 0 ? current : current.concat( id );
			}

			return current.filter( ( value ) => value !== id );
		} );
	};

	const toggleAll = ( checked ) => {
		setSelected( checked ? ( snapshot.rows || [] ).map( ( row ) => row.id ) : [] );
	};

	const runAction = async ( action, ids ) => {
		if ( busy || ! ids.length ) {
			return;
		}

		setBusy( action );

		try {
			const answer = await postAction( rest, action, {
				ids,
				state,
				page,
				per_page: perPage,
					sort: sort.key,
					dir: sort.dir,
			}, strings );

			if ( answer.snapshot ) {
				apply( answer.snapshot );
			}

			setSelected( [] );
			setNotice( {
				tone: answer.tone || 'ok',
				kicker: notices.kicker,
				title: 'retry' === action ? notices.retryTitle : notices.dropTitle,
				message: answer.message || '',
			} );
		} catch ( failure ) {
			setNotice( {
				tone: 'bad',
				kicker: notices.kicker,
				title: notices.errorTitle,
				message: failure.message,
			} );
		} finally {
			setBusy( '' );
		}
	};

	/*
	 * Release one held reservation. This only clears the guard; the operator
	 * resends from the row below, which keeps "I assert it settled" and "send
	 * it again" as two separate decisions.
	 */
	const release = async ( row ) => {
		if ( busy || ! row ) {
			return;
		}

		setBusy( 'release' );

		try {
			const answer = await postRelease( rest, row.hash, row.token, strings );

			if ( answer.upload ) {
				setUpload( answer.upload );
			}

			setNotice( {
				tone: answer.tone || 'ok',
				kicker: ( notices.kicker || '' ),
				title: ( strings.upload || {} ).releasedTitle || '已解除',
				message: answer.message || '',
			} );
		} catch ( failure ) {
			setNotice( {
				tone: 'bad',
				kicker: notices.kicker,
				title: notices.errorTitle,
				message: failure.message,
			} );
		} finally {
			setBusy( '' );
		}
	};

	/*
	 * Resend failed uploads. Uses the sync retry route: uploads and deletes are
	 * different engines and must not share one button.
	 */
	const retryUpload = async ( attachmentIds ) => {
		if ( busy || ! attachmentIds || ! attachmentIds.length ) {
			return;
		}

		setBusy( 'upload-retry' );

		try {
			const answer = await postUploadRetry( upload.retry_url || '', attachmentIds, strings, rest.nonce );

			if ( answer.upload ) {
				setUpload( answer.upload );
			}

			setNotice( {
				tone: answer.tone || 'ok',
				kicker: notices.kicker,
				title: ( strings.upload || {} ).retriedTitle || '已重排上传',
				message: answer.message || '',
			} );
		} catch ( failure ) {
			setNotice( {
				tone: 'bad',
				kicker: notices.kicker,
				title: notices.errorTitle,
				message: failure.message,
			} );
		} finally {
			setBusy( '' );
		}
	};

	/*
	 * Paging the upload log must not touch the delete queue: it only swaps the
	 * upload slice, then asks for the next poll. Page numbers live in the
	 * payload, so the server stays the single source of the row window.
	 */
	const onUploadPage = ( next ) => {
		const activity = upload.activity || {};
		const target = Math.min( Math.max( 1, Number( next ) || 1 ), activity.pages || 1 );

		if ( target === ( activity.page || 1 ) || busy ) {
			return;
		}

		setUpload( ( current ) => ( { ...current, activity: { ...( current.activity || {} ), page: target } } ) );
		setBusy( 'upload-page' );
		load( { upage: target } ).finally( () => setBusy( '' ) );
	};

	/*
	 * Filtering mirrors the sync centre's reconcile chips: the server owns the
	 * counts and the row window, the client only names the slice it wants.
	 */
	const onUploadFilter = ( value ) => {
		const activity = upload.activity || {};
		const next = [ 'ok', 'fail', 'dead' ].indexOf( value ) >= 0 ? value : 'all';

		if ( next === ( activity.filter || 'all' ) || busy ) {
			return;
		}

		setUpload( ( current ) => ( { ...current, activity: { ...( current.activity || {} ), page: 1 } } ) );
		setBusy( 'upload-filter' );
		load( { upage: 1, uresult: next } ).finally( () => setBusy( '' ) );
	};

	/*
	 * Search / type / days all reshape the same slice, so they share one
	 * helper: reset to page 1, hand the server the new value, refresh once.
	 * Keeping them out of the poll params would make the next tick undo them.
	 */
	const applyUploadFilter = ( patch ) => {
		if ( busy ) {
			return;
		}

		setUpload( ( current ) => ( {
			...current,
			activity: { ...( current.activity || {} ), ...patch, page: 1 },
		} ) );
		setBusy( 'upload-filter' );
		load( { upage: 1, ...patch } ).finally( () => setBusy( '' ) );
	};

	const onUploadSearch = ( value ) => applyUploadFilter( { uq: String( value || '' ) } );
	const onUploadType = ( value ) => applyUploadFilter( { utype: String( value || '' ) } );
	const onUploadDays = ( value ) => applyUploadFilter( { udays: Number( value ) || 0 } );

	const onUploadPerPage = ( size ) => {
		if ( busy ) {
			return;
		}

		setUpPerPage( Number( size ) );
		setUpload( ( current ) => ( { ...current, activity: { ...( current.activity || {} ), page: 1 } } ) );
		setBusy( 'upload-page' );
		load( { upage: 1, uper_page: Number( size ) } ).finally( () => setBusy( '' ) );
	};

	/*
	 * Upload selection mirrors the delete queue: ids live in component state,
	 * the savebar derives what is actionable from the visible rows.
	 */
	const toggleUpload = ( id ) =>
		setUploadSelected( ( current ) =>
			current.indexOf( id ) >= 0 ? current.filter( ( value ) => value !== id ) : current.concat( id )
		);

	const toggleUploadAll = ( checked ) =>
		setUploadSelected( checked ? ( ( upload.activity || {} ).rows || [] ).map( ( row ) => row.id ) : [] );

	const onUploadSort = ( key, dir ) => {
		if ( busy ) {
			return;
		}

		setUpload( ( current ) => ( {
			...current,
			activity: { ...( current.activity || {} ), page: 1, sort: { key, dir } },
		} ) );
		setBusy( 'upload-sort' );
		load( { upage: 1, usort: key, udir: dir } ).finally( () => setBusy( '' ) );
	};

	const onUploadRetry = ( attachmentIds ) => {
		const ids = ( attachmentIds || [] ).filter( ( id ) => id > 0 );

		if ( ! ids.length ) {
			return;
		}

		retryUpload( ids );
	};

	const drop = ( ids ) => {
		if ( ! ids.length || busy ) {
			return;
		}

		setDropIds( ids );
	};

	const refresh = () => {
		if ( busy ) {
			return;
		}

		setBusy( 'refresh' );
		load().finally( () => setBusy( '' ) );
	};

	const selectedRows = ( snapshot.rows || [] ).filter( ( row ) => selected.indexOf( row.id ) >= 0 );
	const prompt = notice
		? {
			...strings.notice,
			...notice,
			closeLabel: ( strings.notice || {} ).closeLabel,
			button: ( strings.notice || {} ).button,
		}
		: null;
	const dropConfirm = strings.dropConfirm || {};

	return (
		<>
			<PageHead head={ head } />

			<div className="page-body">
				{ error ? (
					<div className="system-note" role="status" data-tone="warn">
						<p>{ error }</p>
					</div>
				) : null }

				<DispatchCard
					dispatch={ snapshot.dispatch || {} }
					strings={ strings }
					rest={ rest }
					onSaved={ ( answered ) =>
						setSnapshot( ( current ) => ( {
							...current,
							dispatch: { ...( current.dispatch || {} ), ...answered },
						} ) )
					}
				/>

				<Card card={ cards[0] || {} }>
					<UploadQueue
						upload={ upload }
						strings={ strings }
						busy={ busy }
						onRelease={ release }
						onRetry={ retryUpload }
						upPerPage={ upPerPage }
						onUploadPage={ onUploadPage }
						onUploadPerPage={ onUploadPerPage }
						onUploadFilter={ onUploadFilter }
						onUploadSearch={ onUploadSearch }
						onUploadType={ onUploadType }
						onUploadDays={ onUploadDays }
						auto={ auto }
						onToggleAuto={ () => setAuto( ( value ) => ! value ) }
						onRefresh={ refresh }
						selected={ uploadSelected }
						onToggle={ toggleUpload }
						onToggleAll={ toggleUploadAll }
						onUploadSort={ onUploadSort }
						onUploadRetry={ onUploadRetry }
						exportHref={ ( data.upload_export || {} ).url || '' }
						baseline={ uploadBaseline.current }
					/>
				</Card>

				<Card card={ cards[1] || {} } titleProps={ { tabIndex: -1, 'data-sakura-return-target': '1' } }>
					<LivePanel
						snapshot={ snapshot }
						strings={ strings }
						auto={ auto }
						busy={ busy }
						onToggle={ () => setAuto( ( value ) => ! value ) }
						onRefresh={ refresh }
						baseline={ baseline.current }
					/>
					<QueueTable
							sort={ sort }
							onSort={ changeSort }
						snapshot={ snapshot }
						strings={ strings }
						selected={ selected }
						onToggle={ toggle }
							onToggleAll={ toggleAll }
							onFilter={ changeState }
						onPage={ changePage }
						perPage={ perPage }
						onPerPage={ ( size ) => {
							setPerPage( Number( size ) );
							setPage( 1 );
						} }
						onRetry={ ( ids ) => runAction( 'retry', ids ) }
						onDrop={ drop }

						busy={ busy }
						exportHref={ exportHref( ( data.export || {} ).url || '', selectedRows.map( ( row ) => row.id ) ) }
					/>
				</Card>
			</div>

			{ prompt ? <Prompt notice={ prompt } onClose={ () => setNotice( null ) } /> : null }

			{ dropIds ? (
				<Dialog
					tone="bad"
					kicker={ notices.kicker }
					title={ dropConfirm.title }
					message={ dropConfirm.text }
					confirmLabel={ dropConfirm.confirm }
					cancelLabel={ strings.cancel }
					busy={ busy === 'drop' }
					onConfirm={ () => {
						const ids = dropIds;

						setDropIds( null );
						runAction( 'drop', ids );
					} }
					onClose={ () => setDropIds( null ) }
				/>
			) : null }
		</>
	);
}
