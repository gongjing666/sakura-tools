<?php
/**
 * Builds the queue-control island payload and its polling snapshot.
 *
 * The screen owns two independent queues: uploads (local -> bucket) and
 * deletes (bucket -> gone). Both live in one payload so the page cannot show
 * a delete backlog while an upload is silently stuck behind a held
 * reservation.
 *
 * The screen is a React island: PHP prints the shell and one bootstrap
 * document, then the client polls the snapshot endpoint. Every number, label
 * and derived string is computed here so the first paint, the REST response
 * and the classic fallback cannot drift.
 *
 * @package Sakura_Image_Optimizer
 */

declare( strict_types=1 );

namespace Sakura\ImageOptimizer\Admin;

use Sakura\ImageOptimizer\Admin\Rest\Storage_Controller;
use Sakura\ImageOptimizer\Admin\UI;
use Sakura\ImageOptimizer\Admin\UI\Modal;
use Sakura\ImageOptimizer\S3\Delete_Jobs;
use Sakura\ImageOptimizer\S3\Delete_Batch;
use Sakura\ImageOptimizer\S3\Remote_Operation_Guard;
use Sakura\ImageOptimizer\S3\Sync_Status;
use Sakura\ImageOptimizer\S3\Upload_Metrics;

defined( 'ABSPATH' ) || exit;

/**
 * Assembles everything the queue-control island renders.
 */
final class Queue_Payload {

	/**
	 * Page id, also the Layout and Page_Assets key.
	 */
	public const PAGE = 'storage-queue';

	/**
	 * Default rows per page.
	 */
	public const PER_PAGE = 25;

	/**
	 * Window used for the throughput line.
	 */
	public const RECENT_MINUTES = 10;

	/**
	 * A pending queue with no activity for this long is called stalled.
	 */
	public const STALE_SECONDS = 600;

	/**
	 * Queue store.
	 *
	 * @var Delete_Jobs
	 */
	private Delete_Jobs $jobs;

	/**
	 * Constructor.
	 *
	 * @param Delete_Jobs|null $jobs Queue store.
	 */
	public function __construct( ?Delete_Jobs $jobs = null ) {
		$this->jobs = $jobs ?? new Delete_Jobs();
	}

	/**
	 * The whole bootstrap document.
	 *
	 * @return array<string,mixed>
	 */
	public function build(): array {
		$state    = $this->request_state();
		$page     = $this->request_page();
		$snapshot = $this->snapshot( $state, $page, self::PER_PAGE );
		$page_args = $this->page_args( $snapshot );

		return array(
			'version' => SAKURA_TOOLS_VERSION,
			'page'    => $page_args,
			'head'    => UI\Page::head_data( $page_args ),
			'chrome'  => Shell::header_data( 'storage', 'queue' ),
			'cards'   => array( $this->upload_card(), $this->card() ),
			'data'    => array_merge( $this->data( $snapshot ), array( 'upload' => $this->upload_snapshot() ) ),
			'strings' => $this->strings(),
			'rest'    => Payload_Contract::rest_for(
				rest_url( Storage_Controller::NS . '/storage/queue' ),
				self::PAGE
			),
		);
	}

	/**
	 * One live snapshot, used by the first paint and by every poll.
	 *
	 * @param string $state    State filter.
	 * @param int    $page     1-based page.
	 * @param int    $per_page Rows per page.
	 * @return array<string,mixed>
	 */
	public function snapshot( string $state = 'all', int $page = 1, int $per_page = self::PER_PAGE, string $sort = '', string $dir = 'desc' ): array {
		$state    = $this->normalize_state( $state );
		$per_page = in_array( $per_page, array( 25, 50, 100 ), true ) ? $per_page : self::PER_PAGE;
		$sort     = in_array( $sort, array( 'id', 'created', 'ended' ), true ) ? $sort : '';
		$dir      = 'asc' === strtolower( $dir ) ? 'asc' : 'desc';

		$counts   = $this->jobs->counts();
		$activity = $this->jobs->activity( self::RECENT_MINUTES );
		$total    = $this->jobs->total_rows( $state );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( max( 1, $page ), $pages );
		$rows     = $this->jobs->page_rows( $state, $page, $per_page, $sort, $dir );
		$running  = $this->jobs->running_rows( 5 );

		$pending       = $counts['queued'] + $counts['running'];
		$done_recent   = $activity['done_recent'];
		$rate          = $done_recent > 0 ? $done_recent / self::RECENT_MINUTES : 0.0;
		$eta           = ( $rate > 0 && $pending > 0 ) ? (int) ceil( $pending / $rate * MINUTE_IN_SECONDS ) : null;
		$last_activity = $this->timestamp( $activity['last_activity'] );
		$last_done     = $this->timestamp( $activity['last_done'] );
		$stalled       = $pending > 0 && ( $last_activity <= 0 || ( time() - $last_activity ) >= self::STALE_SECONDS );
		$next_due      = $this->timestamp( $this->jobs->next_due() );
		$next_in       = $next_due > 0 ? max( 0, $next_due - time() ) : null;

		return array(
			'state'           => $state,
			'sort'            => array(
				'key' => $sort,
				'dir' => $dir,
			),
			'generated_at'    => time(),
			'generated_label' => $this->date_label( 'H:i:s', time() ),
			'counts'          => $counts,
			'activity'        => array(
				'pending'               => $pending,
				'recent_minutes'        => self::RECENT_MINUTES,
				'done_recent'           => $done_recent,
				'done_hour'             => $activity['done_hour'],
				'rate_per_min'          => $rate,
				'rate_label'            => $this->rate_label( $rate ),
				'eta_seconds'           => $eta,
				'eta_label'             => null === $eta ? __( '暂无速度数据', 'sakura-imgopt' ) : $this->duration_label( $eta, true ),
				'next_due_in'           => $next_in,
				'next_due_label'        => null === $next_in ? __( '没有排队任务', 'sakura-imgopt' ) : $this->countdown_label( $next_in ),
				'last_done_label'       => $last_done > 0 ? $this->date_label( 'm-d H:i:s', $last_done ) : __( '暂无完成记录', 'sakura-imgopt' ),
				'last_activity_seconds' => $last_activity > 0 ? max( 0, time() - $last_activity ) : null,
				'stalled'               => $stalled,
				'stalled_label'         => $stalled ? $this->stalled_label( $last_activity ) : '',
				'retention_days'        => Delete_Jobs::DONE_RETENTION_DAYS,
			),
			'running'         => array_map( array( $this, 'running_row' ), $running ),
			'dispatch'        => array(
				'policy' => Delete_Batch::read(),
				'queued' => $this->jobs->queued_stats(),
			),
			'rows'            => array_map( array( $this, 'row' ), $rows ),
			'pagination'      => array(
				'page'     => $page,
				'per_page' => $per_page,
				'pages'    => $pages,
				'total'    => $total,
				'from'     => $total > 0 ? ( $page - 1 ) * $per_page + 1 : 0,
				'to'       => min( $total, $page * $per_page ),
			),
			'status'          => $this->head_status( $counts, $pending, $last_activity, $last_done ),
		);
	}


	/**
	 * Upload-side state: held reservations plus attachments waiting to be resent.
	 *
	 * Two different failures end up here on purpose. A held reservation is an
	 * object whose remote outcome nobody knows, and the guard refuses every
	 * later write for that key until an operator releases it; a failed
	 * attachment is a file that is simply not in the bucket yet. Showing only
	 * the second one is what made a stuck upload look like it was retrying and
	 * never succeeding.
	 *
	 * @return array<string,mixed>
	 */
	public function upload_snapshot(): array {
		$status = new Sync_Status();
		$failed = $status->failed_attachments( 50 );

		/*
		 * The guard opens its own database connection and refuses to run when it
		 * cannot prove that connection shares this request's ledger. That refusal
		 * is correct — it must never write a reservation nobody can see — but it
		 * must not take the whole page down with it: uploads would then be
		 * unmanageable exactly when the database is already suspicious.
		 */
		$held    = array();
		$guard_error = '';

		try {
			$held = ( new Remote_Operation_Guard( '' ) )->pending( 50 );
		} catch ( \Throwable $e ) {
			$guard_error = $e->getMessage();
		}
		$pending = array();

		foreach ( $held as $row ) {
			$key    = (string) ( $row['object_key'] ?? '' );
			$state  = (string) ( $row['state'] ?? '' );
			$action = (string) ( $row['action'] ?? '' );
			$created = $this->timestamp( (string) ( $row['created_at'] ?? '' ) );

			$pending[] = array(
				'hash'          => (string) ( $row['resource_hash'] ?? '' ),
				'token'         => (string) ( $row['token'] ?? '' ),
				'key'           => $key,
				'action'        => $action,
				'action_label'  => 'upload' === $action ? __( '上传', 'sakura-imgopt' ) : __( '删除', 'sakura-imgopt' ),
				'state'         => $state,
				'state_label'   => 'uncertain' === $state ? __( '结果待核对', 'sakura-imgopt' ) : __( '仍在执行', 'sakura-imgopt' ),
				'tone'          => 'uncertain' === $state ? 'warn' : 'info',
				'error'         => (string) ( $row['last_error'] ?? '' ),
				'created_label' => $created > 0 ? $this->date_label( 'Y-m-d H:i:s', $created ) : '—',
				'updated_label' => (string) ( $row['updated_at'] ?? '' ),
				// Only an uncertain row needs (and accepts) an operator assertion; an
				// inflight row belongs to a process that may still be running.
				'releasable'    => 'uncertain' === $state,
			);
		}

		$rows = array();
		foreach ( $failed as $attachment_id ) {
			$file  = get_attached_file( (int) $attachment_id );
			$name  = is_string( $file ) && '' !== $file ? wp_basename( $file ) : '';
			$state = $status->status( (int) $attachment_id );
			$size  = is_string( $file ) && is_file( $file ) ? (int) filesize( $file ) : 0;

			$rows[] = array(
				'attachment_id' => (int) $attachment_id,
				'title'         => '' !== $name ? $name : sprintf( /* translators: %d: attachment id. */ __( '附件 #%d', 'sakura-imgopt' ), (int) $attachment_id ),
				'key'           => $name,
				'state'         => $state,
				'state_label'   => Sync_Status::DEAD === $state ? __( '已停止重试', 'sakura-imgopt' ) : __( '等待重传', 'sakura-imgopt' ),
				'tone'          => Sync_Status::DEAD === $state ? 'bad' : 'warn',
				'error'         => $status->error( (int) $attachment_id ),
				'size_label'    => $size > 0 ? size_format( $size ) : '—',
				'edit_url'      => (string) get_edit_post_link( (int) $attachment_id, 'raw' ),
			);
		}

		return array(
			'held'    => $pending,
			'failed'  => $rows,
			'counts'  => array(
				'held'   => count( $pending ),
				'failed' => count( $rows ),
				// Anything held blocks its own key only; the badge counts distinct keys.
				'blocked' => count( array_unique( array_column( $pending, 'key' ) ) ),
			),
			'gate'    => ( new \Sakura\ImageOptimizer\S3\Options() )->reconcile_pending(),
			// The two blocks above only exist while something is wrong. A screen
			// that says nothing after a successful upload is what made this card
			// read as an empty shell, so the event log is part of the snapshot.
			// Held rows are the only uploads whose next write is blocked, so they
			// are what the panel's 待重传 block reports.
			'activity' => $this->upload_activity( null, null, null, null, null, null, count( $pending ) ),
			// Empty when the reservation ledger is readable. Otherwise the block
			// says so instead of rendering "0 待核对" and looking healthy.
			'guard_error' => $guard_error,
			// Uploads and deletes are separate engines: pointing this at the
			// sync route keeps the retry button from rearranging delete rows.
			'retry_url' => esc_url_raw( rest_url( Storage_Controller::NS . '/storage/sync/retry' ) ),
		);
	}
	/**
	 * Recent upload events, newest first.
	 *
	 * reads the same table the metrics rollup uses, so a row appears here the
	 * moment the transfer is recorded and disappears on the same retention
	 * schedule. upload_snapshot() only lists what is still broken; this is the
	 * full log, and the only place a successful transfer is visible.
	 *
	 * @return array<string,mixed>
	 */
	/**
	 * Display label for a file type, from the object key's extension.
	 *
	 * @param string $key Object key.
	 * @return string
	 */
	private function file_type( string $key ): string {
		$ext = strtolower( (string) pathinfo( $key, PATHINFO_EXTENSION ) );
		if ( '' === $ext ) {
			return '—';
		}
		// Compressed image neighbours read better upper-case (WEBP/JPG/PNG) and
		// archive/script types are conventionally upper-case too.
		return strtoupper( $ext );
	}
	/**
	 * One slice of the upload log, for the client's pager.
	 *
	 * @param int    $page     1-based page.
	 * @param int    $per_page Rows per page.
	 * @param string $result   all|ok|fail|dead.
	 * @param string $search   Object key substring.
	 * @param string $type     Extension without the dot.
	 * @param int    $days     Only the most recent N days, 0 for any.
	 * @return array<string,mixed>
	 */
	/**
	 * Successful rows inside the activity window, from this page's slice.
	 *
	 * @param array<int,array<string,mixed>> $rows Raw rows.
	 * @return int
	 */
	private function recent_uploads( array $rows ): int {
		$cut  = time() - self::RECENT_MINUTES * MINUTE_IN_SECONDS;
		$hits = 0;

		foreach ( $rows as $row ) {
			if ( 'ok' !== (string) ( $row['result'] ?? '' ) ) {
				continue;
			}

			$stamp = $this->timestamp( (string) ( $row['created_at'] ?? '' ) );
			if ( $stamp > 0 && $stamp >= $cut ) {
				$hits++;
			}
		}

		return $hits;
	}

	public function upload_page( int $page = 1, int $per_page = 25, string $result = 'all', string $search = '', string $type = '', int $days = 0 ): array {
		return $this->upload_activity( max( 1, $page ), $per_page, $result, $search, $type, $days );
	}
	private function upload_activity( ?int $page = null, ?int $per_page = null, ?string $result_filter = null, ?string $search = null, ?string $type = null, ?int $days = null, ?int $held_count = null ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only screen state.
		$result = null !== $result_filter ? $result_filter : ( isset( $_GET['uresult'] ) ? sanitize_key( wp_unslash( (string) $_GET['uresult'] ) ) : 'all' );
		$page   = null !== $page ? $page : ( isset( $_GET['upaged'] ) ? max( 1, absint( wp_unslash( $_GET['upaged'] ) ) ) : 1 );
		$size   = null !== $per_page ? $per_page : ( isset( $_GET['uper_page'] ) ? absint( wp_unslash( $_GET['uper_page'] ) ) : 25 );
		$q      = null !== $search ? $search : ( isset( $_GET['uq'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['uq'] ) ) : '' );
		$t      = null !== $type ? $type : ( isset( $_GET['utype'] ) ? sanitize_key( wp_unslash( (string) $_GET['utype'] ) ) : '' );
		$d      = null !== $days ? $days : ( isset( $_GET['udays'] ) ? absint( wp_unslash( $_GET['udays'] ) ) : 0 );
		$usort  = isset( $_GET['usort'] ) ? sanitize_key( wp_unslash( (string) $_GET['usort'] ) ) : '';
		$udir   = isset( $_GET['udir'] ) ? sanitize_key( wp_unslash( (string) $_GET['udir'] ) ) : 'desc';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$metrics = new Upload_Metrics();
		$data    = $metrics->recent( $page, $size, $result, $q, $t, $d, $usort, $udir );

		$raw_rows = (array) ( $data['rows'] ?? array() );

		/*
		 * Which failures are still worth retrying. A row is stale once the same
		 * object key landed later: the bucket already holds it, so offering 重传
		 * would send the operator to an action that can only answer "nothing to
		 * retry". Computed server-side so paging and filtering cannot change the
		 * answer.
		 */
		$probe = array();
		foreach ( $raw_rows as $raw ) {
			if ( 'ok' !== (string) ( $raw['result'] ?? '' ) ) {
				$probe[] = array( 'key' => (string) ( $raw['object_key'] ?? '' ), 'id' => (int) ( $raw['id'] ?? 0 ) );
			}
		}
		$superseded = $probe ? array_flip( ( new Upload_Metrics() )->superseded_rows( $probe ) ) : array();


		$rows = array();
		foreach ( $raw_rows as $row ) {
			$created = $this->timestamp( (string) ( $row['created_at'] ?? '' ) );
			$bytes   = max( 0, (int) ( $row['bytes'] ?? 0 ) );
			$ms      = max( 0, (int) ( $row['duration_ms'] ?? 0 ) );
			$state   = (string) ( $row['result'] ?? 'fail' );

			$rows[] = array(
				'id'             => (int) ( $row['id'] ?? 0 ),
				'key'            => (string) ( $row['object_key'] ?? '' ),
				'name'           => wp_basename( (string) ( $row['object_key'] ?? '' ) ),
				// Type is derived from the key rather than stored: the event row is
				// written by the transfer path, which should not grow a column just
				// to duplicate what the extension already says.
				'type'           => $this->file_type( (string) ( $row['object_key'] ?? '' ) ),
				'attachment_id'  => (int) ( $row['attachment_id'] ?? 0 ),
				'result'         => $state,
				'result_label'   => 'ok' === $state ? __( '已上传', 'sakura-imgopt' ) : ( 'dead' === $state ? __( '已放弃', 'sakura-imgopt' ) : __( '失败', 'sakura-imgopt' ) ),
				'tone'           => 'ok' === $state ? 'ok' : 'bad',
				'size_label'     => $bytes > 0 ? size_format( $bytes ) : '—',
				'duration_label' => $ms > 0 ? sprintf( /* translators: %s: milliseconds. */ __( '%s ms', 'sakura-imgopt' ), number_format_i18n( $ms ) ) : '—',
				'time_label'     => $created > 0 ? $this->date_label( 'm-d H:i:s', $created ) : '—',
				'error'          => (string) ( $row['error_message'] ?? '' ),
				// True when a later upload of this same key succeeded.
				'superseded'     => isset( $superseded[ (int) ( $row['id'] ?? 0 ) ] ),
			);
		}

		$avg_ms    = $metrics->average_duration();
		$avg_label = $avg_ms > 0
			? sprintf( /* translators: %s: milliseconds. */ __( '%s ms', 'sakura-imgopt' ), number_format_i18n( $avg_ms ) )
			: '—';

		return array(
			'rows'   => $rows,
			'total'  => (int) ( $data['total'] ?? 0 ),
			'ok'     => (int) ( $data['ok'] ?? 0 ),
			'fail'   => (int) ( $data['fail'] ?? 0 ),
			'page'   => (int) ( $data['page'] ?? 1 ),
			'pages'  => (int) ( $data['pages'] ?? 1 ),
			'from'   => ( (int) ( $data['total'] ?? 0 ) ) > 0 ? ( ( (int) ( $data['page'] ?? 1 ) ) - 1 ) * $size + 1 : 0,
			'to'     => min( (int) ( $data['total'] ?? 0 ), ( (int) ( $data['page'] ?? 1 ) ) * $size ),
			'per_page' => $size,
			/*
			 * The live panel is shared with the delete queue, so the upload side
			 * publishes the same shape: counts, an activity window and the
			 * generation stamp. Uploads run inside the request that creates the
			 * attachment, so there is no running set — only settled outcomes.
			 */
			'counts'        => array(
				'queued'  => 0,
				'running' => 0,
				'ok'      => (int) ( $data['ok'] ?? 0 ),
				'failed'  => (int) ( $data['fail'] ?? 0 ),
				'done'    => (int) ( $data['ok'] ?? 0 ),
				// Every failure is a settled outcome, so the fourth block counts them;
				// superseded rows are already excluded from the retry count.
				'dead'    => (int) ( $data['fail'] ?? 0 ),
			),
			'activity'      => array(
				// Rows recorded in the last RECENT_MINUTES, counted from the page
				// slice: cheap and accurate for a window this short.
				// "Pending" on the upload side means held reservations: those are the
				// only objects whose next write is blocked until a human acts.
				'pending'        => (int) ( $held_count ?? 0 ),
				'done_recent'    => $this->recent_uploads( $raw_rows ),
				'recent_minutes' => self::RECENT_MINUTES,
				'done_hour'      => 0,
				'stalled'        => false,
				'stalled_label'  => '',
			),
			'running'       => array(),
			'generated_label' => $this->date_label( 'H:i:s', time() ),
			'filter' => in_array( $result, array( 'ok', 'fail', 'dead' ), true ) ? $result : 'all',
			'sort'   => array(
				'key' => in_array( $usort, array( 'id', 'bytes', 'duration_ms', 'created_at' ), true ) ? $usort : '',
				'dir' => 'asc' === $udir ? 'asc' : 'desc',
			),
			// The fourth live block: a number that actually moves, unlike 上传中.
			'avg_duration_ms'    => $avg_ms,
			'avg_duration_label' => $avg_label,
			'q'      => $q,
			'type'   => $t,
			'days'   => $d,
			// Options come from the data so the dropdown never offers a type the
			// site never uploaded, and never hides one it did.
			'types'  => ( new Upload_Metrics() )->upload_types(),
		);
	}
	/**
	 * Page arguments shared by the first paint and the React head.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 * @return array<string,mixed>
	 */
	public function page_args( array $snapshot ): array {
		return array(
			'id'       => self::PAGE,
			'module'   => 'storage',
			'tab'      => 'queue',
			'eyebrow'  => 'OBJECT STORAGE / ' . SAKURA_TOOLS_VERSION,
			'title'    => __( '队列控制', 'sakura-imgopt' ),
			'lede'     => __( '上传管「东西有没有到」，删除管「东西有没有走」。两块共用同一个存储桶，但只有删除会持续产生费用；被锁住的上传会挡掉该对象之后的每一次写入，需要人工确认后才能重传。', 'sakura-imgopt' ),
			'status'   => (array) $snapshot['status'],
			'actions'  => array(
				array(
					'label'   => __( '打开同步中心', 'sakura-imgopt' ),
					'url'     => Registry::url( 'storage', 'sync' ),
					'variant' => 'primary',
				),
				array(
					'label'   => __( '连接配置', 'sakura-imgopt' ),
					'url'     => Registry::url( 'storage', 'connection' ),
					'variant' => 'ghost',
				),
			),
			'island'   => true,
			'skeleton' => array(
				'cards' => array( 'upload', 'delete' ),
			),
		);
	}

	/**
	 * Card chrome for the upload block.
	 *
	 * @return array<string,mixed>
	 */
	private function upload_card(): array {
		return array(
			'id'          => 'upload',
			'kicker'      => 'UPLOAD QUEUE',
			'title'       => __( '上传队列', 'sakura-imgopt' ),
			'description' => __( '从本地到云端：失败的会重传，被锁住的要人确认。锁只作用在它自己的那个对象上，解除后请回到这里点重传。', 'sakura-imgopt' ),
			'wide'        => true,
			'placement'   => Layout::card( 'queue', 'upload' ),
		);
	}
	/**
	 * Card chrome for the delete block.
	 *
	 * @return array<string,mixed>
	 */
	private function card(): array {
		return array(
			'id'          => 'delete',
			'kicker'      => 'DELETE QUEUE',
			'title'       => __( '删除队列', 'sakura-imgopt' ),
			'description' => sprintf(
				/* translators: %s: retention in days. */
				__( '删除任务先排进这里，由 WP-Cron 逐条执行。排队、执行中、已完成与已放弃都会保留；完成的记录保留 %s 天后自动清理。', 'sakura-imgopt' ),
				number_format_i18n( Delete_Jobs::DONE_RETENTION_DAYS )
			),
			'wide'        => true,
			'placement'   => Layout::card( 'queue', 'delete' ),
		);
	}

	/**
	 * Page-wide data: the live snapshot plus the client's polling and export
	 * settings. The REST base is page-level and lives in the payload's top-level
	 * rest block, so this block does not restate it.
	 *
	 * @param array<string,mixed> $snapshot Current snapshot.
	 * @return array<string,mixed>
	 */
	private function data( array $snapshot ): array {
		return array(
			'snapshot'      => $snapshot,
			'per_page'      => self::PER_PAGE,
			'poll'          => array(
				'active' => 4000,
				'idle'   => 15000,
				'max'    => 30000,
			),
			'export'        => array(
				'url' => esc_url_raw(
					add_query_arg(
						array(
							'action'   => 'sakura_s3_delete_queue',
							'task'     => 'export',
							'_wpnonce' => wp_create_nonce( 'sakura_s3_delete_queue' ),
						),
						admin_url( 'admin-post.php' )
					)
				),
			),
			// Upload log export: same admin-post pattern as the delete queue, so the
			// browser starts a download and the page never reloads.
			'upload_export' => array(
				'url' => esc_url_raw(
					add_query_arg(
						array(
							'action'   => 'sakura_s3_upload_export',
							'_wpnonce' => wp_create_nonce( 'sakura_s3_upload_export' ),
						),
						admin_url( 'admin-post.php' )
					)
				),
			),
			'stale_seconds' => self::STALE_SECONDS,
		);
	}

	/**
	 * All copy the island reads.
	 *
	 * @return array<string,mixed>
	 */
	private function strings(): array {
		return array(
			'upload'           => array(
				'kicker'       => 'UPLOAD QUEUE',
				'heldTitle'    => __( '待核对（会挡掉该对象之后的写入）', 'sakura-imgopt' ),
				'failedTitle'  => __( '失败的上传', 'sakura-imgopt' ),
				/* translators: %s: number of objects whose remote outcome is unknown. */
				'heldBadge'    => __( '待核对 %s', 'sakura-imgopt' ),
				/* translators: %s: number of attachments waiting to be resent. */
				'failedBadge'  => __( '待重传 %s', 'sakura-imgopt' ),
				'colObject'    => __( '对象', 'sakura-imgopt' ),
				'colSize'      => __( '大小', 'sakura-imgopt' ),
				'colState'     => __( '状态', 'sakura-imgopt' ),
				'colError'     => __( '原因', 'sakura-imgopt' ),
				'colAction'    => __( '操作', 'sakura-imgopt' ),
				'retry'        => __( '重传', 'sakura-imgopt' ),
				'superseded'   => __( '已补上', 'sakura-imgopt' ),
				'noAttachment' => __( '无附件', 'sakura-imgopt' ),
				'noAttachmentHint' => __( '这条记录没有关联附件，无法按附件重传；请从同步中心处理对应文件。', 'sakura-imgopt' ),
				'release'      => __( '已确认停止，解除', 'sakura-imgopt' ),
				'inflightHint' => __( '仍在执行中，等它自己结束', 'sakura-imgopt' ),
				'empty'        => __( '没有失败的上传。', 'sakura-imgopt' ),
				'releaseTitle' => __( '解除这道锁', 'sakura-imgopt' ),
				'releaseBody'  => __( '只有在确认旧请求已经停止时才解除。解除只清除这道闸，不会重传；之后请回到上面点重传。', 'sakura-imgopt' ),
				'releaseConfirm' => __( '确认解除', 'sakura-imgopt' ),
				'releasedTitle' => __( '已解除', 'sakura-imgopt' ),
				'retriedTitle' => __( '已重排上传', 'sakura-imgopt' ),
				'activityTitle'  => __( '最近上传', 'sakura-imgopt' ),
				/* translators: 1: total rows, 2: successful rows, 3: failed rows. */
				'activityTotal'  => __( '共 %1$s 条 · 成功 %2$s · 失败 %3$s', 'sakura-imgopt' ),
				'activityEmpty'  => __( '还没有上传记录。', 'sakura-imgopt' ),
				'colDuration'    => __( '耗时', 'sakura-imgopt' ),
				'colType'        => __( '类型', 'sakura-imgopt' ),
				'colId'          => __( 'ID', 'sakura-imgopt' ),
				'colReason'      => __( '失败原因', 'sakura-imgopt' ),
				'selectAll'      => __( '全选当前页', 'sakura-imgopt' ),
				/* translators: %s: object name. */
				'selectRow'      => __( '选择 %s', 'sakura-imgopt' ),
				'sortBy'         => __( '按列排序', 'sakura-imgopt' ),
				/* translators: %s: number of selected rows. */
				'selected'       => __( '已选 %s 项', 'sakura-imgopt' ),
				'retrySelected'  => __( '重传选中', 'sakura-imgopt' ),
				'export'         => __( '导出 CSV', 'sakura-imgopt' ),
				'exportHint'     => __( '未选择时导出全部记录。', 'sakura-imgopt' ),
				'retryHint'      => __( '只重排仍可重传的失败记录；已补上或无附件的不会重传。', 'sakura-imgopt' ),
				'avgDuration'    => __( '平均耗时', 'sakura-imgopt' ),
				'filterAria'     => __( '上传结果筛选', 'sakura-imgopt' ),
				'filterAll'      => __( '全部', 'sakura-imgopt' ),
				'filterOk'       => __( '成功', 'sakura-imgopt' ),
				'filterFail'     => __( '失败', 'sakura-imgopt' ),
				'searchLabel'    => __( '搜索对象名', 'sakura-imgopt' ),
				'searchPlaceholder' => __( '搜索文件名或路径，如：20261129', 'sakura-imgopt' ),
				'typeLabel'      => __( '文件类型', 'sakura-imgopt' ),
				'allTypes'       => __( '全部类型', 'sakura-imgopt' ),
				'dateLabel'      => __( '时间范围', 'sakura-imgopt' ),
				'allDates'       => __( '全部时间', 'sakura-imgopt' ),
				'last7'          => __( '近 7 天', 'sakura-imgopt' ),
				'last30'         => __( '近 30 天', 'sakura-imgopt' ),
				'last90'         => __( '近 90 天', 'sakura-imgopt' ),
				'colTime'        => __( '时间', 'sakura-imgopt' ),
			),
			'failed'           => __( '请求失败，请稍后重试。', 'sakura-imgopt' ),
			'network'          => __( '网络请求失败，服务器没有响应。', 'sakura-imgopt' ),
			'cancel'           => __( '取消', 'sakura-imgopt' ),
			'stateLabels'      => array(
				'all'     => __( '全部', 'sakura-imgopt' ),
				'queued'  => __( '排队', 'sakura-imgopt' ),
				'running' => __( '执行中', 'sakura-imgopt' ),
				'done'    => __( '已完成', 'sakura-imgopt' ),
				'dead'    => __( '已放弃', 'sakura-imgopt' ),
				'failed'  => __( '失败', 'sakura-imgopt' ),
			),
			'resolutionLabels' => array(
				'deleted' => __( '已删除', 'sakura-imgopt' ),
				'kept'    => __( '已保留', 'sakura-imgopt' ),
				'skipped' => __( '已跳过', 'sakura-imgopt' ),
			),
			'dispatch'         => array(
				'kicker'      => 'DISPATCH',
				'title'       => __( '批量调度', 'sakura-imgopt' ),
				'desc'        => __( '任务先进队列，凑够一批或等满时间再执行；关闭后立即执行。', 'sakura-imgopt' ),
				'enabled'     => __( '启用批量调度', 'sakura-imgopt' ),
				'enabledHint' => __( '关闭后每条删除立即执行，等同原有行为。', 'sakura-imgopt' ),
				'save'        => __( '保存设置', 'sakura-imgopt' ),
				'saving'      => __( '保存中…', 'sakura-imgopt' ),
				'saved'       => __( '已保存，下一批生效。', 'sakura-imgopt' ),
				'saveFailed'  => __( '保存失败，请稍后重试。', 'sakura-imgopt' ),
				'fields'      => array(
					array(
						'key'   => 'batch_size',
						'label' => __( '每车件数', 'sakura-imgopt' ),
						'hint'  => __( '凑满这么多就立即执行', 'sakura-imgopt' ),
						'unit'  => __( '件', 'sakura-imgopt' ),
						'min'   => 1,
						'max'   => 200,
					),
					array(
						'key'   => 'max_wait',
						'label' => __( '最长等待', 'sakura-imgopt' ),
						'hint'  => __( '等这么久还没凑够也执行；0 = 立即', 'sakura-imgopt' ),
						'unit'  => __( '秒', 'sakura-imgopt' ),
						'min'   => 0,
						'max'   => 86400,
					),
					array(
						'key'   => 'batch_bytes',
						'label' => __( '每车最大体积', 'sakura-imgopt' ),
						'hint'  => __( '达到这个体积就执行；0 = 不限', 'sakura-imgopt' ),
						'unit'  => __( 'MB', 'sakura-imgopt' ),
						'min'   => 0,
						'max'   => 10240,
					),
					array(
						'key'   => 'batch_time',
						'label' => __( '单次运行上限', 'sakura-imgopt' ),
						'hint'  => __( '一次最多跑多久，防止请求超时', 'sakura-imgopt' ),
						'unit'  => __( '秒', 'sakura-imgopt' ),
						'min'   => 10,
						'max'   => 60,
					),
					array(
						'key'   => 'max_attempts',
						'label' => __( '失败重试次数', 'sakura-imgopt' ),
						'hint'  => __( '连续失败达到这个次数后标记为已放弃', 'sakura-imgopt' ),
						'unit'  => __( '次', 'sakura-imgopt' ),
						'min'   => 1,
						'max'   => 20,
					),
					array(
						'key'   => 'retry_base',
						'label' => __( '首次重试间隔', 'sakura-imgopt' ),
						'hint'  => __( '第一次失败后的等待时间，之后按 2 倍递增', 'sakura-imgopt' ),
						'unit'  => __( '秒', 'sakura-imgopt' ),
						'min'   => 10,
						'max'   => 3600,
					),
					array(
						'key'   => 'retry_max',
						'label' => __( '重试间隔上限', 'sakura-imgopt' ),
						'hint'  => __( '单次重试等待的上限，避免间隔无限增长', 'sakura-imgopt' ),
						'unit'  => __( '秒', 'sakura-imgopt' ),
						'min'   => 60,
						'max'   => 86400,
					),
				),
				'status'      => array(
					/* translators: 1: queued rows, 2: queued megabytes, 3: seconds the oldest row has waited. */
					'waiting'    => __( '候车 %1$s 件 / %2$s MB；最早一件已等 %3$s 秒', 'sakura-imgopt' ),
					/* translators: %s: seconds until the next forced run. */
					'due'        => __( '，最迟 %s 秒后执行。', 'sakura-imgopt' ),
					'checkpoint' => __( '，下个检查点执行。', 'sakura-imgopt' ),
					'disabled'   => __( '攒批已关闭：任务进入队列后立即执行。', 'sakura-imgopt' ),
					'empty'      => __( '队列空闲，没有等待中的任务。', 'sakura-imgopt' ),
				),
			),
			'table'            => array(
				'select'      => __( '选择', 'sakura-imgopt' ),
				'selectAll'   => __( '全选当前页', 'sakura-imgopt' ),
				'id'          => __( 'ID', 'sakura-imgopt' ),
				'object'      => __( '对象', 'sakura-imgopt' ),
				'state'       => __( '状态', 'sakura-imgopt' ),
				'attempts'    => __( '尝试', 'sakura-imgopt' ),
				'progress'    => __( '进度 / 说明', 'sakura-imgopt' ),
				'created'     => __( '入队时间', 'sakura-imgopt' ),
				'ended'       => __( '结束时间', 'sakura-imgopt' ),
				'sortLabel'   => __( '排序', 'sakura-imgopt' ),
				'sortDefault' => __( '默认顺序', 'sakura-imgopt' ),
				'sortBy'      => __( '按列排序', 'sakura-imgopt' ),
				'sortAscending' => __( '升序', 'sakura-imgopt' ),
				'sortDescending' => __( '降序', 'sakura-imgopt' ),
				'sortDirection' => __( '排序方向', 'sakura-imgopt' ),
				'emptyAll'    => __( '队列为空', 'sakura-imgopt' ),
				'emptyState'  => __( '当前筛选下没有记录', 'sakura-imgopt' ),
				'emptyAllHint' => __( '删除对象时任务会自动排进这里；当前没有排队、执行中或已完成的记录。', 'sakura-imgopt' ),
				'emptyStateHint' => __( '换个状态看，或点「全部」回到完整队列。', 'sakura-imgopt' ),
				/* translators: 1: attachment id, 2: profile id. */
				'ref'         => __( '附件 #%1$s · 配置 %2$s', 'sakura-imgopt' ),
				'keyTitle'    => __( '对象 key', 'sakura-imgopt' ),
			),
'uploadLive'       => array(
				'title'        => __( '实时上传', 'sakura-imgopt' ),
				'avgDuration'  => __( '平均耗时', 'sakura-imgopt' ),
				'auto'         => __( '自动更新中', 'sakura-imgopt' ),
				'paused'       => __( '已暂停自动更新', 'sakura-imgopt' ),
				'pause'        => __( '暂停更新', 'sakura-imgopt' ),
				'resume'       => __( '继续更新', 'sakura-imgopt' ),
				'refresh'      => __( '立即刷新', 'sakura-imgopt' ),
				/* translators: %s: time of the last refresh. */
				'lastUpdated'  => __( '最后更新 %s', 'sakura-imgopt' ),
				'pending'      => __( '待重传', 'sakura-imgopt' ),
				'running'      => __( '上传中', 'sakura-imgopt' ),
				'done'         => __( '已上传', 'sakura-imgopt' ),
				'dead'         => __( '失败', 'sakura-imgopt' ),
				/* translators: %s: queued rows. */
				'queuedShort'  => __( '排队 %s', 'sakura-imgopt' ),
				/* translators: %s: rows waiting to retry. */
				'retryingShort' => __( '其中 %s 个等待重试', 'sakura-imgopt' ),
				/* translators: 1: window in minutes, 2: completed rows. */
				'recent'       => __( '近 %1$s 分钟上传 %2$s 个', 'sakura-imgopt' ),
				/* translators: %s: completions per minute. */
				'rate'         => __( '%s 个/分', 'sakura-imgopt' ),
				/* translators: %s: estimated remaining time. */
				'eta'          => __( '预计剩余 %s', 'sakura-imgopt' ),
				/* translators: %s: countdown to the next due job. */
				'next'         => __( '下一批：%s', 'sakura-imgopt' ),
				/* translators: 1: uploaded since opening, 2: pending at open. */
				'session'      => __( '本次打开后上传 %1$s / %2$s', 'sakura-imgopt' ),
				'sessionEmpty' => __( '打开时没有待处理任务', 'sakura-imgopt' ),
				'stalledTitle' => __( '上传可能停滞', 'sakura-imgopt' ),
				'stalledHint'  => __( '请检查上传统计与服务连接。', 'sakura-imgopt' ),
				/* translators: 1: row id, 2: object key. */
				'runningNow'   => __( '正在上传 #%1$s · %2$s', 'sakura-imgopt' ),
				/* translators: %s: retention in days. */
				'retention'    => __( '上传记录保留 %s 天，可导出 CSV 归档。', 'sakura-imgopt' ),
				/* translators: %s: days until the row is pruned. */
				'purgeAfter'   => __( '%s 天后清理', 'sakura-imgopt' ),
				'noRunning'    => __( '上传在产生附件的请求内完成，没有排队中的任务。', 'sakura-imgopt' ),
			),
			'live'             => array(
				// Uploads settle inside the request that creates the attachment,
				// so there is no running set: the four blocks read as
				// 待重传 / 上传中 / 已上传 / 已补上 instead of the delete queue's
				// 待处理 / 执行中 / 已完成 / 已放弃.
				'title'        => __( '实时队列', 'sakura-imgopt' ),
				'auto'         => __( '自动更新中', 'sakura-imgopt' ),
				'paused'       => __( '已暂停自动更新', 'sakura-imgopt' ),
				'pause'        => __( '暂停更新', 'sakura-imgopt' ),
				'resume'       => __( '继续更新', 'sakura-imgopt' ),
				'refresh'      => __( '立即刷新', 'sakura-imgopt' ),
				/* translators: %s: time of the last refresh. */
				'lastUpdated'  => __( '最后更新 %s', 'sakura-imgopt' ),
				'pending'      => __( '待处理', 'sakura-imgopt' ),
				'running'      => __( '执行中', 'sakura-imgopt' ),
				'done'         => __( '已完成', 'sakura-imgopt' ),
				'dead'         => __( '已放弃', 'sakura-imgopt' ),
				/* translators: %s: queued rows. */
				'queuedShort'  => __( '排队 %s', 'sakura-imgopt' ),
				/* translators: %s: rows waiting to retry. */
				'retryingShort' => __( '其中 %s 个等待重试', 'sakura-imgopt' ),
				/* translators: 1: window in minutes, 2: completed rows. */
				'recent'       => __( '近 %1$s 分钟完成 %2$s 个', 'sakura-imgopt' ),
				/* translators: %s: completions per minute. */
				'rate'         => __( '%s 个/分', 'sakura-imgopt' ),
				/* translators: %s: estimated remaining time. */
				'eta'          => __( '预计剩余 %s', 'sakura-imgopt' ),
				/* translators: %s: countdown to the next due job. */
				'next'         => __( '下一批：%s', 'sakura-imgopt' ),
				/* translators: 1: completed since opening the page, 2: pending when it opened. */
				'session'      => __( '本次打开后完成 %1$s / %2$s', 'sakura-imgopt' ),
				'sessionEmpty' => __( '打开时没有待处理任务', 'sakura-imgopt' ),
				'stalledTitle' => __( '队列可能停滞', 'sakura-imgopt' ),
				'stalledHint'  => __( '可在服务器执行 wp cron event run sakura_imgopt_s3_delete_tick，或访问站点触发 WP-Cron。', 'sakura-imgopt' ),
				/* translators: 1: row id, 2: object key, 3: time since the last activity. */
				'runningNow'   => __( '正在执行 #%1$s · %2$s（最近活动 %3$s）', 'sakura-imgopt' ),
				/* translators: %s: retention in days. */
				'retention'    => __( '已完成记录保留 %s 天，可导出 CSV 归档。', 'sakura-imgopt' ),
				/* translators: %s: retention in days. */
				'purgeAfter'   => __( '%s 天后清理', 'sakura-imgopt' ),
				'noRunning'    => __( '目前没有正在执行的任务。', 'sakura-imgopt' ),
			),
			'actions'          => array(
				'retry'       => __( '重试选中', 'sakura-imgopt' ),
				'drop'        => __( '丢弃选中', 'sakura-imgopt' ),
				'export'      => __( '导出 CSV', 'sakura-imgopt' ),
				/* translators: %s: selected rows. */
				'selected'    => __( '已选 %s 项', 'sakura-imgopt' ),
				'retryHint'   => __( '只重排排队中、失败或已放弃的记录；已完成不会重试。', 'sakura-imgopt' ),
				'dropHint'    => __( '丢弃只删队列记录，不会删除云端对象。', 'sakura-imgopt' ),
				'exportHint'  => __( '未选择时导出全部记录。', 'sakura-imgopt' ),
				'retrying'    => __( '正在重排…', 'sakura-imgopt' ),
				'dropping'    => __( '正在丢弃…', 'sakura-imgopt' ),
				'refreshing'  => __( '正在刷新…', 'sakura-imgopt' ),
			),
			'notices'          => array(
				'retryTitle'  => __( '已重排任务', 'sakura-imgopt' ),
				'dropTitle'   => __( '已丢弃队列记录', 'sakura-imgopt' ),
				'errorTitle'  => __( '操作没有完成', 'sakura-imgopt' ),
				'refreshFail' => __( '自动刷新失败，正在重试。', 'sakura-imgopt' ),
				'kicker'      => 'DELETE QUEUE',
			),
			'dropConfirm'      => array(
				'title'   => __( '丢弃队列记录', 'sakura-imgopt' ),
				'text'    => __( '只会删除队列记录，不会删除云端对象；这些对象会留在桶里。确定丢弃选中的记录吗？', 'sakura-imgopt' ),
				'confirm' => __( '丢弃记录', 'sakura-imgopt' ),
			),
			'pagination'       => array(
				'label'   => __( '队列分页', 'sakura-imgopt' ),
				/* translators: 1: first row shown, 2: last row shown, 3: total rows. */
				'summary' => __( '显示 %1$s–%2$s 项，共 %3$s 项', 'sakura-imgopt' ),
				'perPage' => __( '每页', 'sakura-imgopt' ),
				'prev'    => __( '上一页', 'sakura-imgopt' ),
				'next'    => __( '下一页', 'sakura-imgopt' ),
			),
			'aria'             => array(
				'filters' => __( '队列状态筛选', 'sakura-imgopt' ),
				'summary' => __( '队列状态统计', 'sakura-imgopt' ),
				'table'   => __( '删除队列', 'sakura-imgopt' ),
				'live'    => __( '实时队列进度', 'sakura-imgopt' ),
			),
			'notice'           => array(
				'closeLabel' => __( '关闭', 'sakura-imgopt' ),
				'button'     => __( '知道了', 'sakura-imgopt' ),
				'closeIcon'  => Modal::close_icon(),
				'mascot'     => Modal::mascot(),
			),
		);
	}

	/**
	 * Header status card, refreshed by every snapshot.
	 *
	 * @param array<string,int> $counts        Counts.
	 * @param int               $pending       Queued + running.
	 * @param int               $last_activity Last activity timestamp.
	 * @param int               $last_done     Last completion timestamp.
	 * @return array<string,mixed>
	 */
	private function head_status( array $counts, int $pending, int $last_activity, int $last_done ): array {
		$dead    = $counts['dead'];
		$stalled = $pending > 0 && ( $last_activity <= 0 || ( time() - $last_activity ) >= self::STALE_SECONDS );
		$tone    = 'ok';
		$badge   = array(
			'text' => __( '空闲', 'sakura-imgopt' ),
			'tone' => 'neutral',
		);

		if ( $stalled ) {
			$tone  = 'warn';
			$badge = array(
				'text' => __( '可能停滞', 'sakura-imgopt' ),
				'tone' => 'warn',
			);
		} elseif ( $pending > 0 ) {
			$tone  = 'warn';
			$badge = array(
				'text' => __( '运行中', 'sakura-imgopt' ),
				'tone' => 'ok',
			);
		} elseif ( $dead > 0 ) {
			$tone  = 'warn';
			$badge = array(
				'text' => __( '有待处理', 'sakura-imgopt' ),
				'tone' => 'warn',
			);
		}

		$latest = max( $last_activity, $last_done );

		return array(
			'label'  => __( '队列状态', 'sakura-imgopt' ),
			'value'  => $pending > 0 ? sprintf( /* translators: %s: queued and running rows. */ __( '待处理 %s', 'sakura-imgopt' ), number_format_i18n( $pending ) ) : __( '队列空闲', 'sakura-imgopt' ),
			'sub'    => sprintf(
				/* translators: 1: completed rows, 2: abandoned rows, 3: last update time. */
				__( '已完成 %1$s · 已放弃 %2$s · 最近更新 %3$s', 'sakura-imgopt' ),
				number_format_i18n( $counts['done'] ),
				number_format_i18n( $dead ),
				$latest > 0 ? $this->date_label( 'm-d H:i', $latest ) : __( '暂无记录', 'sakura-imgopt' )
			),
			'tone'   => $tone,
			'badge'  => $badge,
			'id'     => 'sakura-deletes-status-value',
			'sub_id' => 'sakura-deletes-status-sub',
		);
	}

	/**
	 * One table row, formatted for display.
	 *
	 * @param array<string,mixed> $row Raw row.
	 * @return array<string,mixed>
	 */
	private function row( array $row ): array {
		$state      = (string) ( $row['state'] ?? 'queued' );
		$attempts   = max( 0, (int) ( $row['attempts'] ?? 0 ) );
		$resolution = (string) ( $row['resolution'] ?? '' );
		$next_at    = $this->timestamp( (string) ( $row['next_at'] ?? '' ) );
		$next_in    = $next_at > 0 ? max( 0, $next_at - time() ) : null;
		$updated    = $this->timestamp( (string) ( $row['updated_at'] ?? '' ) );
		$completed  = $this->timestamp( (string) ( $row['completed_at'] ?? '' ) );
		$created    = $this->timestamp( (string) ( $row['created_at'] ?? '' ) );
		$max_tries  = Delete_Jobs::max_attempts();
		$ended      = $completed > 0
			? $completed
			: ( ( $attempts > 0 || in_array( $state, array( 'done', 'dead' ), true ) ) ? $updated : 0 );
		$percent    = min( 100.0, ( $attempts / max( 1, $max_tries ) ) * 100 );
		$badge      = array(
			'label' => __( '排队', 'sakura-imgopt' ),
			'tone'  => 'info',
		);
		$progress   = array(
			'kind'    => 'queued',
			'percent' => 0.0,
			'label'   => __( '等待执行', 'sakura-imgopt' ),
		);

		if ( 'running' === $state ) {
			$badge    = array(
				'label' => __( '执行中', 'sakura-imgopt' ),
				'tone'  => 'warn',
			);
			$progress = array(
				'kind'    => 'running',
				'percent' => null,
				'label'   => sprintf(
					/* translators: %s: time since the worker last touched the row. */
					__( '正在删除 · 最近活动 %s', 'sakura-imgopt' ),
					$this->ago_label( $updated )
				),
			);
		} elseif ( 'done' === $state ) {
			$label    = $this->resolution_label( $resolution );
			$badge    = array(
				'label' => $label,
				'tone'  => 'deleted' === $resolution ? 'ok' : 'neutral',
			);
			$progress = array(
				'kind'    => 'done',
				'percent' => 100.0,
				'label'   => $completed > 0
					? sprintf( /* translators: %s: completion time. */ __( '完成于 %s', 'sakura-imgopt' ), $this->date_label( 'm-d H:i:s', $completed ) )
					: __( '已完成', 'sakura-imgopt' ),
			);
		} elseif ( 'dead' === $state ) {
			$badge    = array(
				'label' => __( '已放弃', 'sakura-imgopt' ),
				'tone'  => 'bad',
			);
			$progress = array(
				'kind'    => 'dead',
				'percent' => $percent,
				'label'   => sprintf(
					/* translators: 1: attempts, 2: maximum attempts. */
					__( '已尝试 %1$s / %2$s 次', 'sakura-imgopt' ),
					number_format_i18n( $attempts ),
					number_format_i18n( $max_tries )
				),
			);
		} elseif ( 'failed' === $state ) {
			$badge    = array(
				'label' => __( '失败', 'sakura-imgopt' ),
				'tone'  => 'bad',
			);
			$progress = array(
				'kind'    => 'dead',
				'percent' => $percent,
				'label'   => sprintf(
					/* translators: 1: attempts, 2: maximum attempts. */
					__( '已尝试 %1$s / %2$s 次', 'sakura-imgopt' ),
					number_format_i18n( $attempts ),
					number_format_i18n( $max_tries )
				),
			);
		} elseif ( $attempts > 0 ) {
			$badge    = array(
				'label' => __( '等待重试', 'sakura-imgopt' ),
				'tone'  => 'warn',
			);
			$progress = array(
				'kind'    => 'retrying',
				'percent' => $percent,
				'label'   => null === $next_in
					? sprintf( /* translators: %s: attempts. */ __( '第 %s 次失败，等待重试', 'sakura-imgopt' ), number_format_i18n( $attempts ) )
					: sprintf(
						/* translators: 1: attempts, 2: countdown. */
						__( '第 %1$s 次失败，约 %2$s后重试', 'sakura-imgopt' ),
						number_format_i18n( $attempts ),
						$this->countdown_label( $next_in )
					),
			);
		}

		return array(
			'id'              => (int) ( $row['id'] ?? 0 ),
			'key'             => (string) ( $row['object_key'] ?? '' ),
			'attachment_id'   => (int) ( $row['attachment_id'] ?? 0 ),
			'profile_id'      => (string) ( $row['profile_id'] ?? '' ),
			'state'           => $state,
			'badge'           => $badge,
			'attempts'        => $attempts,
			'max_attempts'    => $max_tries,
			'attempt_label'   => sprintf( '%1$s / %2$s', number_format_i18n( $attempts ), number_format_i18n( $max_tries ) ),
			'attempt_percent' => $percent,
			'progress'        => $progress,
			'error'           => (string) ( $row['last_error'] ?? '' ),
			'updated_label'   => $updated > 0 ? $this->date_label( 'm-d H:i:s', $updated ) : '—',
			'created_label'   => $created > 0 ? $this->date_label( 'm-d H:i:s', $created ) : '—',
			'ended_label'     => $ended > 0 ? $this->date_label( 'm-d H:i:s', $ended ) : '—',
			'completed_label' => $completed > 0 ? $this->date_label( 'm-d H:i:s', $completed ) : '',
			'resolution'      => $resolution,
			'resolution_label' => '' !== $resolution ? $this->resolution_label( $resolution ) : '',
			'duration_label'  => ( $completed > 0 && $created > 0 ) ? $this->duration_label( max( 0, $completed - $created ) ) : '',
			'next_in'         => $next_in,
			'next_label'      => null === $next_in ? '' : $this->countdown_label( $next_in ),
		);
	}

	/**
	 * One currently running row for the live strip.
	 *
	 * @param array<string,mixed> $row Raw row.
	 * @return array<string,mixed>
	 */
	private function running_row( array $row ): array {
		$updated = $this->timestamp( (string) ( $row['updated_at'] ?? '' ) );
		$age     = $updated > 0 ? max( 0, time() - $updated ) : null;

		return array(
			'id'          => (int) ( $row['id'] ?? 0 ),
			'key'         => (string) ( $row['object_key'] ?? '' ),
			'attempts'    => max( 0, (int) ( $row['attempts'] ?? 0 ) ),
			'age_seconds' => $age,
			'age_label'   => null === $age ? __( '刚刚', 'sakura-imgopt' ) : $this->ago_seconds( $age ),
		);
	}

	/**
	 * State slug whitelist for the URL and REST.
	 *
	 * @param string $state Raw state.
	 */
	private function normalize_state( string $state ): string {
		return in_array( $state, array( 'queued', 'running', 'done', 'dead', 'failed' ), true ) ? $state : 'all';
	}

	/**
	 * State filter from the current admin URL.
	 */
	private function request_state(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen state.
		return isset( $_GET['state'] ) ? $this->normalize_state( sanitize_key( wp_unslash( (string) $_GET['state'] ) ) ) : 'all';
	}

	/**
	 * Page number from the current admin URL.
	 */
	private function request_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen state.
		return isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
	}

	/**
	 * Format a timestamp for display.
	 *
	 * wp_date() is the WordPress way (site timezone and locale aware). The
	 * gmdate() fallback keeps a bare test shim, which does not load the full
	 * WordPress API, from fataling while building the payload.
	 *
	 * @param string $format    Date format understood by both functions.
	 * @param int    $timestamp Unix timestamp.
	 */
	private function date_label( string $format, int $timestamp ): string {
		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $timestamp ) : gmdate( $format, $timestamp );
	}

	/**
	 * GMT datetime to timestamp, zero for empty or placeholder values.
	 *
	 * @param string $value GMT datetime.
	 */
	private function timestamp( string $value ): int {
		if ( '' === $value || str_starts_with( $value, '1970-01-01' ) ) {
			return 0;
		}

		return (int) strtotime( $value . ' UTC' );
	}

	/**
	 * Human duration.
	 *
	 * @param int  $seconds Seconds.
	 * @param bool $approx  Prefix with "约" when true.
	 */
	private function duration_label( int $seconds, bool $approx = false ): string {
		$seconds = max( 0, $seconds );

		if ( $seconds < MINUTE_IN_SECONDS ) {
			$label = sprintf( /* translators: %s: seconds. */ __( '%s 秒', 'sakura-imgopt' ), number_format_i18n( $seconds ) );
		} elseif ( $seconds < HOUR_IN_SECONDS ) {
			$minutes = (int) floor( $seconds / MINUTE_IN_SECONDS );
			$rest    = $seconds % MINUTE_IN_SECONDS;
			$label   = $rest > 0
				? sprintf( /* translators: 1: minutes, 2: seconds. */ __( '%1$s 分 %2$s 秒', 'sakura-imgopt' ), number_format_i18n( $minutes ), number_format_i18n( $rest ) )
				: sprintf( /* translators: %s: minutes. */ __( '%s 分钟', 'sakura-imgopt' ), number_format_i18n( $minutes ) );
		} else {
			$hours   = (int) floor( $seconds / HOUR_IN_SECONDS );
			$minutes = (int) floor( ( $seconds % HOUR_IN_SECONDS ) / MINUTE_IN_SECONDS );
			$label   = $minutes > 0
				? sprintf( /* translators: 1: hours, 2: minutes. */ __( '%1$s 小时 %2$s 分', 'sakura-imgopt' ), number_format_i18n( $hours ), number_format_i18n( $minutes ) )
				: sprintf( /* translators: %s: hours. */ __( '%s 小时', 'sakura-imgopt' ), number_format_i18n( $hours ) );
		}

		return $approx ? sprintf( /* translators: %s: duration. */ __( '约 %s', 'sakura-imgopt' ), $label ) : $label;
	}

	/**
	 * Short countdown, e.g. "12 秒" or "2 分 5 秒".
	 *
	 * @param int $seconds Seconds.
	 */
	private function countdown_label( int $seconds ): string {
		$seconds = max( 0, $seconds );

		if ( 0 === $seconds ) {
			return __( '即将执行', 'sakura-imgopt' );
		}

		if ( $seconds < MINUTE_IN_SECONDS ) {
			return sprintf( /* translators: %s: seconds. */ __( '%s 秒', 'sakura-imgopt' ), number_format_i18n( $seconds ) );
		}

		return sprintf(
			/* translators: 1: minutes, 2: seconds. */
			__( '%1$s 分 %2$s 秒', 'sakura-imgopt' ),
			number_format_i18n( (int) floor( $seconds / MINUTE_IN_SECONDS ) ),
			number_format_i18n( $seconds % MINUTE_IN_SECONDS )
		);
	}

	/**
	 * "Last touched" label for a running row.
	 *
	 * @param int $timestamp Unix timestamp.
	 */
	private function ago_label( int $timestamp ): string {
		if ( $timestamp <= 0 ) {
			return __( '未知', 'sakura-imgopt' );
		}

		return $this->ago_seconds( max( 0, time() - $timestamp ) );
	}

	/**
	 * "N ago" from an elapsed number of seconds.
	 *
	 * @param int $seconds Elapsed seconds.
	 */
	private function ago_seconds( int $seconds ): string {
		if ( $seconds < 5 ) {
			return __( '刚刚', 'sakura-imgopt' );
		}

		return sprintf( /* translators: %s: duration. */ __( '%s前', 'sakura-imgopt' ), $this->duration_label( $seconds ) );
	}

	/**
	 * Completion rate formatted for the live strip.
	 *
	 * @param float $rate Completions per minute.
	 */
	private function rate_label( float $rate ): string {
		if ( $rate <= 0 ) {
			return '—';
		}

		return number_format_i18n( $rate, $rate < 10 ? 1 : 0 );
	}

	/**
	 * Stalled explanation with the actual idle time.
	 *
	 * @param int $last_activity Last activity timestamp.
	 */
	private function stalled_label( int $last_activity ): string {
		if ( $last_activity <= 0 ) {
			return __( '队列建立后还没有活动记录，WP-Cron 可能没有运行。', 'sakura-imgopt' );
		}

		return sprintf(
			/* translators: %s: idle duration. */
			__( '队列已 %s 没有推进，WP-Cron 可能没有运行。', 'sakura-imgopt' ),
			$this->duration_label( max( 0, time() - $last_activity ), true )
		);
	}

	/**
	 * Display label for a completion resolution.
	 *
	 * @param string $resolution deleted | kept | skipped.
	 */
	private function resolution_label( string $resolution ): string {
		switch ( $resolution ) {
			case 'deleted':
				return __( '已删除', 'sakura-imgopt' );
			case 'kept':
				return __( '已保留', 'sakura-imgopt' );
			case 'skipped':
				return __( '已跳过', 'sakura-imgopt' );
		}

		return __( '已完成', 'sakura-imgopt' );
	}
}
