# 十万级文件下的虚拟文件夹计数：实测与方案（2026-12-04）

> **状态：已落地（1.31.4-beta-92，schema 1.10.0）**——两列 + 写路径维护 + 读路径切换 + 回填/`recount` 自愈，见 `DECISIONS.md` 同日条目。

> 问题：单个用户有成千上万个文件分散在多层文件夹时，目录卡片上的「N 个文件」该怎么算？当前「每次读全量骨架 + 分组计数」能不能撑住？要不要改表？

## 结论

1. **要改表，但不是重构**：给 `sufm_folders` 加 `files_direct`、`files_total` 两列（物化计数），写路径同步维护，读路径变成 1 条普通查询。
2. 当前实现的时间复杂度是 **O(该用户的文件总数)**，不是 O(当前目录)；5 万文件 15.6ms、20 万文件 56.8ms、1 万目录 71.4ms，按实测斜率 100 万文件约 280ms/次浏览。
3. 后台媒体库更危险：`admin_tree()` 按「本页所有用户」做 files 分组，一页 50 个用户 × 每人 20 万文件 ≈ 1000 万索引项（外推约 2.7s）。
4. 物化计数后读固定 **0.15ms**（与文件数无关），写每次多 ≤9 行 UPDATE ≈ 0.21ms。

## 实测环境

- demo.example.com（MariaDB 12.3.2，InnoDB），与线上同构的 `bench_sufm_folders` / `bench_sufm_files`（`CREATE TABLE ... LIKE`）。
- 1000 / 10000 个目录，5 万 / 20 万文件，单用户 424242；每轮 15 次取中位数；测完已 DROP，S3 关闭后测试、结束已恢复。

## 读路径对比（中位数）

| 规模（目录/文件） | 当前方案（2 条 SQL + PHP 求和） | 其中分组计数 | 物化计数（1 条 SQL） |
| --- | --- | --- | --- |
| 1,000 / 50,000 | 15.63 ms | 14.21 ms | 0.15 ms |
| 1,000 / 200,000 | 56.77 ms | 54.82 ms | 0.15 ms |
| 10,000 / 200,000 | 71.42 ms | 54.69 ms | 0.15 ms |

斜率约 **0.27 µs/文件 + 1 µs/目录**；100 万文件外推 ≈ 280 ms。分组计数走 `owner_folder_lifecycle` 覆盖索引，EXPLAIN 显示扫了 199,574 条索引项——这正是全部文件。

## 写路径代价

- 上传/删除一个文件：目标目录 `files_direct ±1`，祖先链 `files_total ±1`。实测 9 行一次 UPDATE **0.207 ms**；默认最大深度 8，典型深度 2–3。
- 移动文件：旧链 −1、新链 +1，约 2×。
- 文件夹移动：祖先按该子树 `files_total` 平移；文件夹删除（内容上提到父级）不改父级计数。
- 回填：1 万目录 / 20 万文件，单用户 **165.6 ms**（含 direct 聚合、自底向上求和、批量 UPDATE）。

## 方案

### 1. 表结构（增量，不动现有索引）

```sql
ALTER TABLE wp_sufm_folders
  ADD COLUMN files_direct INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN files_total  INT UNSIGNED NOT NULL DEFAULT 0;
```

放 `sufm_folders` 而不是新建计数表：8 字节/行，目录列表一次查询直接带出，不用 join。`files_total` 含自己，和前端 `total` 字段同义。

### 2. 维护点（所有会改 `sufm_files.folder_id` / `lifecycle` 的地方）

- 上传成功（`Services/Uploader`）
- 移动/接管（`Services/Media_Mover`、`Services/Media_Adoption`）
- 删除执行与清理（`Services/Deletion`、`lifecycle='purged'`）
- 违规下架（`Services/Takedown`）
- 删除申请批准后的执行路径

每次改完文件行后，同一事务内：目标目录 `files_direct += d`；祖先链（含自己）`files_total += d`。祖先链用现有 `breadcrumb()` 的逐级读即可（≤8 次小查询），按 id 升序更新避免死锁；同用户写已经由 `sufm_usage` 行互斥串行化。

### 3. 读路径

- `Folders::children_with_counts()` 改成 `SELECT ..., files_direct AS file_count, files_total AS file_total`，1 条 SQL。
- `admin_tree()` 去掉跨用户的 files GROUP BY，目录树只读 folders + `sufm_usage`（owner 级计数本来就有）。

### 4. 迁移与对账

- `Schema::VERSION` +1，`dbDelta` 加列；回填按用户分批：一次 GROUP BY 算 direct，再一次自底向上算 total，批量 UPDATE（实测 165.6ms/万目录，20 万文件）。
- `wp sufm recount [--owner=]` 重算并比对，输出差异；复用 `Services/Counters` 的 TTL 自愈模式（每 5 分钟对活跃用户抽检），兜住漏掉的写路径。
- 灰度：先双计（写计数 + 读时用旧算法校验），记录不一致再切换读路径。

## 不建议

- **递归 CTE**：仍要扫子树内的文件行，复杂度不降；且 MySQL 5.7 不支持（本插件明确兼顾 MySQL 8 与 MariaDB）。
- **闭包表 / 嵌套集**：解决「子树枚举」，计数仍要 COUNT；为计数引入属于过度设计。
- **只加读缓存**：未命中仍是 56ms，多机失效复杂，不如物化计数确定。


## 并发实测（2026-12-04 追加）

同机 mysqli 直连，1/8/16 并发，每个客户端 10 次（单并发 20 次）；统计每个客户端的中位/最大延迟与总吞吐。测试机 48 核 / 62 GB 内存 / `innodb_buffer_pool_size` 24 GB / `max_connections` 500。

| 方案 | 并发 | 吞吐 | 最慢客户端中位 | 最慢客户端最大 |
| --- | --- | --- | --- | --- |
| 当前 2 条 SQL | 1 | 14.4 req/s | 67.65 ms | 70.88 ms |
| 当前 2 条 SQL | 8 | 100.4 req/s | 75.76 ms | 80.78 ms |
| 当前 2 条 SQL | 16 | 179.1 req/s | 82.47 ms | 147.04 ms |
| 物化计数 | 1 | 581.5 req/s | 0.14 ms | 0.35 ms |
| 物化计数 | 8 | 1919 req/s | 0.20 ms | 0.43 ms |
| 物化计数 | 16 | 2607 req/s | 0.22 ms | 0.93 ms |

**怎么读这组数**：

- 读是 MVCC 快照读，不加锁、不阻塞写，所以不会「死锁爆炸」；爆炸点在 CPU、PHP-FPM worker 占用和 buffer pool。
- 单请求 DB 成本 67 ms → 0.14 ms（约 480×）。并发能力同比例，实测 16 并发下 179 vs 2607 req/s。
- 本机 48 核 / 24 GB 池，16 并发远未饱和（所以延迟只从 67 涨到 82 ms）；换成 4–8 核、1–2 GB 池的 VPS，同样负载会先排队再雪崩。
- buffer pool 账：20 万文件的 `sufm_files` 实测 27.6 MB 数据 + 29.1 MB 索引 ≈ **57 MB/用户**。24 GB 池约 400 个这样的用户，4 GB 池约 70 个；超了就开始换页，延迟从 ms 级变几十 ms。目录行很小：1 万目录 1.5 MB + 3 MB 索引。
- 后台媒体库是单点炸弹：`admin_tree` 按本页 50 个用户聚合，每人 20 万 → 1000 万索引项，按 0.27 µs/文件外推约 2.7 s；几个管理员同时刷新就能占满 worker。

## 并发下的写路径

- 当前读不加锁，上传/移动之间只争 `sufm_usage` 的 per-owner 互斥（已有），同用户写本来就串行。
- 物化计数每个文件操作多 ≤9 行 `UPDATE`（实测 0.207 ms）：同用户已被 usage 行串行化，不同用户目录行不相交；按 id 升序更新即可，不新增死锁面。
- 真正的风险不是并发，而是**漏维护**导致计数漂移——用 recount + TTL 自愈兜底。

## 验收

1. 20 万文件 / 1 万目录下，`items` 目录列表 SQL 从 2 条降为 1 条，P95 < 2ms。
2. 增删移动各 1 万次后 `recount` 零差异。
3. 后台媒体库 50 用户页不再随文件数线性变慢。
## 落地验证（demo，1.31.4-beta-92）

- 迁移：schema 1.10.0，回填 3 个 owner / 13 个目录，`recount` 差异 0。
- 计数：`嵌套1` 1/4、`嵌套2` 2/3、`嵌套3` 1/1、`测试文件夹` 5/6、`子目录A` 1/1、`抽奖中心` 9/9。
- 读路径：`GET /sufm/v1/items` 与 `/folders` 都从计数列返回 `count`/`total`，200。
- 移动：文件 `17 → 13` 后 `13.direct 1→2`、`17.direct 2→1 / total 3→2`；移回复原；`recount` 0。
- 新建 + 删除认领：假文件 `create()` 后 `13.direct 1→2`，`claim_deleting()` 后回 1；清理后 `recount` 0。
- 文件夹移动：`嵌套3` 从 `嵌套2` 移到 `嵌套1` 再移回，`嵌套2.total 3→2→3`，`嵌套1.total` 始终 4；`recount` 0。
- 自愈：把 `嵌套2.total` 改成 999，跑一次 `sweep()` 修回 3。
- 静态三关：PHPUnit 1124 tests / 5614 assertions / 5 skipped；PHPStan `[OK]`；PHPCS 与 PHPCompat 0。
