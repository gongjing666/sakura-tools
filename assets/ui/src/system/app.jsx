/**
 * System settings page.
 *
 * Owns the page head, the readouts and the one writable card; the top bar and
 * the tab strip are printed by PHP and are deliberately not re-drawn here —
 * they are the same on every page of the module, and replacing them on mount
 * is what readers saw as the bar flickering. Saving goes through the REST
 * route instead of options.php, so the document is never rebuilt.
 */
import { Fragment, useCallback, useEffect, useRef, useState } from 'react';

import {
	BusyLabel,
	Card,
	EnvironmentCard,
	Field,
	KpiBoard,
	PageHead,
	Prompt,
} from './components.jsx';
import {
	applyCanvas,
	assertSystemBoot,
	draftFromFields,
	normalizeLayout,
	saveLayout,
} from './boot.js';
import { logError, safeEndpoint } from '../shared/diagnostics.js';

function sameValues( left, right ) {
	return Object.keys( left ).every( ( key ) => String( left[ key ] ) === String( right[ key ] ) );
}

export default function App( { boot } ) {
	assertSystemBoot( boot );

	const cards = Object.fromEntries( ( boot.cards || [] ).map( ( card ) => [ card.id, card ] ) );
	// 布局设置卡与环境诊断卡同页；缺卡时给一个空壳，初始 state 与渲染都不必再判空。
	const layoutCard = cards.layout || { fields: [], values: {}, note: '', save: '' };
	const [ draft, setDraft ] = useState( () => draftFromFields( layoutCard.fields ) );
	const [ saved, setSaved ] = useState( () => draftFromFields( layoutCard.fields ) );
	const [ saving, setSaving ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const saveRef = useRef( null );
	const dirty = ! sameValues( draft, saved );

	/*
	 * 只有本页带 layout 卡片时才动画布：缺卡时 saved 是空对象，2026-12-10
	 * 就是它把整站五个 CSS 变量写成 undefinedpx 的。服务端渲染的行内样式
	 * 本来就是对的，不要拿空值覆盖。
	 */
	useEffect( () => {
		if ( layoutCard.fields.length ) {
			applyCanvas( saved );
		}
	}, [ saved, layoutCard.fields.length ] );

	const changeField = useCallback( ( key, value ) => {
		setDraft( ( current ) => ( { ...current, [ key ]: value } ) );
	}, [] );

	const save = useCallback( async () => {
		if ( saving || ! dirty ) {
			return;
		}

		setSaving( true );

		try {
			const result = await saveLayout( boot.rest, draft );
			const next = normalizeLayout( result.layout, layoutCard.fields );

			setSaved( next );
			setDraft( next );
			// ui.js records the offset on every options.php submit in case the
			// browser navigates. This page never navigates, so the record would
			// only linger and be replayed by some later reload of this screen.
			sessionStorage.removeItem( 'sakuraAdminSaveScroll' );
			setNotice( {
				...boot.strings.savedNotice,
				...result.notice,
				closeLabel: boot.strings.close,
				closeIcon: boot.strings.closeIcon,
				button: boot.strings.dismiss,
			} );
		} catch ( error ) {
			logError( 'system-settings/layout-save', error, {
				endpoint: safeEndpoint( boot.rest.url ),
				draft,
			} );
			setNotice( {
				...boot.strings.failedNotice,
				message: error && error.userMessage
					? String( error.userMessage )
					: boot.strings.failedNotice.message,
				closeLabel: boot.strings.close,
				closeIcon: boot.strings.closeIcon,
				button: boot.strings.dismiss,
			} );
		} finally {
			setSaving( false );
		}
	}, [ boot, dirty, draft, saving ] );

	const submit = ( event ) => {
		event.preventDefault();
		save().catch( ( error ) => {
			logError( 'system-settings/layout-save/unhandled', error, {
				endpoint: safeEndpoint( boot.rest.url ),
			} );
		} );
	};

	return (
		<Fragment>
			<PageHead head={ boot.head } />

			<div className="page-body">
					{ boot.data.kpis.length ? (
						<KpiBoard score={ boot.data.score } kpis={ boot.data.kpis } />
					) : null }

					<div className="card-grid" data-sakura-layout="system-settings" data-sakura-group="main">
						<Card card={ cards.environment }>
							<EnvironmentCard card={ cards.environment } />
						</Card>

						{ layoutCard.fields.length ? (
							<Card card={ layoutCard } titleProps={ { tabIndex: -1, 'data-sakura-return-target': '' } }>
								<form className="card__form" id="sakura-card-form-layout" onSubmit={ submit }>
									<div className="field-list">
										{ layoutCard.fields.map( ( field ) => (
											<Fragment key={ field.id }>
												{ field.group ? (
													<p className="system-field-group">{ field.group }</p>
												) : null }
												<Field
													field={ field }
													value={ draft[ field.key ] }
													onChange={ changeField }
													disabled={ saving }
												/>
											</Fragment>
										) ) }
									</div>
									<p className="system-note">{ layoutCard.note }</p>
									<div className="card__savebar">
										<button
											type="submit"
											className="btn btn--primary"
											ref={ saveRef }
											disabled={ ! dirty }
											aria-busy={ saving ? 'true' : undefined }
											aria-disabled={ saving ? 'true' : undefined }
										>
											<BusyLabel
												idle={ layoutCard.save }
												active={ boot.strings.saving }
												busy={ saving }
											/>
										</button>
									</div>
								</form>
							</Card>
						) : null }
					</div>
				</div>

			{ notice ? (
				<Prompt
					notice={ notice }
					onClose={ () => setNotice( null ) }
					returnFocus={ saveRef }
				/>
			) : null }
		</Fragment>
	);
}
