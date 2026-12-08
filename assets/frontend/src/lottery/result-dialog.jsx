/**
 * Native <dialog> for the draw result.
 *
 * Keeps the legacy information order: title/message, coupon or card block,
 * claim form, then the randomness proof that the browser recomputes itself.
 */

import { useEffect, useRef, useState } from 'react';

import ClaimForm from './claim-form.jsx';
import { verifyProof } from './rng.js';

function CopyCode( { value, label } ) {
	const [ copied, setCopied ] = useState( false );

	async function copy() {
		try {
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				await navigator.clipboard.writeText( value );
			} else {
				const area = document.createElement( 'textarea' );

				area.value = value;
				document.body.appendChild( area );
				area.select();
				document.execCommand( 'copy' );
				document.body.removeChild( area );
			}
			setCopied( true );
			setTimeout( () => setCopied( false ), 1600 );
		} catch ( error ) {
			// Ignore: the value stays visible for manual copying.
		}
	}

	return (
		<code
			data-clipboard-text={ value }
			role="button"
			tabIndex="0"
			title="点击复制"
			onClick={ copy }
			onKeyDown={ ( event ) => {
				if ( 'Enter' === event.key || ' ' === event.key ) {
					event.preventDefault();
					copy();
				}
			} }
		>
			{ copied ? '已复制：' + value : value }
			{ label ? <small>{ label }</small> : null }
		</code>
	);
}

export default function ResultDialog( {
	open,
	result,
	strings,
	claimUrl,
	nonce,
	onClose,
	onToast,
} ) {
	const dialogRef = useRef( null );
	const [ proof, setProof ] = useState( { status: 'idle', message: '' } );

	useEffect( () => {
		const dialog = dialogRef.current;

		if ( ! dialog ) {
			return;
		}

		if ( open && ! dialog.open ) {
			if ( dialog.showModal ) {
				dialog.showModal();
			} else {
				dialog.setAttribute( 'open', 'open' );
			}
		}

		if ( ! open && dialog.open ) {
			dialog.close();
		}
	}, [ open ] );

	useEffect( () => {
		if ( ! open || ! result?.rng?.proof ) {
			setProof( { status: 'idle', message: '' } );
			return;
		}

		let cancelled = false;

		setProof( { status: 'checking', message: '' } );

		verifyProof( result.rng.proof ).then( ( outcome ) => {
			if ( ! cancelled ) {
				setProof( { status: outcome.ok ? 'valid' : 'invalid', message: outcome.message } );
			}
		} );

		return () => {
			cancelled = true;
		};
	}, [ open, result?.rng?.proof ] );

	const reachedEnd = Boolean( result && 'dice' === result.game && result.board?.reached_end );
	let title = strings.dialogTitle;
	let message = strings.recordedMessage;

	if ( reachedEnd ) {
		title = 'none' === result.prize.type ? strings.dialogNoneEndTitle || '已抵达终点' : '恭喜获得 ' + result.prize.name;
		message = 'none' === result.prize.type ? strings.noneEndMessage : strings.endMessage;
	} else if ( 'none' === result?.prize?.type ) {
		title = strings.dialogNoneTitle || '再接再厉';
		message = strings.noneMessage;
	} else if ( result ) {
		title = '恭喜获得 ' + result.prize.name;
	}

	const coupon = result?.prize?.payload?.coupon_code || '';
	const card = result?.prize?.payload?.card || '';
	const password = result?.prize?.password || '';
	const showCard = result && 'zib_card_pass' === result.prize.type && ( card || password );

	return (
		<dialog
			ref={ dialogRef }
			className="sakura-lottery-dialog"
			data-result-dialog
			onClose={ onClose }
			onClick={ ( event ) => {
				if ( event.target === dialogRef.current ) {
					onClose();
				}
			} }
		>
			<button
				type="button"
				className="sakura-lottery-dialog-close"
				data-close-dialog
				aria-label={ strings.dialogClose }
				onClick={ onClose }
			>
				<i className="fa fa-times" aria-hidden="true" />
			</button>
			<span className="sakura-lottery-eyebrow">LUCKY RESULT</span>
			<h2 data-dialog-title>{ title }</h2>
			<p data-dialog-message>{ message }</p>
			<div data-dialog-extra>
				{ coupon ? <CopyCode value={ coupon } label={ strings.codeLabel } /> : null }
				{ showCard ? (
					<div className="sakura-lottery-result-card-stock">
						{ card ? (
							<p><small>{ result.prize.card_name || '卡号' }</small><CopyCode value={ card } /></p>
						) : null }
						{ password ? (
							<p><small>{ result.prize.password_name || '卡密' }</small><CopyCode value={ password } /></p>
						) : null }
					</div>
				) : null }
				{ result && [ 'physical', 'virtual' ].includes( result.prize.type ) ? (
					<ClaimForm
						requestId={ result.request_id }
						claimUrl={ claimUrl }
						nonce={ nonce }
						strings={ strings }
						onToast={ onToast }
						type={ result.prize.type }
					/>
				) : null }
				{ result?.rng?.proof ? (
					<details
						className={
							'sakura-lottery-rng-proof' +
							( 'valid' === proof.status ? ' is-valid' : '' ) +
							( 'invalid' === proof.status ? ' is-invalid' : '' )
						}
						open
					>
						<summary>
							{ 'checking' === proof.status
								? '正在浏览器中独立复算随机证明…'
								: 'valid' === proof.status
									? '随机证明验证通过'
									: 'invalid' === proof.status
										? '随机证明验证失败'
										: strings.rngTitle }
						</summary>
						<small>
							{ proof.message ||
								( result.rng.proof.commitment
									? '承诺：' + String( result.rng.proof.commitment ).slice( 0, 16 ) + '…'
									: '' ) }
						</small>
					</details>
				) : null }
			</div>
			<button type="button" className="sakura-lottery-action-button" data-close-dialog onClick={ onClose }>
				{ strings.dialogKnow }
			</button>
		</dialog>
	);
}
