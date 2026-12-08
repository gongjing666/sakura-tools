/**
 * Claim form rendered inside the result dialog.
 *
 * Physical prizes ask for a delivery address, virtual prizes ask for the
 * receiving account (QQ / email / platform account) the operator will hand the
 * prize to. Both POST to the same endpoint; the server checks the prize type.
 */

import { useState } from 'react';

import { request } from './transport.js';

export default function ClaimForm( { requestId, claimUrl, nonce, strings, onToast, type = 'physical' } ) {
	const [ busy, setBusy ] = useState( false );
	const [ done, setDone ] = useState( false );
	const [ message, setMessage ] = useState( '' );

	const virtual = 'virtual' === type;

	async function handleSubmit( event ) {
		event.preventDefault();

		if ( busy ) {
			return;
		}

		const form = event.currentTarget;
		const data = new FormData( form );

		setBusy( true );

		try {
			const payload = await request( claimUrl, {
				method: 'POST',
				nonce,
				body: {
					request_id: requestId,
					name: data.get( 'name' ),
					phone: data.get( 'phone' ),
					address: data.get( 'address' ),
					account: data.get( 'account' ),
					note: data.get( 'note' ),
				},
			} );

			setDone( true );
			setMessage( payload?.data?.message || ( virtual ? strings.claimVirtualSuccess : strings.claimSuccess ) );
		} catch ( error ) {
			onToast( error.message || strings.networkFailed, 'danger' );
		} finally {
			setBusy( false );
		}
	}

	if ( done ) {
		return (
			<form className="sakura-lottery-claim-form">
				<strong>{ message }</strong>
			</form>
		);
	}

	return (
		<form className="sakura-lottery-claim-form" onSubmit={ handleSubmit }>
			<strong>{ virtual ? strings.claimVirtualTitle : strings.claimTitle }</strong>
			{ virtual ? (
				<>
					<input
						name="account"
						maxLength="80"
						placeholder={ strings.claimAccountHint || strings.claimAccount }
						required
					/>
					<textarea
						name="note"
						maxLength="200"
						placeholder={ strings.claimNoteHint || strings.claimNote }
					/>
				</>
			) : (
				<>
					<input
						name="name"
						maxLength="40"
						autoComplete="name"
						placeholder={ strings.claimName }
						required
					/>
					<input
						name="phone"
						maxLength="24"
						inputMode="tel"
						autoComplete="tel"
						placeholder={ strings.claimPhone }
						required
					/>
					<textarea
						name="address"
						maxLength="300"
						autoComplete="street-address"
						placeholder={ strings.claimAddress }
						required
					/>
				</>
			) }
			{/* Same primary style as 知道了: the button used to borrow a class that
			    never had a rule, so it fell back to the browser default look. */}
			<button className="sakura-lottery-action-button" data-claim-submit type="submit" disabled={ busy }>
				{ virtual ? strings.claimVirtualSubmit : strings.claimSubmit }
			</button>
		</form>
	);
}
