/**
 * Scratch card: gradient coating, pointer erasing and the reveal countdown.
 *
 * The coating covers only the prize text box, so the reveal ratio is measured on
 * the area the player actually scratches. Once the server hands back a card the
 * reveal button doubles as the countdown: it shows the seconds left, reveals at
 * once when clicked, and opens the result by itself at zero — at which point the
 * label reads 直接揭晓 and the button is disabled for the rest of the round.
 * Reaching the ratio zeroes the countdown through the same reveal path.
 */

import { useEffect, useRef, useState } from 'react';

import { paintScratch, scratchRevealed } from './canvas.js';
import { CostNote } from '../components.jsx';

const reduceMotion = () =>
	Boolean( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );

/** Coating radius of one pointer move, in CSS pixels. */
const BRUSH_RADIUS = 24;

/** Countdown refresh interval; the visible label only changes once per second. */
const TICK_MS = 200;

/**
 * Minimum gap between two progress readbacks. getImageData copies the whole
 * coating, so running it on every pointermove is wasteful; 70ms still feels
 * instant for a threshold that only fires once.
 */
const PROGRESS_CHECK_MS = 70;

/**
 * Fill `{key}` placeholders in a payload string.
 *
 * @param {string} template Copy from the payload.
 * @param {Object} values   Placeholder values.
 * @return {string} Filled copy.
 */
function fillTemplate( template, values ) {
	return Object.keys( values ).reduce(
		( out, key ) => out.split( '{' + key + '}' ).join( String( values[ key ] ) ),
		String( template || '' )
	);
}

export default function ScratchPanel( {
	data,
	disabled,
	strings,
	onDraw,
	result,
	onDone,
	registerFinisher,
	clearFinisher,
} ) {
	const canvasRef = useRef( null );
	const textRef = useRef( null );
	const drawingRef = useRef( false );
	const readyRef = useRef( false );
	const finishedRef = useRef( false );
	const autoTimerRef = useRef( null );
	const countdownTimerRef = useRef( null );
	const finisherRef = useRef( null );
	const progressCheckRef = useRef( 0 );
	const [ label, setLabel ] = useState( strings.scratchWaiting );
	const [ canReveal, setCanReveal ] = useState( false );
	const [ cardActive, setCardActive ] = useState( false );
	const [ countdown, setCountdown ] = useState( 0 );
	const animation = data.settings.animation;
	const percent = data.settings.scratch_reveal_percent;
	const ratio = Math.max( 0.1, Math.min( 0.9, Number( animation.scratchRevealRatio ) || percent / 100 ) );
	const autoMs = Math.max( 0, Math.min( 60000, Number( animation.scratchAutoReveal ) || 0 ) );
	const totalSeconds = Math.ceil( autoMs / 1000 );
	const counting = canReveal && countdown > 0;
	const secondsLeft = Math.max( 1, Math.ceil( countdown / 1000 ) );
	const progress = counting ? Math.min( 100, Math.round( ( ( autoMs - countdown ) / Math.max( 1, autoMs ) ) * 100 ) ) : 0;

	useEffect( () => {
		paintScratch( canvasRef.current );
	}, [] );

	// A finished round goes back to the waiting card: fresh coating, no timer, no
	// countdown left over from the previous draw.
	useEffect( () => {
		if ( result && 'scratch' === result.game ) {
			return;
		}

		readyRef.current = false;
		finishedRef.current = false;
		clearInterval( countdownTimerRef.current );
		clearTimeout( autoTimerRef.current );
		setCanReveal( false );
		setCardActive( false );
		setCountdown( 0 );
		setLabel( strings.scratchWaiting );
		paintScratch( canvasRef.current );
	}, [ result ] );

	useEffect( () => {
		if ( ! result || 'scratch' !== result.game ) {
			return undefined;
		}

		finishedRef.current = false;
		setLabel( result.prize?.name || strings.scratchWaiting );
		setCanReveal( true );
		setCardActive( true );
		readyRef.current = true;
		progressCheckRef.current = 0;
		paintScratch( canvasRef.current );

		const canvas = canvasRef.current;

		if ( canvas ) {
			canvas.style.transitionProperty = 'opacity';
			canvas.style.transitionDuration = '0ms';
			canvas.style.opacity = '1';
		}

		const motionOff = ! animation.enabled || ( animation.respectReducedMotion !== false && reduceMotion() ) || 'none' === animation.scratchStyle;

		if ( motionOff ) {
			reveal();
		} else if ( 'string' === typeof animation.scratchStyle && 0 === animation.scratchStyle.indexOf( 'auto_' ) ) {
			autoTimerRef.current = setTimeout( reveal, 180 );
		} else if ( autoMs > 0 ) {
			// One deadline instead of a chain of timeouts, so a busy main thread can
			// not make the countdown drift. The label is only re-rendered when the
			// remaining whole second changes.
			const deadline = Date.now() + autoMs;

			setCountdown( autoMs );
			countdownTimerRef.current = setInterval( () => {
				const left = deadline - Date.now();

				if ( left <= 0 ) {
					reveal();
					return;
				}

				setCountdown( ( previous ) => ( Math.ceil( left / 1000 ) === Math.ceil( previous / 1000 ) ? previous : left ) );
			}, TICK_MS );
		}

		return () => {
			clearInterval( countdownTimerRef.current );
			clearTimeout( autoTimerRef.current );
		};
	}, [ result ] );

	/**
	 * Zero the countdown and run the reveal.
	 *
	 * Every path funnels through here: the ratio was reached, the countdown ran
	 * out, the button was clicked, or the animation settings skip the coating.
	 */
	function reveal() {
		clearInterval( countdownTimerRef.current );
		clearTimeout( autoTimerRef.current );
		setCountdown( 0 );

		if ( finishedRef.current || ! readyRef.current || ! canvasRef.current ) {
			return;
		}

		readyRef.current = false;
		finishedRef.current = true;
		setCanReveal( false );

		const canvas = canvasRef.current;
		const instant = ! animation.enabled
			|| ( animation.respectReducedMotion !== false && reduceMotion() )
			|| 'none' === animation.scratchStyle;

		if ( instant ) {
			canvas.style.transitionDuration = '0ms';
			canvas.style.opacity = '0';
			const context = canvas.getContext( '2d' );
			if ( context ) {
				context.clearRect( 0, 0, canvas.width, canvas.height );
			}
			finisherRef.current = null;
			clearFinisher();
			onDone();
			return;
		}

		const duration = Math.max( 100, Math.min( 3000, Number( animation.scratchDuration ) || 360 ) );
		const fallbackDelay = Math.max( 200, Math.min( 5000, Number( animation.fallbackTimeout ) || 1200 ) );
		let done       = false;
		let speedTimer = 0;
		const finish = () => {
			if ( done ) {
				return;
			}
			done = true;
			clearTimeout( fallback );
			clearTimeout( speedTimer );
			canvas.removeEventListener( 'transitionend', onEnd );
			canvas.style.opacity = '1';
			canvas.style.transitionDuration = '0ms';
			const context = canvas.getContext( '2d' );
			if ( context ) {
				context.clearRect( 0, 0, canvas.width, canvas.height );
			}
			finisherRef.current = null;
			clearFinisher();
			onDone();
		};
		const onEnd = ( event ) => {
			if ( event.target === canvas && 'opacity' === event.propertyName ) {
				finish();
			}
		};
		const speedup = () => {
			if ( done ) {
				return;
			}
			canvas.style.transitionDuration = '120ms';
			speedTimer = setTimeout( finish, 120 );
		};
		const fallback = setTimeout( finish, duration + fallbackDelay );

		canvas.addEventListener( 'transitionend', onEnd );
		canvas.style.transitionDuration = duration + 'ms';
		canvas.style.opacity = '0';
		finisherRef.current = finish;
		registerFinisher( finish, speedup );

		return () => {
			clearTimeout( fallback );
			clearTimeout( speedTimer );
			canvas.removeEventListener( 'transitionend', onEnd );
		};
	}

	function point( event ) {
		const canvas = canvasRef.current;
		const context = canvas ? canvas.getContext( '2d' ) : null;

		if ( ! canvas || ! context || ! readyRef.current ) {
			return;
		}

		const box = canvas.getBoundingClientRect();
		const x = event.clientX - box.left;
		const y = event.clientY - box.top;

		context.beginPath();
		context.arc( x, y, BRUSH_RADIUS, 0, Math.PI * 2 );
		context.fill();

		const now = Date.now();
		if ( now - progressCheckRef.current < PROGRESS_CHECK_MS ) {
			return;
		}
		progressCheckRef.current = now;

		if ( scratchRevealed( canvas, textRegion() ) >= ratio ) {
			reveal();
		}
	}

	/**
	 * Prize text box in canvas coordinates.
	 *
	 * The coating covers the whole result box, but the player thinks in terms of
	 * the prize text: scratching that out has to be enough. The share is therefore
	 * measured on the glyph box, not on the full coating.
	 *
	 * @return {{left:number,top:number,width:number,height:number}|null} Region.
	 */
	function textRegion() {
		const canvas = canvasRef.current;
		const text = textRef.current;

		if ( ! canvas || ! text || ! document.createRange ) {
			return null;
		}

		const box = canvas.getBoundingClientRect();
		const range = document.createRange();
		range.selectNodeContents( text );
		const glyphs = range.getBoundingClientRect();

		if ( typeof range.detach === 'function' ) {
			range.detach();
		}
		if ( glyphs.width < 4 || glyphs.height < 4 ) {
			return null;
		}

		return {
			left: glyphs.left - box.left,
			top: glyphs.top - box.top,
			width: glyphs.width,
			height: glyphs.height,
		};
	}

	function handleDown( event ) {
		if ( ! readyRef.current ) {
			return;
		}
		drawingRef.current = true;
		if ( event.currentTarget.setPointerCapture ) {
			event.currentTarget.setPointerCapture( event.pointerId );
		}
		point( event );
	}

	function handleMove( event ) {
		if ( drawingRef.current ) {
			point( event );
		}
	}

	return (
		<div
			id="sakura-lottery-panel-scratch"
			className="sakura-lottery-game-panel sakura-lottery-game-layout is-active"
			data-game-panel="scratch"
			role="tabpanel"
			aria-labelledby="sakura-lottery-tab-scratch"
		>
			<div className="sakura-lottery-game-stage sakura-lottery-scratch-stage">
				<div className="sakura-lottery-scratch-card">
					<div className="sakura-lottery-scratch-head">
						<strong>{ strings.scratchHead }</strong>
						<span>{ strings.scratchTicket }</span>
					</div>
					<div className="sakura-lottery-scratch-result">
						<small>{ strings.scratchResult }</small>
						<strong ref={ textRef } data-scratch-result>{ label }</strong>
						<canvas
							ref={ canvasRef }
							data-scratch-canvas
							aria-label="刮奖涂层"
							onPointerDown={ handleDown }
							onPointerMove={ handleMove }
							onPointerUp={ () => { drawingRef.current = false; } }
							onPointerCancel={ () => { drawingRef.current = false; } }
						/>
					</div>
				</div>
			</div>
			<div className="sakura-lottery-game-side">
				<span className="sakura-lottery-eyebrow">{ data.game_meta.scratch.eyebrow }</span>
				<h3>{ data.game_meta.scratch.title }</h3>
				<p>
					{ autoMs > 0
						? fillTemplate( strings.scratchHintAuto || '获取刮刮卡后，刮出奖品文字即揭晓（文字面积 {p}%）；{t} 秒倒计时结束也会自动揭晓。', { p: percent, t: totalSeconds } )
						: fillTemplate( strings.scratchHintManual || '获取刮刮卡后，刮出奖品文字即揭晓（文字面积 {p}%）。', { p: percent } ) }
				</p>
				<CostNote
					game="scratch"
					cost={ data.costs.scratch }
					note={ data.cost_notes.scratch }
					freeLeft={ data.usages.scratch.free_left }
				/>
				<button
					className="sakura-lottery-action-button"
					type="button"
					data-draw="scratch"
					disabled={ disabled || cardActive }
					onClick={ () => onDraw( 'scratch' ) }
				>
					<span>{ strings.drawScratch }</span>
				</button>
				<div className="sakura-lottery-scratch-info">
					<div>
						<span>{ strings.remaining }</span>
						<strong data-usage-game="scratch">
							{ data.usages.scratch.free_left } { strings.unitTimes }
						</strong>
					</div>
					<div>
						<span>{ strings.possible }</span>
						<strong>{ data.prizes.scratch.count } { strings.unitItems }</strong>
					</div>
					{ data.settings.animation.scratchDirectReveal !== false ? (
						<button
							className="sakura-lottery-scratch-reveal-button"
							type="button"
							data-reveal-scratch
							data-counting={ counting ? '1' : undefined }
							style={ counting ? { '--sakura-lottery-reveal-progress': progress + '%' } : undefined }
							disabled={ ! canReveal }
							onClick={ reveal }
						>
							{ counting
								? fillTemplate( strings.revealScratchCountdown || '揭晓倒计时 {s} 秒', { s: secondsLeft } )
								: strings.revealScratch }
						</button>
					) : null }
				</div>
			</div>
		</div>
	);
}
