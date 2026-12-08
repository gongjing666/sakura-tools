/**
 * User-center lottery tab behavior.
 *
 * The tab is rendered by PHP and may arrive later through Zibll's tab AJAX,
 * so every interaction is delegated from the document. JavaScript only adds
 * behavior: switching the two server-rendered lists, paging/filtering through
 * REST, copying a card/coupon code, and submitting a physical-prize claim.
 */
( function () {
	'use strict';

	if ( window.__sakuraLotteryCenterBound ) {
		return;
	}
	window.__sakuraLotteryCenterBound = true;

	const config = window.sakuraLotteryCenter || null;
	const strings = ( config && config.strings ) || {};
	const rest = ( config && config.rest ) || {};
	const pendingRequests = new WeakMap();

	function text( key, fallback ) {
		return strings[ key ] || fallback || '';
	}

	function rootOf( node ) {
		return node && node.closest ? node.closest( '.sakura-lottery-center' ) : null;
	}

	function all( root, selector ) {
		return Array.prototype.slice.call( root.querySelectorAll( selector ) );
	}

	function toast( root, message, tone ) {
		const node = root ? root.querySelector( '[data-slc-toast]' ) : null;

		if ( ! node || ! message ) {
			return;
		}

		node.textContent = message;
		node.classList.toggle( 'is-danger', 'danger' === tone );
		node.hidden = false;

		if ( node.__sakuraTimer ) {
			clearTimeout( node.__sakuraTimer );
		}

		node.__sakuraTimer = setTimeout( function () {
			node.hidden = true;
		}, 3600 );
	}

	function setView( root, view ) {
		all( root, '[data-slc-tab]' ).forEach( function ( button ) {
			const active = button.getAttribute( 'data-slc-tab' ) === view;

			button.classList.toggle( 'is-active', active );
			button.setAttribute( 'aria-selected', active ? 'true' : 'false' );
		} );

		all( root, '[data-slc-panel]' ).forEach( function ( panel ) {
			const active = panel.getAttribute( 'data-slc-panel' ) === view;

			panel.classList.toggle( 'is-active', active );
			panel.hidden = ! active;
		} );
	}

	function fallbackCopy( value, done, fail ) {
		try {
			const area = document.createElement( 'textarea' );

			area.value = value;
			area.setAttribute( 'readonly', '' );
			area.style.position = 'fixed';
			area.style.left = '-9999px';
			document.body.appendChild( area );
			area.select();

			const ok = document.execCommand( 'copy' );

			document.body.removeChild( area );

			if ( ok ) {
				done();
			} else {
				fail();
			}
		} catch ( error ) {
			fail();
		}
	}

	function copyText( value, done, fail ) {
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( value ).then( done ).catch( function () {
				fallbackCopy( value, done, fail );
			} );
			return;
		}

		fallbackCopy( value, done, fail );
	}

	function markCopied( trigger ) {
		const code = trigger.closest( '.slc-code' );
		const button = trigger.classList.contains( 'slc-copy' ) ? trigger : code && code.querySelector( '.slc-copy' );
		const target = button || trigger;
		const label = target.querySelector ? target.querySelector( '.slc-copy__label' ) : null;
		const original = label ? label.textContent : '';

		if ( target.classList.contains( 'is-copied' ) ) {
			return;
		}

		target.classList.add( 'is-copied' );

		if ( label ) {
			label.textContent = text( 'copied', '已复制' );
		}

		setTimeout( function () {
			target.classList.remove( 'is-copied' );

			if ( label ) {
				label.textContent = original || text( 'copy', '复制' );
			}
		}, 1600 );
	}

	function apiError( payload, status ) {
		const code = payload && payload.code;

		if ( 403 === status && ( 'rest_cookie_invalid_nonce' === code || 'rest_nonce_invalid' === code ) ) {
			return text( 'expired', '页面已过期，请刷新后重试。' );
		}

		return (
			( payload && payload.message ) ||
			( payload && payload.data && payload.data.message ) ||
			text( 'network', '网络请求失败，请稍后重试。' )
		);
	}

	function activeFilter( root ) {
		const chip = root.querySelector( '.slc-filter__chip.is-active' );

		return chip ? chip.getAttribute( 'data-slc-filter' ) : 'all';
	}

	function setFilter( root, filter ) {
		Array.prototype.forEach.call( root.querySelectorAll( '.slc-filter__chip' ), function ( chip ) {
			const active = chip.getAttribute( 'data-slc-filter' ) === filter;

			chip.classList.toggle( 'is-active', active );
			chip.setAttribute( 'aria-pressed', active ? 'true' : 'false' );
		} );
	}

	function layoutRefresh( root ) {
		const button = root ? root.querySelector( '[data-slc-refresh]' ) : null;
		const hero = root ? root.querySelector( '.slc-hero' ) : null;

		if ( ! button || ! hero ) {
			return;
		}

		let inset = 16;
		const rail = document.querySelector( '.float-right' );

		if ( rail ) {
			const railRect = rail.getBoundingClientRect();
			const heroRect = hero.getBoundingClientRect();
			const overlap = heroRect.right - railRect.left;

			// 只有真的压到卡片上才算，右侧工具条收起或不存在时保持默认。
			if ( overlap > 0 && overlap < 120 ) {
				inset = Math.round( overlap + 8 );
			}
		}

		button.style.setProperty( '--slc-refresh-right', inset + 'px' );
	}

	function activeView( root ) {
		const tab = root.querySelector( '[data-slc-tab].is-active' );

		return tab ? tab.getAttribute( 'data-slc-tab' ) : 'all';
	}

	function applySummary( root, data ) {
		const stats = ( data && data.stats ) || {};
		const display = ( data && data.display ) || {};

		[ 'draws', 'wins', 'pending' ].forEach( function ( key ) {
			const el = root.querySelector( '[data-slc-stat="' + key + '"]' );

			if ( ! el ) {
				return;
			}

			const value = undefined !== display[ key ] ? display[ key ] : stats[ key ];

			if ( undefined !== value ) {
				el.textContent = String( value );
			}
		} );

		const pendingCell = root.querySelector( '[data-slc-stat="pending"]' );
		const pendingBlock = pendingCell ? pendingCell.closest( '.slc-stat' ) : null;

		if ( pendingBlock ) {
			pendingBlock.classList.toggle( 'is-highlight', Number( stats.pending || 0 ) > 0 );
		}

		const spotlight = data && data.spotlight;
		const spotlightText = root.querySelector( '.slc-spotlight__copy small' );

		if ( spotlightText && spotlight && undefined !== spotlight.text ) {
			spotlightText.textContent = spotlight.text;
		}

		( ( data && data.filters ) || [] ).forEach( function ( item ) {
			const chip = root.querySelector( '.slc-filter__chip[data-slc-filter="' + item.key + '"] em' );

			if ( chip ) {
				chip.textContent = String( item.count );
			}
		} );
	}

	async function refreshCenter( button ) {
		const root = rootOf( button );

		if ( ! root || ! rest.summary || ! config || button.classList.contains( 'is-busy' ) ) {
			return;
		}

		button.classList.add( 'is-busy' );
		button.disabled = true;
		button.setAttribute( 'aria-label', text( 'refreshing', '正在刷新…' ) );

		try {
			const url = new URL( rest.summary, window.location.href );
			const response = await fetch( url.toString(), {
				credentials: 'same-origin',
				headers: {
					Accept: 'application/json',
					'X-WP-Nonce': config.nonce || '',
				},
			} );
			const payload = await response.json().catch( function () {
				return null;
			} );

			if ( ! response.ok || ! payload || ! payload.success ) {
				throw new Error( apiError( payload, response.status ) );
			}

			applySummary( root, payload.data || {} );

			const view = activeView( root );
			await loadPage( root, view, 1, currentPer( root, view ), activeFilter( root ), false );

			toast( root, text( 'refreshDone', '数据已更新。' ) );
		} catch ( error ) {
			toast( root, error.message || text( 'refreshFailed', '刷新失败，请稍后重试。' ), 'danger' );
		} finally {
			button.classList.remove( 'is-busy' );
			button.disabled = false;
			button.setAttribute( 'aria-label', text( 'refresh', '刷新抽奖数据' ) );
		}
	}

	function currentPer( root, view ) {
		const pager = root.querySelector( '[data-slc-pager="' + view + '"]' );

		return pager ? Number( pager.getAttribute( 'data-slc-per' ) ) || 10 : 10;
	}

	async function loadPage( root, view, page, per, filter, scroll ) {
		const list = root.querySelector( '[data-slc-list="' + view + '"]' );
		const slot = root.querySelector( '[data-slc-pager-slot="' + view + '"]' );

		if ( ! list || ! slot || ! rest.rows || ! config ) {
			return false;
		}

		if ( pendingRequests.has( root ) ) {
			pendingRequests.get( root ).abort();
		}

		const controller = new AbortController();

		pendingRequests.set( root, controller );
		list.classList.add( 'is-busy' );
		slot.classList.add( 'is-busy' );
		list.setAttribute( 'aria-busy', 'true' );

		try {
			const url = new URL( rest.rows, window.location.href );

			url.searchParams.set( 'view', view );
			url.searchParams.set( 'page', String( page ) );
			url.searchParams.set( 'per_page', String( per ) );
			url.searchParams.set( 'filter', 'wins' === view ? filter : 'all' );

			const response = await fetch( url.toString(), {
				credentials: 'same-origin',
				signal: controller.signal,
				headers: {
					Accept: 'application/json',
					'X-WP-Nonce': config.nonce || '',
				},
			} );
			const payload = await response.json().catch( function () {
				if ( controller.signal.aborted ) {
					throw new DOMException( 'Aborted', 'AbortError' );
				}
				return null;
			} );

			if ( controller.signal.aborted ) {
				return false;
			}

			if ( ! response.ok || ! payload || ! payload.success ) {
				throw new Error( apiError( payload, response.status ) );
			}

			const data = payload.data || {};

			list.innerHTML = data.html || data.empty_html || '';
			slot.innerHTML = data.pager_html || '';

			if ( scroll ) {
				const panel = root.querySelector( '.slc-panel' );

				if ( panel ) {
					panel.scrollIntoView( { block: 'start' } );
				}
			}

			return true;
		} catch ( error ) {
			if ( error && 'AbortError' === error.name ) {
				return false;
			}

			toast( root, error.message || text( 'network', '网络请求失败，请稍后重试。' ), 'danger' );
			return false;
		} finally {
			if ( pendingRequests.get( root ) === controller ) {
				pendingRequests.delete( root );
				list.classList.remove( 'is-busy' );
				slot.classList.remove( 'is-busy' );
				list.removeAttribute( 'aria-busy' );
			}
		}
	}

	async function filterWins( root, filter ) {
		const list = root.querySelector( '[data-slc-list="wins"]' );

		if ( ! list || ! rest.rows || ! config ) {
			return;
		}

		const previous = activeFilter( root );
		const sequence = ( root.__slcFilterSequence || 0 ) + 1;

		root.__slcFilterSequence = sequence;
		setFilter( root, filter );

		const ok = await loadPage( root, 'wins', 1, currentPer( root, 'wins' ), filter, false );

		if ( ! ok && sequence === root.__slcFilterSequence ) {
			setFilter( root, previous );
		}
	}

	function closeDialog( dialog ) {
		if ( ! dialog ) {
			return;
		}

		if ( dialog.close ) {
			dialog.close();
		} else {
			dialog.removeAttribute( 'open' );
		}
	}

	function openClaim( button ) {
		const root = rootOf( button );
		const dialog = root ? root.querySelector( '#slc-claim-dialog' ) : null;
		const form = dialog ? dialog.querySelector( '#slc-claim-form' ) : null;

		if ( ! dialog || ! form ) {
			return;
		}

		form.reset();
		form.elements.request_id.value = button.getAttribute( 'data-slc-claim' ) || '';

		// 实物收集地址，虚拟奖品收集接收账号；同一张弹窗按奖品类型切换字段。
		const kind = button.getAttribute( 'data-slc-claim-type' ) || 'physical';
		const virtual = 'virtual' === kind;
		form.setAttribute( 'data-slc-claim-kind', kind );

		const prize = root.querySelector( '[data-slc-claim-prize]' );
		const prizeName = button.getAttribute( 'data-slc-prize' ) || '';
		const error = root.querySelector( '[data-slc-claim-error]' );
		const submit = form.querySelector( '[data-slc-claim-submit]' );
		const title = form.querySelector( '#slc-claim-title' );
		const physicalGroup = form.querySelector( '[data-slc-claim-physical]' );
		const virtualGroup = form.querySelector( '[data-slc-claim-virtual]' );

		if ( physicalGroup ) {
			physicalGroup.hidden = virtual;
		}

		if ( virtualGroup ) {
			virtualGroup.hidden = ! virtual;
		}

		[ 'name', 'phone', 'address' ].forEach( function ( name ) {
			if ( form.elements[ name ] ) {
				form.elements[ name ].required = ! virtual;
			}
		} );

		if ( form.elements.account ) {
			form.elements.account.required = virtual;
		}

		if ( title ) {
			title.textContent = virtual
				? text( 'claimVirtualTitle', '填写接收信息' )
				: text( 'claimTitle', '填写领取信息' );
		}

		if ( prize ) {
			const editHint = button.getAttribute( 'data-slc-claim-edit' )
				? text( virtual ? 'claimVirtualEditHint' : 'claimEditHint', virtual ? '修改将覆盖之前提交的接收信息。' : '修改将覆盖之前提交的收货信息。' )
				: '';
			const headline = prizeName ? '领取「' + prizeName + '」' : '';

			prize.textContent = [ headline, editHint ].filter( Boolean ).join( ' ' );
		}

		if ( error ) {
			error.hidden = true;
			error.textContent = '';
		}

		if ( submit ) {
			submit.disabled = false;
			submit.textContent = virtual
				? text( 'claimVirtualSubmit', '提交接收信息' )
				: text( 'claimSubmit', '提交领取信息' );
		}

		if ( dialog.showModal ) {
			dialog.showModal();
		} else {
			dialog.setAttribute( 'open', 'open' );
		}

		setTimeout( function () {
			const first = form.querySelector( virtual ? 'input[name="account"]' : 'input[name="name"]' );

			if ( first ) {
				first.focus();
			}
		}, 40 );
	}

	function markClaimed( root, requestId ) {
		const rows = root.querySelectorAll( '[data-slc-record="' + requestId + '"]' );

		if ( ! rows.length ) {
			return;
		}

		let wasPending = false;

		Array.prototype.forEach.call( rows, function ( row ) {
			const status = row.querySelector( '[data-slc-status]' );
			const action = row.querySelector( '[data-slc-claim]' );
			const virtual = 'virtual' === ( action && action.getAttribute( 'data-slc-claim-type' ) );
			const code = status ? status.getAttribute( 'data-slc-status-code' ) : '';

			if ( 'pending_claim' === code || 'manual_pending' === code ) {
				wasPending = true;
			}

			if ( status ) {
				status.className = 'slc-status is-warning';
				status.setAttribute( 'data-slc-status-code', 'claim_submitted' );
				status.textContent = virtual
					? text( 'claimVirtualSubmittedStatus', '待发放' )
					: text( 'claimSubmittedStatus', '待发货' );
			}

			const note = row.querySelector( '[data-slc-note]' );

			if ( note ) {
				note.textContent = virtual
					? text( 'claimVirtualSubmittedNote', '接收信息已提交，等待发放。' )
					: text( 'claimSubmittedNote', '领取信息已提交，等待发货。' );
			}

			if ( action ) {
				if ( virtual ) {
					action.setAttribute( 'data-slc-claim-edit', '1' );
				}

				action.textContent = virtual
					? text( 'claimVirtualModify', '修改接收信息' )
					: text( 'modifyClaim', '修改领取信息' );
			}
		} );

		if ( wasPending ) {
			const stat = root.querySelector( '[data-slc-stat="pending"]' );
			const badge = root.querySelector( '.slc-spotlight__badge' );

			if ( stat ) {
				const current = parseInt( stat.textContent.replace( /[^\d]/g, '' ), 10 );

				if ( ! isNaN( current ) && current > 0 ) {
					stat.textContent = String( current - 1 );
				}

				if ( 0 === ( parseInt( stat.textContent.replace( /[^\d]/g, '' ), 10 ) || 0 ) ) {
					const block = stat.closest( '.slc-stat' );

					if ( block ) {
						block.classList.remove( 'is-highlight' );
					}
				}
			}

			if ( badge ) {
				const count = parseInt( badge.textContent.replace( /[^\d]/g, '' ), 10 );

				if ( ! isNaN( count ) && count > 1 ) {
					badge.textContent = text( 'pendingBadge', '待领取 %s 件' ).replace( '%s', String( count - 1 ) );
				} else {
					badge.remove();
				}
			}
		}
	}

	async function submitClaim( event ) {
		const form = event.target;

		if ( ! form || 'slc-claim-form' !== form.id ) {
			return;
		}

		event.preventDefault();

		const root = rootOf( form );
		const dialog = form.closest( 'dialog' );
		const error = root ? root.querySelector( '[data-slc-claim-error]' ) : null;
		const submit = form.querySelector( '[data-slc-claim-submit]' );
		const data = new FormData( form );
		const requestId = Number( data.get( 'request_id' ) || 0 );

		if ( ! root || ! requestId || ! rest.claim || ! config ) {
			return;
		}

		if ( error ) {
			error.hidden = true;
			error.textContent = '';
		}

		const original = submit ? submit.textContent : '';

		if ( submit ) {
			submit.disabled = true;
			submit.textContent = text( 'submitting', '提交中…' );
		}

		const virtual = 'virtual' === ( form.getAttribute( 'data-slc-claim-kind' ) || 'physical' );
		const body = virtual
			? {
				request_id: requestId,
				account: data.get( 'account' ),
				note: data.get( 'note' ),
			}
			: {
				request_id: requestId,
				name: data.get( 'name' ),
				phone: data.get( 'phone' ),
				address: data.get( 'address' ),
			};

		try {
			const response = await fetch( rest.claim, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					Accept: 'application/json',
					'Content-Type': 'application/json',
					'X-WP-Nonce': config.nonce || '',
				},
				body: JSON.stringify( body ),
			} );
			const payload = await response.json().catch( function () {
				return null;
			} );

			if ( ! response.ok || ! payload || ! payload.success ) {
				throw new Error( apiError( payload, response.status ) );
			}

			markClaimed( root, requestId );
			closeDialog( dialog );
			toast( root, ( payload.data && payload.data.message ) || text( virtual ? 'claimVirtualSuccess' : 'claimSuccess', '领取信息已提交。' ) );
		} catch ( failure ) {
			if ( error ) {
				error.textContent = failure.message || text( 'claimFailed', '提交失败，请稍后再试。' );
				error.hidden = false;
			}

			if ( submit ) {
				submit.disabled = false;
				submit.textContent = original || text( 'claimSubmit', '提交领取信息' );
			}
		}
	}

	// 原生 <dialog> 的 Esc 在主题里会被吞掉，这里自己收口：Esc 关掉当前弹窗。
	function layoutAll() {
		all( document, '.sakura-lottery-center' ).forEach( layoutRefresh );
	}

	layoutAll();
	window.addEventListener( 'resize', function () {
		window.requestAnimationFrame( layoutAll );
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' !== event.key ) {
			return;
		}

		const open = document.querySelector( 'dialog.slc-dialog[open]' );

		if ( open ) {
			event.preventDefault();
			closeDialog( open );
		}
	} );

	document.addEventListener( 'click', function ( event ) {
		if ( ! ( event.target instanceof Element ) ) {
			return;
		}

		const tab = event.target.closest( '[data-slc-tab]' );

		if ( tab ) {
			const root = rootOf( tab );

			if ( root ) {
				setView( root, tab.getAttribute( 'data-slc-tab' ) );
			}
			return;
		}

		const jump = event.target.closest( '[data-slc-jump]' );

		if ( jump ) {
			const root = rootOf( jump );

			if ( root ) {
				const filter = jump.getAttribute( 'data-slc-jump' ) || 'high';
				const panel = root.querySelector( '.slc-panel' );

				setView( root, 'wins' );
				filterWins( root, filter );

				if ( panel ) {
					panel.scrollIntoView( { block: 'start' } );
				}
			}
			return;
		}

		const chip = event.target.closest( '.slc-filter__chip' );

		if ( chip ) {
			const root = rootOf( chip );

			if ( root ) {
				filterWins( root, chip.getAttribute( 'data-slc-filter' ) || 'all' );
			}
			return;
		}

		const pageButton = event.target.closest( '.slc-pager__link[data-slc-page]' );

		if ( pageButton ) {
			const pager = pageButton.closest( '[data-slc-pager]' );
			const root = pager ? rootOf( pager ) : null;
			const target = pageButton.getAttribute( 'data-slc-page' );

			if ( root && pager && target && ! pageButton.disabled ) {
				loadPage(
					root,
					pager.getAttribute( 'data-slc-pager' ) || 'all',
					Number( target ),
					Number( pager.getAttribute( 'data-slc-per' ) ) || 10,
					pager.getAttribute( 'data-slc-filter' ) || 'all',
					true
				);
			}
			return;
		}

		const perButton = event.target.closest( '.slc-pager__link[data-slc-per]' );

		if ( perButton ) {
			const pager = perButton.closest( '[data-slc-pager]' );
			const root = pager ? rootOf( pager ) : null;

			if ( root && pager && ! perButton.classList.contains( 'is-current' ) ) {
				const view = pager.getAttribute( 'data-slc-pager' ) || 'all';

				loadPage(
					root,
					view,
					1,
					Number( perButton.getAttribute( 'data-slc-per' ) ) || 10,
					'wins' === view ? activeFilter( root ) : 'all',
					true
				);
			}
			return;
		}

		const dialog = event.target.closest( 'dialog.slc-dialog' );

		if ( dialog && event.target === dialog ) {
			closeDialog( dialog );
			return;
		}

		const close = event.target.closest( '[data-slc-dialog-close]' );

		if ( close ) {
			closeDialog( close.closest( 'dialog' ) );
			return;
		}

		const refresh = event.target.closest( '[data-slc-refresh]' );

		if ( refresh ) {
			refreshCenter( refresh );
			return;
		}

		const proof = event.target.closest( '[data-slc-proof]' );

		if ( proof ) {
			const root = rootOf( proof );
			const dialog = root ? root.querySelector( '#slc-proof-dialog' ) : null;

			if ( dialog ) {
				const img = dialog.querySelector( '[data-slc-proof-img]' );
				const prize = dialog.querySelector( '[data-slc-proof-prize]' );

				if ( img ) {
					img.src = proof.getAttribute( 'data-slc-proof' ) || '';
				}

				if ( prize ) {
					prize.textContent = proof.getAttribute( 'data-slc-proof-prize' ) || '';
				}

				if ( dialog.showModal ) {
					dialog.showModal();
				} else {
					dialog.setAttribute( 'open', 'open' );
				}
			}
			return;
		}

		const copy = event.target.closest( '[data-slc-copy]' );

		if ( copy ) {
			const root = rootOf( copy );
			const value = copy.getAttribute( 'data-slc-copy' );

			copyText(
				value,
				function () {
					markCopied( copy );
				},
				function () {
					toast( root, text( 'network', '网络请求失败，请稍后重试。' ), 'danger' );
				}
			);
			return;
		}

		const claim = event.target.closest( '[data-slc-claim]' );

		if ( claim ) {
			openClaim( claim );
			return;
		}

	} );

	document.addEventListener( 'submit', submitClaim );

	function markSidebarEntry() {
		const boxes = document.querySelectorAll( '.user-icon-but-box' );

		Array.prototype.forEach.call( boxes, function ( box ) {
			if ( box.querySelector( '.icon-but-lottery' ) ) {
				box.classList.add( 'slc-has-lottery' );
			}
		} );
	}

	markSidebarEntry();
	document.addEventListener( 'DOMContentLoaded', markSidebarEntry );

	document.addEventListener( 'keydown', function ( event ) {
		if ( ( 'Enter' !== event.key && ' ' !== event.key ) || ! event.target.matches ) {
			return;
		}

		if ( event.target.matches( '[data-slc-copy][role="button"]' ) ) {
			event.preventDefault();
			event.target.click();
		}
	} );
}() );
