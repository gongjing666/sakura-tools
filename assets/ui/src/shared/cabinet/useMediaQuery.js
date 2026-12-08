/**
 * useMediaQuery — subscribe to a media query.
 *
 * @package Sakura_Image_Optimizer
 */

import { useEffect, useState } from 'react';

/**
 * @param {string} query Media query.
 * @return {boolean} Whether it currently matches.
 */
export function useMediaQuery( query ) {
	const [ matches, setMatches ] = useState( () => (
		'undefined' !== typeof window && window.matchMedia
			? window.matchMedia( query ).matches
			: false
	) );

	useEffect( () => {
		if ( 'undefined' === typeof window || ! window.matchMedia ) {
			return undefined;
		}

		const media = window.matchMedia( query );
		const sync = () => setMatches( media.matches );

		sync();
		media.addEventListener( 'change', sync );

		return () => media.removeEventListener( 'change', sync );
	}, [ query ] );

	return matches;
}
