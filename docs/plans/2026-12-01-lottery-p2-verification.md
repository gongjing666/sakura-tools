# 抽奖地基剩余项验证报告（死锁 / P2 / 视觉）

日期：2026-12-01；版本：`1.31.4-beta-14`。对应修复报告：`2026-12-01-lottery-foundation-fix-report.md`。

## 结论

真实 MySQL 1213 死锁注入、熔断、列出的 P2、1440/390 视觉全部完成验证；能修的已修，未修的 P2 在文末逐条给出接受理由。四关静态绿，demo 已回滚，生产 0 代码改动。

## 1. 真实 1213 死锁与重试/熔断

注入方法（真实 InnoDB 死锁，不是 mock）：

- 会话 A：事务内插入 10 条 audit（增加 undo 权重）→ 对缺失的 `request_uuid` 做 `SELECT ... FOR UPDATE` 形成唯一索引 gap lock → 等 B 拿到 states 锁后，再锁同一用户的 `states.draw_lock`。
- 会话 B：走 `Draw_Service::execute()`；先锁用户 draw 锁（hook 标记已锁），再插入 requests，卡在 A 的 gap lock。
- A 持有的 gap 与 B 持有的 states 形成环，InnoDB 返回真实 `Deadlock found when trying to get lock; try restarting transaction`。

结果：

- B 被选为牺牲者：`INSERT INTO wp_sakura_lottery_requests` 报 1213。
- `sakura_lottery_draw_retry` 记录 `1:无法登记抽奖请求。`（第 1 次重试）。
- B 第二次尝试成功：`B=OK`；该 UUID 请求数 **1**、`admitted=0`、状态 `settled/awarded`（无重复发奖、无卡死）。
- A 侧同时记录到真实 1213（`A_err=Deadlock found...`），证明不是合成错误。

熔断：

- 清空 Redis 计数器后连续 `record_database_failure()` 5 次，返回 `1..5`；`admit()` 返回 `lottery_circuit_open`。
- 保护事件 hook 收到：`database_failure:count:{count:1..5}` 与 `limited:circuit_open:{retry_after_ms:30000}`。
- 清空 breaker 后 `admit()` 恢复 `ok`。

## 2. P2 逐项验证

| 项 | 修复/结论 | 实测证据 |
|---|---|---|
| 预算 points 取整 | `Budgets::decimal()` 改回旧口径：points 截断、负数/非法为 0.00 | `reserve(10.7)` → 计数行 `reserved=10.00` |
| 审计 mb_substr | 改 `mb_substr(...,0,255)`；空 context 写 `''` | 360 字中文 → `len=255`、UTF-8 完好、`context=''` |
| Pools 非 active 回退 | `campaign()` 只认 `status='active'` | 临时改 draft → `campaign()` 为 null；恢复 active 正常 |
| 骰子专用列/结果 | 写 `dice_value/board_position/board_laps/board_id`；结果补 `board_outcome/movement_path/board_events/board_laps_added/board_max_laps` | 实测列 `5/0/1/1`；结果键齐全 |
| 公开概率 0 库存 | 公开概率跳过 `effective_stock=0`；快照 hash 去掉 `generated_at`，内容相同复用 | 0 库存档位不出现在 public JSON；同内容连发 `5->5` |
| island/skeleton | 三个 payload 增 `island=>true` + `skeleton.cards` | 三页 raw HTML：`island=true`、`card--boot` 6/3/2 个 |
| admin_init 权限 | `admin_init` 改走 `maybe_install_admin()`，仅 `manage_options` | 删 option 后订阅者调用：option 仍无；管理员调用：option 恢复 |
| IP 反代 | 仅当 REMOTE_ADDR 为私网/回环时读第一个公网 XFF；支持 `sakura_lottery_client_ip` filter | 私网+伪造 XFF 与直连公网哈希相同；换真实转发 IP 哈希不同 |
| drill 守卫 | 拒绝 demo/nboke/prod 库名与非标识符 | `DRILL_DB=demo`：`drilling on production/demo database`，exit 2 |
| import 差异输出 | 返回 `changed_count/unchanged_count/changed{from,to}` | 预览：`changed=9 unchanged=34` |
| 设置区间/非法时间 | `dice_max_move_duration 1000-8000`、`compress_after 8-100`；非法日期保留旧值 | 50 → 1000；`not-a-date` 后旧结束时间保持不变 |
| baseline 脚本 | 仅 demo.example.com + `LOTTERY_BASELINE_ALLOW=1` + 旧类存在才运行 | 未设置：exit 2 |
| 前台主题 gate | `/lucky` 在非子比主题返回 404 | 代码级（demo 为子比） |
| 页面契约重复 | 移除 `lottery-pools/records` 重复项，注释改 eighteen | 测试通过 |

## 3. 1440 / 390 视觉

三页 × 两宽度截图（fullPage）：

- 桌面 1440：`fixtures/2026-12-01-lottery-visual/lottery-center-1440.png`、`lottery-pools-1440.png`、`lottery-records-1440.png`
- 移动 390：`fixtures/2026-12-01-lottery-visual/lottery-center-390.png`、`lottery-pools-390.png`、`lottery-records-390.png`

检查结果：

- 1440：三页 `scrollWidth==innerWidth==1440`，无横向溢出。
- 390：三页 `scrollWidth==innerWidth==390`，无横向溢出；卡片数 6/3/2。
- console：3 条日志、0 error、0 warning。
- 保存：改「每日免费次数」→ 105 被后端钳到 100（上限 100），改 99 后保存成功、刷新仍 99；提示「已保存。」。
- 弹窗：三页 `dialog,[role=dialog]` 均为 0，本轮 UI 无弹窗组件；因此“开/关弹窗”无对象可测，未发现弹窗回归。

## 4. 静态与终态

- PHPUnit：1110 tests / 5220 assertions / 5 skipped，exit 0，**0 warning**。
- PHPStan：`[OK] No errors`；PHPCS：0 error/0 warning；PHPCompat：0。
- demo：`new=0 old=16`、option 无、cron 无、测试账号 0；`zse_options` SHA-256 `70708b00…` 与备份一致；管理员 hash 已还原。
- 生产：插件/主题/上传文件 0 改动（仅 WP 自动更新 debug.log）。

## 5. 保留/接受理由（未改）

- 快照要求 wheel/scratch 双池非空：新架构允许单玩法/骰子专场，runbook 的 verify 接受任一池；强行恢复旧限制会阻断单玩法站点，接受。
- GCM AAD 未绑定 request/user：旧实现也没有；改 AAD 会使已写入的新 claims 全部解不开，迁移期风险大于收益，接受并记录。
- 卡密类型白名单/`_shipped_` 前缀过滤：当前 SQL 按精确 source 匹配，已发卡不会回流；类型白名单会限制主题自定义卡型，接受。
- 资金台账 order_num 大小写/操作前缀：仅影响按 `ZSE-` 对账的旧脚本，已记录；不影响账变正确性。
- RNG 证明不带候选证据/上下文未绑 admission_hash：证明仍可独立复算 roll 与 commitment；候选证据属可观测性增强，留 P2。
- `Requests::update` 0 行视为成功：与旧实现一致，保留。
- Settings 交叉规则 end<start 仍清空 end（非法格式已保留旧值）：与现有测试/设计旧行为一致，留 P2。
- Redis 硬依赖、`lease_ttl` 固定 5000（旧默认同值）、GCM AAD、Schema 额外校验、死代码、Events 清洗、骰子登记预解析、coupon 语义：均为记录项，未阻塞本轮。
