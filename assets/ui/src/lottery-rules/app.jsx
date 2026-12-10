/**
 * 活动与规则：状态 + 五张设置卡（活动、风控预算、动画、文案）。
 *
 * 每张卡独立保存：saved/draft 两份，响应里的 values 同时覆盖两者（服务端
 * 会 clamp）。保存走 useActionState，pending 交给 BusyLabel，结果交给 Prompt。
 */
import { startTransition, useActionState, useRef, useState } from 'react';
import { BusyLabel, Card, PageHead, Prompt } from '../shared/ui.jsx';
import { DateTimeRangeField } from '../lottery/datetime.jsx';
import RowsList from '../lottery/rows.jsx';
import { errorMessage, promptFor, request } from '../lottery/transport.js';

function isOn( value ) {
	return true === value || 1 === value || '1' === value;
}

/**
 * One control. The nesting is the one UI\Field::render() prints — title in
 * `.field__main`, control in `.field__control`, hint in `.field__notes` — so the
 * shared `.field` styles and the two-column grid apply unchanged.
 *
 * The hint sits below the control, not under the title: in a two-column grid a
 * hint inside `.field__main` makes one label band taller than its neighbour's,
 * and the two titles stop sharing a baseline (03 §10.2). Switches keep the same
 * three bands as every other field, which is what puts the 38×22 track on the
 * row's control line instead of floating above the inputs beside it.
 */
function FieldControl( { field, value, unit, disabled, strings, onChange } ) {
	const id = field.id || 'sakura_lottery_' + field.key;
	const name = field.name || field.key;
	const hintId = field.hint ? id + '-hint' : undefined;
	const classes = [
		'field',
		'field--' + field.type,
		field.width ? 'field--w-' + field.width : '',
		'textarea' === field.type ? 'field--full' : '',
	]
		.filter( Boolean )
		.join( ' ' );

	const notes = field.hint ? (
		<div className="field__notes">
			<p className="field__hint" id={ hintId }>{ field.hint }</p>
		</div>
	) : null;

	if ( 'toggle' === field.type ) {
		return (
			<div className={ classes }>
				<div className="field__main">
					<label className="field__label" htmlFor={ id }>{ field.label }</label>
				</div>
				<div className="field__control">
					<label className="check">
						<input
							className="is-switch"
							type="checkbox"
							id={ id }
							name={ name }
							checked={ isOn( value ) }
							aria-describedby={ hintId }
							onChange={ ( event ) => onChange( field.key, event.target.checked ? 1 : 0 ) }
						/>
					</label>
				</div>
				{ notes }
			</div>
		);
	}

	const common = {
		id,
		name,
		'aria-describedby': hintId,
	};

	let control;

	if ( 'select' === field.type ) {
		control = (
			<select
				{ ...common }
				value={ String( value ?? '' ) }
				onChange={ ( event ) => onChange( field.key, event.target.value ) }
			>
				{ ( field.options || [] ).map( ( option ) => (
					<option key={ option.value } value={ option.value }>{ option.label }</option>
				) ) }
			</select>
		);
	} else if ( 'textarea' === field.type ) {
		control = (
			<textarea
				{ ...common }
				rows={ field.rows || 4 }
				value={ String( value ?? '' ) }
				onChange={ ( event ) => onChange( field.key, event.target.value ) }
			/>
		);
	} else if ( 'datetime_range' === field.type ) {
		// 一个只读展示 + 一个弹窗：先选开始、再选结束，也可以按天数直接算结束。
		// 存储是一个参数（{ start, end }），卡片保存不会再写出半截时间窗。
		control = (
			<DateTimeRangeField
				id={ id }
				name={ name }
				value={ value }
				hintId={ hintId }
				strings={ strings }
				onChange={ ( next ) => onChange( field.key, next ) }
			/>
		);
	} else {
		control = (
			<input
				{ ...common }
				type={ 'number' === field.type ? 'number' : 'text' }
				value={ String( value ?? '' ) }
				min={ field.min }
				max={ field.max }
				step={ field.step }
				placeholder={ field.placeholder }
				inputMode={ 'number' === field.type ? 'decimal' : undefined }
				disabled={ disabled }
				/* 03 §10.2.5：读屏要念「每日免费次数（次）」，而不是「3 次 次」。 */
				aria-label={ unit ? field.label + '（' + unit + '）' : undefined }
				style={ field.ch ? { '--ch': String( field.ch ) } : undefined }
				onChange={ ( event ) => onChange( field.key, event.target.value ) }
			/>
		);
	}

	return (
		<div className={ classes }>
			<div className="field__main">
				<label className="field__label" htmlFor={ id }>{ field.label }</label>
			</div>
			<div className={ 'field__control' + ( unit ? ' field__inline-part' : '' ) }>
				{ control }
				{ unit ? <span className="field__unit" aria-hidden="true">{ unit }</span> : null }
			</div>
			{ notes }
		</div>
	);
}

function fieldsForGroup( fields, key ) {
	return fields.filter( ( field ) => ( field.group || '' ) === key );
}

function SettingsCard( { card, rest, strings } ) {
	const initial = card.values || {};
	const [ saved, setSaved ] = useState( initial );
	const [ draft, setDraft ] = useState( initial );
	const [ dismissed, setDismissed ] = useState( true );
	const [ state, saveAction, pending ] = useActionState( async ( _previous, payload ) => {
		const result = await request( rest.settings, rest.nonce, 'POST', payload );

		if ( ! result.ok ) {
			return { error: errorMessage( result, strings ) };
		}

		const section = result.payload && result.payload.sections && result.payload.sections[ payload.card ];
		if ( section && section.values ) {
			setSaved( section.values );
			setDraft( section.values );
		}

		return {
			notice: promptFor(
				strings,
				'ok',
				strings.saved,
				( result.payload.notice && result.payload.notice.text ) || strings.saved
			),
		};
	}, null );

	const titleRef = useRef( null );
	const dirty = JSON.stringify( draft ) !== JSON.stringify( saved );
	const change = ( key, value ) => setDraft( ( current ) => ( { ...current, [ key ]: value } ) );

	/*
	 * 03 §10.2.5：条件单位。字段声明 unitFrom + units 时，单位由同一张卡里另一个
	 * 字段的当前值解析；解析为空（成本类型 = 免费）就意味着这个字段不适用，直接
	 * 禁用，而不是留一个能填但没有单位的空框。
	 */
	const unitOf = ( field ) => {
		if ( field.unitFrom && field.units && 'object' === typeof field.units ) {
			return field.units[ String( draft[ field.unitFrom ] ) ] || '';
		}

		return field.unit || '';
	};
	const lockedOf = ( field ) => Boolean( field.unitFrom && field.units ) && '' === unitOf( field );

	// 03 §10.2.2：列数由卡片声明；样式表仍拥有 grid-template-columns，
	// 行内只放数值，断点才有机会把它收回去。
	const gridStyle = Number( card.cols ) > 0 || card.cols_template
		? {
				...( Number( card.cols ) > 0 ? { '--g-field-cols': String( card.cols ) } : {} ),
				...( card.cols_template ? { '--g-field-cols-template': String( card.cols_template ) } : {} ),
		  }
		: undefined;
	const submit = () => {
		setDismissed( false );
		// React 19 warns when the action returned by useActionState is invoked
		// outside a transition: isPending would not update, and the console gets
		// "called outside of a transition" on every save (12 §5).
		startTransition( () => {
			saveAction( { card: card.save_card || card.id, fields: draft } );
		} );
	};

	const groups = Array.isArray( card.groups ) && card.groups.length
		? card.groups
		: [ { key: '', title: '' } ];

	const notice = state && state.notice && ! dismissed ? state.notice : null;

	return (
		<Card card={ card } titleRef={ titleRef }>
			{ Array.isArray( card.warnings ) && card.warnings.length ? (
				<div className="lottery-issues">
					<ul>
						{ card.warnings.map( ( warning, index ) => (
							<li key={ index }>{ warning.text }</li>
						) ) }
					</ul>
				</div>
			) : null }

			{ groups.map( ( group ) => {
				const fields = fieldsForGroup( card.fields || [], group.key );
				if ( ! fields.length ) {
					return null;
				}

				const body = (
					<div className="lottery-fieldgrid" style={ gridStyle }>
						{ fields.map( ( field ) => (
							<FieldControl
								key={ field.key }
								field={ field }
								value={ draft[ field.key ] }
								unit={ unitOf( field ) }
								disabled={ lockedOf( field ) }
								strings={ strings }
								onChange={ change }
							/>
						) ) }
					</div>
				);

				if ( ! group.title ) {
					return <div key="all">{ body }</div>;
				}

				return (
					<details className="lottery-details" key={ group.key } open={ Boolean( group.open ) }>
						<summary>{ group.title }</summary>
						{ body }
					</details>
				);
			} ) }

			{ state && state.error ? (
				<p className="lottery-note" role="alert">{ state.error }</p>
			) : null }

			<div className="card__savebar">
				<button
					type="button"
					className="btn btn--primary"
					aria-busy={ pending ? 'true' : undefined }
					disabled={ ! dirty || pending }
					onClick={ submit }
				>
					<BusyLabel idle={ strings.save } active={ strings.saving } busy={ pending } />
				</button>
			</div>

			{ notice ? (
				<Prompt notice={ notice } onClose={ () => setDismissed( true ) } returnFocus={ titleRef } />
			) : null }
		</Card>
	);
}

export default function App( { boot } ) {
	const cards = boot.cards || [];
	const strings = boot.strings || {};
	const rest = boot.rest || {};

	return (
		<>
			<PageHead head={ boot.head } />
			<div className="card-grid" data-sakura-layout={ boot.page && boot.page.id } data-sakura-group="main">
				{ cards.map( ( card ) => (
					card.fields
						? <SettingsCard key={ card.id } card={ card } rest={ rest } strings={ strings } />
						: <Card key={ card.id } card={ card }>
							<RowsList rows={ card.rows || [] } strings={ strings } />
						</Card>
				) ) }
			</div>
		</>
	);
}
