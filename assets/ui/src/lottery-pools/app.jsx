/**
 * 独立奖池：轮盘与刮刮乐共用一个奖池，每条奖品的「归属」决定它出现在哪个玩法里。
 *
 * 表单只改浏览器草稿，点「保存奖池」才写库并发布新的概率快照；保存走
 * useActionState（12 §5），pending 交给 BusyLabel，结果交给 Prompt；baseline 由
 * 服务端下发，别人改过就 409 并换成本地最新的那份。
 *
 * 卡密/优惠券不设插件库存：绑定一个子比主题的 `(type, other)` 批次，表单里的
 * 可用数来自主题卡密表的未使用计数；保存与中奖时服务端都会再校验一次。
 */
import { startTransition, useActionState, useMemo, useRef, useState } from 'react';
import { BusyLabel, Card, CheckAll, Field, PageHead, Prompt } from '../shared/ui.jsx';
import { Dialog } from '../shared/Dialog.jsx';
import { errorMessage, promptFor, request } from '../lottery/transport.js';
import Cabinet from '../shared/cabinet/index.jsx';
import { createMediaApi } from '../shared/cabinet/Api.js';

const CARD_PRIZE_TYPES = [ 'zib_card_pass', 'coupon' ];
const COUPON_CARD_TYPES = [ 'coupon', 'vip_coupon' ];
const STOCK_TYPES = [ 'physical', 'virtual' ];
const VALUE_TYPES = [ 'points', 'balance' ];
const AUDIENCES = [ 'both', 'wheel', 'scratch' ];
const AUDIENCE_LABELS = { both: 'audienceBoth', wheel: 'audienceWheel', scratch: 'audienceScratch' };
const TYPE_LABELS = {
	none: 'typeNone',
	points: 'typePoints',
	balance: 'typeBalance',
	zib_card_pass: 'typeCard',
	coupon: 'typeCard',
	physical: 'typePhysical',
	virtual: 'typeVirtual',
};
const CARD_TYPE_LABELS = {
	coupon: 'cardTypeCoupon',
	vip_coupon: 'cardTypeVipCoupon',
	custom: 'cardTypeCustom',
	balance_charge: 'cardTypeBalance',
	points_exchange: 'cardTypePoints',
	vip_exchange: 'cardTypeVip',
};
// The picker collapses 卡密 and 优惠券 into one option; the bound batch decides the
// stored prize_type.
const TYPE_OPTIONS = [ 'none', 'points', 'balance', 'card', 'virtual', 'physical' ];

let uidSeed = 0;

/**
 * React needs a key that survives reordering; database ids only exist after a save.
 *
 * @return {string}
 */
function nextUid() {
	uidSeed += 1;

	return 'pool-row-' + uidSeed;
}

function withUids( items ) {
	return ( items || [] ).map( ( item ) => ( { ...item, uid: item.id ? 'id-' + item.id : nextUid() } ) );
}

function isCardPrize( type ) {
	return CARD_PRIZE_TYPES.includes( type );
}

function uiType( type ) {
	return isCardPrize( type ) ? 'card' : type;
}

function typeLabel( strings, type ) {
	return strings[ TYPE_LABELS[ type ] ] || type;
}

function cardTypeLabel( strings, type ) {
	return strings[ CARD_TYPE_LABELS[ type ] ] || type;
}

function auditGameLabel( strings, game ) {
	const name = String( game || 'shared' );
	const key  = 'auditGame' + name.charAt( 0 ).toUpperCase() + name.slice( 1 );

	return strings[ key ] || name;
}

/**
 * Fill `{name}` placeholders in payload copy.
 *
 * @param {string} template Payload string.
 * @param {Object} vars     Values.
 * @return {string}
 */
function fill( template, vars ) {
	return String( template || '' ).replace( /\{(\w+)\}/g, ( match, key ) => (
		undefined === vars[ key ] ? match : String( vars[ key ] )
	) );
}

function blank() {
	return {
		uid: nextUid(),
		id: 0,
		name: '',
		image_url: '',
		prize_type: 'points',
		prize_value: 10,
		audience: 'both',
		weight: 1,
		per_user_limit: 0,
		sort_order: 0,
		status: 1,
		stock_total: -1,
		stock_remaining: -1,
		virtual_instructions: '',
		card_type: '',
		inventory_key: '',
	};
}

/**
 * Strip the client-only key before the draft goes to the server.
 *
 * @param {object} item Draft row.
 * @return {object}
 */
function wire( item ) {
	const { uid, ...rest } = item;

	return rest;
}

/**
 * 奖品图片：URL 输入 + 媒体库选择。媒体库按需加载，见 shared/media.js。
 *
 * @param {object} props Props.
 * @return {JSX.Element}
 */
function ImageField( { form, change, strings, onPick } ) {
	return (
		<div className="field field--url field--w-url">
			<div className="field__main">
				<label className="field__label" htmlFor="pool-image">{ strings.image }</label>
			</div>
			<div className="field__control field__row">
				<input
					id="pool-image"
					name="prize[image_url]"
					type="url"
					placeholder={ strings.imagePlaceholder }
					value={ form.image_url }
					aria-describedby="pool-image-hint"
					onChange={ ( event ) => change( 'image_url', event.target.value ) }
				/>
				<button type="button" className="btn" onClick={ onPick }>{ strings.imageChoose }</button>
				{ form.image_url ? (
					<button type="button" className="btn btn--ghost" onClick={ () => change( 'image_url', '' ) }>{ strings.imageRemove }</button>
				) : null }
			</div>
			<div className="field__notes">
				<p className="field__hint" id="pool-image-hint">{ strings.imageHint }</p>
			</div>
		</div>
	);
}

/**
 * 主题库存批次：一个下拉写两个字段（card_type + inventory_key）。
 *
 * 选项与可用数来自主题卡密表的实时分组；下面一行给出所选批次的可用/总数，
 * 并提供一次手动刷新（保存与中奖时服务端还会再校验）。
 */
function CardStockField( { form, strings, stocks, occupied, foreign, busy, error, onChange, onRefresh } ) {
	const value   = form.card_type && form.inventory_key ? form.card_type + '|' + form.inventory_key : '';
	const current = stocks.find( ( stock ) => stock.type === form.card_type && stock.key === form.inventory_key );
	const ownKey  = form.card_type && form.inventory_key ? form.card_type + '|' + form.inventory_key : '';
	const takenBy = foreign.get( ownKey );

	return (
		<div className="field field--select field--card-stock">
			<div className="field__main">
				<label className="field__label" htmlFor="pool-card-stock">{ strings.cardStock }</label>
			</div>
			<div className="field__control">
				<select
					id="pool-card-stock"
					name="prize[card_stock]"
					value={ value }
					aria-describedby="pool-card-stock-hint"
					onChange={ ( event ) => onChange( event.target.value ) }
				>
					<option value="">{ strings.cardStockEmpty }</option>
					{ stocks.map( ( stock ) => {
						const key   = stock.type + '|' + stock.key;
						const owner = occupied.get( key );
						const used  = owner && ! owner.self;

						return (
							<option key={ key } value={ key } disabled={ used }>
								{ fill( strings.cardStockOption, {
									type: cardTypeLabel( strings, stock.type ),
									key: stock.key,
									available: stock.available,
								} ) + ( used ? ' · ' + fill( strings.cardStockTaken, { name: owner.name } ) : '' ) }
							</option>
						);
					} ) }
					{ value && ! current ? (
						<option value={ value }>
							{ cardTypeLabel( strings, form.card_type ) + ' / ' + form.inventory_key + ' / ' + strings.cardStockMissing }
						</option>
					) : null }
				</select>
			</div>
			<div className="field__notes lottery-stock-notes">
				<p className="field__hint" id="pool-card-stock-hint">
					{ current
						? ( Number( current.available ) > 0
							? fill( strings.cardStockLive, { available: current.available, total: current.total } )
							: fill( strings.cardStockExhausted, { total: current.total } ) )
						: strings.cardStockHint }
				</p>
				{ current ? (
					<button type="button" className="btn btn--ghost btn--small" disabled={ busy } onClick={ onRefresh }>
						{ busy ? strings.cardStockRefreshing : strings.cardStockRefresh }
					</button>
				) : null }
				{ takenBy ? (
					<p className="field__hint is-warn" role="alert">
						{ fill( strings.cardStockTakenHint, { name: takenBy.name } ) }
					</p>
				) : null }
				{ error ? <p className="field__hint is-warn" role="alert">{ error }</p> : null }
			</div>
		</div>
	);
}

function PoolWorkspace( { card, rest, strings, look, policy, mediaStrings, expand, mediaIcons } ) {
	const initial = card.pool || { items: [], baseline: '', summary: {}, stocks: [] };
	const [ pool, setPool ] = useState( initial );
	const [ items, setItems ] = useState( withUids( initial.items ) );
	const [ saved, setSaved ] = useState( withUids( initial.items ) );
	const [ form, setForm ] = useState( blank() );
	const [ editing, setEditing ] = useState( -1 );
	const [ toggling, setToggling ] = useState( 0 );
	const [ formError, setFormError ] = useState( '' );
	const [ actionError, setActionError ] = useState( '' );
	const [ stockBusy, setStockBusy ] = useState( false );
	const [ stockError, setStockError ] = useState( '' );
	const [ auditOpen, setAuditOpen ] = useState( false );
	const [ auditBusy, setAuditBusy ] = useState( false );
	const [ auditError, setAuditError ] = useState( '' );
	const [ mediaPickOpen, setMediaPickOpen ] = useState( false );
	const [ dismissed, setDismissed ] = useState( true );
	const [ selected, setSelected ] = useState( () => new Set() );
	const [ batchBusy, setBatchBusy ] = useState( '' );
	const [ bulkConfirm, setBulkConfirm ] = useState( null );
	const mediaApi = useMemo(
		() => createMediaApi( { rest: ( rest && rest.media ) || {}, nonce: ( rest && rest.nonce ) || '' } ),
		[ rest ]
	);

	const apply = ( data ) => {
		if ( ! data ) {
			return;
		}

		setPool( ( current ) => ( { ...current, ...data, stocks: data.stocks || current.stocks || [] } ) );
		setItems( withUids( data.items ) );
		setSaved( withUids( data.items ) );
		// uids are rebuilt from the server rows, so any selection would dangle.
		setSelected( new Set() );
	};

	const [ state, saveAction, pending ] = useActionState( async ( _previous, payload ) => {
		const result = await request( rest.pools.draft, rest.nonce, 'POST', payload );

		if ( result.ok && result.payload && result.payload.data ) {
			apply( result.payload.data );

			return { notice: promptFor( strings, 'ok', strings.saved, strings.saved ) };
		}

		if ( 409 === result.status && result.payload && result.payload.data ) {
			apply( result.payload.data );

			return { notice: promptFor( strings, 'warn', strings.conflict, strings.conflict ) };
		}

		return { error: errorMessage( result, strings ) };
	}, null );

	const titleRef = useRef( null );
	const auditRef = useRef( null );
	const bulkDeleteRef = useRef( null );
	const dirty = JSON.stringify( items.map( wire ) ) !== JSON.stringify( saved.map( wire ) );
	const wheelWeight = items.reduce( ( sum, item ) => [ 'both', 'wheel' ].includes( item.audience ) ? sum + Number( item.weight || 0 ) : sum, 0 );
	const scratchWeight = items.reduce( ( sum, item ) => [ 'both', 'scratch' ].includes( item.audience ) ? sum + Number( item.weight || 0 ) : sum, 0 );
	const percent = ( value, total ) => total > 0 ? ( ( Number( value || 0 ) / total ) * 100 ).toFixed( 2 ) + '%' : '—';
	const error = state && state.error ? state.error : '';
	const notice = state && state.notice && ! dismissed ? state.notice : null;
	const stocks = pool.stocks || [];
	const bindings = pool.bindings || [];
	const game = pool.game || 'shared';
	const foreignOwners = new Map();
	bindings.forEach( ( binding ) => {
		if ( String( binding.pool_game || '' ) === String( game ) ) {
			return;
		}
		const key = binding.type + '|' + binding.key;
		if ( ! foreignOwners.has( key ) ) {
			foreignOwners.set( key, { name: binding.name } );
		}
	} );
	const duplicateGroups = ( () => {
		const grouped = new Map();
		bindings.forEach( ( binding ) => {
			const key = binding.type + '|' + binding.key;
			const rows = grouped.get( key ) || [];
			rows.push( binding );
			grouped.set( key, rows );
		} );

		return Array.from( grouped.entries() )
			.filter( ( [, rows ] ) => rows.length > 1 )
			.map( ( [ key, rows ] ) => ( { key, rows } ) );
	} )();

	const refreshBindings = async () => {
		if ( auditBusy ) {
			return;
		}

		setAuditBusy( true );
		setAuditError( '' );
		const result = await request( rest.pools.url, rest.nonce, 'GET' );
		setAuditBusy( false );

		if ( ! result.ok || ! result.payload || ! result.payload.data ) {
			setAuditError( strings.auditFailed );

			return;
		}

		setPool( ( current ) => ( { ...current, bindings: result.payload.data.bindings || [] } ) );
	};

	const openAudit = () => {
		setAuditOpen( true );
		refreshBindings();
	};

	const change = ( key, value ) => {
		setFormError( '' );

		setForm( ( current ) => {
			// 「奖品类型」把卡密与优惠券合成一个选项；真正入库的类型由所选批次决定。
			if ( 'prize_type' === key ) {
				if ( 'card' === value ) {
					return {
						...current,
						prize_type: COUPON_CARD_TYPES.includes( current.card_type ) ? 'coupon' : 'zib_card_pass',
					};
				}

				return { ...current, prize_type: value };
			}

			// 「主题库存批次」一个下拉写两个字段：card_type 与 inventory_key。
			if ( 'card_stock' === key ) {
				const parts = String( value ).split( '|' );

				return {
					...current,
					card_type: parts[ 0 ] || '',
					inventory_key: parts[ 1 ] || '',
					prize_type: COUPON_CARD_TYPES.includes( parts[ 0 ] ) ? 'coupon' : 'zib_card_pass',
				};
			}

			return { ...current, [ key ]: value };
		} );
	};

	const chooseImage = () => setMediaPickOpen( true );

	const applyDraft = () => {
		if ( ! String( form.name || '' ).trim() ) {
			setFormError( strings.nameRequired );

			return;
		}
		if ( 'card' === uiType( form.prize_type ) && ! ( form.card_type && form.inventory_key ) ) {
			setFormError( strings.cardStockRequired );

			return;
		}
		if ( 'card' === uiType( form.prize_type ) ) {
			const local = items.find( ( item, index ) => (
				index !== editing
				&& isCardPrize( item.prize_type )
				&& item.card_type === form.card_type
				&& item.inventory_key === form.inventory_key
			) );
			const taken = local
				? { name: local.name }
				: foreignOwners.get( form.card_type + '|' + form.inventory_key );
			if ( taken ) {
				setFormError( fill( strings.cardStockTakenHint, { name: taken.name } ) );

				return;
			}
		}

		const original = editing >= 0 ? items[ editing ] : null;
		const row      = { ...form, name: String( form.name ).trim() };
		if ( ! STOCK_TYPES.includes( row.prize_type ) ) {
			row.stock_total = -1;
			row.stock_remaining = -1;
		} else {
			// 改投放数量时保留已发放数：剩余 = 新投放量 − 已发放，避免把旧的
			// remaining（99）原样带到新 total（10）上，显示成 99/10。
			const issued = original && STOCK_TYPES.includes( original.prize_type )
				? Math.max( 0, Number( original.stock_total ) - Number( original.stock_remaining ) )
				: 0;
			const total  = Number( row.stock_total );
			if ( total >= 0 && total < issued ) {
				setFormError( fill( strings.stockBelowIssued, { issued } ) );

				return;
			}
			row.stock_remaining = total < 0 ? -1 : Math.max( 0, total - issued );
		}

		setItems( ( current ) => (
			editing >= 0
				? current.map( ( item, index ) => ( index === editing ? row : item ) )
				: [ ...current, row ]
		) );
		setForm( blank() );
		setEditing( -1 );
		setFormError( '' );
	};

	const edit = ( index ) => {
		setEditing( index );
		setForm( { ...blank(), uid: items[ index ].uid, ...items[ index ] } );
		setFormError( '' );
	};

	const cancel = () => {
		setEditing( -1 );
		setForm( blank() );
		setFormError( '' );
	};

	const remove = ( index ) => {
		const removedUid = items[ index ] ? items[ index ].uid : '';
		setItems( ( current ) => current.filter( ( _, i ) => i !== index ) );
		if ( removedUid ) {
			setSelected( ( current ) => {
				const next = new Set( current );
				next.delete( removedUid );

				return next;
			} );
		}

		if ( editing === index ) {
			cancel();
		} else if ( editing > index ) {
			setEditing( editing - 1 );
		}
	};

	const submit = () => {
		if ( pending ) {
			return;
		}

		setDismissed( false );
		// React 19 warns when an action returned by useActionState is called outside
		// a transition, and pending would not update (12 §5).
		startTransition( () => {
			saveAction( { items: items.map( wire ), baseline: pool.baseline } );
		} );
	};

	const refreshStocks = async () => {
		if ( stockBusy ) {
			return;
		}

		setStockBusy( true );
		setStockError( '' );
		const result = await request( rest.pools.url, rest.nonce, 'GET' );
		setStockBusy( false );

		if ( ! result.ok || ! result.payload || ! result.payload.data ) {
			setStockError( strings.cardStockRefreshFailed );

			return;
		}

		const next = result.payload.data.stocks || [];
		const map  = new Map( next.map( ( stock ) => [ stock.type + '|' + stock.key, stock ] ) );
		const patch = ( list ) => list.map( ( item ) => {
			if ( ! isCardPrize( item.prize_type ) || ! item.card_type ) {
				return item;
			}

			const stock = map.get( item.card_type + '|' + item.inventory_key );
			if ( ! stock ) {
				return item;
			}
			const plugin = Number( item.stock_remaining );

			return {
				...item,
				theme_stock_remaining: Number( stock.available ),
				theme_stock_total: Number( stock.total ),
				effective_stock_remaining: plugin < 0
					? Number( stock.available )
					: Math.min( Math.max( 0, plugin ), Number( stock.available ) ),
			};
		} );

		const patched = patch( items );
		setPool( ( current ) => ( { ...current, stocks: next } ) );
		setItems( patched );
		// With unsaved edits the baseline must stay at the last saved draft;
		// otherwise the dirty marker compares the new stock snapshot against
		// edited rows and can lie. With no edits both sides move together.
		if ( ! dirty ) {
			setSaved( patched );
		}
	};

	const toggle = async ( item ) => {
		if ( ! item.id || toggling ) {
			return;
		}

		setActionError( '' );
		setToggling( item.id );
		const result = await request( rest.pools.toggle, rest.nonce, 'POST', {
			id: item.id,
			enabled: ! Number( item.status ),
			baseline: pool.baseline,
		} );
		setToggling( 0 );

		if ( result.ok && result.payload && result.payload.data ) {
			apply( result.payload.data );

			return;
		}

		if ( 409 === result.status && result.payload && result.payload.data ) {
			apply( result.payload.data );
		}
		setActionError( errorMessage( result, strings ) || strings.toggleFailed );
	};

	const selectRow = ( uid, on ) => {
		setSelected( ( current ) => {
			const next = new Set( current );
			if ( on ) {
				next.add( uid );
			} else {
				next.delete( uid );
			}

			return next;
		} );
	};

	const selectAll = ( on ) => setSelected( on ? new Set( items.map( ( item ) => item.uid ) ) : new Set() );
	const clearSelection = () => setSelected( new Set() );

	const batchToggle = async ( enabled ) => {
		if ( batchBusy || pending || toggling || dirty || selectedHasDraft || ! selectedIds.length ) {
			return;
		}

		setActionError( '' );
		setBatchBusy( enabled ? 'enable' : 'disable' );
		const result = await request( rest.pools.toggleBatch, rest.nonce, 'POST', {
			ids: selectedIds,
			enabled,
			baseline: pool.baseline,
		} );
		setBatchBusy( '' );

		if ( result.ok && result.payload && result.payload.data ) {
			apply( result.payload.data );

			return;
		}

		if ( 409 === result.status && result.payload && result.payload.data ) {
			apply( result.payload.data );
		}
		setActionError( errorMessage( result, strings ) || strings.bulkToggleFailed );
	};

	const askBulkDelete = () => {
		if ( ! selectedRows.length || batchBusy ) {
			return;
		}

		setBulkConfirm( { uids: selectedRows.map( ( item ) => item.uid ) } );
	};

	const confirmBulkDelete = () => {
		if ( ! bulkConfirm || ! bulkConfirm.uids.length ) {
			setBulkConfirm( null );

			return;
		}

		const uids = new Set( bulkConfirm.uids );
		const editingUid = editing >= 0 && items[ editing ] ? items[ editing ].uid : '';
		const removedBefore = editing >= 0 ? items.slice( 0, editing ).filter( ( item ) => uids.has( item.uid ) ).length : 0;

		setItems( items.filter( ( item ) => ! uids.has( item.uid ) ) );
		if ( editingUid && uids.has( editingUid ) ) {
			setEditing( -1 );
			setForm( blank() );
			setFormError( '' );
		} else if ( editing >= 0 ) {
			setEditing( editing - removedBefore );
		}
		setSelected( ( current ) => {
			const next = new Set( current );
			uids.forEach( ( uid ) => next.delete( uid ) );

			return next;
		} );
		setBulkConfirm( null );
	};

	const summary = pool.summary || {};
	const selectedRows = items.filter( ( item ) => selected.has( item.uid ) );
	const selectedIds = selectedRows.filter( ( item ) => Number( item.id ) > 0 ).map( ( item ) => Number( item.id ) );
	const selectedHasDraft = selectedRows.some( ( item ) => ! Number( item.id ) );
	const allSelected = items.length > 0 && selectedRows.length === items.length;
	const someSelected = selectedRows.length > 0 && ! allSelected;
	const bulkBlocked = Boolean( pending ) || Boolean( batchBusy ) || Boolean( toggling );
	const bulkToggleDisabled = ! selectedIds.length || bulkBlocked || dirty || selectedHasDraft;
	// 草稿里只要有未保存的行，dirty 就为真；selectedHasDraft 只是兜底，
	// 两种情况下能给出的建议相同 —— 先保存或撤销，再批量启停。
	const bulkNote = selectedRows.length && ( dirty || selectedHasDraft ) ? strings.bulkNeedsClean : '';
	const isCard  = 'card' === uiType( form.prize_type );
	const showValue = VALUE_TYPES.includes( form.prize_type );
	const showStock = STOCK_TYPES.includes( form.prize_type );
	const showInstructions = 'virtual' === form.prize_type;
	const hasDynamic = isCard || showValue || showStock;
	const editingOriginal = editing >= 0 ? items[ editing ] : null;
	const editingIssued   = editingOriginal && STOCK_TYPES.includes( editingOriginal.prize_type )
		? Math.max( 0, Number( editingOriginal.stock_total ) - Number( editingOriginal.stock_remaining ) )
		: 0;
	const occupied = new Map();
	items.forEach( ( item ) => {
		if ( ! isCardPrize( item.prize_type ) || ! item.card_type ) {
			return;
		}
		occupied.set( item.card_type + '|' + item.inventory_key, {
			name: item.name,
			self: Number( item.id ) > 0 && Number( item.id ) === Number( form.id ),
		} );
	} );
	foreignOwners.forEach( ( value, key ) => {
		const local = occupied.get( key );
		occupied.set( key, {
			name: local ? local.name : value.name,
			self: local ? local.self : false,
			foreign: true,
		} );
	} );

	const typeField = {
		key: 'prize_type',
		id: 'pool-type',
		label: strings.type,
		type: 'select',
		width: 'fit',
		hint_after: true,
		options: TYPE_OPTIONS.map( ( value ) => ( {
			value,
			label: 'card' === value ? strings.typeCard : ( strings[ TYPE_LABELS[ value ] ] || value ),
		} ) ),
	};

	const dynamicField = isCard ? (
		<CardStockField
			key="card-stock"
			form={ form }
			strings={ strings }
			stocks={ stocks }
			occupied={ occupied }
			foreign={ foreignOwners }
			busy={ stockBusy }
			error={ stockError }
			onChange={ ( value ) => change( 'card_stock', value ) }
			onRefresh={ refreshStocks }
		/>
	) : showValue ? (
		<Field
			key="prize-value"
			field={ {
				key: 'prize_value',
				id: 'pool-value',
				label: strings.value,
				type: 'number',
				width: 'fit',
				hint: strings.valueHint,
				hint_after: true,
				min: '0',
				step: '0.01',
				name: 'prize[prize_value]',
			} }
			value={ form.prize_value }
			onChange={ change }
		/>
	) : showStock ? (
		<Field
			key="prize-stock"
			field={ {
				key: 'stock_total',
				id: 'pool-stock',
				label: strings.stockTotal,
				type: 'number',
				width: 'fit',
				hint: editingIssued > 0
					? fill( strings.stockHintIssued, { issued: editingIssued } )
					: strings.stockHint,
				hint_after: true,
				min: '-1',
				name: 'prize[stock_total]',
			} }
			value={ form.stock_total }
			onChange={ change }
		/>
	) : null;

	const weightField = (
		<Field
			key="weight"
			field={ {
				key: 'weight',
				id: 'pool-weight',
				label: strings.weight,
				type: 'number',
				width: 'fit',
				hint: strings.weightHint,
				hint_after: true,
				min: '1',
				name: 'prize[weight]',
			} }
			value={ form.weight }
			onChange={ change }
		/>
	);

	return (
		<Card
			card={ card }
			titleRef={ titleRef }
			actions={ (
				<button ref={ auditRef } type="button" className="btn btn--ghost" onClick={ openAudit }>
					{ strings.auditOpen + ( duplicateGroups.length ? ' · ' + duplicateGroups.length : '' ) }
				</button>
			) }
		>
			<p className="lottery-statline">
				<span>{ strings.summaryItems } <strong>{ summary.item_count ?? 0 }</strong></span>
				<span>{ strings.summaryWeightWheel } <strong>{ wheelWeight }</strong></span>
				<span>{ strings.summaryWeightScratch } <strong>{ scratchWeight }</strong></span>
				<span>{ strings.summaryStock } <strong>{ summary.effective_stock ?? 0 }</strong></span>
				<span>{ dirty ? strings.dirty : strings.clean }</span>
				{ duplicateGroups.length ? (
					<span className="is-warn">{ fill( strings.auditCount, { count: duplicateGroups.length } ) }</span>
				) : null }
			</p>

			<section className="lottery-poolform" aria-labelledby="pool-form-title">
				<header className="lottery-poolform__head">
					<h3 id="pool-form-title">{ editing >= 0 ? strings.formEdit : strings.formAdd }</h3>
					<p>{ strings.formHint }</p>
				</header>

				<div className="lottery-fieldgrid lottery-fieldgrid--rows">
					<div className="lottery-fieldrow">
						<Field
							field={ {
								key: 'name',
								id: 'pool-name',
								label: strings.name,
								type: 'text',
								width: 'short',
								name: 'prize[name]',
							} }
							value={ form.name }
							onChange={ change }
						/>
						<Field field={ { ...typeField, name: 'prize[prize_type]' } } value={ uiType( form.prize_type ) } onChange={ change } />
					</div>

					<div className="lottery-fieldrow">
						<ImageField form={ form } change={ change } strings={ strings } onPick={ chooseImage } />
						<Field
							field={ {
								key: 'audience',
								id: 'pool-audience',
								label: strings.audience,
								type: 'select',
								width: 'fit',
								hint: strings.audienceHint,
								hint_after: true,
								name: 'prize[audience]',
								options: AUDIENCES.map( ( value ) => ( { value, label: strings[ AUDIENCE_LABELS[ value ] ] || value } ) ),
							} }
							value={ form.audience }
							onChange={ change }
						/>
					</div>

					<div className="lottery-fieldrow">
						{ hasDynamic ? dynamicField : null }
						{ weightField }
					</div>

					<div className="lottery-fieldrow">
						<Field
							field={ {
								key: 'per_user_limit',
								id: 'pool-limit',
								label: strings.limit,
								type: 'number',
								width: 'fit',
								hint: strings.limitHint,
								hint_after: true,
								min: '0',
								name: 'prize[per_user_limit]',
							} }
							value={ form.per_user_limit }
							onChange={ change }
						/>
						<Field
							field={ {
								key: 'sort_order',
								id: 'pool-sort',
								label: strings.sort,
								type: 'number',
								width: 'fit',
								min: '-1000',
								name: 'prize[sort_order]',
							} }
							value={ form.sort_order }
							onChange={ change }
						/>
					</div>

					<div className="lottery-fieldrow">
						<div className="field field--toggle">
							<div className="field__main">
								<label className="field__label" htmlFor="pool-status">{ strings.enableItem }</label>
							</div>
							<div className="field__control">
								<label className="check is-switch">
									<input
										id="pool-status"
										className="is-switch"
										type="checkbox"
										checked={ Boolean( Number( form.status ) ) }
										onChange={ ( event ) => change( 'status', event.target.checked ? 1 : 0 ) }
									/>
									<span className="check__text">{ strings.enable }</span>
								</label>
							</div>
						</div>
					</div>

					{ showInstructions ? (
						<div className="lottery-fieldrow">
							<Field
								field={ {
									key: 'virtual_instructions',
									id: 'pool-instructions',
									label: strings.instructions,
									type: 'textarea',
									full: true,
									rows: '3',
									hint: strings.instructionsHint,
									hint_after: true,
									name: 'prize[virtual_instructions]',
								} }
								value={ form.virtual_instructions }
								onChange={ change }
							/>
						</div>
					) : null }
				</div>

				<div className="lottery-poolform__actions">
					<button type="button" className="btn btn--primary" onClick={ applyDraft }>
						{ editing >= 0 ? strings.updateDraft : strings.apply }
					</button>
					{ editing >= 0 ? (
						<button type="button" className="btn btn--ghost" onClick={ cancel }>
							{ strings.cancelEdit }
						</button>
					) : null }
					<p className="lottery-note">{ strings.applyHint }</p>
				</div>

				{ formError ? <p className="lottery-note lottery-note--error" role="alert">{ formError }</p> : null }
			</section>

			<section className="lottery-pooldetail" aria-labelledby="pool-detail-title">
				<header className="lottery-pooldetail__head">
					<h3 id="pool-detail-title">{ strings.detailTitle }</h3>
					<p>{ strings.detailHint }</p>
				</header>

				{ items.length ? (
					<div className="lottery-bulk" role="toolbar" aria-label={ strings.bulkToolbar }>
						<CheckAll
							checked={ allSelected }
							indeterminate={ someSelected }
							label={ strings.selectAll }
							disabled={ Boolean( batchBusy ) }
							onChange={ selectAll }
						/>
						<span className="lottery-bulk__count" role="status" aria-live="polite">
							{ fill( strings.selectedCount, { count: selectedRows.length } ) }
						</span>
						<div className="lottery-bulk__actions">
							<button
								type="button"
								className="btn btn--ghost btn--small"
								aria-busy={ 'enable' === batchBusy ? 'true' : undefined }
								disabled={ bulkToggleDisabled || ( Boolean( batchBusy ) && 'enable' !== batchBusy ) }
								onClick={ () => batchToggle( true ) }
							>
								<BusyLabel idle={ strings.bulkEnable } active={ strings.bulkBusy } busy={ 'enable' === batchBusy } />
							</button>
							<button
								type="button"
								className="btn btn--ghost btn--small"
								aria-busy={ 'disable' === batchBusy ? 'true' : undefined }
								disabled={ bulkToggleDisabled || ( Boolean( batchBusy ) && 'disable' !== batchBusy ) }
								onClick={ () => batchToggle( false ) }
							>
								<BusyLabel idle={ strings.bulkDisable } active={ strings.bulkBusy } busy={ 'disable' === batchBusy } />
							</button>
							<button
								ref={ bulkDeleteRef }
								type="button"
								className="btn btn--ghost btn--small"
								disabled={ ! selectedRows.length || Boolean( batchBusy ) || Boolean( pending ) }
								onClick={ askBulkDelete }
							>
								{ strings.bulkDelete }
							</button>
							<button
								type="button"
								className="btn btn--ghost btn--small"
								disabled={ ! selectedRows.length || Boolean( batchBusy ) || Boolean( pending ) }
								onClick={ clearSelection }
							>
								{ strings.bulkClear }
							</button>
						</div>
					</div>
				) : null }

				{ bulkNote ? <p className="lottery-note lottery-note--warn" role="status">{ bulkNote }</p> : null }

				{ ! items.length ? (
					<p className="lottery-note">{ strings.empty }</p>
				) : (
					<div className="table-scroll">
						<table className="table table--responsive lottery-pool-table">
							<thead>
								<tr>
									<th scope="col" className="lottery-pool-table__pick"><span className="screen-reader-text">{ strings.selectColumn }</span></th>
									<th scope="col">{ strings.colId }</th>
									<th scope="col">{ strings.colName }</th>
									<th scope="col">{ strings.colType }</th>
									<th scope="col">{ strings.colAmount }</th>
									<th scope="col">{ strings.colAudience }</th>
									<th scope="col">{ strings.colStock }</th>
									<th scope="col">{ strings.colWeight }</th>
									<th scope="col">{ strings.colStatus }</th>
									<th scope="col">{ strings.colActions }</th>
								</tr>
							</thead>
							<tbody>
								{ items.map( ( item, index ) => {
									const card = isCardPrize( item.prize_type );

									const isSelected = selected.has( item.uid );
									const rowClass = [ editing === index ? 'is-editing' : '', isSelected ? 'is-selected' : '' ].filter( Boolean ).join( ' ' );

									return (
										<tr key={ item.uid } className={ rowClass || undefined }>
											<td className="lottery-pool-table__pick" data-label="">
												<input
													type="checkbox"
													checked={ isSelected }
													disabled={ Boolean( batchBusy ) }
													aria-label={ fill( strings.selectRow, { name: item.name } ) }
													onChange={ ( event ) => selectRow( item.uid, event.target.checked ) }
												/>
											</td>
											<td data-label={ strings.colId }>{ item.id || '—' }</td>
											<td data-label={ strings.colName }>{ item.name }</td>
											<td data-label={ strings.colType }>{ typeLabel( strings, item.prize_type ) }</td>
											<td data-label={ strings.colAmount }>
												{ VALUE_TYPES.includes( item.prize_type ) ? String( item.prize_value ) : '—' }
											</td>
											<td data-label={ strings.colAudience }>{ strings[ AUDIENCE_LABELS[ item.audience ] || 'audienceBoth' ] }</td>
											<td data-label={ strings.colStock }>
												{ card ? (
													<>
														<span>{ fill( strings.stockThemeLive, { available: Math.max( 0, Number( item.theme_stock_remaining ?? 0 ) ) } ) }</span>
														<span className="lottery-note">
															{ item.card_type && item.inventory_key
																? cardTypeLabel( strings, item.card_type ) + ' · ' + item.inventory_key
																: strings.stockNoBatch }
														</span>
														{ Number( item.stock_remaining ) >= 0 ? (
															<span className="lottery-note">{ fill( strings.stockLegacyCap, { plugin: item.stock_remaining } ) }</span>
														) : null }
													</>
												) : (
													<>
														<span>{ Number( item.stock_total ) < 0 ? strings.unlimited : item.stock_remaining + ' / ' + item.stock_total }</span>
														{ Number( item.stock_total ) >= 0 && Number( item.stock_total ) - Number( item.stock_remaining ) > 0 ? (
															<span className="lottery-note">
																{ fill( strings.stockIssued, { issued: Number( item.stock_total ) - Number( item.stock_remaining ) } ) }
															</span>
														) : null }
													</>
												) }
											</td>
											<td data-label={ strings.colWeight }>
												{ item.weight }
												<span className="lottery-note">
													{ [ 'both', 'wheel' ].includes( item.audience ) ? fill( strings.probWheel, { value: percent( item.weight, wheelWeight ) } ) : null }
													{ 'both' === item.audience ? ' · ' : null }
													{ [ 'both', 'scratch' ].includes( item.audience ) ? fill( strings.probScratch, { value: percent( item.weight, scratchWeight ) } ) : null }
												</span>
											</td>
											<td data-label={ strings.colStatus }>
												<span className={ 'lottery-status' + ( Number( item.status ) ? ' is-on' : '' ) }>
													{ Number( item.status ) ? strings.enable : strings.disable }
												</span>
											</td>
											<td data-label={ strings.colActions }>
												<div className="lottery-cell-actions">
													<button type="button" className="btn btn--ghost btn--small" onClick={ () => edit( index ) }>
														{ strings.edit }
													</button>
													{ item.id ? (
														<button
															type="button"
															className="btn btn--ghost btn--small"
															disabled={ Boolean( toggling ) || dirty }
															onClick={ () => toggle( item ) }
														>
															{ Number( item.status ) ? strings.disable : strings.enable }
														</button>
													) : null }
													<button type="button" className="btn btn--ghost btn--small" onClick={ () => remove( index ) }>
														{ strings.remove }
													</button>
												</div>
											</td>
										</tr>
									);
								} ) }
							</tbody>
						</table>
					</div>
				) }
			</section>

			{ ! items.length && saved.length ? (
				<p className="lottery-note" role="status">{ strings.lastItemHint }</p>
			) : null }

			{ error || actionError ? <p className="lottery-note" role="alert">{ error || actionError }</p> : null }

			<div className="card__savebar">
				<span className="card__savebar-note">{ dirty ? strings.dirty : strings.clean }</span>
				<button
					type="button"
					className="btn btn--primary"
					aria-busy={ pending ? 'true' : undefined }
					disabled={ ! dirty || ! items.length }
					onClick={ submit }
				>
					<BusyLabel idle={ strings.save } active={ strings.saving } busy={ pending } />
				</button>
			</div>

			{ mediaPickOpen ? (
				<Cabinet
					api={ mediaApi }
					surface="picker"
					pickMimePrefixes={ [ 'image/' ] }
					strings={ mediaStrings || strings }
					look={ look }
					icons={ mediaIcons || null }
					settings={ {
						policy: policy || null,
						canExpand: Boolean( expand && expand.canExpand ),
						expandUrl: ( expand && expand.url ) || '',
					} }
					onClose={ () => setMediaPickOpen( false ) }
					onPick={ ( picked ) => {
						setMediaPickOpen( false );

						if ( picked[ 0 ] && picked[ 0 ].insert ) {
							change( 'image_url', picked[ 0 ].insert );
						}
					} }
				/>
			) : null }

			{ bulkConfirm ? (
				<Dialog
					tone="bad"
					title={ fill( strings.bulkDeleteTitle, { count: bulkConfirm.uids.length } ) }
					message={ strings.bulkDeleteMessage }
					confirmLabel={ strings.bulkDeleteConfirm }
					cancelLabel={ strings.cancel }
					onConfirm={ confirmBulkDelete }
					onClose={ () => setBulkConfirm( null ) }
					returnFocus={ bulkDeleteRef }
				/>
			) : null }

			{ auditOpen ? (
				<Dialog
					tone={ duplicateGroups.length ? 'warn' : 'ok' }
					title={ strings.auditTitle }
					message={ duplicateGroups.length
						? fill( strings.auditFound, { count: duplicateGroups.length } )
						: strings.auditClean }
					items={ duplicateGroups.map( ( group ) => fill( strings.auditRow, {
						batch: cardTypeLabel( strings, group.rows[ 0 ].type ) + ' / ' + group.rows[ 0 ].key,
						owners: group.rows.map( ( row ) => fill( strings.auditOwner, {
							id: row.pool_item_id,
							name: row.name,
							game: auditGameLabel( strings, row.pool_game ),
						} ) ).join( '、' ),
					} ) ) }
					confirmLabel={ auditBusy ? strings.auditChecking : strings.auditRecheck }
					cancelLabel={ strings.closeLabel }
					busy={ auditBusy }
					onConfirm={ refreshBindings }
					onClose={ () => setAuditOpen( false ) }
					returnFocus={ auditRef }
				>
					{ auditError ? <p className="lottery-note is-warn" role="alert">{ auditError }</p> : null }
				</Dialog>
			) : null }

			{ notice ? <Prompt notice={ notice } onClose={ () => setDismissed( true ) } returnFocus={ titleRef } /> : null }
		</Card>
	);
}

export default function App( { boot } ) {
	const cards = boot.cards || [];
	const strings = boot.strings || {};
	const rest = boot.rest || {};
	const look = ( boot.data && boot.data.mediaLook ) || null;
	const policy = ( boot.data && boot.data.mediaPolicy ) || null;
	const mediaStrings = ( boot.data && boot.data.mediaStrings ) || null;
	const expand = ( boot.data && boot.data.mediaExpand ) || null;
	const mediaIcons = ( boot.data && boot.data.mediaIcons ) || null;

	return (
		<>
			<PageHead head={ boot.head } />
			<div className="card-grid" data-sakura-layout={ boot.page && boot.page.id } data-sakura-group="main">
				{ cards.map( ( card ) => (
					<PoolWorkspace key={ card.id } card={ card } rest={ rest } strings={ strings } look={ look } policy={ policy } mediaStrings={ mediaStrings } expand={ expand } mediaIcons={ mediaIcons } />
				) ) }
			</div>
		</>
	);
}
