# 抽奖并发压测记录（demo，2026-12-07）

> 环境：`https://demo.example.com`（WP 7.1.5 / PHP 8.4.28 / MariaDB 12.3.2），插件 1.31.4-beta-171。
> 方式：真实 HTTP 登录 + `POST /wp-json/sakura-tools/v1/lottery/draw`，Python 线程并发；测试账号为临时用户，结束后已删除并恢复库存/卡密/预算/设置。

## 1. 结论

**没有观察到超发、重复发奖、负库存或超预算。** 物理/虚拟/卡密的库存扣减、卡密原子占卡、积分扣费与每日次数在成功请求上是一致的；同 UUID 并发也只产生一条请求和一次发奖。

**但发现 2 个高优先级问题（不导致超发，但会造成大量假失败/重复点击）：**

1. **MariaDB 1020「Record has changed since last read」/ 死锁在 8 路并发下频繁出现**，被吞成误导性的业务错误（500）：
   - `奖池库存不存在，本次不扣费也不计次数。`
   - `资产不足或扣除失败。`（实际积分 2000，足够扣 10）
   - `本期奖励预算已用尽。`（预算还没花完）
   - `主题优惠码库存刚刚发生变化。`
   - `抽奖结算失败，请稍后再试。`
2. **同 UUID 并发重放的部分响应是「成功但奖品为空」**：`success:true, replayed:true, request_id:0, prize:""`，而 `record.prize_name` 有真实奖品。顺序重放正常。用户会以为没中奖，再点一次（新 UUID）→ 再扣一次费/次数，形成「看起来错发/多发」。

## 2. 压测场景与结果

| 场景 | 并发 | 结果 |
|---|---|---|
| A 实物库存压到 1（3 轮，每轮重置 1） | 8 用户 × scratch | 每轮恰好 1 个实物，库存 1→0，无负库存；每轮 2–4 个请求 500（多为 1020） |
| B 优惠码批次压到 1（2 轮） | 8 用户 × wheel | 每轮恰好 1 个优惠码；第二轮已无库存，0 个优惠码；共 3 个优惠码中奖（与库存/标记一致） |
| C 同一用户 10 并发（不同 UUID） | 10 | 5 成功、5 被 2s 限流（settings 上限 5，不是 30）；成功部分 2 免费 + 3 付费 = 30 积分；daily total=5，一致 |
| D 同一用户同一 UUID 5 并发 | 5 | 1 条 request、1 次扣费（10 分）、1 个奖；但响应有 3 个 `prize` 为空、`request_id=0`（见 P1-2） |
| E 积分扣费并发 | 8 | 5 成功、3 个「资产不足」500（实际 2000 分，1020 on `wp_usermeta`）；无重复扣费 |
| F 余额预算 0.5 | 8 | 1 个余额奖、1 个「预算用尽」、6 个 500；`budget_counters.spent=0.50`，无超预算 |

## 3. 已确认没有超发的证据

- **实物**：每轮 `stock_remaining=1`，8 并发后 `1→0`，每轮中奖数 = 1。
- **优惠码**：批次 1 张，8 并发后中奖数 = 1；下一轮 0 张，中奖数 = 0。
- **卡密/优惠码库存**：`points_exchange` 19→12（7 次中奖），`coupon` 9→0（3 次中奖 + 6 张测试标记）；与 `requests` 的 `card_ready/coupon_ready` 行数一致。
- **每用户上限**：`physical/coupon/points_exchange/virtual` 的 `per_user_limit=1`，没有同一用户拿到 2 个同一奖品。
- **同用户积分**：5 次成功同用户请求，2 免费 + 3 付费 = 30 分；`daily.free_used=2, paid_used=3, total_used=5`。
- **预算**：余额预算 0.5，仅 1 个 0.5 的余额奖，`spent=0.50`，`reserved=0`。
- **请求 UUID 唯一**：同 UUID 并发后 `requests` 只有 1 行，扣费 1 次。

## 4. 发现的问题

### P0-1：MariaDB 1020 / 死锁被当成业务失败，且无重试

**证据**（`wp-content/debug.log`，2026-12-07 13:30–13:33 UTC）：

```
Record has changed since last read in table 'wp_sakura_lottery_inventory_buckets'
  ... SELECT stock_total,stock_remaining ... WHERE id=24 ... FOR UPDATE
Record has changed since last read in table 'wp_sakura_lottery_budget_counters'
  ... UPDATE ... reserved=reserved+...
Record has changed since last read in table 'wp_sakura_lottery_budget_counters'
  ... UPDATE ... reserved=reserved+...
Record has changed since last read in table 'wp_usermeta'
  ... UPDATE ... meta_value = CAST(meta_value AS SIGNED) - 10 ... points
Deadlock found when trying to get lock
  ... INSERT INTO wp_sakura_lottery_requests ...
Record has changed since last read in table 'wp_zibpay_card_password'
  ... SELECT * ... WHERE type='coupon' ... FOR UPDATE
```

**原因**：结算事务先在 `enrich_items()` 里做普通一致性读（bucket、卡密批次），随后才 `SELECT ... FOR UPDATE` / 条件 `UPDATE`；MariaDB 在 REPEATABLE READ 下对「读过的行后来被别的请求改过」会报 1020。`Wp_Db` 的 `get_row/query` 失败被吞成 `null/false`，于是：
- `lock_bucket` 返回 null → `奖池库存不存在`（500）
- `consume_bucket` 返回 false → `库存刚刚发生变化`
- `assets->update` 返回 false → `资产不足或扣除失败`
- `budget.reserve` 返回 false → `预算已用尽`
- 请求 INSERT 死锁 → `抽奖结算失败`

**影响**：不超发（全部回滚，`failed_no_charge`），但并发下失败率高、错误原因误导，用户会反复重试；监控会被 500 噪音淹没。

**修复建议**：
1. **加 1020/1205/1213 的有界重试**（3 次，指数退避），重试入口放在 `Draw_Service::execute()` 外层；UUID 幂等保证重试不会重复发奖/扣费。
2. 或在 `Wp_Transaction::begin()` 把抽奖事务设为 `READ COMMITTED`，消除 RR 下的「读后改」1020（需回归测试所有条件 UPDATE）。
3. 失败码映射：库存/锁竞争 → 409/423 + `retry_after_ms`；限流 → 429；不要一律 500。
4. `Wp_Db` 记录 `$wpdb->last_error`/errno，按错误码决定是否重试，不要把 SQL 错误包装成业务文案。

### P0-2：同 UUID 并发重放返回「成功但奖品为空」

**证据**（5 个同 UUID 并发，用户 89）：

```json
{"success":true,"replayed":true,"request_id":0,"prize":"","record":"谢谢参与"}
```

顺序重放同一 UUID 时返回完整 prize/code。代码路径：
- 并发后到者在 `Settlement_Service::settle()` 看到 `request_status='settled'`，走早退分支（`Settlement_Service.php:140-143`），只回 `{replayed, request, settlement}`；
- `Draw_Controller` 按 `$out['request_id']` / `$out['prize']` 拼响应（`Draw_Controller.php:152-166`），得到 0/空；
- `data.record` 仍有真实奖品，所以「数据对、展示错」。

**影响**：用户看到「没中奖」，再点一次会生成新 UUID → 再扣一次费/次数。属于「看似错发 + 实际重复扣费」的入口。

**修复建议**：早退分支按 `request_uuid` 读取/复用 `result_json` 或 request 行，补全 `request_id`、`prize`（含 card/coupon code）、`cost`、`assets`、`record`；与顺序重放共用同一个格式化函数。

### P1-1：卡密表 `CAST(other AS CHAR)=` 导致全表锁热点

`Prizes::claimed_card()` / `claim_card()` 用 `CAST(other AS CHAR)=%s` 和 `FOR UPDATE`（`Prizes.php:312-348`），无法使用 `other` 索引；高并发发卡密时 `SELECT ... FOR UPDATE` 扫描/锁住大量行，等待时间被包装成「库存刚刚发生变化」，并出现 1020。建议：
- 用 `other = %s`（或在表上建生成列/前缀索引）走索引；
- 先用索引定位 `id`，再按 id 条件 UPDATE；占卡本身已是原子的；
- 对锁等待做重试/超时提示，不要复用「库存变化」文案。

### P1-2：Recovery_Service 可覆盖已成功的结算（静态审查，未在本次触发）

`Recovery_Service::fail()` 按 id 无条件写 `failed`，没有 `request_status='admitted'` 守卫；如果 CLI recovery 与在线 settle 并发，可能把已成功的记录覆盖成 failed。建议加守卫和行锁（`Recovery_Service.php:101-114`）。

### P2：其他静态审查项

- 快照冻结：admitted 但很晚才结算的请求会按旧快照发已下架奖品（`Snapshot_Service.php:101,126-127`）。
- 骰子棋盘不绑定 admission 快照：准入后改棋盘，点数落格与承诺不一致（`Settlement_Service.php:402-429`）。
- `Budgets::reserve/spend` 各自取 `today()`，跨零点可能 spend 落空回滚（`Budgets.php:80,141`）。
- `Events::add()` 用 `MAX(event_seq)+1` 非事务调用方可能丢事件（`Events.php:66-81`）。
- UUID 正则两处不一致：控制器宽松、服务层只收 v4（`Draw_Controller.php:82` vs `Draw_Service.php:141`）。
- `daily` 计数：用户 90 出现「2 条 settled wheel，但 daily total=1」的一例；重新用新用户顺序 2 次（2/2）和同用户 5 并发（5/5）均一致，未复现，需复核是否有外部改库/人工操作。

## 5. 建议的修复顺序

1. **P0**：事务重试（1020/1205/1213）+ 错误码映射；这是并发可用性的根因。
2. **P0**：同 UUID 早退分支补全响应；防止「空奖品 → 再点一次」的重复扣费。
3. **P1**：卡密表索引/锁粒度；Recovery 守卫。
4. **P2**：快照/棋盘/预算跨零点/事件序号。

## 6. 测试后清理

- 11 个临时用户（89–99）已删除；其 `requests/grants/claims/request_events/daily/audit/states` 行已清除（本次删除 67 条请求）。
- 库存桶、卡密表、预算计数器、设置、活动当前快照（31）已从测试前备份恢复；`coupon` 可用 9、`points_exchange` 可用 19、实物 4、虚拟 49/19 等回到测试前。
- 测试期间产生的 6 个快照（>31）已删除。
- 测试前备份/临时脚本/账号文件已清理，不在仓库或 secrets 中残留。

## 7. 修复与复测（1.31.4-beta-173）

已对 P0-1 / P0-2 做了修复，并用同样的真实 HTTP 并发复测：

- **P0-1**：新增 `Support\Db_Errors` 统一识别 1213/1205/1020/deadlock/record-changed；`Draw_Service` 不再只按中文文案判断，优先读 `WP_Error` 的 `retryable` 数据；`Settlement_Service` 在 `rollback()` / audit 查询之前捕获 `$wpdb->last_error`（否则错误被后续成功查询清空，1020 会被误判成业务失败），并把 `retryable` 与 503/409 一起回传。Admission 限流改为 429，保护服务 503。
- **P0-2**：`Settlement_Service::replay_result()` 按请求行重建 `request_id/prize/award/cost/board`；同 UUID 后到者不再返回空奖品。
- 复测（2 个新账号、真实会话）：
  - 同 UUID 5 并发：5 个响应全部带 `request_id=204/211` 与完整奖品；只有 1 条 request、1 次扣费。
  - 6 并发（2 用户 × 3）：**6/6 成功**；修复前同类请求会出现 409「资产不足」/500「奖池库存不存在」。日志仍会出现 1020，但重试后请求成功，最终状态一致。
  - 复测后再次恢复库存/卡密/预算/设置/快照指针并删除临时账号；`coupon` 9、`points_exchange` 19、实物 4、虚拟 49/19、当前快照 31。
- `composer test`：**1216 tests / 6090 assertions / 5 skipped**（新增 `LotteryDbErrorsTest` 与「已结算请求重放带完整奖品」用例）；PHPStan、PHPCS、PHPCompatibility、`npm run build` 全过。

**仍未修**：快照冻结/骰子棋盘、预算跨零点、事件序号竞争。这些不造成超发，但属于下一批健壮性工作。

## 8. 第二批修复（1.31.4-beta-174）

### 8.1 卡密表去掉 `CAST(other AS CHAR)`，恢复索引

`Prizes::claim_card()` / `claimed_card()` / `update_card_meta()` 原来写 `CAST(other AS CHAR)=%s`，索引失效后 `SELECT ... FOR UPDATE` 会扫/锁大量行。现在统一改成 `other=%s`；`Wp_Theme_Assets::card_counts()` / `card_batches()` 的 `CAST` 也一并去掉。

- `EXPLAIN`（demo）：`SELECT ... WHERE type='coupon' AND status='0' AND other='choujiang-youhuima'` 走 `other` 索引（key_len 3075，rows=9），不再全表。
- 真表探针：临时插入一张 coupon 行 → `claim_card()` 返回 1、`claimed_card()` 取回同一行、`update_card_meta()` 成功；随后删除临时行。
- `card_batches()` / `card_counts()` 在 demo 真表上仍返回 9/10、19/20，统计与标记折叠不变。

### 8.2 Recovery 不再覆盖已成功的结算

新增 `Requests::fail_admitted( $id, $message, $now )`：`UPDATE ... WHERE id=%d AND request_status='admitted' AND award_status='processing'`，只有实际改到 1 行才返回 true。`Recovery_Service::fail()` 改走这条路径，没改到行时不计数、不写 recovery 审计，避免 CLI recovery 与在线 settlement 并发时把已成功记录翻成 failed。

测试：`LotteryRepositoriesTest` 新增 `test_requests_fail_admitted_is_guarded`；全量 1217 tests / 6096 assertions / 5 skipped，PHPStan、PHPCS、PHPCompatibility、`npm run build` 全过。

## 9. 第三批修复（1.31.4-beta-175）

### 9.1 过期请求按实时上下架状态复核

快照是冻结视图，停用/删除奖品后，**admitted 很久才结算**的请求（崩溃恢复、隔很久用同 UUID 重试）仍可能按旧快照发已下架奖品。现在：

- `Settlement_Service::STALE_REQUEST_SECONDS = 120`；只有 `created_at` 超过 120 秒的请求才复核；
- 新增 `Prizes::is_active_item()`：`pools.status=1 AND pool_items.status=1 AND prize_catalog.status=1 AND purpose='main'`；
- 过期请求选中的奖已下架时抛「奖品已下架，本次不扣费也不计次数」，整单回滚，不发奖、不扣费、不计次。

正常 1 秒内结算的请求仍按 admission 快照执行，不额外查库。单测覆盖「过期请求 + 下架奖品」拒绝路径。

### 9.2 骰子棋盘在 admission 时冻结

原来 `settle_dice()` 读**实时**棋盘，管理员在 admission 与 settlement 之间改棋盘会让同一个骰子点数落到不同格。现在：

- `Draw_Service::draw()` 对 `dice` 在准入事务内把 `boards` 行、`board_tiles`、规则和 `snapshot_hash` 写入请求 `result_json.board_snapshot`；
- `Settlement_Service::settle_dice()` 优先使用冻结棋盘，不再读实时棋盘；没有冻结数据的旧请求才回退实时棋盘并做哈希校验；
- 冻结棋盘会重新计算哈希，损坏/不一致直接拒绝。

**实测**（demo）：直接调用 `Draw_Service::draw()` 准入一局（请求 218，冻结 24 格），随后删除在线 `boards`/`board_tiles`，再调用 `settlement_service()->settle()` —— 仍成功结算，`board_id=1`、`dice=6`、奖品「红包 0.20」。之后恢复棋盘并删除测试账号。

### 9.3 预算跨零点不再分裂

`Budgets::reserve()` / `spend()` 和 `Budget_Service` 增加可选 `$period`；`Settlement_Service` 在事务开始时取一次 `$today`，reserve 与 spend 都传同一个 period。跨零点结算不会再出现「预占在昨天、核销在今天」导致整单回滚。

### 9.4 事件序号串行化

`Events::add()` 的 `MAX(event_seq)+1` 在非事务调用方（grants/claims/records）可能并发写同序号。现在用 `GET_LOCK('sakura_lottery_events_<request_id>', 2)` 包住「读 max + insert」，`finally` 释放；锁超时则照常尝试一次 insert，失败返回 false。事务内调用方仍由 draw_lock 保护，命名锁只是补上非事务路径。

**验证**：全量 **1221 tests / 6114 assertions / 5 skipped**；PHPStan、PHPCS、PHPCompatibility、`npm run build` 全过。新增/更新用例：骰子准入冻结棋盘、过期请求拒绝下架奖品、显式预算 period、事件 GET_LOCK、下架状态查询。

**仍未做**：控制器 UUID 正则仍是任意格式（服务层只收 v4，非 v4 会 500 而不是 400）；`daily` 计数一例未复现；`Events` 命名锁在锁超时后的极端竞争仍可能丢一条事件（不丢账）。

## 10. 收尾小项（1.31.4-beta-176）

### 10.1 UUID 校验收敛

`Draw_Service::is_valid_uuid()` 成为唯一校验源（v4 格式）；`Draw_Controller` 直接调用它，非 v4 在进入任何事务前返回 **400 `request_id_invalid`**，不再落到服务层变成 500。

demo 实测：v1 UUID `11111111-1111-1111-8111-...` → `400 request_id_invalid`；两个 v4 顺序请求 → 200 且 `daily.total_used=2`、两条 settled、无重复。

### 10.2 事件命名锁超时补强

`Events::add()` 锁等待从 2 秒改为两次 1 秒尝试；未拿到锁时 insert 最多重试 3 次并退避，让 autocommit 调用方可看到竞争行后取下一个序号。锁内仍只 insert 一次。

demo 实测：两个独立 `wp eval-file` 进程同时对 request 219 写 `probe` 事件，两个都 `ok=true`，写入 `event_seq=3` 与 `4`，无重复/丢失；测试事件随测试请求一起清理。

### 10.3 daily 计数一例

用新账号 103 顺序抽 2 次：`daily.free_used=2, paid_used=0, total_used=2`，两条 request 均 settled，与计数一致；同用户并发 5 次（早前）也是 5/5。之前用户 90 的「2 条 settled、daily=1」未能复现，结合测试期间 item 29 被外部改动，暂按外部改库/人工操作处理，不做代码变更。

**验证**：1222 tests / 6117 assertions / 5 skipped；PHPStan、PHPCS、PHPCompatibility、`npm run build` 全过；demo 请求 79、卡密 9/19、快照 31、测试账号与事件已清理。
