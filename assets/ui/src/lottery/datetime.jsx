/**
 * Activity window field: one display, one dialog.
 *
 * The card used to print two independent datetime fields (开始时间 / 结束时间),
 * so the pair could be saved half at a time and each side needed its own popover.
 * Now one read-only display opens one shared <Dialog> where the operator picks
 * the start, then the end, or types a number of days and lets the end follow
 * the start. The stored value is one object ({ start, end }), matching the one
 * lottery_window parameter the server keeps.
 *
 * The dialog body is its own component: draft state lives there, so picking a
 * day re-renders the picker only. Keeping it in the field would rebuild the
 * Dialog callbacks on every click and re-run its focus timer (Dialog keys its
 * effect on onClose), stealing focus from the day button.
 */
import { useCallback, useRef, useState } from 'react';
import { Dialog } from '../shared/Dialog.jsx';

const STORED = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})$/;
const MAX_DAYS = 3650;
const HOUR = 3600000;
const WEEK_FALLBACK = [ '日', '一', '二', '三', '四', '五', '六' ];
const DAY_ARIA_FALLBACK = '%1$s年%2$s月%3$s日';
const PRESETS = [ 1, 3, 7, 14, 30 ];

const pad = ( value ) => String( value ).padStart( 2, '0' );

/** Stored value -> Date, or null when the text is not a complete timestamp. */
function parse( value ) {
	const match = STORED.exec( String( value ?? '' ).trim() );

	if ( ! match ) {
		return null;
	}

	const date = new Date(
		Number( match[ 1 ] ),
		Number( match[ 2 ] ) - 1,
		Number( match[ 3 ] ),
		Number( match[ 4 ] ),
		Number( match[ 5 ] )
	);

	return Number.isNaN( date.getTime() ) ? null : date;
}

function format( date ) {
	return (
		date.getFullYear() + '-' + pad( date.getMonth() + 1 ) + '-' + pad( date.getDate() ) +
		' ' + pad( date.getHours() ) + ':' + pad( date.getMinutes() )
	);
}

const dayKey = ( date ) => date.getFullYear() + '-' + ( date.getMonth() + 1 ) + '-' + date.getDate();

const sameDay = ( a, b ) => !! a && !! b && dayKey( a ) === dayKey( b );

const startOfDay = ( date ) => new Date( date.getFullYear(), date.getMonth(), date.getDate() );

/** Same day, chosen clock. */
const at = ( date, hours, minutes ) => new Date( date.getFullYear(), date.getMonth(), date.getDate(), hours, minutes );

const addDays = ( date, days ) => new Date( date.getFullYear(), date.getMonth(), date.getDate() + days, date.getHours(), date.getMinutes() );

function CalendarIcon() {
	return (
		<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
			<rect x="2.2" y="3.4" width="11.6" height="10.2" rx="2" fill="none" stroke="currentColor" strokeWidth="1.4" />
			<path d="M2.4 6.6h11.2M5.4 1.9v2.6M10.6 1.9v2.6" fill="none" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" />
		</svg>
	);
}

/** '不限' when a side is empty, so the display always says what is saved. */
function windowText( value, strings ) {
	const start = parse( value && value.start );
	const end = parse( value && value.end );
	const none = strings.windowUnlimited || '不限';

	if ( ! start && ! end ) {
		return strings.windowUnlimitedTime || '不限时间';
	}

	return ( start ? format( start ) : none ) + ' ~ ' + ( end ? format( end ) : none );
}

/** 开始不能再晚于已有的结束，否则先清掉结束让操作员重选。 */
function placeStart( current, next ) {
	return {
		start: next,
		end: current.end && current.end.getTime() > next.getTime() ? current.end : null,
	};
}

/** 结束早于开始时推到开始 +1 小时，避免整段被服务端静默拒绝。 */
function placeEnd( current, next ) {
	const start = current.start;
	const end = start && next.getTime() <= start.getTime() ? new Date( start.getTime() + HOUR ) : next;

	return { start, end };
}

/**
 * The picker itself. Mounted only while the dialog is open.
 *
 * @param {Object}   props             Props.
 * @param {string}   props.idBase      Field id, used for the days input id.
 * @param {Object}   props.value       Current window.
 * @param {Object}   props.strings     Payload strings (window* keys).
 * @param {Function} props.onApply     Receives the committed window.
 * @param {Function} props.onClose     Cancel / Esc / scrim.
 * @param {Object}   props.returnFocus Ref of the field trigger.
 * @param {boolean}  props.endOfDay    Default a freshly picked end date to 23:59.
 * @return {JSX.Element} Dialog.
 */
function WindowDialog( { idBase, value, strings, onApply, onClose, returnFocus, endOfDay = false } ) {
	const initial = { start: parse( value && value.start ), end: parse( value && value.end ) };
	const base = initial.start || initial.end || new Date();

	const [ step, setStep ] = useState( initial.start ? 'end' : 'start' );
	const [ draft, setDraft ] = useState( initial );
	const [ month, setMonth ] = useState( () => new Date( base.getFullYear(), base.getMonth(), 1 ) );
	const [ cursor, setCursor ] = useState( base );
	const [ dir, setDir ] = useState( '' );
	const [ days, setDays ] = useState( '' );
	const dayNodes = useRef( {} );

	const commit = () => onApply( {
		start: draft.start ? format( draft.start ) : '',
		end: draft.end ? format( draft.end ) : '',
	} );

	const chooseStep = ( side ) => {
		setStep( side );

		const target = 'start' === side ? draft.start : draft.end;
		if ( target ) {
			setMonth( new Date( target.getFullYear(), target.getMonth(), 1 ) );
			setCursor( target );
		}
	};

	const shiftMonth = ( delta ) => {
		const next = new Date( month.getFullYear(), month.getMonth() + delta, 1 );

		setDir( delta > 0 ? 'next' : 'prev' );
		setMonth( next );
		setCursor( next );
	};

	const pickDay = ( date ) => {
		setCursor( date );

		if ( 'start' === step ) {
			const source = draft.start;
			const hours = source ? source.getHours() : 0;
			const minutes = source ? source.getMinutes() : 0;

			setDraft( ( current ) => placeStart( current, at( date, hours, minutes ) ) );
			// 先开始再结束：同一弹窗里自动把下一步交给结束端。
			setStep( 'end' );
			return;
		}

		const source = draft.end;
		const fallback = draft.start || new Date( date.getFullYear(), date.getMonth(), date.getDate(), 23, 59 );
		/*
		 * A day-only filter should include the end day. The rules card keeps the
		 * old "same clock as the start" default; the ledger passes endOfDay so
		 * picking 12-07 without touching the time means 12-07 23:59.
		 */
		const hours = source ? source.getHours() : ( endOfDay ? 23 : fallback.getHours() );
		const minutes = source ? source.getMinutes() : ( endOfDay ? 59 : fallback.getMinutes() );

		setDraft( ( current ) => placeEnd( current, at( date, hours, minutes ) ) );
	};

	const active = 'start' === step ? draft.start : draft.end;
	const hour = active ? active.getHours() : ( 'start' === step ? 0 : 23 );
	const minute = active ? active.getMinutes() : ( 'start' === step ? 0 : 59 );

	const setTime = ( hours, minutes ) => {
		if ( ! active ) {
			return;
		}

		const next = at( active, hours, minutes );

		setDraft( ( current ) => ( 'start' === step ? placeStart( current, next ) : placeEnd( current, next ) ) );
	};

	const applyDays = ( count ) => {
		if ( ! draft.start ) {
			return;
		}

		const total = Math.floor( Number( count ) );
		if ( ! Number.isFinite( total ) || total < 1 || total > MAX_DAYS ) {
			return;
		}

		const end = addDays( draft.start, total );

		setDays( String( total ) );
		setDraft( ( current ) => ( { ...current, end } ) );
		setStep( 'end' );
		setMonth( new Date( end.getFullYear(), end.getMonth(), 1 ) );
		setCursor( end );
	};

	const setNow = () => {
		const now = new Date();

		setDraft( ( current ) => ( 'start' === step ? placeStart( current, now ) : placeEnd( current, now ) ) );
		setMonth( new Date( now.getFullYear(), now.getMonth(), 1 ) );
		setCursor( now );
	};

	const clearAll = () => {
		setDraft( { start: null, end: null } );
		setStep( 'start' );
		setDays( '' );
		setDir( '' );
	};

	const blocked = ( date ) => 'end' === step && !! draft.start && startOfDay( date ) < startOfDay( draft.start );

	const firstWeekday = new Date( month.getFullYear(), month.getMonth(), 1 ).getDay();
	const daysInMonth = new Date( month.getFullYear(), month.getMonth() + 1, 0 ).getDate();
	const cells = [];

	for ( let index = 0; index < 42; index += 1 ) {
		const dayNumber = index - firstWeekday + 1;
		cells.push( dayNumber >= 1 && dayNumber <= daysInMonth ? new Date( month.getFullYear(), month.getMonth(), dayNumber ) : null );
	}

	const today = new Date();
	const week = Array.isArray( strings.windowWeek ) && 7 === strings.windowWeek.length ? strings.windowWeek : WEEK_FALLBACK;
	const dayAria = strings.windowDayAria || DAY_ARIA_FALLBACK;
	const unlimited = strings.windowUnlimited || '不限';
	const noStart = ! draft.start;
	const span = draft.start && draft.end
		? Math.round( ( startOfDay( draft.end ).getTime() - startOfDay( draft.start ).getTime() ) / 86400000 )
		: null;

	const onGridKey = ( event ) => {
		const delta = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[ event.key ];

		if ( ! delta ) {
			return;
		}

		event.preventDefault();

		const next = new Date( cursor.getFullYear(), cursor.getMonth(), cursor.getDate() + delta );

		if ( blocked( next ) ) {
			return;
		}

		setCursor( next );

		if ( next.getFullYear() !== month.getFullYear() || next.getMonth() !== month.getMonth() ) {
			setDir( next < month ? 'prev' : 'next' );
			setMonth( new Date( next.getFullYear(), next.getMonth(), 1 ) );
		}

		window.requestAnimationFrame( () => {
			const node = dayNodes.current[ dayKey( next ) ];

			if ( node ) {
				node.focus( { preventScroll: true } );
			}
		} );
	};

	const inRange = ( date ) => {
		if ( ! draft.start || ! draft.end ) {
			return false;
		}

		const time = startOfDay( date ).getTime();

		return time > startOfDay( draft.start ).getTime() && time < startOfDay( draft.end ).getTime();
	};

	return (
		<Dialog
			tone="info"
			kicker={ strings.windowKicker || '时间窗' }
			title={ strings.windowTitle || '活动时间窗' }
			message={ strings.windowHint || '先选开始，再选结束。也可以填天数直接算出结束。' }
			size="wide"
			confirmLabel={ strings.windowApply || '应用' }
			cancelLabel={ strings.windowCancel || '取消' }
			onConfirm={ commit }
			onClose={ onClose }
			returnFocus={ returnFocus }
		>
			<div className="dtp-range">
				<div className="dtp-range__steps">
					<button
						type="button"
						className={ 'dtp-range__step' + ( 'start' === step ? ' is-active' : '' ) }
						aria-pressed={ 'start' === step ? 'true' : 'false' }
						onClick={ () => chooseStep( 'start' ) }
					>
						<span className="dtp-range__step-label">{ strings.windowStart || '开始' }</span>
						<span className="dtp-range__step-value">{ draft.start ? format( draft.start ) : unlimited }</span>
					</button>
					<span className="dtp-range__dash" aria-hidden="true">{ '~' }</span>
					<button
						type="button"
						className={ 'dtp-range__step' + ( 'end' === step ? ' is-active' : '' ) }
						aria-pressed={ 'end' === step ? 'true' : 'false' }
						onClick={ () => chooseStep( 'end' ) }
					>
						<span className="dtp-range__step-label">{ strings.windowEnd || '结束' }</span>
						<span className="dtp-range__step-value">{ draft.end ? format( draft.end ) : unlimited }</span>
					</button>
				</div>

				<div className="dtp-range__body">
					<div className="dtp-range__calendar">
						<div className="dtp__head">
							<button type="button" className="dtp__nav" aria-label={ strings.windowPrev || '上个月' } onClick={ () => shiftMonth( -1 ) }>
								‹
							</button>
							<strong className="dtp__month">{ month.getFullYear() + ' 年 ' + ( month.getMonth() + 1 ) + ' 月' }</strong>
							<button type="button" className="dtp__nav" aria-label={ strings.windowNext || '下个月' } onClick={ () => shiftMonth( 1 ) }>
								›
							</button>
						</div>

						<div className="dtp__week" aria-hidden="true">
							{ week.map( ( label ) => (
								<span key={ label }>{ label }</span>
							) ) }
						</div>

						<div
							key={ month.getFullYear() + '-' + month.getMonth() }
							className="dtp__grid dtp-range__grid"
							role="grid"
							data-dir={ dir || undefined }
							onKeyDown={ onGridKey }
						>
							{ cells.map( ( date, index ) => {
								if ( ! date ) {
									return <span key={ 'empty-' + index } className="dtp__day is-empty" aria-hidden="true" />;
								}

								const classes = [ 'dtp__day' ];
								const pick = sameDay( date, draft.start ) ? 'start' : ( sameDay( date, draft.end ) ? 'end' : '' );

								if ( inRange( date ) ) {
									classes.push( 'is-in-range' );
								}
								if ( pick ) {
									classes.push( 'is-selected' );
									classes.push( 'is-range-' + pick );
								}
								if ( sameDay( date, today ) ) {
									classes.push( 'is-today' );
								}

								return (
									<button
										key={ dayKey( date ) }
										type="button"
										role="gridcell"
										className={ classes.join( ' ' ) }
										ref={ ( node ) => {
											if ( node ) {
												dayNodes.current[ dayKey( date ) ] = node;
											}
										} }
										disabled={ blocked( date ) }
										aria-pressed={ pick ? 'true' : undefined }
										aria-current={ sameDay( date, today ) ? 'date' : undefined }
										aria-label={ dayAria.replace( '%1$s', date.getFullYear() ).replace( '%2$s', date.getMonth() + 1 ).replace( '%3$s', date.getDate() ) }
										tabIndex={ sameDay( date, cursor ) ? 0 : -1 }
										onClick={ () => pickDay( date ) }
									>
										{ date.getDate() }
									</button>
								);
							} ) }
						</div>

						<div className="dtp__time">
							<span className="dtp__time-label">{ 'start' === step ? ( strings.windowStart || '开始' ) : ( strings.windowEnd || '结束' ) }</span>
							<select
								className="dtp__select"
								value={ hour }
								aria-label={ strings.windowHour || '小时' }
								disabled={ ! active }
								onChange={ ( event ) => setTime( Number( event.target.value ), minute ) }
							>
								{ Array.from( { length: 24 }, ( _, value ) => (
									<option key={ value } value={ value }>{ pad( value ) }</option>
								) ) }
							</select>
							<span className="dtp__colon" aria-hidden="true">:</span>
							<select
								className="dtp__select"
								value={ minute }
								aria-label={ strings.windowMinute || '分钟' }
								disabled={ ! active }
								onChange={ ( event ) => setTime( hour, Number( event.target.value ) ) }
							>
								{ Array.from( { length: 60 }, ( _, value ) => (
									<option key={ value } value={ value }>{ pad( value ) }</option>
								) ) }
							</select>
						</div>
					</div>

					<aside className="dtp-range__side">
						<div className="dtp-range__days">
							<label className="dtp-range__days-label" htmlFor={ idBase + '-days' }>
								{ strings.windowDays || '持续天数' }
							</label>
							<div className="dtp-range__days-row">
								<input
								id={ idBase + '-days' }
									type="number"
									inputMode="numeric"
									min="1"
									max={ String( MAX_DAYS ) }
									step="1"
									value={ days }
									placeholder="7"
									disabled={ noStart }
									onChange={ ( event ) => {
										setDays( event.target.value );
										applyDays( event.target.value );
									} }
								/>
								<span className="dtp-range__days-unit">{ strings.windowDayUnit || '天' }</span>
							</div>
							{ noStart ? (
								<p className="dtp-range__days-hint">{ strings.windowDaysHint || '先选开始时间，结束时间会按天数自动算出。' }</p>
							) : null }
						</div>

						<div className="dtp-range__presets" role="group" aria-label={ strings.windowPresets || '快捷天数' }>
							{ PRESETS.map( ( count ) => (
								<button
									key={ count }
									type="button"
									className="btn btn--small dtp-range__preset"
									disabled={ noStart }
									onClick={ () => applyDays( count ) }
								>
									{ count + ( strings.windowDayUnit || '天' ) }
								</button>
							) ) }
						</div>

					<div className="dtp-range__quick">
							<button type="button" className="btn btn--small dtp__quick" onClick={ setNow }>
								{ strings.windowNow || '现在' }
							</button>
						<button type="button" className="btn btn--small dtp__link" onClick={ clearAll }>
							{ strings.windowClear || '清空' }
						</button>
						{ null !== span && span > 0 ? (
							<span className="dtp-range__total">
								{ ( strings.windowTotal || '共 %s 天' ).replace( '%s', span ) }
							</span>
						) : null }
					</div>
				</aside>
				</div>
			</div>
		</Dialog>
	);
}

/**
 * The same activity-window dialog, opened by a caller that has its own trigger.
 *
 * The rules card reaches it through DateTimeRangeField; the records and audit
 * pages use it as a custom time filter, so they need the dialog without the
 * read-only input the field prints.
 *
 * @param {Object}   props             Props.
 * @param {string}   props.idBase      Field id, used for the days input id.
 * @param {Object}   props.value       Current window { start, end }.
 * @param {Object}   props.strings     Payload strings (window* keys).
 * @param {Function} props.onApply     Receives the committed window.
 * @param {Function} props.onClose     Cancel / Esc / scrim.
 * @param {Object}   props.returnFocus Ref of the caller's trigger.
 * @param {boolean}  props.endOfDay    Default a freshly picked end date to 23:59.
 * @return {JSX.Element} Dialog.
 */
export function DateTimeRangeDialog( { idBase, value, strings, onApply, onClose, returnFocus, endOfDay = false } ) {
	return (
		<WindowDialog
			idBase={ idBase }
			value={ value }
			strings={ strings }
			onApply={ onApply }
			onClose={ onClose }
			returnFocus={ returnFocus }
			endOfDay={ endOfDay }
		/>
	);
}

/**
 * @param {Object}   props          Field props.
 * @param {string}   props.id       Input id.
 * @param {string}   props.name     Input name.
 * @param {Object}   props.value    Stored window { start, end }.
 * @param {string}   props.hintId   Id of the hint paragraph.
 * @param {Object}   props.strings  Payload strings (window* keys).
 * @param {Function} props.onChange Receives the next window.
 * @return {JSX.Element} Field plus its dialog.
 */
export function DateTimeRangeField( { id, name, value, hintId, strings = {}, onChange } ) {
	const [ open, setOpen ] = useState( false );
	const trigger = useRef( null );
	const text = windowText( value, strings );

	const openDialog = () => setOpen( true );

	// Stable: Dialog keys its keyboard/focus effect on onClose, so a new closure
	// on every parent render would restart the 40ms focus timer over the picker.
	const closeDialog = useCallback( () => {
		setOpen( false );

		window.setTimeout( () => {
			if ( trigger.current ) {
				trigger.current.focus( { preventScroll: true } );
			}
		}, 0 );
	}, [] );

	const apply = ( next ) => {
		closeDialog();
		onChange( next );
	};

	return (
		<div className="dtp dtp--range">
			<input
				id={ id }
				name={ name }
				className="dtp__input dtp__display"
				type="text"
				readOnly
				autoComplete="off"
				value={ text }
				aria-describedby={ hintId }
				aria-haspopup="dialog"
				aria-expanded={ open ? 'true' : 'false' }
				onClick={ openDialog }
				onKeyDown={ ( event ) => {
					if ( 'Enter' === event.key || ' ' === event.key ) {
						event.preventDefault();
						openDialog();
					}
				} }
			/>
			<button
				type="button"
				ref={ trigger }
				className="btn btn--ghost dtp__trigger"
				aria-haspopup="dialog"
				aria-expanded={ open ? 'true' : 'false' }
				aria-label={ strings.windowOpen || '选择活动时间' }
				onClick={ openDialog }
			>
				<CalendarIcon />
			</button>

			{ open ? (
				<WindowDialog
					idBase={ id }
					value={ value }
					strings={ strings }
					onApply={ apply }
					onClose={ closeDialog }
					returnFocus={ trigger }
				/>
			) : null }
		</div>
	);
}
