# 抽奖地基 P0/P1 修复验收报告（2026-12-01）

对应验收报告：`2026-12-01-lottery-foundation-acceptance.md`。本报告只记录本轮修复与复核证据。

版本：`1.31.4-beta-14`；范围：4 个 P0 + 全部 P1；P2 未动。生产站只读。

## 结论

**4 个 P0 与全部 P1 已修复，静态四关全绿，demo 全链路实测通过。** 仍保留 P2 清单与小范围未做故障注入的项（见文末）。

## P0 修复与证据

| P0 | 修复 | 实测 |
|---|---|---|
| 棋盘键不兼容 | `Board_Service::BOARD_KEY='main'`、仓储默认 `main`；结算校验格子数/索引/哈希；迁移 verify 新增 `board_key_main` | RENAME 后旧棋盘 `id=1/board_key=main/12 格` 直接可读；骰子 `OK:settled` |
| claims 无读出口/旧密文不兼容 | `Records_Service::detail()` 返回解密后的 `claim`；`Claims_Service::decrypt()` 先试新 JSON 信封+auth key，再试旧 base64+`secure_auth|nonce` key | 新提交 claim 详情返回 `王五`；旧格式密文返回 `旧格式`；AES-GCM 篡改返回错误 |
| 迁移空表陷阱 | `Schema::cutover_pending()`：旧 `zse_lottery_requests` 在、新表不全时 `install()/maybe_install()` 返回 false；Lifecycle 跳过建表/option/campaign/cron；runbook 改为「SQL 体检 → RENAME → 启用 → import」 | 旧 16/新 0 时：`pending=yes maybe=false new=0 option=none cron=no`；RENAME 后 `new=16 old=0`；rollback 后再次为 `pending=yes new=0 old=16` |
| 每日中奖上限 | Draw 入口预检 + Settlement 事务内二次校验；错误码 `daily_win_limit_reached` | `limit=1`：第一把 `OK:settled`，第二把 `ERR:daily_win_limit_reached` |

## P1 修复与证据

| P1 | 修复 | 实测 |
|---|---|---|
| 三玩法开关 | Draw 增加 `lottery_{game}_enabled` 闸门 | 关闭轮盘后 `ERR:game_disabled` |
| 快照丢 allow_repeat/payload | 快照条目恢复 `allow_repeat/payload/stock_total/image_url/conflict_policy`；旧 `payload` 字符串也能解析 | 新快照键含四项，`allow_repeat=1`；`per_user_limit=2` 连续中同一奖品两次均成功 |
| 失败终态/重放空奖品 | Settlement 失败后 `Requests::fail()` 置 `failed_no_charge/failed`；`format_result()` 重建完整奖品；`previously_failed` 明确返回 | 预算 0：`failed_no_charge/failed`；已结算重放返回完整 `prize`；失败请求重放返回 `previously_failed` |
| 无重试/熔断 | `Draw_Service::execute()` 3 次指数退避重试（1213/1205/1020/deadlock…），终态调用 `Admission_Service::record_database_failure()` | 代码级；未做 MySQL 死锁故障注入 |
| 补结算用错快照 | 已存在请求取 `snapshot_id` 对应快照；execute 用请求快照结算 | 代码级 |
| 卡密密码/自定义列名 | payload 增加 `password/card_name/password_name` | `FIX-CARD-1` / `FIX-PWD-1` / `会员卡` 全部返回 |
| 棋盘完整性/max_laps/读错误 | 校验 tile_count/索引连续/哈希；执行 `max_laps` 并封顶；空 state 用 `{}`；保存检查 update/delete 失败 | 2 格棋盘 `max_laps=1`：第一把 ok，第二把 `已完成最多 1 次轮回` |
| 移除 InnoDB 守卫 | Settlement 结算前查 information_schema，5 分钟 transient 缓存；非 InnoDB 返回 `maintenance` | 临时把 audit 改 MyISAM：`innodb_bad=maintenance`；改回 InnoDB 后恢复 |
| 记录页状态机/锁 | 增加源→目标白名单、事务+FOR UPDATE、支持 `award_status`/`tracking`；未知流转 409 | `processing→fulfilled` 返回 `record_transition_invalid` |
| 虚拟奖自动 fulfilled | worker 对 `award_virtual` 恢复旧语义：grant `delivered`、request `manual_pending/manual_pending`；失败重试/退避/attempt≥5 terminal | 实测 `manual_pending/manual_pending`，待人工计数=1 |
| `/lucky` 不 flush | `register_rewrite()` 按 `sakura_lottery_rewrite_version` 一次性 flush；Lifecycle 激活/maybe_install 也补 | rewrite list 命中 `^lucky/?$`，option=1 |
| 维护态 fail-open | Draw activity 读取 `Schema::ERROR_OPTION`，非空返回 `activity_maintenance` | 代码级 |
| `Prizes::active()` 语义 | 过滤 0 库存、卡密 min(plugin,theme)、补 image_url；按过滤后 limit | 单元测试通过 |
| 停用测试缺 cron | `DeactivationTest` 钩子清单加入 `sakura_lottery_process_grants` | 测试通过 |
| 卸载文案未提抽奖 | 明确写出 16 表与中奖/领取记录会被删除 | 文案已改 |
| 用户记录含 failed/processing | `recent_for_user` 过滤 `award_status NOT IN ('processing','failed')`，排序改 created_at,id | 插入 processing 行后列表 0 条 |
| 卡密库存语义 | 卡密桶 -1 视为 0；缺桶视为 0；effective=min(plugin,theme) | 卡密正库存发放成功；旧卡密码/名称保留 |

## 终态验证

- 静态四关：PHPUnit `1110 tests / 5220 assertions / 5 skipped`，exit 0，**0 warning**；PHPStan `[OK] No errors`；PHPCS 0 error/0 warning；PHPCompat 0。
- 迁移：`Sakura\\ImageOptimizer\\Zibll\\Lottery\\Lifecycle::maybe_install()` 在旧表在时 `pending=yes maybe=false`；RENAME 后 `new=16 old=0`；`wp sakura-lottery verify` → `Success: lottery cutover checks passed`；`preflight` campaign/snapshot/cron 正常。
- 回滚：反向 RENAME → 按备份 DROP/IMPORT，`manifest diff=0`；`new=0 old=16`；`zse_options` SHA-256 `70708b00…` 前后一致；测试账号 0；cron 0；新 option 无。
- 生产：`find ... ! -name debug.log` = 0；仅 WP 自动更新日志，无代码/插件/主题改动。

## 改动文件（核心）

`Schema.php`、`Lifecycle.php`、`Draw_Service.php`、`Settlement_Service.php`、`Repositories/{Requests,Board,Prizes}.php`、`Services/{Board_Service,Claims_Service,Records_Service,Grant_Service,Snapshot_Service,Migration_Service}.php`、`Context.php`、`Module.php`、`Support/Wp_Theme_Assets.php`、`Admin/Backup_Payload.php`、`tests/DeactivationTest.php`、`docs/plans/2026-12-01-lottery-cutover-runbook.md`、版本三处（beta-14）。

## 未做/保留

- 未做真实 MySQL 1213 死锁故障注入（重试与熔断为代码级）；未在生产数据上跑迁移。
- `Prizes::active()` 当前仍无调用方；接前台奖池前需补端到端 UI 验证。
- P2 清单（预算 points 取整差异、审计 mb_substr、Pools 非 active 回退、骰子专用列/结果字段、公开概率 0 库存、旧快照 payload 窗口、island/skeleton、admin_init 权限、IP 反代、drill 守卫、import 差异输出等）未在本轮处理。
- 未做 1440/390 双宽视觉复验；本轮未改 React。
