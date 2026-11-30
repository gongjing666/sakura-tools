/**
 * Upload resilience card: how many times a failed object is re-sent and how
 * long the site waits between attempts.
 *
 * These numbers never touch the bucket identity, so unlike the behaviour
 * switches they stay editable after a binding — they only change how hard the
 * site tries, never what ends up where.
 */
import { useState } from 'react';
import { Card } from '../shared/ui.jsx';

/**
 * Card.
 *
 * @param {Object}   props          Props.
 * @param {Object}   props.card     Card descriptor from the payload.
 * @param {Function} props.onSave   Save handler.
 * @param {boolean}  props.saving   Whether this card is saving.
 * @return {JSX.Element} Card.
 */
export default function ResilienceCard( { card, onSave, saving } ) {
	const initial = {};
	( card.fields || [] ).forEach( ( field ) => {
		initial[ field.name ] = String( field.value ?? '' );
	} );

	const [ draft, setDraft ] = useState( initial );

	const submit = ( event ) => {
		event.preventDefault();

		if ( saving ) {
			return;
		}

		const body = {};
		( card.fields || [] ).forEach( ( field ) => {
			body[ field.name ] = String( draft[ field.name ] ?? '0' );
		} );

		onSave( body );
	};

	return (
		<Card card={ card }>
			<form className="card__form" id="sakura-s3-resilience-form" onSubmit={ submit }>
				<div className="field-list">
					{ ( card.fields || [] ).map( ( field ) => (
						<div className="field" key={ field.name }>
							<div className="field__main">
								<label className="field__label" htmlFor={ 's3-' + field.name }>{ field.label }</label>
							</div>
							<div className="field__control field__inline-part">
								<input
									id={ 's3-' + field.name }
									type="number"
									name={ field.name }
									min={ field.min }
									max={ field.max }
									value={ draft[ field.name ] ?? '' }
									onChange={ ( event ) =>
										setDraft( ( current ) => ( { ...current, [ field.name ]: event.target.value } ) )
									}
								/>
								<span className="field__unit">{ field.unit }</span>
							</div>
							{ field.hint ? <p className="field__hint">{ field.hint }</p> : null }
						</div>
					) ) }
				</div>

				<div className="card-savebar">
					<button type="submit" className="btn btn--primary" disabled={ saving }>
						{ saving ? '保存中…' : ( card.save || '保存设置' ) }
					</button>
				</div>
			</form>
		</Card>
	);
}