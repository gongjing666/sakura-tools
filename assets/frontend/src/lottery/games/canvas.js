/**
 * Pure drawing and layout math for the lottery games.
 *
 * Ported from the legacy lottery.js so the visual result is identical; no DOM
 * ownership here beyond reading/writing the canvas that the component owns.
 */

export const WHEEL_PALETTE = [
	'#fff0ce', '#f8d67d', '#ffebe0', '#f5c765', '#e6f5e9', '#f6d985',
	'#eaf4fb', '#f7c9bb', '#f3e4c4', '#dcefe8', '#f8d9d0', '#e5edf5',
];

const FONT = '-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif';

function fitWheelText( context, text, maxWidth, startSize, minSize, weight ) {
	let size = startSize;

	do {
		context.font = weight + ' ' + size + 'px ' + FONT;
		if ( context.measureText( text ).width <= maxWidth || size <= minSize ) {
			return size;
		}
		size--;
	} while ( size >= minSize );

	return minSize;
}

export function paintWheel( wheel ) {
	const canvas = wheel && wheel.querySelector( '[data-wheel-canvas]' );
	const items = wheel ? Array.from( wheel.querySelectorAll( '[data-prize-id]' ) ) : [];

	if ( ! wheel || ! canvas || ! items.length ) {
		return;
	}

	const size = Math.max( 1, Math.round( Math.min( wheel.clientWidth, wheel.clientHeight ) ) );
	const scale = Math.max( 1, window.devicePixelRatio || 1 );

	canvas.width = Math.round( size * scale );
	canvas.height = Math.round( size * scale );
	canvas.style.width = size + 'px';
	canvas.style.height = size + 'px';

	const context = canvas.getContext( '2d' );

	if ( ! context ) {
		return;
	}

	context.setTransform( scale, 0, 0, scale, 0, 0 );
	context.clearRect( 0, 0, size, size );

	const center = size / 2;
	const radius = center;
	const count = items.length;
	const sector = ( Math.PI * 2 ) / count;
	const labelRadius = radius * ( count <= 8 ? 0.7 : count <= 12 ? 0.73 : 0.76 );
	const chord = 2 * labelRadius * Math.sin( sector / 2 );
	const maxTextWidth = Math.max( 22, Math.min( radius * 0.37, chord * 0.78 ) );

	items.forEach( ( item, index ) => {
		const start = -Math.PI / 2 + index * sector;

		context.beginPath();
		context.moveTo( center, center );
		context.arc( center, center, radius, start, start + sector );
		context.closePath();
		context.fillStyle = WHEEL_PALETTE[ index % WHEEL_PALETTE.length ];
		context.fill();
		context.strokeStyle = 'rgba(121,82,29,.20)';
		context.lineWidth = 1;
		context.stroke();
	} );

	context.textAlign = 'center';
	context.textBaseline = 'middle';

	items.forEach( ( item, index ) => {
		const angle = -Math.PI / 2 + ( index + 0.5 ) * sector;
		const primary = item.dataset.primary || '';
		const secondary = item.dataset.secondary || '';
		const compact = count > 12;
		const primaryStart = count <= 8 ? 18 : count <= 12 ? 14 : 11;
		const primaryMin = count <= 12 ? 10 : 8;
		const secondaryStart = count <= 8 ? 12 : 10;

		context.save();
		context.translate(
			center + Math.cos( angle ) * labelRadius,
			center + Math.sin( angle ) * labelRadius
		);
		context.rotate( angle + Math.PI / 2 );
		if ( angle > 0 && angle < Math.PI ) {
			context.rotate( Math.PI );
		}
		context.fillStyle = '#8f552a';
		const primarySize = fitWheelText( context, primary, maxTextWidth, primaryStart, primaryMin, '700' );
		context.font = '700 ' + primarySize + 'px ' + FONT;
		context.fillText( primary, 0, compact ? 0 : -Math.max( 5, primarySize * 0.38 ) );
		if ( ! compact && secondary ) {
			context.fillStyle = '#654a2c';
			const secondarySize = fitWheelText( context, secondary, maxTextWidth, secondaryStart, 8, '600' );
			context.font = '600 ' + secondarySize + 'px ' + FONT;
			context.fillText( secondary, 0, Math.max( 7, secondarySize * 0.62 ) );
		}
		context.restore();
	} );
}

export function paintScratch( canvas ) {
	if ( ! canvas ) {
		return false;
	}

	// The probe below reads the canvas back on every scratch move, so keep the
	// surface CPU-backed: the coating is a gradient plus one text line.
	const context = canvas.getContext( '2d', { willReadFrequently: true } );
	const box = canvas.getBoundingClientRect();

	if ( ! context || box.width < 1 || box.height < 1 ) {
		return false;
	}

	const scale = Math.max( 1, window.devicePixelRatio || 1 );

	canvas.width = Math.max( 1, Math.round( box.width * scale ) );
	canvas.height = Math.max( 1, Math.round( box.height * scale ) );
	context.setTransform( scale, 0, 0, scale, 0, 0 );

	const gradient = context.createLinearGradient( 0, 0, box.width, box.height );

	gradient.addColorStop( 0, '#b5bac0' );
	gradient.addColorStop( 0.5, '#e1e3e6' );
	gradient.addColorStop( 1, '#9da3aa' );

	context.fillStyle = gradient;
	context.fillRect( 0, 0, box.width, box.height );
	context.fillStyle = 'rgba(255,255,255,.76)';
	context.font = '700 20px sans-serif';
	context.textAlign = 'center';
	context.textBaseline = 'middle';
	context.fillText( '刮开涂层', box.width / 2, box.height / 2 );
	context.globalCompositeOperation = 'destination-out';

	return true;
}

/**
 * Share of the coating that has been scratched away.
 *
 * @param {HTMLCanvasElement} canvas Target canvas.
 * @param {{left:number,top:number,width:number,height:number}|null} region
 *        Restrict the measurement to this rectangle, in CSS pixels relative to
 *        the canvas. The card measures the prize text box only, so scratching the
 *        text out is enough even though the coating is wider.
 * @return {number} Cleared share, 0..1.
 */
export function scratchRevealed( canvas, region = null ) {
	if ( ! canvas ) {
		return 0;
	}

	const context = canvas.getContext( '2d' );
	const box = canvas.getBoundingClientRect();
	const scaleX = canvas.width / Math.max( 1, box.width );
	const scaleY = canvas.height / Math.max( 1, box.height );
	let x = 0;
	let y = 0;
	let width = canvas.width;
	let height = canvas.height;

	if ( region && region.width > 0 && region.height > 0 ) {
		x = Math.max( 0, Math.floor( region.left * scaleX ) );
		y = Math.max( 0, Math.floor( region.top * scaleY ) );
		width = Math.min( canvas.width - x, Math.max( 1, Math.ceil( region.width * scaleX ) ) );
		height = Math.min( canvas.height - y, Math.max( 1, Math.ceil( region.height * scaleY ) ) );
	}

	const data = context.getImageData( x, y, width, height ).data;
	let cleared = 0;
	let total = 0;

	for ( let index = 3; index < data.length; index += 32 ) {
		total += 1;
		if ( data[ index ] < 30 ) {
			cleared += 1;
		}
	}

	return total ? cleared / total : 0;
}

export function balancedColumns( count, maxColumns ) {
	if ( count <= maxColumns ) {
		return count;
	}

	let best = maxColumns;
	let bestScore = -1;

	for ( let candidate = maxColumns; candidate >= 2; candidate-- ) {
		const lastRow = count % candidate;
		const score = 0 === lastRow ? 1000 + candidate : lastRow;

		if ( score > bestScore ) {
			bestScore = score;
			best = candidate;
		}
	}

	return best;
}

/**
 * Square-ish column count for the inward spiral layout.
 *
 * The board keeps the same path order on every screen; only the available
 * column count (and therefore the number of turns) changes.
 */
function spiralColumns( count, maxColumns ) {
	if ( count <= 0 ) {
		return 2;
	}

	const ideal = Math.round( Math.sqrt( count * 1.4 ) );

	return Math.max( 2, Math.min( ideal, maxColumns, count, 8 ) );
}

/**
 * Clockwise inward spiral: top row, right column, bottom row, left column.
 *
 * Returns one {row,column} per tile index, so the caller can place cells with
 * CSS grid-column/grid-row. Cells beyond the tile count stay empty.
 */
function spiralPositions( count, columns ) {
	const rows = Math.ceil( count / columns );
	const positions = [];
	let top = 0;
	let left = 0;
	let bottom = rows - 1;
	let right = columns - 1;

	while ( positions.length < count && top <= bottom && left <= right ) {
		for ( let column = left; column <= right && positions.length < count; column += 1 ) {
			positions.push( { row: top, column } );
		}
		top += 1;

		for ( let row = top; row <= bottom && positions.length < count; row += 1 ) {
			positions.push( { row, column: right } );
		}
		right -= 1;

		if ( top <= bottom ) {
			for ( let column = right; column >= left && positions.length < count; column -= 1 ) {
				positions.push( { row: bottom, column } );
			}
			bottom -= 1;
		}

		if ( left <= right ) {
			for ( let row = bottom; row >= top && positions.length < count; row -= 1 ) {
				positions.push( { row, column: left } );
			}
			left += 1;
		}
	}

	return positions;
}

export function arrangeBoard( board ) {
	if ( ! board ) {
		return;
	}

	const requested = board.dataset.boardArrangement;
	const arrangement = 's' === requested || 'spiral' === requested ? requested : 'z';
	const cells = Array.from( board.querySelectorAll( '[data-cell]' ) );

	cells.forEach( ( cell ) => {
		cell.style.removeProperty( 'grid-column' );
		cell.style.removeProperty( 'grid-row' );
	} );

	board.style.removeProperty( 'grid-template-columns' );
	board.removeAttribute( 'data-board-columns' );

	const natural = Math.max(
		1,
		window.getComputedStyle( board ).gridTemplateColumns.split( ' ' ).filter( Boolean ).length
	);
	const columns = 'spiral' === arrangement
		? spiralColumns( cells.length, natural )
		: balancedColumns( cells.length, natural );

	if ( columns !== natural ) {
		board.style.gridTemplateColumns = 'repeat(' + columns + ', minmax(0, 1fr))';
		board.setAttribute( 'data-board-columns', String( columns ) );
	}

	if ( 'spiral' === arrangement ) {
		const positions = spiralPositions( cells.length, columns );

		cells.forEach( ( cell, index ) => {
			const position = positions[ index ];

			if ( ! position ) {
				return;
			}

			cell.style.gridColumn = String( position.column + 1 );
			cell.style.gridRow = String( position.row + 1 );
		} );

		return;
	}

	if ( 's' !== arrangement ) {
		return;
	}

	cells.forEach( ( cell, index ) => {
		const row = Math.floor( index / columns );
		const position = index % columns;

		cell.style.gridColumn = String( row % 2 ? columns - position : position + 1 );
		cell.style.gridRow = String( row + 1 );
	} );
}
