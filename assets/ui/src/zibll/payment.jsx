import { Card } from '../shared/ui.jsx';
import Form from './form.jsx';
import { FieldRow, cardTitleProps } from './controls.jsx';
import { useCardSave, useDraft } from './save.js';

export default function Payment( { card, rest, strings, onSections, onNotice } ) {
	const data = card.data || {};
	const [ points, setPoints, dirty ] = useDraft( Boolean( data.points_on ), Boolean );
	const [ failure, save, pending ] = useCardSave( { cardId: 'space_payment', rest, strings, onSections, onNotice } );

	const submit = ( event ) => {
		event.preventDefault();

		if ( pending ) {
			return;
		}

		save( { points_enabled: points ? 1 : 0 } );
	};

	return (
		<Card card={ card } titleProps={ cardTitleProps }>
			<Form label={ card.save } saving={ strings.saving } pending={ pending } failure={ failure } onSubmit={ submit } dirty={ dirty }>
				<FieldRow label={ strings.points } hint={ strings.pointsHint }>
					<label className="check">
						<input type="checkbox" checked={ points } onChange={ ( event ) => setPoints( event.target.checked ) } />
						<span className="check__box" aria-hidden="true" />
						<span className="check__text">{ strings.pointsEnabled }</span>
					</label>
					<p className="zibll-muted">{ strings.pointsNote }</p>
				</FieldRow>
			</Form>
		</Card>
	);
}
