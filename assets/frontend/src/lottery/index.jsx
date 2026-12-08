/**
 * Front-of-site entry: mount the lottery island over the PHP shell.
 */

import { createRoot } from 'react-dom/client';

import App from './app.jsx';
import { readBootstrap, isUsable } from './boot.js';

const root = document.getElementById( 'sakura-lottery-root' );

if ( root ) {
	const data = readBootstrap();

	if ( ! isUsable( data ) ) {
		root.innerHTML =
			'<div class="sakura-lottery-boot is-error" role="alert">' +
			'<strong>抽奖中心加载失败</strong><p>页面数据不完整，请刷新重试；若仍然失败，请联系管理员。</p></div>';
	} else {
		createRoot( root ).render( <App boot={ data } /> );
	}
}
