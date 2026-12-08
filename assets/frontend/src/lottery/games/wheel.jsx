/**
 * Lucky wheel: canvas painting plus the rotation animation.
 *
 * The server result names the winning prize; the wheel maps it to a sector
 * through prize_catalog_id and stops that sector under the pointer.
 */

import { useEffect, useRef } from 'react';

import { paintWheel } from './canvas.js';
import { CostNote, PoolOverview, SafetyTip } from '../components.jsx';

const reduceMotion = () =>
	Boolean( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );

function normalizeAngle( angle ) {
	return ( ( angle % 360 ) + 360 ) % 360;
}

export default function WheelPanel( {
	data,
	disabled,
	strings,
	onDraw,
	result,
	onDone,
	registerFinisher,
	clearFinisher,
} ) {
	const wheelRef = useRef( null );
	const turnRef = useRef( 0 );
	const finisherRef = useRef( null );
	const animation = data.settings.animation;
	const prizes = data.prizes.wheel;
	const notes = data.cost_notes.wheel;

	useEffect( () => {
		const wheel = wheelRef.current;

		if ( ! wheel ) {
			return undefined;
		}

		paintWheel( wheel );

		let width = wheel.clientWidth;
		const observer = new ResizeObserver( () => {
			if ( wheel.clientWidth !== width ) {
				width = wheel.clientWidth;
				paintWheel( wheel );
			}
		} );

		observer.observe( wheel );

		return () => observer.disconnect();
	}, [] );

	useEffect( () => {
		if ( ! result || 'wheel' !== result.game ) {
			return undefined;
		}

		const wheel = wheelRef.current;
		const items = wheel ? Array.from( wheel.querySelectorAll( '[data-prize-id]' ) ) : [];

		if ( ! wheel || ! items.length ) {
			onDone();
			return undefined;
		}

		const catalog = Number( result.prize?.catalog_id || 0 );
		const name = String( result.prize?.name || '' );
		let index = items.findIndex( ( item ) => Number( item.dataset.prizeId ) === catalog );

		if ( index < 0 ) {
			index = items.findIndex( ( item ) => String( item.dataset.name || '' ) === name );
		}
		if ( index < 0 ) {
			index = 0;
		}

		const motionOff = ! animation.enabled || ( animation.respectReducedMotion !== false && reduceMotion() ) || 'none' === animation.wheelStyle;
		const count = items.length;
		const sector = 360 / count;
		const desired = normalizeAngle( -( index * sector + sector / 2 ) );
		const current = turnRef.current;
		const delta = normalizeAngle( desired - normalizeAngle( current ) );
		const rotations = Math.max( 3, Math.min( 12, Number( animation.wheelRotations ) || 7 ) );
		const target = current + rotations * 360 + delta;
		turnRef.current = target;

		wheel.dataset.turn = String( target );

		if ( motionOff ) {
			wheel.style.transitionDuration = '0ms';
			wheel.style.transform = 'rotate(' + target + 'deg)';
			onDone();
			return undefined;
		}

		const duration = Math.max( 500, Math.min( 10000, Number( animation.wheelDuration ) || 4600 ) );
		const fallbackDelay = Math.max( 200, Math.min( 5000, Number( animation.fallbackTimeout ) || 1200 ) );
		let timing = 'cubic-bezier(.12,.72,.12,1)';

		if ( 'fast_slow' === animation.wheelStyle ) {
			timing = 'cubic-bezier(.08,.72,.08,1)';
		} else if ( 'simple' === animation.wheelStyle ) {
			timing = 'ease-out';
		} else if ( 'bounce' === animation.wheelStyle || animation.wheelBounce ) {
			timing = 'cubic-bezier(.12,.76,.18,1.08)';
		}

		let finished    = false;
		let speedTimer  = 0;
		const finish = () => {
			if ( finished ) {
				return;
			}
			finished = true;
			wheel.removeEventListener( 'transitionend', onTransitionEnd );
			clearTimeout( fallback );
			clearTimeout( speedTimer );
			wheel.style.transitionDuration = '0ms';
			wheel.style.transform = 'rotate(' + target + 'deg)';
			wheel.style.willChange = 'auto';
			clearFinisher();
			finisherRef.current = null;
			onDone();
		};
		const onTransitionEnd = ( event ) => {
			if ( event.target === wheel && 'transform' === event.propertyName ) {
				finish();
			}
		};
		const speedup = () => {
			if ( finished ) {
				return;
			}
			wheel.style.transitionDuration = '600ms';
			speedTimer = setTimeout( finish, 600 );
		};
		const fallback = setTimeout( finish, duration + fallbackDelay );

		wheel.style.willChange = 'transform';
		wheel.style.transitionProperty = 'transform';
		wheel.style.transitionDuration = duration + 'ms';
		wheel.style.transitionTimingFunction = timing;
		wheel.style.transform = 'rotate(' + target + 'deg)';
		wheel.addEventListener( 'transitionend', onTransitionEnd );

		finisherRef.current = finish;
		registerFinisher( finish, speedup );

		return () => {
			wheel.removeEventListener( 'transitionend', onTransitionEnd );
			clearTimeout( fallback );
			clearTimeout( speedTimer );
		};
	}, [ result ] );

	return (
		<div
			id="sakura-lottery-panel-wheel"
			className="sakura-lottery-game-panel sakura-lottery-wheel-layout sakura-lottery-game-layout is-active"
			data-game-panel="wheel"
			role="tabpanel"
			aria-labelledby="sakura-lottery-tab-wheel"
		>
			<div className="sakura-lottery-wheel-stage">
				<div className="sakura-lottery-wheel-wrap" data-wheel-root>
					<div className="sakura-lottery-wheel-pointer" aria-hidden="true" />
					<div
						ref={ wheelRef }
						className="sakura-lottery-wheel"
						data-wheel
						data-wheel-count={ prizes.count }
					>
						<canvas
							data-wheel-canvas
							role="img"
							aria-label={
								'幸运大转盘，共 ' + prizes.count + ' 个等分奖项：' +
								prizes.slots.map( ( slot ) => slot.name ).join( '、' )
							}
						/>
						{ prizes.slots.map( ( slot ) => (
							<span
								key={ slot.id }
								className="sakura-lottery-wheel-prize-data"
								data-prize-id={ slot.id }
								data-name={ slot.name }
								data-primary={ slot.primary }
								data-secondary={ slot.secondary }
							/>
						) ) }
					</div>
					<div className="sakura-lottery-wheel-center">
						<button type="button" data-draw="wheel" disabled={ disabled } onClick={ () => onDraw( 'wheel' ) }>
							<span>{ strings.draw }</span>
						</button>
					</div>
				</div>
			</div>
			<div className="sakura-lottery-game-side">
				<span className="sakura-lottery-eyebrow">{ data.game_meta.wheel.eyebrow }</span>
				<h3>{ data.game_meta.wheel.title }</h3>
				<p>{ data.game_meta.wheel.description }</p>
				<CostNote
					game="wheel"
					cost={ data.costs.wheel }
					note={ notes }
					freeLeft={ data.usages.wheel.free_left }
				/>
				<button
					className="sakura-lottery-action-button"
					type="button"
					data-draw="wheel"
					disabled={ disabled }
					onClick={ () => onDraw( 'wheel' ) }
				>
					<span>{ strings.draw }</span>
				</button>
				<PoolOverview categories={ prizes.categories } strings={ strings } />
				<SafetyTip strings={ strings } />
				{ prizes.count > 12 ? (
					<details className="sakura-lottery-wheel-key">
						<summary>
							{ strings.wheelAll }（{ prizes.count }）
						</summary>
						<ol>
							{ prizes.slots.map( ( slot ) => (
								<li key={ slot.id }>{ slot.name }</li>
							) ) }
						</ol>
					</details>
				) : null }
			</div>
		</div>
	);
}
