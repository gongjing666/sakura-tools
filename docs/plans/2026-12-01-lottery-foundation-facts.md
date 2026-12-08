# 抽奖中心迁移 · 地基事实清单（实测）

> 状态：地基会话，不进入迁移实现
> 日期：2026-12-01
> 证据环境：demo.example.com（生产 www.example.com 未做任何写入）
> 方法：代码静态阅读 + demo 运行时实测 + 数据库查询；设计文档《2026-11-28-lottery-migration-design.md》只作对照，不当作事实来源

## 0. 结论

1. demo 站已具备三件套：子比主题 9.2 + 子比增强 2.66.1 + 樱花工具箱 1.31.4，三者同站运行无函数/类名冲突（78 个 zse_ 函数 vs 4683 个 sakura 函数，交集为空）。
2. 抽奖模块在 demo 上可用：16 张表全 InnoDB、后台 8 个分区、前台 /lucky、用户中心 2 个 tab、draw/claim 匿名 401。
3. 设计文档 §2 的静态扫描在「文件行数、16 张表 / 16 个唯一键、43 个设置键、8 个后台分区、前台入口」上准确。
4. 但文档有一部分需要按实测修正，集中在 option 数量、卸载清理清单、demo 配置值与若干行为细节，见 §6。
5. 生产零改动：本会话开始（09:00）后，生产目录 0 个文件变更（find -newermt 计数 0）。

## 1. 环境

| 项 | 生产 www.example.com | 演示 demo.example.com |
|---|---|---|
| WordPress | 7.1.5 | 7.1.5 |
| PHP | 8.4.28 | 8.4.28 |
| MariaDB | 12.3.2 | 12.3.2 |
| 主题 | zibll 9.2（启用） | zibll 9.2（启用） |
| 樱花工具箱 | 1.31.4（启用） | 1.31.4（启用） |
| 子比增强 | 2.66.1（启用） | 2.66.1（本会话启用） |
| 站点根 | /path/to/wordpress | /path/to/demo-wordpress |
| 数据库 | （未访问） | demo，前缀 wp_ |

- demo 另启用 Object Cache Pro 1.26.1、Query Monitor 4.1.2；object-cache.php dropin 在位。
- 本会话对 demo 的唯一写操作：wp plugin activate zibll-site-enhance（09:12 左右）；未改任何代码、未改设置。
- 启用前备份：/path/to/backups/demo-db-20261201-091034.sql（653,277 字节）。
- 生产只做了只读命令（grep/ls/stat/find），未跑 wp-cli、未连生产库。

## 2. demo 运行时基线

### 2.1 表

- wp_zse_% 共 20 张：16 张抽奖表 + comment_digest、email_outbox、private_message_idempotency、realtime_outbox。
- 16 张抽奖表全部 InnoDB，共 16 个唯一键，与文档 §2.2 的清单一一对应：

| 表（去前缀） | 行数 | 关键唯一键 |
|---|---:|---|
| requests | 0 | request_uuid |
| daily | 0 | user_day_game |
| claims | 0 | request_id |
| audit | 2 | — |
| states | 0 | user_game |
| campaigns | 1 | campaign_key |
| prize_catalog | 16 | prize_key |
| pools | 2 | campaign_pool |
| inventory_buckets | 16 | campaign_inventory |
| pool_items | 16 | pool_item_key |
| probability_snapshots | 3 | campaign_version、snapshot_hash |
| budget_counters | 0 | campaign_period_asset |
| grants | 0 | idempotency_key |
| request_events | 0 | request_sequence |
| boards | 1 | campaign_board |
| board_tiles | 12 | board_tile |

完整 DDL 基线：docs/plans/fixtures/2026-12-01-zse-lottery-schema.sql（16 张表，SHOW CREATE TABLE 原样导出）。建表来源：5 张由 class-zse-lottery-db.php:67-186 内联 dbDelta，11 张来自 schema-engine.sql（:226 要求恰好 11 条 CREATE）。

### 2.2 配置

- 设置容器：zse_options，其中 lottery_* 键 43 个，与文档 §5.2 的键名完全一致。
- 独立 option（DB 实测 11 个）：zse_lottery_db_version(2.4.1)、asset_meta_cleanup_version、board_hash_version、defaults_version、page_template_version、phase1b_migration_state、phase1b_migration_version、pity_retired_version、prize_tier_retired_version、proof_gap_annotated、user_center_routes_version。
- 代码里能写出的 option 名正好也是这 11 个加若干错误键；文档「约 20 个」偏多（见 §6 D1）。
- demo 当前值：lottery_enabled=0、wheel/scratch/dice_enabled=1、cost_type=points、wheel_cost=10、budget_daily_points=20000、budget_daily_balance=300。
- 注意：20000/300 **就是代码默认值**（options-lottery.php:768/780），不是从生产拷来的；文档 §5.2/§5.3 说「默认 0」是错的（见 §6 D3）。

### 2.3 业务状态

- campaign：id=1，campaign_key=main，status=active，current_snapshot_id=3。
- 奖池：wheel/scratch 各一条；pool_items 16 条（示例权重 653/150/50/2/90…）。
- 棋盘：boards 1 条、board_tiles 12 格。
- cron：zse_lottery_process_grants，hourly，启用后已重排（观测时 next≈9 分钟）。

### 2.4 前台

- 页面：page_id=99「幸运游乐场」，_wp_page_template=zse-lottery-center.php，固定链接 https://demo.example.com/lucky。
- 匿名访问 /lucky：HTTP 200，72,028 字节；body class 含 page-template-zse-lottery-center。
- 根节点：<main id='zse-lottery-page' class='container zse-lottery-page' data-preview='0' data-activity-open='0'>。
- 内联配置 var zseLottery = {...}，键为 ajaxUrl/nonce/claimNonce/loggedIn/preview/activityOpen/playerAvatarUrl/scratchRevealPercent/animation/labels；没有 settings/prizes 大对象。
- 静态 HTML 中 class 属性含 zse- 的片段 156 处（文档的 192 是浏览器 DOM 口径，两者不冲突）。
- 资源：CSS <link id='zse-lottery-css' href='.../assets/css/lottery.css?ver=2.66.1.1785312066'>（第 34 行）；JS assets/js/lottery.js?ver=2.66.1.1791200293，注册时声明 jquery 依赖。
- 用户中心 /user/：两个 tab「抽奖记录」「我的奖品」均存在（登录态实测）。
- draw/claim 匿名 POST：{"success":false,"data":{"code":"login_required"}}，HTTP 401。

### 2.5 日志

- demo debug.log 中 12-01 只有邮件模块 open_basedir 告警（/path/to/.zse-email-secrets/... 不在白名单），与抽奖无关；抽奖加载/页面/后台均无新增 fatal/warning。

## 3. 主题事实（zibll 9.2）

- style.css：Theme Name: 子比主题，Version: 9.2，Requires PHP: 7.0-8.5。
- 抽奖依赖的 4 个资产函数（增量语义，不是设绝对值）：

| 函数 | 位置 | 行为要点 |
|---|---|---|
| zibpay_get_user_points($user_id=0) | zibpay/functions/zibpay-points.php:19 | 读 usermeta points，返回 int |
| zibpay_get_user_balance($user_id) | zibpay/functions/zibpay-balance.php:19 | 读 usermeta balance，返回两位小数 float |
| zibpay_update_user_points($user_id,$data) | zibpay/functions/zibpay-points.php:88 | data.value 正负增量；整数；账变记录最多 50 条 |
| zibpay_update_user_balance($user_id,$data) | zibpay/functions/zibpay-balance.php:100 | data.value 正负增量；两位小数；账变记录最多 50 条 |

- 卡密表：zibpay/class/card-pass.php，表名 {prefix}zibpay_card_password，字段 id, card, password, type, post_id, order_num, create_time, modified_time, status, meta, other，索引 card/password/type/status/other。
- 用户中心钩子（主题原文拼写）：user_ctnter_main_tabs_array（zibpay-user.php:188 等）、main_user_tab_content_{key}（vip/order/income/rebate/balance/msg…）。
- 「加载更多」分页：zib_get_ajax_next_paginate()，inc/functions/functions.php:2108。
- 页面模板机制：主题支持 theme_page_templates + template_include；抽奖页模板由插件注册，主题只提供 header/footer。
- /lucky 页面不加载主题 Vue（页面脚本只有 lottery.js 与主题基础脚本）。



### 3.1 主题侧关键陷阱（迁移必须处理）

1. zibpay_get_user_balance($user_id) 没有默认参数（zibpay-balance.php:19），points 版才有 $user_id=0。迁移后的 Theme_Assets 必须显式传 user_id，不能无参调用（PHP 8 会 ArgumentCountError）。
2. 卡密表只在后台 admin_head 建表（zibpay/functions.php:54-58 → ZibCardPass::create_db，class/card-pass.php:26-62，11 字段 + 7 索引，InnoDB）。全新环境前台/CLI 不会建表；插件结算前的引擎校验遇到缺表会跳过（service.php:1164），不 fatal，但卡密奖会不可用。迁移后健康卡要检查这张表。
3. 用户中心 rewrite 只认纯字母：{slug}/([A-Za-z]+)（user/user.php:76-77）；插件的 lottery_records / lottery_prizes 带下划线，必须自己 add_rewrite_rule（frontend.php:62）并 flush（:74）。迁移后照旧。
4. 用户中心只有当前激活 tab 会执行 main_user_tab_content_{key}；非激活 tab 只输出 ajax 触发链接（functions.php:2627）。插件 tab 内容必须支持整页回取（P3 仍 PHP 的原因之一）。
5. 主题不注册 theme_page_templates，也没有 template_include；pages/*.php 是 WP 原生页面模板（Template name 头）。抽奖页的虚拟 slug zse-lottery-center.php 完全由插件注册（frontend.php:21,84-87）并以 template_include 99 接管（:95-97）。
6. /lucky 不加载 Vue：模板无 .vue-mount，插件只入队 jquery + lottery.js（frontend.php:166）；petite-vue 只在商城 .vue-mount 场景加载。主题的 vue.global.min.js 等资产在 PHP 中零引用（遗留）。
7. 主题 1480 个文件 mtime 全为 2026-11-24 12:48（整份部署副本），不能据此判断单文件是否被改；demo 与生产同为 9.2，但本次未做文件级差异比对。
8. 4 个资产函数都是全局函数（无命名空间、无类包装），function_exists 可直接检测。


## 4. 子比增强插件抽奖模块事实（v2.66.1）

### 4.1 规模

| 文件 | 行数 |
|---|---:|
| inc/modules/class-zse-lottery.php | 185 |
| lottery/class-zse-lottery-db.php | 744 |
| lottery/class-zse-lottery-service.php | 1694 |
| lottery/class-zse-lottery-engine.php | 1198 |
| lottery/class-zse-lottery-board.php | 805 |
| lottery/class-zse-lottery-admission.php | 315 |
| lottery/class-zse-lottery-defaults.php | 1048 |
| lottery/class-zse-lottery-migration.php | 743 |
| lottery/class-zse-lottery-admin.php | 2401 |
| lottery/class-zse-lottery-frontend.php | 684 |
| lottery/template-lottery.php | 451 |
| lottery/schema-engine.sql | 164 |
| inc/options-lottery.php | 830 |
| assets/js/lottery.js | 1333 |
| assets/js/lottery-admin.js | 1171 |

PHP 合计 10,083 行（含入口 185）。CSS：assets/css/lottery.css 25,208 B、lottery-user-center.css 4,711 B。



### 4.2 钩子面（入口类没有 register_hooks）

- 入口类 ZSE_Lottery 没有 register_hooks 方法；class-zse-lottery.php:185 直接执行 ZSE_Lottery::init()，即 **include 即挂钩**，不能「只 require 不挂钩」。
- ZSE_Lottery::init() 注册 7 个：admin_init 2 DB::maybe_upgrade、3 Migration::maybe_migrate_admin、4 Migration::cleanup_duplicate_asset_meta、5 retire_pity_system、6 retire_prize_tier；init 1 Board::maybe_migrate_snapshot_hashes；init 99 migrate_to_page_template。
- 全模块共 36 个 add_action/add_filter（含带显式优先级的 10 个）。
- 前台（frontend.php:30-45）：theme_page_templates、template_include(99)、pre_get_document_title、init 8 register_user_center_routes、init 99 maybe_flush_user_center_routes、wp_enqueue_scripts、wp_ajax(_nopriv)_zse_lottery_draw|claim、user_ctnter_main_tabs_array、main_user_tab_content_lottery_records|lottery_prizes、zib_user_center_page_sidebar_button_1_args。
- 后台（admin.php:26-36，11 个）：admin_post_zse_lottery_save_prize|toggle_prize|update_record|save_board；wp_ajax_zse_lottery_admin_section|admin_detail|save_prize|save_pool_draft|toggle_prize|update_record|save_board。
- CSF 保存：csf_zse_options_save（filter 20）、csf_zse_options_save_after（action 20）——保存任一分区会补 43 键并可能触发 publish_snapshot（options-lottery.php:196-224）。
- 发奖：add_action(zse_lottery_process_grants, process_grants)，wp_schedule_event(time()+60, hourly, ...)（engine.php:29/39）。
- 后台**没有任何 REST 路由**；全部写操作走 admin_post/admin-ajax（文档 §7 的 REST 是全新设计，不是搬）。

### 4.3 生命周期

| 阶段 | 实际行为 |
|---|---|
| 激活 | DB::install()（5 内联 + 11 SQL）→ 棋盘哈希迁移 → schedule_worker → 默认奖池播种 → delete_option(rewrite_version) → flush_rewrite_rules(false)；主文件另删 zse_db_version、zse_outbox_cron_scheduled |
| 停用 | 只清实时消息/评论优化/邮件队列；不清抽奖 cron、不清抽奖 option |
| 卸载 | 清 22 个表名（含 2 张退休表）+ 一批 option；cron 清单（uninstall.php:27-33）**漏** zse_lottery_process_grants；漏 7 个抽奖 option（见 §4.4 #2） |

### 4.4 文档 §2.9 缺陷逐条复核（10/10 代码确认存在）

| # | 文档结论 | 实测 | 证据 |
|---:|---|---|---|
| 1 | 停用/卸载不清 cron | 确认。停用期间 cron 仍在（启用前观测到 next≈10 分钟）；deactivate 无 lottery 分支；卸载 cron 清单也漏 | class-zse-lottery.php:231-256、uninstall.php:27-33 |
| 2 | 卸载漏 7 个抽奖 option | 确认，正好 7 个：defaults_version、proof_gap_annotated、schema_error、snapshot_error、board_hash_migration_error、pity_retirement_error、prize_tier_retirement_error（phase1a_* 只删不写，不算） | uninstall.php:105-130 对比代码 |
| 3 | 预览模式服务端不校验 | 确认。preview 只进 HTML/JS 配置与提示文案，draw 路径无校验 | frontend.php:163/172-173；service 无 preview |
| 4 | 快照 hash 含 published_at | 确认。hash 输入含 published_at => current_time('mysql') | engine.php:96-115 |
| 5 | 每次抽奖查 information_schema | 确认。结算前查 information_schema.TABLES 校验表引擎，无缓存 | service.php:1159-1196（调用点 :557） |
| 6 | nonce 写死在页面 HTML | 确认。zseLottery.nonce/claimNonce 内联 | frontend.php:172-173 |
| 7 | 重复提交生成新 UUID | 确认。每次点击调用 uuid()，失败不重试同一 UUID | lottery.js:132、1220 |
| 8 | 棋盘拖拽只绑 mousedown | 确认。把手只绑 mousedown，无 pointerdown/touchstart | lottery-admin.js:840、842 |
| 9 | 模板底部 7 个函数无 function_exists | 确认。模板 7 个顶层函数，仅 1 处 function_exists | template-lottery.php |
| 10 | fallback/conflict/pity 列保留 | 确认。requests 表含 pity_before/after、guarantee_before/after 等空列 | 表结构 |

补充（文档未写）：

- lottery.js 是 (function($){...})(jQuery) 包裹并声明 jquery 依赖——**运行时需要 jQuery 存在**，只是 0 处调用 jQuery API。迁移到 React 后依赖消失。
- 主题用户中心 rewrite 只认纯字母；插件自己的 rewrite 只有 1 条（带 |），不是两条（frontend.php:62）。
- 两张退休表不是「可能仍在」：迁移成功会 DROP zse_lottery_prizes（migration.php:400），pity 表也一次性 DROP（class-zse-lottery.php:171-172）。迁移前置检查要按「可能不存在」写。
- i18n 为零：没有 load_plugin_textdomain，全部中文硬编码（迁移时要进 __()）。
- zse_lottery_preview 是 GET 参数，不是 option。
- 插件激活会顺带删主插件的 zse_db_version 与 zse_outbox_cron_scheduled（主文件 :112-113）。

## 5. 樱花工具箱事实（1.31.4）

- 版本三处一致：sakura-tools.php 头 1.31.4、SAKURA_TOOLS_VERSION 1.31.4、readme.txt Stable tag 1.31.4；git main 在 c5a567f，工作区干净。
- 后台模块 5 个（Registry::modules，src/Admin/Registry.php:41）：

| module | slug | caps | tabs |
|---|---|---|---|
| system | sakura-tools | manage_options | settings |
| image | sakura-tools-image | manage_options | rules/thumb/backup/stats |
| storage | sakura-tools-storage | manage_options | connection/sync/queue/rewrite/cost |
| files | sakura-tools-files | review | settings/review/log/zibll |
| zibll | sakura-tools-zibll | manage_options | performance |

- 路由 15 条（App_Manifest::ROUTES），Layout::PAGES 也是 15 页；契约测试 STRICT 15 条、assertCount(15)（tests/Admin/PageContractTest.php:32/95）。
- 后台 React 产物唯一：assets/ui/dist/admin-app.js（518,845 B）；仓库没有 assets/frontend/ 目录。
- 资源顺序（Page_Assets::enqueue，:47）：tokens → base → components → pages/{module}.css，再补 App_Manifest::styles() 的共享页样式；并把所有路由可能用到的页 CSS 预入队（:109-120）。
- 版本串 **不是** mtime，而是「版本号 + 内容 md5 前 12 位」（Page_Assets:273-297；注释说明 CDN 30 天缓存需要内容哈希）。
- 数据：25 张自定义表 = sio_sync_ 6 + sufm_ 16 + sio_s3_deletes/sio_s3_upload_events 2 + sio_url_rewrites 1。
- option：主体 sakura_imgopt_（另有 sufm_ 例外、s3_options 无前缀）；REST：sakura-tools/v1 与 sufm/v1；cron：sakura_imgopt_*（sufm_ 例外）。

### 5.1 关键差异：1.31.4 没有「模块级 gate」

- Registry::modules() 的模块只有 label/slug/caps/tabs；gate 只存在于 tab 定义里。
- Registry::tab_gate()（:271-314）只读所查 tab 的 gate，没有「先合并模块 gate」的逻辑；返回值固定 5 键（enabled/note/code/caps/capable）。
- 设计文档 §3.1 与 D11 把「模块级 gate，3 个 tab 共用」写成现状，实际要做就得改 Registry 数据结构 + tab_gate，并保持 TabGateTest 与 App_Manifest::can_view() 语义。

### 5.2 新增第 6 个模块会碰到的硬编码（文档未列全）

| 位置 | 现状 | 新增 3 页时必须改 |
|---|---|---|
| tests/Admin/AppManifestTest.php:60-77,139 | 硬编码 15 条路由 + assertCount(13)（13 = 15 − 2 个 zibll gate 关闭） | 列表与计数都要重算 |
| tests/Admin/ShellMarkupTest.php:89-101 + tests/fixtures/admin-shell.json | chrome.mods 快照内嵌 5 模块 | 跑 npm run fixture 重生成 |
| tests/ViewManifestTest.php:20-36 | 硬编码 15 个视图 | 新增 3 个 island 与前台模板要登记 |
| tests/TranslationCoverageTest.php | PHP 中文字面量必须包 __() | 新模块中文全走 sakura-imgopt |
| tests/DeactivationTest.php:39-58 | 维护第三份 18 个 cron 清单 | 新 cron 要三处同步：Deactivation、Uninstaller、该测试 |
| assets/ui/src/admin-app/app.jsx:26-42 | APPS 静态 15 键，漏键内容区空白 | 新增 3 个键 |
| bin/build-ui.mjs:28-45 | 只扫 assets/ui/src/*/index.jsx → assets/ui/dist/*.js | 产不出 assets/frontend/lottery.js，需要第二组 entry |
| src/Activation.php:22-145 | 单体静态方法，无扩展点；版本号最后写 | 抽奖 migration/schema/seed/schedule 只能硬编码插入；且没有 tests/ActivationTest.php（文档说要扩展，实际不存在） |
| src/Uninstaller.php | 表删除只有 drop_sync_tables()/drop_sufm_tables() 两个方法；设置 option 只在 should_delete_data() 为真时删 | 16 张新表要第三个 drop 方法；文档要求「设置 option 无条件删」与现状语义冲突，需明确取舍 |
| src/Admin/UI/Page.php:621-668 | boot_height 是 private，span≥12→360 / ≥8→300 / 否则 240 | 补 11 个卡高度只是观感，不是硬要求 |

### 5.3 现有 4 条路由缺 island（文档核实成立）

- files-queue、files-log（Files_Admin_Payload:114-122）、files-zibll（Space_Payload:53-61）、zibll-performance（Performance_Payload:43-49）没有 island=true/skeleton；其余 11 条有。
- 契约测试目前不检查 island/skeleton（PageContractTest:109-133），所以漏了不会红；新页要与文档 §13.2 的额外断言一起补。

## 6. 与设计文档的差异（按实测修正）

| # | 文档说法 | 实测 | 影响 / 建议 |
|---:|---|---|---|
| D1 | 「约 20 个独立 zse_lottery_* option」 | 代码能写出 11 个（DB 实测同）；另有 7 个只在失败/历史路径写 | 迁移映射按 11 个主键 + 7 个错误键建，不按 20 |
| D2 | 卸载漏 7 个 option | 确认正好 7 个：defaults_version、proof_gap_annotated、schema_error、snapshot_error、board_hash_migration_error、pity_retirement_error、prize_tier_retirement_error | 新 Uninstaller 按这 7 个建；phase1a_* 只删不写，不必管 |
| D3 | 代码默认两类预算 0、notice 为空 | 实际 20000 / 300（options-lottery.php:768/780），notice 默认有文案 | **文档 §5.2/§5.3 必须改**；新插件默认值是否沿用要拍板（建议沿用 20000/300 并保留 0=禁发语义） |
| D4 | 前台 192 个 .zse-* 节点 | 静态 HTML class 含 zse- 156 处 | 口径不同（DOM vs 静态），不是错误 |
| D5 | 「约 9.8k 行 PHP」 | 10,083 行（含入口 185） | 工作量按 1 万行量级估 |
| D6 | 前台 JS 不依赖 jQuery | 是 (function($){...})(jQuery) 且声明 jquery 依赖，0 处调用 API | 运行时仍需 jQuery；React 重写后消失，迁移不必保留 |
| D7 | 快照 hash 含 published_at | 确认 | 修法「hash 只算内容」不变 |
| D8 | 停用/卸载不清 cron | 确认；卸载 cron 清单也漏该钩子 | 新 Deactivation + Uninstaller + DeactivationTest 三处都要加 |
| D9 | 抽奖模块用「模块级 gate」，tab_gate 先合并模块 gate | 1.31.4 没有模块级 gate，gate 只在 tab 上 | 二选一：给 Registry 加能力（改结构+TabGateTest），或 3 个 tab 各写 gate |
| D10 | 新增 3 页 → 15 条路由变 18 条 | 现状 15 路由 + 15 Layout 页 + STRICT 15 + assertCount(15) | 除 PageContractTest 外，AppManifestTest/ViewManifestTest/ShellMarkupTest 也硬编码，见 §5.2 |
| D11 | 前台 React bundle 放 assets/frontend/ | 仓库无此目录；build-ui.mjs 只扫 assets/ui/src/*/index.jsx | 需要第二组构建 entry 与产物目录，并按文档 §9.7 设计入队 |
| D12 | 隐含「demo 站没有增强插件」 | demo 原本装着 2.66.1 但停用；本会话已启用，16 表与数据齐备 | 后续验证直接在 demo 做 |
| D13 | 文档内部矛盾：:7「子比增强下新增 3 个页签」vs D3/§3.1「新增独立模块」 | 两种说法并存 | 按独立模块做才需要 5→6 模块；先改文档口径再开工 |
| D14 | 抽奖模块走 register_hooks | 入口类无 register_hooks，include 时直接 init() | 迁移时按 02 改为模块契约，不能照搬 include 即挂钩 |
| D15 | 两张退休表「可能仍存在于生产库」 | 迁移成功会主动 DROP prizes（migration.php:400），pity 表也一次性 DROP | 迁移前置检查按「可能不存在」写；别把它们当迁移对象 |
| D16 | 后台写操作走 REST | 旧插件后台零 REST，全部 admin_post/admin-ajax | 文档 §7 是全新设计，不是搬运；工作量按新建算 |
| D17 | 文案「全部 __() 进 strings」 | 旧插件零 i18n（无 load_plugin_textdomain），中文硬编码 | 迁移时要逐条抽 strings，不能批量替换字段 |
| D18 | 资源版本串 = 版本号.mtime.字节数 | 实际是版本号 + 内容 md5 前 12 位（Page_Assets:273-297） | 文档 §14 与 AGENTS.md 的部署检查依据要改 |
| D19 | 卸载时设置 option 无条件删 | Uninstaller 的设置 option 只在 should_delete_data() 为真时删；表只有两个 drop 方法 | 抽奖设置/表要单独设计清理语义，不能假设现成入口 |
| D20 | Activation 可扩展、ActivationTest 可扩展 | Activation 是单体静态方法无扩展点；tests/ActivationTest.php 不存在 | 新建测试与插入点，文档 §3.7.4/§10.1 要改 |
| D21 | 现有 4 条路由漏 island，契约会检查 | 4 条确实漏（files-queue/files-log/files-zibll/zibll-performance）；契约**不查** island/skeleton | 新页要同时补断言，否则漏了不会红 |
| D22 | 用户中心两条 rewrite | 插件侧 rewrite 只有 1 条（带 |），主题侧只认纯字母 | 迁移后照旧自建规则并 flush |
| D23 | boot_height 必须补 11 个卡 | boot_height 是 private，span 有回落值 | 补高度是观感优化，不是硬性验收 |
| D24 | 文档 14 的 STRICT 清单含 storage-deletes | 实际是 storage-queue | 新增 3 条后「18 条 STRICT」的对照会失真，先修文档 |

## 7. 地基结论与下一步

### 7.1 已完成

- demo 三件套可运行（主题 + 增强插件 + 樱花工具箱），抽奖 16 表、8 分区后台、前台 /lucky、用户中心 2 tab 实测通过。
- 生产零改动取证完成：09:00 后生产目录 0 个文件变更；未对生产跑 wp-cli、未连生产库。
- 三方事实清单与 16 表 DDL 基线落盘；设计文档的 24 处偏差已列出。

### 7.2 下一轮建议（不在本会话范围）

1. 先把 §6 的 D3（预算默认值）、D9（模块 gate）、D13（模块口径）、D10（测试硬编码）、D19（卸载语义）改进设计文档，再谈 P1。
2. 行为基线：在 demo 复制一份库跑旧插件，固定 salt/时钟/UUID，录 18+ 场景（文档 §13.4）作为 characterization tests。
3. 迁移演练：在 demo 副本上 RENAME 16 张表 → 校验行数/引擎/悬挂引用 → 反向回滚；不碰生产。
4. 补一次真实付费试抽（测试用户积分）与发奖 worker 跑批，作为 P1 出口的 demo 侧证据。

## 8. 决策记录（2026-12-01）

| # | 决策 | 影响 |
|---|---|---|
| M1 | 新插件抽奖默认预算采用文档的「安全值 0」，不沿用旧插件代码默认的 20000/300 | 改名完成后即使误开总开关也不会发钱；上线前需按旧站实际值重录 |
| M2 | 给 `Registry` 增加模块级 gate（改结构 + 测试），供模块下所有 tab 共用 | 1.31.4 现状没有该能力，必须先做；语义：模块 gate 对全部 tab 生效，tab gate 可叠加，note/code 取失败层，返回仍 5 键 |


## 9. P1 骨架进度（2026-12-01）

| 层 | 已落地 | 证据 |
|---|---|---|
| Schema | 16 表名网关、`install()/maybe_install()`、5 张内联 DDL + 11 张 `schema-engine.sql`、版本/错误 option | demo 用 `drill_` 前缀真跑 `install()`：16/16 建表、`created=16`、`left=0` |
| Support | `Db`/`Wp_Db`（可测的数据库契约）、`Clock`/`System_Clock` | 仓储单测用假 Db/Clock 14/14 通过 |
| 仓储 | `Requests`、`Snapshots`、`Budgets`、`Grants`（SQL 从旧实现原样移植） | demo 临时表端到端：current/by_id/max_version/uuid_count/reserve/spend/budget_row/enqueue/due/claim/mark/counts 全部通过 |
| 纯服务 | `Rng_Service`（HMAC 承诺 + 拒绝采样 + 证明复算） | 与旧插件固定向量逐位一致（seed `ad5341…`、commit `95c876…`、roll 223） |
| 组合根 | `Context::create($wpdb)` 按序装配 db/settings/schema/clock/rng/repos | demo `Context::create()` 成功，settings=43 |

测试：新增 `LotterySchemaTest`(3)、`LotterySettingsTest`(10)、`LotteryRngTest`(7)、`LotteryRepositoriesTest`(14)。

### 9.1 第二阶段（同日）：仓储补齐、纯服务与 Draw 骨架

| 层 | 已落地 | 验证 |
|---|---|---|
| 仓储 | `Prizes`（奖池联表/库存桶/卡密原语）、`Board`（棋盘/格子/骰子状态）、`Audit` | 单测；demo 临时表端到端：prizes=1/stock=7、tiles=2、state 读写、audit 写入 |
| 纯服务 | `Board_Simulator`（哈希/移动/效果/仿真/校验）、`Economics_Service`（期望值/棋盘返奖率/自检报告） | 真实 12 格棋盘 hash 与旧插件一致、固定骰子两次仿真相等、rate=0.5032 |
| 有状态服务 | `Transaction`/`Wp_Transaction`、`Audit_Service`、`Budget_Service`、`Grant_Service` | 单测：审计清洗、预算 0 拦截、发奖幂等键与 pending_claim |
| Draw | `Draw_Service` 准入事务骨架：校验→活动门槛→快照→事务→用户锁（states draw_lock FOR UPDATE）→幂等登记→提交/回滚 | 单测：非法输入/关闭/回放/插入失败回滚/正常登记 |

### 9.2 尚未迁移（下一阶段清单）

1. **Draw 结算半段**：资产扣费（zibpay）、每日次数、预算 reserve/spend 接线、按快照抽奖、发奖/卡密/实物、请求结算与 RNG 证明落库。
2. **Admission**：Redis Lua 限流与并发票据（当前骨架用空 admission hash）。
3. **服务层其余**：`Activity_Service`、`Campaign_Service`、`Snapshot_Service`（构建/发布）、`Prize_Service`（主题卡密有效库存）、`Board_Service`、发奖 worker 处理。
4. **主题适配**：`Theme_Assets`（zibpay 四函数 + 卡密表 + 库存 min 逻辑）。
5. **装配与接口**：`Module`/`Admin_Module` 进 `Plugin::build_modules()`、REST 5 条、3 个后台页面、前台 React 岛、CLI 命令。
6. **部署**：`Activation`/`Deactivation`/`Uninstaller` 清理接线、表改名切换与回滚手册。


## 10. 第三/四阶段：结算、Admission、装配与信息架构纠正（2026-12-01）

| 层 | 已落地 | 验证 |
|---|---|---|
| 结算 | `Settlement_Service`（扣费/每日次数/预算/选奖/发奖/证明/结算落库）、`Daily`/`Events` 仓储、库存锁定与扣减 | 单测 4 路径；demo 临时表完整抽奖 `settled`、2 条事件、daily=1 |
| Admission | `Admission_Service` + `Redis_Connection`/`Wp_Redis_Connection`，Lua 六维限流/租约/熔断 | 单测 7；demo 真实 Redis admit→release→replay 通过 |
| 主题适配 | `Theme_Assets`/`Wp_Theme_Assets`（zibpay 四函数、卡密表、库存计数、缓存清理） | 结算与卡密路径全部经接口，测试可替换假实现 |
| 装配 | `Module`（REST `POST /sakura-tools/v1/lottery/draw`、`/lucky` 前台入口）、独立 `lottery` 模块与 3 个页签 | `/lucky` 200；后台三页可打开；生产零改动 |

### 10.1 信息架构纠正

本轮曾短暂把抽奖页挂在「子比增强」下（`zibll-lottery`），与设计文档 §3.1「独立模块」不符，已纠正：

- `Registry` 新增独立模块 `lottery`（label 子比抽奖中心，slug `sakura-tools-lottery`，菜单在 `zibll` 后），模块级 gate 复用主题判定；
- 3 个页签 `lottery-center` / `lottery-pools` / `lottery-records` 各为独立路由，`zibll` 恢复为只有 `performance`；
- Manifest/Layout/Payload/View/React/契约测试同步为 18 条路由；旧 `zibll-lottery` 页面文件已删除。

### 10.2 里程碑完成情况与剩余项

1. **骰子棋盘结算（M2 已完成）**：`dice` 已接独立分支——信念承诺派生 1-6 点、`normalize→move→resolve_effects` 效果链、积分/余额奖励进预算与资产、每日次数与扣费、位置/圈数写 `states`、结果与随机证明写 `requests.result_json`。demo 用临时用户真跑一局（roll=2、落点 2、+20 积分、`awarded/settled`、state position=2），并按 proof 独立复算一致；临时表、用户与设置均已还原。
2. **三页写操作（M1 已完成）**：设置保存、奖池草稿/启停、棋盘保存/仿真、记录筛选/详情/人工处理与审计列表全部走 REST。demo 真实后台逐项验证：设置改值→落库、奖池保存→快照版本+1、启停→状态落库、棋盘保存→`snapshot_hash` 更新与仿真、记录人工发放→`fulfilled` + 事件；四关 1110 tests 绿。表未安装时三页显示空态，不再打印 wpdb 错误。
3. **发放闭环（M3 已完成）**：卡密走主题卡密表（`card_ready`，卡密行打标 + 归属 meta）；实物 `pending_claim` → `POST /lottery/claim` 加密写入 `claims`（AES-256-GCM）→ `claim_submitted` → 后台人工 `fulfilled`；虚拟 `manual_pending` → Grant worker 置 `fulfilled`；`GET /lottery/records` 返回本人记录；`Recovery_Service` 扫描 `admitted` 请求并按原快照补结算。demo 四条路径均实测通过。
4. **生命周期（M4 已完成）**：新增 `Lifecycle`（建表/默认 43 键 option/活动与空池/小时级发奖 cron）；`Activation::run()` 调用、`Deactivation::run()` 清 cron、`Uninstaller` 按「删除数据」开关删 16 表与 43 键（默认保留，D7）；`admin_init` 懒建表兜底。demo 走完激活→停用→重激活→保留数据卸载→删除数据卸载→重装，16 表/43 键/活动+池/cron 均按预期恢复。
5. **迁移切换（M5 已完成）**：新增 `Migration_Service` 与 CLI `preflight`/`import-options`/`snapshot`/`verify`；demo 上把 16 张旧表改为新名、43 键自动重录、发布快照 v4（wheel 9 / scratch 7）、cron 排程并通过验收；随后反向改名 + 备份恢复，行数/MAX(id) 差异 0、`zse_options` SHA-256 前后一致、新表 0。切换与回滚手册见 `docs/plans/2026-12-01-lottery-cutover-runbook.md`。
6. **剩余 REST**：`state`/`health`/`economics`/`lottery/page`/`lottery/config` 等路由，以及用户中心 PHP tab；REST 命名空间按文档保留 `/zibll/lottery`。

以上 5 个里程碑均已在 demo 验证，生产站全程 0 文件变更；剩余项未接线，不影响当前运行。


## 附录 A：证据命令（可复跑）

```bash
wp --path=/path/to/demo-wordpress --allow-root core version
wp --path=/path/to/demo-wordpress --allow-root theme list --fields=name,status,version
wp --path=/path/to/demo-wordpress --allow-root plugin list --fields=name,status,version
wp --path=/path/to/demo-wordpress --allow-root db query "SHOW TABLES LIKE 'wp_zse_lottery_%'" --skip-column-names
wp --path=/path/to/demo-wordpress --allow-root db query "SELECT engine,COUNT(*) FROM information_schema.tables WHERE table_schema='demo' AND table_name LIKE 'wp_zse_lottery_%' GROUP BY engine"
find /path/to/wordpress -xdev -newermt '2026-12-01 09:00:00' -type f | wc -l
```

## 附录 B：产物与证据

- docs/plans/fixtures/2026-12-01-zse-lottery-schema.sql：16 张表 DDL 基线。
- /path/to/backups/demo-db-20261201-091034.sql：启用增强插件前的 demo 库备份。
- 本会话未提交任何代码改动；仓库仅新增本文件与 fixtures 下的 SQL。
- 三份调查原始报告（临时，未入库）：/tmp/facts-zibll-theme.md、/tmp/facts-zse-lottery.md、/tmp/facts-sakura-tools。
