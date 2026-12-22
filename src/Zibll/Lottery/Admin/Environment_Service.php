<?php
/**
 * Environment self-check and repair for the lottery module.
 *
 * Answers one question: "is everything this module depends on actually in
 * place?" — the 16 tables and their storage engine, the settings option, the
 * activity/pool/snapshot/board records, the grant worker cron, the /lucky
 * rewrite, the Zibll theme functions, the card password table and Redis.
 *
 * The repair path is deliberately narrow: it can (re)build the schema, fill in
 * missing settings, schedule the worker and flush the rewrite rules. It never
 * drops a table, never overwrites stored settings and refuses to run while the
 * legacy tables are still present (the cutover window).
 *
 * @package Sakura\ImageOptimizer
 */

declare(strict_types=1);

namespace Sakura\ImageOptimizer\Zibll\Lottery\Admin;

use Sakura\ImageOptimizer\Zibll\License;
use Sakura\ImageOptimizer\Zibll\Lottery\Context;
use Sakura\ImageOptimizer\Zibll\Lottery\Lifecycle;
use Sakura\ImageOptimizer\Zibll\Lottery\Frontend\Page;
use Sakura\ImageOptimizer\Zibll\Lottery\Schema;
use Sakura\ImageOptimizer\Zibll\Lottery\Services\Audit_Service;
use Sakura\ImageOptimizer\Zibll\Lottery\Settings;
use Sakura\ImageOptimizer\Zibll\Lottery\Support\Wp_Redis_Connection;

/**
 * Read-only checks plus the four whitelisted repair steps.
 */
final class Environment_Service {

	/**
	 * Steps the repair endpoint accepts.
	 */
	public const STEPS = array( 'all', 'tables', 'option', 'cron', 'page' );

	/**
	 * Database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Table gateway.
	 *
	 * @var Schema
	 */
	private Schema $schema;

	/**
	 * Optional composition root (absent when wpdb is a test double).
	 *
	 * @var Context|null
	 */
	private ?Context $ctx;

	/**
	 * Table name => engine, or null when missing, memoized for this service.
	 *
	 * The checks page asks about the same tables several times (the 16-table
	 * group, then one table per scalar); without this memo every ask is a
	 * separate information_schema round trip and Query Monitor flags the
	 * repeats. Repair clears it before rebuilding so the follow-up checks see
	 * tables the action just created.
	 *
	 * @var array<string,string|null>
	 */
	private array $table_meta_cache = array();

	/**
	 * Store dependencies; no IO here.
	 *
	 * @param \wpdb        $wpdb Database.
	 * @param Context|null $ctx  Composition root.
	 */
	public function __construct( \wpdb $wpdb, ?Context $ctx = null ) {
		$this->wpdb   = $wpdb;
		$this->schema = new Schema( (string) $wpdb->prefix );
		$this->ctx    = $ctx;
	}

	/**
	 * Build the service from the composition root when a real wpdb is around.
	 *
	 * @return self|null
	 */
	public static function from_context(): ?self {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}

		return new self( $wpdb, Context::create( $wpdb ) );
	}

	/**
	 * One row per dependency: label, value, tone, note and the fix it maps to.
	 *
	 * @return array<int,array{key:string,label:string,value:string,tone:string,note:string,fix:string}>
	 */
	public function checks(): array {
		$tables  = $this->schema->tables();
		$meta    = $this->table_meta( array_values( $tables ) );
		$missing = array();
		foreach ( $tables as $key => $name ) {
			if ( ! isset( $meta[ $name ] ) ) {
				$missing[] = $key;
			}
		}

		$rows = array();

		$rows[] = array(
			'key'   => 'tables',
			'label' => __( '数据表', 'sakura-imgopt' ),
			'value' => sprintf( '%d / %d', count( $meta ), count( $tables ) ),
			'tone'  => $missing ? ( count( $meta ) > 0 ? 'warn' : 'bad' ) : 'ok',
			'note'  => $missing
				? sprintf(
					/* translators: %s: comma separated table keys. */
					__( '缺少 %s；抽奖会整体不可用。', 'sakura-imgopt' ),
					implode( '、', $missing )
				)
				: __( '16 张表齐全。', 'sakura-imgopt' ),
			'fix'   => $missing ? 'tables' : '',
		);

		$non_innodb = array();
		foreach ( $meta as $name => $engine ) {
			if ( '' !== $engine && 'InnoDB' !== $engine ) {
				$non_innodb[] = (string) $name . '=' . (string) $engine;
			}
		}
		$rows[] = array(
			'key'   => 'engines',
			'label' => __( '存储引擎', 'sakura-imgopt' ),
			'value' => $non_innodb ? sprintf( '%d / %d InnoDB', count( $meta ) - count( $non_innodb ), count( $meta ) ) : __( '全部 InnoDB', 'sakura-imgopt' ),
			'tone'  => $non_innodb ? 'bad' : ( $missing ? 'warn' : 'ok' ),
			'note'  => $non_innodb
				? sprintf(
					/* translators: %s: table=engine list. */
					__( '非 InnoDB：%s；回滚事务不会撤销已写数据。', 'sakura-imgopt' ),
					implode( '、', $non_innodb )
				)
				: __( '事务回滚依赖 InnoDB。', 'sakura-imgopt' ),
			'fix'   => '',
		);

		$stored = get_option( Settings::OPTION, false );
		$keys   = is_array( $stored ) ? count( array_intersect_key( $stored, Settings::DEFAULTS ) ) : 0;
		$total  = count( Settings::DEFAULTS );
		$rows[] = array(
			'key'   => 'option',
			'label' => __( '抽奖设置', 'sakura-imgopt' ),
			/* translators: 1: saved keys, 2: expected keys. */
			'value' => is_array( $stored ) ? sprintf( __( '%1$d / %2$d 键', 'sakura-imgopt' ), $keys, $total ) : __( '未写入', 'sakura-imgopt' ),
			'tone'  => ! is_array( $stored ) ? 'bad' : ( $keys < $total ? 'warn' : 'ok' ),
			'note'  => is_array( $stored )
				? __( '设置按卡保存；缺失键会自动回落到默认值。', 'sakura-imgopt' )
				: __( '尚未写入选项，活动与前台读取会拿到默认值。', 'sakura-imgopt' ),
			'fix'   => ! is_array( $stored ) ? 'option' : '',
		);

		$campaign = $this->scalar( 'campaigns', "SELECT id FROM {table} WHERE status='active' ORDER BY id ASC LIMIT 1" );
		$rows[]   = array(
			'key'   => 'campaign',
			'label' => __( '抽奖活动', 'sakura-imgopt' ),
			/* translators: %d: campaign id. */
			'value' => $campaign > 0 ? sprintf( __( '活动 #%d', 'sakura-imgopt' ), $campaign ) : __( '未创建', 'sakura-imgopt' ),
			'tone'  => $campaign > 0 ? 'ok' : 'bad',
			'note'  => $campaign > 0 ? __( '活动、奖池、棋盘都挂在这条记录上。', 'sakura-imgopt' ) : __( '缺少 main 活动，奖池与棋盘页会显示空态。', 'sakura-imgopt' ),
			'fix'   => $campaign > 0 ? '' : 'all',
		);

		$snapshot = $this->scalar( 'campaigns', "SELECT current_snapshot_id FROM {table} WHERE status='active' LIMIT 1" );
		$rows[]   = array(
			'key'   => 'snapshot',
			'label' => __( '概率快照', 'sakura-imgopt' ),
			/* translators: %d: snapshot id. */
			'value' => $snapshot > 0 ? sprintf( __( '快照 #%d', 'sakura-imgopt' ), $snapshot ) : __( '未发布', 'sakura-imgopt' ),
			'tone'  => $snapshot > 0 ? 'ok' : 'warn',
			'note'  => $snapshot > 0 ? __( '抽奖只读当前快照。', 'sakura-imgopt' ) : __( '发布奖池后才有快照；保存奖池会自动发布。', 'sakura-imgopt' ),
			'fix'   => '',
		);

		$boards = $this->schema->table( 'boards' );
		$tiles  = $this->scalar( 'board_tiles', "SELECT COUNT(*) FROM {table} t INNER JOIN {$boards} b ON b.id=t.board_id WHERE b.board_key='main' AND t.status=1" );
		$rows[] = array(
			'key'   => 'board',
			'label' => __( '骰子棋盘', 'sakura-imgopt' ),
			/* translators: %d: configured tile count. */
			'value' => $tiles > 0 ? sprintf( __( '%d 格', 'sakura-imgopt' ), $tiles ) : __( '未配置', 'sakura-imgopt' ),
			'tone'  => $tiles >= 2 ? 'ok' : 'warn',
			'note'  => $tiles >= 2 ? __( '棋盘已配置，骰子玩法可用。', 'sakura-imgopt' ) : __( '棋盘至少需要 2 格；当前骰子玩法会报「棋盘尚未配置」。', 'sakura-imgopt' ),
			'fix'   => '',
		);

		$next = function_exists( 'wp_next_scheduled' ) ? (int) wp_next_scheduled( Lifecycle::CRON_HOOK ) : 0;
		$rows[] = array(
			'key'   => 'cron',
			'label' => __( '发奖队列', 'sakura-imgopt' ),
			'value' => $next > 0 ? $this->datetime( $next ) : __( '未排程', 'sakura-imgopt' ),
			'tone'  => $next > 0 ? 'ok' : 'bad',
			'note'  => $next > 0 ? __( '每小时处理一次待发奖品。', 'sakura-imgopt' ) : __( '没有排程时虚拟奖会一直停在待发放。', 'sakura-imgopt' ),
			'fix'   => $next > 0 ? '' : 'cron',
		);

		$page_id   = Page::page_id();
		$page_url  = $page_id > 0 ? (string) get_permalink( $page_id ) : '';
		$page_path = '' !== $page_url ? (string) wp_parse_url( $page_url, PHP_URL_PATH ) : '';
		$template  = $page_id > 0 ? (string) get_page_template_slug( $page_id ) : '';
		$page_ok   = $page_id > 0 && in_array( $template, array( Page::TEMPLATE, Page::LEGACY_TEMPLATE ), true );
		$rows[]    = array(
			'key'   => 'entry',
			'label' => __( '抽奖页面', 'sakura-imgopt' ),
			'value' => $page_id > 0
				? ( '' !== $page_path ? $page_path : sprintf( /* translators: %d: page id. */ __( '页面 #%d', 'sakura-imgopt' ), $page_id ) )
				: __( '未创建', 'sakura-imgopt' ),
			'tone'  => $page_ok ? 'ok' : 'warn',
			'note'  => $page_ok
				? __( '页面模板已接管：主题只输出页头和页脚，页面标题、文章盒子、侧栏和评论都不会包住抽奖。', 'sakura-imgopt' )
				: ( $page_id > 0
					? __( '页面存在但模板不是「抽奖中心（沉浸式）」；请在页面编辑器的「模板」里选择它，或点修复写回。', 'sakura-imgopt' )
					: __( '还没有使用「抽奖中心（沉浸式）」模板的页面；新建页面时在「模板」里选择该模板，或点修复自动创建。', 'sakura-imgopt' ) ),
			'fix'   => $page_ok ? '' : 'page',
		);

		$functions = array( 'zibpay_get_user_points', 'zibpay_get_user_balance', 'zibpay_update_user_points', 'zibpay_update_user_balance' );
		$absent    = array();
		foreach ( $functions as $function ) {
			if ( ! function_exists( $function ) ) {
				$absent[] = $function;
			}
		}
		$zibll  = class_exists( License::class ) && License::is_zibll_theme();
		$rows[] = array(
			'key'   => 'theme',
			'label' => __( '子比主题', 'sakura-imgopt' ),
			'value' => $zibll && ! $absent ? __( '已就绪', 'sakura-imgopt' ) : ( $zibll ? __( '函数缺失', 'sakura-imgopt' ) : __( '非子比主题', 'sakura-imgopt' ) ),
			'tone'  => $zibll && ! $absent ? 'ok' : 'bad',
			'note'  => $zibll && ! $absent
				? __( '积分/余额四个资产函数可用。', 'sakura-imgopt' )
				: sprintf(
					/* translators: %s: missing function names. */
					__( '缺少 %s；抽奖无法扣费与发奖。', 'sakura-imgopt' ),
					$absent ? implode( '、', $absent ) : __( '子比主题', 'sakura-imgopt' )
				),
			'fix'   => '',
		);

		$card_table = (string) $this->wpdb->prefix . 'zibpay_card_password';
		$has_cards  = isset( $this->table_meta( array( $card_table ) )[ $card_table ] );
		$rows[]     = array(
			'key'   => 'cards',
			'label' => __( '主题卡密表', 'sakura-imgopt' ),
			'value' => $has_cards ? __( '已存在', 'sakura-imgopt' ) : __( '未创建', 'sakura-imgopt' ),
			'tone'  => $has_cards ? 'ok' : 'warn',
			'note'  => $has_cards ? __( '卡密奖品可用。', 'sakura-imgopt' ) : __( '子比只在后台访问时建这张表；卡密奖会不可用。', 'sakura-imgopt' ),
			'fix'   => '',
		);

		$redis   = $this->redis_state();
		$rows[]  = array(
			'key'   => 'redis',
			'label' => __( 'Redis 限流', 'sakura-imgopt' ),
			'value' => $redis['value'],
			'tone'  => $redis['tone'],
			'note'  => $redis['note'],
			'fix'   => '',
		);

		$error   = (string) get_option( Schema::ERROR_OPTION, '' );
		$rows[]  = array(
			'key'   => 'errors',
			'label' => __( '最近错误', 'sakura-imgopt' ),
			'value' => '' !== $error ? $error : __( '无', 'sakura-imgopt' ),
			'tone'  => '' !== $error ? 'bad' : 'ok',
			'note'  => '' !== $error ? __( '上次建表失败的时间；修复成功后会清除。', 'sakura-imgopt' ) : __( '没有记录到建表错误。', 'sakura-imgopt' ),
			'fix'   => '' !== $error ? 'tables' : '',
		);

		$legacy = $this->legacy_tables();
		$rows[] = array(
			'key'   => 'cutover',
			'label' => __( '迁移状态', 'sakura-imgopt' ),
			/* translators: %d: legacy table count. */
			'value' => $legacy > 0 ? sprintf( __( '旧表 %d 张', 'sakura-imgopt' ), $legacy ) : __( '未检测到旧表', 'sakura-imgopt' ),
			'tone'  => $legacy > 0 ? 'bad' : 'ok',
			'note'  => $legacy > 0 ? __( '旧插件抽奖表仍在，先按切换手册完成改名，再使用修复动作。', 'sakura-imgopt' ) : __( '切换已完成或从未安装过旧插件。', 'sakura-imgopt' ),
			'fix'   => '',
		);

		return apply_filters( 'sakura_lottery_environment_checks', $rows, $this );
	}

	/**
	 * Version and inventory rows for the second card.
	 *
	 * @return array<int,array{label:string,value:string}>
	 */
	public function versions(): array {
		$installed = (string) get_option( Schema::VERSION_OPTION, '' );

		return array(
			array(
				'label' => __( '插件版本', 'sakura-imgopt' ),
				'value' => defined( 'SAKURA_TOOLS_VERSION' ) ? (string) SAKURA_TOOLS_VERSION : '—',
			),
			array(
				'label' => __( '表结构版本', 'sakura-imgopt' ),
				'value' => '' !== $installed ? $installed . ( $installed === $this->schema->version() ? '' : ' → ' . $this->schema->version() ) : __( '未安装', 'sakura-imgopt' ),
			),
			array(
				'label' => __( '设置键', 'sakura-imgopt' ),
				'value' => sprintf( '%d', count( Settings::DEFAULTS ) ),
			),
			array(
				'label' => __( '表前缀', 'sakura-imgopt' ),
				'value' => (string) $this->wpdb->prefix . 'sakura_lottery_',
			),
			array(
				'label' => __( '发奖 cron', 'sakura-imgopt' ),
				'value' => Lifecycle::CRON_HOOK,
			),
			array(
				'label' => __( 'REST 命名空间', 'sakura-imgopt' ),
				'value' => 'sakura-tools/v1/zibll/lottery',
			),
		);
	}

	/**
	 * Counts and an overall verdict, so the page head can show one number.
	 *
	 * @param array<int,array<string,string>> $checks Check rows.
	 * @return array{tone:string,text:string,ok:int,warn:int,bad:int,total:int}
	 */
	public function summary( array $checks ): array {
		$ok   = 0;
		$warn = 0;
		$bad  = 0;
		foreach ( $checks as $row ) {
			$tone = (string) ( $row['tone'] ?? 'ok' );
			if ( 'bad' === $tone ) {
				++$bad;
			} elseif ( 'warn' === $tone ) {
				++$warn;
			} else {
				++$ok;
			}
		}

		if ( $bad > 0 ) {
			$tone = 'bad';
			$text = sprintf(
				/* translators: %d: failing check count. */
				__( '%d 项未通过', 'sakura-imgopt' ),
				$bad
			);
		} elseif ( $warn > 0 ) {
			$tone = 'warn';
			$text = sprintf(
				/* translators: %d: warning count. */
				__( '%d 项需要处理', 'sakura-imgopt' ),
				$warn
			);
		} else {
			$tone = 'ok';
			$text = __( '全部通过', 'sakura-imgopt' );
		}

		return array(
			'tone'  => $tone,
			'text'  => $text,
			'ok'    => $ok,
			'warn'  => $warn,
			'bad'   => $bad,
			'total' => count( $checks ),
		);
	}

	/**
	 * Run one whitelisted repair step and return a fresh read model.
	 *
	 * @param string $step all|tables|option|cron|rewrite.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function repair( string $step ) {
		$step = sanitize_key( $step );
		if ( ! in_array( $step, self::STEPS, true ) ) {
			return new \WP_Error( 'sakura_lottery_repair_step', __( '未知的修复动作。', 'sakura-imgopt' ), array( 'status' => 400 ) );
		}
		if ( $this->schema->cutover_pending( $this->wpdb ) ) {
			return new \WP_Error(
				'sakura_lottery_cutover_pending',
				__( '检测到旧插件的抽奖表仍在：请先用切换手册完成 16 表改名，再启用本插件。现在建表会让改名失败。', 'sakura-imgopt' ),
				array( 'status' => 409 )
			);
		}

		$this->table_meta_cache = array();

		try {
			switch ( $step ) {
				case 'tables':
					delete_transient( Schema::READY_TRANSIENT );
					if ( ! $this->schema->install( $this->wpdb ) ) {
						return new \WP_Error( 'sakura_lottery_tables_failed', __( '建表失败：请检查数据库权限，或先修复切换状态。', 'sakura-imgopt' ), array( 'status' => 500 ) );
					}
					delete_transient( Schema::READY_TRANSIENT );
					break;

				case 'option':
					$this->ensure_option();
					break;

				case 'cron':
					Lifecycle::schedule();
					break;

				case 'page':
					if ( Page::ensure_page() < 1 ) {
						return new \WP_Error(
							'sakura_lottery_page_failed',
							__( '创建抽奖页面失败：请检查当前账号是否有新建页面的权限。', 'sakura-imgopt' ),
							array( 'status' => 500 )
						);
					}
					break;

				case 'all':
				default:
					Lifecycle::activate();
					$this->ensure_option();
					if ( ! $this->schema->maybe_install( $this->wpdb ) ) {
						return new \WP_Error( 'sakura_lottery_repair_failed', __( '修复未完成：建表仍然失败，请查看「最近错误」。', 'sakura-imgopt' ), array( 'status' => 500 ) );
					}
					Page::ensure_page();
					break;
			}
		} catch ( \Throwable $exception ) {
			return new \WP_Error( 'sakura_lottery_repair_failed', $exception->getMessage(), array( 'status' => 500 ) );
		}

		$this->audit( $step );
		$checks = $this->checks();

		return array(
			'checks'   => $checks,
			'versions' => $this->versions(),
			'summary'  => $this->summary( $checks ),
			'notice'   => array(
				'tone' => 'success',
				'text' => __( '修复动作已执行，下面是重新检测的结果。', 'sakura-imgopt' ),
			),
		);
	}

	/**
	 * Fill in missing (or the entire) settings option without touching stored values.
	 *
	 * @return void
	 */
	private function ensure_option(): void {
		$stored = get_option( Settings::OPTION, false );
		$merged = array_merge( Settings::DEFAULTS, is_array( $stored ) ? $stored : array() );
		update_option( Settings::OPTION, Settings::sanitize( $merged ), false );
	}

	/**
	 * Audit one repair so the ledger shows who touched the environment.
	 *
	 * @param string $step Step name.
	 * @return void
	 */
	private function audit( string $step ): void {
		if ( ! $this->ctx ) {
			return;
		}

		try {
			$audit = new Audit_Service( $this->ctx->audit(), $this->ctx->clock() );
			$audit->record(
				'environment',
				'success',
				__( '环境自检修复', 'sakura-imgopt' ),
				array( 'step' => $step ),
				'',
				function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0
			);
		} catch ( \Throwable $exception ) {
			unset( $exception );
		}
	}

	/**
	 * Table name => engine for the subset that exists.
	 *
	 * @param array<int,string> $names Table names.
	 * @return array<string,string>
	 */
	private function table_meta( array $names ): array {
		$names = array_values( array_unique( array_filter( $names ) ) );
		if ( ! $names ) {
			return array();
		}

		$uncached = array();
		foreach ( $names as $name ) {
			if ( ! array_key_exists( $name, $this->table_meta_cache ) ) {
				$uncached[] = $name;
			}
		}

		if ( $uncached ) {
			$placeholders = implode( ',', array_fill( 0, count( $uncached ), '%s' ) );
			// MySQL 8/9 labels information_schema columns in uppercase (TABLE_NAME,
			// ENGINE) while MariaDB labels them in lowercase; the old property reads
			// silently matched only on MariaDB. Alias both columns so the result keys
			// are stable on either server.
			$sql  = "SELECT table_name AS name, engine AS storage_engine FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ({$placeholders})";
			$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, ...$uncached ) );
			foreach ( $uncached as $name ) {
				$this->table_meta_cache[ $name ] = null;
			}
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$name = (string) ( $row->name ?? '' );
				if ( '' !== $name && array_key_exists( $name, $this->table_meta_cache ) ) {
					$this->table_meta_cache[ $name ] = (string) ( $row->storage_engine ?? '' );
				}
			}
		}

		$out = array();
		foreach ( $names as $name ) {
			$engine = $this->table_meta_cache[ $name ] ?? null;
			if ( null !== $engine ) {
				$out[ $name ] = $engine;
			}
		}

		return $out;
	}

	/**
	 * One scalar from a table, tolerating a missing table.
	 *
	 * @param string $table Table key.
	 * @param string $sql   SQL with {table} and {prefix} placeholders.
	 * @return int
	 */
	private function scalar( string $table, string $sql ): int {
		$name = $this->schema->table( $table );
		if ( ! isset( $this->table_meta( array( $name ) )[ $name ] ) ) {
			return 0;
		}

		$sql = str_replace( array( '{table}', '{prefix}' ), array( $name, (string) $this->wpdb->prefix ), $sql );
		$has_campaigns = isset( $this->table_meta( array( $this->schema->table( 'campaigns' ) ) )[ $this->schema->table( 'campaigns' ) ] );
		if ( false !== strpos( $sql, 'campaigns' ) && ! $has_campaigns ) {
			return 0;
		}

		return (int) $this->wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table names come from Schema::table().
	}

	/**
	 * How many legacy zse_lottery_* tables are still present.
	 *
	 * @return int
	 */
	private function legacy_tables(): int {
		$pattern = (string) $this->wpdb->prefix . 'zse_lottery_%';

		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE %s',
				$pattern
			)
		);
	}

	/**
	 * Redis/object-cache availability, with a live ping when possible.
	 *
	 * @return array{value:string,tone:string,note:string}
	 */
	private function redis_state(): array {
		$connection = class_exists( Wp_Redis_Connection::class ) ? Wp_Redis_Connection::from_object_cache() : null;
		if ( ! $connection ) {
			return array(
				'value' => __( '未启用', 'sakura-imgopt' ),
				'note'  => __( '没有可用的 Redis 对象缓存：限流与并发租约按 fail-closed 处理，抽奖会被拒绝。', 'sakura-imgopt' ),
				'tone'  => 'bad',
			);
		}

		try {
			$pong = $connection->command( 'ping', array() );
			// Object Cache Pro answers PING with bool(true); a raw PhpRedis answers
			// "PONG". Both mean the connection works, so only a falsy answer fails.
			if ( false !== $pong && null !== $pong && '' !== $pong ) {
				return array(
					'value' => __( '连接正常', 'sakura-imgopt' ),
					'note'  => __( '六维限流、并发租约与熔断计数可用。', 'sakura-imgopt' ),
					'tone'  => 'ok',
				);
			}
		} catch ( \Throwable $exception ) {
			unset( $exception );
		}

		return array(
			'value' => __( '响应异常', 'sakura-imgopt' ),
			'note'  => __( '对象缓存对象存在，但 PING 没有返回：抽奖可能被限流层拒绝。', 'sakura-imgopt' ),
			'tone'  => 'warn',
		);
	}

	/**
	 * Format a Unix timestamp in site time.
	 *
	 * @param int $timestamp Timestamp.
	 * @return string
	 */
	private function datetime( int $timestamp ): string {
		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( 'Y-m-d H:i', $timestamp );
		}

		return gmdate( 'Y-m-d H:i', $timestamp );
	}
}
