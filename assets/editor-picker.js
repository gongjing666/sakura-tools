/**
 * Editor file panel — placement, entry card, insert.
 *
 * The file manager itself is the user-centre manager: it
 * owns loading, upload, new folder, rename, move, delete-request, search and
 * paging. This file only
 *
 *   - sizes and places the panel next to the article column,
 *   - opens / closes it from the sidebar card,
 *   - turns a picked file into Zibll's native editor markup.
 *
 * Clicking a file name opens it in the user centre. Here that would throw the
 * writer out of the page, so clicks on `[data-sufm-open-file]` are captured
 * before the manager sees them and turn into a selection instead. Double click
 * inserts.
 */
( function () {
	'use strict';

	var cfg = window.SUFM_EDITOR;

	if ( ! cfg ) {
		return;
	}

	var panel = document.getElementById( 'sufm-picker' );

	if ( ! panel ) {
		return;
	}

	var doc = document;
	var body = doc.body;
	var root = doc.documentElement;
	var t = cfg.strings || {};

	var MIN_WIDTH = Math.max( 960, Number( cfg.minWidth ) || 1360 );
	var POSTS_SCREEN = 'posts' === cfg.screen;
	var GAP = 16;
	var EDGE = 16;
	// Focus mode: the panel and the writing column are one block that uses the
	// viewport instead of the theme's content-width setting. 55/45, with the
	// the user-centre sheet (1030px) as the panel ceiling.
	var PANEL_MIN = 620;
	var PANEL_SHARE = 0.55;
	var PANEL_MAX = 1030;
	var state = {
		width: 0,
		height: 0,
		editor: null,
		picked: null,
		checked: [],
		bookmark: null,
		loading: 0
	};

	var el = {
		files: panel.querySelector( '#sufm-files' ),
		picked: panel.querySelector( '[data-sufm-picked]' ),
		insert: panel.querySelector( '[data-sufm-insert]' ),
		close: panel.querySelector( '[data-sufm-close]' )
	};

	function esc( value ) {
		return String( value == null ? '' : value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#39;' );
	}

	function human( bytes ) {
		var n = Number( bytes ) || 0;

		if ( n >= 1073741824 ) {
			var gb = n / 1073741824;

			return ( gb >= 10 ? Math.round( gb ) : Math.round( gb * 10 ) / 10 ) + ' GB';
		}

		if ( n >= 1048576 ) {
			var mb = n / 1048576;

			return ( mb >= 10 ? Math.round( mb ) : Math.round( mb * 10 ) / 10 ) + ' MB';
		}

		if ( n > 0 ) {
			return Math.max( 1, Math.round( n / 1024 ) ) + ' KB';
		}

		return '';
	}

	function api( query ) {
		return fetch( cfg.restUrl + 'picker/item?' + query, {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce }
		} ).then( function ( res ) {
			return res.json().then( function ( payload ) {
				if ( ! res.ok ) {
					throw new Error( ( payload && payload.message ) || 'error' );
				}

				return payload;
			} );
		} );
	}

	/* ---------- placement ---------- */

	var wrap = null;
	var layout = null;
	var container = null;
	var saved = null;
	var cardObserver = null;

	function findHosts() {
		if ( wrap && layout && doc.contains( wrap ) && doc.contains( layout ) ) {
			return true;
		}

		wrap = doc.querySelector( '.content-wrap' );
		layout = doc.querySelector( '.content-layout' );
		container = wrap && wrap.parentElement && wrap.parentElement.classList.contains( 'container' )
			? wrap.parentElement
			: ( wrap ? wrap.closest( '.container' ) : null );

		if ( ! wrap || ! layout ) {
			wrap = null;
			layout = null;

			return false;
		}

		return true;
	}

	function mount() {
		if ( ! findHosts() ) {
			return false;
		}

		// The panel is fixed to the viewport, so it must not live under a host the
		// theme can transform; <body> is the only ancestor it never touches.
		if ( panel.parentNode !== body ) {
			body.appendChild( panel );
		}

		return true;
	}

	/*
	 * Where the panel may stick. The theme slides the header out of view while
	 * scrolling down (`.scroll-down.nav-fixed .header.scroll-down-hide`), so this
	 * reads the live position instead of the nominal height -- a static 84px
	 * offset was leaving a blank band above the panel as soon as it stuck.
	 */
	function headerOffset() {
		var header = doc.querySelector( '.header' );

		if ( ! header ) {
			return 16;
		}

		var rect = header.getBoundingClientRect();

		if ( rect.bottom <= 0 || rect.height <= 0 ) {
			return 16;
		}

		return Math.max( 16, Math.round( rect.bottom ) + 16 );
	}

	function findFrame() {
		return doc.querySelector( 'main.container' ) || doc.querySelector( 'main' ) || ( wrap ? wrap.parentElement : null );
	}

	function panelWidth( available ) {
		return Math.max( PANEL_MIN, Math.min( PANEL_MAX, Math.round( available * PANEL_SHARE ) ) );
	}

	function place() {
		if ( panel.hidden || ! findHosts() ) {
			return;
		}

		var frame = findFrame();

		if ( ! saved ) {
			saved = {
				left: layout.style.marginLeft,
				right: layout.style.marginRight,
				frameWidth: frame ? frame.style.width : '',
				frameMax: frame ? frame.style.maxWidth : '',
				framePad: frame ? frame.style.padding : '',
				wrapWidth: wrap.style.width,
				wrapMax: wrap.style.maxWidth,
				wrapPad: wrap.style.padding,
				wrapMarginLeft: wrap.style.marginLeft,
				wrapMarginRight: wrap.style.marginRight,
				wrapFloat: wrap.style.float,
				layoutWidth: layout.style.width,
				containerWidth: container ? container.style.width : '',
				containerMax: container ? container.style.maxWidth : '',
				containerPad: container ? container.style.padding : '',
				containerMarginLeft: container ? container.style.marginLeft : '',
				containerMarginRight: container ? container.style.marginRight : '',
				containerFloat: container ? container.style.float : '',
				// The page's own writing-column width, measured before anything is
				// changed: it is the ceiling after the panel opens.
				writing: Math.round( layout.getBoundingClientRect().width )
			};
		}

		body.classList.add( 'sufm-picker--focus' );

		var viewportW = doc.documentElement.clientWidth || window.innerWidth;
		var viewportH = doc.documentElement.clientHeight || window.innerHeight;
		var available = Math.max( 960, viewportW - 2 * EDGE );
		var width;

		if ( POSTS_SCREEN ) {
			// Zibll's post editor starts with a much wider writing column than the
			// article editor. Keep that width whenever the viewport allows it and
			// shrink the panel first; only the overflow comes out of the writing
			// column.
			var wish = saved.writing > 0 ? saved.writing : available - GAP - PANEL_MIN;
			var roomForWriting = Math.max( 0, available - GAP - PANEL_MIN );
			var maxPanel = Math.min( PANEL_MAX, Math.round( available * PANEL_SHARE ) );

			width = Math.max( PANEL_MIN, Math.min( maxPanel, available - GAP - Math.min( wish, roomForWriting ) ) );
		} else {
			width = panelWidth( available );
		}

		var free = Math.max( 320, available - width - GAP );
		var writing = Math.min( free, saved.writing > 0 ? saved.writing : free );
		var total = width + GAP + writing;

		// Break the theme's content-width setting: the pair owns the viewport.
		// Some Zibll templates (the BBS post editor) wrap the content in an
		// extra `.container` whose max-width/padding is what really clips the
		// writing column; clearing only `main` leaves that inner box at 1400px.
		if ( container ) {
			container.style.width = '100%';
			container.style.maxWidth = 'none';
			container.style.padding = '0';
			container.style.marginLeft = '0';
			container.style.marginRight = '0';
			container.style.float = 'none';
		}

		if ( frame ) {
			frame.style.maxWidth = 'none';
			frame.style.width = '100%';
			frame.style.padding = '0';
		}

		wrap.style.maxWidth = 'none';
		wrap.style.width = available + 'px';
		wrap.style.padding = '0';
		wrap.style.marginLeft = 'auto';
		wrap.style.marginRight = 'auto';
		wrap.style.float = 'none';

		var wrapRect = wrap.getBoundingClientRect();
		var offset = Math.max( 0, Math.round( ( wrapRect.width - total ) / 2 ) );
		var card = doc.querySelector( '.editor-main-box' ) || layout;
		var crect = card.getBoundingClientRect();
		var top = Math.max( headerOffset(), Math.round( crect.top ) );
		var height = Math.max( 480, Math.round( crect.height ) );

		// The editor card is often taller than the viewport; in that case the
		// panel grows to the fold so both cards visibly end on the same line.
		if ( top + height > viewportH ) {
			height = Math.max( 480, viewportH - top );
		}

		// The theme reserves the parameter column with margin-right on the layout;
		// hiding the sidebar alone leaves that hole. Clear it and indent instead.
		layout.style.width = writing + 'px';
		layout.style.marginRight = '0px';
		layout.style.marginLeft = ( offset + width + GAP ) + 'px';

		panel.style.position = 'fixed';
		panel.style.left = Math.max( EDGE, Math.round( wrapRect.left + offset ) ) + 'px';
		panel.style.top = top + 'px';
		panel.style.width = width + 'px';
		panel.style.height = height + 'px';
		panel.style.setProperty( '--sufm-cols', Math.max( 2, Math.min( 5, Math.floor( ( width - 50 ) / 190 ) ) ) );
		panel.classList.toggle( 'is-wide', width >= 860 );
		panel.classList.toggle( 'is-narrow', width < 700 );

		state.width = width;
		state.height = height;
	}

	function dock() {
		if ( panel.hidden || ! findHosts() ) {
			return;
		}

		var viewportH = doc.documentElement.clientHeight || window.innerHeight;
		var card = doc.querySelector( '.editor-main-box' ) || layout;
		var crect = card.getBoundingClientRect();
		var top = Math.max( headerOffset(), Math.round( crect.top ) );

		// The panel only owns the part of the writing card that is actually on
		// screen: its bottom stops 8px above the card's bottom. When a long post
		// scrolls to the footer, the panel shrinks with the card instead of
		// hanging over the theme footer.
		var bottom = Math.min( viewportH, Math.round( crect.bottom ) - 8 );
		var height = Math.max( 320, bottom - top );

		panel.style.top = top + 'px';
		panel.style.height = height + 'px';
	}

	function release() {
		body.classList.remove( 'sufm-picker--focus' );

		var frame = findFrame();

		if ( layout ) {
			layout.style.marginLeft = saved ? saved.left : '';
			layout.style.marginRight = saved ? saved.right : '';
			layout.style.width = saved ? saved.layoutWidth : '';
		}

		if ( container ) {
			container.style.width = saved ? saved.containerWidth : '';
			container.style.maxWidth = saved ? saved.containerMax : '';
			container.style.padding = saved ? saved.containerPad : '';
			container.style.marginLeft = saved ? saved.containerMarginLeft : '';
			container.style.marginRight = saved ? saved.containerMarginRight : '';
			container.style.float = saved ? saved.containerFloat : '';
		}

		if ( frame ) {
			frame.style.width = saved ? saved.frameWidth : '';
			frame.style.maxWidth = saved ? saved.frameMax : '';
			frame.style.padding = saved ? saved.framePad : '';
		}

		wrap.style.width = saved ? saved.wrapWidth : '';
		wrap.style.maxWidth = saved ? saved.wrapMax : '';
		wrap.style.padding = saved ? saved.wrapPad : '';
		wrap.style.marginLeft = saved ? saved.wrapMarginLeft : '';
		wrap.style.marginRight = saved ? saved.wrapMarginRight : '';
		wrap.style.float = saved ? saved.wrapFloat : '';

		saved = null;
		state.width = 0;
		state.height = 0;

		panel.classList.remove( 'is-away', 'is-narrow' );
		panel.style.position = '';
		panel.style.left = '';
		panel.style.top = '';
		panel.style.width = '';
		panel.style.height = '';
	}
	/* ---------- open / close ---------- */

	function open( editor ) {
		if ( window.innerWidth < MIN_WIDTH ) {
			return;
		}

		state.editor = editor || state.editor;

		if ( ! mount() ) {
			return;
		}

		panel.hidden = false;
		place();
		watchCard();
		setExpanded( true );

		// The list may have grown while the panel was closed (the theme uploads
		// pasted images on its own), so the manager refreshes on open.
		document.dispatchEvent( new CustomEvent( 'sufm:panel-open' ) );
	}

	/*
	 * The editor card changes height without a scroll or a resize: removing the
	 * featured image, toggling a theme block, TinyMCE growing. Watch the card
	 * itself so the panel re-places on every size change.
	 */
	function watchCard() {
		if ( 'undefined' === typeof window.ResizeObserver ) {
			return;
		}

		var card = doc.querySelector( '.editor-main-box' ) || layout;

		if ( ! card || ( cardObserver && cardObserver.__target === card ) ) {
			return;
		}

		if ( cardObserver ) {
			cardObserver.disconnect();
		}

		cardObserver = new window.ResizeObserver( function () {
			if ( panel.hidden ) {
				return;
			}

			window.requestAnimationFrame( dock );
		} );

		cardObserver.__target = card;
		cardObserver.observe( card );
	}

	function close() {
		panel.hidden = true;

		if ( cardObserver ) {
			cardObserver.disconnect();
			cardObserver = null;
		}
		state.picked = null;
		markPicked( null );
		updatePicked();
		release();
		setExpanded( false );
	}

	function toggle( editor ) {
		if ( panel.hidden ) {
			open( editor );
		} else {
			close();
		}
	}

	/* ---------- entry card ---------- */

	var trigger = null;
	var triggerState = null;

	/*
	 * Resolved lazily: the card is printed in wp_footer, and a cached node goes
	 * stale the moment anything re-renders the sidebar.
	 */
	function getTrigger() {
		if ( trigger && doc.contains( trigger ) ) {
			return trigger;
		}

		trigger = doc.getElementById( 'sufm-picker-trigger' );
		triggerState = trigger ? trigger.querySelector( '[data-sufm-trigger-state]' ) : null;

		return trigger;
	}

	function mountTrigger() {
		var node = getTrigger();

		if ( ! node ) {
			return false;
		}

		if ( window.innerWidth < MIN_WIDTH ) {
			node.hidden = true;

			return false;
		}

		var side = doc.querySelector( '.sidebar.show-sidebar' ) || doc.querySelector( '.sidebar' );

		if ( side ) {
			var first = side.firstElementChild;

			node.classList.remove( 'is-floating' );

			if ( first && first.classList.contains( 'but-average' ) ) {
				if ( node.parentNode !== side || node.previousElementSibling !== first ) {
					side.insertBefore( node, first.nextSibling );
				}
			} else if ( node.parentNode !== side || side.firstElementChild !== node ) {
				side.insertBefore( node, first || null );
			}
		} else if ( node.parentNode !== body ) {
			body.appendChild( node );
			node.classList.add( 'is-floating' );
		}

		node.hidden = false;
		setExpanded( ! panel.hidden );

		return true;
	}

	function setExpanded( on ) {
		var node = getTrigger();

		if ( ! node ) {
			return;
		}

		node.setAttribute( 'aria-expanded', on ? 'true' : 'false' );

		if ( triggerState ) {
			triggerState.textContent = on ? ( t.collapse || '收起' ) : ( t.expand || '展开' );
		}
	}

	/* ---------- pick ---------- */

	function markPicked( node ) {
		Array.prototype.forEach.call( panel.querySelectorAll( '.is-picked' ), function ( other ) {
			other.classList.remove( 'is-picked' );
		} );

		if ( node ) {
			node.classList.add( 'is-picked' );
		}
	}

	function nodeInfo( node ) {
		if ( ! node ) {
			return null;
		}

		var name = node.querySelector( '.sufm-row-name, .sufm-grid-name' );
		var meta = node.querySelector( '.sufm-row-meta, .sufm-grid-sub' );

		return {
			id: Number( node.getAttribute( 'data-sufm-file' ) || 0 ),
			name: name ? name.textContent.trim() : '',
			meta: meta ? meta.textContent.replace( /\s+/g, ' ' ).trim() : ''
		};
	}

	function pickNode( node ) {
		var info = nodeInfo( node );

		if ( ! info || ! info.id ) {
			return;
		}

		state.picked = info;
		markPicked( node );
		updatePicked();

		// The manager owns Shift/Ctrl ranges; a plain pick still sets the
		// anchor so Shift-clicking from here starts at this file.
		document.dispatchEvent( new CustomEvent( 'sufm:file-picked', { detail: { id: info.id } } ) );
	}

	/*
	 * The manager owns the checkboxes (`state.selection`), but not the order the
	 * user ticked them, and `Object.keys()` on numeric ids would come back in id
	 * order anyway. Keep our own click order and reconcile it against the DOM,
	 * because every re-render rebuilds the boxes from the manager's map.
	 */
	function checkedIds() {
		var seen = {};
		var dom = [];

		Array.prototype.forEach.call( panel.querySelectorAll( '.sufm-check[data-sufm-select]' ), function ( box ) {
			var id = Number( box.getAttribute( 'data-sufm-select' ) || 0 );

			if ( ! id || ! box.checked || box.disabled || seen[ id ] ) {
				return;
			}

			seen[ id ] = true;
			dom.push( id );
		} );

		var order = [];

		state.checked.forEach( function ( id ) {
			if ( seen[ id ] && order.indexOf( id ) === -1 ) {
				order.push( id );
			}
		} );
		dom.forEach( function ( id ) {
			if ( order.indexOf( id ) === -1 ) {
				order.push( id );
			}
		} );

		return order;
	}

	function clearChecked() {
		state.checked = [];

		Array.prototype.forEach.call( panel.querySelectorAll( '.sufm-check[data-sufm-select]' ), function ( box ) {
			if ( ! box.checked ) {
				return;
			}

			box.checked = false;
			box.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	}

	function updatePicked() {
		if ( ! el.insert || ! el.picked ) {
			return;
		}

		var ids = checkedIds();

		state.checked = ids;

		if ( ids.length > 1 ) {
			el.insert.disabled = false;
			el.insert.textContent = ( t.insertMany || '插入 %d 个' ).replace( '%d', ids.length );
			el.picked.innerHTML = '<b>' + esc( ( t.picked || '已选 %d 项' ).replace( '%d', ids.length ) ) + '</b>' +
				'<small>' + esc( t.orderHint || '图片优先，按勾选顺序插入' ) + '</small>';

			return;
		}

		el.insert.textContent = t.insert || '插入';

		if ( 1 === ids.length ) {
			var node = panel.querySelector( '[data-sufm-file="' + ids[ 0 ] + '"]' );
			var one = nodeInfo( node );

			if ( one && one.id ) {
				state.picked = one;
				markPicked( node );
			}
		}

		if ( ! state.picked ) {
			el.insert.disabled = true;
			el.picked.textContent = t.pickHint || '单击选中，双击插入，也可拖到正文';

			return;
		}

		el.insert.disabled = false;
		el.picked.innerHTML = '<b>' + esc( state.picked.name ) + '</b>' +
			'<small>' + esc( state.picked.meta ) + '</small>';
	}

	/* ---------- insert ---------- */

	function toast( message ) {
		var box = doc.getElementById( 'sufm-toast' );

		if ( ! box ) {
			box = doc.createElement( 'div' );
			box.id = 'sufm-toast';
			box.className = 'sufm-editor-toast';
			box.hidden = true;
			body.appendChild( box );
		}

		box.textContent = message;
		box.hidden = false;

		window.setTimeout( function () {
			box.hidden = true;
		}, 2400 );
	}

	function activeEditor() {
		if ( state.editor && state.editor.insertContent ) {
			return state.editor;
		}

		if ( window.tinymce ) {
			return window.tinymce.get( cfg.editorId );
		}

		return null;
	}

	function buildHtml( item ) {
		var name = esc( item.name );
		var mime = item.mime || '';

		if ( 0 === mime.indexOf( 'image/' ) ) {
			return '<p><img src="' + esc( item.large || item.url ) + '" data-edit-file-id="' + Number( item.id ) +
				'" alt="' + name + '" data-full-url="' + esc( item.url ) + '"></p><p></p>';
		}

		if ( 0 === mime.indexOf( 'video/' ) ) {
			return '<div contenteditable="false" data-video-url="' + esc( item.url ) + '" data-video-name="' + name +
				'" data-edit-file-id="' + Number( item.id ) + '" class="new-dplayer post-dplayer dplayer"></div><p></p>';
		}

		return '<div class="mb20 muted-box file-download-box" contenteditable="false">' +
			'<div class="flex ac jsb"><div class="flex ac">' +
			'<div class="mr10"><div class="file-download-icon"><i class="fa fa-file-o"></i></div></div>' +
			'<div class="text-ellipsis-2 file-download-name" contenteditable="true">' + name + '</div>' +
			'</div><div class="flex0 ml20">' +
			'<a href="' + esc( item.url ) + '" data-mce-href="' + esc( item.url ) + '" data-download-file="' + Number( item.id ) +
			'" class="but c-blue file-download-btn"><i class="fa fa-download"></i>下载</a>' +
			'</div></div></div><p></p>';
	}

	function insert( forced, point ) {
		var ids = Array.isArray( forced ) ? forced.slice() : checkedIds();

		if ( ! ids.length && state.picked && state.picked.id ) {
			ids = [ state.picked.id ];
		}

		ids = ids.filter( function ( id ) {
			return Number( id ) > 0;
		} );

		if ( ! ids.length ) {
			return;
		}

		var editor = activeEditor();

		if ( ! editor ) {
			toast( t.insertFailed || '找不到编辑器，请点一下正文再试' );

			return;
		}

		if ( el.insert ) {
			el.insert.disabled = true;
		}

		var request = ids.length > 1 ? 'ids=' + ids.join( ',' ) : 'id=' + ids[ 0 ];

		api( request ).then( function ( payload ) {
			var list = payload && payload.items ? payload.items : [ payload ];
			var images = [];
			var videos = [];
			var others = [];

			// Images, then videos, then attachments: each group keeps the picked
			// order and the groups get one blank paragraph between them.
			list.forEach( function ( item ) {
				var mime = String( item.mime || '' );

				if ( 0 === mime.indexOf( 'image/' ) ) {
					images.push( item );
				} else if ( 0 === mime.indexOf( 'video/' ) ) {
					videos.push( item );
				} else {
					others.push( item );
				}
			} );

			var html = [ images, videos, others ]
				.filter( function ( group ) {
					return group.length > 0;
				} )
				.map( function ( group ) {
					return group.map( buildHtml ).join( '' );
				} )
				.join( '<p></p>' );

			/*
			 * Put the caret back inside the frame first. Without focus the command
			 * runs against a stale selection and the markup lands at the top of the
			 * document (or nowhere at all).
			 */
			var range = point ? rangeAtPoint( editor, point ) : null;

			editor.focus();

			if ( range ) {
				editor.selection.setRng( range );
			} else {
				var restored = false;

				if ( state.bookmark ) {
					try {
						editor.selection.moveToBookmark( state.bookmark );
						restored = true;
					} catch ( e ) {
						restored = false;
					}
				}

				if ( ! restored ) {
					// Never focused the body: append to the end.
					editor.selection.select( editor.getBody(), true );
					editor.selection.collapse( false );
				}
			}

			state.bookmark = null;

			editor.execCommand( 'mceInsertContent', false, html );

			editor.selection.collapse( false );
			editor.nodeChanged();

			clearChecked();
			doc.dispatchEvent( new CustomEvent( 'sufm:editor-inserted' ) );

			// A landed batch leaves no "current" file: drop the stale single
			// pick so the footer falls back to the hint instead of showing one
			// of the files we just inserted.
			state.picked = null;
			markPicked( null );

			var label = t.insert || '插入';

			if ( el.insert ) {
				el.insert.textContent = t.inserted || '已插入';

				window.setTimeout( function () {
					el.insert.textContent = label;
					el.insert.disabled = false;
					updatePicked();
				}, 1200 );
			} else {
				updatePicked();
			}

			if ( point ) {
				toast( t.inserted || '已插入' );
			}
		} ).catch( function () {
			if ( el.insert ) {
				el.insert.disabled = false;
			}

			updatePicked();
			toast( t.insertFailed || '插入失败，请重试' );
		} );
	}

	/* ---------- drag a file into the editor ---------- */

	var dragIds = [];
	var dropzone = null;

	/* TinyMCE exposes `iframe` in most builds, but some versions return null;
	 * the content-area container is the stable fallback. */
	function editorFrame( editor ) {
		if ( editor && editor.iframe ) {
			return editor.iframe;
		}

		var area = editor && editor.getContentAreaContainer ? editor.getContentAreaContainer() : null;

		if ( area ) {
			var frame = area.querySelector( 'iframe' );

			if ( frame ) {
				return frame;
			}
		}

		return doc.getElementById( cfg.editorId + '_ifr' );
	}

	function rangeAtPoint( editor, point ) {
		var frame = editorFrame( editor );

		if ( ! frame || ! frame.contentDocument || ! point ) {
			return null;
		}

		var rect = frame.getBoundingClientRect();
		var x = point.clientX - rect.left - ( frame.clientLeft || 0 );
		var y = point.clientY - rect.top - ( frame.clientTop || 0 );

		if ( x < 0 || y < 0 || x > frame.clientWidth || y > frame.clientHeight ) {
			return null;
		}

		var frameDoc = frame.contentDocument;
		var range = null;

		if ( frameDoc.caretRangeFromPoint ) {
			range = frameDoc.caretRangeFromPoint( x, y );
		} else if ( frameDoc.caretPositionFromPoint ) {
			var position = frameDoc.caretPositionFromPoint( x, y );

			if ( position && position.offsetNode ) {
				range = frameDoc.createRange();
				range.setStart( position.offsetNode, position.offset );
				range.collapse( true );
			}
		}

		return range;
	}

	function placeDropzone() {
		if ( ! dropzone || dropzone.hidden ) {
			return;
		}

		var frame = editorFrame( activeEditor() );

		if ( ! frame ) {
			hideDropzone();

			return;
		}

		var rect = frame.getBoundingClientRect();

		if ( rect.width < 1 || rect.height < 1 ) {
			hideDropzone();

			return;
		}

		dropzone.style.left = Math.round( rect.left ) + 'px';
		dropzone.style.top = Math.round( rect.top ) + 'px';
		dropzone.style.width = Math.round( rect.width ) + 'px';
		dropzone.style.height = Math.round( rect.height ) + 'px';
	}

	function hideDropzone() {
		dragIds = [];

		if ( ! dropzone ) {
			return;
		}

		dropzone.classList.remove( 'is-visible', 'is-over' );
		dropzone.hidden = true;
	}

	function buildDropzone() {
		var node = doc.createElement( 'div' );

		node.className = 'sufm-editor-drop';
		node.hidden = true;
		node.setAttribute( 'aria-hidden', 'true' );
		node.innerHTML = '<div class="sufm-editor-drop__inner">' +
			'<span class="sufm-editor-drop__icon" aria-hidden="true">' +
				'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12"/><path d="M7 10l5 5 5-5"/><path d="M5 21h14"/></svg>' +
			'</span>' +
			'<strong>' + esc( t.dropInsert || '松手插入到正文' ) + '</strong>' +
			'<small>' + esc( t.dropInsertHint || '图片优先，按拖入顺序插入' ) + '</small>' +
		'</div>';

		node.addEventListener( 'dragover', function ( event ) {
			if ( ! dragIds.length ) {
				return;
			}

			event.preventDefault();
			event.stopPropagation();

			if ( event.dataTransfer ) {
				event.dataTransfer.dropEffect = 'copy';
			}

			node.classList.add( 'is-over' );
		} );

		node.addEventListener( 'dragleave', function ( event ) {
			if ( ! node.contains( event.relatedTarget ) ) {
				node.classList.remove( 'is-over' );
			}
		} );

		node.addEventListener( 'drop', function ( event ) {
			if ( ! dragIds.length ) {
				return;
			}

			event.preventDefault();
			event.stopPropagation();

			var ids = dragIds.slice();
			var point = { clientX: event.clientX, clientY: event.clientY };

			hideDropzone();
			insert( ids, point );
		} );

		body.appendChild( node );

		return node;
	}

	function showDropzone( ids ) {
		dragIds = ids.filter( function ( id ) {
			return Number( id ) > 0;
		} );

		if ( ! dragIds.length ) {
			return;
		}

		var editor = activeEditor();

		if ( ! editor || ! editorFrame( editor ) ) {
			dragIds = [];

			return;
		}

		if ( ! dropzone ) {
			dropzone = buildDropzone();
		}

		dropzone.hidden = false;
		dropzone.classList.remove( 'is-visible', 'is-over' );
		placeDropzone();

		// Force a frame so the fade/scale transition can run after `hidden` is removed.
		void dropzone.offsetWidth;

		window.requestAnimationFrame( function () {
			if ( dropzone ) {
				dropzone.classList.add( 'is-visible' );
			}
		} );
	}

	document.addEventListener( 'sufm:drag-files', function ( event ) {
		var targets = event.detail && event.detail.targets ? event.detail.targets : [];

		showDropzone( targets.map( function ( target ) {
			return Number( target.id );
		} ) );
	} );

	document.addEventListener( 'sufm:drag-end', hideDropzone );

	window.addEventListener( 'scroll', placeDropzone, { passive: true } );
	window.addEventListener( 'resize', placeDropzone );

	/* ---------- events ---------- */

	/*
	 * Delegated from the document, not from `#sufm-files`: the manager replaces
	 * that node's innerHTML on every render, and binding to a cached reference
	 * made picks silently stop working. Capture phase stays necessary because
	 * the manager opens `[data-sufm-open-file]` in a new tab.
	 */
	doc.addEventListener( 'click', function ( event ) {
		// The manager's "cancel" only clears its own selection; the ticks the
		// insert bar counts live here, so clear both or the counts disagree.
		if ( event.target.closest( '#sufm-picker [data-sufm-batch="cancel"]' ) ) {
			clearChecked();
			state.picked = null;
			markPicked( null );
			updatePicked();

			return;
		}

		var row = event.target.closest( '#sufm-picker [data-sufm-file]' );

		if ( ! row || event.target.closest( '.sufm-check, .sufm-more, .sufm-menu' ) ) {
			return;
		}

		// Shift/Ctrl clicks are batch selection. Leave them for the manager --
		// especially the open-file button, which this handler would otherwise
		// stop before the manager saw the modifier.
		if ( event.shiftKey || event.ctrlKey || event.metaKey ) {
			return;
		}

		if ( event.target.closest( '[data-sufm-open-file]' ) ) {
			event.preventDefault();
			event.stopPropagation();
		}

		pickNode( row );
	}, true );

	/*
	 * Right-click fallback only. The manager already opens its own menu at the
	 * cursor for both files and folders and marks the event handled; clicking
	 * the ⋯ button here as well toggled that fresh menu straight back shut,
	 * which is why right-clicking a file appeared to do nothing.
	 */
	doc.addEventListener( 'contextmenu', function ( event ) {
		if ( event.defaultPrevented ) {
			return;
		}

		var row = event.target.closest( '#sufm-picker [data-sufm-file]' );

		if ( ! row ) {
			return;
		}

		var more = row.querySelector( '.sufm-more' );

		if ( ! more ) {
			return;
		}

		event.preventDefault();
		more.click();
	} );

	// Capture phase: the manager listens on the app root and may swallow later.
	doc.addEventListener( 'change', function ( event ) {
		var target = event.target;

		if ( ! target || ! target.closest ) {
			return;
		}

		if ( 'sufm-check-all' === target.id ) {
			state.checked = [];
			updatePicked();

			return;
		}

		var box = target.closest( '#sufm-picker [data-sufm-select]' );

		if ( ! box ) {
			return;
		}

		var id = Number( box.getAttribute( 'data-sufm-select' ) || 0 );

		if ( ! id ) {
			return;
		}

		var at = state.checked.indexOf( id );

		if ( box.checked && -1 === at ) {
			state.checked.push( id );
		} else if ( ! box.checked && -1 !== at ) {
			state.checked.splice( at, 1 );
		}

		updatePicked();
	}, true );

	if ( el.insert ) {
		el.insert.addEventListener( 'click', insert );
	}

	if ( el.close ) {
		el.close.addEventListener( 'click', close );
	}

	// Delegated: the card may be moved into the sidebar after this script runs.
	doc.addEventListener( 'click', function ( event ) {
		if ( ! event.target.closest( '#sufm-picker-trigger' ) ) {
			return;
		}

		event.preventDefault();

		if ( panel.hidden ) {
			open( activeEditor() );

			return;
		}

		close();
	} );

	doc.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' !== event.key || panel.hidden ) {
			return;
		}

		if ( panel.querySelector( 'dialog[open]' ) ) {
			return;
		}

		// The manager runs first and marks the event when it closed a menu.
		if ( event.__sufmMenuClosed ) {
			return;
		}

		if ( state.picked || panel.querySelector( '.sufm-check[data-sufm-select]:checked' ) ) {
			event.preventDefault();
			clearChecked();
			state.picked = null;
			markPicked( null );
			updatePicked();

			return;
		}

		close();
	} );

	var mountTimer = 0;
	var scrollTick = false;
	var frameTick = false;

	window.addEventListener( 'scroll', function () {
		if ( scrollTick ) {
			return;
		}

		scrollTick = true;

		window.requestAnimationFrame( function () {
			scrollTick = false;
			dock();
		} );
	}, { passive: true } );

	/*
	 * Follow the viewport frame by frame. A 150ms debounce read as the panel
	 * lagging behind the article while the window was being dragged; the only
	 * work per frame is a few getBoundingClientRect calls.
	 */
	function follow() {
		if ( frameTick ) {
			return;
		}

		frameTick = true;

		window.requestAnimationFrame( function () {
			frameTick = false;

			if ( panel.hidden ) {
				return;
			}

			if ( window.innerWidth < MIN_WIDTH ) {
				close();

				return;
			}

			place();
		} );
	}

	window.addEventListener( 'resize', follow );
	window.addEventListener( 'orientationchange', follow );

	// Re-homing the sidebar card moves DOM, so it stays debounced.
	window.addEventListener( 'resize', function () {
		clearTimeout( mountTimer );
		mountTimer = window.setTimeout( mountTrigger, 200 );
	} );

	mountTrigger();
	updatePicked();

	window.addEventListener( 'load', function () {
		if ( ! panel.hidden ) {
			place();
		}
	} );

	/*
	 * The manager replaces the list whenever the scope changes (tab, folder,
	 * search). A file picked in the old scope is no longer on screen, so the
	 * footer selection is dropped together with it.
	 */
	// The React cabinet owns selection; it asks the shell to insert by event.
	doc.addEventListener( 'sufm:editor-insert', function ( event ) {
		var ids = event.detail && Array.isArray( event.detail.ids ) ? event.detail.ids.map( Number ).filter( Boolean ) : [];

		if ( ids.length ) {
			insert( ids );
		}
	} );

	document.addEventListener( 'sufm:list-reset', function () {
		clearChecked();

		if ( ! state.picked ) { return; }

		state.picked = null;
		markPicked( null );
		updatePicked();
	} );

	// Batch/range selection is applied straight to the checkboxes by the
	// manager, without a change event per box; rebuild the insert bar from the
	// DOM so its count and order never disagree with the list.
	document.addEventListener( 'sufm:selection-changed', function () {
		updatePicked();
	} );

	doc.addEventListener( 'mousedown', function ( event ) {
		if ( panel.hidden || ! panel.contains( event.target ) ) {
			return;
		}

		var editor = activeEditor();

		if ( ! editor ) {
			return;
		}

		try {
			state.bookmark = editor.selection.getBookmark( 2, true );
		} catch ( e ) {
			state.bookmark = null;
		}
	}, true );

	doc.addEventListener( 'sufm:editor-preview', function ( event ) {
		openPreview( event.detail );
	} );

	doc.addEventListener( 'sufm:editor-featured', function ( event ) {
		setFeatured( event.detail );
	} );

	/* ---------- preview ---------- */

	var preview = null;

	function previewKey( event ) {
		if ( ! preview || preview.hidden ) {
			return;
		}

		if ( 'Escape' === event.key ) {
			event.stopPropagation();
			closePreview();
			return;
		}

		if ( 'ArrowLeft' === event.key ) {
			event.preventDefault();
			event.stopPropagation();
			previewGo( -1 );
			return;
		}

		if ( 'ArrowRight' === event.key ) {
			event.preventDefault();
			event.stopPropagation();
			previewGo( 1 );
		}
	}

	function onPreviewWheel( event ) {
		if ( ! preview || preview.hidden ) {
			return;
		}

		// The preview owns the wheel: never let it chain to the writing area.
		event.preventDefault();
		event.stopPropagation();

		if ( preview.loading ) {
			return;
		}

		var delta = event.deltaY;

		if ( 1 === event.deltaMode ) {
			delta *= 16;
		} else if ( 2 === event.deltaMode ) {
			delta *= 100;
		}

		var now = Date.now();

		if ( now < ( preview.wheelLock || 0 ) ) {
			return;
		}

		preview.wheelAccum = ( preview.wheelAccum || 0 ) + delta;
		window.clearTimeout( preview.wheelTimer );
		preview.wheelTimer = window.setTimeout( function () {
			preview.wheelAccum = 0;
		}, 180 );

		if ( Math.abs( preview.wheelAccum ) < 40 ) {
			return;
		}

		var direction = preview.wheelAccum > 0 ? 1 : -1;

		preview.wheelAccum = 0;
		preview.wheelLock = now + 220;
		previewGo( direction );
	}

	function stopPreviewMedia() {
		if ( ! preview ) {
			return;
		}

		var media = preview.querySelector( 'video, audio' );

		if ( ! media ) {
			return;
		}

		try {
			media.pause();
		} catch ( e ) {}

		media.removeAttribute( 'src' );

		try {
			media.load();
		} catch ( e ) {}
	}

	function closePreview() {
		if ( ! preview ) {
			return;
		}

		stopPreviewMedia();
		preview.classList.remove( 'is-open', 'is-loading', 'is-single' );
		preview.hidden = true;
		preview.items = [];
		preview.index = 0;
		preview.loading = false;
		preview.nextCursor = 0;
		preview.source = null;
		preview.wheelAccum = 0;
		preview.wheelLock = 0;
		window.clearTimeout( preview.wheelTimer );

		if ( preview.frameDoc ) {
			preview.frameDoc.removeEventListener( 'keydown', previewKey, true );
			preview.frameDoc = null;
		}
	}

	function previewGo( delta ) {
		if ( ! preview || ! preview.items ) {
			return;
		}

		var next = preview.index + delta;

		if ( next < 0 ) {
			return;
		}

		if ( next >= preview.items.length ) {
			if ( delta > 0 && preview.nextCursor && ! preview.loading ) {
				loadMorePreview().then( function () {
					if ( preview.index < preview.items.length - 1 ) {
						renderPreviewAt( preview.index + 1 );
					}
				} );
			}

			return;
		}

		renderPreviewAt( next );
	}

	function updatePreviewNav() {
		if ( ! preview ) {
			return;
		}

		var total = preview.items ? preview.items.length : 0;
		var more = Boolean( preview.nextCursor );
		var count = preview.querySelector( '[data-preview-count]' );
		var prev = preview.querySelector( '[data-preview-prev]' );
		var next = preview.querySelector( '[data-preview-next]' );

		if ( count ) {
			count.textContent = ( preview.index + 1 ) + ' / ' + total + ( preview.loading ? ' · 加载中…' : '' );
		}

		if ( prev ) {
			prev.disabled = preview.index <= 0;
		}

		if ( next ) {
			next.disabled = Boolean( preview.loading ) || ( preview.index >= total - 1 && ! more );
		}

		preview.classList.toggle( 'is-single', total < 2 && ! more );
		preview.classList.toggle( 'is-loading', Boolean( preview.loading ) );
	}

	/*
	 * Lazy gallery: one cursor page per boundary hit, filtered to media on the
	 * client. Nothing is fetched on open or on normal prev/next.
	 */
	function loadMorePreview() {
		if ( ! preview || preview.loading || ! preview.nextCursor ) {
			return Promise.resolve( false );
		}

		if ( ! cfg.restUrl ) {
			preview.nextCursor = 0;
			updatePreviewNav();

			return Promise.resolve( false );
		}

		var source = preview.source || {};
		var start = preview.items.length;
		var seen = {};
		var attempts = 0;

		preview.items.forEach( function ( item ) {
			seen[ item.url ] = true;
		} );

		preview.loading = true;
		updatePreviewNav();

		function page() {
			var params = new URLSearchParams();

			params.set( 'folder_id', String( source.folder || 0 ) );

			if ( source.filter && 'all' !== source.filter ) {
				params.set( 'type', source.filter );
			}

			params.set( 'search', source.search || '' );
			params.set( 'per_page', '40' );
			params.set( 'cursor', String( preview.nextCursor || '' ) );

			return fetch( cfg.restUrl + 'items?' + params.toString(), {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce }
			} ).then( function ( response ) {
				return response.json().then( function ( payload ) {
					if ( ! response.ok ) {
						throw new Error( ( payload && payload.message ) || 'error' );
					}

					return payload;
				} );
			} ).then( function ( payload ) {
				( payload.files || [] ).forEach( function ( item ) {
					var mime = String( item.mime || '' );

					if ( ! item.url || seen[ item.url ] || ( 0 !== mime.indexOf( 'image/' ) && 0 !== mime.indexOf( 'video/' ) ) ) {
						return;
					}

					seen[ item.url ] = true;
					preview.items.push( { id: item.id, url: item.url, mime: item.mime, name: item.name } );
				} );

				preview.nextCursor = Number( payload.next ) || 0;
				attempts++;

				if ( preview.items.length === start && preview.nextCursor && attempts < 3 ) {
					return page();
				}

				return preview.items.length > start;
			} );
		}

		return page().catch( function ( failure ) {
			toast( ( t.previewLoadFailed || '加载更多媒体失败' ) + ( failure && failure.message ? '：' + failure.message : '' ) );

			return false;
		} ).finally( function () {
			preview.loading = false;
			updatePreviewNav();
		} );
	}

	function preloadPreview( index ) {
		[ index - 1, index + 1 ].forEach( function ( i ) {
			var item = preview && preview.items && preview.items[ i ];

			if ( item && 0 === String( item.mime || '' ).indexOf( 'image/' ) ) {
				var image = new Image();
				image.src = item.url;
			}
		} );
	}

	function renderPreviewAt( index ) {
		var item = preview && preview.items ? preview.items[ index ] : null;

		if ( ! item ) {
			return;
		}

		preview.index = index;
		stopPreviewMedia();

		var stage = preview.querySelector( '.sufm-editor-preview-body' );
		var mime = String( item.mime || '' );

		if ( 0 === mime.indexOf( 'image/' ) ) {
			stage.innerHTML = '<img alt="">';

			var image = stage.querySelector( 'img' );
			image.draggable = false;
			image.src = item.url;
		} else {
			stage.innerHTML = '<video controls autoplay playsinline></video>';
			stage.querySelector( 'video' ).src = item.url;
		}

		preview.querySelector( '[data-preview-name]' ).textContent = item.name || '';
		updatePreviewNav();
		preloadPreview( index );
	}

	function openPreview( detail ) {
		var data = detail || {};
		var file = data.file || data;
		var url = file.url;
		var mime = String( file.mime || '' );
		var editor;
		var frame;
		var frameDoc;

		if ( ! url ) {
			toast( t.previewFailed || '找不到可预览的地址' );
			return;
		}

		if ( 0 !== mime.indexOf( 'image/' ) && 0 !== mime.indexOf( 'video/' ) ) {
			window.open( url, '_blank', 'noopener' );
			return;
		}

		var items = ( Array.isArray( data.items ) ? data.items : [] ).filter( function ( item ) {
			return item && item.url && /^(image|video)\//.test( String( item.mime || '' ) );
		} );
		var index = -1;

		items.forEach( function ( item, i ) {
			if ( item.url === url ) {
				index = i;
			}
		} );

		if ( index < 0 ) {
			items.unshift( { id: file.id, url: url, mime: mime, name: file.name } );
			index = 0;
		}

		if ( ! preview ) {
			preview = doc.createElement( 'div' );
			preview.className = 'sufm-editor-preview';
			preview.hidden = true;
			preview.innerHTML = '<button type="button" class="sufm-editor-preview-close" data-preview-close aria-label="关闭">×</button>' +
				'<button type="button" class="sufm-editor-preview-nav is-prev" data-preview-prev aria-label="上一项">‹</button>' +
				'<button type="button" class="sufm-editor-preview-nav is-next" data-preview-next aria-label="下一项">›</button>' +
				'<div class="sufm-editor-preview-body"></div>' +
				'<div class="sufm-editor-preview-meta"><strong data-preview-name></strong><span data-preview-count></span></div>';
			preview.addEventListener( 'click', function ( event ) {
				if ( event.target.closest( '[data-preview-prev]' ) ) {
					previewGo( -1 );
					return;
				}

				if ( event.target.closest( '[data-preview-next]' ) ) {
					previewGo( 1 );
					return;
				}

				if ( event.target === preview || event.target.closest( '[data-preview-close]' ) ) {
					closePreview();
				}
			} );

			var swipe = null;
			preview.addEventListener( 'pointerdown', function ( event ) {
				if ( 0 !== event.button || event.target.closest( 'button' ) ) {
					return;
				}

				swipe = { x: event.clientX, y: event.clientY, id: event.pointerId };

				try {
					preview.setPointerCapture( event.pointerId );
				} catch ( e ) {}
			} );
			preview.addEventListener( 'pointerup', function ( event ) {
				if ( ! swipe || event.pointerId !== swipe.id ) {
					return;
				}

				var dx = event.clientX - swipe.x;
				var dy = event.clientY - swipe.y;
				swipe = null;

				if ( Math.abs( dx ) >= 40 && Math.abs( dx ) > Math.abs( dy ) ) {
					previewGo( dx < 0 ? 1 : -1 );
				}
			} );
			preview.addEventListener( 'pointercancel', function () {
				swipe = null;
			} );
			doc.addEventListener( 'keydown', previewKey, true );
			doc.addEventListener( 'wheel', onPreviewWheel, { passive: false, capture: true } );
			body.appendChild( preview );
		}

		preview.items = items;
		preview.index = index;
		preview.source = data.source || null;
		preview.nextCursor = Number( data.source && data.source.next ) || 0;
		preview.loading = false;
		renderPreviewAt( index );

		editor = activeEditor();
		frame = editor && editorFrame( editor );
		frameDoc = frame && frame.contentDocument;

		if ( frameDoc && preview.frameDoc !== frameDoc ) {
			if ( preview.frameDoc ) {
				preview.frameDoc.removeEventListener( 'keydown', previewKey, true );
			}

			preview.frameDoc = frameDoc;
			frameDoc.addEventListener( 'keydown', previewKey, true );
		}

		preview.hidden = false;
		window.requestAnimationFrame( function () {
			preview.classList.add( 'is-open' );
		} );
	}

	/* ---------- theme featured image/video ---------- */

	function setFeatured( detail ) {
		var data = detail || {};
		var $ = window.jQuery;

		if ( 'close' === data.type ) {
			var remove = doc.querySelector( '.featured-edit .btn-delete' );

			if ( remove ) {
				remove.click();
				toast( t.featuredCleared || '已取消特色图/视频' );
			} else {
				toast( t.featuredNone || '当前没有可取消的特色图/视频' );
			}

			return;
		}

		if ( ! $ || ! $.fn || ! $.fn.featuredEdit ) {
			toast( t.featuredUnsupported || '主题未加载特色图组件' );
			return;
		}

		var $featured = $( '.featured-edit' );

		if ( ! $featured.length ) {
			toast( t.featuredUnsupported || '当前页面不支持特色图设置' );
			return;
		}

		if ( ! data.url ) {
			toast( t.featuredFailed || '文件没有可用地址' );
			return;
		}

		$featured.off();
		$featured.removeClass( 'image video featured-loaded' );
		$featured.removeData( 'featured_data' );
		$featured.attr( 'featured-args', JSON.stringify( { type: data.type, data: { url: data.url } } ) );
		$featured.featuredEdit();
		toast( 'video' === data.type ? ( t.featuredVideoSet || '已设为特色视频' ) : ( t.featuredSet || '已设为特色图' ) );
	}
	window.SUFMPicker = {
		toggle: toggle,
		open: open,
		close: close,
		place: place,
		insert: insert
	};
}() );
