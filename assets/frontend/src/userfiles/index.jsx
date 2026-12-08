/**
 * 前台「文件管理」的 React 入口。
 *
 * 由 includes/views/userfiles-tab.php 输出一个空的 #sufm-app，这里负责把
 * 整个文件柜挂上去。样式仍然用 assets/userfiles.css，class 不变。
 *
 * 子比会把用户中心页签体用 AJAX 换进来，所以 #sufm-app 可能晚于本脚本出现：
 * 找不到就等 MutationObserver，找到即挂载，且只挂一次。
 *
 * @package Sakura_Image_Optimizer
 */

import { createRoot } from 'react-dom/client';
import Cabinet from '../../../ui/src/shared/cabinet/index.jsx';
import { createSufmApi } from '../../../ui/src/shared/cabinet/Api.js';

/* window 级注册表：主题有时会把同一份 bundle 再执行一次，两套模块作用域各自 new WeakMap 就会在同一节点上 createRoot 两次。 */
const roots = window.__sufmRoots || ( window.__sufmRoots = new WeakMap() );

/**
 * 挂载一个 #sufm-app。
 *
 * @param {Element} node 宿主元素。
 * @return {void}
 */
function mount( node ) {
	const data = window.sufmData;

	if ( ! data || ! data.restUrl || roots.has( node ) || ( window.__sufmRoot && window.__sufmRoot.node === node ) ) {
		return;
	}

	if ( window.__sufmRoot && window.__sufmRoot.node !== node && window.__sufmRoot.root ) {
		window.__sufmRoot.root.unmount();
	}

	const api = createSufmApi( { restUrl: data.restUrl, nonce: data.nonce } );
	const surface = node.getAttribute( 'data-sufm-surface' ) || 'front';
	const root = createRoot( node );

	roots.set( node, root );
	window.__sufmRoot = { node, root };

	root.render(
		<Cabinet
			api={ api }
			surface={ surface }
			strings={ data.strings || {} }
			notice={ data.notice || null }
			settings={ { canExpand: Boolean( data.canExpand ), policy: data.policy || null } }
			icons={ data.fileIcons || null }
		/>
	);
}

/**
 * 找到宿主就挂载，没有就等它出现。
 *
 * @return {void}
 */
function boot() {
	const node = document.getElementById( 'sufm-app' );

	if ( node ) {
		mount( node );

		return;
	}

	const observer = new MutationObserver( () => {
		const late = document.getElementById( 'sufm-app' );

		if ( late ) {
			observer.disconnect();
			mount( late );
		}
	} );

	observer.observe( document.documentElement, { childList: true, subtree: true } );
}

if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', boot, { once: true } );
} else {
	boot();
}