<?php
/**
 * User-center "抽奖中心" tab.
 *
 * Server-rendered shell plus both first pages. The small script only adds behavior:
 * view switch, load-more REST pagination, copy buttons and the physical-prize
 * claim dialog.
 *
 * @package Sakura\ImageOptimizer
 *
 * @var array{stats:array<string,mixed>,views:array<string,array{html:string,pager:string,total:int,page:int,per_page:int,pages:int,from:int,to:int}>,filters:array<int,array{key:string,label:string,count:int}>,spotlight:array{count:int,pending:int,text:string},urls:array{lucky:string}} $data
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$stats      = isset( $data['stats'] ) && is_array( $data['stats'] ) ? $data['stats'] : array();
$views      = isset( $data['views'] ) && is_array( $data['views'] ) ? $data['views'] : array();
$filters    = isset( $data['filters'] ) && is_array( $data['filters'] ) ? $data['filters'] : array();
$spotlight  = isset( $data['spotlight'] ) && is_array( $data['spotlight'] ) ? $data['spotlight'] : array();
$center_url = isset( $data['urls'] ) && is_array( $data['urls'] ) ? $data['urls'] : array();

$all  = isset( $views['all'] ) && is_array( $views['all'] ) ? $views['all'] : array();
$wins = isset( $views['wins'] ) && is_array( $views['wins'] ) ? $views['wins'] : array();

$draws   = (int) ( $stats['draws'] ?? 0 );
$won     = (int) ( $stats['wins'] ?? 0 );
$pending = (int) ( $stats['pending'] ?? 0 );

$all_total  = (int) ( $all['total'] ?? 0 );
$wins_total = (int) ( $wins['total'] ?? 0 );
$all_html   = (string) ( $all['html'] ?? '' );
$wins_html  = (string) ( $wins['html'] ?? '' );
$all_pager  = (string) ( $all['pager'] ?? '' );
$wins_pager = (string) ( $wins['pager'] ?? '' );
$lucky_url  = (string) ( $center_url['lucky'] ?? home_url( '/lucky/' ) );
?>
<div class="sakura-lottery-center" id="sakura-lottery-center">
	<section class="slc-hero" aria-label="<?php esc_attr_e( '抽奖中心', 'sakura-imgopt' ); ?>">
		<div class="slc-hero__copy">
			<span class="slc-eyebrow"><?php esc_html_e( 'LUCKY CENTER', 'sakura-imgopt' ); ?></span>
			<h2 id="slc-title"><?php esc_html_e( '抽奖中心', 'sakura-imgopt' ); ?></h2>
			<p><?php esc_html_e( '每一次参与都有记录，每一份好运都在这里。', 'sakura-imgopt' ); ?></p>
			<a class="slc-cta" href="<?php echo esc_url( $lucky_url ); ?>">
				<span><?php esc_html_e( '去抽奖', 'sakura-imgopt' ); ?></span>
				<i class="fa fa-angle-right" aria-hidden="true"></i>
			</a>
		</div>
		<div class="slc-stats" role="list" aria-label="<?php esc_attr_e( '抽奖统计', 'sakura-imgopt' ); ?>">
			<div class="slc-stat" role="listitem">
				<span class="slc-stat__label"><?php esc_html_e( '累计参与', 'sakura-imgopt' ); ?></span>
				<span class="slc-stat__value"><strong data-slc-stat="draws"><?php echo esc_html( number_format_i18n( $draws ) ); ?></strong><small><?php esc_html_e( '次', 'sakura-imgopt' ); ?></small></span>
			</div>
			<div class="slc-stat" role="listitem">
				<span class="slc-stat__label"><?php esc_html_e( '累计中奖', 'sakura-imgopt' ); ?></span>
				<span class="slc-stat__value"><strong data-slc-stat="wins"><?php echo esc_html( number_format_i18n( $won ) ); ?></strong><small><?php esc_html_e( '次', 'sakura-imgopt' ); ?></small></span>
			</div>
			<div class="slc-stat<?php echo $pending > 0 ? ' is-highlight' : ''; ?>" role="listitem">
				<span class="slc-stat__label"><?php esc_html_e( '待领取', 'sakura-imgopt' ); ?></span>
				<span class="slc-stat__value"><strong data-slc-stat="pending"><?php echo esc_html( number_format_i18n( $pending ) ); ?></strong><small><?php esc_html_e( '件', 'sakura-imgopt' ); ?></small></span>
			</div>
		</div>
		<i class="fa fa-gift slc-hero__deco" aria-hidden="true"></i>
		<button type="button" class="slc-refresh" data-slc-refresh aria-label="<?php esc_attr_e( '刷新抽奖数据', 'sakura-imgopt' ); ?>" title="<?php esc_attr_e( '刷新', 'sakura-imgopt' ); ?>">
			<i class="fa fa-refresh" aria-hidden="true"></i>
		</button>
	</section>

	<?php if ( (int) ( $spotlight['count'] ?? 0 ) > 0 ) : ?>
		<button type="button" class="slc-spotlight" data-slc-jump="high" aria-label="<?php esc_attr_e( '查看我的高价值奖品', 'sakura-imgopt' ); ?>">
			<span class="slc-spotlight__icon" aria-hidden="true"><i class="fa fa-gift"></i></span>
			<span class="slc-spotlight__copy">
				<strong><?php esc_html_e( '我的高价值奖品', 'sakura-imgopt' ); ?></strong>
				<small><?php echo esc_html( (string) ( $spotlight['text'] ?? '' ) ); ?></small>
			</span>
			<span class="slc-spotlight__meta">
				<b><?php echo esc_html( number_format_i18n( (int) ( $spotlight['count'] ?? 0 ) ) ); ?></b><small><?php esc_html_e( '件', 'sakura-imgopt' ); ?></small>
				<?php if ( (int) ( $spotlight['pending'] ?? 0 ) > 0 ) : ?>
					<em class="slc-spotlight__badge"><?php echo esc_html( sprintf( /* translators: %s: number of prizes waiting for claim. */ __( '待领取 %s 件', 'sakura-imgopt' ), number_format_i18n( (int) $spotlight['pending'] ) ) ); ?></em>
				<?php endif; ?>
			</span>
			<span class="slc-spotlight__go"><?php esc_html_e( '查看奖品', 'sakura-imgopt' ); ?><i class="fa fa-angle-right" aria-hidden="true"></i></span>
		</button>
	<?php endif; ?>

	<section class="slc-panel" aria-label="<?php esc_attr_e( '抽奖记录', 'sakura-imgopt' ); ?>">
		<header class="slc-panel__head">
			<div class="slc-tabs" role="tablist" aria-label="<?php esc_attr_e( '记录类型', 'sakura-imgopt' ); ?>">
				<button type="button" class="slc-tab is-active" id="slc-tab-all" role="tab" aria-selected="true" aria-controls="slc-panel-all" data-slc-tab="all">
					<span><?php esc_html_e( '全部记录', 'sakura-imgopt' ); ?></span>
					<em class="slc-tab__count" data-slc-count="all"><?php echo esc_html( number_format_i18n( $all_total ) ); ?></em>
				</button>
				<button type="button" class="slc-tab" id="slc-tab-wins" role="tab" aria-selected="false" aria-controls="slc-panel-wins" data-slc-tab="wins">
					<span><?php esc_html_e( '中奖记录', 'sakura-imgopt' ); ?></span>
					<em class="slc-tab__count" data-slc-count="wins"><?php echo esc_html( number_format_i18n( $wins_total ) ); ?></em>
				</button>
			</div>
			<span class="slc-panel__hint"><?php esc_html_e( '按时间倒序排列', 'sakura-imgopt' ); ?></span>
		</header>

		<div class="slc-view is-active" id="slc-panel-all" role="tabpanel" aria-labelledby="slc-tab-all" data-slc-panel="all">
			<?php if ( $all_total < 1 ) : ?>
				<div class="slc-empty">
					<span class="slc-empty__art" aria-hidden="true"><i class="fa fa-ticket"></i></span>
					<strong><?php esc_html_e( '还没有抽奖记录', 'sakura-imgopt' ); ?></strong>
					<p><?php esc_html_e( '去幸运游乐场试试手气，第一份好运正在等你。', 'sakura-imgopt' ); ?></p>
					<a class="slc-cta is-soft" href="<?php echo esc_url( $lucky_url ); ?>"><?php esc_html_e( '去试试手气', 'sakura-imgopt' ); ?></a>
				</div>
			<?php else : ?>
				<div class="slc-list" data-slc-list="all"><?php echo $all_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped by Center::rows_html(). ?></div>
				<div class="slc-pager-slot" data-slc-pager-slot="all"><?php echo $all_pager; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped by Center::pager_html(). ?></div>
			<?php endif; ?>
		</div>

		<div class="slc-view" id="slc-panel-wins" role="tabpanel" aria-labelledby="slc-tab-wins" data-slc-panel="wins" hidden>
			<?php if ( $wins_total < 1 ) : ?>
				<div class="slc-empty">
					<span class="slc-empty__art is-gift" aria-hidden="true"><i class="fa fa-gift"></i></span>
					<strong><?php esc_html_e( '还没有中奖记录', 'sakura-imgopt' ); ?></strong>
					<p><?php esc_html_e( '再试一次，幸运也许就在下一次。', 'sakura-imgopt' ); ?></p>
					<a class="slc-cta is-soft" href="<?php echo esc_url( $lucky_url ); ?>"><?php esc_html_e( '去抽奖', 'sakura-imgopt' ); ?></a>
				</div>
			<?php else : ?>
				<?php if ( $filters ) : ?>
					<div class="slc-filter" role="group" aria-label="<?php esc_attr_e( '按奖品类型筛选', 'sakura-imgopt' ); ?>">
						<?php foreach ( $filters as $filter ) : ?>
							<button type="button" class="slc-filter__chip<?php echo 'all' === $filter['key'] ? ' is-active' : ''; ?>" data-slc-filter="<?php echo esc_attr( $filter['key'] ); ?>" aria-pressed="<?php echo 'all' === $filter['key'] ? 'true' : 'false'; ?>">
								<span><?php echo esc_html( $filter['label'] ); ?></span>
								<em><?php echo esc_html( number_format_i18n( $filter['count'] ) ); ?></em>
							</button>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<div class="slc-list" data-slc-list="wins"><?php echo $wins_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped by Center::rows_html(). ?></div>
				<div class="slc-pager-slot" data-slc-pager-slot="wins"><?php echo $wins_pager; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped by Center::pager_html(). ?></div>
			<?php endif; ?>
		</div>
	</section>

	<dialog class="slc-dialog" id="slc-claim-dialog" aria-labelledby="slc-claim-title">
		<form class="slc-claim-form" id="slc-claim-form">
			<div class="slc-dialog__head">
				<div>
					<span class="slc-eyebrow"><?php esc_html_e( 'CLAIM PRIZE', 'sakura-imgopt' ); ?></span>
					<h3 id="slc-claim-title"><?php esc_html_e( '填写领取信息', 'sakura-imgopt' ); ?></h3>
					<p class="slc-dialog__prize" data-slc-claim-prize></p>
				</div>
				<button type="button" class="slc-dialog__close" data-slc-dialog-close aria-label="<?php esc_attr_e( '关闭', 'sakura-imgopt' ); ?>"><i class="fa fa-times" aria-hidden="true"></i></button>
			</div>
			<input type="hidden" name="request_id" value="">
			<div class="slc-claim-group" data-slc-claim-physical>
				<label class="slc-field">
					<span><?php esc_html_e( '收件人', 'sakura-imgopt' ); ?></span>
					<input type="text" name="name" maxlength="50" autocomplete="name" placeholder="<?php esc_attr_e( '请填写收件人姓名', 'sakura-imgopt' ); ?>" required>
				</label>
				<label class="slc-field">
					<span><?php esc_html_e( '联系电话', 'sakura-imgopt' ); ?></span>
					<input type="tel" name="phone" maxlength="24" inputmode="tel" autocomplete="tel" placeholder="<?php esc_attr_e( '请填写手机号', 'sakura-imgopt' ); ?>" required>
				</label>
				<label class="slc-field">
					<span><?php esc_html_e( '详细收货地址', 'sakura-imgopt' ); ?></span>
					<textarea name="address" maxlength="255" rows="3" autocomplete="street-address" placeholder="<?php esc_attr_e( '省市区 + 街道门牌号', 'sakura-imgopt' ); ?>" required></textarea>
				</label>
			</div>
			<div class="slc-claim-group" data-slc-claim-virtual hidden>
				<label class="slc-field">
					<span><?php esc_html_e( '接收账号', 'sakura-imgopt' ); ?></span>
					<input type="text" name="account" maxlength="80" autocomplete="off" placeholder="<?php esc_attr_e( 'QQ / 邮箱 / 平台账号，用于发放虚拟奖品', 'sakura-imgopt' ); ?>">
				</label>
				<label class="slc-field">
					<span><?php esc_html_e( '补充说明（可选）', 'sakura-imgopt' ); ?></span>
					<textarea name="note" maxlength="200" rows="2" placeholder="<?php esc_attr_e( '例如：加好友时请备注用户名', 'sakura-imgopt' ); ?>"></textarea>
				</label>
			</div>
			<p class="slc-dialog__error" data-slc-claim-error role="alert" hidden></p>
			<div class="slc-dialog__actions">
				<button type="button" class="slc-button is-ghost" data-slc-dialog-close><?php esc_html_e( '取消', 'sakura-imgopt' ); ?></button>
				<button type="submit" class="slc-button is-primary" data-slc-claim-submit><?php esc_html_e( '提交领取信息', 'sakura-imgopt' ); ?></button>
			</div>
		</form>
	</dialog>

	<dialog class="slc-dialog slc-proof-dialog" id="slc-proof-dialog" aria-labelledby="slc-proof-title">
		<div class="slc-proof-view">
			<div class="slc-dialog__head">
				<div>
					<span class="slc-eyebrow"><?php esc_html_e( 'RECHARGE PROOF', 'sakura-imgopt' ); ?></span>
					<h3 id="slc-proof-title"><?php esc_html_e( '充值凭证', 'sakura-imgopt' ); ?></h3>
					<p class="slc-dialog__prize" data-slc-proof-prize></p>
				</div>
				<button type="button" class="slc-dialog__close" data-slc-dialog-close aria-label="<?php esc_attr_e( '关闭', 'sakura-imgopt' ); ?>"><i class="fa fa-times" aria-hidden="true"></i></button>
			</div>
			<div class="slc-proof-view__body">
				<img data-slc-proof-img alt="<?php esc_attr_e( '充值凭证', 'sakura-imgopt' ); ?>" loading="lazy">
			</div>
		</div>
	</dialog>

	<div class="slc-toast" data-slc-toast role="status" aria-live="polite" hidden></div>
</div>
