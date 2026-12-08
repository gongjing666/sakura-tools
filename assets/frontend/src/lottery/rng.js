/**
 * Browser-side recomputation of the draw commitment.
 *
 * This is not a display of the server's "verified" boolean: the browser loads
 * the published proof and re-derives the roll, the commitment hash and the
 * winning weight range with Web Crypto. A mismatch is reported as a failure.
 */

const encoder = new TextEncoder();

function toHex( bytes ) {
	return Array.from( new Uint8Array( bytes ) )
		.map( ( value ) => value.toString( 16 ).padStart( 2, '0' ) )
		.join( '' );
}

function hexToBytes( hex ) {
	if ( ! /^[0-9a-f]+$/i.test( hex ) || hex.length % 2 !== 0 ) {
		throw new Error( 'random_proof_encoding' );
	}

	const bytes = new Uint8Array( hex.length / 2 );

	for ( let index = 0; index < bytes.length; index++ ) {
		bytes[ index ] = parseInt( hex.slice( index * 2, index * 2 + 2 ), 16 );
	}

	return bytes;
}

async function sha256Hex( text ) {
	const digest = await crypto.subtle.digest( 'SHA-256', encoder.encode( text ) );

	return toHex( digest );
}

async function hmac( seed, message ) {
	const key = await crypto.subtle.importKey(
		'raw',
		seed,
		{ name: 'HMAC', hash: 'SHA-256' },
		false,
		[ 'sign' ]
	);

	return new Uint8Array( await crypto.subtle.sign( 'HMAC', key, encoder.encode( message ) ) );
}

async function drawRoll( proof ) {
	const seed = hexToBytes( proof.seed );
	const span = proof.max - proof.min + 1;
	const ceiling = Math.floor( 4294967296 / span ) * span;

	// PHP starts the counter at 0 and folds the purpose into the context.
	for ( let counter = 0; counter < 128; counter++ ) {
		const signature = await hmac( seed, proof.context + '|' + proof.purpose + '|' + counter );
		// >>> 0 keeps the big-endian uint32 unsigned; PHP unpack('N') is unsigned.
		const value = (
			( signature[ 0 ] << 24 ) |
			( signature[ 1 ] << 16 ) |
			( signature[ 2 ] << 8 ) |
			signature[ 3 ]
		) >>> 0;

		if ( value < ceiling ) {
			return proof.min + ( value % span );
		}
	}

	throw new Error( 'random_proof_range' );
}

function parseEligible( proof ) {
	const items = proof.eligible_items;

	if (
		! Array.isArray( items ) ||
		! items.length ||
		! items.every(
			( item ) =>
				Array.isArray( item ) &&
				2 === item.length &&
				Number.isInteger( item[ 0 ] ) &&
				Number.isInteger( item[ 1 ] ) &&
				item[ 1 ] > 0
		)
	) {
		throw new Error( 'random_proof_weights' );
	}

	return items;
}

export async function verifyProof( proof ) {
	if ( ! proof || 'object' !== typeof proof ) {
		return { ok: false, message: '随机证明字段不完整' };
	}
	if ( ! ( window.crypto && crypto.subtle ) ) {
		return { ok: false, message: '当前浏览器不支持 Web Crypto 独立复算' };
	}

	try {
		if ( 'hmac_sha256_commit_v1' !== proof.version ) {
			return { ok: false, message: '随机证明算法不受支持' };
		}
		if ( 'HMAC-SHA256/rejection-sampling/uint32be' !== proof.random_method ) {
			return { ok: false, message: '随机证明算法不受支持' };
		}

		const commitment = await sha256Hex( proof.seed + '|' + proof.context );

		if ( commitment !== proof.commitment ) {
			return { ok: false, message: '随机种子与预先承诺不匹配' };
		}

		const roll = await drawRoll( proof );

		if ( roll !== proof.roll ) {
			return { ok: false, message: '浏览器复算点数与结算点数不一致' };
		}

		if ( 'dice' === proof.purpose ) {
			if ( 1 !== proof.min || 6 !== proof.max ) {
				return { ok: false, message: '骰子证明范围无效' };
			}

			return { ok: true, message: '浏览器已独立验证承诺与骰子点数。' };
		}

		if ( 'pool' !== proof.purpose ) {
			return { ok: false, message: '随机证明算法不受支持' };
		}

		const items = parseEligible( proof );
		let total = 0;
		let hit = null;

		for ( const [ id, weight ] of items ) {
			const start = total + 1;

			total += weight;

			if ( ! hit && roll >= start && roll <= total ) {
				hit = { id, start, end: total };
			}
		}

		if ( total !== proof.max || ( await sha256Hex( JSON.stringify( items ) ) ) !== proof.eligible_hash ) {
			return { ok: false, message: '候选权重总数或摘要不一致' };
		}
		if (
			! hit ||
			hit.id !== proof.selected_pool_item_id ||
			hit.start !== proof.selected_range_start ||
			hit.end !== proof.selected_range_end
		) {
			return { ok: false, message: '随机点数与命中奖项区间不一致' };
		}

		return { ok: true, message: '浏览器已独立验证承诺、随机点数及命中奖项区间。' };
	} catch ( error ) {
		const messages = {
			random_proof_encoding: '随机证明编码无效',
			random_proof_range: '随机证明范围无效',
			random_proof_weights: '奖池候选权重证据无效',
		};

		return { ok: false, message: messages[ error.message ] || '随机证明验证失败' };
	}
}
