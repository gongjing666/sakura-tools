/**
 * Which page app renders a payload.
 *
 * Every screen exports `App({ boot })`; the shell only has to pick one. The
 * shell owns navigation, so no page app listens for tab clicks or writes
 * history by itself.
 */

import CostApp from '../cost/app.jsx';
import QueueApp from '../queue/app.jsx';
import FilesApp from '../files/app.jsx';
import FilesLogApp from '../files-log/app.jsx';
import FilesReviewApp from '../files-review/app.jsx';
import ImageApp from '../image/app.jsx';
import LotteryBoardApp from '../lottery-board/app.jsx';
import LotteryFulfillmentApp from '../lottery-fulfillment/app.jsx';
import LotteryAuditApp from '../lottery-audit/app.jsx';
import LotteryEconomicsApp from '../lottery-economics/app.jsx';
import LotteryEnvironmentApp from '../lottery-environment/app.jsx';
import LotteryPoolsApp from '../lottery-pools/app.jsx';
import LotteryRecordsApp from '../lottery-records/app.jsx';
import LotteryRulesApp from '../lottery-rules/app.jsx';
import PerformanceApp from '../performance/app.jsx';
import RewriteApp from '../rewrite/app.jsx';
import StorageApp from '../storage/app.jsx';
import SyncApp from '../sync/app.jsx';
import SystemApp from '../system/app.jsx';
import ZibllApp from '../zibll/app.jsx';
import { contractError } from '../shared/diagnostics.js';

/**
 * Page id → app. Keyed by route id so a new tab is one line, and so a route
 * that forgets its app renders nothing instead of the wrong screen.
 */
const APPS = {
	'system-settings': SystemApp,
	'image-rules': ImageApp,
	'image-thumb': ImageApp,
	'image-backup': ImageApp,
	'image-stats': ImageApp,
	'storage-connection': StorageApp,
	'storage-sync': SyncApp,
	'storage-queue': QueueApp,
	'storage-rewrite': RewriteApp,
	'storage-cost': CostApp,
	'files-settings': FilesApp,
	'files-queue': FilesReviewApp,
	'files-log': FilesLogApp,
	'files-zibll': ZibllApp,
	'zibll-performance': PerformanceApp,
	'lottery-environment': LotteryEnvironmentApp,
	'lottery-rules': LotteryRulesApp,
	'lottery-pools': LotteryPoolsApp,
	'lottery-board': LotteryBoardApp,
	'lottery-fulfillment': LotteryFulfillmentApp,
	'lottery-records': LotteryRecordsApp,
	'lottery-audit': LotteryAuditApp,
	'lottery-economics': LotteryEconomicsApp,
};

/**
 * Content root for one page.
 *
 * @param {Object} props Page props.
 * @return {JSX.Element|null} Page app.
 */
export function PageContent( { page, boot } ) {
	const App = APPS[ page ] || null;

	if ( ! App ) {
		throw contractError( 'admin-app/page-content', `APPS[${ page }]`, {
			page,
			registered: Object.keys( APPS ),
		} );
	}

	return <App boot={ boot } />;
}
