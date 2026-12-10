/**
 * 骰子棋盘可视化编辑器。
 *
 * 中间画布按前台的 Z/S 排列语义渲染，右侧检查器编辑当前格；外观与动效
 * 写回同一份 rules，保存后前台直接使用。所有文案、效果元数据与默认值
 * 都来自 payload，这里不维护第二份中文或效果表。
 */
import { startTransition, useActionState, useEffect, useRef, useState } from 'react';
import { BusyLabel, Card, PageHead, Prompt } from '../shared/ui.jsx';
import { errorMessage, promptFor, request } from '../lottery/transport.js';

const MIN_TILES = 2;
const MAX_TILES = 48;
const MAX_NAME = 60;
const ACCENT_PRESETS = [ '#c7335b', '#e4577f', '#ff8fb8', '#8a651d', '#2f6b4a', '#4a90e2' ];
const STARTER = [
	[ 'start', {} ],
	[ 'reward_points', { value: 10 } ],
	[ 'empty', {} ],
	[ 'move', { delta: 1 } ],
	[ 'reward_points', { value: 30 } ],
	[ 'empty', {} ],
	[ 'reward_balance', { value: 0.1 } ],
	[ 'move', { delta: -1 } ],
	[ 'reward_points', { value: 50 } ],
	[ 'empty', {} ],
	[ 'teleport', { target: 3 } ],
	[ 'reward_points', { value: 100 } ],
];

function clamp( value, min, max ) {
	return Math.max( min, Math.min( max, value ) );
}

function fill( template, ...values ) {
	let index = 0;

	return String( template || '' ).replace( /%(\d+)\$[ds]|%[ds]/g, ( match, position ) => {
		const value = position ? values[ Number( position ) - 1 ] : values[ index ];

		if ( ! position ) {
			index += 1;
		}

		return String( value === undefined || value === null ? '' : value );
	} );
}

function effectMap( effects ) {
	const map = {};

	( effects || [] ).forEach( ( effect ) => {
		if ( effect && effect.type ) {
			map[ effect.type ] = effect;
		}
	} );

	return map;
}

function wireTile( tile ) {
	const params = {};
	const raw = tile && tile.effect_params && 'object' === typeof tile.effect_params ? tile.effect_params : {};

	Object.keys( raw ).forEach( ( key ) => {
		const value = raw[ key ];

		if ( '' === value || null === value || undefined === value ) {
			params[ key ] = value;

			return;
		}

		const numeric = Number( value );
		params[ key ] = Number.isNaN( numeric ) ? value : numeric;
	} );

	return {
		name: String( tile && tile.name ? tile.name : '' ),
		effect_type: String( tile && tile.effect_type ? tile.effect_type : 'empty' ),
		effect_params: params,
	};
}

function normalizeRules( rules, defaults ) {
	const fallback = defaults || {};
	const source = rules || {};
	const appearance = source.appearance || {};
	const animation = source.animation || {};
	const fallbackAppearance = fallback.appearance || {};
	const fallbackAnimation = fallback.animation || {};
	const accent = String( appearance.accent || '' );

	return {
		max_laps: String( source.max_laps === undefined || source.max_laps === null ? ( fallback.max_laps || 0 ) : source.max_laps ),
		appearance: {
			arrangement: [ 'z', 's', 'spiral' ].includes( appearance.arrangement ) ? appearance.arrangement : ( fallbackAppearance.arrangement || 'z' ),
			theme: [ 'neutral', 'warm', 'ink' ].includes( appearance.theme ) ? appearance.theme : ( fallbackAppearance.theme || 'neutral' ),
			accent: /^#[0-9a-f]{6}$/i.test( accent ) ? accent : ( fallbackAppearance.accent || '#c7335b' ),
			radius: [ 'square', 'medium', 'round' ].includes( appearance.radius ) ? appearance.radius : ( fallbackAppearance.radius || 'medium' ),
		},
		animation: {
			style: [ 'none', 'subtle', 'playful' ].includes( animation.style ) ? animation.style : ( fallbackAnimation.style || 'subtle' ),
			duration: clamp( Number( animation.duration === undefined ? ( fallbackAnimation.duration || 300 ) : animation.duration ) || 300, 100, 1200 ),
		},
	};
}

function makeSnapshot( data, defaults ) {
	const source = data || {};
	const rules = source.board && source.board.rules ? source.board.rules : ( source.rules || {} );
	const tiles = Array.isArray( source.tiles ) ? source.tiles : [];

	return {
		tiles: tiles.map( ( tile, index ) => ( {
			name: String( tile.name || '' ),
			effect_type: String( tile.effect_type || ( 0 === index ? 'start' : 'empty' ) ),
			effect_params: tile.effect_params && 'object' === typeof tile.effect_params ? { ...tile.effect_params } : {},
		} ) ),
		rules: normalizeRules( rules, defaults ),
	};
}

function serializeSnapshot( snapshot ) {
	return JSON.stringify( {
		tiles: snapshot.tiles.map( wireTile ),
		max_laps: Number( snapshot.rules.max_laps || 0 ),
		appearance: { ...snapshot.rules.appearance },
		animation: { style: snapshot.rules.animation.style, duration: Number( snapshot.rules.animation.duration || 0 ) },
	} );
}

function previewText( effect, params ) {
	const preview = effect && effect.preview;

	if ( ! preview ) {
		return '';
	}

	const key = preview.param || '';
	const raw = params && params[ key ];

	if ( 'text' === preview.kind ) {
		return preview.text || '';
	}

	if ( 'template' === preview.kind ) {
		let value = raw === undefined || raw === null ? 0 : raw;

		if ( 'number' === typeof preview.decimals ) {
			value = Number( value || 0 ).toFixed( preview.decimals );
		}

		return fill( preview.template, value );
	}

	if ( 'signed' === preview.kind ) {
		const delta = Number( raw || 0 );

		return fill( delta >= 0 ? preview.positive : preview.negative, Math.abs( delta ) );
	}

	return '';
}

function initialParams( effect, index, count ) {
	const param = effect && effect.param;

	if ( ! param ) {
		return {};
	}

	if ( 'target' === param.key ) {
		return { [ param.key ]: index + 1 < count ? index + 1 : 0 };
	}

	return { [ param.key ]: param.default === undefined ? 0 : param.default };
}

function remapTeleports( tiles, mapper ) {
	return tiles.map( ( tile ) => {
		if ( 'teleport' !== tile.effect_type ) {
			return tile;
		}

		const target = Number( tile.effect_params && tile.effect_params.target );

		if ( ! Number.isInteger( target ) ) {
			return tile;
		}

		return {
			...tile,
			effect_params: { ...( tile.effect_params || {} ), target: mapper( target ) },
		};
	} );
}

function swapTeleports( tiles, from, to ) {
	return remapTeleports( tiles, ( target ) => {
		if ( target === from ) {
			return to;
		}

		if ( target === to ) {
			return from;
		}

		return target;
	} );
}

function starterTiles( strings ) {
	return STARTER.map( ( item, index ) => ( {
		name: 0 === index
			? strings.startName
			: ( STARTER.length - 1 === index ? strings.finishName : fill( strings.tileFallbackName, index ) ),
		effect_type: item[ 0 ],
		effect_params: { ...item[ 1 ] },
	} ) );
}

function spiralColumns( count, maxColumns ) {
	const ideal = Math.round( Math.sqrt( Math.max( 1, count ) * 1.4 ) );

	return clamp( ideal, 2, Math.max( 2, Math.min( maxColumns, count, 8 ) ) );
}

function spiralPositions( count, columns ) {
	const rows = Math.ceil( count / columns );
	const positions = [];
	let top = 0;
	let left = 0;
	let bottom = rows - 1;
	let right = columns - 1;

	while ( positions.length < count && top <= bottom && left <= right ) {
		for ( let col = left; col <= right && positions.length < count; col += 1 ) {
			positions.push( { row: top, col } );
		}
		top += 1;

		for ( let row = top; row <= bottom && positions.length < count; row += 1 ) {
			positions.push( { row, col: right } );
		}
		right -= 1;

		if ( top <= bottom ) {
			for ( let col = right; col >= left && positions.length < count; col -= 1 ) {
				positions.push( { row: bottom, col } );
			}
			bottom -= 1;
		}

		if ( left <= right ) {
			for ( let row = bottom; row >= top && positions.length < count; row -= 1 ) {
				positions.push( { row, col: left } );
			}
			left += 1;
		}
	}

	return positions;
}

function computeLayoutPositions( count, columns, arrangement ) {
	if ( 'spiral' === arrangement ) {
		return spiralPositions( count, columns );
	}

	return Array.from( { length: count }, ( _value, index ) => {
		const row = Math.floor( index / columns );
		const position = index % columns;

		return {
			row,
			col: 's' === arrangement && row % 2 === 1 ? columns - 1 - position : position,
		};
	} );
}

function validateDraft( draft, effects, strings ) {
	const issues = [];
	const meta = effectMap( effects );
	const tiles = draft.tiles;

	if ( tiles.length < MIN_TILES ) {
		issues.push( { index: 0, severity: 'error', message: strings.errorTooFew } );
	}

	if ( tiles.length > MAX_TILES ) {
		issues.push( { index: 0, severity: 'error', message: strings.errorTooMany } );
	}

	const maxLaps = String( draft.rules.max_laps ).trim();

	if ( '' !== maxLaps && ( ! /^\d+$/.test( maxLaps ) || Number( maxLaps ) > 100000 ) ) {
		issues.push( { index: null, severity: 'error', message: strings.errorMaxLaps } );
	}

	tiles.forEach( ( tile, index ) => {
		const effect = meta[ tile.effect_type ];

		if ( ! effect ) {
			issues.push( { index, severity: 'error', message: fill( strings.errorUnknownEffect, index ) } );

			return;
		}

		if ( 0 === index && 'start' !== tile.effect_type ) {
			issues.push( { index, severity: 'error', message: strings.errorStartFirst } );
		}

		if ( 0 !== index && 'start' === tile.effect_type ) {
			issues.push( { index, severity: 'error', message: strings.errorStartOther } );
		}

		if ( String( tile.name || '' ).length > MAX_NAME ) {
			issues.push( { index, severity: 'error', message: fill( strings.errorNameLong, index ) } );
		}

		const params = tile.effect_params || {};

		if ( 'reward_points' === tile.effect_type ) {
			const value = Number( params.value );

			if ( ! Number.isInteger( value ) || value < 1 || value > 100000000 ) {
				issues.push( { index, severity: 'error', message: fill( strings.errorRewardPoints, index ) } );
			}
		}

		if ( 'reward_balance' === tile.effect_type ) {
			const value = Number( params.value );

			if ( ! Number.isFinite( value ) || value <= 0 || value > 100000000 || Math.abs( Math.round( value * 100 ) - value * 100 ) > 0.000001 ) {
				issues.push( { index, severity: 'error', message: fill( strings.errorRewardBalance, index ) } );
			}
		}

		if ( 'move' === tile.effect_type ) {
			const delta = Number( params.delta );

			if ( ! Number.isInteger( delta ) || 0 === delta ) {
				issues.push( { index, severity: 'error', message: fill( strings.errorMoveZero, index ) } );
			} else if ( tiles.length > 1 && Math.abs( delta ) >= tiles.length ) {
				issues.push( { index, severity: 'warn', message: fill( strings.warningMoveWrap, index ) } );
			}
		}

		if ( 'teleport' === tile.effect_type ) {
			const target = Number( params.target );

			if ( ! Number.isInteger( target ) || target < 0 || target >= tiles.length ) {
				issues.push( {
					index,
					severity: 'error',
					message: fill( strings.errorTeleportRange, index, tiles.length - 1 ),
				} );
			} else if ( target === index ) {
				issues.push( { index, severity: 'warn', message: fill( strings.warningTeleportSelf, index ) } );
			}
		}
	} );

	return issues;
}

function percent( value ) {
	return ( Number( value || 0 ) * 100 ).toFixed( 1 ) + '%';
}

function Segmented( { label, value, options, onChange } ) {
	return (
		<div className="lottery-board-group">
			<span className="lottery-board-label">{ label }</span>
			<div className="lottery-board-segment" role="group" aria-label={ label }>
				{ options.map( ( option ) => (
					<button
						key={ option.value }
						type="button"
						className={ value === option.value ? 'is-active' : '' }
						aria-pressed={ value === option.value }
						onClick={ () => onChange( option.value ) }
					>
						{ option.label }
					</button>
				) ) }
			</div>
		</div>
	);
}

export default function App( { boot } ) {
	const cards = boot.cards || [];
	const card = cards[ 0 ] || { board: {} };
	const data = card.board || {};
	const strings = boot.strings || {};
	const rest = boot.rest || {};
	const effects = data.effects || [];
	const meta = effectMap( effects );
	const defaults = data.defaults || {};
	const initial = makeSnapshot( data, defaults );

	const [ saved, setSaved ] = useState( initial );
	const [ draft, setDraft ] = useState( initial );
	const [ selectedIndex, setSelectedIndex ] = useState( initial.tiles.length ? 0 : -1 );
	const [ tab, setTab ] = useState( 'tile' );
	const [ past, setPast ] = useState( [] );
	const [ future, setFuture ] = useState( [] );
	const [ hash, setHash ] = useState( data.board && data.board.snapshot_hash ? String( data.board.snapshot_hash ) : '' );
	const [ sim, setSim ] = useState( null );
	const [ simSignature, setSimSignature ] = useState( '' );
	const [ simBusy, setSimBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ dismissed, setDismissed ] = useState( true );
	const [ columns, setColumns ] = useState( 4 );
	const visibleColumns = Math.min( columns, Math.max( 2, draft.tiles.length ) );
	const arrangement = draft.rules.appearance.arrangement;
	const layoutColumns = 'spiral' === arrangement ? spiralColumns( draft.tiles.length, visibleColumns ) : visibleColumns;
	const layoutPositions = computeLayoutPositions( draft.tiles.length, layoutColumns, arrangement );
	const indexByCell = {};

	layoutPositions.forEach( ( position, index ) => {
		indexByCell[ position.row + ':' + position.col ] = index;
	} );

	const titleRef = useRef( null );
	const stageRef = useRef( null );
	const maxLapsRef = useRef( null );
	const tileRefs = useRef( new Map() );
	const pendingFocus = useRef( null );

	function applyServer( payloadData ) {
		const next = makeSnapshot( payloadData || {}, defaults );

		setSaved( next );
		setDraft( next );
		setHash( payloadData && payloadData.board && payloadData.board.snapshot_hash ? String( payloadData.board.snapshot_hash ) : '' );
		setPast( [] );
		setFuture( [] );
		setSim( null );
		setSimSignature( '' );
		setSelectedIndex( ( current ) => ( next.tiles.length ? clamp( current, 0, next.tiles.length - 1 ) : -1 ) );
	}

	const [ saveState, saveAction, pending ] = useActionState( async ( _previous, payload ) => {
		const result = await request( rest.board, rest.nonce, 'POST', payload );

		if ( ! result.ok ) {
			setError( errorMessage( result, strings ) );

			return null;
		}

		applyServer( result.payload && result.payload.data ? result.payload.data : null );
		setError( '' );

		return { notice: promptFor( strings, 'ok', strings.saved, strings.saved ) };
	}, null );

	const commit = ( next, options = {} ) => {
		if ( ! next ) {
			return;
		}

		if ( false !== options.history ) {
			setPast( ( list ) => [ ...list, draft ].slice( -50 ) );
			setFuture( [] );
		}

		setDraft( next );
		setError( '' );

		if ( 'number' === typeof options.focus ) {
			const index = clamp( options.focus, 0, Math.max( 0, next.tiles.length - 1 ) );
			setSelectedIndex( index );
			pendingFocus.current = index;
		}
	};

	const selected = selectedIndex >= 0 ? draft.tiles[ selectedIndex ] : null;
	const selectedMeta = selected ? meta[ selected.effect_type ] : null;
	const selectedPreview = selected ? previewText( selectedMeta, selected.effect_params ) : '';
	const dirty = serializeSnapshot( draft ) !== serializeSnapshot( saved );
	const issues = validateDraft( draft, effects, strings );
	const errors = issues.filter( ( issue ) => 'warn' !== issue.severity );
	const warnings = issues.filter( ( issue ) => 'warn' === issue.severity );
	const simStale = Boolean( sim && simSignature && simSignature !== JSON.stringify( draft.tiles.map( wireTile ) ) );
	const notice = saveState && saveState.notice && ! dismissed ? saveState.notice : null;
	const maxLapsDisplay = '' === String( draft.rules.max_laps ).trim() || '0' === String( draft.rules.max_laps ) ? strings.unlimited : String( draft.rules.max_laps );
	const rateByIndex = {};

	if ( sim && Array.isArray( sim.distribution ) ) {
		sim.distribution.forEach( ( row ) => {
			rateByIndex[ Number( row.index ) ] = Number( row.rate );
		} );
	}

	const selectTile = ( index, focus = false ) => {
		if ( ! draft.tiles[ index ] ) {
			return;
		}

		setSelectedIndex( index );
		setTab( 'tile' );

		if ( focus ) {
			pendingFocus.current = index;
		}
	};

	const updateTile = ( patch ) => {
		if ( ! selected ) {
			return;
		}

		commit( {
			...draft,
			tiles: draft.tiles.map( ( tile, index ) => ( index === selectedIndex ? { ...tile, ...patch } : tile ) ),
		} );
	};

	const changeEffect = ( type ) => {
		const effect = meta[ type ];

		if ( ! selected || ! effect ) {
			return;
		}

		updateTile( {
			effect_type: type,
			effect_params: initialParams( effect, selectedIndex, draft.tiles.length ),
		} );
	};

	const changeParam = ( value ) => {
		const param = selectedMeta && selectedMeta.param;

		if ( ! selected || ! param ) {
			return;
		}

		updateTile( {
			effect_params: { ...( selected.effect_params || {} ), [ param.key ]: value },
		} );
	};

	const setMaxLaps = ( value ) => {
		if ( String( draft.rules.max_laps ) === String( value ) ) {
			return;
		}

		commit( { ...draft, rules: { ...draft.rules, max_laps: value } } );
	};

	const setAppearance = ( key, value ) => {
		if ( draft.rules.appearance[ key ] === value ) {
			return;
		}

		commit( {
			...draft,
			rules: {
				...draft.rules,
				appearance: { ...draft.rules.appearance, [ key ]: value },
			},
		} );
	};

	const setAnimation = ( key, value ) => {
		if ( String( draft.rules.animation[ key ] ) === String( value ) ) {
			return;
		}

		commit( {
			...draft,
			rules: {
				...draft.rules,
				animation: { ...draft.rules.animation, [ key ]: value },
			},
		} );
	};

	const setDuration = ( value ) => {
		const numeric = Number( value );

		if ( Number.isNaN( numeric ) ) {
			return;
		}

		setAnimation( 'duration', clamp( numeric, 100, 1200 ) );
	};

	const addTile = () => {
		if ( draft.tiles.length >= MAX_TILES ) {
			return;
		}

		const index = draft.tiles.length;
		const isFirst = 0 === index;
		const effect = isFirst ? meta.start : meta.empty;

		commit(
			{
				...draft,
				tiles: [
					...draft.tiles,
					{
						name: isFirst ? strings.startName : fill( strings.tileFallbackName, index ),
						effect_type: isFirst ? 'start' : 'empty',
						effect_params: isFirst ? {} : initialParams( effect, index, draft.tiles.length + 1 ),
					},
				],
			},
			{ focus: index }
		);
	};

	const insertAfter = () => {
		if ( selectedIndex < 0 || draft.tiles.length >= MAX_TILES ) {
			return;
		}

		const at = selectedIndex + 1;
		const tile = {
			name: fill( strings.tileFallbackName, at ),
			effect_type: 'empty',
			effect_params: {},
		};
		let tiles = [ ...draft.tiles.slice( 0, at ), tile, ...draft.tiles.slice( at ) ];
		tiles = remapTeleports( tiles, ( target ) => ( target >= at ? target + 1 : target ) );

		commit( { ...draft, tiles }, { focus: at } );
	};

	const duplicate = () => {
		if ( selectedIndex < 0 || draft.tiles.length >= MAX_TILES || ! selected ) {
			return;
		}

		const at = selectedIndex + 1;
		const isStart = 0 === selectedIndex;
		const copy = {
			name: ( String( selected.name || fill( strings.tileFallbackName, selectedIndex ) ) + ' ' + strings.copySuffix ).trim(),
			effect_type: isStart ? 'empty' : selected.effect_type,
			effect_params: isStart ? {} : { ...( selected.effect_params || {} ) },
		};
		let tiles = [ ...draft.tiles.slice( 0, at ), copy, ...draft.tiles.slice( at ) ];
		tiles = remapTeleports( tiles, ( target ) => ( target >= at ? target + 1 : target ) );

		commit( { ...draft, tiles }, { focus: at } );
	};

	const remove = () => {
		if ( selectedIndex <= 0 || draft.tiles.length <= MIN_TILES ) {
			return;
		}

		const at = selectedIndex;
		let tiles = draft.tiles.filter( ( tile, index ) => index !== at );
		tiles = remapTeleports( tiles, ( target ) => ( target === at ? 0 : ( target > at ? target - 1 : target ) ) );
		const nextIndex = Math.min( at, tiles.length - 1 );

		commit( { ...draft, tiles }, { focus: nextIndex } );
	};

	const setTileCount = ( value ) => {
		const parsed = parseInt( String( value ), 10 );
		const target = Number.isNaN( parsed ) ? draft.tiles.length : clamp( parsed, MIN_TILES, MAX_TILES );

		if ( target === draft.tiles.length ) {
			return;
		}

		const tiles = draft.tiles.slice( 0, target );

		while ( tiles.length < target ) {
			const index = tiles.length;
			const isFirst = 0 === index;

			tiles.push( {
				name: isFirst ? strings.startName : fill( strings.tileFallbackName, index ),
				effect_type: isFirst ? 'start' : 'empty',
				effect_params: {},
			} );
		}

		const remapped = remapTeleports( tiles, ( targetIndex ) => Math.min( targetIndex, target - 1 ) );
		const nextSelected = selectedIndex >= 0 ? Math.min( selectedIndex, target - 1 ) : 0;

		commit( { ...draft, tiles: remapped }, { focus: nextSelected } );
	};

	const moveTile = ( delta ) => {
		const from = selectedIndex;
		const to = from + delta;

		if ( from <= 0 || to <= 0 || to >= draft.tiles.length ) {
			return;
		}

		const tiles = [ ...draft.tiles ];
		const tmp = tiles[ from ];
		tiles[ from ] = tiles[ to ];
		tiles[ to ] = tmp;

		commit( { ...draft, tiles: swapTeleports( tiles, from, to ) }, { focus: to } );
	};

	const useStarter = () => {
		commit( { ...draft, tiles: starterTiles( strings ) }, { focus: 0 } );
		setSim( null );
		setSimSignature( '' );
	};

	const undo = () => {
		if ( ! past.length ) {
			return;
		}

		const previous = past[ past.length - 1 ];

		setPast( past.slice( 0, -1 ) );
		setFuture( [ draft, ...future ].slice( 0, 50 ) );
		setDraft( previous );
		setSelectedIndex( previous.tiles.length ? clamp( selectedIndex, 0, previous.tiles.length - 1 ) : -1 );
		setError( '' );
	};

	const redo = () => {
		if ( ! future.length ) {
			return;
		}

		const next = future[ 0 ];

		setFuture( future.slice( 1 ) );
		setPast( [ ...past, draft ].slice( -50 ) );
		setDraft( next );
		setSelectedIndex( next.tiles.length ? clamp( selectedIndex, 0, next.tiles.length - 1 ) : -1 );
		setError( '' );
	};

	const discard = () => {
		if ( ! dirty ) {
			return;
		}

		if ( ! window.confirm( strings.discardConfirm ) ) {
			return;
		}

		setDraft( saved );
		setPast( [] );
		setFuture( [] );
		setSelectedIndex( saved.tiles.length ? clamp( selectedIndex, 0, saved.tiles.length - 1 ) : -1 );
		setError( '' );
		setSim( null );
		setSimSignature( '' );
	};

	const submit = () => {
		if ( pending ) {
			return;
		}

		const blocking = issues.filter( ( issue ) => 'warn' !== issue.severity );

		if ( blocking.length ) {
			setError( fill( strings.errorSaveBlocked, blocking.length ) );
			setTab( 'tile' );
			const first = blocking.find( ( issue ) => 'number' === typeof issue.index );

			if ( first ) {
				setSelectedIndex( first.index );
				pendingFocus.current = first.index;
			} else if ( maxLapsRef.current ) {
				maxLapsRef.current.focus();
			}

			return;
		}

		setError( '' );
		setDismissed( false );
		startTransition( () => {
			saveAction( {
				tiles: draft.tiles.map( wireTile ),
				max_laps: Number( draft.rules.max_laps || 0 ),
				appearance: draft.rules.appearance,
				animation: draft.rules.animation,
				baseline: hash,
			} );
		} );
	};

	const simulate = async () => {
		if ( simBusy || pending ) {
			return;
		}

		const blocking = issues.filter( ( issue ) => 'warn' !== issue.severity );

		if ( blocking.length ) {
			setError( fill( strings.errorSaveBlocked, blocking.length ) );
			setTab( 'tile' );

			return;
		}

		setSimBusy( true );
		setError( '' );
		const result = await request( rest.simulate, rest.nonce, 'POST', {
			tiles: draft.tiles.map( wireTile ),
			rolls: 200000,
		} );
		setSimBusy( false );

		if ( ! result.ok ) {
			setError( errorMessage( result, strings ) || strings.simulateFailed );

			return;
		}

		setSim( result.payload && result.payload.data ? result.payload.data : null );
		setSimSignature( JSON.stringify( draft.tiles.map( wireTile ) ) );
	};

	const locate = ( index ) => {
		if ( 'number' === typeof index && draft.tiles[ index ] ) {
			setSelectedIndex( index );
			setTab( 'tile' );
			pendingFocus.current = index;

			return;
		}

		if ( maxLapsRef.current ) {
			maxLapsRef.current.focus();
		}
	};

	const onBoardKeyDown = ( event ) => {
		if ( ! draft.tiles.length ) {
			return;
		}

		const current = selectedIndex >= 0 ? selectedIndex : 0;
		const count = draft.tiles.length;
		const position = layoutPositions[ current ];

		if ( ! position ) {
			return;
		}

		const maxRow = Math.max( ...layoutPositions.map( ( item ) => item.row ) );
		const find = ( rowStep, colStep ) => {
			let row = position.row + rowStep;
			let col = position.col + colStep;

			while ( row >= 0 && row <= maxRow && col >= 0 && col < layoutColumns ) {
				const found = indexByCell[ row + ':' + col ];

				if ( undefined !== found ) {
					return found;
				}

				row += rowStep;
				col += colStep;
			}

			return null;
		};
		let next = null;

		if ( 'ArrowLeft' === event.key ) {
			next = find( 0, -1 );
		} else if ( 'ArrowRight' === event.key ) {
			next = find( 0, 1 );
		} else if ( 'ArrowUp' === event.key ) {
			next = find( -1, 0 );
		} else if ( 'ArrowDown' === event.key ) {
			next = find( 1, 0 );
		} else if ( 'Home' === event.key ) {
			next = 0;
		} else if ( 'End' === event.key ) {
			next = count - 1;
		}

		if ( null !== next ) {
			event.preventDefault();
			selectTile( next, true );
		}
	};

	const rowGroups = [];

	layoutPositions.forEach( ( position, index ) => {
		if ( ! rowGroups[ position.row ] ) {
			rowGroups[ position.row ] = { start: position.row, items: [] };
		}

		rowGroups[ position.row ].items.push( {
			tile: draft.tiles[ index ],
			index,
			column: position.col + 1,
		} );
	} );

	const visibleRowGroups = rowGroups.filter( Boolean );

	useEffect( () => {
		const stage = stageRef.current;

		if ( ! stage ) {
			return undefined;
		}

		const compute = () => {
			const width = stage.clientWidth;
			const min = width < 560 ? 74 : ( width < 820 ? 84 : 96 );
			const gap = 8;
			const next = clamp( Math.floor( ( width + gap ) / ( min + gap ) ), 2, 8 );

			setColumns( next );
		};

		compute();

		if ( 'undefined' === typeof ResizeObserver ) {
			window.addEventListener( 'resize', compute );

			return () => window.removeEventListener( 'resize', compute );
		}

		const observer = new ResizeObserver( compute );
		observer.observe( stage );

		return () => observer.disconnect();
	}, [] );

	useEffect( () => {
		const index = pendingFocus.current;

		if ( null === index || undefined === index ) {
			return;
		}

		pendingFocus.current = null;
		const node = tileRefs.current.get( index );

		if ( node ) {
			node.focus( { preventScroll: true } );
		}
	}, [ draft, selectedIndex, layoutColumns ] );

	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}

		const onBeforeUnload = ( event ) => {
			event.preventDefault();
			event.returnValue = strings.leaveConfirm || '';

			return event.returnValue;
		};

		window.addEventListener( 'beforeunload', onBeforeUnload );

		return () => window.removeEventListener( 'beforeunload', onBeforeUnload );
	}, [ dirty, strings.leaveConfirm ] );

	useEffect( () => {
		const onKeyDown = ( event ) => {
			const modifier = event.metaKey || event.ctrlKey;
			const key = String( event.key || '' ).toLowerCase();
			const target = event.target;
			const typing = target && ( 'INPUT' === target.tagName || 'TEXTAREA' === target.tagName || 'SELECT' === target.tagName || target.isContentEditable );
			const modalOpen = document.querySelector( '[data-sakura-modal-open="1"]' );

			if ( modalOpen ) {
				return;
			}

			if ( modifier && 's' === key ) {
				event.preventDefault();
				submit();

				return;
			}

			if ( modifier && 'z' === key && ! typing ) {
				event.preventDefault();

				if ( event.shiftKey ) {
					redo();
				} else {
					undo();
				}
			}
		};

		document.addEventListener( 'keydown', onKeyDown );

		return () => document.removeEventListener( 'keydown', onKeyDown );
	}, [ draft, past, future, pending, simBusy, effects, strings, rest, selectedIndex ] );

	const tabs = [
		{ id: 'tile', label: strings.tabTile },
		{ id: 'appearance', label: strings.tabAppearance },
		{ id: 'motion', label: strings.tabMotion },
	];
	const effectOptions = effects.filter( ( effect ) => ( 0 === selectedIndex ? 'start' === effect.type : 'start' !== effect.type ) );
	const themeOptions = [
		{ value: 'neutral', label: strings.themeNeutral },
		{ value: 'warm', label: strings.themeWarm },
		{ value: 'ink', label: strings.themeInk },
	];
	const radiusOptions = [
		{ value: 'square', label: strings.radiusSquare },
		{ value: 'medium', label: strings.radiusMedium },
		{ value: 'round', label: strings.radiusRound },
	];
	const motionOptions = [
		{ value: 'none', label: strings.motionNone },
		{ value: 'subtle', label: strings.motionSubtle },
		{ value: 'playful', label: strings.motionPlayful },
	];
	const legend = [
		{ tone: 'start', label: strings.legendStart },
		{ tone: 'reward', label: strings.legendReward },
		{ tone: 'action', label: strings.legendAction },
		{ tone: 'empty', label: strings.legendEmpty },
	];

	return (
		<>
			<PageHead head={ boot.head } />
			<div className="card-grid" data-sakura-layout={ boot.page && boot.page.id } data-sakura-group="main">
				<Card card={ card } titleRef={ titleRef }>
					<div className="lottery-board-toolbar">
						<p className="lottery-statline">
							<span>{ strings.tileCount } <strong>{ draft.tiles.length }</strong></span>
							<span>{ strings.maxLaps } <strong>{ maxLapsDisplay }</strong></span>
							<span>{ strings.hash } <strong>{ hash ? hash.slice( 0, 10 ) : strings.hashEmpty }</strong></span>
							<span>{ dirty ? strings.dirty : strings.clean }</span>
						</p>
						<div className="lottery-board-toolbar__actions">
							<button type="button" className="btn btn--ghost btn--small" disabled={ ! past.length } onClick={ undo }>{ strings.undo }</button>
							<button type="button" className="btn btn--ghost btn--small" disabled={ ! future.length } onClick={ redo }>{ strings.redo }</button>
							<button type="button" className="btn btn--ghost btn--small" disabled={ ! dirty } onClick={ discard }>{ strings.discard }</button>
						</div>
					</div>

					<div className="lottery-board-workspace">
						<aside className="lottery-board-sidebar" aria-label={ strings.structureTitle }>
							<section className="lottery-board-panel">
								<h3>{ strings.structureTitle }</h3>
								<p className="lottery-board-hint">{ strings.structureHint }</p>
								<label className="lottery-board-fieldrow" htmlFor="lottery-board-total-tiles">
									<span>{ strings.tileCount }</span>
									<input
										key={ draft.tiles.length }
										id="lottery-board-total-tiles"
										type="number"
										min={ MIN_TILES }
										max={ MAX_TILES }
										step="1"
										defaultValue={ draft.tiles.length }
										onBlur={ ( event ) => {
											setTileCount( event.target.value );
											event.target.value = String( draft.tiles.length );
										} }
										onKeyDown={ ( event ) => {
											if ( 'Enter' === event.key ) {
												event.preventDefault();
												event.currentTarget.blur();
											}
										} }
									/>
								</label>
								<p className="lottery-board-hint">{ strings.tileCountHint }</p>
								<label className="lottery-board-fieldrow" htmlFor="lottery-board-max-laps">
									<span>{ strings.maxLaps }</span>
									<input
										ref={ maxLapsRef }
										id="lottery-board-max-laps"
										type="number"
										min="0"
										max="100000"
										step="1"
										value={ draft.rules.max_laps }
										onChange={ ( event ) => setMaxLaps( event.target.value ) }
									/>
								</label>
								<p className="lottery-board-hint">{ strings.maxLapsHint }</p>
								<div className="lottery-board-btnrow">
									<button type="button" className="btn btn--ghost" disabled={ draft.tiles.length >= MAX_TILES } onClick={ addTile }>{ strings.addTile }</button>
									<button type="button" className="btn btn--ghost" disabled={ selectedIndex < 0 || draft.tiles.length >= MAX_TILES } onClick={ insertAfter }>{ strings.insertTile }</button>
									<button type="button" className="btn btn--ghost" disabled={ selectedIndex < 0 || draft.tiles.length >= MAX_TILES } onClick={ duplicate }>{ strings.duplicateTile }</button>
									<button type="button" className="btn btn--ghost" disabled={ selectedIndex <= 0 || draft.tiles.length <= MIN_TILES } onClick={ remove }>{ strings.deleteTile }</button>
								</div>
								<button type="button" className="btn btn--ghost btn--small lottery-board-starter" onClick={ useStarter }>{ strings.starter }</button>
								<p className="lottery-board-hint">{ strings.starterHint }</p>
							</section>

							<section className="lottery-board-panel">
								<h3>{ strings.legend }</h3>
								<div className="lottery-board-legend">
									{ legend.map( ( item ) => (
										<span key={ item.tone }>
											<i className={ 'is-' + item.tone } aria-hidden="true" />
											{ item.label }
										</span>
									) ) }
								</div>
							</section>

							<section className={ 'lottery-board-panel lottery-board-validation' + ( errors.length ? ' is-bad' : '' ) }>
								<h3>{ strings.validationTitle }</h3>
								<ul className="lottery-board-checkrules">
									<li>{ strings.checkRuleStartEnd }</li>
									<li>{ strings.checkRuleMiddle }</li>
									<li>{ strings.checkRuleTeleport }</li>
									<li>{ strings.checkRuleAuto }</li>
								</ul>
								{ issues.length ? (
									<>
										{ errors.length ? <p className="lottery-board-validation__count">{ fill( strings.validationErrors, errors.length ) }</p> : null }
										<ul className="lottery-board-issues">
											{ issues.map( ( issue, index ) => (
												<li key={ index } className={ 'warn' === issue.severity ? 'is-warn' : 'is-bad' }>
													<button type="button" onClick={ () => locate( issue.index ) }>
														<span>{ issue.message }</span>
														{ 'number' === typeof issue.index ? <span>{ strings.validationLocate }</span> : null }
													</button>
												</li>
											) ) }
										</ul>
										{ warnings.length && ! errors.length ? <p className="lottery-board-hint">{ strings.validationWarnings }</p> : null }
									</>
								) : null }
							</section>
						</aside>

						<div className="lottery-board-stage" ref={ stageRef }>
							<div className="lottery-board-canvas-head">
								<div>
									<h3>{ strings.canvasTitle }</h3>
									<p>{ strings.canvasHint }</p>
								</div>
								<div className="lottery-board-canvas-meta">
									<span>{ fill( strings.canvasCount, draft.tiles.length ) }</span>
									<span className="lottery-board-segment lottery-board-segment--compact" role="group" aria-label={ strings.arrangement }>
										<button
											type="button"
											className={ 'z' === draft.rules.appearance.arrangement ? 'is-active' : '' }
											aria-pressed={ 'z' === draft.rules.appearance.arrangement }
											onClick={ () => setAppearance( 'arrangement', 'z' ) }
										>
											{ strings.canvasArrangementZ }
										</button>
										<button
											type="button"
											className={ 's' === draft.rules.appearance.arrangement ? 'is-active' : '' }
											aria-pressed={ 's' === draft.rules.appearance.arrangement }
											onClick={ () => setAppearance( 'arrangement', 's' ) }
										>
											{ strings.canvasArrangementS }
										</button>
										<button
											type="button"
											className={ 'spiral' === draft.rules.appearance.arrangement ? 'is-active' : '' }
											aria-pressed={ 'spiral' === draft.rules.appearance.arrangement }
											onClick={ () => setAppearance( 'arrangement', 'spiral' ) }
										>
											{ strings.canvasArrangementSpiral }
										</button>
									</span>
								</div>
							</div>

							{ draft.tiles.length ? (
								<div
									className="lottery-board-canvas"
									data-board-theme={ draft.rules.appearance.theme }
									data-board-radius={ draft.rules.appearance.radius }
									data-board-motion={ draft.rules.animation.style }
									data-board-arrangement={ draft.rules.appearance.arrangement }
									style={ {
										'--lottery-board-columns': String( layoutColumns ),
										'--lottery-board-accent': draft.rules.appearance.accent,
										'--lottery-board-motion-duration': 'none' === draft.rules.animation.style ? '0ms' : draft.rules.animation.duration + 'ms',
									} }
									role="group"
									aria-label={ fill( strings.canvasCount, draft.tiles.length ) }
									onKeyDown={ onBoardKeyDown }
								>
									<div className="lottery-board-rows">
										{ visibleRowGroups.map( ( group ) => (
											<div className="lottery-board-row" key={ group.start }>
												{ group.items.map( ( item ) => {
													const tile = item.tile;
													const tileMeta = meta[ tile.effect_type ] || null;
													const tone = tileMeta ? tileMeta.tone : 'empty';
													const last = draft.tiles.length - 1;
													const flag = 0 === item.index && last === item.index
														? strings.startName + ' / ' + strings.finishName
														: ( 0 === item.index ? strings.startName : ( last === item.index ? strings.finishName : '' ) );
													const summary = previewText( tileMeta, tile.effect_params );
													const rate = rateByIndex[ item.index ];

													return (
														<button
															key={ item.index }
															type="button"
															ref={ ( node ) => {
																if ( node ) {
																	tileRefs.current.set( item.index, node );
																} else {
																	tileRefs.current.delete( item.index );
																}
															} }
															className={ 'lottery-board-tile is-' + tone + ( item.index === selectedIndex ? ' is-selected' : '' ) }
															aria-pressed={ item.index === selectedIndex }
															aria-label={ fill(
																strings.tileAria,
																item.index,
																tile.name || fill( strings.tileFallbackName, item.index ),
																summary
															) }
															tabIndex={ item.index === selectedIndex ? 0 : -1 }
													data-index={ item.index }
													data-effect={ tile.effect_type }
													style={ { gridColumn: item.column, gridRow: 1 } }
													onClick={ () => selectTile( item.index ) }
														>
															<span className="lottery-board-tile__index">{ item.index }</span>
															{ flag ? <span className="lottery-board-tile__flag">{ flag }</span> : null }
															<span className="lottery-board-tile__badge">
																<i className={ 'is-' + tone } aria-hidden="true" />
																{ tileMeta ? tileMeta.badge : '' }
															</span>
															<strong className="lottery-board-tile__name">{ tile.name || fill( strings.tileFallbackName, item.index ) }</strong>
															<span className="lottery-board-tile__meta">{ summary }</span>
															{ undefined !== rate ? (
																<span className="lottery-board-tile__rate">
																	<span className="lottery-board-tile__rate-track">
																		<span className="lottery-board-tile__rate-fill" style={ { width: Math.min( 100, Number( rate ) * 100 ) + '%' } } />
																	</span>
																	<span className="lottery-board-tile__rate-text">{ percent( rate ) }</span>
																</span>
															) : null }
														</button>
													);
												} ) }
											</div>
										) ) }
									</div>
								</div>
							) : (
								<div className="lottery-board-empty">
									<strong>{ strings.emptyBoardTitle }</strong>
									<p>{ strings.emptyBoardHint }</p>
									<button type="button" className="btn btn--primary" onClick={ useStarter }>{ strings.starter }</button>
								</div>
							) }
						</div>

						<aside className="lottery-board-inspector" aria-label={ strings.inspectorTitle }>
							{ selected ? (
								<>
									<div className="lottery-board-inspector__head">
										<span className="lottery-board-inspector__index">{ selectedIndex }</span>
										<div className="lottery-board-inspector__title">
											<p>{ strings.selectedTile }</p>
											<h3>{ selected.name || fill( strings.tileFallbackName, selectedIndex ) }</h3>
										</div>
										{ selectedMeta ? <span className={ 'badge lottery-board-badge is-' + selectedMeta.tone }>{ selectedMeta.label }</span> : null }
									</div>

									<div className="lottery-board-tabs" role="tablist" aria-label={ strings.inspectorTitle }>
										{ tabs.map( ( item ) => (
											<button
												key={ item.id }
												type="button"
												role="tab"
												id={ 'lottery-board-tab-' + item.id }
												aria-selected={ tab === item.id }
												aria-controls={ 'lottery-board-pane-' + item.id }
												className={ tab === item.id ? 'is-active' : '' }
												onClick={ () => setTab( item.id ) }
											>
												{ item.label }
											</button>
										) ) }
									</div>

									{ 'tile' === tab ? (
										<div className="lottery-board-fields" role="tabpanel" id="lottery-board-pane-tile" aria-labelledby="lottery-board-tab-tile">
											<div className="field field--text">
												<div className="field__main">
													<label className="field__label" htmlFor="lottery-board-name">{ strings.tileName }</label>
												</div>
												<div className="field__control">
													<input
														id="lottery-board-name"
														type="text"
														maxLength={ MAX_NAME }
														value={ selected.name }
														onChange={ ( event ) => updateTile( { name: event.target.value } ) }
													/>
												</div>
												<div className="field__notes">
													<p className="field__hint">{ strings.tileNameHint }</p>
												</div>
											</div>

											<div className="field field--select">
												<div className="field__main">
													<label className="field__label" htmlFor="lottery-board-effect">{ strings.tileEffect }</label>
												</div>
												<div className="field__control">
													<select
														id="lottery-board-effect"
														value={ selected.effect_type }
														disabled={ 0 === selectedIndex }
														onChange={ ( event ) => changeEffect( event.target.value ) }
													>
														{ effectOptions.map( ( effect ) => (
															<option key={ effect.type } value={ effect.type }>{ effect.label }</option>
														) ) }
													</select>
												</div>
												<div className="field__notes">
													<p className="field__hint">{ strings.tileEffectHint }</p>
												</div>
											</div>

											{ selectedMeta && selectedMeta.param ? (
												<div className="field field--number">
													<div className="field__main">
														<label className="field__label" htmlFor="lottery-board-param">{ selectedMeta.param.label }</label>
													</div>
													<div className="field__control">
														{ 'tile' === selectedMeta.param.control ? (
															<select
																id="lottery-board-param"
																value={ String( selected.effect_params[ selectedMeta.param.key ] === undefined ? 0 : selected.effect_params[ selectedMeta.param.key ] ) }
																onChange={ ( event ) => changeParam( event.target.value ) }
															>
																{ draft.tiles.map( ( tile, index ) => (
																	<option key={ index } value={ index }>
																		{ fill( strings.tileOption, index, tile.name || fill( strings.tileFallbackName, index ) ) }
																	</option>
																) ) }
															</select>
														) : (
															<input
																id="lottery-board-param"
																type="number"
																min={ selectedMeta.param.min }
																max={ selectedMeta.param.max }
																step={ selectedMeta.param.step }
																value={ String( selected.effect_params[ selectedMeta.param.key ] === undefined ? '' : selected.effect_params[ selectedMeta.param.key ] ) }
																onChange={ ( event ) => changeParam( event.target.value ) }
															/>
														) }
													</div>
													<div className="field__notes">
														<p className="field__hint">{ selectedMeta.param.hint }</p>
													</div>
												</div>
											) : (
												<p className="lottery-board-none">{ strings.noParam }</p>
											) }

											<p className="lottery-board-preview">
												{ strings.previewLabel }：<strong>{ selectedPreview }</strong>
											</p>

											<p className={ 'lottery-board-role' + ( 0 === selectedIndex ? ' is-start' : ( draft.tiles.length - 1 === selectedIndex ? ' is-finish' : '' ) ) }>
												{ 0 === selectedIndex ? strings.tileRoleStart : ( draft.tiles.length - 1 === selectedIndex ? strings.tileRoleFinish : strings.tileRoleNormal ) }
											</p>

											<div className="lottery-board-inspector-actions">
												<button type="button" className="btn btn--ghost btn--small" disabled={ selectedIndex <= 0 } onClick={ () => selectTile( selectedIndex - 1, true ) }>{ strings.prevTile }</button>
												<button type="button" className="btn btn--ghost btn--small" disabled={ selectedIndex >= draft.tiles.length - 1 } onClick={ () => selectTile( selectedIndex + 1, true ) }>{ strings.nextTile }</button>
												<button type="button" className="btn btn--ghost btn--small" disabled={ selectedIndex <= 1 } onClick={ () => moveTile( -1 ) }>{ strings.moveEarlier }</button>
												<button type="button" className="btn btn--ghost btn--small" disabled={ selectedIndex < 1 || selectedIndex >= draft.tiles.length - 1 } onClick={ () => moveTile( 1 ) }>{ strings.moveLater }</button>
												<button type="button" className="btn btn--ghost btn--small" disabled={ draft.tiles.length >= MAX_TILES } onClick={ duplicate }>{ strings.duplicateTile }</button>
												<button type="button" className="btn btn--ghost btn--small" disabled={ selectedIndex <= 0 || draft.tiles.length <= MIN_TILES } onClick={ remove }>{ strings.deleteTile }</button>
											</div>
										</div>
									) : null }

									{ 'appearance' === tab ? (
										<div className="lottery-board-fields" role="tabpanel" id="lottery-board-pane-appearance" aria-labelledby="lottery-board-tab-appearance">
											<p className="lottery-board-note">{ strings.appearanceHint }</p>
											<Segmented
												label={ strings.arrangement }
												value={ draft.rules.appearance.arrangement }
												options={ [
															{ value: 'z', label: strings.arrangementZ },
															{ value: 's', label: strings.arrangementS },
															{ value: 'spiral', label: strings.arrangementSpiral },
														] }
														onChange={ ( value ) => setAppearance( 'arrangement', value ) }
													/>
													<p className="lottery-board-hint">{ 'z' === draft.rules.appearance.arrangement ? strings.arrangementHintZ : ( 's' === draft.rules.appearance.arrangement ? strings.arrangementHintS : strings.arrangementHintSpiral ) }</p>

											<div className="lottery-board-group">
												<span className="lottery-board-label">{ strings.theme }</span>
												<div className="lottery-board-themes" role="group" aria-label={ strings.theme }>
													{ themeOptions.map( ( theme ) => (
														<button
															key={ theme.value }
															type="button"
															className={ 'lottery-board-theme' + ( draft.rules.appearance.theme === theme.value ? ' is-active' : '' ) }
															aria-pressed={ draft.rules.appearance.theme === theme.value }
															onClick={ () => setAppearance( 'theme', theme.value ) }
														>
															<span className={ 'lottery-board-theme__swatch is-' + theme.value } aria-hidden="true" />
															<span>{ theme.label }</span>
														</button>
													) ) }
												</div>
											</div>

											<div className="lottery-board-group">
												<span className="lottery-board-label">{ strings.accent }</span>
												<div className="lottery-board-colors" role="group" aria-label={ strings.accent }>
													{ ACCENT_PRESETS.map( ( accent ) => (
														<button
															key={ accent }
															type="button"
															className={ 'lottery-board-color' + ( draft.rules.appearance.accent.toLowerCase() === accent ? ' is-active' : '' ) }
															style={ { background: accent } }
															aria-label={ accent }
															aria-pressed={ draft.rules.appearance.accent.toLowerCase() === accent }
															onClick={ () => setAppearance( 'accent', accent ) }
														/>
													) ) }
													<input
														type="color"
														className="lottery-board-color-input"
														value={ draft.rules.appearance.accent }
														aria-label={ strings.accentCustom }
														onChange={ ( event ) => setAppearance( 'accent', event.target.value ) }
													/>
												</div>
												<p className="lottery-board-hint">{ strings.accentHint }</p>
											</div>

											<Segmented
												label={ strings.radius }
												value={ draft.rules.appearance.radius }
												options={ radiusOptions }
												onChange={ ( value ) => setAppearance( 'radius', value ) }
											/>
											<p className="lottery-board-note">{ strings.appearanceNote }</p>
										</div>
									) : null }

									{ 'motion' === tab ? (
										<div className="lottery-board-fields" role="tabpanel" id="lottery-board-pane-motion" aria-labelledby="lottery-board-tab-motion">
											<p className="lottery-board-note">{ strings.motionHint }</p>
											<Segmented
												label={ strings.motionStyle }
												value={ draft.rules.animation.style }
												options={ motionOptions }
												onChange={ ( value ) => setAnimation( 'style', value ) }
											/>
											<div className="lottery-board-group">
												<span className="lottery-board-label">{ strings.motionDuration }</span>
												<div className="lottery-board-duration">
													<input
														type="range"
														min="100"
														max="1200"
														step="20"
														value={ draft.rules.animation.duration }
														aria-label={ strings.motionDuration }
														onChange={ ( event ) => setDuration( event.target.value ) }
													/>
													<span className="lottery-board-duration__value">{ draft.rules.animation.duration } { strings.milliseconds }</span>
												</div>
												<p className="lottery-board-hint">{ strings.motionDurationHint }</p>
											</div>
											<p className="lottery-board-note">{ strings.motionNote }</p>
										</div>
									) : null }
								</>
							) : (
								<p className="lottery-board-none">{ strings.inspectorEmpty }</p>
							) }
						</aside>
					</div>

					{ error ? <p className="lottery-board-error" role="alert">{ error }</p> : null }

					{ sim ? (
						<section className="lottery-board-sim" aria-labelledby="lottery-board-sim-title">
							<div className="lottery-board-sim__head">
								<div>
									<h3 id="lottery-board-sim-title">{ strings.simTitle }</h3>
									<p>{ simStale ? strings.simStale : strings.simulateHint }</p>
								</div>
								<button
									type="button"
									className="btn btn--ghost btn--small"
									onClick={ () => {
										setSim( null );
										setSimSignature( '' );
									} }
								>
									{ strings.simClose }
								</button>
							</div>
							<div className="lottery-board-sim__stats">
								<div className="lottery-board-sim__stat"><span>{ strings.simReturn }</span><strong>{ percent( sim.return_rate ) }</strong></div>
								<div className="lottery-board-sim__stat"><span>{ strings.simExpected }</span><strong>{ Number( sim.expected_value || 0 ).toFixed( 2 ) }</strong></div>
								<div className="lottery-board-sim__stat"><span>{ strings.simCost }</span><strong>{ Number( sim.cost || 0 ).toFixed( 2 ) }</strong></div>
								<div className="lottery-board-sim__stat"><span>{ strings.simRolls }</span><strong>{ Number( sim.rolls || 0 ).toLocaleString() }</strong></div>
							</div>
							<div className="lottery-board-sim__bars">
								{ ( sim.distribution || [] ).map( ( row ) => {
									const tile = draft.tiles[ Number( row.index ) ] || {};
									const maxRate = Math.max( ...( sim.distribution || [] ).map( ( item ) => Number( item.rate ) || 0 ), 0.000001 );
									const width = Math.max( 0.5, ( Number( row.rate ) || 0 ) / maxRate * 100 );

									return (
										<div className="lottery-board-sim__bar" key={ row.index }>
											<span className="lottery-board-sim__name">{ tile.name || fill( strings.tileFallbackName, row.index ) }</span>
											<span className="lottery-board-sim__track">
												<span className="lottery-board-sim__fill" style={ { width: width + '%' } } />
											</span>
											<span className="lottery-board-sim__value">{ percent( row.rate ) } · { Number( row.hits || 0 ).toLocaleString() }</span>
										</div>
									);
								} ) }
							</div>
						</section>
					) : (
						<p className="lottery-board-sim-empty">{ strings.simEmpty }</p>
					) }

					<div className="card__savebar">
						<span className="card__savebar-note">{ dirty ? strings.dirty : strings.clean }</span>
						{ dirty ? <button type="button" className="btn btn--ghost" onClick={ discard }>{ strings.discard }</button> : null }
						<button
							type="button"
							className="btn"
							aria-busy={ simBusy ? 'true' : undefined }
							disabled={ simBusy || pending }
							onClick={ simulate }
						>
							<BusyLabel idle={ strings.simulate } active={ strings.simulating } busy={ simBusy } />
						</button>
						<button
							type="button"
							className="btn btn--primary"
							aria-busy={ pending ? 'true' : undefined }
							disabled={ ! dirty }
							onClick={ submit }
						>
							<BusyLabel idle={ strings.save } active={ strings.saving } busy={ pending } />
						</button>
					</div>

					{ notice ? <Prompt notice={ notice } onClose={ () => setDismissed( true ) } returnFocus={ titleRef } /> : null }
				</Card>
			</div>
		</>
	);
}
