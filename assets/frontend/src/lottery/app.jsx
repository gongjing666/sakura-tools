/**
 * Lottery page state machine and layout.
 *
 * Phases: idle → requesting → animating/revealing → result_open → idle.
 * The draw response is the authoritative snapshot. Cost and free counters apply
 * as soon as it lands, while the final assets and record wait for the animation
 * so the reveal never disagrees with the numbers and the prize is not spoiled.
 */

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';

import {
	Notice,
	ProfileStrip,
	PageIntro,
	GameTabs,
	RulesCard,
	PrizeShowcaseCard,
	ProbabilityDisclosureCard,
} from './components.jsx';
import DicePanel from './games/dice.jsx';
import ScratchPanel from './games/scratch.jsx';
import WheelPanel from './games/wheel.jsx';
import { RecordsCard } from './records.jsx';
import ResultDialog from './result-dialog.jsx';
import { pickStrings } from './strings.js';
import { request, isNonceFailure, isLoginFailure } from './transport.js';

function uuid() {
	if ( window.crypto && window.crypto.randomUUID ) {
		return window.crypto.randomUUID();
	}

	return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace( /[xy]/g, ( character ) => {
		const random = ( Math.random() * 16 ) | 0;
		const value = 'x' === character ? random : ( random & 0x3 ) | 0x8;

		return value.toString( 16 );
	} );
}

export default function App( { boot } ) {
	const strings = useMemo( () => pickStrings( boot.strings ), [ boot.strings ] );
	const [ state, setState ] = useState( boot );
	const [ phase, setPhase ] = useState( 'idle' );
	const [ activeGame, setActiveGame ] = useState( boot.games[ 0 ] || 'wheel' );
	const [ result, setResult ] = useState( null );
	const [ dialogOpen, setDialogOpen ] = useState( false );
	const [ toast, setToast ] = useState( null );
	const [ hasFinisher, setHasFinisher ] = useState( false );
	const [ records, setRecords ] = useState( boot.records );

	const nonceRef = useRef( boot.nonce || boot.rest.nonce );
	const finisherRef = useRef( null );
	const speedupRef = useRef( null );
	const openerRef = useRef( null );
	const pendingRef = useRef( null );
	const resultRef = useRef( null );
	const stateRef = useRef( boot );

	stateRef.current = state;

	const settings = state.settings;
	const animation = settings.animation;

	const notify = useCallback( ( text, type = 'info' ) => {
		if ( text ) {
			setToast( { text, type, id: Date.now() } );
		}
	}, [] );

	useEffect( () => {
		if ( ! toast ) {
			return undefined;
		}

		const timer = setTimeout( () => setToast( null ), 4200 );

		return () => clearTimeout( timer );
	}, [ toast ] );

	useEffect( () => {
		const page = document.getElementById( 'sakura-lottery-page' );

		if ( page ) {
			page.dataset.lotteryPhase = phase;
		}
	}, [ phase ] );

	// Theme layout width can change between config refreshes; keep the CSS
	// variable authoritative in React as well as in the shell.
	useEffect( () => {
		const page = document.getElementById( 'sakura-lottery-page' );
		const width = Number( state.page?.width ) || 0;

		if ( page && width > 0 ) {
			page.style.setProperty( '--sakura-lottery-page-width', width + 'px' );
		}
	}, [ state.page?.width ] );

	useEffect( () => {
		// 首屏 JSON 自带 served_at（毫秒）。30 秒内视为新鲜，直接跳过这次 /config，
		// 省掉一整套 WordPress 引导；旧 payload 没有这个键、或页面来自 bfcache /
		// 缓存时才走原来的拉取与合并逻辑。refreshConfig() 的 403 重试不受影响。
		const servedAt = Number( boot.served_at || 0 );
		const age = Date.now() - servedAt;

		if ( servedAt > 0 && age >= 0 && age < 30000 ) {
			return undefined;
		}

		let cancelled = false;

		request( state.rest.config, { method: 'GET', nonce: nonceRef.current } )
			.then( ( payload ) => {
				if ( cancelled || ! payload?.data ) {
					return;
				}

				const data = payload.data;

				nonceRef.current = data.nonce;

				setState( ( previous ) => ( {
					...previous,
					...data,
					rest: { ...previous.rest, nonce: data.nonce },
				} ) );
			} )
			.catch( () => {
				// A stale nonce is handled on the next write with one retry.
			} );

		return () => {
			cancelled = true;
		};
	}, [] );

	const registerFinisher = useCallback( ( fn, speedup ) => {
		finisherRef.current = fn;
		speedupRef.current = 'function' === typeof speedup ? speedup : fn;
		setHasFinisher( true );
	}, [] );

	const clearFinisher = useCallback( () => {
		finisherRef.current = null;
		speedupRef.current = null;
		setHasFinisher( false );
	}, [] );

	useEffect( () => {
		const onVisibility = () => {
			if ( ! document.hidden || 'continue' === animation.blurBehavior || ! finisherRef.current ) {
				return;
			}

			const finish  = finisherRef.current;
			const speedup = speedupRef.current || finish;

			clearFinisher();
			if ( 'finish' === animation.blurBehavior ) {
				finish();
			} else {
				speedup();
			}
		};

		document.addEventListener( 'visibilitychange', onVisibility );

		return () => document.removeEventListener( 'visibilitychange', onVisibility );
	}, [ animation.blurBehavior, clearFinisher ] );

	function openLogin() {
		const trigger = document.querySelector( '.signin-loader:not([data-draw])' );

		if ( trigger instanceof HTMLElement ) {
			trigger.click();
			return;
		}

		notify( strings.needLogin, 'danger' );
	}

	function applyDraw( data ) {
		setState( ( previous ) => ( {
			...previous,
			/* 抽奖回包里的 assets 是含奖品的结果值；动画期间只先显示扣费后的余额。 */
			assets: data.assets_at_cost
				? { ...previous.assets, ...data.assets_at_cost }
				: previous.assets,
			usages: data.usages || previous.usages,
			cost_notes: data.cost_notes || previous.cost_notes,
			total_used: 'number' === typeof data.total_used ? data.total_used : previous.total_used,
		} ) );
	}

	/* 记录只在中奖动画结束、结算弹窗出现时补进列表，避免提前剧透结果。 */
	function addRecord( record ) {
		setRecords( ( previous ) => {
			const seen = ( previous?.items || [] ).some( ( item ) => item.id === record.id );
			const items = ( previous?.items || [] ).filter( ( item ) => item.id !== record.id );

			return {
				...( previous || {} ),
				items: [ record, ...items ].slice( 0, 4 ),
				total: ( previous?.total || 0 ) + ( seen ? 0 : 1 ),
			};
		} );
	}

	async function refreshConfig() {
		const payload = await request( state.rest.config, { method: 'GET', nonce: nonceRef.current } );
		const data = payload?.data;

		if ( ! data ) {
			return false;
		}

		nonceRef.current = data.nonce;
		setState( ( previous ) => ( {
			...previous,
			...data,
			rest: { ...previous.rest, nonce: data.nonce },
		} ) );

		return true;
	}

	async function draw( game, retried = false ) {
		if ( 'idle' !== phase ) {
			return;
		}
		if ( state.preview ) {
			notify( strings.previewNotice, 'info' );
			return;
		}
		if ( ! state.logged_in ) {
			openLogin();
			return;
		}
		if ( ! state.activity.open ) {
			notify( state.activity.message || strings.closedNotice, 'danger' );
			return;
		}

		const pending = pendingRef.current;
		const requestId = pending && pending.game === game && pending.retry ? pending.uuid : uuid();

		pendingRef.current = { game, uuid: requestId, retry: false };
		openerRef.current = document.activeElement;
		setPhase( 'requesting' );

		try {
			const payload = await request( state.rest.draw, {
				method: 'POST',
				nonce: nonceRef.current,
				body: { game, request_id: requestId },
			} );
			const data = payload?.data;

			if ( ! data ) {
				throw new Error( strings.requestFailed );
			}

			applyDraw( data );
			setResult( data );
			resultRef.current = data;
			setPhase( 'animating' );
		} catch ( error ) {
			if ( isNonceFailure( error ) && ! retried ) {
				try {
					await refreshConfig();
					setPhase( 'idle' );
					pendingRef.current = { game, uuid: requestId, retry: true };
					await draw( game, true );

					return;
				} catch ( refreshError ) {
					// Fall through to the generic failure path.
				}
			}

			if ( isLoginFailure( error ) ) {
				openLogin();
			}

			if ( 'network_error' === error.code ) {
				pendingRef.current = { game, uuid: requestId, retry: true };
			} else {
				pendingRef.current = null;
			}

			notify( error.message || strings.requestFailed, 'danger' );
			setPhase( 'idle' );
		}
	}

	function animationDone() {
		const data = resultRef.current;

		if ( data?.assets ) {
			setState( ( previous ) => ( {
				...previous,
				assets: { ...previous.assets, ...data.assets },
			} ) );
		}

		if ( data?.record ) {
			addRecord( data.record );
		}

		clearFinisher();
		setPhase( 'result_open' );
		setDialogOpen( true );
	}

	function closeDialog() {
		setDialogOpen( false );
		setResult( null );
		resultRef.current = null;
		setPhase( 'idle' );
		pendingRef.current = null;

		const opener = openerRef.current;

		if ( opener instanceof HTMLElement ) {
			opener.focus();
		}
	}

	const freeLeft = state.usages?.[ activeGame ]?.free_left || 0;
	const disabled = 'idle' !== phase || ! state.activity.open || state.preview;
	// 派生数组要稳定，否则概率公示卡的 memo 每次渲染都会失效。
	const probabilityGames = useMemo(
		() =>
			state.games.filter(
				( game ) => [ 'wheel', 'scratch' ].includes( game ) && Array.isArray( state.probabilities?.[ game ] )
			),
		[ state.games, state.probabilities ]
	);

	const panelProps = {
		data: state,
		disabled,
		strings,
		onDraw: draw,
		result,
		onDone: animationDone,
		registerFinisher,
		clearFinisher,
	};

	return (
		<>
			<Notice preview={ state.preview } activityOpen={ state.activity.open } strings={ strings } />
			<ProfileStrip
				loggedIn={ state.logged_in }
				user={ state.user }
				assets={ state.assets }
				totalUsed={ state.total_used }
				freeLeft={ freeLeft }
				strings={ strings }
			/>
			<PageIntro title={ state.page?.title } notice={ settings.notice } strings={ strings } />

			{ state.games.length ? (
				<GameTabs
					games={ state.games }
					meta={ state.game_meta }
					active={ activeGame }
					phase={ phase }
					onSelect={ setActiveGame }
				/>
			) : null }

			<section className="sakura-lottery-section-card sakura-lottery-game-shell">
				{ ! state.games.length ? (
					<div className="sakura-lottery-empty">
						<i className="fa fa-calendar-times-o" aria-hidden="true" />
						<h2>暂无开放玩法</h2>
						<p>管理员尚未启用抽奖玩法。</p>
					</div>
				) : null }
				{ 'wheel' === activeGame && state.games.includes( 'wheel' ) ? <WheelPanel { ...panelProps } /> : null }
				{ 'scratch' === activeGame && state.games.includes( 'scratch' ) ? <ScratchPanel { ...panelProps } /> : null }
				{ 'dice' === activeGame && state.games.includes( 'dice' ) ? <DicePanel { ...panelProps } /> : null }
			</section>

			<div className="sakura-lottery-dashboard-grid">
				<RecordsCard loggedIn={ state.logged_in } records={ records } strings={ strings } />
				<RulesCard title={ strings.rulesTitle } html={ settings.rules_html } />
				<PrizeShowcaseCard
					title={ strings.showcaseTitle }
					hint={ strings.showcaseHint }
					empty={ strings.showcaseEmpty }
					prizes={ state.prizes.display }
				/>
			</div>

			{ probabilityGames.length ? (
				<ProbabilityDisclosureCard
					strings={ strings }
					games={ probabilityGames }
					meta={ state.game_meta }
					probabilities={ state.probabilities }
				/>
			) : null }

			<ResultDialog
				open={ dialogOpen }
				result={ result }
				strings={ strings }
				claimUrl={ state.rest.claim }
				nonce={ nonceRef.current }
				onClose={ closeDialog }
				onToast={ notify }
			/>

			{ hasFinisher && animation.showSkip ? (
				<button
					type="button"
					className="sakura-lottery-skip-animation"
					data-skip-animation
					onClick={ () => finisherRef.current?.() }
				>
					{ strings.skip }
				</button>
			) : null }

			{ toast ? (
				<div
					key={ toast.id }
					className={ 'sakura-lottery-toast is-' + toast.type }
					role="status"
					aria-live="polite"
				>
					{ toast.text }
				</div>
			) : null }
		</>
	);
}
