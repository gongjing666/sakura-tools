/**
 * Value comparison for page drafts.
 *
 * Cards keep their edits in local state and compare them with the server
 * value to decide whether the save button is actionable. The values can be
 * primitives, objects or rows copied on every render, so identity comparison
 * is never enough.
 */

/**
 * Deep equality for plain JSON-ish values.
 *
 * Object keys are sorted (same members in a different order are the same
 * value); array order is kept because it is part of what a form saves.
 *
 * @param {*} a Left.
 * @param {*} b Right.
 * @return {boolean} Equal.
 */
export function same( a, b ) {
	return canonical( a ) === canonical( b );
}

/**
 * Canonical form of a value.
 *
 * @param {*} value Value.
 * @return {string} Comparison key.
 */
function canonical( value ) {
	if ( Array.isArray( value ) ) {
		return '[' + value.map( canonical ).join( ',' ) + ']';
	}

	if ( value && 'object' === typeof value ) {
		return (
			'{' +
			Object.keys( value )
				.sort()
				.map( ( key ) => JSON.stringify( key ) + ':' + canonical( value[ key ] ) )
				.join( ',' ) +
			'}'
		);
	}

	return JSON.stringify( value ?? null );
}
