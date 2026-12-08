# 抽奖迁移地基验收报告（2026-12-01）

验收对象：`src/Zibll/Lottery/`（54 文件 / 9911 行）、生命周期与 CLI、后台三页、迁移手册。
验收方式：独立重跑静态关 + demo 动态对抗 + 与旧插件 `zibll-site-enhance 2.66.1` 逐行语义对照；三份只读子审计（仓储 SQL、事务/算法、接入/安全）交叉复核。

## 结论

**初验结论：不通过（历史记录）。** 4 个 P0 与全部 P1 已在 beta-14 修复，复核证据见 `2026-12-01-lottery-foundation-fix-report.md`。 地基的随机数、权重选择、预算 SQL、Admission Lua、棋盘哈希、16 表 DDL、生命周期与改名演练本身是可靠的；但存在 **4 个 P0 阻断项** 与一组 P1 行为回退，其中三个会在正式切换当天直接造成「骰子不可用 / 实物无法发货 / RENAME 失败」。

初验期间代码修复：`Schema::maybe_install()` 改为「版本 + 16 表实存」双重确认（D1），并把开发版本升到 `1.31.4-beta-13`。其余缺陷只登记、未修复。

生产站 `www.example.com`：本次验收未写入任何文件；检查时间窗内唯一变化是 WordPress 自动更新在 13:22 写入的 `wp-content/debug.log`（日志，非代码），插件/主题/上传文件 0 改动。

## P0（上线前必须修）

### P0-1 改名后骰子棋盘不可见，而迁移 verify 仍为绿

- 旧数据：`wp_zse_lottery_boards.board_key='main'`（旧 `class-zse-lottery-board.php:36`）；demo 实测旧表 `1 | 1 | main`，12 个格子。
- 新代码：`Board_Service::BOARD_KEY='dice'`（`Services/Board_Service.php:31`），仓储默认 `dice`（`Repositories/Board.php:75`），结算按 `dice` 读取（`Settlement_Service.php:366`）。
- 后果：RENAME 不改行内容，迁移后新代码查不到 `main` 棋盘 → 骰子抽奖报「骰子棋盘尚未配置」；后台棋盘空白。`Migration_Service::verify()` 只检查 `board_tiles > 0`（`Migration_Service.php:169`），仍然通过，形成假绿。
- 修复建议：新代码沿用 `main`（回滚也兼容），或迁移里显式 `UPDATE board_key`，并把 verify 改成校验 `board_key` 与格子索引/哈希。

### P0-2 实物领取信息只写不读，且与旧密文不兼容

- 全仓库 `Claims_Service::decrypt()` 无调用点；`Records_Service::detail()` 只返回 request/events/rng（`Records_Service.php:156-181`），后台永远看不到姓名/手机/地址。
- 新密文：JSON 信封 `{v,iv,tag,data}` + key `hash('sha256', wp_salt('auth').'|sakura_lottery_claim')`；旧密文：裸 base64(`iv12+tag16+cipher`) + key `hash('sha256', wp_salt('secure_auth').wp_salt('nonce'))`（旧 `class-zse-lottery-frontend.php:597-623`）。
- 后果：实物奖 `pending_claim→claim_submitted` 后无法发货；迁移过来的旧 claims 即使接上读出口也解不开。
- 修复建议：`detail()` 解密并返回 claim（管理员权限）；`decrypt()` 兼容新旧两种格式与两把 key；解密失败显式标记。

### P0-3 切换手册按字面执行会制造 16 张空表，RENAME 必失败

- 手册要求插件停用后跑 `wp sakura-lottery preflight`（`runbook:8/42`），但 WP-CLI 不加载停用插件，命令不存在；为了跑 CLI 启用插件后，`Upgrade_Guard → Activation::run() → Lifecycle::activate() → Schema::maybe_install()` 会建出 16 张空表。
- 任何人打开一次 wp-admin 也会触发 `Module.php:50` 的 `admin_init` 懒建表；本次验收在清理后仅访问一次后台，`new_tables` 就从 0 变回 16，实测复现。
- 随后手册第 3 步 RENAME 因目标表已存在而失败；手册给出的处置是人工 DROP 16 张表（`runbook:46`），这是生产维护窗口里风险最高的动作。
- 修复建议：`Schema::maybe_install()` 在检测到旧 `zse_lottery_*` 仍存在且新表不存在时**跳过建表**（迁移未完成保护）；手册改成「先 RENAME，再启用插件」，preflight 用只读 SQL/脚本，禁止手工 DROP。

### P0-4 每日中奖上限未实现（后台仍暴露该设置）

- `Requests::count_wins_between()` 的 SQL 与旧一致（`Repositories/Requests.php:108-113`），但全仓 0 调用；`Settings` 默认 0、后台字段在 `Center_Payload.php:82`。
- 旧实现两处强制：入口预检（旧 `service.php:231-235`）与事务内（`:584-587`），超限返回 `daily_win_limit_reached`。
- demo 实测：`lottery_user_win_limit=1`，两个不同奖品连续中奖均 `ok`。
- 若生产该键为 0，可降为 P1；但代码/文档/后台三者不一致，发布前必须明确并在未实现时隐藏字段。

## P1（必须修，节选；完整清单见文末审计来源）

1. **三个玩法开关不生效**：`lottery_wheel/scratch/dice_enabled` 只在 Settings/后台出现，Draw 只校验玩法在 `GAMES` 内（`Draw_Service.php:124-131`）。实测关闭轮盘仍成功抽奖。旧 `game_enabled()` 在 `service.php:30/224`。
2. **快照丢 `allow_repeat`/`payload`**：旧快照写入两者（旧 `engine.php:1109-1110`），新 `Snapshot_Service` 未写（`:94-112`）。Picker 的 `empty($item['allow_repeat'])` 恒真 → 单人上限强制 1；Grant `$prize->payload` 为空 → 实物/虚拟 `config=[]`（实测）。
3. **结算失败不落终态，重放空奖品**：预算 0、库存耗尽实测请求停在 `admitted/processing`；旧 `fail_request()` 写 `failed_no_charge/failed`（旧 `service.php:517-528`）。重放返回 `{request,snapshot,settlement,replayed}`，无 `prize`；REST 回空奖品。
4. **无 1213/1205 重试、无熔断触发**：旧 3 次退避重试（旧 `service.php:260-300`）；新无重试。实测两人抢库存 1 出现 `Deadlock found ... INSERT INTO requests`，一路直接 `draw_failed: 无法登记抽奖请求`。
5. **补结算/重放用错快照**：旧对已存在请求用 `snapshot_by_id(existing->snapshot_id)`（旧 `service.php:241`）；新永远取 `current()`（`Draw_Service.php:153`），快照重发后会换概率表结算同一承诺。
6. **卡密交付缺密码与自定义列名**：旧 payload 含 `card/password/card_name/password_name`（旧 `engine.php:896-904`），新只有 `card_type/card/card_id`（`Settlement_Service.php:745-752`）；实测密码未返回。
7. **棋盘完整性/`max_laps` 失效**：新不校验 tiles 索引连续性/`snapshot_hash`/`tile_count`（`Settlement_Service.php:366-383`），不执行 `max_laps`；实测 2 格棋盘 `max_laps=1` 第二把仍成功且 `laps=2`。`Board::state()` 读失败吞错返回 0/0/0（`Repositories/Board.php:127-131`），可能清零付费进度。
8. **移除 InnoDB 事务能力守卫**：旧结算前校验资产/卡密/抽奖表必须 InnoDB（旧 `service.php:1159-1196`）；新无检查，MyISAM 下 ROLLBACK 不会撤销已写资产。
9. **记录页人工处理无状态机/无锁**：`MANUAL_TARGETS` 允许 `awarded/fulfilled/failed/manual_pending`（`Records_Service.php:38`），不校验源状态、无 `FOR UPDATE`/事务（`:197-223`）；`processing→fulfilled` 可直接改。
10. **虚拟奖被 worker 自动置 fulfilled**：旧保持 `manual_pending` 等人工（旧 `engine.php:1043-1067`，设计 §13.4 同）；新 `Grant_Service::process()` 直接 `fulfilled/delivered`（`:117-131`）。实测待人工从 1 变 0。
11. **`/lucky` 从不 flush rewrite**：`add_rewrite_rule` 在 `init`（`Module.php:58-60`），`flush_rewrite_rules` 全仓 0 命中；全新安装后 `/lucky` 可能 404（旧实现有版本守卫 flush）。
12. **维护态 fail-open**：`Schema::ERROR_OPTION` 写后无人读（`Schema.php:37/138`），Draw 只查总开关与时间窗（`Draw_Service.php:249-265`）；装表失败仍放行。
13. **`Prizes::active()` 语义丢失**：不过滤 0 库存、卡密不取 min、无 `image_url`（`Repositories/Prizes.php:68-80`）；当前无调用方，接前台奖池前必修。
14. **停用测试未接新 cron**：`DeactivationTest.php` 18 个钩子清单没有 `sakura_lottery_process_grants`；`Deactivation.php:63` 与 `Uninstaller.php:85` 已接，测试没有。
15. **卸载文案未提抽奖 16 表与中奖记录**：`Backup_Payload.php:282-286` 只说设置/密钥/图片；`Lifecycle::uninstall()` 开关一开会 DROP 16 表并删领取记录。

## P2（记录，不阻断）

- 预算 points 取整由旧「截断」改为「四舍五入」，负值不再归零（`Repositories/Budgets.php:177-183`）。
- 审计 `substr` 字节截断中文可能切坏 UTF-8（`Audit_Service.php:66`）。
- `Pools::campaign()` 非 active 也返回，写路径可写进归档活动（`Repositories/Pools.php:50-58`）。
- 骰子不写 `dice_value/board_position/board_laps/board_id`，`result_json` 无 `board_outcome/movement_path`（实测四列 NULL）。
- 公开概率把 0 库存档位计入（`Snapshot_Service.php:141-153`）。
- 快照 hash 含 `generated_at`，内容不变也新增快照（设计 D7 说已修，实际未修）。
- 旧快照 `payload` 是字符串；新 `item_card_config()` 只认数组/fulfillment_json（`Settlement_Service.php:645-659`），切换窗口卡密会失败。
- 死代码（`Snapshots::activate/max_version`、`Prizes::active` 等）；Schema 校验比旧少 3 项。
- 后台三个 payload 缺 `island/skeleton`；`PageContractTest` STRICT 列表重复 `lottery-pools/records`。
- `admin_init` 懒建表对任何登录用户开放（订阅者打 admin-ajax 也触发），且每次查 `information_schema`。
- IP 限流取 `REMOTE_ADDR` 原始值，CDN/反代后全站共桶。
- `bin/lottery-rename-drill.sh` 无库名守卫；`bin/lottery-baseline.php` 会真实抽奖。
- `import-options --apply` 无差异输出/备份。
- Admission 缺旧版 protection event 埋点；GCM 未把 request/user 作为 AAD。

## 通过项（本次实测）

| 项 | 结果 |
|---|---|
| 静态关（beta-13） | PHPUnit 1110 tests / 5219 assertions / 5 skipped，exit 0；PHPStan `[OK] No errors`；PHPCS 0 error / 0 warning；PHPCompat 0 |
| 16 表 DDL 对照 | 逐列 0 差异、索引 0 差异、引擎/字符集 0 差异（16 vs 16） |
| RNG | seed/commitment/roll 与旧实现逐行一致；固定向量测试通过 |
| 权重选择器 | 过滤/roll 区间/`eligible_hash`/错误分支与旧逐行一致 |
| 预算 SQL | reserve/spend/0=禁发/守卫条件与旧一致（仅 points 取整差异） |
| Admission Lua | 两段脚本与旧逐字节一致，key 布局/17 参数/默认限流一致；仅命名空间 tag 改新 |
| 棋盘哈希 | 规范化/JSON/hash 算法与旧等价，固定向量一致 |
| 生命周期 | activate 16 表/43 键/campaign/cron；deactivate 清 cron 留表；uninstall(keep)=16 表+43 键；uninstall(delete)=0；重装恢复 |
| 改名演练 | 16 表恢复；冲突测试 exit 1；正向 37ms/old=0/new=16；行/manifest diff 0；CHECK 0；悬空 0；反向 old=16/new=0；报告 `/tmp/lottery-rename-drill.md` |
| 三玩法 | wheel/scratch/dice 均真实结算（dice 另见 P1-7） |
| 三发奖路径 | 卡密 `card_ready`；实物 `pending_claim` + claim 解密姓名正确；虚拟 worker 成功（状态机见 P1-10） |
| 幂等 | 同 UUID 第二次 `replayed=true`，requests=1；三路并发同 UUID 仍 requests=1、daily_free=1 |
| 并发 | 同用户 5 个不同 UUID 全部 settled，requests=5，daily_free=5 |
| 库存竞争 | 库存 1 两人并发：1 成功、1 遇到死锁失败（见 P1-4）；库存归零 |
| 预算 0 | `draw_failed`，资产不变；请求停留 admitted（见 P1-3） |
| 活动闸门 | 关闭 `activity_disabled` 且不写请求；未来 `activity_not_started`；过去 `activity_ended` |
| 恢复扫描 | 10 条 admitted：scanned=10、settled=1、failed=9，扫后 admitted=0 |
| 后台三页 | 全新安装空态正常渲染；无 wpdb/Fatal；REST 保存返回「已保存。」且 option=2 |
| 生产 | 插件/主题/上传文件 0 改动；仅 WP 自动更新写 `debug.log`（非本次操作） |

## 未验证/不能写成通过

- Redis 真实限流/租约过期/熔断的并发压测未执行（仅单测与 Lua 静态比对）。
- 生产实际 `lottery_user_win_limit`/预算/玩法开关值未读取（生产只读）。
- demo 旧 `claims` 表为 0 行，旧密文兼容性为静态结论；未做旧行迁移解密实测。
- 未做 1440/390 双宽视觉复验；后台只在桌面宽度看过。
- 未在真实生产数据上跑 RENAME（只在独立 drill 库的 89 行副本上跑过）。

## 建议修复顺序

1. P0-1 棋盘键（改回 `main` 或迁移显式改键 + verify 校验）。
2. P0-2 claim 读出口 + 新旧密文兼容。
3. P0-3 迁移保护：旧表存在时禁止懒建新表；重写 runbook（先 RENAME 后启用，禁止手工 DROP）。
4. P0-4 + P1-1/2/3/4/5：中奖上限、玩法开关、快照契约、失败终态/重试、按请求快照补结算。
5. P1-6/7/8/9/10：卡密密码、棋盘完整性与 max_laps、InnoDB 守卫、记录状态机、虚拟人工态。
6. P1-11~15 与 P2。

## 审计来源

- `sql-auditor`：9 仓储逐条对照，1 P0 / 7 P1 / 10 P2。
- `algo-auditor`：RNG/选择器/预算/结算/棋盘/Admission，1 P0 / 11 P1 / 15 P2。
- `security-auditor`：REST/权限/claims/生命周期/迁移，2 P0 / 6 P1 / 12 P2。
- 本报告中的关键结论均已用 demo 实测或源码行号复核；未直接采信子审计的严重级别。