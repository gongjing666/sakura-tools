/**
 * Presentational pieces for the system screen that only this screen needs.
 *
 * The generic pieces (card, field, badge, top bar, tabs, page head, save
 * prompt) live in assets/ui/src/shared/ui.jsx and are re-exported here so the
 * page keeps one import path.
 */
import { Badge } from '../shared/ui.jsx';
import { contractError } from '../shared/diagnostics.js';

// Only what this page imports: the shell owns the chrome, so Topbar/Tabs are
// never rendered here, and a re-export nobody imports is dead weight.
export {
	BusyLabel,
	Card,
	Field,
	PageHead,
	Prompt,
} from '../shared/ui.jsx';

/**
 * Return one group or fail with the exact payload path that is missing.
 *
 * @param {Object} card Environment card.
 * @param {string} id   Group id.
 * @return {Object} Group descriptor.
 */
function requireGroup( card, id ) {
	const group = card && card.groups ? card.groups[ id ] : null;

	if ( ! group || 'object' !== typeof group ) {
		throw contractError( 'system-settings/environment-card', `cards.environment.groups.${ id }` );
	}

	return group;
}

/**
 * Require an array at one payload path.
 *
 * @param {*}      value Candidate value.
 * @param {string} path  Payload path.
 * @return {Array} The validated array.
 */
function requireArray( value, path ) {
	if ( ! Array.isArray( value ) ) {
		throw contractError( 'system-settings/environment-card', path );
	}

	return value;
}

/**
 * Require one labelled row/item object.
 *
 * @param {*}      value Candidate value.
 * @param {string} path  Payload path.
 * @param {string} label Property that must carry the stable label.
 * @return {Object} The validated object.
 */
function requireRecord( value, path, label ) {
	if ( ! value || 'object' !== typeof value || 'string' !== typeof value[ label ] || '' === value[ label ] ) {
		throw contractError( 'system-settings/environment-card', `${ path }.${ label }` );
	}

	return value;
}

/** One titled group inside the merged environment diagnosis card. */
function EnvironmentGroup( { group, children } ) {
	if ( ! group || 'string' !== typeof group.id || 'string' !== typeof group.title ) {
		throw contractError( 'system-settings/environment-card', 'cards.environment.groups.*.id|title' );
	}

	return (
		<section className="system-env__group" aria-labelledby={ `system-env-${ group.id }` }>
			<h3 className="system-env__title" id={ `system-env-${ group.id }` }>{ group.title }</h3>
			{ group.description ? <p className="system-env__desc">{ group.description }</p> : null }
			{ children }
		</section>
	);
}

/** The two-column readout table: one record per row on narrow screens. */
export function RuntimeTable( { group } ) {
	const columns = requireArray( group && group.columns, 'cards.environment.groups.*.columns' );
	const rows = requireArray( group && group.rows, 'cards.environment.groups.*.rows' );
	rows.forEach( ( row, index ) => requireRecord( row, `cards.environment.groups.${ group.id }.rows[${ index }]`, 'label' ) );

	return (
		<>
			<div className="table-scroll">
				<table className="table table--compact table--records">
					<thead>
						<tr>
							{ columns.map( ( label ) => (
								<th key={ label } scope="col">
									{ label }
								</th>
							) ) }
						</tr>
					</thead>
					<tbody>
						{ rows.map( ( row ) => (
							<tr key={ row.label }>
								<td data-label={ columns[ 0 ] }>{ row.label }</td>
								<td data-label={ columns[ 1 ] }>
									{ row.value ? <span className="system-value">{ row.value }</span> : null }
									{ row.muted ? <span className="system-muted">{ row.muted }</span> : null }
									{ ( row.badges || [] ).map( ( badge ) => (
										<Badge key={ badge[ 0 ] } tone={ badge[ 1 ] }>
											{ badge[ 0 ] }
										</Badge>
									) ) }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
		</>
	);
}

/** Actionable checks only; a passing environment gets one quiet sentence. */
export function IssueList( { group } ) {
	const rows = requireArray( group && group.rows, 'cards.environment.groups.checks.rows' );
	rows.forEach( ( row, index ) => requireRecord( row, `cards.environment.groups.checks.rows[${ index }]`, 'label' ) );

	if ( ! rows.length ) {
		if ( 'string' !== typeof group.empty || '' === group.empty ) {
			throw contractError( 'system-settings/environment-card', 'cards.environment.groups.checks.empty' );
		}

		return <p className="system-env__empty">{ group.empty }</p>;
	}

	return (
		<ul className="system-issues">
			{ rows.map( ( row ) => (
				<li className="system-issues__item" key={ row.label }>
					<div className="system-issues__head">
						<span className="system-value">{ row.label }</span>
						<Badge tone={ row.tone }>{ row.stateLabel }</Badge>
					</div>
					<p className="system-issues__note">{ row.note }</p>
				</li>
			) ) }
		</ul>
	);
}

export function ExtensionGrid( { group } ) {
	const items = requireArray( group && group.items, 'cards.environment.groups.extensions.items' );
	items.forEach( ( item, index ) => requireRecord( item, `cards.environment.groups.extensions.items[${ index }]`, 'name' ) );

	return (
		<div className="system-ext-grid">
			{ items.map( ( item ) => (
				<Badge key={ item.name } tone={ item.loaded ? 'ok' : 'warn' }>
					{ item.name }
				</Badge>
			) ) }
		</div>
	);
}

/** The four former diagnosis cards, now one card with two balanced columns. */
export function EnvironmentCard( { card } ) {
	if ( ! card || 'object' !== typeof card ) {
		throw contractError( 'system-settings/environment-card', 'cards.environment' );
	}

	const groups = {
		runtime: requireGroup( card, 'runtime' ),
		image: requireGroup( card, 'image' ),
		checks: requireGroup( card, 'checks' ),
		extensions: requireGroup( card, 'extensions' ),
	};

	return (
		<div className="system-env">
			<div className="system-env__column">
				<EnvironmentGroup group={ groups.runtime }>
					<RuntimeTable group={ groups.runtime } />
				</EnvironmentGroup>
			</div>

			<div className="system-env__column">
				<EnvironmentGroup group={ groups.image }>
					<RuntimeTable group={ groups.image } />
				</EnvironmentGroup>

				<EnvironmentGroup group={ groups.checks }>
					<IssueList group={ groups.checks } />
				</EnvironmentGroup>

				<EnvironmentGroup group={ groups.extensions }>
					<ExtensionGrid group={ groups.extensions } />
				</EnvironmentGroup>
			</div>

			{ ( card.notes || [] ).length ? (
				<div className="system-env__notes">
					{ card.notes.map( ( note ) => (
						<p className="system-note" key={ note }>{ note }</p>
					) ) }
				</div>
			) : null }
		</div>
	);
}

export function KpiBoard( { score, kpis } ) {
	return (
		<section className="kpis kpis--ticket" aria-label={ score.aria }>
			<article className={ `kpi kpi--score kpi--score-${ score.tone }` }>
				<span className="kpi__label">{ score.label }</span>
				<span className="kpi__value">
					{ score.value }
					<small>{ score.unit }</small>
				</span>
				<div className="kpi__progress">
					<progress className="progress" max="100" value={ score.value } aria-label={ score.label }>
						{ score.value }%
					</progress>
				</div>
				<span className="kpi__sub">{ score.note }</span>
			</article>
			{ kpis.map( ( kpi ) => (
				<article className="kpi" key={ kpi.label }>
					<span className="kpi__label">{ kpi.label }</span>
					<span className="kpi__value">
						{ kpi.value }
						<small>{ kpi.unit }</small>
					</span>
					<span className="kpi__sub">{ kpi.sub }</span>
				</article>
			) ) }
		</section>
	);
}
