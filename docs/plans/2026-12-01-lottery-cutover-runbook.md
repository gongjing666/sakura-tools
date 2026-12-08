# 抽奖迁移切换与回滚手册（2026-12-01）

适用：把 zibll-site-enhance（旧 zse_lottery_* 表）的抽奖模块切到樱花工具箱的「子比抽奖中心」。
原则：**维护窗口内操作；先备份；表只改名不导出；配置重录；可整包回滚。**

## 0. 前置条件

- 樱花工具箱 ≥ 1.31.4-beta-14（含抽奖模块、Lifecycle、CLI）已部署到目标站，插件处于**停用**状态。
- 旧插件仍在，16 张 `{prefix}zse_lottery_*` 表存在；记录旧插件版本与 `zse_options`。
- **RENAME 之前不要启用新插件，也不要打开 wp-admin**。新版在 `admin_init` 有懒建表保护，但任何一次提前建表都会让 RENAME 失败。
- 已确认新插件读取新 option `sakura_imgopt_zibll_lottery`（43 键），旧 option 不改不删。
- 维护窗口内停止抽奖入口流量（旧后台关闭活动，见 step 2）。

## 1. 备份（逐条执行，失败即停）

```bash
TS=$(date +%Y%m%d-%H%M%S)
mkdir -p /path/to/backups/lottery-cutover
mysqldump -uUSER -p --single-transaction --skip-comments DB \
  wp_zse_lottery_requests wp_zse_lottery_daily wp_zse_lottery_claims \
  wp_zse_lottery_audit wp_zse_lottery_states wp_zse_lottery_campaigns \
  wp_zse_lottery_prize_catalog wp_zse_lottery_pools wp_zse_lottery_inventory_buckets \
  wp_zse_lottery_pool_items wp_zse_lottery_probability_snapshots wp_zse_lottery_budget_counters \
  wp_zse_lottery_grants wp_zse_lottery_request_events wp_zse_lottery_boards \
  wp_zse_lottery_board_tiles \
  > /path/to/backups/lottery-cutover/old-tables-$TS.sql
wp option get zse_options --format=json > /path/to/backups/lottery-cutover/zse-options-$TS.json
for t in requests daily claims audit states campaigns prize_catalog pools inventory_buckets pool_items probability_snapshots budget_counters grants request_events boards board_tiles; do
  mysql -N -B -e "SELECT '$t',COUNT(*),COALESCE(MAX(id),0) FROM DB.wp_zse_lottery_$t"
done > /path/to/backups/lottery-cutover/manifest-$TS.tsv
```

## 2. 窗口开始与只读体检

1. 旧后台关闭抽奖活动（`lottery_enabled=0`），确认前台入口停用。
2. 停用旧插件的抽奖模块（不要卸载，保留表与 option）。
3. **不要启用新插件**。用 WP-CLI 直连数据库做只读体检（`wp db query` 不加载新插件）：

```bash
wp db query "SELECT COUNT(*) AS old_tables FROM information_schema.tables
 WHERE table_schema=DATABASE() AND table_name LIKE 'wp_zse_lottery_%';"
wp db query "SELECT COUNT(*) AS new_tables FROM information_schema.tables
 WHERE table_schema=DATABASE() AND table_name LIKE 'wp_sakura_lottery_%';"
wp option get zse_options --format=json | php -r '$o=json_decode(stream_get_contents(STDIN),true); echo count(array_filter(array_keys($o),fn($k)=>str_starts_with($k,"lottery_"))),"\n";'
```

期望：`old_tables=16`、`new_tables=0`、`legacy_lottery_keys=43`。

若 `new_tables>0`：**停止**。先逐表确认这 16 张表全部为空（`COUNT(*)=0`），再由运维用经过复核的脚本删除；不要执行本文档之外的裸 `DROP`，也不要在有数据时继续 RENAME。

## 3. 16 表改名（原子一条语句）

```sql
RENAME TABLE
 wp_zse_lottery_requests TO wp_sakura_lottery_requests,
 wp_zse_lottery_daily TO wp_sakura_lottery_daily,
 wp_zse_lottery_claims TO wp_sakura_lottery_claims,
 wp_zse_lottery_audit TO wp_sakura_lottery_audit,
 wp_zse_lottery_states TO wp_sakura_lottery_states,
 wp_zse_lottery_campaigns TO wp_sakura_lottery_campaigns,
 wp_zse_lottery_prize_catalog TO wp_sakura_lottery_prize_catalog,
 wp_zse_lottery_pools TO wp_sakura_lottery_pools,
 wp_zse_lottery_inventory_buckets TO wp_sakura_lottery_inventory_buckets,
 wp_zse_lottery_pool_items TO wp_sakura_lottery_pool_items,
 wp_zse_lottery_probability_snapshots TO wp_sakura_lottery_probability_snapshots,
 wp_zse_lottery_budget_counters TO wp_sakura_lottery_budget_counters,
 wp_zse_lottery_grants TO wp_sakura_lottery_grants,
 wp_zse_lottery_request_events TO wp_sakura_lottery_request_events,
 wp_zse_lottery_boards TO wp_sakura_lottery_boards,
 wp_zse_lottery_board_tiles TO wp_sakura_lottery_board_tiles;
```

RENAME 是原子的：任何一张目标表已存在时整条失败、16 张旧表保持原样。失败就停下来处理冲突，不要逐张改。

## 4. 启用新插件

确认 RENAME 成功（旧表 0、新表 16）后再启用。`Lifecycle::activate()` 在 16 表已存在时只跑 dbDelta、补 option/main 活动/cron；若检测到旧表仍在且新表不全，会主动跳过建表。

```bash
wp plugin activate sakura-tools
wp sakura-lottery preflight
```

期望：`old_tables=0`、`new_tables=16`、`legacy_keys=43`、`campaign_id>0`、`snapshot_id>0`。

## 5. 配置重录

旧 option 的 43 个 `lottery_*` 键与新 option 同名，可自动映射：

```bash
wp sakura-lottery import-options            # 只预览
wp sakura-lottery import-options --apply    # 写入 sakura_imgopt_zibll_lottery
```

注意：导入保留旧站实际值；若采用「安全值 0」，导入后到后台把两项预算改为 0；导入不删除 `zse_options`，回滚仍可读。

## 6. 快照投影与排程

```bash
wp sakura-lottery snapshot
wp eval 'Sakura\ImageOptimizer\Zibll\Lottery\Lifecycle::schedule();'
```

旧快照保留在表中；新快照的 `snapshot_json` 是新格式，抽奖只读当前快照。

## 7. 验收

1. 打开三页：抽奖中心 / 奖池与棋盘 / 发放记录，确认数据一致；棋盘页应直接显示旧 `main` 棋盘（新代码 `BOARD_KEY='main'` 已兼容）。
2. 执行：

```bash
wp sakura-lottery verify
wp sakura-lottery preflight
```

期望 `verify`：16 新表、旧表 0、43 键、活动、快照含 wheel/scratch、`board_key=main` 且格子数与哈希一致、cron 全绿。
3. 冒烟：前台 `/lucky` 200；测试账号跑一局；记录页可见；`wp sakura-lottery grants` 可手动处理。

## 8. 回滚（任一步失败或上线后异常）

```bash
wp plugin deactivate sakura-tools
wp option delete sakura_imgopt_zibll_lottery
# 把 step 3 的 RENAME 左右对调，一条语句执行
mysql DB < /path/to/backups/lottery-cutover/old-tables-$TS.sql
```

回滚验收：manifest 行数/MAX(id) 与备份一致；`zse_options` SHA-256 前后一致；新表 0；重新启用旧插件抽奖模块后 `/lucky` 正常。

## 9. 演练记录（2026-12-01，demo）

- 数据：16 表，requests=0、audit=22、catalog=16、pools=2、items=16、snapshots=3、board_tiles=12、board_key=main。
- 正向：RENAME 16/16；启用后 `import-options --apply` 43/43；`snapshot` 发布 v4（wheel 9 / scratch 7）；`verify` 通过。
- 回滚：反向改名 16/16；从备份恢复后 manifest diff=0；`zse_options` SHA-256 前后一致；新表 0。
- 生产站全程未操作。
