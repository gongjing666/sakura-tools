/**
 * Read-only label/value rows, shared by the four lottery pages that show
 * server-computed read models (environment checks, versions, status, economics).
 *
 * A <dl> instead of a two-column <table>: there is no header row to collapse on
 * narrow screens, and the value cell can hold a badge plus a second line
 * without stretching a table layout.
 */
import { Badge } from '../shared/ui.jsx';

export default function RowsList( { rows, strings, onFix, busy, compact, split } ) {
	if ( ! Array.isArray( rows ) || rows.length === 0 ) {
		return <p className="lottery-note">{ strings.empty }</p>;
	}

	return (
		<dl className={ 'lottery-rows' + ( compact ? ' lottery-rows--compact' : '' ) + ( split ? ' lottery-rows--split' : '' ) }>
			{ rows.map( ( row, index ) => {
				const tone = row.tone || '';
				const fix = row.fix || '';

				return (
					<div className="lottery-rows__row" key={ row.key || row.label || index }>
						<dt id={ row.key ? 'lottery-row-' + row.key : undefined }>{ row.label }</dt>
						<dd>
							<span>{ row.value }</span>
							{ tone ? <Badge tone={ tone }>{ strings[ tone ] || tone }</Badge> : null }
							{ onFix && fix ? (
								<button
									type="button"
									className="btn btn--ghost btn--small lottery-fix"
									disabled={ Boolean( busy ) }
									onClick={ ( event ) => onFix( fix, event.currentTarget ) }
								>
									{ strings.fix }
								</button>
							) : null }
							{ row.note ? <span className="lottery-note">{ row.note }</span> : null }
						</dd>
					</div>
				);
			} ) }
		</dl>
	);
}
