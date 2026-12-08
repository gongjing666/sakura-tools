# 抽奖地基剩余 P2 清理报告（GCM AAD / 双池 / 卡密 / RNG 等）

日期：2026-12-01；版本：`1.31.4-beta-14`。前序报告：`2026-12-01-lottery-p2-verification.md`。

## 结论

本轮记录项已全部处理并验证：GCM AAD、双池校验、卡密类型/库存键白名单、台账单号旧格式、RNG 候选证据、日期交叉规则、Events 清洗。四关绿，demo 已回滚，生产 0 代码改动。

## 1. GCM AAD

- 新密文 `openssl_encrypt(..., $aad)`，AAD=`sakura_lottery_claim|request_id|user_id`；`Records_Service::detail()` 用 claim 行的 request/user 解密。
- 兼容：先按 AAD 解，失败再按旧无 AAD 解（AAD 上线前写入的新行），最后按旧 `secure_auth|nonce` 裸 base64 解。
- 实测：
  - 正确 ids → `赵六`；
  - 错误 user id → `claim_decrypt_failed`；
  - 篡改密文 → error；
  - 手工构造无 AAD 新格式 → `无AAD`（兼容通过）；
  - 旧 legacy 格式此前已验证可解。

## 2. 双池校验

- `Snapshot_Service::publish(..., bool $strict=false)`；Migration/CLI 的 `publish_snapshot()` 走 strict，管理端增量保存仍允许草稿。
- strict 规则：只对**启用**的 wheel/scratch 检查；池存在但无有效奖品时拒绝；未启用/未配置的玩法不阻断（支持骰子专场）。
- 实测（scratch 启用且奖品全停用）：
  - CLI `sakura-lottery snapshot` → `Error: Enabled scratch pool is empty.`
  - 关闭 scratch 后同命令 → Success；
  - 直接调用 strict publish → `RuntimeException:Enabled scratch pool is empty.`

## 3. 卡密白名单

- 类型白名单与旧实现一致：`coupon/vip_coupon/custom/balance_charge/points_exchange/vip_exchange`；库存键必须非空且不含 `_shipped_`。
- 无效配置在 `enrich_items()` 里 effective=0（不进入候选），`assign_card()` 再次拒绝。
- 实测：`custom` + `p3_batch` → 卡号/密码 `P3-PWD-OK`；`fix_card` 非白名单 → 库存耗尽拒绝。

## 4. 台账单号

- `order_num()` 恢复旧格式 `ZSE-<UPPER_OPERATION>-<uuid32>`，长操作名保留旧截断+hash 策略。
- 实测：`ZSE-AWARD-12345678123442348234123456789abc`。

## 5. RNG 候选证据

- Settlement 的 pool proof 追加 `eligible_items/eligible_hash/selected_pool_item_id/selected_range_start/selected_range_end`；`Rng_Service::verify()` 复算总权重、摘要、命中区间。
- 实测：新 proof 五键齐全、`verify=ok`；篡改 range → `rng_pool_selection_mismatch`。
- 无证据的旧 proof 仍可验证（向后兼容）。

## 6. 日期交叉与 Events

- `Settings::save()` 遇到 end<=start 时丢弃本次日期补丁，保留旧窗口；实测旧 `2026-12-01 10:00/2026-12-02 10:00` 在提交更晚 start 后保持原值。
- `Events::add()` 清洗允许连字符，按列长截断；实测 `foo-bar/ok-test` 落库。

## 7. 静态与终态

- PHPUnit `1110 tests / 5220 assertions / 5 skipped`，exit 0；PHPStan `[OK]`；PHPCS 0 error/0 warning；PHPCompat 0。
- demo：`new=0 old=16`、option 无、cron 无、测试账号 0；管理员 hash 已还原；`zse_options` SHA-256 仍为 `70708b00…`。
- 生产：插件/主题/上传文件 0 改动。

## 8. 仍未改（明确接受）

- Redis 硬依赖（旧实现一致；上线前置条件）。
- `lease_ttl` 固定 5000（旧默认同值，且不在 43 键内）。
- GCM 旧数据无法 retroactively 加 AAD（已用无 AAD 回退兼容）。
- Schema 额外形状校验、死代码、Events 以外的清洗、骰子登记预解析、coupon 类型语义、Requests update 0 行、快照 campaign 锁、资产台账精度/类型：均不影响资金/发奖正确性，保留记录。
