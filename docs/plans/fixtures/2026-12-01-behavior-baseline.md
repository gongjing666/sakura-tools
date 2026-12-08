# 抽奖行为基线（旧插件 zibll-site-enhance 2.66.1）

> 日期：2026-12-01
> 环境：demo.example.com（WP 7.1.5 / PHP 8.4.28 / MariaDB 12.3.2，旧插件 2.66.1，schema 2.4.1）
> 脚本：`bin/lottery-baseline.php`（服务层 16 场景）+ 浏览器 HTTP 层（8 场景）
> 结果原始数据：`docs/plans/fixtures/2026-12-01-behavior-baseline.json`

## 0. 结论

- 服务层 **16/16 通过**；HTTP/领取层 **8/8 通过**；合计 24 个场景。
- 固定输入：站点 salt 本次固定（salt_tag 记在 JSON env 里）、UUID 由脚本显式生成/传入；时钟未冻结，但时间窗口场景通过显式 start/end 控制。
- **缺陷 #3 复现**：管理员带 `?zse_lottery_preview=1` 的 draw 返回 `success:true` 并写入 `request_id=22` —— 服务端确实不校验预览，会真实抽奖。
- 清理：`zse_options`、库存桶、预算计数器已恢复；探针用户的 requests/daily/claims/states/grants/events 已删除；仅 audit 表留下 22 行探针日志（原有 2 行）。

## 1. 服务层 16 场景

| # | 场景 | 期望 | 实测 |
|---:|---|---|---|
| 1 | activity_disabled | `activity_disabled`，不写请求 | PASS |
| 2 | activity_not_started | `activity_not_started` | PASS |
| 3 | activity_ended | `activity_ended` | PASS |
| 4 | activity_maintenance（schema_error） | `activity_maintenance` | PASS |
| 5 | invalid_game | `game_disabled` | PASS |
| 6 | invalid_request_id | `invalid_request_id` | PASS |
| 7 | free_draw | 首次免费：cost_amount=0、cost_type=none、积分只增不减 | PASS |
| 8 | paid_draw | 第二次扣 10 分，cost_amount=10 | PASS |
| 9 | replay_same_uuid | 同一 UUID 重放：不再扣费、requests 只有 1 行 | PASS |
| 10 | uuid_conflict | 同 UUID 换玩法：`request_conflict` | PASS |
| 11 | insufficient_points | 0 积分 + 免费用尽：`draw_failed`，积分不变 | PASS |
| 12 | daily_win_limit | 当日已中奖：返回含「上限」的失败 | PASS |
| 13 | budget_zero_reject | 预算 0 时 `reserve_budget=false`；调大后 reserve/spend 成功 | PASS |
| 14 | dice_draw | 骰子成功且 `board_position` 非空 | PASS |
| 15 | rate_limit_2s | 2 秒内第二次请求返回 `lottery_user_2s` | PASS |
| 16 | inventory_zero | 库存全 0 时抽奖失败且不扣费 | PASS |

## 2. HTTP / 领取层 8 场景

| # | 场景 | 期望 | 实测 |
|---:|---|---|---|
| 17 | 未登录 draw | HTTP 401 `login_required` | PASS |
| 18 | 未登录 claim | HTTP 401 `login_required` | PASS |
| 19 | 关闭态 draw（合法 nonce） | HTTP 400 `activity_disabled`，证明 nonce 通过 | PASS |
| 20 | 伪造 nonce draw | HTTP 403 `-1` | PASS |
| 21 | claim 不存在/不可领取 | HTTP 400「该奖品不能提交领取信息。」 | PASS |
| 22 | claim 缺字段（手机号非法） | HTTP 400「请完整填写收件人、联系电话和收货地址。」 | PASS |
| 23 | claim 合法信息 | HTTP 200「领取信息已提交。」；claims 行 submitted、requests 变 claim_submitted | PASS |
| 24 | **预览模式（缺陷 #3）** | 期望 403 不写库；实测 200 成功并写 request_id=22 | **FAIL（缺陷确认）** |

## 3. 复跑方式

```bash
# 服务层（会自行备份/恢复 options、库存与预算，并清理探针行）
wp --path=/path/to/demo-wordpress --allow-root eval-file bin/lottery-baseline.php
# 结果写入 /tmp/lottery-baseline.json；基线的固定 RNG 向量：
# salt=fixed-salt-for-baseline ctx=test-context seed=ad5341…9ec9 roll=223
```

HTTP 层需要在浏览器登录态下手动/脚本执行（页面 nonce 从 `window.zseLottery` 读取），当前是一次性验证，未固化为 Playwright 脚本。

## 4. 已知限制

- 时钟没有冻结（没有 libfaketime），时间相关场景用显式时间窗口控制；`created_at` 等字段记录的是真实时间。
- RNG 没有固定：每次抽奖结果随机，断言验证「扣费/幂等/预算/库存/错误码」等不变量，并额外用固定向量验证 RNG 复算一致性。
- audit 表保留 22 行探针日志（抽奖失败/成功审计），未删除；其余抽奖表已清空。
