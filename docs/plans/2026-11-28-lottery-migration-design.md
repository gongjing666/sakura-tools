# 抽奖中心迁移设计：从 zibll-site-enhance 到樱花工具箱「子比增强」

> 状态：设计定稿，待实现（本轮不改代码）
> 日期：2026-11-28
> 来源：/path/to/wordpress/wp-content/plugins/zibll-site-enhance（v2.66.1，DB schema 2.4.1）
> 目标：sakura-tools（基线 1.30.1，PHP 8.2+，WordPress 6.4+）
> 已定决策：全量迁入；16 张表改名为 sakura_lottery_*；**新增独立模块「子比抽奖中心」（3 个页签）**，不是挂在「子比增强」下；配置用新 option、不迁旧值。
>
> 2026-12-01 地基校正：本文件原为静态扫描结论，实测差异见 [地基事实清单](2026-12-01-lottery-foundation-facts.md) §6（24 条）。本次已按实测修正：D3 预算默认值、D9/D11 模块级 gate、D13 模块口径、D14 入口钩子、D15 退休表、D16 后台 REST、D18 版本串、D19 卸载语义、D20 Activation 测试、D21 island 检查。

## 0. 摘要

这次迁移不是把 2.4 万行代码整目录复制，而是把抽奖中心拆成三层：

1. **内核语义原样搬，结构按 02 重建**：16 张表、抽奖事务、行锁、幂等键、概率快照、预算/库存、发奖 worker、棋盘与 RNG 证明保持原有语义；类改为实例化 + 构造注入，`Engine` 拆成 Snapshot/Prize/Budget/Rng/Grant/Audit/Disclosure 服务。
2. **后台重写**：原 CSF 左侧导航里的 8 个分区，重构为独立「子比抽奖中心」模块下的 3 个 React 页签，与「子比增强」并列，走樱花工具箱的页面契约（payload 六键 + REST 写操作）。
3. **前台 PHP 壳 + React 岛**：页面模板 slug、用户中心钩子、draw/claim 语义保持；主抽奖页由 React 岛接管，数据统一 REST，不保留 PHP 业务模板回退；用户中心在 P3 仍 PHP，最终收敛为一个「抽奖中心」页签（PHP 首屏 + 小脚本），并修掉预览模式与 nonce 失效两个安全/可用性问题。

上线采用「停旧插件 → 备份 → 表改名 → 重录配置 → 发快照 → 开活动」的维护窗口；旧 zse_options 原样保留，回滚时反向改名并重启旧插件即可。

### 0.1 关键数字

| 项 | 数量 | 说明 |
|---|---|---|
| 源模块 PHP | 约 9.8k 行 | 不含 2.4k 行后台 JS 与 1.3k 行前台 JS |
| 数据表 | 16 张活表 + 2 张已退休表 | 全部 InnoDB，无外键，逻辑引用 |
| 设置字段 | 43 个 | 13 活动 + 20 动画 + 10 风控/预算/文案 |
| 后台分区 | 8 个 | 3 设置 + 5 业务，原为 CSF 左侧导航 |
| 新增页签 | 3 个 | 抽奖中心 / 奖池与棋盘 / 发放记录 |
| 后台新增路由 | 3 条 | 契约测试从 15 条变 18 条 |
| 新增页面 id | 3 个 | lottery-center / lottery-pools / lottery-records |
| 前台 React bundle | 1 个 | assets/frontend/lottery.js；独立于 admin-app.js；目标 ≤80KB gzip |
| 前台 REST | 5 条 | page/config/records/draw/claim |
| cron | 1 个 | 发奖 worker，每小时；本次补停用/卸载清理 |
| 硬依赖 | 5 类 | zibll 主题、4 个 zibpay 函数、InnoDB、Object Cache Pro、卡密表 |

## 1. 背景、目标与边界

### 1.1 现状

抽奖中心是 zibll-site-enhance 的一个模块，前台是「幸运游乐场」页面模板 + 用户中心（旧插件两个 tab，新实现收敛为一个），后台挂在插件 CSF 设置页的「抽奖中心」顶层条目下，包含 8 个子分区：

- 设置：活动与参与规则（13 字段）、玩法动画设置（20 字段）、安全风控与资产预算（10 字段）。
- 业务：独立奖池（轮盘/刮刮乐）、中奖记录、审计日志、骰子棋盘、经济自检。

业务页原本是「先输出 loader div，再用 admin-ajax 取一整段 HTML 替换 innerHTML」；写操作走 admin_post/wp_ajax，奖池保存带 SHA-256 乐观锁。前台 draw/claim 已经是 JSON 接口，但用 admin-ajax 传统 nonce。

这套逻辑已经过多次线上验证，尤其是：整笔事务回滚、22 处 SELECT ... FOR UPDATE、11 个唯一键幂等、按天预算计数器、不可变概率快照、请求事件台账、RNG 事后复算。迁移的第一原则是**不重新发明这些机制**。

### 1.2 目标

1. 抽奖中心成为樱花工具箱的独立模块「子比抽奖中心」，与「子比增强」并列；后台与主抽奖页都由 React 岛渲染，写操作只走 REST。
2. 历史数据零丢失：请求、领取、审计、预算、发奖队列、快照、棋盘全部保留，自增 ID 不变。
3. 前台行为等价：同一个页面模板、同一组用户中心入口、同三种玩法、同样的费用/限流/预算/发奖语义。
4. 运维可接手：健康卡、经济自检、WP-CLI 迁移/校验命令、切换与回滚检查单齐全。
5. 内核可维护：服务/仓储/适配器按 02 实例化，能注入假时钟/随机/Redis/主题适配，能单测；不再靠静态入口。

### 1.3 非目标

- 不重写抽奖算法、权重模型、经济参数、事务顺序、锁序和 RNG 语义。
- 不把 Admission 的 Redis Lua 换成 MySQL 令牌桶；不把发奖 worker 换成 Action Scheduler。
- 不做无主题的资产降级（积分/余额仍只走 zibpay_*）。
- 不做历史数据归档/清理（只记录增长风险，留到后续版本）。
- 不改前台视觉风格；主抽奖页 DOM 由 React 重绘、动画外观保持一致；CSS 类名按 02 改为 sakura-lottery-*（P3 一次性替换旧 .zse-*）；用户中心在 P3 仍 PHP，最终也不引入 React bundle。
- 不实现 fallback_item_id / conflict_policy 的冲突退款（原实现也未实现）。

### 1.4 已定决策

| 编号 | 决策 | 影响 |
|---|---|---|
| D1 | 全量迁入：后台 + 内核 + 前台 + 用户中心 + draw/claim | 旧插件抽奖模块在切换窗口停用，观察期后卸载 |
| D2 | 16 张表一次性 RENAME 为 sakura_lottery_* | 表结构、行数据、自增 ID 不动；旧插件卸载不再有删表风险 |
| D3 | 新增独立模块/子菜单「子比抽奖中心」，下 3 个页签：抽奖中心 / 奖池与棋盘 / 发放记录 | 原 CSF 左侧导航改为独立模块，属有意的产品改造 |
| D4 | 配置写入新 option，不迁旧值 | 上线后按清单重录；默认活动关闭、预算 0，切站不会自动发奖 |
| D5 | 只修运维/安全缺陷，不改业务算法 | 修正清单见 §11；算法/经济/事务/RNG 原样继承 |
| D6 | 主抽奖页改 React 岛（P3）；CSS 类名改 sakura-lottery-*；所有前台数据交互走 REST；用户中心不引入 React bundle | 主页面组件化；用户中心避开主题 tab DOM 风险 |
| D7 | 卸载默认保留抽奖数据，只有删除数据开关才删 | 抽奖记录/领取信息属用户数据，不能默认丢 |
| D8 | 新增 wp sakura-lottery 运维命令 | 迁移、校验、经济自检、播种、发快照、跑发奖队列 |
| D9 | 内核不设 legacy freeze，P1 直接按 02 实例化/构造注入/拆分 Engine；P4 前完成 | P1 约 24–54 人日（预期 39）；P2/P3 直接依赖新服务 |
| D10 | 主抽奖页只保留 React 岛一条渲染路径；PHP 只做主页面壳/骨架；用户中心仍 PHP（独立 tab，不参与主页面渲染或回退）；回退=整包回滚旧插件 | 避免主页面双维护；React 失败态只提示，不切 PHP |
| D11 | 抽奖模块使用模块级 zibll gate，3 个 tab 共用；不重复挂 tab gate（需先给 Registry 增加模块级 gate，见 §3.1） | 主题切换时整块锁定，避免漏 gate |

### 1.5 术语

| 术语 | 含义 |
|---|---|
| 活动 / campaign | campaigns 表里 campaign_key=main 的一行；status 只认 active |
| 奖池 / pool | wheel、scratch 各一条 purpose=main 的池；dice 不走池，走棋盘 |
| 池内条目 / pool_item | 权重、单人上限、库存桶绑定；保存时带 baseline 乐观锁 |
| 快照 / snapshot | probability_snapshots 的不可变概率版本；抽取与结算的唯一概率来源 |
| 请求 / request | 一次抽奖的 requests 行；request_uuid 是幂等键 |
| 发奖凭证 / grant | grants 表的发件箱行；worker 推进状态，不发邮件 |
| 预算计数器 / budget | 按天 + 资产的硬预算；0 表示禁止发放，不是无限 |
| 准入 / admission | Redis Lua 五维限流 + 并发租约；依赖 Object Cache Pro |

## 2. 现状盘点（迁移输入）

### 2.1 源码结构

| 文件 | 行数 | 职责 |
|---|---:|---|
| inc/modules/class-zse-lottery.php | 185 | 模块入口：建表、迁移、播种、排程 |
| inc/modules/lottery/class-zse-lottery-db.php | 744 | 16 张表名、建表、审计、查询助手 |
| class-zse-lottery-service.php | 1694 | 抽奖事务、扣费/发奖、骰子结算 |
| class-zse-lottery-engine.php | 1198 | 快照、RNG、预算、发奖队列 |
| class-zse-lottery-board.php | 805 | 棋盘、效果链、仿真、哈希 |
| class-zse-lottery-admission.php | 315 | Redis 限流与并发租约 |
| class-zse-lottery-defaults.php | 1048 | 默认奖池播种、经济自检 |
| class-zse-lottery-migration.php | 743 | 历史一次性迁移 |
| class-zse-lottery-admin.php | 2401 | 后台 HTML/写接口/列表分页 |
| class-zse-lottery-frontend.php | 684 | 模板、用户中心、draw/claim |
| template-lottery.php | 451 | 前台首屏 HTML 与展示函数 |
| assets/js/lottery.js | 1333 | 前台动画与 draw/claim |
| assets/js/lottery-admin.js | 1171 | 后台奖池/棋盘编辑器 |
| inc/options-lottery.php | 830 | 43 字段 CSF 定义与清洗 |

- 入口类**没有** `register_hooks`：`class-zse-lottery.php:185` 直接调用 `ZSE_Lottery::init()`，include 即挂钩。迁移时按 02 的模块契约重写，不能照搬这个结构。

### 2.2 数据表

16 张活表，全部 InnoDB、无外键、逻辑引用：

| 表（旧名，前缀省略） | 用途 | 关键唯一键 |
|---|---|---|
| zse_lottery_requests | 抽奖请求总账（业务事实主表） | request_uuid |
| zse_lottery_daily | 每人每天每玩法计数 | user_day_game |
| zse_lottery_claims | 实物领取信息（AES-256-GCM 密文） | request_id |
| zse_lottery_audit | 运维审计流水 | 无（普通索引） |
| zse_lottery_states | 用户态：dice 位置 / draw_lock 行锁 | user_game |
| zse_lottery_campaigns | 活动（campaign_key=main） | campaign_key |
| zse_lottery_prize_catalog | 奖品目录（可跨池复用） | prize_key |
| zse_lottery_pools | 玩法奖池 | campaign_pool |
| zse_lottery_inventory_buckets | 库存桶（库存唯一权威） | campaign_inventory |
| zse_lottery_pool_items | 池内条目（权重/上限/绑定） | pool_item_key |
| zse_lottery_probability_snapshots | 不可变概率快照 | campaign_version、snapshot_hash |
| zse_lottery_budget_counters | 按天+资产的预算计数器 | campaign_period_asset |
| zse_lottery_grants | 发奖凭据/发件箱 | idempotency_key |
| zse_lottery_request_events | 请求事件流（含资产台账） | request_sequence |
| zse_lottery_boards | 当前棋盘 | campaign_board |
| zse_lottery_board_tiles | 棋盘格 | board_tile |

已退休的两张：zse_lottery_prizes（旧共享奖品表）与 zse_lottery_pity_counters（保底计数表）。旧插件会在迁移成功/退休流程中**主动 DROP**（migration.php:400、class-zse-lottery.php:171-172），因此跑过 2.66.1 的站点上它们通常已不存在；迁移前置检查按「可能不存在」写。

### 2.3 配置

43 个设置字段全部存在一个 option `zse_options` 数组里，键名以 lottery_ 开头；另有约 20 个独立 option 记录 schema 版本、迁移状态、错误时间戳。

版本/状态 option 的关键值：

- zse_lottery_db_version = 2.4.1（schema 版本）
- zse_lottery_schema_error（非空即前台 maintenance）
- zse_lottery_phase1b_migration_version = 1.1.0
- zse_lottery_board_hash_version = 2.0.0
- zse_lottery_user_center_routes_version = 1.0.0
- zse_lottery_snapshot_error（快照发布失败时间戳）

本次只把**设置**迁到新 option；版本/状态 option 由 Legacy_Migration 读一次并写入新命名，不重跑已验证的退休逻辑。

### 2.4 后台信息架构（旧）

| 序 | 分区 | 类型 | 内容 |
|---|---|---|---|
| 1 | 活动与参与规则 | 设置 | 13 字段：开关、时间、免费次数、费用、中奖上限、重复 |
| 2 | 玩法动画设置 | 设置 | 20 字段：转盘/刮卡/骰子时长、样式、回退 |
| 3 | 安全风控与资产预算 | 设置 | 10 字段：6 限流 + 2 预算 + 公告/规则 |
| 4 | 独立奖池 | 业务 | wheel/scratch 两池，表体由 JS 渲染，底部 CSF 保存 |
| 5 | 中奖记录 | 业务 | 筛选/统计/分页/详情/人工处理 |
| 6 | 审计日志 | 业务 | 筛选/统计/分页/上下文 |
| 7 | 骰子棋盘 | 业务 | 画布 + 检查器 + 外观/动效 |
| 8 | 经济自检 | 业务 | 期望产出、返还率、棋盘落点分布 |

- 后台**没有任何 REST 路由**：全部写操作走 `admin_post_*` / `wp_ajax_*`（admin.php:26-36）。§7 的 REST 是新建接口，不是把旧接口搬到 REST。

### 2.5 前台

- 页面模板 slug：zse-lottery-center.php，页面编辑器里显示为「幸运游乐场（抽奖中心）」；template_include 优先级 99 换成 template-lottery.php。
- 用户中心（旧插件）：filter user_ctnter_main_tabs_array（注意主题原文拼写 ctnter），加「抽奖记录」「我的奖品」两个 tab；两条 rewrite ^user/(lottery_records|lottery_prizes)。新实现的单页签方案见 §9.8。
- draw/claim：admin-ajax JSON；draw 入参 nonce/game/request_uuid，claim 入参 request_id/name/phone/address；未登录 401 JSON。
- 前台 JS 实际不依赖 jQuery（外层包裹但 0 处 $()），用原生 fetch/Canvas/WAAPI；CSS 约 25KB，74 个 .zse-* 选择器，硬编码浅色，无暗色模式。
- 迁移后主抽奖页改 React 岛（见 §9）；用户中心仍 PHP，最终收敛为一个页签。

### 2.6 生命周期与 cron

- 激活：DB::install → 棋盘哈希迁移 → schedule_worker → 播种 → flush rewrite。
- 升级：DB::maybe_upgrade 只挂 admin_init 优先级 2；前台不建表，但版本不一致会让活动状态变 maintenance。
- 停用：没有清抽奖 cron（实际缺陷）。
- 卸载：旧 uninstall 清了 22 个表名（含历史/退休表）和大部分 option，但漏了 7 个抽奖 option 与 cron。
- cron：zse_lottery_process_grants，hourly，首次 60 秒后；worker 只推进 grants 状态机，不发邮件/webhook。

### 2.7 硬依赖

| 依赖 | 缺失后果 | 迁移处理 |
|---|---|---|
| zibll 主题 | 抽奖模块整体不加载（非 fatal） | 三个页签 gate 用 License::is_zibll_theme()；前台钩子也只在主题存在时注册 |
| zibpay_get_user_points / balance / update_user_points / update_user_balance | 每次抽奖 assets_unavailable | Theme_Assets 薄包装，行为不变；健康卡逐项检查 |
| wp_usermeta 与抽奖表必须 InnoDB | 拒绝结算 | 健康卡检查；引擎检查缓存 5 分钟 |
| Object Cache Pro 的 $wp_object_cache->connection() | 所有抽奖 admission_unavailable（fail closed） | 保留依赖；健康卡红字；不降级（本轮明确不做） |
| {prefix}zibpay_card_password | 卡密奖自动退出（不 fatal） | 保留；卡密库存选择器照旧 |

### 2.8 已验证的核心机制（必须保留）

1. **整笔事务**：登记与结算分两个事务；结算内按 states(draw_lock) → requests → daily → inventory → budget 的锁序。
2. **幂等**：request_uuid 唯一键 + requests 行 FOR UPDATE 二次校验 + grants.idempotency_key + 卡密 _shipped_ 标记 + request_events(request_id,event_seq)。
3. **快照**：发布后不可变；抽取与结算只认 current_snapshot_id；公开概率由快照重算。
4. **预算**：reserve_budget 条件 UPDATE 原子预占，spend_budget 核销；0 表示禁发。
5. **RNG**：HMAC-SHA256 + 拒绝采样 + 承诺先落库、结算复核；提供事后复算/不可抵赖，不提供对掌握 salt 者的不可预测。
6. **棋盘**：几何决定命中率，simulate_payout 20 万次回放；效果类型 start/empty/reward_points/reward_balance/move/teleport。

### 2.9 已核实缺陷（迁移时逐条决定）

| # | 缺陷 | 影响 | 本次处理 |
|---|---|---|---|
| 1 | 停用/卸载不清 zse_lottery_process_grants | 孤儿 cron | 修：新钩子进 Deactivation/Uninstaller |
| 2 | 卸载漏 7 个抽奖 option | 残留 | 修：新 option 全进清理清单 |
| 3 | 预览模式服务端不校验 | 管理员手工 POST 会真扣费 | 修：draw 服务端拒绝预览 |
| 4 | 快照 hash 含 published_at，去重失效 | 每次保存新增一行，表膨胀 | 修：hash 只算内容，内容不变复用 |
| 5 | 每次抽奖查 information_schema | 固定额外开销 | 修：缓存 5 分钟，迁移后失效 |
| 6 | nonce 写死在页面 HTML | 全页缓存会把过期 nonce 发给新访客 | 修：新增 GET /config 刷新 nonce |
| 7 | 重复提交生成新 UUID | 响应丢失重试会二次抽奖 | 修：同一次请求复用 UUID，失败重试一次 |
| 8 | 棋盘拖拽只绑 mousedown | 触屏不可用 | 修：改 Pointer Events |
| 9 | 模板底部 7 个函数无 function_exists 守卫 | 重复 include 会 fatal | 修：移入类方法/加守卫 |
| 10 | fallback_item_id/conflict_policy 死字段、pity 列保留 | 结构冗余 | 不修：不改 schema，文档标注 |

## 3. 目标架构

### 3.1 信息架构

新增独立模块「子比抽奖中心」，与「子比增强」并列；子比增强保持 1 个页签。

| module | tab | 页面 id | 标题 | 内容 | 卡片 |
|---|---|---|---|---|---|
| zibll | performance | zibll-performance | 性能优化 | 现有授权缓存页，不动 | 2 |
| lottery | environment | lottery-environment | 环境自检 | 依赖检查（表/Redis/主题/cron/入口）、版本标识、四类修复 | 3 |
| lottery | rules | lottery-rules | 活动与规则 | 运行状态、活动与参与、风控与预算、玩法动画、公告文案 | 5 |
| lottery | pools | lottery-pools | 独立奖池 | 轮盘池、刮刮乐池 | 2 |
| lottery | board | lottery-board | 骰子棋盘 | 棋盘编辑与仿真 | 1 |
| lottery | records | lottery-records | 中奖与审计 | 中奖记录、审计日志 | 2 |
| lottery | economics | lottery-economics | 经济自检 | 三玩法期望与返还率、棋盘落点分布 | 2 |

模块配置：

- `lottery` 模块：label「子比抽奖中心」，slug `sakura-tools-lottery`，caps `manage_options`，菜单顺序在 `zibll` 后；不新增第二个顶级菜单。
- 模块级 gate：`when` = `License::is_zibll_theme()`，note 同 performance，code `zibll`；6 个页签不重复写。
- **前置改造（2026-12-01 决定）**：1.31.4 的 `Registry::tab_gate()` 只读 tab 级 gate，没有模块级 gate。开工前先给 Registry 加模块级 `gate` 支持：模块 gate 对全部 tab 生效；tab gate 可在其上再叠加（两者都通过才 enabled）；note/code 取失败的那一层；返回值仍是 5 键（enabled/note/code/caps/capable）。
- REST 命名空间仍保留 `/zibll/lottery`，与菜单归属解耦；不因为换菜单再改 API。

布局（12 列）：
环境自检：env-checks(1,1,7，跨两行)；env-versions(1,8,5) + env-repair(2,8,5)（右列上下排列）。
活动与规则：rules-status(1,1,12)；rules-campaign(2,1,6) + rules-risk(2,7,6)；rules-animation(3,1,12)；rules-copy(4,1,12)。
独立奖池：pool-wheel(1,1,12)、pool-scratch(2,1,12)。
骰子棋盘：board(1,1,12)。
中奖与审计：records(1,1,12)、audit(2,1,12)。
经济自检：econ-games(1,1,12)、econ-dice(2,1,12)。

**实施状态（2026-12-01）**：本节的独立模块已落地。`Registry` 新增 `lottery` 模块（label「子比抽奖中心」、slug `sakura-tools-lottery`、菜单在 `zibll` 后、模块级 gate 复用主题判定）；`zibll` 恢复为只有 `performance`。

**2026-12-01 第二轮（后台 UI 改版）**：按开发者要求把三个页签重整为六个——三块设置合并为「活动与规则」、记录与审计合并为「中奖与审计」、骰子棋盘从奖池页独立、新增排首位的「环境自检」、经济自检独立成页。路由总数 18 → 21。新增 `Admin/Environment_Service`（13 项检查 + 建表/补设置/排 cron/刷重写四类修复）、`Services/Economics_Report_Service`（10 分钟缓存、20 万次棋盘仿真）与 `/zibll/lottery/health`、`/repair`、`/economics`、`/economics/refresh` 四条后台 REST。

纠错记录：实现过程中曾短暂把抽奖页挂在 `zibll` 模块下（`zibll-lottery`），与本节要求不符；该路由与页面文件已删除，按独立模块重建。

已完成地基：`Schema`(16 表)、`Settings`(43 键)、`Rng_Service`、9 个仓储、`Board_Simulator`/`Economics_Service`、`Draw_Service` + `Settlement_Service`、`Admission_Service`、`Theme_Assets`、`Module`（REST `/zibll/lottery` 抽奖端点、`/lucky`）与三页只读后台。

M1–M5 已于 2026-12-01 全部在 demo 验证完成：三页写操作、骰子棋盘结算、卡密/实物/虚拟发放与领取、worker、admitted 恢复扫描、Activation/Deactivation/Uninstaller 与发奖 cron、16 表改名与 43 键重录及回滚。切换与回滚手册见 `docs/plans/2026-12-01-lottery-cutover-runbook.md`；后台 `health`/`economics` 已接线。本条是 2026-12-01 的进度快照：前台 REST 与用户中心页签随后已接线，用户中心在 beta-152 收敛为一个「抽奖中心」页签。


### 3.2 目录与类布局

```
src/Zibll/
  Lottery_Payload.php            页面 1 六键 payload（02 §6.2：子比 payload 放 src/Zibll/）
  Lottery_Pools_Payload.php      页面 2
  Lottery_Records_Payload.php    页面 3
  Lottery/
    Context.php                  组合根：按固定顺序 new 仓储/服务，构造只赋值
    Module.php                   无条件装配：cron、前台钩子、CLI、REST
    Admin_Module.php             后台 renderer + enqueue（is_admin 装配）
    Settings.php                 单 option 仓储：get/save/sanitize
    Schema.php                   16 张表网关：table()/install()/maybe_upgrade()
    Legacy_Migration.php         旧表改名、旧 option 映射、校验/回滚
    Health.php                   依赖/表引擎/快照/worker 诊断
    Theme_Assets.php             zibpay_*/卡密薄适配；唯一接触主题函数
    Frontend.php                 模板、用户中心、前台入队
    CLI.php                      wp sakura-lottery 命令
    Support/
      Clock.php                  接口：now(): string
      System_Clock.php           默认实现（gmdate，UTC）
      Random.php                 接口：bytes(int): string
      System_Random.php          默认实现（random_bytes）
      Transaction.php            接口：begin/commit/rollback
      Wp_Transaction.php         基于 $wpdb 的实现
      Admission_Store.php        接口：Redis Lua/租约
      Object_Cache_Store.php     OCP connection() 实现
    Repositories/
      Requests.php               requests/request_events/claims + 用户缓存
      Prizes.php                 prizes/库存桶
      Snapshots.php              probability_snapshots/items
      Budgets.php                campaigns/budget_counters
      Grants.php                 grants
      Board.php                  dice_state
      Audit.php                  audit
    Services/
      Activity_Service.php       game_enabled/activity_status/cost/usage
      Draw_Service.php           抽奖事务/扣费/发奖/骰子结算
      Snapshot_Service.php       发布/读取快照、内容 hash
      Prize_Service.php          pick_prize/库存/卡密分配
      Rng_Service.php            HMAC 承诺/复算
      Budget_Service.php         reserve/spend
      Grant_Service.php          enqueue/process（worker 调它）
      Board_Service.php          棋盘状态/移动/效果/落库
      Board_Simulator.php        纯几何/仿真/hash
      Admission_Service.php      Redis 五维限流/租约
      Defaults_Service.php       默认池/棋盘/播种
      Economics_Service.php      期望值/返还率/经济自检
      Audit_Service.php          audit/event
      Disclosure_Service.php     public_disclosure
    Rest/
      Lottery_Routes.php         /settings /health /economics
      Pools_Routes.php           /pools/{game} /board
      Records_Routes.php         /records /audit /grants
      Frontend_Routes.php        /page /config /records /draw /claim
      Lottery_Controller.php
      Pools_Controller.php
      Records_Controller.php
      Frontend_Controller.php
```

视图与资源：

```
includes/views/lottery-center-island.php
includes/views/lottery-pools-island.php
includes/views/lottery-records-island.php
includes/views/lottery-page.php                前台模板（原 template-lottery.php）
assets/frontend/src/lottery/index.jsx          前台 React 源（不属于 assets/ui/src）
assets/frontend/src/lottery/...                前台组件/画布/传输
assets/frontend/lottery.js                     前台构建产物（提交）
assets/frontend/lottery.css                    前台样式（类名 sakura-lottery-*）
includes/views/lottery-center-tab.php         用户中心页签（PHP 首屏）
assets/frontend/lottery-center.css            用户中心页签样式
assets/frontend/lottery-center.js             用户中心页签分页/复制/领取脚本（手写，不经 esbuild）
assets/ui/src/lottery/app.jsx                  后台页面 1
assets/ui/src/lottery-pools/app.jsx            后台页面 2
assets/ui/src/lottery-records/app.jsx          后台页面 3
assets/ui/pages/lottery-center.css
assets/ui/pages/lottery-pools.css
assets/ui/pages/lottery-records.css
```

### 3.3 模块装配

- `Plugin::build_modules()` 先 `$context = Lottery\Context::create( $wpdb )`；`Context` 是组合根/工厂，按固定顺序 new 出 Support → Repositories → Services；服务自身构造函数只赋值，不做 IO、不挂钩子。
- 无条件段：`new Lottery\Module( $context )`；`new Lottery\Rest\Lottery_Routes( $context )` / `Pools_Routes` / `Records_Routes` / `Frontend_Routes`。原因：前台钩子、cron、REST 不是 admin 页面，挂进 is_admin 会 404 或前台失效。
- `Registry::modules()` 新增 `lottery` 模块，菜单顺序在 `zibll` 后；模块级 gate 由改造后的 `tab_gate()` 合并（见 §3.1 前置改造），3 个 tab 不重复写；不新增第二个顶级菜单。
- is_admin 段：`new Lottery\Admin_Module( $context )`，并注册 3 个 renderer；必须早于 `Admin\Menu`。
- `Module` 只做装配与钩子：cron、前台模板/用户中心、CLI；业务在 `Services`。cron 回调只调注入的 `Grant_Service` 的 `process()`，不写业务。
- `Admin_Module` 只做 renderer/enqueue；payload 由 `Lottery_*_Payload` 建，数据从 `Context` 的服务取。
- `Rest\*_Controller` 构造注入 `Context` 的服务；不 new 服务、不读 option。
- 服务、仓储、适配器全部实例化；构造只赋值、不做 IO、不挂钩子；失败返回 `WP_Error`，不抛异常穿透 WordPress。
- `Schema` 是表网关（`table()`/`install()`），不是服务；仓储注入它。表名不手拼。
- `Theme_Assets` 是唯一接触 `zibpay_*` 与卡密表的类；测试可换假实现。
- 内核没有静态入口；`ZSE_*` 不再被调用；`global $wpdb`、`get_option()`、`add_action()` 只允许出现在组合根/适配器边界。

### 3.4 页面 id 的五个身份

Route::page_id(module, tab) 拼出 {module}-{tab}；同一个 id 同时是：

1. ?t= 的值；
2. data-sakura-page；
3. assets/ui/pages/{page}.css 文件名；
4. admin-app/app.jsx 的 APPS 键；
5. App_Manifest::ROUTES 与 Layout::PAGES 的键。

三个新页面 id：lottery-center、lottery-pools、lottery-records。页面 id = `{module}-{tab}`：`lottery + center`、`lottery + pools`、`lottery + records`；zibll-performance 不变。页面 id 与布局 id 同名，不需要 Layout::layout_for_page 别名。

### 3.5 命名约定

| 对象 | 规则 | 例子 |
|---|---|---|
| 表 | {prefix}sakura_lottery_ + 原后缀 | wp_sakura_lottery_requests |
| option | sakura_imgopt_zibll_lottery（单个数组） | — |
| cron | sakura_imgopt_lottery_grant_tick | 每小时 |
| REST | sakura-tools/v1/zibll/lottery/... | 见 §7 |
| 能力 | 沿用 manage_options | 不新增 cap |
| 文案 | 后台全部 __() 进 strings；前台模板沿用中文 | — |

### 3.6 与现有子比增强的关系

- performance 页保持原样；抽奖模块的模块级 gate 与 performance 相同：when = License::is_zibll_theme()，note 提示切回子比主题；3 个 tab 共用，不重复挂。performance 现有的 tab 级 gate 在改造后迁到 `zibll` 模块级，页签不再单独写。
- 不把抽奖塞进 performance 页；一个页面只回答一个问题。
- 子比授权缓存与本功能无耦合；REST 命名空间共用 sakura-tools/v1，但路径分组到 zibll/lottery，避免与 performance 的 /zibll/performance 冲突。

### 3.7 命名与代码落位（02-新增功能.md 对照）

这一节按 B 重写：**外围和内核都按 02，不再有 legacy freeze。** 只有两处需要补进 02/04/10 的条款：前台独立 bundle、`sakura_lottery_` 表前缀。

#### 3.7.1 对照表

| 02 条款 | 要求 | 本设计落点 |
|---|---|---|
| §3 服务类 | `My_Service`、构造注入、失败返回 `WP_Error`、构造不做 IO | 13 个 `*_Service` + `Board_Simulator`、7 个仓储、4 个 Support 接口；全部构造注入 |
| §4 模块 | 实现 `Contracts\Module`；构造只存依赖；钩子走 `register_hooks` | `Lottery\Module`、`Admin_Module`、4 个 `Rest\*_Routes`；`Registry` 新增 `lottery` 模块；构造接收 `Context` |
| §6.2 payload | 子比相关的 payload 放 `src/Zibll/`，六键 + `island` + `skeleton` | `src/Zibll/Lottery_Payload.php`、`Lottery_Pools_Payload.php`、`Lottery_Records_Payload.php` |
| §6.2 React 源 | `assets/ui/src/{页面}/app.jsx` | 后台 `assets/ui/src/lottery/`、`lottery-pools/`、`lottery-records/` |
| §6.2 挂载视图 | `includes/views/{page}-island.php`，bootstrap 在挂载点之外 | `lottery-center-island.php` 等，id `sakura-lottery-center-bootstrap` |
| §6.2 入队 | `Assets::enqueue_page()`；后台唯一 `admin-app.js` | 后台不变；前台独立 bundle 见 3.7.3 |
| §7 option | `sakura_imgopt_` | `sakura_imgopt_zibll_lottery` |
| §7 cron | `sakura_imgopt_` | `sakura_imgopt_lottery_grant_tick` |
| §7 REST | `/wp-json/sakura-tools/v1/`，无条件装配 | `sakura-tools/v1/zibll/lottery/*`、`sakura-tools/v1/lottery/*` |
| §7 表名 | `{prefix}sio_sync_` / `sufm_` / `sio_s3_*` | `{prefix}sakura_lottery_*`；04 补一行 |
| §7 CSS | `sakura-` 或无前缀组件类 | `sakura-lottery-*`；P3 一次性替换旧 `.zse-*` |
| §7 JS 全局 | `SakuraAdmin` / `window.sakuraPage` | 前台 bundle 不暴露全局，自 mount |
| §9 测试 | 纯服务 `tests/XxxTest.php`；后台渲染 `tests/Admin/`；编排 `tests/Services/` | 见 3.7.4 |

#### 3.7.2 文件、类、命名空间

| 文件 | 类 | 命名空间 | 职责 |
|---|---|---|---|
| `src/Zibll/Lottery/Context.php` | `Context` | `Sakura\ImageOptimizer\Zibll\Lottery` | 组合根：按顺序 new 仓储/服务 |
| `src/Zibll/Lottery/Module.php` | `Module` | 同上 | 无条件装配；实现 `Module` |
| `src/Zibll/Lottery/Admin_Module.php` | `Admin_Module` | 同上 | 后台 renderer/enqueue；实现 `Module` |
| `src/Zibll/Lottery/Settings.php` | `Settings` | 同上 | 单 option 仓储/清洗 |
| `src/Zibll/Lottery/Schema.php` | `Schema` | 同上 | 表网关：`table()`/`install()`/升级检查 |
| `src/Zibll/Lottery/Legacy_Migration.php` | `Legacy_Migration` | 同上 | 旧表改名/映射/校验 |
| `src/Zibll/Lottery/Health.php` | `Health` | 同上 | 依赖/表引擎/快照/worker 诊断 |
| `src/Zibll/Lottery/Theme_Assets.php` | `Theme_Assets` | 同上 | zibpay/卡密薄适配 |
| `src/Zibll/Lottery/Frontend.php` | `Frontend` | 同上 | 模板/用户中心/前台入队 |
| `src/Zibll/Lottery/CLI.php` | `CLI` | 同上 | WP-CLI 命令 |
| `src/Zibll/Lottery/Support/*` | `Clock`、`Random`、`Transaction`、`Admission_Store` + 4 个实现 | `...\Zibll\Lottery\Support` | 可替换的时钟/随机/事务/Redis 契约 |
| `src/Zibll/Lottery/Repositories/*` | `Requests`、`Prizes`、`Snapshots`、`Budgets`、`Grants`、`Board`、`Audit` | `...\Zibll\Lottery\Repositories` | 唯一持有 SQL 的层 |
| `src/Zibll/Lottery/Services/*` | `Activity_Service`、`Draw_Service`、`Snapshot_Service`、`Prize_Service`、`Rng_Service`、`Budget_Service`、`Grant_Service`、`Board_Service`、`Board_Simulator`、`Admission_Service`、`Defaults_Service`、`Economics_Service`、`Audit_Service`、`Disclosure_Service` | `...\Zibll\Lottery\Services` | 业务；无 static、无全局 |
| `src/Zibll/Lottery/Rest/*` | `Lottery_Routes`、`Pools_Routes`、`Records_Routes`、`Frontend_Routes` + 4 个 Controller | `...\Zibll\Lottery\Rest` | 路由/参数/权限/响应 |
| `src/Zibll/Lottery_Payload.php` | `Lottery_Payload` | `Sakura\ImageOptimizer\Zibll` | 页面 1 六键 payload |
| `src/Zibll/Lottery_Pools_Payload.php` | `Lottery_Pools_Payload` | 同上 | 页面 2 |
| `src/Zibll/Lottery_Records_Payload.php` | `Lottery_Records_Payload` | 同上 | 页面 3 |

`Admin_Module` 与现有 `Sakura\ImageOptimizer\Zibll\Admin_Module` 短名相同、命名空间不同；`Plugin::build_modules()` 用 FQCN 或别名区分，禁止靠 `use` 后裸名猜。

#### 3.7.3 与 02 的两处补充

| # | 差异 | 处理 |
|---|---|---|
| 1 | 02 §6.2 说后台唯一产物是 `assets/ui/dist/admin-app.js`；前台 React 是第二个 bundle | 前台不是 wp-admin 页面，源放 `assets/frontend/src/lottery/`，产物 `assets/frontend/lottery.js`，不进入 `assets/ui/dist`；在 02 §6.2/10 静态资源手册补一句「前台 React 页可有独立 bundle，不占 admin-app.js」。 |
| 2 | 02 §7 的表前缀示例没有 `sakura_lottery_` | 以 `sakura_` 开头、PHPCS 白名单内；04 的表前缀清单一并补 `sakura_lottery_`。 |

原先的三处偏差已经消失，不再作为例外：

- payload 已放 `src/Zibll/` 根，不再建 `Admin/` 子目录；
- CSS 已改 `sakura-lottery-*`，符合 02 §7 的 `sakura-` 前缀；
- 内核已按 02 实例化/构造注入/拆分，不再有 `Kernel/` 冻结区。

#### 3.7.4 测试文件（02 §9）

| 逻辑 | 测试文件 | 目录 |
|---|---|---|
| Settings 默认值/清洗/交叉规则 | `LotterySettingsTest.php` | `tests/` |
| RNG 承诺/复算 | `LotteryRngTest.php` | `tests/` |
| 棋盘几何/仿真/hash | `LotteryBoardSimulatorTest.php` | `tests/` |
| 经济自检/默认奖池 | `LotteryDefaultsTest.php`、`LotteryEconomicsTest.php` | `tests/` |
| 抽奖事务（假 Clock/Random/Admission/Theme） | `LotteryDrawServiceTest.php` | `tests/Services/` |
| 快照/奖品/预算/发奖/准入 | `LotterySnapshotTest.php`、`LotteryPrizeTest.php`、`LotteryBudgetTest.php`、`LotteryGrantTest.php`、`LotteryAdmissionTest.php` | `tests/Services/` |
| 仓储 SQL（staging 库） | `LotteryRepositoriesTest.php` | `tests/Services/` |
| 三页 payload 六键/cards/placement/strings | `LotteryPayloadTest.php` | `tests/Admin/` |
| 18 条路由契约 | `PageContractTest.php`（扩展） | `tests/Admin/` |
| 激活建表/option/cron；停用清 cron；卸载清单 | `ActivationTest.php`（**新建**，仓库当前没有）/ `DeactivationTest.php` / `UninstallerTest.php`（扩展） | `tests/` |

`Draw_Service` 的资金流/并发不能靠 shim 验证，必须 staging 集成（§13.5）；单测用假 `Clock`/`Random`/`Admission_Store`/`Theme_Assets` 验证分支与错误码。

#### 3.7.5 需要同步的文档

| 文档 | 改动 |
|---|---|
| `02-新增功能.md` | §6.2 补前台 React bundle 例外；§7 表前缀补 `sakura_lottery_`；§9 测试目录补本模块 |
| `04-数据与存储.md` | 表前缀清单加 `sakura_lottery_`；option 清单加 `sakura_imgopt_zibll_lottery` |
| `10-静态资源手册.md` | 前台 bundle `assets/frontend/lottery.js`、CSS `sakura-lottery-*` |
| `12-React代码规范.md` / `14-后台页面契约.md` | 15 → 18 条路由；模块数 5 → 6；页面目录补 3 个 |
| `AGENTS.md` | 表数量、模块页签、产物清单（实现后按实际数更新） |

#### 3.7.6 结论

- 外围与内核全部按 02；没有 legacy freeze，也没有“内核例外”。
- 前台独立 bundle 与 `sakura_lottery_` 前缀是两条要写进 02/04/10 的新约定，不是豁免。
- P1 必须先完成内核 02 化，P2/P3 才能直接依赖新服务；P4 切换前 P1 必须全绿。

### 3.8 内核 02 化（P1）

B 方案不先 freeze 再拆，而是 P1 直接按 02 建服务。这样避免“先搬一遍、再拆一遍”的二次搬运；代价是 P1 变长，P2/P3 要等 P1 完成。

#### 3.8.1 旧类 → 新服务

| 旧类/方法 | 新落点 |
|---|---|
| `Service::game_enabled` / `activity_open` / `activity_status` / `cost` / `usage` / `usages` | `Activity_Service` |
| `Service::draw` / `is_unpayable_prize_row` / `display_prize_name` | `Draw_Service` |
| `Engine::publish_snapshot` / `current_snapshot` / `snapshot_by_id` | `Snapshot_Service` |
| `Engine::pick_prize` / `theme_card_stock_*` / `effective_stock_items` / `assign_card_stock` | `Prize_Service` |
| `Engine::reserve_budget` / `spend_budget` | `Budget_Service` |
| `Engine::proof_random_int` / `verify_rng_proof` | `Rng_Service` |
| `Engine::enqueue_grant` / `process_grants` | `Grant_Service` |
| `Engine::event` | `Audit_Service` |
| `Engine::public_disclosure` | `Disclosure_Service` |
| `Engine::init` / `schedule_worker` | `Module::register_hooks` + `Grant_Service` |
| `Board::resolve_board` / `current_board` / `normalize_position` / `move` / `resolve_effects` / `save_state` / `get_state` | `Board_Service` |
| `Board::simulate_payout` / `validate_tiles` / `snapshot_hash` | `Board_Simulator` |
| `Board::maybe_migrate_snapshot_hashes` | `Legacy_Migration` |
| `Admission::admit` / `release` / `record_database_failure` | `Admission_Service` |
| `Defaults::option_defaults` / `pool_definitions` / `board_tiles` / `apply_option_defaults` / `is_uninitialized` / `resolved_definitions` / `seed` | `Defaults_Service` |
| `Defaults::expected_value` / `board_expected_value` / `economic_report` | `Economics_Service` |
| `DB::tables` / `install` / `maybe_upgrade` / 两个 schema readiness 检查 | `Schema` |
| `DB::audit` | `Audit` + `Audit_Service` |
| `DB::get_active_prizes` | `Prizes` |
| `DB::get_dice_state` | `Board` |
| `DB::get_user_requests` / `invalidate_user_requests_cache` / `get_claim` | `Requests` |

#### 3.8.2 构造依赖（只注入，不 new）

| 类 | 构造注入 |
|---|---|
| `Context` | `\wpdb`；内部按顺序 new Support/Schema → Repositories → Services |
| 7 个 Repository | `\wpdb`、`Schema` |
| `Settings` / `Theme_Assets` | 无（option/主题函数边界） |
| `Schema` | `\wpdb` |
| `Audit_Service` | `Audit`、`Clock` |
| `Rng_Service` | `Random` |
| `Budget_Service` | `Budgets` |
| `Grant_Service` | `Grants`、`Theme_Assets`、`Clock` |
| `Defaults_Service` | `Settings`、`Budgets`、`Prizes`、`Snapshots`、`Board`、`Clock` |
| `Snapshot_Service` | `Snapshots`、`Budgets`、`Settings`、`Defaults_Service`、`Clock` |
| `Prize_Service` | `Prizes`、`Settings`、`Theme_Assets`、`Rng_Service`、`Clock` |
| `Board_Simulator` | 无（纯函数） |
| `Board_Service` | `Board`、`Settings`、`Board_Simulator`、`Prize_Service`、`Grant_Service`、`Audit_Service`、`Transaction`、`Clock` |
| `Admission_Service` | `Admission_Store`、`Settings`、`Clock` |
| `Activity_Service` | `Settings`、`Requests` |
| `Draw_Service` | `Settings`、`Activity_Service`、`Snapshot_Service`、`Prize_Service`、`Rng_Service`、`Budget_Service`、`Grant_Service`、`Admission_Service`、`Board_Service`、`Audit_Service`、`Transaction`、`Clock` |
| `Economics_Service` | `Defaults_Service` |
| `Disclosure_Service` | `Settings`、`Snapshots`、`Prizes` |
| `Health` | `Schema`、`Snapshot_Service`、`Grant_Service`、`Admission_Service`、`Settings` |
| `Legacy_Migration` | `Schema`、`Settings`、`Transaction`、`Clock` |
| `Frontend` | `Activity_Service`、`Draw_Service`、`Requests`、`Settings` |

#### 3.8.3 硬规则

- 服务/仓储/控制器里不出现 `global $wpdb`、`get_option()`、`add_action()`、`ZSE_*`、`Service::`/`Engine::` 静态调用。
- SQL 只在 `Repositories/`；服务只调仓储方法。
- `Draw_Service` 保持原事务顺序、锁序、RNG、预算、发奖语义；只改变依赖来源，不改算法。
- `Rng_Service`、`Board_Simulator`、`Economics_Service` 是纯函数，输入即输出，最先写单测。
- 失败返回 `WP_Error`；不把异常抛给 WordPress。构造函数只赋值，没有 IO、没有钩子。
- `Context` 是组合根，不是业务服务；唯一允许的静态入口是 `Context::create()`，它只做装配；服务/仓储的其他方法都不能静态调用。
- `Context` 是唯一允许 `new` 服务的地方；`Plugin` 只把 `\wpdb` 交给 `Context`。
- `Schema` 的 `table()` 是表名网关，不算业务服务；仓储注入它，表名不手拼。

#### 3.8.4 P1 顺序

1. **Characterization tests**：用旧实现录下抽奖/发奖/预算/棋盘的关键输出和错误码，改完逐条对比。
2. **Support + Schema**：`Clock`/`Random`/`Transaction`/`Admission_Store` 四个契约与默认实现；`Schema` 表网关。
3. **Repositories**：Requests/Prizes/Snapshots/Budgets/Grants/Board/Audit 七类，SQL 全部搬进来。
4. **纯服务**：`Rng_Service`、`Board_Simulator`、`Economics_Service`、`Defaults_Service`（纯部分）。
5. **有状态服务**：Audit/Budget/Grant/Snapshot/Prize/Board/Admission/Activity/Draw。
6. **接线**：`Context`、`Module`、`Admin_Module`、REST 控制器、`Frontend`、`CLI`；删掉所有静态入口。
7. **Staging**：只读查询 → 试抽免费/付费 → 发奖 worker → 退款/失败重试 → 对账；全绿才算 P1 出口。

#### 3.8.5 工作量（汇报口径）

| 工作包 | 最好 | 预期 | 最差 |
|---|---:|---:|---:|
| Characterization tests | 4 | 6 | 8 |
| Support + Schema | 2 | 3 | 4 |
| 7 个 Repository（SQL 搬迁） | 4 | 6 | 8 |
| 13 个 Service + Board_Simulator（Engine/Board/DB 拆分） | 5 | 7 | 10 |
| 调用点（Module/Admin/REST/Frontend/CLI） | 2 | 4 | 6 |
| Staging 集成（试抽/发奖/退款/并发/对账） | 4 | 7 | 10 |
| 缓冲 20% | 3 | 6 | 8 |
| **合计** | **24** | **39** | **54** |

- **预期约 39 人日，单人 5–8 周；置信度中低。** 最大未知是事务边界、Redis Lua、发奖重试和对账，不是打字量。
- 只做“服务实例化 + 构造注入”、不抽仓储，可压到 18–26 人日；但 SQL 仍在服务里，02 的单一职责不彻底，不建议当作 B 的完成态。
- 假设：1 名熟悉 WP/PHP 的开发者、staging 与历史库可用、不做新功能、不做 DB 迁移、不含评审时间。
- 汇报时按“范围 / 最好-预期-最差 / 置信度 / 依赖 / 风险 / 验收 / 决策点”七项讲，不要只报一个总数。

#### 3.8.6 P1 出口（P4 的门禁）

- 单元测试：纯服务、Settings 全绿；`Draw_Service` 的分支用假依赖覆盖；payload 契约在 P2 Gate（§13.2）。
- staging：免费/付费试抽、发奖 worker、预算拒绝、重复 UUID、nonce 过期、预览 403、对账全通过。
- 静态：`composer test/phpstan/lint:strict/lint:compat` 0 error；`grep` 不到服务里的 `global $wpdb`/`get_option`/`ZSE_*`。
- 人工：`wp sakura-lottery verify` 全绿；P4 切换检查单签字。

## 4. 数据迁移

### 4.1 表映射

新表名统一为 {prefix}sakura_lottery_ + 原后缀；表结构、索引名、自增 ID、行数据全部不动。

| 旧表（后缀） | 新表（后缀） | 用途 |
|---|---|---|
| zse_lottery_requests | sakura_lottery_requests | 请求总账 |
| zse_lottery_daily | sakura_lottery_daily | 每日次数 |
| zse_lottery_claims | sakura_lottery_claims | 实物领取 |
| zse_lottery_audit | sakura_lottery_audit | 审计 |
| zse_lottery_states | sakura_lottery_states | 用户态/行锁 |
| zse_lottery_campaigns | sakura_lottery_campaigns | 活动 |
| zse_lottery_prize_catalog | sakura_lottery_prize_catalog | 奖品目录 |
| zse_lottery_pools | sakura_lottery_pools | 奖池 |
| zse_lottery_inventory_buckets | sakura_lottery_inventory_buckets | 库存桶 |
| zse_lottery_pool_items | sakura_lottery_pool_items | 池内条目 |
| zse_lottery_probability_snapshots | sakura_lottery_probability_snapshots | 概率快照 |
| zse_lottery_budget_counters | sakura_lottery_budget_counters | 预算计数器 |
| zse_lottery_grants | sakura_lottery_grants | 发奖队列 |
| zse_lottery_request_events | sakura_lottery_request_events | 请求事件 |
| zse_lottery_boards | sakura_lottery_boards | 棋盘 |
| zse_lottery_board_tiles | sakura_lottery_board_tiles | 棋盘格 |

### 4.2 退休表

| 表 | 处理 |
|---|---|
| {prefix}zse_lottery_prizes | 不迁、不删；旧插件迁移成功后本应已 DROP，若仍存在则观察期后按旧卸载逻辑处理 |
| {prefix}zse_lottery_pity_counters | 同上 |

新插件不引用这两张表；Schema::install() 也不会创建它们。

### 4.3 迁移前置条件

1. 站点已备份：16 张表 + zse_options + 相关 20 个 version/error option；备份文件可恢复。
2. 旧插件 zibll-site-enhance 已**停用**（不是卸载）；否则它的 admin_init 会在改名后重新创建旧表。
3. 新表 {prefix}sakura_lottery_* 全部不存在；16 张旧表全部存在。
4. 数据库账号有 RENAME 权限；MySQL 8.0+ 或 MariaDB 10.6+（生产 MariaDB 12 满足）。
5. 新插件版本高于已安装版本，确保 Upgrade_Guard 会执行 Activation::run；beta 包验证前删掉或改小 sakura_imgopt_version。
6. 维护窗口内停止抽奖活动（旧插件 lottery_enabled=0），避免改名瞬间有在途请求。

### 4.4 迁移顺序

Activation::run() 的顺序必须是：

```
$ctx = Lottery\Context::create( $wpdb );
1. $ctx->migration()->maybe_run()             // 先改名，必须在建表之前
2. $ctx->schema()->maybe_install()            // 新表已存在则按版本跳过；缺失则补建
3. $ctx->defaults_service()->seed()           // 只有奖池为空才播种；有历史数据时是 no-op
4. $ctx->grant_service()->schedule()          // 每小时发奖 worker（回调 Grant_Service 的 process()）
5. add_option(Settings::OPTION, DEFAULTS)     // 只在新键不存在时写默认值
6. 写 sakura_imgopt_version（最后）
```

Legacy_Migration::maybe_run() 的内部顺序：

```
如果 sakura_lottery_schema_version 已存在：直接返回
如果 16 张旧表都不存在：全新安装，返回（交给 Schema::install）
如果任意新表已存在：写 migration_state=conflict，返回 WP_Error，后台红字提示人工处理
GET_LOCK('sakura_lottery_migrate', 30)
复查旧插件是否 active；active 则写 error 并返回
SHOW TABLES 确认 16 张旧表齐全；缺一张则写 error 并返回
一条 RENAME TABLE 改名 16 张
把 zse_lottery_db_version 复制到 sakura_lottery_schema_version
把旧迁移/错误标记汇总写入 sakura_lottery_legacy_state
RELEASE_LOCK
```

### 4.5 改名 SQL

```sql
RENAME TABLE
  `{prefix}zse_lottery_requests` TO `{prefix}sakura_lottery_requests`,
  `{prefix}zse_lottery_daily` TO `{prefix}sakura_lottery_daily`,
  `{prefix}zse_lottery_claims` TO `{prefix}sakura_lottery_claims`,
  `{prefix}zse_lottery_audit` TO `{prefix}sakura_lottery_audit`,
  `{prefix}zse_lottery_states` TO `{prefix}sakura_lottery_states`,
  `{prefix}zse_lottery_campaigns` TO `{prefix}sakura_lottery_campaigns`,
  `{prefix}zse_lottery_prize_catalog` TO `{prefix}sakura_lottery_prize_catalog`,
  `{prefix}zse_lottery_pools` TO `{prefix}sakura_lottery_pools`,
  `{prefix}zse_lottery_inventory_buckets` TO `{prefix}sakura_lottery_inventory_buckets`,
  `{prefix}zse_lottery_pool_items` TO `{prefix}sakura_lottery_pool_items`,
  `{prefix}zse_lottery_probability_snapshots` TO `{prefix}sakura_lottery_probability_snapshots`,
  `{prefix}zse_lottery_budget_counters` TO `{prefix}sakura_lottery_budget_counters`,
  `{prefix}zse_lottery_grants` TO `{prefix}sakura_lottery_grants`,
  `{prefix}zse_lottery_request_events` TO `{prefix}sakura_lottery_request_events`,
  `{prefix}zse_lottery_boards` TO `{prefix}sakura_lottery_boards`,
  `{prefix}zse_lottery_board_tiles` TO `{prefix}sakura_lottery_board_tiles`;
```

说明：MySQL 8 / MariaDB 10.6+ 的多表 RENAME 是原子 DDL；失败不会留下半套表。旧版本数据库若报错，Legacy_Migration 记录失败并停止，不做逐张改名（逐张会留下半套状态，回滚更难）。

### 4.6 版本与 option 映射

| 旧 option | 新位置 | 说明 |
|---|---|---|
| zse_lottery_db_version = 2.4.1 | sakura_lottery_schema_version | 新 Schema::VERSION 也是 2.4.1，跳过 dbDelta |
| zse_lottery_user_center_routes_version | sakura_lottery_rewrite_version | 新代码首次 flush 一次 |
| zse_lottery_page_template_version | sakura_lottery_page_template_version | 记录页面模板已接管 |
| zse_lottery_board_hash_version | sakura_lottery_board_hash_version | 棋盘哈希已迁移 |
| zse_lottery_phase1b_migration_version | sakura_lottery_legacy_state['phase1b'] | 只读记录，不重跑 |
| zse_lottery_pity_retired_version | sakura_lottery_legacy_state['pity'] | 只读记录 |
| zse_lottery_prize_tier_retired_version | sakura_lottery_legacy_state['tier'] | 只读记录 |
| zse_lottery_asset_meta_cleanup_version | sakura_lottery_legacy_state['asset_meta'] | 只读记录 |
| zse_lottery_proof_gap_annotated | sakura_lottery_legacy_state['proof_gap'] | 只读记录 |
| zse_lottery_defaults_version | sakura_lottery_legacy_state['defaults'] | 只读记录 |
| zse_lottery_schema_error / snapshot_error / *_retirement_error / board_hash_migration_error | sakura_lottery_legacy_state['errors'] | 健康卡展示历史错误；schema_error 不阻断新代码 |
| zse_options 里的 43 个 lottery_* 键 | **不迁** | 保留在旧 option，供回滚/人工核对；新 option 从默认值开始 |

### 4.7 迁移后校验

`wp sakura-lottery verify` 必须全部通过，才允许开活动：

| 校验 | 方法 | 通过标准 |
|---|---|---|
| 表齐全 | SHOW TABLES | 16 张新表存在；16 张旧活表不存在（退休表可残留） |
| 行数一致 | 迁移前 manifest vs 迁移后 COUNT(*) | 16 张表逐表相等 |
| 主键连续 | MAX(id) | 与迁移前一致；不要求连续 |
| 表引擎 | SHOW TABLE STATUS | 全部 InnoDB |
| 表健康 | CHECK TABLE | 全部 OK |
| 快照引用 | campaigns.current_snapshot_id → probability_snapshots.id | 0 悬空 |
| 请求引用 | requests.prize_catalog_id → prize_catalog.id | 0 悬空 |
| 棋盘 | board_snapshot_hash_schema_ready() | true |
| 预算 | 当日 budget_counters 行 | 可读，reserved/spent 非负 |
| 发奖队列 | grants 按 status 分组 | 数量与迁移前一致 |

悬空引用 SQL：

```sql
SELECT COUNT(*) AS dangling
FROM `{prefix}sakura_lottery_requests` r
LEFT JOIN `{prefix}sakura_lottery_prize_catalog` c ON c.id = r.prize_catalog_id
WHERE r.prize_catalog_id IS NOT NULL AND c.id IS NULL;
```

### 4.8 回滚

回滚窗口 = 观察期（建议 72 小时）；窗口内旧插件保持停用但不卸载，zse_options 原样保留。

```
1. 关闭新活动（Settings.lottery_enabled=0）
2. 停用樱花工具箱抽奖模块（或整插件）
3. 反向 RENAME 16 张表（sakura_lottery_* → zse_lottery_*）
4. 恢复旧插件启用
5. 旧插件读 zse_options，抽奖恢复；切换后新产生的记录也随反向改名回到旧表
6. 校验旧插件 activity_status=open，试抽一次
```

限制：如果旧插件已经被卸载（uninstall 已 DROP 旧表），无法原地回滚，只能从备份恢复。因此观察期结束前不要卸载旧插件。

### 4.9 数据增长

requests / request_events / audit 是增长最快的三张表（每次抽奖 1 行 requests + 2 到 3 行 events + 1 行 audit）。原插件没有归档/清理逻辑，本次不新增自动清理；健康卡显示三张表的行数与最早/最晚时间，运维手册给出按月导出/归档建议。自动归档留到后续版本。

## 5. 配置与设置

### 5.1 option 设计

- 新 option：sakura_imgopt_zibll_lottery，单个数组。
- **键名保持不变**（lottery_enabled、lottery_wheel_cost 等），只换容器；这样内核里 zse_get_option('lottery_x') 可以一一替换为 Settings::get('lottery_x')，减少搬运错误。
- 43 个键全部有默认值；读取用 typed getters（bool/int/float/string），不直接 get_option。
- 保存按卡片切片：POST /settings 带 card 与 fields，服务端只接受该卡的键，合并到当前数组后整体 sanitize；等价于 options.php 的 Card_Form 保护，但走 REST。
- 旧 option 不迁移、不删除；Settings 不读 zse_options。回滚时旧插件仍读旧值。

### 5.2 字段清单（43 个）

#### A. 活动与参与（card=campaign，13 个）

| 键 | 类型 | 默认 | 范围/选项 |
|---|---|---|---|
| lottery_enabled | switcher | 0 | 总开关；关闭后前台仍可访问，抽奖返回 disabled |
| lottery_wheel_enabled | switcher | 1 | 轮盘 |
| lottery_scratch_enabled | switcher | 1 | 刮刮乐 |
| lottery_dice_enabled | switcher | 1 | 骰子；必须有有效棋盘 |
| lottery_start_at | text | 空 | YYYY-MM-DD HH:MM，站点时区 |
| lottery_end_at | text | 空 | 必须晚于开始，否则保留旧值 |
| lottery_daily_free_times | number | 1 | 0-100，按自然日、按玩法 |
| lottery_cost_type | button_set | points | points/balance/none |
| lottery_wheel_cost | number | 10 | 0-1e8，step 0.01 |
| lottery_scratch_cost | number | 10 | 同上 |
| lottery_dice_cost | number | 10 | 同上 |
| lottery_user_win_limit | number | 0 | 0-100000，三玩法合并，0=不限 |
| lottery_allow_repeat | switcher | 1 | 0 时每个奖品隐式限 1 次 |

#### B. 玩法动画（card=animation，20 个）

| 键 | 类型 | 默认 | 范围/选项 |
|---|---|---|---|
| lottery_animation_enabled | switcher | 1 | — |
| lottery_respect_reduced_motion | switcher | 1 | — |
| lottery_show_skip_animation | switcher | 1 | — |
| lottery_blur_animation_behavior | button_set | speedup | continue/speedup/finish |
| lottery_animation_fallback_timeout | number | 1200 | 200-5000 ms |
| lottery_wheel_animation_style | select | classic | classic/fast_slow/bounce/simple/none |
| lottery_wheel_animation_duration | number | 4600 | 500-10000 ms |
| lottery_wheel_rotations | number | 7 | 3-12 |
| lottery_wheel_bounce | switcher | 0 | — |
| lottery_scratch_animation_style | select | manual_fade | manual/manual_fade/auto_horizontal/auto_center/none |
| lottery_scratch_animation_duration | number | 360 | 100-3000 ms |
| lottery_scratch_auto_reveal_time | number | 8000 | 0-60000 ms |
| lottery_scratch_reveal_percent | number | 60 | 10-90 |
| lottery_scratch_direct_reveal | switcher | 1 | — |
| lottery_dice_jump_style | select | light | light/bounce/fast/none |
| lottery_dice_roll_duration | number | 900 | 300-3000 ms |
| lottery_dice_step_duration | number | 260 | 80-800 ms |
| lottery_dice_min_step_duration | number | 90 | 80-800 ms，且 ≤ step_duration |
| lottery_dice_max_move_duration | number | 3500 | 1000-8000 ms |
| lottery_dice_compress_after | number | 20 | 8-100 |

#### C. 风控、预算与文案（card=risk / copy，10 个）

| 键 | 类型 | 默认 | 范围/说明 | card |
|---|---|---|---|---|
| lottery_limit_user_2s | number | 1 | 1-5 | risk |
| lottery_limit_user_minute | number | 30 | 1-300 | risk |
| lottery_limit_ip_minute | number | 120 | 1-3000 | risk |
| lottery_limit_campaign_second | number | 40 | 1-1000 | risk |
| lottery_limit_global_second | number | 60 | 1-2000 | risk |
| lottery_limit_concurrency | number | 20 | 1-500 | risk |
| lottery_budget_daily_points | number | **0** | 0-1e8；0=禁止积分奖，不是无限 | risk |
| lottery_budget_daily_balance | number | **0** | 0-1e8；0=禁止余额奖 | risk |
| lottery_notice | textarea | 空 | 前台顶部提示，sanitize_textarea_field | copy |
| lottery_rules | textarea | 空 | 规则，wp_kses_post，前台 wpautop | copy |

### 5.3 默认值与上线建议值

代码默认值以**安全**为先：活动关闭、两类预算 0（2026-12-01 已拍板）。

注意：旧插件 2.66.1 的实际代码默认值是 `lottery_budget_daily_points=20000`、`_balance=300`（options-lottery.php:768/780），迁移**不沿用**，新插件从 0 开始。因此改名完成后，即使有人误开总开关，积分/余额奖也会因预算 0 而 fail closed，不会发钱；上线重录时按旧站点实际值填，不要照抄代码默认。

上线建议值（按旧手册与当前生产配置重录）：

| 键 | 建议 |
|---|---|
| lottery_enabled | 先 0，验收通过后改 1 |
| lottery_wheel/scratch/dice_enabled | 按实际玩法开 |
| lottery_daily_free_times | 1 |
| lottery_cost_type | points |
| lottery_wheel/scratch/dice_cost | 10 |
| lottery_budget_daily_points | 20000 |
| lottery_budget_daily_balance | 300 |
| lottery_start_at / end_at | 按本期活动填写；留空表示不限 |
| lottery_notice / rules | 按旧文案重录 |
| 动画 20 项 | 可保持默认，或按旧值重录 |
| 6 个限流 | 默认值即可（1/30/120/40/60/20） |

### 5.4 清洗规则

Settings::sanitize($input) 必须保留旧 options-lottery.php:86-204 的规则：

1. 布尔归一 0/1；数字按表 5.2 的 min/max 钳制。
2. end_at <= start_at 时，保留旧起止时间，不写入非法区间。
3. 总开关打开但三个玩法全关 → 强制 lottery_enabled=0。
4. cost_type 白名单 points/balance/none；points 费用取整，balance 保留两位。
5. points/balance 类型的奖品金额必须 > 0（这是保存奖池时的校验，不在设置里）。
6. dice_min_step_duration ≤ dice_step_duration；两者按顺序 clamp。
7. notice 用 sanitize_textarea_field；rules 用 wp_kses_post。
8. 删除历史键 lottery_board_enabled（如果旧配置被误导入）。
9. 任何抽奖字段变化 → publish_snapshot()；失败不阻断设置保存，但响应 notice=warn 并记录 error。

### 5.5 保存与快照

```
POST /wp-json/sakura-tools/v1/zibll/lottery/settings
body: { card: 'campaign'|'risk'|'animation'|'copy', fields: {...} }
```

服务端：

1. 校验 card 与字段白名单；未知键忽略并记录。
2. 读取当前 option，合并 fields，调用 sanitize（基于完整数组，保证交叉规则生效）。
3. update_option。
4. $ctx->snapshot_service()->publish( get_current_user_id() )。
5. 返回 { sections: { [card]: { values, fields, status } }, head, notice }；如果快照失败，再带 snapshot_error。

首屏 payload 里每张可编辑卡带 fields/values；保存成功后前端用响应 values 同时覆盖 saved 与 draft，不重新拉整页。

### 5.6 上线重录清单

改名完成后、开活动之前：

1. 导出旧值：wp option get zse_options --format=json > /tmp/zse-options.json。
2. 按 A/B/C 三组把旧值抄进新页（旧值只作人工参考，不自动写库）。
3. 保存每张卡一次，确认快照版本 +1、无 snapshot_error。
4. 打开经济自检：返还率 < 100%，可流通期望 < 单次成本。
5. 设 lottery_enabled=1，前台试抽免费/付费各一次。
6. 检查 requests、request_events、audit、budget_counters 四张表有新行。

## 6. 后台页面契约

### 6.1 payload 六键

| 键 | 内容 | 产出 |
|---|---|---|
| page | id/module/tab/eyebrow/title/lede/status + island=true + skeleton | Payload 类 |
| head | UI\Page::head_data($page) | 统一页头 |
| chrome | Shell::header_data(module, tab) | 顶栏/页签 |
| cards | 有序列表，每项 id/title/description/kicker/placement/data 或 fields+values | Payload 类 |
| strings | 全部散文案（按钮、aria、提示、Prompt 四项） | Payload::strings() |
| rest | url/nonce/refresh + 具名端点 | Payload_Contract::rest_for() |

额外顶层键只允许 version/tab/alerts/notice/data/sections。

三页都必须带 island=true 与 skeleton（现有 4 条路由漏了，新页不重复这个坑）。skeleton.cards 的 id 顺序与 Layout 一致；UI\Page::boot_height() 为 11 个新卡补高度。

### 6.2 页面 1：lottery-center

| 卡片 | 内容 | 类型 |
|---|---|---|
| status | 活动状态、schema 版本、迁移状态、当前快照、worker 下次运行、依赖检查、表引擎、最近错误 | 只读 rows |
| economics | 三玩法成本/期望/返还率/可流通期望、判定、棋盘仿真摘要、重算按钮 | 只读 + 动作 |
| campaign | 13 个活动字段 | 表单，card=campaign |
| risk | 6 限流 + 2 预算；预算 0 红字提示 | 表单，card=risk |
| animation | 20 个动画字段，3 个 details 分组 | 表单，card=animation |
| copy | 公告、规则 | 表单，card=copy |

布局：status(1,1,6)、economics(1,7,6)、campaign(2,1,6)、risk(2,7,6)、animation(3,1,12)、copy(4,1,12)。

### 6.3 页面 2：lottery-pools

| 卡片 | 内容 |
|---|---|
| pool-wheel | 轮盘池概览、条目表、添加/编辑弹窗、保存草稿、baseline 冲突处理、主题卡密库存选择 |
| pool-scratch | 刮刮乐池，同上 |
| board | 总格数/最大圈数、12 格编辑、效果选择、外观（排列/主题/强调色/圆角）、动效、保存、重新测算 |

布局：三张 12 列整行。奖池表列：ID/名称/类型/金额/库存（插件/主题/有效）/权重·概率/单人上限/状态/操作。棋盘编辑用 Dialog 或右侧检查器，移动端单列。

### 6.4 页面 3：lottery-records

| 卡片 | 内容 |
|---|---|
| records | 5 个统计、时间/玩法/状态/奖品类型/用户/请求号/异常筛选、7 列表格、分页、详情、人工处理 |
| audit | 5 个统计、时间/事件/状态/用户/请求号/异常筛选、6 列表格、分页、上下文详情 |

布局：两张 12 列整行。详情与人工处理用共享 Dialog，不新写弹窗。

### 6.5 payload 形状示例

```php
array(
  'page' => array(
    'id' => 'lottery-center', 'module' => 'lottery', 'tab' => 'center',
    'eyebrow' => '子比抽奖中心 / 抽奖中心', 'title' => '抽奖中心',
    'island' => true,
    'skeleton' => array('kpis' => 0, 'cards' => array('status','economics','campaign','risk','animation','copy')),
  ),
  'head' => UI\Page::head_data($page),
  'chrome' => Shell::header_data('lottery', 'center'),
  'cards' => array(
    array('id' => 'status', 'title' => '运行状态', 'placement' => Layout::card('lottery-center', 'status'), 'rows' => array(...)),
    array('id' => 'campaign', 'title' => '活动与参与', 'placement' => array(2,1,6), 'fields' => array(...), 'values' => array(...)),
  ),
  'strings' => array('save' => __('保存', 'sakura-imgopt'), ..., 'close' => ..., 'dismiss' => ..., 'closeIcon' => ..., 'mascot' => ...),
  'rest' => Payload_Contract::rest_for(rest_url('sakura-tools/v1/zibll/lottery'), 'lottery-center'),
);
```

### 6.6 契约测试与必改点

| 文件 | 改动 | 漏了会怎样 |
|---|---|---|
| Registry.php | 新增 lottery 模块（3 tabs：center/pools/records）；模块级 gate 用 License::is_zibll_theme()（**先做 §3.1 前置改造**：tab_gate 支持模块 gate 合并）；菜单顺序在 zibll 后 | 菜单没有入口或主题切换不锁 |
| Plugin.php | 3 个 renderer；无条件装配 Lottery\Module 与 4 个 Rest\*_Routes | 页面打不开或 REST 404 |
| Lottery/Admin_Module.php | 新模块的 3 个 renderer + enqueue；用 Registry::on('lottery', …) 判页 | CSS/JS 不加载，永久骨架屏 |
| App_Manifest.php | ROUTES 加 3 条（module=lottery）；raw_payload 加 3 个 case | 壳内导航 404 |
| Layout.php | PAGES 加 3 个页面；页面 id 与布局 id 同名 | 卡片退化成默认宽度 |
| admin-app/app.jsx | 3 个 import + APPS 键 | 内容区空白 |
| PageContractTest.php | STRICT 加 3 条；assertCount(15) 改 18 | 测试红 |
| UI/Page.php boot_height | 补 11 个卡高度 | 骨架高度不准 |
| tests/Admin/AppManifestTest.php | 硬编码 15 条路由 + `assertCount(13)`（13 = 15 − 2 个 zibll gate 关闭） | 新路由不进 manifest，测试红 |
| tests/Admin/ShellMarkupTest.php + tests/fixtures/admin-shell.json | 快照 chrome.mods 内嵌 5 个模块 | `npm run fixture` 重生成，否则测试红 |
| tests/ViewManifestTest.php | 硬编码 15 个视图 | 新 island 未登记，测试红 |
| tests/TranslationCoverageTest.php | PHP 中文字面量必须全部 `__()` | 新模块译文覆盖失败 |
| tests/DeactivationTest.php | 维护第三份 18 个 cron 清单 | 新 cron 三处不同步 |
| docs/开发规则 02 | 前台 bundle 例外、表前缀、测试目录 | 02 与实际不一致 |
| docs/开发规则 04 | 表前缀加 sakura_lottery_、option | 04 缺条目 |
| docs/开发规则 10 | 前台 bundle/CSS | 10 缺条目 |
| docs/开发规则 12/14 | 路由 15 → 18；模块数 5 → 6；页面目录补 3 个 | 文档过时 |

### 6.7 后台 UI 验收

- 1440/390 两个宽度无页面横溢；卡片顺序与 Layout 一致。
- 保存不整页刷新、scrollY 不变、卡片几何不变；保存后输入框/状态列/摘要/页头状态都是落库值。
- 弹窗 Esc 关闭、焦点回触发元素、Tab 不逃逸；Prompt 的关闭图标/吉祥物/按钮文案来自 strings。
- 表头/筛选在窄屏按 data-label 堆叠；棋盘编辑器在 390 下可用（Pointer Events）。

## 7. 后台 REST 接口

### 7.1 通用约定

- 命名空间：sakura-tools/v1；后台分组前缀 /zibll/lottery；前台分组 /lottery。
- 认证：后台用 X-WP-Nonce（wp_rest）；前台 draw/claim 用 X-WP-Nonce，config 公开。
- 权限：后台每个路由的 permission_callback 复用 App_Manifest::can_view(对应页面)，不写第二套判断；前台 draw/claim 要求 is_user_logged_in。
- 写响应必须带被改动的数据（sections 或 data）与新 notice；前端用它覆盖本地状态，不重新拉整页、不 location.reload()。
- 错误：WP_Error + status；前端读 message，网络失败显示固定中文。
- 所有输入 sanitize/absint/白名单；金额用 decimal 字符串或两位小数；UUID 用 wp_is_uuid 校验。

### 7.2 路由表

| 方法 | 路径 | 用途 | 权限 |
|---|---|---|---|
| GET | /zibll/lottery/health | 运行状态卡 | can_view(lottery-center) |
| GET | /zibll/lottery/economics | 经济自检（缓存） | can_view(lottery-center) |
| POST | /zibll/lottery/economics/refresh | 重新测算 20 万次 | can_view(lottery-center) |
| POST | /zibll/lottery/settings | 按卡保存 43 字段 | can_view(lottery-center) |
| GET | /zibll/lottery/pools/{game} | 奖池 + baseline + 卡密库存 | can_view(lottery-pools) |
| POST | /zibll/lottery/pools/{game}/draft | 批量保存奖池草稿 | can_view(lottery-pools) |
| POST | /zibll/lottery/pools/{game}/items/{id}/toggle | 启停单条 | can_view(lottery-pools) |
| GET | /zibll/lottery/board | 棋盘 + 效果元数据 | can_view(lottery-pools) |
| POST | /zibll/lottery/board | 保存棋盘 | can_view(lottery-pools) |
| POST | /zibll/lottery/board/simulate | 回放 20 万次 | can_view(lottery-pools) |
| GET | /zibll/lottery/records | 中奖记录列表 | can_view(lottery-records) |
| GET | /zibll/lottery/records/{id} | 记录详情 | can_view(lottery-records) |
| POST | /zibll/lottery/records/{id} | 人工发放状态 | can_view(lottery-records) |
| GET | /zibll/lottery/audit | 审计列表 | can_view(lottery-records) |
| GET | /zibll/lottery/audit/{id} | 审计上下文 | can_view(lottery-records) |
| POST | /zibll/lottery/grants/retry | 立即跑一次发奖队列 | can_view(lottery-center) |
| GET | /lottery/page | 前台首屏/刷新 payload（活动/资产/次数/奖池/棋盘/最近记录） | 公开（未登录返回公开字段） |
| GET | /lottery/config | 前台 nonce/活动/资产/次数轻量刷新 | 公开（未登录只返回公开字段） |
| GET | /lottery/records | 本人抽奖记录分页 | 登录 + nonce |
| POST | /lottery/draw | 抽奖 | 登录 + nonce |
| POST | /lottery/claim | 提交领取信息 | 登录 + nonce |

### 7.3 设置保存

```
POST /zibll/lottery/settings
{ card: 'campaign'|'risk'|'animation'|'copy', fields: { lottery_enabled: 0, ... } }
```

- 服务端按卡白名单过滤字段；合并到当前 option；Settings::sanitize 整体清洗。
- 保存后 publish_snapshot；快照失败时仍返回 200，但 notice.tone=warn，sections 里带 snapshot_error。
- 响应：{ sections: { [card]: { values, fields } }, head, notice }。

### 7.4 奖池

GET /pools/{game} 返回：

```
{
  data: {
    game: 'wheel'|'scratch',
    baseline: '64位hex',
    items: [ { id, name, image_url, prize_type, prize_value, prize_catalog_id, stock_total, stock_remaining, inventory_bucket_id, weight, per_user_limit, sort_order, allow_repeat, status, card_type, inventory_key, virtual_instructions, theme_stock_remaining, effective_stock_remaining } ],
    card_stock_groups: [ { type, type_name, key, quantity } ],
    summary: { item_count, total_weight, effective_stock }
  }
}
```

POST /pools/{game}/draft 输入 { items: [...], baseline }：

- baseline 不等于服务端 sha256（pool_items + catalog + buckets 全字段）时返回 409，并带回最新 items/baseline，前端弹「已被他人修改，重新载入」。
- 逐条校验沿用原 save_pool_draft：id 属于本池、名称 ≤190、类型白名单、库存不能小于已发放、卡密额度、值归一化、至少一条启用且有有效库存。
- 事务内 upsert 三表；草稿里消失的 pool_items 删除，catalog 只置 status=0；发布快照；写审计。
- 成功返回 { data: { items, baseline, snapshot_id }, sections: { pool: ... }, notice }。

POST /pools/{game}/items/{id}/toggle 输入 { enabled, baseline }：事务内 FOR UPDATE；关闭时至少保留一条有效项；同时改 pool_items.status 与 catalog.status；发布快照。

### 7.5 棋盘

GET /board 返回 board（tile_count/max_laps/rules_json/tiles）、effects（start/empty/reward_points/reward_balance/move/teleport 的元数据）、appearance、animation、simulation（缓存）。

POST /board 输入：

```
{
  tile_count: 12,
  max_laps: 0,
  tiles: [ { name, effect_type, effect_params: { value|delta|target } } ],
  appearance: { arrangement: 'z'|'s', theme: 'neutral'|'warm'|'ink', accent: '#rrggbb', radius: 'square'|'medium'|'round' },
  animation: { style: 'none'|'subtle'|'playful', duration: 300 }
}
```

- 校验沿用 Board::validate_tiles：2-48 格、0 号必须 start、参数范围；起点/终点名称强制。
- 事务内锁 campaign，先删 board_tiles 再逐格插入，写 snapshot_hash，审计。
- 保存棋盘只写 boards / board_tiles / snapshot_hash，不发布概率快照（快照只含 wheel/scratch）；下一次抽取直接读新棋盘，无需额外缓存失效。

POST /board/simulate 输入 { tiles, rolls? }；默认 200000 次；返回 { distribution: [{index, hits, rate}], expected_value, return_rate, circulable_expected }；不写库。

### 7.6 记录与审计

GET /records 查询参数：

| 参数 | 值 | 默认 |
|---|---|---|
| range | today/7d/30d/all/custom | 7d |
| start / end | Y-m-d | 空 |
| game | wheel/scratch/dice | 空 |
| status | award_status 白名单 | 空 |
| prize_type | none/points/balance/zib_card_pass/virtual/physical | 空 |
| user | ID/登录名/昵称，≤100 字符 | 空 |
| request | 36 位 UUID 或前缀 | 空 |
| anomaly | 0/1 | 0 |
| per_page | 20/50/100 | 50 |
| page | 1-1e6 | 1 |

返回 data：items、total、pages、page、per_page、stats（筛选结果/正常/异常/异常率/待人工处理）、filters（回填）。列表字段与旧 7 列一致：时间、请求、用户、玩法、奖品、消耗、状态。

GET /records/{id} 返回 detail：请求全字段、用户、奖品、费用、资产前后值、rng_proof 与 verify 结果、board events、claim 解密后的收件信息、可执行的状态流转。

POST /records/{id} 输入 { award_status, tracking }；只允许旧状态机：pending_claim→cancelled；claim_submitted→fulfilled|cancelled；manual_pending→fulfilled|cancelled。事务锁 requests，更新 requests 与 claims，写审计。

GET /audit 参数：range/start/end/event_type/status/user/request/anomaly/per_page/page；返回 items、stats（总数/成功/失败/失败率/事件类型数）、filters。GET /audit/{id} 返回 context 解码后的键值对。

### 7.7 健康与经济

GET /health 返回 status 卡 rows：活动状态、schema 版本、迁移状态、当前快照、worker 下次运行、主题、4 个 zibpay 函数、Object Cache Pro connection、卡密表、表引擎、最近错误。每行带 tone（ok/warn/bad）。

GET /economics 返回缓存报告（10 分钟 transient）：三玩法成本/期望/返还率/可流通期望、pass/issues、棋盘落点分布摘要、计算时间。POST /economics/refresh 强制重算并更新缓存。

### 7.8 发奖队列

POST /grants/retry：只允许 manage_options；调用注入的 `Grant_Service` 的 `process()` 一次，返回本次处理条数与剩余 pending/retry_wait/failed_terminal 计数。这是运维按钮，不改变 worker 逻辑。

### 7.9 前台接口

主抽奖页所有数据走 REST；PHP 只把同一份 `/page` payload 作为 bootstrap 嵌入首屏。

`GET /lottery/page` 返回：

```
{
  page: { id, url, preview, logged_in },
  activity: { code, message },
  assets: { points, balance },
  usages: { wheel: {...}, scratch: {...}, dice: {...} },
  today_total_used,
  games: { wheel: { enabled, cost }, scratch: {...}, dice: {...} },
  prizes: { wheel: [...], scratch: [...] },
  board: { ... },
  records: { items, total, page, per_page, has_more },
  settings: { notice, rules, animation: {...}, scratch_reveal_percent },
  user: { logged_in, display_name, avatar_url, login_url },
  rest: { url, nonce, page, config, records, draw, claim },
  strings: { ... }
}
```

- 未登录：assets/usages/records 为空或零；draw 仍 401。
- bootstrap 与 `GET /lottery/page` 使用同一个 builder，首屏和刷新不可能不一致。
- 首屏之后，React 挂载时调一次 `/lottery/config` 刷新 nonce 与活动/资产/次数；不阻塞首屏。

`GET /lottery/config` 返回轻量刷新：

```
{ nonce, activity: {code,message}, logged_in, assets: {points,balance}, usages, today_total_used, preview, page_url }
```

- nonce 每次请求现场生成，解决全页缓存过期问题。
- 未登录：nonce 仍返回（wp_rest 对游客可用），assets/usages 为空。

`GET /lottery/records?page=&per_page=` 返回本人记录：

```
{ items: [ { id, game, prize_name, prize_type, prize_value, award_status, cost_type, cost_amount, created_at } ], total, pages, has_more }
```

- 登录 + nonce；只返回当前用户；分页服务端夹回。

`POST /lottery/draw` 输入 `{ game, request_uuid }`：

- 校验登录、nonce、game 白名单、uuid v4。
- 预览模式（管理员 + `?zse_lottery_preview=1`）直接返回 403 `{success:false,data:{code:'preview',message:'预览模式不执行真实抽奖。'}}`，不写库。
- 正常：Draw_Service::draw；成功返回 `{success:true,data:{...format_result, assets, usage, today_total_used}}`；失败返回 `{success:false,data:{code,message}}`，HTTP 400/401。

`POST /lottery/claim` 输入 `{ request_id, name, phone, address }`：校验登录、nonce、字段长度/手机号正则；AES-256-GCM 加密；事务锁 requests，只允许 physical 且 pending_claim|claim_submitted；upsert claims；更新 requests.award_status=claim_submitted；审计。返回 `{success:true,data:{message}}`。

## 8. React 页面设计

### 8.1 共享层

- 入口：assets/ui/src/admin-app/app.jsx 的 APPS 表按路由 id 映射三个默认导出。
- 传输：shared/transport.js 的 request/post/refresh；不新造 hook。页面用 useState 管理 saved/draft，保存优先 useActionState。
- 组件：shared/ui.jsx 的 Card / Field / BusyLabel / Prompt / Dialog / Badge / PageHead；页面专用组件留在各自目录。
- 文案：所有可见文案读 payload.strings；JSX 不写中英文。Prompt 需要 close/dismiss/closeIcon/mascot 四项。
- 状态：服务端是唯一事实来源；保存成功用响应值同时覆盖 saved 与 draft；派生状态渲染期算，不用 useEffect 同步。

### 8.2 页面 1（lottery-center）

```
assets/ui/src/lottery/
  app.jsx          按 card.id 分派，持有 page payload 与 notice
  status-card.jsx  只读 rows + 刷新按钮
  economics-card.jsx 只读表 + 重新测算
  settings-card.jsx  通用表单卡（campaign/risk/animation/copy 共用）
  fields.jsx       字段分组/依赖显隐/details
  transport.js     /settings /health /economics
```

- app.jsx：`const [cards, setCards] = useState(boot.cards)`；每张卡独立组件；保存响应 `sections[id]` 合并进 cards。
- settings-card：`saved/draft` 两份；`dirty` 比较；保存按钮在卡底 `.card-savebar`；按 card.id 决定提交的键集合。
- 预算卡：值为 0 时显示红字「0 = 禁止发放」，不阻止保存，但保存后 Prompt 提示。
- 动画卡：20 个字段分 3 个 `<details>`，默认展开第一组；数字字段带单位 ms/圈/%。
- 文案卡：textarea；规则允许 HTML，前端不做富文本编辑器，提示「支持安全 HTML」。
- economics：表格 + 「重新测算」按钮；进行中 BusyLabel，不改变卡片宽度；完成后用响应替换。

### 8.3 页面 2（lottery-pools）

```
assets/ui/src/lottery-pools/
  app.jsx           页面调度 + 三张卡
  pool-card.jsx     奖池卡（两池复用，game prop）
  prize-dialog.jsx  新增/编辑条目
  pool-table.jsx    条目表
  conflict-dialog.jsx 409 后重新载入确认
  board-card.jsx    棋盘卡
  board-editor.jsx  画布/检查器
  board-preview.jsx 仿真结果
  transport.js
```

奖池卡：

- `items`、`baseline`、`dirty` 三份状态；行内编辑只改 draft，不写库；「保存草稿」提交整组 items + baseline。
- 新增/编辑用共享 Dialog；字段：名称、图片（媒体库选择）、类型、金额、卡密批次、总库存、权重、单人上限、排序、允许重复、启用、虚拟说明。
- 类型切换联动：卡密显示批次选择；virtual 显示说明；none 隐藏金额；points/balance 要求 > 0。
- 保存成功：用响应 items/baseline 覆盖本地；失败 409：弹 conflict-dialog，确认后重新 GET /pools/{game}。
- 表格列：ID/名称/类型/金额/库存（插件/主题/有效）/权重·概率/单人上限/状态/操作；概率 = weight / total_weight。

棋盘卡：

- 用 useReducer 管理 `{tile_count, max_laps, tiles, appearance, animation}`；每次编辑产生新数组，key 用 tile_index。
- 画布按 Z/S 排列；点击格子选中，右侧检查器编辑名称/效果/参数；起点/终点只读名称。
- 效果元数据来自 payload.effects，不在前端写第二份标签。
- 保存提交整份结构；保存后重新 GET /board 校准 hash；「重新测算」调 /board/simulate，显示落点分布与返还率。
- Pointer Events 实现拖拽/调整，390 下可用；键盘可用 Tab 选格、Enter 编辑。

### 8.4 页面 3（lottery-records）

```
assets/ui/src/lottery-records/
  app.jsx           两张卡
  records-card.jsx  统计/筛选/表格/分页
  audit-card.jsx    同上
  record-detail.jsx 详情 Dialog
  update-dialog.jsx 人工处理
  filters.jsx       共用筛选条
  transport.js
```

- 筛选变化用 history.replaceState 写 query（range/game/status/page），不整页刷新；每次变化重新 GET。
- 分页由服务端计算 pages；越界页服务端夹回。
- 详情 Dialog 打开时 GET /records/{id}；显示 RNG 复算结果、资产台账、棋盘事件、领取信息；关闭后焦点回「详情」按钮。
- 人工处理只显示当前状态允许的流转；提交后更新列表对应行与统计，不重拉整页。
- 审计卡只读；上下文用 `<dl>` 展示。

### 8.5 移动端与可访问性

- 1440/390 两档；表格 ≤782px 按 data-label 堆叠，不横向滚动；按钮不因挂起改变宽度。
- Dialog 挂 .sakura-admin 内，Esc 关闭，Tab 循环，焦点回触发元素；只读状态 role=status，错误 role=alert。
- 棋盘编辑器在触屏用 Pointer Events；刮卡保留「直接揭晓」按钮作为键盘/无障碍替代。

### 8.6 性能

- 不做虚拟滚动；记录/审计每页最多 100 行。
- 不预置 memo/useMemo；只有大列表行组件与稳定回调按测量结果加。
- 经济自检/棋盘仿真不首屏跑 20 万次；payload 用 10 分钟缓存，重算走显式按钮。
- 保存/翻页只更新对应卡片；不重建整页。

## 9. 前台：PHP 壳 + React 岛（P3）

### 9.0 生产实测与三方案对比（2026-11-28）

#### 9.0.1 现场证据

访问 `https://path.example.com/lucky`（登录态，带 admin bar 与 Query Monitor），确认：

| 项 | 实测 |
|---|---|
| 页面模板 | body class `page-template-zse-lottery-center`，page-id-81 |
| 根节点 | `<main id="zse-lottery-page" class="container zse-lottery-page" data-preview="0" data-activity-open="0">` |
| DOM | 192 个 `.zse-*` 节点；3 个面板、3 个 tab、3 个 canvas、1 个 dialog |
| 脚本 | 只加载 `lottery.js?ver=2.66.1...`；无 Vue、petite-vue、React，无 `data-v-*`、`v-scope`、`#app` |
| 配置 | 内联 `var zseLottery = {...}`；键只有 `ajaxUrl`/`nonce`/`claimNonce`/`loggedIn`/`preview`/`activityOpen`/`playerAvatarUrl`/`scratchRevealPercent`/`animation`/`labels`，没有 `settings`/`prizes` |
| 数据 | 奖品概览、记录、积分/余额都在首屏 HTML；抽奖/领取用 `fetch` 到 `admin-ajax.php`（`zse_lottery_draw`/`zse_lottery_claim`） |
| 资源 | `lottery.js` 56,740B raw / **13,942B gzip**；`lottery.css` 25,208B / **5,996B gzip**；74 个 `.zse-*` 选择器 |
| REST | 页面无 `wp-json`；首屏无抽奖数据 XHR；admin-ajax 请求至少包含主题 `search_box`/`newmsg_drop`，不是抽奖数据 |
| 主题 | zibll 9.2；`petite-vue.iife.js` 16,900B / **7,079B gzip** 用于小部件；`vue.global.min.js` 157,944B / **57,577B gzip** 只给商城/支付；`vue-router.global.min.js` 25,396B / 9,803B gzip |
| 主题 Vue 在本页 | 0：`window.Vue`、`window.petiteVue` 都是 `undefined`；页面不加载这些文件 |

结论：**当前页是 PHP 直出 + 原生 JS，不是 Vue，也不是 React。** 主题的 Vue 是商城/小部件能力，`/lucky` 没有使用。

补充：当前页仍由旧插件 `zibll-site-enhance` 2.66.1 提供（脚本路径可证），不是新插件；这组数据是迁移前基线。新插件**不保留这套 PHP 业务模板**，只保留 PHP 壳/骨架。

#### 9.0.2 三方案矩阵

| 维度 | PHP 直出（迁移前基线） | React 岛 | Vue 3 岛 |
|---|---|---|---|
| 首屏内容 | 服务端已渲染全部数据 | PHP 壳 + bootstrap，React 挂载后接管 | 同 React |
| 运行时 | 无框架；`lottery.js` 13.9KB gzip + CSS 6.0KB gzip | React 19 + app，预计 60–80KB gzip | Vue 3 57.6KB gzip + app；petite-vue 7.1KB 但功能弱 |
| 数据层 | PHP 内联 + admin-ajax（draw/claim） | REST 5 条；bootstrap + `/config` | 同 React |
| 组件化 | 451 行模板 + 1,333 行 IIFE；PHP/JS 两处 DOM 契约 | 组件化；画布/弹窗/记录拆文件 | 组件化（SFC/选项式） |
| 测试 | PHP 模板 + 浏览器手测；JS 难单测 | 组件/工具函数可测；REST 契约可测 | Vue Test Utils，可测 |
| 构建 | 无构建，改完即上线 | esbuild 已有；新增前台 entry | 需要 Vue 构建链或全局 Vue |
| 主题耦合 | 直接用主题 header/footer/CSS | PHP 壳仍用主题；React 根独立 | 同 React，但 Vue 运行时与主题版本耦合 |
| 迁移风险 | **最低**，基本是搬 | 中；DOM/CSS/动画 parity | 中高；新框架/工具链 |
| 长期维护 | 1,333 行 IIFE + 74 选择器 + admin-ajax | 与后台同一套组件/构建 | 插件变成 React 后台 + Vue 前台两套 |
| 包体/性能收益 | 无额外框架；首屏内容最完整 | **不是性能优化**，是维护性选择 | 同 React；Vue 3 不更轻 |

补充：三种方案都可以保留主题 header/footer 与页面模板；差别在内容区由谁渲染、数据从哪来、构建链是否多一套。

#### 9.0.3 条件化建议

- PHP 直出在对比中是“性能/风险最优”，但本次**明确不采用**：它会保留第二套业务渲染路径，和“只维护一套”的目标冲突；它只作为迁移前基线与历史对照。
- 如果目标是“和后台同一套技术栈、组件化、REST 统一、可测试、长期维护”：**React 岛是这次迁移的合理选择**。它不是性能优化；包体会从 13.9KB 涨到 60–80KB gzip，首屏多一次挂载。
- 如果团队是 Vue 优先，或要复用主题商城 Vue 组件：才考虑 **Vue 3 岛**。但 `/lucky` 现在不加载主题 Vue，Vue 3 运行时 57.6KB gzip 要单独入队，主题升级还可能带版本来回；本插件后台是 React，最终会变成两套框架。
- petite-vue（7.1KB gzip）只适合小部件/简单交互；本页有 3 玩法、Canvas、结果弹窗、记录分页、领取表单，不建议用它重写主页面。
- 本设计的结论：**P3 主抽奖页只保留 React 岛一条渲染路径；PHP 只做主页面壳/骨架；用户中心仍 PHP（独立 tab，最终收敛为一个）；Vue 不采用；不保留主页面 PHP 业务模板回退。** 选 React 的理由是长期维护/栈统一，不是“更快”。

#### 9.0.4 工作量（仅前台 P3，不含 P1 内核）

| 工作包 | 最好 | 预期 | 最差 |
|---|---:|---:|---:|
| PHP 壳 + bootstrap + REST 5 条 | 3 | 4 | 6 |
| React 三玩法/画布/弹窗/记录/领取 | 6 | 9 | 13 |
| CSS/视觉 parity/1440/390/可访问性 | 2 | 4 | 6 |
| 测试/Staging/包体/回退演练 | 3 | 5 | 7 |
| 缓冲 20% | 2 | 4 | 6 |
| **合计** | **16** | **26** | **38** |

- 预期 26 人日，3–5 周；P1 内核的 24–54 人日另计，两者不能混报。
- 三个方案的粗估：PHP 直出 5–8 人日（仅对照，不实施）；React 26（上表）；Vue 3 24–36；petite-vue 10–16。
- Vue 3 同规模约 24–36 人日；petite-vue 约 10–16 人日，但功能与可维护性打折。
- 这些是估算，不是承诺；最大未知是动画 parity 与移动端交互。

### 9.1 决策与边界

前台主抽奖页改为 **React 岛**，纳入本次 P3；用户中心在 P3 仍保留 PHP 首屏，最终在 beta-152 收敛为一个「抽奖中心」页签（两个视图）。数据交互统一走 REST，不再使用 admin-ajax。

这个边界不是折中，而是按 DOM 生命周期划的：

| 区域 | 渲染 | 原因 |
|---|---|---|
| 主抽奖页（页面模板） | PHP 壳 + React 岛 | 独立模板，`get_header()`/`get_footer()` 之间没有主题 Vue 应用接管；React 根生命周期可控 |
| 用户中心「抽奖记录 / 我的奖品」 | PHP 首屏（P3） | 内容由主题 `inc/functions/user/page.php` 的 tab 过滤器注入，主题的 AJAX tab 可能替换 innerHTML；React 根有被冲掉的风险 |
| 主抽奖页数据读写 | REST | 与后台同一套 `sakura-tools/v1` 约定、同一套 nonce/错误形状 |

三种方案的实测矩阵与条件化建议见 §9.0；这里只固定结论：

| 方案 | 结论 | 一句话 |
|---|---|---|
| PHP + 原生 JS | 不采用 | 只作迁移前基线；保留它会多一套业务模板，违背单一渲染路径 |
| React 岛 | 唯一实现（P3） | 与后台同栈；不是性能优化，是维护性选择 |
| Vue 岛 | 不采用 | 主题 Vue 不在本页；会引入第二套框架 |

主抽奖页只有 React 一条渲染路径；用户中心页签是独立区域，P3 仍 PHP，不参与主页面渲染，也不作为 React 失败时的回退；P4 再评估用户中心 React 化。

### 9.2 与主题 Vue 的关系（先纠正一个前提）

- 主题的 Vue 不是整页应用运行时：`zibll/js/libs/petite-vue.iife.js` 用于小部件；商城/支付页单独加载 Vue 3（`vue.global.min.js`、`vue-router.global.min.js`）。
- 2026-11-28 实测 `/lucky`：`window.Vue`/`window.petiteVue` 均 `undefined`，页面无 `data-v-*`/`v-scope`；主题 Vue 文件只为商城/小部件加载。
- 抽奖页现状是 PHP 直出 + 1333 行原生 JS，`template-lottery.php` 只调 `get_header()`/`get_footer()`，没有挂 Vue。
- 插件 React 只在 wp-admin 加载（`Page_Assets` 的 `admin-app.js`）；插件前台 `userfiles.js` 也是原生 JS。

因此本页不加载主题 Vue，也不在主题 Vue 根内挂 React；React 根位于主题 header/footer 之间的独立容器，互不接管。主题的小部件/petite-vue 继续工作。

### 9.3 PHP 壳

`includes/views/lottery-page.php`（原 `template-lottery.php` 保留 slug `zse-lottery-center.php`）：

```php
get_header();

echo '<div id="sakura-lottery-page" class="sakura-lottery-page" data-preview="' . ... . '" data-logged-in="' . ... . '">';
echo '<div class="zse-lottery-boot" aria-hidden="true">...</div>'; // 首帧骨架，React 挂载后被替换
echo '</div>';

echo '<script type="application/json" id="sakura-lottery-bootstrap">';
echo wp_json_encode( $payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
echo '</script>';
echo '<noscript>抽奖中心需要启用 JavaScript。</noscript>';

get_footer();
```

- 根 id/class 统一为 `#sakura-lottery-page.sakura-lottery-page`；旧 `#zse-lottery-page` / `.zse-*` 在 P3 一次性替换，视觉不变；React 只替换其子节点。
- 不再输出旧模板 117-308 行的业务 HTML；旧展示函数迁到 React 工具函数；PHP 业务模板不保留，不能作为 React 失败时的回退。
- bootstrap 在挂载节点之外；与 `GET /lottery/page` 使用同一个 builder，首屏和刷新不可能不一致。
- 首帧骨架只占位，不带业务数据；React `createRoot` 挂载后整体替换，不做 hydration。
- 资源只在该模板页入队：`sakura-lottery`（JS/CSS）。用户中心只入队 `lottery-center.css` 与 `lottery-center.js`；旧插件的 `lottery-user-center.css` 不再使用。

### 9.4 React app 结构

```
assets/frontend/src/lottery/
  index.jsx        读 #sakura-lottery-bootstrap，createRoot(document.getElementById('sakura-lottery-page'))
  app.jsx          页面骨架/状态机
  boot.js          bootstrap 解析与形状校验
  transport.js     复用 ../shared/transport.js，补 403 nonce 重试
  components.jsx   Notice/Rules/AssetsBar/CostNote/GameTabs
  games/wheel.jsx  转盘组件（canvas ref + transition）
  games/scratch.jsx 刮刮乐组件（canvas + pointer）
  games/dice.jsx   骰子棋盘组件
  games/canvas.js  纯绘制函数：paintWheel/paintScratch/arrangeBoard
  result-dialog.jsx 原生 <dialog> + 结果/卡密/兑换码
  claim-form.jsx   实物领取表单
  records.jsx      最近记录 + 加载更多
  strings.js       仅作为缺键兜底；主文案来自 payload.strings
```

- 组件按旧模板的 DOM/class 层级重绘，根节点为 `#sakura-lottery-page.sakura-lottery-page`；CSS 类名同步替换为 `sakura-lottery-*`，只做必要补充，不改视觉。
- 组件只依赖 `assets/frontend/lottery.css` 的 `.sakura-lottery-*` 类；不 import `assets/ui/src/shared/ui.jsx`（那是后台 `--g-*`/`.sakura-admin` 体系）。
- 状态：`activity/assets/usages/machine/records`；`machine.phase` 沿用旧状态机 idle/requesting/animating/revealing/result_open/refreshing。
- 画布：`useRef` + `useEffect` 绘制；动画用 WAAPI/transition；卸载时 cancel 动画与事件监听。
- 结果弹窗：原生 `<dialog>` + `showModal`，使用 `.sakura-lottery-*` 类；Esc 关闭、焦点回抽奖按钮。
- 抽奖按钮：同一次请求复用 UUID；请求中禁用重复提交；失败重试同一 UUID 一次。

### 9.5 数据流（统一 REST）

| 时机 | 调用 | 说明 |
|---|---|---|
| 首屏 | PHP bootstrap（= GET /lottery/page） | 活动、资产、次数、奖池、棋盘、最近记录、nonce、rest 地址、文案 |
| 挂载后 | GET /lottery/config | 刷新 nonce 与活动/资产/次数；解决全页缓存 |
| 抽奖 | POST /lottery/draw | `{game, request_uuid}`；返回 `{success,data}`；失败读 data.code |
| 领取 | POST /lottery/claim | `{request_id,name,phone,address}` |
| 最近记录 | GET /lottery/records | `page/per_page`；只返回本人记录 |
| nonce 过期 | GET /lottery/config 后重试一次 | 403 `rest_cookie_invalid_nonce` 时 |

- REST 基地址、nonce、各端点都由 bootstrap 的 `rest` 下发；前端不拼 URL、不读 option。
- 错误统一：`{success:false,data:{code,message}}`；网络失败显示 payload.strings.network。
- 首屏 bootstrap 与 `/lottery/page` 同源；挂载后可以选择静默刷新一次，但不阻塞首屏。
- 预览模式：服务端识别 `?zse_lottery_preview=1`，draw 直接 403 preview，不写库、不扣费。

### 9.6 动画移植

- 保留四段：`paintWheel`/`animateWheel`、`paintScratch`/擦除/揭示、`arrangeBoard`/`animateDice`、结果弹窗。
- 纯数学与 Canvas 绘制搬到 `games/canvas.js`；React 组件只负责 ref、事件和生命周期。
- 动画配置来自 payload.settings.animation，键名与旧 `zseLottery.animation` 一致（wheelStyle/duration/rotations、scratch*、dice*）。
- 保留 reduced-motion、跳过按钮、visibilitychange 的 blurBehavior 逻辑。
- 不把 1333 行原文件整段塞进一个组件；按玩法拆分，单个文件目标 ≤300 行。

### 9.7 构建与产物

`bin/build-ui.mjs` 增加第二组 entry：

```
admin:    assets/ui/src/<name>/index.jsx → assets/ui/dist/<name>.js   （现有，globalName=SakuraUI）
frontend: assets/frontend/src/lottery/index.jsx → assets/frontend/lottery.js（新增，无 globalName，IIFE 自执行）
```

- 前台源不在 `assets/ui/src`，后台自动发现无需排除；两条 entry 分开，后台仍只产出 `admin-app.js`。
- 两个 bundle 都 `bundle: true`、`format: iife`、`minify`、`target es2020/chrome111/firefox115/safari16`、`jsx automatic`、`NODE_ENV=production`。
- banner 分开：后台 `sakura-tools admin bundle`；前台 `sakura-tools frontend lottery bundle`。
- 前台 bundle 自带 React 19，不依赖 WordPress 或主题的 React/Vue；与后台 `admin-app.js` 不在同一页面加载。
- 产物必须提交：`assets/frontend/lottery.js`。CSS 仍是 `assets/frontend/lottery.css`，不经过 esbuild。
- 包体预算：前台 JS 目标 ≤80KB gzip，硬上限 100KB；超了先查重复 React/未 tree-shake，再考虑拆包。上线前用 `gzip -c | wc -c` 记录实际值。

### 9.8 用户中心（2026-12-06 定稿：一个「抽奖中心」页签）

> 本节在 beta-152 按最终实现改写，beta-153 补高价值奖品入口与类型筛选，beta-154 换后台同款分页并收敛查询。P3 原来的「抽奖记录 / 我的奖品」两个 PHP tab 已被用户明确否掉——生产旧插件两个按钮各开一个 tab，内容几乎重复；新实现只保留一个入口。

- 一个 tab、一个按钮：`Zibll\Lottery\Frontend\Center` 通过 `user_ctnter_main_tabs_array` 加 `lottery` 页签，通过 `zib_user_center_page_sidebar_button_1_args` 在「我的服务」加「抽奖中心」；`main_user_tab_content_lottery` 输出页签体。tab key 用 `lottery`（全字母），直接命中主题的 `user/([A-Za-z]+)` 路由，不需要旧插件的自定义 rewrite。
- 页签内两个视图：「全部记录 / 中奖记录」，首屏各 10 条服务端渲染；切换只切 `hidden`，不重新请求。`Center::format_row()` / `row_html()` 是唯一行渲染，`GET /lottery/center/rows` 的分页 HTML 复用它。
- 高价值奖品不被积分/余额淹没：hero 与面板之间有一个「我的高价值奖品」spotlight，按 `user_record_type_counts()` 的 `GROUP BY prize_type` 结果列出卡密/优惠券/实物/虚拟数量（有待领取实物时带徽标），点击直接切「中奖记录」并套用 `high` 筛选。中奖记录内再提供 `all / high / 六种类型` 筛选条，只显示数量大于 0 的类型；筛选走 `GET /lottery/center/rows?view=wins&filter=...`，`Requests::user_records()` 在服务端追加 `prize_type IN (...)` 或 `prize_type=%s`，分页、复制、领取复用同一份 HTML 与事件委托，空结果返回服务端渲染的空态。
- 分页与后台记录列表同款：`Center::pager_html()` 输出「每页 10/20/30 + 显示 x–y 条 · 共 z 条 + ‹ 当前页 / 总页数 ›」，默认 10；每页大小与当前页由 REST 的 `per_page` / `page` 决定，`page=999` 自动夹到末页，非法档位回落 10。分页 HTML 由服务端返回，前端只替换列表与分页槽。
- 查询预算：分页只跑 `COUNT` + `LIMIT` 两条（`count_user_records()` 与 `user_records()` 共用 `record_where()`）；首屏用一条 `user_record_summary()` 同时得到统计与类型计数，再加两个首屏列表共 3 条。`requests` 表加 `user_type_status` / `user_award_created` 索引（Schema 2.6.0），summary 在 `EXPLAIN` 中命中 `Using index`。
- 资产：`assets/frontend/lottery-center.css` 与 `.js`，只在用户中心页入队；JS 约 12 KB，不引入 React，也不加载 `/lucky` 的 `lottery.js`。主题 tab 首次点击用 AJAX 拉整页并只取 `.ajax-item`，脚本会被剥离，所以交互脚本必须随用户中心首屏加载；分页、复制、领取都用事件委托，AJAX 换入的节点不需要重挂载。
- 实物领取：`pending_claim` / `claim_submitted` 行给出「填写/修改领取信息」，用原生 `<dialog>` 提交 `POST /lottery/claim`，成功后原地更新状态、提示与「待领取」统计。
- 奖品类型：`points` / `balance` / `zib_card_pass` / `coupon` / `physical` / `virtual` / `none` 分色分图标；卡密显示卡号+密码两个复制字段，优惠券显示 `coupon_code` 与有效期，虚拟奖品明确「待人工发放」。
- 入口闭环：`/lucky` 页「我的中奖记录」的「查看全部 ›」通过 `State::records()['view_url'] = zib_get_user_center_url('lottery')` 指回本页签，不再留空链接。
- 移动端：≤700px 时给内容右侧让出主题浮动按钮条的宽度；主题抽屉标题已经显示「抽奖中心」，hero 的重复标题在抽屉内隐藏。
- P4 仍可评估把页签改成 React，但当前不必要：首屏已由 PHP 输出，交互面只有三个动作，保持小脚本可以避免在用户中心再加载一份 React。

### 9.9 预览、nonce、重复提交

- 预览：服务端 `Frontend_Controller::is_preview()` 判断管理员 + `?zse_lottery_preview=1`；draw 403，不写 requests/daily/budget/audit。
- nonce：bootstrap 里的 nonce 可能被全页缓存；挂载后立即 GET /config，403 时重取一次；仍失败提示刷新。
- 重复提交：UUID 存在 `machine` 上，网络失败重试同一 UUID；服务端 request_uuid 唯一键 + requests FOR UPDATE 二次校验不变。

### 9.10 主题依赖与样式

- 资产/卡密仍走 `Theme_Assets`（zibpay_*、zibpay_card_password）；缺依赖时 draw fail closed，页面显示明确提示。
- CSS 只用 `assets/frontend/lottery.css` 的 `.sakura-lottery-*` 与 `--sakura-lottery-*`；旧 `.zse-*` 不保留；不引入后台 `--g-*`、`.sakura-admin`。
- 不加载主题的 petite-vue/Vue 到本页，也不在主题 Vue 根内挂 React；主题 header/footer 的小部件不受影响。
- 暗色模式：P3 保持旧 CSS 的浅色视觉（旧 CSS 0 处暗色 token）；补暗色作为 P4 视觉迭代，不在本次承诺。

### 9.11 前台验收

- 1440/390：无横向溢出；首帧骨架→React 无明显 CLS；结果弹窗不撑破视口。
- 三玩法：免费/付费/预算耗尽/次数用完/活动关闭/维护；转盘、刮卡、骰子动画与旧版一致。
- 领取：实物提交、状态流转、重复提交、错误文案。
- 记录：首屏最近记录、加载更多、空状态。
- 网络面板：只有 `/lottery/*` REST，没有 admin-ajax；403 后只有一次 config 重试。
- 控制台 0 error / 0 warning；React 不出现 hydration 警告（本页用 createRoot，不做 hydration）。
- bundle：`stat` + `gzip -c | wc -c` 记录；≤80KB gzip 目标。
- 失败态：bootstrap 缺失/JSON 解析失败/脚本 404 时，骨架显示“加载失败，请刷新”而不是永久空白。
- 单一渲染：PHP 响应里只有壳/骨架，不含业务 HTML；React 失败态不回退 PHP 模板。

### 9.12 前台风险与回退

| 风险 | 缓解 |
|---|---|
| React 运行时增加前台包体 | 独立 bundle、只装这一页、包体预算；不加载后台 18 页代码 |
| 主题 CSS 与 `sakura-lottery-*` 冲突 | 只改本页 scope；不改主题全局样式 |
| 主题 DOM 替换 | 主页面独立模板，不在主题 Vue 根内；用户中心 P3 不 React 化 |
| 脚本 404/缓存旧包 | 产物提交；版本串是**内容 md5**（`Page_Assets::group_version()`），不是 mtime；部署检查新产物是否被引用；骨架失败态 |
| React 失败时想回退 PHP | 不提供页面内回退；失败态只提示；回退只能整包回滚旧插件 |
| 动画回归 | 按玩法拆组件；保留旧 Canvas 数学与配置键；逐玩法对照旧版 |
| 用户中心仍 PHP | 明确 P3 边界；数据仍同 Service；P4 再评估 React 化 |

### 9.13 实施状态（2026-12-01）

P3 主抽奖页已按本节落地，生产站尚未切换（只在 demo 验证）：

- PHP 壳：`includes/views/lottery-center.php` 只输出 `#sakura-lottery-page` 骨架与 `#sakura-lottery-bootstrap` JSON；业务 DOM 全部由 React 渲染，不保留 PHP 业务模板回退。
- 读模型：`src/Zibll/Lottery/Frontend/State.php` 同时供给 bootstrap、`GET /lottery/page`、`GET /lottery/config`，首屏与刷新不可能不一致（含活动、资产、次数、奖池展示、棋盘、最近记录、概率披露、动画设置与文案）。
- REST 五条：`GET /lottery/page`、`GET /lottery/config`、`POST /lottery/draw`、`POST /lottery/claim`、`GET /lottery/records`，统一 `{success,data}`；抽奖从 `Module` 抽到 `Rest\Draw_Controller`，返回奖品、棋盘事件、RNG 完整凭证与刷新后的资产/次数；draw 响应带 `record`，前端无需为一行记录再请求一次。
- 前端源码：`assets/frontend/src/lottery/`（boot/transport/components/records/claim-form/result-dialog/rng + `games/{canvas,wheel,scratch,dice}.jsx`），入口 `index.jsx`；RNG 证明由浏览器用 Web Crypto 独立复算（HMAC 计数器从 0 开始、uint32 无符号读取，与 `Rng_Service` 逐字节一致）。
- 构建：`bin/build-ui.mjs` 第二条 entry 产出 `assets/frontend/lottery.js`（约 258 KB / gzip 80 KB，符合 ≤80 KB 目标），CSS 为 `assets/frontend/lottery.css`（旧 `lottery.css` 机械替换 `.zse-*→.sakura-lottery-*`、`--zse-*→--sakura-lottery-*`，规则未改，只追加骨架/提示少量规则）。
- 资源入队：`Frontend\Assets::enqueue()` 只在 `/lucky` 模板前入队，版本串为「插件版本.mtime.字节数」；用户中心在 beta-152 接线，由 `Frontend\Assets::enqueue_center()` 在用户中心页入队 `lottery-center.css/.js`，不加载 `/lucky` bundle。
- 已验证（demo，登录态 1440/390）：三玩法各抽一次并出结果、刮刮乐揭晓、骰子按 `movement_path` 移动并归位、实物领取提交写库、记录即时插入、RNG 复算通过、无横向溢出、抽奖网络只走 `wp-json`。
- 主题适配（2026-12-01 补）：头像优先 `zib_get_user_avatar_url()`（子比通过 `pre_get_avatar` 换掉了 Gravatar，`get_avatar_url()` 会绕过它），失败时回退 `zib_default_avatar()`，再失败 React 渲染占位图标；页面最大宽度读主题 `layout_max_width`（`_pz()`，1200–2200，默认 1250），由 bootstrap 下发、壳写 `--sakura-lottery-page-width`、React 在 config 刷新后同步。


## 10. 生命周期与运维

### 10.1 激活

Activation::run() 追加：

```
$ctx = Lottery\Context::create( $wpdb );
$ctx->migration()->maybe_run();          // 先改名
$ctx->schema()->maybe_install();         // 新表已存在则跳过
$ctx->defaults_service()->seed();        // 只有奖池为空才播种
$ctx->grant_service()->schedule();
add_option(Settings::OPTION, Settings::DEFAULTS);
写 sakura_imgopt_version（最后）
```

`Schema::maybe_install()` 同时挂 `admin_init` 优先级 2，处理「文件已更新但激活钩子没跑」的情况；前台请求不建表。

### 10.2 升级

- Upgrade_Guard 用 version_compare(installed, current, '<')；beta 号比正式号小，验证前删掉或改小 sakura_imgopt_version。
- 本次不改其他模块的升级路径；Lottery 的版本常量与主插件版本解耦，Schema::VERSION 固定 2.4.1，未来 schema 变更再单独 bump。

### 10.3 停用

Deactivation::run() 追加：

```
wp_clear_scheduled_hook('sakura_imgopt_lottery_grant_tick');
wp_unschedule_hook('sakura_imgopt_lottery_grant_tick');
```

选项、表、数据全部保留；再次激活时 schedule_worker 会重新排程。

### 10.4 卸载

Uninstaller：

| 类别 | 处理 |
|---|---|
| 设置 option（sakura_imgopt_zibll_lottery） | 计划无条件删除；注意现有 `Uninstaller` 的设置 option 只在 `sakura_imgopt_delete_data_on_uninstall=1` 时删（src/Uninstaller.php:223-327），需新增无条件步骤，见地基清单 D19 |
| 版本/状态/错误 option | 无条件删除 |
| 16 张表 | 只有 sakura_imgopt_delete_data_on_uninstall=1 时删除；否则保留 |
| 旧 zse_options / 旧 zse_lottery_* | 不归樱花工具箱管，不碰 |

理由：requests/claims/audit 含用户中奖与收件信息，属用户数据；同步索引表可重建所以无条件删，抽奖记录不可重建所以默认保留。卸载页面要明确写「抽奖记录默认保留」。

### 10.5 cron 与 worker

- 新钩子：sakura_imgopt_lottery_grant_tick，hourly，首次 time()+60。
- 逻辑原样：租约自愈（10 分钟）→ 取 20 条 → CAS 抢占 → 推进状态 → 失败退避 30*2^n，attempt≥5 failed_terminal。
- 生产建议：系统 crontab 每 5 分钟跑 `wp sakura-lottery grants --allow-root`，作为 WP-Cron 低流量不触发的兜底；插件本身仍保留 hourly WP-Cron，二者幂等。
- 健康卡显示 next_run、pending/retry_wait/failed_terminal 计数；failed_terminal 不自动重试，需人工在记录详情或 WP-CLI 处理。

### 10.6 WP-CLI

```bash
wp sakura-lottery migrate [--dry-run]     # 表改名；dry-run 只打印计划
wp sakura-lottery verify                  # 16 表/行数/引擎/悬空引用/快照/棋盘
wp sakura-lottery economics               # 三玩法期望/返还率 + 棋盘仿真
wp sakura-lottery seed [--force]          # 默认奖池播种；force 会清空 pool_items
wp sakura-lottery snapshot                # 手动发布快照
wp sakura-lottery grants [--limit=20]     # 跑一次发奖队列
wp sakura-lottery settings-dump           # 导出新 option（JSON）
```

命令注册在 Plugin::boot 的 WP_CLI 分支，与 sakura-sync / sakura-thumb 并列。

### 10.7 健康卡

| 检查 | 通过 | 失败展示 |
|---|---|---|
| 主题 | zibll 父/子主题 | 红字：当前主题不是子比 |
| 4 个 zibpay 函数 | 全部存在 | 红字：缺 N 个，抽奖会 assets_unavailable |
| Object Cache Pro | $wp_object_cache->connection() 可调用 | 红字：admission 会 fail closed |
| 卡密表 | {prefix}zibpay_card_password 存在 | 黄字：卡密奖会自动退出 |
| 16 张表 | 全部存在 | 红字：缺表，前台 maintenance |
| 表引擎 | 全部 InnoDB | 红字：非 InnoDB 拒绝结算 |
| schema 版本 | 2.4.1 | 红字：需升级/迁移 |
| 迁移状态 | legacy_state 完整 | 黄字：显示错误与冲突 |
| 当前快照 | current_snapshot_id 有效 | 红字：无法抽奖 |
| worker | next_run 存在 | 黄字：未排程 |
| 最近错误 | schema/snapshot/retirement error 为空 | 黄字：显示时间与来源 |

### 10.8 日志与审计

- 继续写 sakura_lottery_audit；事件类型沿用 draw/claim/admin_*/lease_release_failed/asset_meta_cleanup/rng_proof_gap。
- 不新增第二套日志表；错误日志写 error_log + 健康卡，不把 SQL/敏感值写给前台。
- 结构化保护事件沿用 do_action('sakura_lottery_protection_event')；旧钩子名从 zse_lottery_protection_event 改为新前缀，保留一个旧钩子别名? 否——旧插件停用，直接新名。

## 11. 缺陷处理清单

### 11.1 原样继承

- 16 张表结构与索引；行数据、自增 ID、快照格式、棋盘 hash 规则。
- Draw_Service 的抽奖事务、扣费/发奖、骰子结算、失败重试 3 次与熔断。
- 原 Engine 的 publish_snapshot、pick_prize、reserve/spend budget、RNG、process_grants、effective_stock 语义拆到 Snapshot/Prize/Budget/Rng/Grant 服务，行为不变。
- 原 Board 的 move/resolve_effects/simulate/validate/hash 语义拆到 Board_Service/Board_Simulator。
- Admission_Service 的 Redis Lua 五维限流与租约；Object Cache Pro 依赖不变。
- Defaults_Service/Economics_Service 的默认奖池、经济自检、卡密库存自适应。
- 43 个设置字段的键名、范围、交叉规则。

### 11.2 迁移时修

| 项 | 修法 | 风险 |
|---|---|---|
| 停用/卸载 cron 孤儿 | 新钩子进 Deactivation 与 Uninstaller | 低 |
| 卸载漏 option | 新 option 全进 Uninstaller；旧 zse_* 不碰 | 低 |
| 预览模式服务端不校验 | draw Controller 识别 preview 并 403，不写库 | 低 |
| 快照 hash 含 published_at | hash 只算 format/policy/pools/items；内容相同复用旧快照 | 低：只影响快照行数，不影响抽取 |
| 每次抽奖查 information_schema | Health 缓存 5 分钟；迁移/升级后删缓存 | 低：最坏 5 分钟内表引擎变化被延迟发现 |
| 前台 nonce 过期 | GET /config 页面加载刷新；403 重取一次 | 低 |
| 重复提交新 UUID | 同一次请求复用 UUID；网络失败重试同一 UUID | 低：服务端幂等已保证 |
| 棋盘拖拽只支持鼠标 | Pointer Events | 低：只改后台编辑器 |
| 模板函数无守卫 | 移入类方法；保留的函数加 function_exists | 低 |
| 缺依赖不可见 | Health 卡逐项检查 | 低 |
| 主题耦合分散 | Theme_Assets 薄包装（只转发） | 低：不改语义 |

### 11.3 明确不修

| 项 | 理由 |
|---|---|
| fallback_item_id / conflict_policy 死字段 | 不实现冲突退款；保持 schema 与快照兼容，文档标注 |
| pity_before/pity_after/guarantee_* 空列 | 保底系统已退休；保留列避免重建 requests 表 |
| coupon_pending/coupon_ready 残留枚举 | 只影响展示统计口径；不在本轮改状态机 |
| move/teleport 只触发一跳 | 保留实际行为；若产品要链式效果，另立需求与仿真验证 |
| OCP 依赖 | 不降级；生产已装 Object Cache Pro；后续可做适配器 |
| WP-Cron hourly | 保留 worker；用系统 cron 兜底，不换 Action Scheduler |
| 历史数据归档 | 记录增长风险；后续版本做月度归档 |
| 前台暗色/i18n/a11y 全量 | 做结果弹窗焦点/Esc、游戏 tab 键盘与「直接揭晓」；暗色模式与完整 i18n 留到下一轮 |

### 11.4 RNG 文案

对外只说：每次结算写入可独立复算的 HMAC 承诺证明，站方无法事后挑选结果；**不**说「对掌握站点 salt 的人也不可预测」。种子是 HMAC(site salt)，掌握 salt 者可预测。这是原实现的真实语义，迁移不改算法，只改文档措辞。

### 11.5 棋盘效果链

原 resolve_effects 每次只处理一格即 break，move/teleport 后不触发落点；注释里的「效果链」与实际行为不完全一致。本次**保留实际行为**（一跳），并在运维手册写明；若确认要链式，必须单独做仿真与返还率复测，不能随迁移顺手改。

## 12. 分阶段实施

> 工期为参考，不含评审与返工；每阶段结束都可以停在可回滚状态。

| 阶段 | 内容 | 交付 | 退出标准 |
|---|---|---|---|
| P0 准备 | 备份、staging 拷贝、迁移 dry-run、配置快照、切换检查单 | 备份文件、dry-run 日志、检查单 | 备份可恢复；dry-run 16 表计划正确；检查单评审通过 |
| P1 内核 02 化 | Support/Repositories/Services、Engine 拆分、Legacy_Migration、Health、Theme_Assets | PHP 类、单测、WP-CLI verify | 无 static/global；单测全绿；PHPStan/PHPCS 0；staging 只读+试抽/发奖/对账通过 |
| P2 后台 | Settings + 3 payload + REST + 3 React 页（lottery-center/pools/records）+ 契约测试 | 3 个页面、18 条 STRICT | 保存/弹窗/分页/冲突/1440/390 通过；控制台 0 error |
| P3 前台 | PHP 壳 + React 岛、独立 bundle、REST page/config/records/draw/claim、用户中心一个页签（PHP 首屏）、预览/nonce | 前台 React 页、用户中心页、frontend bundle | 三玩法/领取/记录/预览/限流通过；1440/390；包体 ≤80KB gzip；控制台 0 error；网络面板无 admin-ajax |
| P4 切换 | 停旧插件 → 改名 → 重录配置 → 发快照 → 开活动 | 切换记录、verify 输出 | 行数一致；试抽/发奖/台账/审计一致 |
| P5 观察 | 72 小时观察、卸载旧插件、清理旧资源、更新文档 | 观察报告、运维手册 | 无 fatal/warning；回滚窗口关闭 |

> P1 从原来的 3–5 人日涨到 **24–54 人日（预期 39，5–8 周）**；原 P6 已合并进 P1，不设后置重构阶段。

### 12.0 工作顺序与地基（先做哪一步）

总顺序：P0 冻结现场 → P1 地基 → P1 Gate → P2 后台 → P2 Gate → P3 前台 → P3 Gate → P4 切换 → P5 观察。

地基不是先写 13 个服务，而是先把行为和数据库边界固定住；UI、表改名、REST 都不在地基里。P1 拆成 6 步：

| 步骤 | 做什么 | 退出条件 |
|---|---|---|
| P1.0 行为基线 | staging 历史库跑旧插件；固定 salt/时钟/UUID；覆盖功能矩阵、并发、领取/发奖/退款 | 18+ 场景可重复，旧结果可回放 |
| P1.1 数据网关 | Schema 16 表、7 个仓储、Clock/Random/Transaction/Admission_Store 真假日实现 | 服务无 SQL；表名只从 Schema 出 |
| P1.2 纯服务 | Rng、Board_Simulator、Economics、Defaults | 同输入同输出，不依赖 WP/DB |
| P1.3 有状态服务 | Audit/Budget/Grant/Snapshot/Prize/Board/Admission/Activity/Draw；先做免费轮盘单抽，再铺付费/刮卡/骰子/领取 | 事务/锁序/RNG/预算/发奖不变；切片对账通过 |
| P1.4 装配运维 | Context、Module（cron/CLI 非 UI 钩子）、Health、CLI、Legacy_Migration；不写 Admin/REST/React | verify 能对 16 表/快照/棋盘/悬空引用出结论 |
| P1.5 Staging 集成 | 只读 → 免费/付费试抽 → worker → 退款重试 → 并发/幂等 → 对账 → 正反向 RENAME | 见 P1 Gate |

P1 Gate（P4 门禁，全部满足才进 P2）：

1. 单测：纯服务 + Settings 全绿；Draw 分支用假依赖覆盖；payload 契约留到 P2。
2. 静态：P1 范围 composer test/phpstan/lint 0 error；服务/仓储无 global/get_option/ZSE。
3. 数据：verify 16/16、行数/ID 与 manifest 一致、InnoDB、悬空 0、快照有效、棋盘 ready。
4. 行为：功能矩阵全过；免费/付费/预算拒绝/库存 0/重复 UUID/并发/领取/发奖重试/预览 403/nonce 过期；账实一致。
5. 恢复：正向 RENAME 新插件读；反向 RENAME 旧插件读；新写入不丢。

注意：P1 只交付内核和 CLI；Admin/REST/Frontend/React 到 P2/P3。不要用后台能点代替账实核对。

后续：

- P2 后台：lottery 模块 + 3 payload + 3 island + 18 路由 + 3 React 页 + 契约测试；先 settings/奖池/记录，棋盘最后。
- P3 前台：PHP 壳 + React 岛（唯一路径）+ REST + 用户中心一个 PHP 页签（beta-152 收敛）；P3 约 16/26/38 人日。
- P4 切换：维护窗口；P1+P2+P3 全绿才开窗；窗口内不改代码。
- P5 观察：72 小时无 fatal/warning；之后卸载旧插件、清理资源、更新文档。

### 12.1 P0 细节

1. `mysqldump` 16 张表 + wp_options 中 zse_options 与 20 个 zse_lottery_* option。
2. staging 用生产备份恢复一份库；在 staging 演练 RENAME、verify、回滚。
3. 记录 16 表行数、MAX(id)、CHECK TABLE、当前快照 ID/hash。
4. 导出旧设置：`wp option get zse_options --format=json`。
5. 确认 staging 与生产 PHP/WP/MariaDB 版本一致。

### 12.2 P1 细节

- 顺序按 §12.0 的 P1.0–P1.5；P1 只到内核/Context/Module/Health/CLI，Admin/REST/Frontend 的页面和 React 在 P2/P3 实现。
- 所有服务构造注入；服务/仓储里不出现 `global $wpdb`、`get_option()`、`add_action()`、`ZSE_*`。
- Draw_Service 保留原事务顺序/锁序/RNG/预算/发奖；只改依赖来源，不改算法。
- 每完成一组跑单测；staging 用历史库跑只读，再跑免费/付费试抽、发奖、失败重试、对账。
- 新增 `wp sakura-lottery verify`；P1 出口见 §3.8.6。
- 工期：24–54 人日（预期 39，5–8 周），不含 P2/P3。

### 12.3 P2 细节

- 先写 3 个 Payload 与 3 个 island 视图，确认六键/骨架/路由；再写 React。
- 页面 1 先做 settings，页面 2 先做奖池，页面 3 先做记录；棋盘最后。
- 每页完成即跑契约测试与 1440/390，不攒到最后。

### 12.4 P4 切换窗口步骤

1. 公告/维护提示；确认无在途抽奖。
2. 旧插件设置 lottery_enabled=0。
3. 停用旧插件（不卸载）。
4. 备份 16 表 + options（切换前最后一次）。
5. 部署新代码；触发 Activation（访问 admin 或 `wp sakura-lottery migrate`）。
6. `wp sakura-lottery verify` 全绿。
7. 按 5.6 重录 43 字段；保存每卡；确认快照。
8. `wp sakura-lottery economics` 通过；开活动。
9. 管理员试抽免费/付费各一次；普通测试账号试抽一次；检查 requests/events/audit/budget。
10. 观察 30 分钟，确认无 fatal/warning。

### 12.5 P3 细节

- 先搭 PHP 壳 + bootstrap + 独立 bundle，确认 React 挂载/骨架/失败态；再逐玩法移植动画；最后接 REST page/config/records/draw/claim。
- 用户中心不 React 化，保持 PHP 首屏 + 小脚本；P4 再评估。
- 每个玩法完成即与旧版并排对照（转盘角度、刮卡揭示、骰子路径、结果弹窗），不攒到最后。
- 每次构建记录 raw/gzip；超过 80KB 先查重复依赖与未 tree-shake，再决定拆包。

## 13. 验证与验收

### 13.1 静态检查

P1 只跑内核路径；下面的 payload/前台文件在 P2/P3 出现后再纳入。

```bash
php -l src/Zibll/Lottery_Payload.php src/Zibll/Lottery/*.php
php -l src/Zibll/Lottery/Support/*.php src/Zibll/Lottery/Repositories/*.php src/Zibll/Lottery/Services/*.php src/Zibll/Lottery/Rest/*.php
grep -R "global \$wpdb" src/Zibll/Lottery/Services src/Zibll/Lottery/Repositories && exit 1 || true
grep -R "get_option(" src/Zibll/Lottery/Services src/Zibll/Lottery/Repositories && exit 1 || true
composer test
composer phpstan
composer lint:strict
composer lint:compat
node --check assets/frontend/lottery.js
git diff --check
npm run build   # 必须更新并提交 admin-app.js 与 frontend/lottery.js
stat -c%s assets/frontend/lottery.js
gzip -c assets/frontend/lottery.js | wc -c   # 目标 ≤80KB
```

### 13.2 契约测试

- PageContractTest：18 条路由；三条新路由 STRICT。
- 逐条断言：payload 六键齐全；cards 非空有序且每项有 id；rest.url/nonce/refresh 非空；无 config 与未登记顶层键。
- 额外检查：page.id 等于路由 id；page.island=true；skeleton.cards 与 Layout 顺序一致；strings 含 close/dismiss/closeIcon/mascot。

### 13.3 数据验收

| 检查 | 命令/方法 | 通过 |
|---|---|---|
| 表齐全 | wp sakura-lottery verify | 16/16 |
| 行数一致 | verify 对比 manifest | 逐表相等 |
| 引擎 | verify | 全 InnoDB |
| 悬空引用 | verify SQL | 0 |
| 快照 | verify | current_snapshot 有效 |
| 棋盘 | verify | hash 结构 ready |
| 旧活表 | SHOW TABLES | 16 张旧活表 0 张（退休表可残留） |

### 13.4 功能矩阵

| 场景 | 预期 |
|---|---|
| 活动关闭/未开始/已结束/维护 | draw 返回对应 code；不扣费 |
| 免费次数内 | cost none；daily.free_used+1 |
| 免费次数用完、付费抽奖 | 扣积分/余额；cost_status=deducted |
| 预算 0 | 抽中该类奖 fail closed；不扣费、不计次数 |
| 预算耗尽 | 同上；审计 reserve_budget 失败 |
| 每日中奖上限 | 超过后拒绝；不扣费 |
| 同一 UUID 重放 | 返回同一结果；replayed=true；不重复扣费 |
| 并发双击同一 UUID | 只结算一次 |
| 库存 0 | 该档退出候选；权重归一到其他档 |
| 卡密库存 0 | 卡密奖退出；不 fatal |
| 实物中奖 | pending_claim；提交领取后 claim_submitted |
| 虚拟中奖 | manual_pending；管理员 fulfilled |
| 预览模式 | draw 403 preview；无新行 |
| 未登录 | 401 login_required |
| 主题缺失 | 页签 gate 锁定；draw 不可用 |
| OCP 缺失 | admission_unavailable；健康卡红字 |
| worker | pending→delivered；失败重试；attempt≥5 failed_terminal |

### 13.5 并发与幂等

- 两个并发请求同一 UUID：一个结算，另一个重放；requests 只有一行。
- 两个并发请求不同 UUID：admission 的 2 秒/分钟/并发租约限制；用户行锁串行；不超发。
- 两个管理员同时保存奖池：后保存者 baseline 409；不覆盖前者。
- 两个管理员同时保存设置：后写覆盖；响应回显最新值（设置无 baseline）。

### 13.6 浏览器验收

- 1440 与 390：无页面横溢；卡片顺序与 Layout 一致；表格窄屏堆叠。
- 保存：不刷新、scrollY 不变、卡片几何不变、Prompt 出现、关闭后焦点回保存按钮。
- 奖池：新增/编辑/删除/启停/保存草稿/409 冲突/重新载入。
- 棋盘：改格数/效果/外观/动效/保存/仿真。
- 记录：筛选/分页/详情/人工处理；审计：筛选/分页/上下文。
- 控制台 0 error / 0 warning；网络面板只有预期的 REST 请求。
- 前台：骨架→React 无明显 CLS；三玩法/领取/记录/预览；网络面板只有 `/lottery/*` REST；无 admin-ajax。
- 前台 bundle：`stat` + `gzip -c | wc -c` ≤80KB；脚本 404/JSON 损坏时显示失败态。
- 用户中心：一个「抽奖中心」页签正常（PHP 首屏），CSS 不被前台 React 样式污染。

### 13.7 切换检查单

**切换前**

- [ ] 16 表 + options 备份完成，恢复演练通过
- [ ] 旧插件已停用；无在途抽奖
- [ ] staging 演练 RENAME/verify/回滚通过
- [ ] 旧设置已导出；43 字段重录清单准备好
- [ ] 新代码已部署；`wp sakura-lottery migrate --dry-run` 输出正确
- [ ] 维护窗口与回滚负责人确认

**切换中**

- [ ] 旧插件 lottery_enabled=0
- [ ] 停用旧插件
- [ ] 执行 migrate；检查 migration_state
- [ ] verify 全绿
- [ ] 重录设置；保存四卡；快照版本 +1
- [ ] economics 通过
- [ ] 开活动；试抽免费/付费/骰子各一次
- [ ] 检查四张表新行、资产变化、审计

**切换后**

- [ ] 30 分钟无 fatal/warning
- [ ] 前台页面/用户中心正常
- [ ] draw/claim 正常；nonce 刷新正常
- [ ] 旧插件保持停用 72 小时
- [ ] 观察期后卸载旧插件；清理旧资源/option

### 13.8 回滚演练

1. 在 staging 制造 3 条新请求、1 条领取、1 条审计。
2. 反向 RENAME；启用旧插件。
3. 旧插件能看到这 3 条新请求；前台抽奖正常。
4. 再次正向 RENAME；新插件能看到同样数据。
5. 记录演练耗时与失败点。

## 14. 风险与回滚

| 风险 | 概率 | 影响 | 缓解 |
|---|---|---|---|
| 旧插件仍启用，改名后重建旧表 | 中 | 高 | 切换前停用；migrate 复查 active 并拒绝 |
| 任意新表已存在（上次半迁移） | 低 | 高 | abort + migration_state=conflict；人工比对后处理 |
| RENAME 在旧 MariaDB 非原子 | 低 | 高 | 生产 MariaDB 12；失败不逐张重试，直接回滚 |
| 内核 02 重构回归 | 中 | 高 | characterization tests；staging 试抽/发奖/对账；P1 出口门禁；P4 窗口不改代码 |
| 配置重置后预算/费用填错 | 中 | 高 | 默认预算 0；economics 通过才开活动；双人复核 |
| 快照发布失败 | 中 | 中 | 设置仍保存；notice=warn；健康卡红字；重试 |
| 全页缓存导致 nonce 过期 | 中 | 中 | /config 刷新；403 重试一次 |
| OCP 不可用导致全部抽奖拒绝 | 低 | 高 | 健康卡检查；切换前确认 |
| 前台 React 回归/包体 | 中 | 中 | 独立 bundle；保留 CSS 视觉、类名改 `sakura-lottery-*`；逐玩法对照；包体预算；staging 验收 |
| 前台 bundle 404/旧缓存 | 中 | 高 | 产物提交；版本串是**内容 md5**（`Page_Assets::group_version()`），不是 mtime；部署检查新产物是否被引用；骨架失败态 |
| 用户中心仍 PHP 与主页面不一致 | 低 | 低 | P3 明确边界；数据同 Service；P4 再评估 React 化 |
| 发奖 worker 不触发 | 中 | 中 | hourly WP-Cron + 系统 cron 兜底；健康卡 next_run |
| 记录/事件表膨胀 | 高 | 低 | 健康卡行数；运维手册月度归档；后续版本自动清理 |
| 回滚后新写入丢失 | 低 | 高 | 反向 RENAME 保留新行；观察期不卸载旧插件 |

**回滚触发条件**：切换后 30 分钟内出现 fatal、抽奖无法结算、资产台账不一致、或前台页面不可用。回滚步骤见 §4.8；回滚是整包恢复旧插件与旧表，不是在新插件内切回 PHP 模板。

## 15. 交付物与下一步

本轮交付：

1. 本设计文档（docs/plans/2026-11-28-lottery-migration-design.md）。
2. 迁移检查单（§13.7）与回滚演练记录模板（§13.8）。
3. 实施顺序：P1 内核 02 化 → P2 后台 → P3 前台 → P4 切换 → P5 收尾；原 P6 合并进 P1。
4. P1 交付物：Support/Repositories/Services + 单测 + `wp sakura-lottery verify`；P1 约 24–54 人日（预期 39，5–8 周）。
5. P3 交付物：assets/frontend/lottery.js（独立 React bundle）+ assets/frontend/src/lottery/ 源码；用户中心保持 PHP，beta-152 起为 `lottery-center.css/.js`。

实现阶段不在本轮范围；开始实现时按 P1 先建分支，每个阶段单独提交，产物 `assets/ui/dist/admin-app.js` 与 `assets/frontend/lottery.js` 都必须提交。

## 附录 A　源类 → 目标类

| 源 | 目标 |
|---|---|
| ZSE_Lottery | ...\Lottery\Module + ...\Lottery\Context |
| ZSE_Lottery_DB | ...\Lottery\Schema + ...\Lottery\Repositories\* |
| ZSE_Lottery_Service | ...\Lottery\Services\Draw_Service + Activity_Service |
| ZSE_Lottery_Engine | ...\Services\Snapshot_Service / Prize_Service / Budget_Service / Rng_Service / Grant_Service / Audit_Service / Disclosure_Service |
| ZSE_Lottery_Board | ...\Services\Board_Service + Board_Simulator |
| ZSE_Lottery_Admission | ...\Services\Admission_Service |
| ZSE_Lottery_Defaults | ...\Services\Defaults_Service + Economics_Service |
| ZSE_Lottery_Migration | ...\Lottery\Legacy_Migration（只保留改名/版本映射） |
| ZSE_Lottery_Frontend | ...\Lottery\Frontend |
| ZSE_Lottery_Admin | ...\Lottery\Admin_Module + Zibll\Lottery_*_Payload + Lottery\Rest\* |
| template-lottery.php | includes/views/lottery-page.php |
| lottery.js | assets/frontend/src/lottery/ → assets/frontend/lottery.js（React 重写） |
| lottery.css | assets/frontend/lottery.css（类名改 sakura-lottery-*） |

## 附录 B　参考文件

- 旧插件运维手册：/path/to/wordpress/wp-content/plugins/zibll-site-enhance/docs/lottery-operations.md
- 旧插件 schema：inc/modules/lottery/schema-engine.sql（11 张）+ class-zse-lottery-db.php:68-186（5 张）
- 旧插件设置：inc/options-lottery.php:288-801
- 旧插件后台：inc/modules/lottery/class-zse-lottery-admin.php
- 旧插件前台：inc/modules/lottery/class-zse-lottery-frontend.php + template-lottery.php
- 樱花工具箱页面契约：docs/开发规则/14-后台页面契约.md
- 樱花工具箱 React 规范：docs/开发规则/12-React代码规范.md
- 樱花工具箱后台 UI：docs/开发规则/03-后台UI.md
- 樱花工具箱数据规范：docs/开发规则/04-数据与存储.md
- 樱花工具箱装配：docs/开发规则/01-架构与装配.md、02-新增功能.md
