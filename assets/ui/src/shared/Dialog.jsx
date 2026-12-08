/**
 * The confirm/choose dialog shared by every React page.
 *
 * `Prompt` reports what happened; this dialog asks something before it happens:
 * a destructive confirmation, a typed guard, a bucket switch, a space picker.
 * It reproduces the .sakura-modal markup Prompt prints, so the admin keeps one
 * dialog shape, and it owns the keyboard contract Prompt has: Esc closes, Tab
 * stays inside, focus returns to the opener.
 */
import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { mascotMarkup } from './ui.jsx';

/**
 * @param {Object}   props                Dialog props.
 * @param {string}   props.tone           ok | warn | bad | info | neutral.
 * @param {string}   props.kicker         Small label above the title.
 * @param {string}   props.title          Heading.
 * @param {string}   props.message        Optional sentence under the heading.
 * @param {string[]} props.items          Optional bullet list.
 * @param {string}   props.requireText    When set, the operator has to type it.
 * @param {*}        props.children       Extra body content (e.g. the space picker).
 * @param {string}   props.confirmLabel   Primary button.
 * @param {string}   props.confirmHref    When set, the primary button is a link.
 * @param {string}   props.cancelLabel    Secondary button; omitted hides it.
 * @param {string}   props.listVariant    Optional list modifier (e.g. steps).
 * @param {string}   props.mascot         Whale SVG markup; every prompt dialog
 *                                        carries the same one (03-后台UI §825).
 * @param {string}   props.size           compact (default) or wide.
 * @param {boolean}  props.busy           Disables the primary button.
 * @param {Function} props.onConfirm      Called when the primary button is pressed.
 * @param {Function} props.onClose        Called on Escape, scrim or cancel.
 * @param {Object}   props.returnFocus    Ref of the element that opened it.
 * @return {JSX.Element|null} Dialog.
 */
export function Dialog( {
	tone = 'info',
	kicker,
	title,
	message,
	items,
	requireText,
	children,
	confirmLabel,
	confirmVariant = 'primary',
	confirmHref = '',
	cancelLabel,
	listVariant = '',
	mascot,
	size = 'compact',
	busy = false,
	onConfirm,
	onClose,
	returnFocus,
} ) {
	const [ typed, setTyped ] = useState( '' );

	/*
	 * The whale is mandated on every prompt dialog (03-后台UI §825) and must come
	 * from SakuraAdmin.ui.mascot() — the same artwork ui.js and Modal.php draw —
	 * never a second copy of the paths. That helper returns a DOM node, so its
	 * innerHTML is what goes into the span. An explicit prop still wins, and an
	 * older cached ui.js simply yields no mascot rather than breaking the dialog.
	 */
	const whale = mascot !== undefined ? mascot : mascotMarkup();
	const card = useRef( null );
	const host = document.querySelector( '.sakura-admin' );
	const opener = returnFocus && returnFocus.current;

	/*
	 * 弹窗打开时的那次聚焦只能跑一次。调用方通常直接写 onClose={ () => setX( null ) }，
	 * 每次渲染都是新函数；若把它放进依赖数组，输入框每敲一个字都会重跑副作用、
	 * 40ms 后把焦点抢回弹窗卡片——表现就是「输入一个字符就被打断」。所以
	 * onClose 用 ref 取最新值，副作用只依赖挂载。
	 */
	const onCloseRef = useRef( onClose );
	onCloseRef.current = onClose;

	useEffect( () => {
		const onKey = ( event ) => {
			if ( 'Escape' === event.key ) {
				event.preventDefault();
				onCloseRef.current();
				// Esc has to restore focus too (03-后台UI §6); the scrim/cancel path
				// goes through close(), this branch is the one that skipped it.
				if ( opener ) {
					window.setTimeout( () => opener.focus( { preventScroll: true } ), 0 );
				}
				return;
			}

			if ( 'Tab' !== event.key || ! card.current ) {
				return;
			}

			const nodes = Array.prototype.filter.call(
				card.current.querySelectorAll(
					'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
				),
				( el ) => el.offsetParent !== null || el === document.activeElement
			);

			if ( ! nodes.length ) {
				event.preventDefault();
				return;
			}

			const first = nodes[ 0 ];
			const last = nodes[ nodes.length - 1 ];
			const inside = card.current.contains( document.activeElement );

			if ( event.shiftKey ? ( ! inside || document.activeElement === first ) : ( ! inside || document.activeElement === last ) ) {
				event.preventDefault();
				( event.shiftKey ? last : first ).focus( { preventScroll: true } );
			}
		};

		document.addEventListener( 'keydown', onKey );

		const timer = window.setTimeout( () => {
			if ( card.current ) {
				card.current.focus( { preventScroll: true } );
			}
		}, 40 );

		return () => {
			document.removeEventListener( 'keydown', onKey );
			window.clearTimeout( timer );
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- 只挂载一次，见上方注释。
	}, [] );

	if ( ! host ) {
		return null;
	}

	const locked = Boolean( requireText ) && typed.trim() !== requireText;

	const close = () => {
		onClose();

		if ( opener ) {
			window.setTimeout( () => opener.focus( { preventScroll: true } ), 0 );
		}
	};

	/*
	 * The portal lands on <body>, outside the page root, and every component style
	 * (.btn, .field, .sakura-modal, the dialog list) is written as
	 * `.sakura-admin .something`. That is a descendant selector, so the wrapper has
	 * to be an ancestor of the dialog — not the dialog itself, which is why the
	 * modal opened unstyled when the class sat on the same element.
	 */
	return createPortal(
		<div className="sakura-admin">
		<div
			className="sakura-modal"
			data-sakura-modal-open="1"
			role="presentation"
			onMouseDown={ ( event ) => {
				if ( event.target === event.currentTarget ) {
					close();
				}
			} }
		>
			<div
				className="sakura-modal__card"
				role="dialog"
				aria-modal="true"
				aria-labelledby="sakura-dialog-title"
				data-modal-size={ 'compact' === size ? 'compact' : undefined }
				tabIndex="-1"
				ref={ card }
				data-tone={ tone }
			>
				<div className="sakura-modal__head">
					{ whale ? (
						<span
							className="sakura-modal__mascot"
							aria-hidden="true"
							dangerouslySetInnerHTML={ { __html: whale } }
						/>
					) : null }
					<div className="sakura-modal__copy">
						{ kicker ? <p className="sakura-modal__kicker">{ kicker }</p> : null }
						<h2 id="sakura-dialog-title">{ title }</h2>
						{ message ? <p>{ message }</p> : null }
					</div>
				</div>

				{ items && items.length ? (
					<ul className={ 'dialog__list' + ( listVariant ? ' dialog__list--' + listVariant : '' ) }>
						{ items.map( ( item, index ) => (
							<li key={ index }>
									<span>{ item }</span>
								</li>
						) ) }
					</ul>
				) : null }

				{ children || null }

				{ requireText ? (
					<div className="field field--text">
						<div className="field__main">
							<label className="field__label" htmlFor="sakura-dialog-guard">
								{ '输入「' + requireText + '」确认' }
							</label>
						</div>
						<div className="field__control">
							<input
								id="sakura-dialog-guard"
								type="text"
								autoComplete="off"
								value={ typed }
								onChange={ ( event ) => setTyped( event.target.value ) }
							/>
						</div>
					</div>
				) : null }

				<div className="sakura-modal__actions" data-align="end">
					{ cancelLabel ? (
						<button type="button" className="btn btn--ghost" onClick={ close }>
							{ cancelLabel }
						</button>
					) : null }
					{ confirmHref && ! busy && ! locked ? (
						<a className={ 'btn btn--' + confirmVariant } href={ confirmHref }>
							{ confirmLabel }
						</a>
					) : (
						<button
							type="button"
							className={ 'btn btn--' + confirmVariant }
							disabled={ busy || locked }
							aria-busy={ busy ? 'true' : undefined }
							onClick={ onConfirm }
						>
							{ confirmLabel }
						</button>
					) }
				</div>
			</div>
		</div>
		</div>,
		host
	);
}

export default Dialog;
