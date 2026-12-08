/**
 * Dice board: balanced/snake layout, token placement and the roll animation.
 *
 * Movement comes from the server's movement_path; the client never recomputes
 * the route. Reaching the end shows the result first, then teleports the token
 * back to the start cell.
 */

import { useEffect, useRef, useState } from 'react';

import { arrangeBoard } from './canvas.js';
import { CostNote } from '../components.jsx';

const reduceMotion = () =>
	Boolean( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );

const DIE_PIPS = {
	1: [ 5 ],
	2: [ 1, 9 ],
	3: [ 1, 5, 9 ],
	4: [ 1, 3, 7, 9 ],
	5: [ 1, 3, 5, 7, 9 ],
	6: [ 1, 3, 4, 6, 7, 9 ],
};

const DIE_FACE = {
	1: 'front',
	2: 'top',
	3: 'right',
	4: 'left',
	5: 'bottom',
	6: 'back',
};

/**
 * Face orientation that brings one face roughly toward the viewer while keeping
 * a little perspective. Extra 360° turns are safe: each axis rotation returns
 * to the same orientation.
 */
function dieTransform( value ) {
	const faces = {
		1: [ 0, 0 ],
		2: [ -90, 0 ],
		3: [ 0, -90 ],
		4: [ 0, 90 ],
		5: [ 90, 0 ],
		6: [ 0, 180 ],
	};
	const face = faces[ value ] || faces[ 1 ];
	const x = face[ 0 ] - 22;
	const y = face[ 1 ] + 20;
	const z = 0;

	return 'rotateX(' + x + 'deg) rotateY(' + y + 'deg) rotateZ(' + z + 'deg)';
}

function DieFace( { value } ) {
	return (
		<div className={ 'sakura-lottery-die-face is-' + DIE_FACE[ value ] } aria-hidden="true">
			{ Array.from( { length: 9 }, ( _, index ) => (
				<span
					key={ index + 1 }
					className={ DIE_PIPS[ value ].includes( index + 1 ) ? 'is-pip' : '' }
				/>
			) ) }
		</div>
	);
}

function effectClass( effect ) {
	if ( 'start' === effect ) {
		return 'is-start';
	}
	if ( 'reward_points' === effect || 'reward_balance' === effect ) {
		return 'is-reward';
	}
	if ( 'move' === effect || 'teleport' === effect ) {
		return 'is-action';
	}
	return 'is-empty';
}

export default function DicePanel( {
	data,
	disabled,
	strings,
	onDraw,
	result,
	onDone,
	registerFinisher,
	clearFinisher,
} ) {
	const boardRef = useRef( null );
	const tokenRef = useRef( null );
	const dieRef = useRef( null );
	const cubeRef = useRef( null );
	const [ position, setPosition ] = useState( data.board.position );
	const [ laps, setLaps ] = useState( data.board.laps );
	const [ die, setDie ] = useState( 1 );
	const [ avatarFailed, setAvatarFailed ] = useState( false );
	const animation = data.settings.animation;
	const boardData = data.board;

	function point( index ) {
		const board = boardRef.current;
		const cell = board ? board.querySelector( '[data-cell="' + index + '"]' ) : null;

		if ( ! board || ! cell ) {
			return null;
		}

		const marker = cell.querySelector( '.sakura-lottery-board-cell-icon' ) || cell;
		const box = board.getBoundingClientRect();
		const mark = marker.getBoundingClientRect();
		const token = tokenRef.current;
		const width = token ? token.offsetWidth : 34;
		const height = token ? token.offsetHeight : 34;

		return {
			x: mark.left - box.left - board.clientLeft + board.scrollLeft + ( mark.width - width ) / 2,
			y: mark.top - box.top - board.clientTop + board.scrollTop + ( mark.height - height ) / 2,
		};
	}

	function place( index ) {
		const board = boardRef.current;
		const token = tokenRef.current;
		const target = point( index );

		if ( ! board || ! token ) {
			return;
		}

		board.querySelectorAll( '.sakura-lottery-board-cell.is-current' ).forEach( ( cell ) => {
			cell.classList.remove( 'is-current' );
			cell.removeAttribute( 'aria-current' );
		} );

		const cell = board.querySelector( '[data-cell="' + index + '"]' );

		if ( cell ) {
			cell.classList.add( 'is-current' );
			cell.setAttribute( 'aria-current', 'step' );
		}

		if ( target ) {
			token.style.transform = 'translate3d(' + target.x + 'px,' + target.y + 'px,0)';
			token.dataset.position = String( index );
			token.classList.add( 'is-ready' );
		}

		setPosition( index );
	}

	useEffect( () => {
		const board = boardRef.current;

		if ( ! board ) {
			return undefined;
		}

		const layout = () => {
			arrangeBoard( board );
			place( Number( board.dataset.position || 0 ) );
		};

		layout();

		const observer = new ResizeObserver( layout );
		observer.observe( board );

		return () => observer.disconnect();
	}, [] );

	useEffect( () => {
		const cube = cubeRef.current;

		if ( cube ) {
			cube.style.transform = dieTransform( die );
		}
	}, [ die ] );

	function moveTo( index, duration, effect ) {
		return new Promise( ( resolve ) => {
			const token = tokenRef.current;
			const from = token ? token.getBoundingClientRect() : null;
			const target = point( index );

			if ( ! token || ! from || ! target || ! animation.enabled || ( animation.respectReducedMotion !== false && reduceMotion() ) || 'none' === animation.diceJumpStyle ) {
				place( index );
				resolve();
				return;
			}

			const dx = target.x - ( from.left - boardRef.current.getBoundingClientRect().left - boardRef.current.clientLeft + boardRef.current.scrollLeft );
			const dy = target.y - ( from.top - boardRef.current.getBoundingClientRect().top - boardRef.current.clientTop + boardRef.current.scrollTop );
			const jump = 'fast' === animation.diceJumpStyle ? 10 : 'bounce' === animation.diceJumpStyle ? 24 : 18;
			const current = token.style.transform || 'translate3d(0,0,0)';
			let frames;

			if ( 'teleport' === effect ) {
				frames = [
					{ transform: current, opacity: 1, offset: 0 },
					{ transform: current + ' scale(.72)', opacity: 0, offset: 0.35 },
					{ transform: current + ' translate3d(' + dx + 'px,' + dy + 'px,0) scale(.72)', opacity: 0, offset: 0.65 },
					{ transform: current + ' translate3d(' + dx + 'px,' + dy + 'px,0)', opacity: 1, offset: 1 },
				];
			} else {
				frames = [
					{ transform: current + ' translate3d(0,0,0) scale(1)', offset: 0 },
					{ transform: current + ' translate3d(' + dx * 0.5 + 'px,' + ( dy * 0.5 - jump ) + 'px,0) scale(.96)', offset: 0.5 },
					{ transform: current + ' translate3d(' + dx + 'px,' + ( dy + 3 ) + 'px,0) scale(1.05,.92)', offset: 0.86 },
					{ transform: current + ' translate3d(' + dx + 'px,' + dy + 'px,0) scale(1)', offset: 1 },
				];
			}

			const running = token.animate( frames, {
				duration,
				easing: 'bounce' === animation.diceJumpStyle ? 'cubic-bezier(.2,.82,.25,1.18)' : 'cubic-bezier(.2,.75,.25,1)',
				fill: 'none',
			} );
			let settled = false;
			const settle = () => {
				if ( settled ) {
					return;
				}
				settled = true;
				place( index );
				resolve();
			};

			running.onfinish = settle;
			running.oncancel = settle;
		} );
	}

	useEffect( () => {
		if ( ! result || 'dice' !== result.game ) {
			return undefined;
		}

		const board = result.board;

		if ( ! board ) {
			onDone();
			return undefined;
		}

		const dieValue = Math.max( 1, Math.min( 6, Number( board.dice ) || 1 ) );
		const path = Array.isArray( board.movement_path ) && board.movement_path.length
			? board.movement_path.slice()
			: [ { type: 'roll', position: board.final_position } ];
		const steps = board.reached_end ? path.filter( ( step ) => 'reset' !== ( step.effect || step.type ) ) : path;
		const compressAfter = Math.max( 8, Math.min( 100, Number( animation.diceCompressAfter ) || 20 ) );
		const compressed = steps.length > compressAfter
			? [ ...steps.slice( 0, 3 ), { ...steps[ steps.length - 4 ], compressed: true }, ...steps.slice( -3 ) ]
			: steps;
		const total = Math.max( 1, compressed.length );
		const stepSetting = Math.max( 80, Number( animation.diceStepDuration ) || 260 );
		const minStep = Math.min( stepSetting, Math.max( 80, Number( animation.diceMinStepDuration ) || 90 ) );
		const maxMove = Math.max( 1000, Number( animation.diceMaxMoveDuration ) || 3500 );
		const stepDuration = Math.max( minStep, Math.min( stepSetting, maxMove / total ) );
		const motionOff = ! animation.enabled || ( animation.respectReducedMotion !== false && reduceMotion() );

		let cancelled = false;
		let timer = null;
		let resetTimer = null;
		let fallbackTimer = null;
		let running = null;

		const stop = () => {
			cancelled = true;
			clearTimeout( timer );
			clearTimeout( resetTimer );
			clearTimeout( fallbackTimer );

			if ( running ) {
				try {
					running.cancel();
				} catch ( error ) {
					// Already finished.
				}
			}
		};

		const finish = () => {
			const landed = steps.length ? Number( steps[ steps.length - 1 ].position ) : Number( board.final_position );
			const presentation = board.reached_end ? landed : Number( board.final_position );

			stop();
			dieRef.current?.classList.remove( 'is-rolling' );
			setDie( dieValue );
			place( presentation );
			setLaps( Number( board.laps ) || 0 );
			clearFinisher();
			onDone();

			if ( board.reached_end ) {
				const token = tokenRef.current;

				resetTimer = setTimeout( () => {
					if ( token && document.contains( token ) ) {
						moveTo( 0, 220, 'teleport' );
					}
				}, 380 );
			}
		};

		registerFinisher( finish );

		place( Number( board.from ?? data.board.position ) );
		const rollDelay = motionOff ? 0 : Math.max( 300, Math.min( 3000, Number( animation.diceDuration ) || 900 ) );
		const fallbackExtra = Math.max( 200, Math.min( 5000, Number( animation.fallbackTimeout ) || 1200 ) );
		const cube = cubeRef.current;

		if ( cube ) {
			// Underlying transform is the winning face; the CSS tumble returns to identity.
			cube.style.transform = dieTransform( dieValue );
		}

		if ( ! motionOff ) {
			dieRef.current?.style.setProperty( '--sakura-lottery-die-duration', rollDelay + 'ms' );
			dieRef.current?.classList.add( 'is-rolling' );
		}

		fallbackTimer = setTimeout( finish, rollDelay + stepDuration * total + fallbackExtra + 100 );

		timer = setTimeout( async () => {
			dieRef.current?.classList.remove( 'is-rolling' );
			setDie( dieValue );

			for ( const step of compressed ) {
				if ( cancelled ) {
					return;
				}

				const duration = step.compressed ? Math.min( 260, stepDuration ) : stepDuration;

				running = moveTo( Number( step.position ), duration, step.effect || step.type );

				await running;

				if ( cancelled ) {
					return;
				}
			}

			if ( ! cancelled ) {
				finish();
			}
		}, rollDelay );

		return stop;
	}, [ result ] );

	return (
		<div
			id="sakura-lottery-panel-dice"
			className="sakura-lottery-game-panel sakura-lottery-game-layout is-active"
			data-game-panel="dice"
			role="tabpanel"
			aria-labelledby="sakura-lottery-tab-dice"
		>
			<div className="sakura-lottery-game-stage sakura-lottery-board-stage">
				{ boardData.available ? (
					<div
						ref={ boardRef }
						className="sakura-lottery-board"
						role="list"
						aria-label={ '当前骰子棋盘，共 ' + boardData.tile_count + ' 格' }
						data-board
						data-board-id={ boardData.board_id }
						data-board-count={ boardData.tile_count }
						data-board-theme={ boardData.theme }
						data-board-radius={ boardData.radius }
						data-board-arrangement={ boardData.arrangement }
						data-board-motion={ boardData.motion }
						data-position={ position }
						style={ {
							'--sakura-lottery-board-accent': boardData.accent,
							'--sakura-lottery-board-motion-duration': boardData.duration + 'ms',
						} }
					>
						{ boardData.tiles.map( ( tile ) => (
							<div
								key={ tile.index }
								className={
									'sakura-lottery-board-cell ' +
									effectClass( tile.effect ) +
									( tile.index === position ? ' is-current' : '' )
								}
								role="listitem"
								aria-label={ '格子 ' + tile.index + '，' + tile.name + '，' + tile.hint }
								aria-current={ tile.index === position ? 'step' : undefined }
								data-cell={ tile.index }
								data-effect={ tile.effect }
							>
								<span className="sakura-lottery-board-cell-index">{ tile.index }</span>
								<span className="sakura-lottery-board-cell-icon" aria-hidden="true" />
								<strong className="sakura-lottery-board-cell-name">{ tile.name }</strong>
								<span className="sakura-lottery-board-cell-meta">{ tile.hint }</span>
							</div>
						) ) }
						<span
							ref={ tokenRef }
							className="sakura-lottery-board-token is-ready"
							role="img"
							aria-label="玩家头像，当前位置"
							data-position={ position }
						>
							{ data.user.avatar && ! avatarFailed ? (
								<img
									src={ data.user.avatar }
									alt=""
									decoding="async"
									onError={ () => setAvatarFailed( true ) }
								/>
							) : (
								<span className="sakura-lottery-board-token-fallback" aria-hidden="true">我</span>
							) }
						</span>
					</div>
				) : (
					<div className="sakura-lottery-board-unavailable" role="status">
						<i className="fa fa-map-o" aria-hidden="true" />
						<div>
							<strong>骰子棋盘尚未就绪</strong>
							<p>{ boardData.message }</p>
						</div>
					</div>
				) }
			</div>
			<div className="sakura-lottery-game-side">
				<span className="sakura-lottery-eyebrow">{ data.game_meta.dice.eyebrow }</span>
				<h3>{ data.game_meta.dice.title }</h3>
				<p>{ data.game_meta.dice.description }</p>
				<CostNote
					game="dice"
					cost={ data.costs.dice }
					note={ data.cost_notes.dice }
					freeLeft={ data.usages.dice.free_left }
				/>
				<button
					className="sakura-lottery-action-button"
					type="button"
					data-draw="dice"
					disabled={ disabled || ! boardData.available }
					onClick={ () => onDraw( 'dice' ) }
				>
					<span>{ strings.drawDice }</span>
				</button>
				<div className="sakura-lottery-dice-panel">
					<div className="sakura-lottery-position-box">
						<span>{ strings.position }</span>
						<strong>格子 <span data-position-label>{ position }</span></strong>
					</div>
					<div className="sakura-lottery-position-box">
						<span>{ strings.laps }</span>
						<strong data-laps>{ laps }</strong>
					</div>
					<div className="sakura-lottery-position-box">
						<span>{ strings.currentBoard }</span>
						<strong>{ boardData.tile_count } { strings.cell }</strong>
					</div>
					<div
						ref={ dieRef }
						className="sakura-lottery-dice"
						data-dice
						role="img"
						aria-label={ '骰子：' + die }
					>
						<div className="sakura-lottery-die-scene">
							<div className="sakura-lottery-die-tumbler">
								<div
									ref={ cubeRef }
									className="sakura-lottery-die-cube"
									data-value={ die }
								>
									{ [ 1, 2, 3, 4, 5, 6 ].map( ( value ) => (
										<DieFace key={ value } value={ value } />
									) ) }
								</div>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
	);
}
