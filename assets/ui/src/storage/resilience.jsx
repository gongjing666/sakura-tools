/**
 * Upload resilience card: retries, part size and transfer concurrency.
 *
 * These numbers never touch the bucket identity, so unlike the behaviour card
 * they stay editable after a binding — they only change how hard the site
 * tries, never what ends up where.
 *
 * Layout follows the field contract: every field is label-then-control in its
 * own grid cell, so labels align across a row and controls land on one line.
 */
import { useState } from 'react';
import { Card } from '../shared/ui.jsx';
import { same } from '../shared/values.js';

/**
 * Card.
 *
 * @param {Object}   props        Props.
 * @param {Object}   props.card   Card descriptor from the payload.
 * @param {Function} props.onSave Save handler.
 * @param {boolean}  props.saving Whether this card is saving.
 * @param {number}   props.savedTick Bumped after a successful save.
 * @return {JSX.Element} Card.
 */
export default function ResilienceCard( { card, onSave, saving, savedTick = 0 } ) {
	const fields = card.fields || [];

	const baseline = {};
	fields.forEach( ( field ) => {
		baseline[ field.name ] = String( field.value ?? '' );
	} );

	const [ draft, setDraft ] = useState( baseline );
	const [ seenTick, setSeenTick ] = useState( savedTick );

	// A successful save re-seeds the draft from the stored values: a number the
	// server clamped back to the previous one would otherwise leave the card
	// dirty forever. Bumping the tick only on success keeps unsaved edits safe.
	if ( savedTick !== seenTick ) {
		setSeenTick( savedTick );
		setDraft( baseline );
	}

	const dirty = ! same( draft, baseline );

	const set = ( name, value ) =>
		setDraft( ( current ) => ( { ...current, [ name ]: value } ) );

	const submit = ( event ) => {
		event.preventDefault();

		if ( saving ) {
			return;
		}

		const body = {};
		fields.forEach( ( field ) => {
			body[ field.name ] = String( draft[ field.name ] ?? '' );
		} );

		onSave( body );
	};

	return (
		<Card card={ card }>
			<form className="card__form" id="sakura-s3-resilience-form" onSubmit={ submit }>
				<div className="field-list">
					{ fields.map( ( field ) => (
						<div className={ 'field' + ( 'select' === field.type ? ' field--select' : '' ) } key={ field.name }>
							<div className="field__main">
								<label className="field__label" htmlFor={ 's3-' + field.name }>{ field.label }</label>
								{ field.hint ? <p className="field__hint">{ field.hint }</p> : null }
							</div>
							<div className={ 'field__control' + ( 'select' === field.type ? '' : ' field__inline-part' ) }>
								{ 'select' === field.type ? (
									<select
										id={ 's3-' + field.name }
										name={ field.name }
										value={ draft[ field.name ] ?? '' }
										onChange={ ( event ) => set( field.name, event.target.value ) }
									>
										{ ( field.options || [] ).map( ( option ) => (
											<option key={ option.value } value={ option.value }>{ option.label }</option>
										) ) }
									</select>
								) : (
									<>
										<input
											id={ 's3-' + field.name }
											type="number"
											name={ field.name }
											min={ field.min }
											max={ field.max }
											value={ draft[ field.name ] ?? '' }
											onChange={ ( event ) => set( field.name, event.target.value ) }
										/>
										{ field.unit ? <span className="field__unit">{ field.unit }</span> : null }
									</>
								) }
							</div>
						</div>
					) ) }
				</div>

				<div className="card__savebar">
					<button
						type="submit"
						className="btn btn--primary"
						disabled={ saving || ! dirty }
						aria-busy={ saving ? 'true' : undefined }
					>
						{ saving ? '保存中…' : ( card.save || '保存设置' ) }
					</button>
				</div>
			</form>
		</Card>
	);
}
