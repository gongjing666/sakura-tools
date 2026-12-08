# 抽奖 16 表 RENAME 演练报告

- 时间：2026-12-01 09:54:13 CST
- 演练库：test_lottery_drill（独立库，demo 正本未动）
- 冲突测试：已存在一张目标表时 RENAME 被拒绝，16 张旧表保持原样（exit=1）
- 正向改名：16/16，耗时 37ms
- 引擎：InnoDB:16
- 行数/MAX(id) 对比：0 处差异（0 = 完全一致）
- 悬挂引用：requests=0，campaigns=0（0 = 无）
- 反向回滚：16/16 恢复，行数对比 0 处差异（0 = 完全一致）

## 逐表行数（迁移前 / 改名后 / 回滚后）

| 表 | 行数 | MAX(id) |
|---|---:|---:|
| requests | 0 | 0 |
| daily | 0 | 0 |
| claims | 0 | 0 |
| audit | 2 | 2 |
| states | 0 | 0 |
| campaigns | 1 | 1 |
| prize_catalog | 16 | 16 |
| pools | 2 | 2 |
| inventory_buckets | 16 | 16 |
| pool_items | 16 | 16 |
| probability_snapshots | 3 | 3 |
| budget_counters | 0 | 0 |
| grants | 0 | 0 |
| request_events | 0 | 0 |
| boards | 1 | 1 |
| board_tiles | 12 | 12 |
