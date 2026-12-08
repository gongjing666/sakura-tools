# 抽奖地基安全与性能审计报告

日期：2026-12-01；版本：`1.31.4-beta-15`；范围：安全 + 性能，**不含 UI 问题**（UI 另开新会话）。

## 结论

本轮发现并修复 6 类可复现风险；后台热路径与抽奖路径查询数下降，四关绿，demo 已回滚，生产插件/主题代码 0 改动。

## 一、安全缺陷（已修）

| ID | 严重度 | 位置 | 问题 | 修复 |
|---|---|---|---|---|
| S1 | 高 | `Settlement_Service.php:340`、`Claims_Service.php:136` | catch 把内部异常原文返回给玩家，数据库/表名/SQL 可能泄露 | 新增 `Support/User_Exception.php`；只有 User_Exception 的文案可见，其他统一「抽奖结算失败，请稍后再试。」/「领取失败，请稍后再试。」；完整原文只进审计 |
| S2 | 高 | `Draw_Service.php:262-264` | `WP_Error` 的 `data` 带 `db_error`，REST 会把 data 序列化给前端，真实 1213 的 SQL 可被看到 | 删除 `db_error`；内部错误存私有 `last_db_error` 供重试判断，只暴露 `retryable`；实测失败 data 仅 `{"retryable":true}` |
| S3 | 中 | `Module.php:224-239` | 反向代理场景取第一个 `X-Forwarded-For`，客户端可伪造首个值绕过 IP 限流 | 改取最后一个公网 hop（最接近代理的客户端）；直连公网仍忽略 XFF；过滤钩子保留 |
| S4 | 中 | `Records_Service.php:203` | 后台查看领取信息会解密手机/地址，但无访问审计 | 每次成功解密写 `claim/viewed` 审计（只带 request_id，不带 PII） |
| S5 | 中 | `Audit_Service.php:73-77` | 审计插入异常会掩盖原操作，甚至让错误路径二次抛异常 | 审计改 best-effort：`try/catch` 返回 false，不再影响主流程 |
| S6 | 低 | `State.php`/`Records_Service.php` 表存在检查 | `SHOW TABLES LIKE` 中 `_` 是通配符，可能匹配到相似表名 | 改 `information_schema.tables ... table_name=%s` 精确匹配 |

补充已修：claims 的 AAD 不匹配/篡改会失败；AAD 上线前无 AAD 密文和旧 base64 格式仍可解密（此前已验，本轮回归通过）。

## 二、性能优化（已测）

测试数据：demo 新表、1000 条 requests、PHP 8.4/MariaDB；CLI 无持久对象缓存；查询数取 `$wpdb->num_queries`，耗时为 10 次/5 次循环平均。

| 路径 | 优化前 | 优化后 | 说明 |
|---|---:|---:|---|
| `admin_init`（管理员） | 4 查询 / 0.62ms | **0 查询 / 0.01ms（热）** | `Schema::runtime_ready` 5 分钟短缓存；冷启动仍走一次真实校验 |
| `Lifecycle::maybe_install` | 4 查询 / 0.63ms | **0 查询 / 0.02ms（热）** | 同上；激活/卸载清除缓存，5 分钟后自愈 |
| 后台 `State::center` | 8 查询 / 1.32ms | **1 查询 / 0.82ms** | 7 个 COUNT 合并为 1 条多子查询 SQL，表检查走 ready 缓存 |
| 记录列表 `Records_Service::list` | 5 查询 / 1.83ms | **2 查询 / 1.27ms** | total/anomaly/pending 三个 COUNT 合并为 1 条条件聚合；表检查走缓存 |
| 单次抽奖 `Draw_Service::execute` | 40 查询 / 13.26ms | **30 查询 / 9.14ms** | `Wp_Theme_Assets` 增加请求级 points/balance 缓存，update/invalidate 清缓存；减少重复 `wp_usermeta` 读取 |

抽奖路径没有发现 N+1 查询；30 条中主要耗时是主题资产更新、预算/库存事务和 wpdb 元数据查询，属于结算必要成本。

## 三、验证证据

- 真实 1213（安全回归）：B 在 `INSERT requests` 收到 deadlock；失败 data=`{"retryable":true}`，无 `db_error`、无 SQL；该 UUID 落库 0 行。
- 重试回归：同一注入下 B 重试 1 次成功，`B=OK`，request 终态 `settled/pending_claim`。
- 代理：`REMOTE_ADDR=10.0.0.5`、XFF=`1.1.1.1, 8.8.8.8` → 哈希等于 `8.8.8.8`、不等于 `1.1.1.1`；公网直连时 XFF 被忽略。
- AAD：正确 id 解出「王五」；错误 user 返回 `claim_decrypt_failed`；篡改失败；无 AAD 旧格式可解。
- PII 审计：查看领取信息后 `claim/viewed` 行数 +1。
- 单测：`LotterySettlementTest::test_unexpected_exception_is_not_exposed` 断言内部 SQL 不出现，返回通用文案；1111 tests / 5225 assertions / 5 skipped 全绿。

## 四、静态与终态

- PHPUnit：1111 / 5225 / 5 skipped，exit 0；PHPStan `[OK]`；PHPCS 0；PHPCompat 0；`git diff --check` 干净。
- demo：`new=0 old=16`、option 无、cron 无、测试账号 0；`zse_options` SHA-256 `70708b00…` 与备份一致；管理员密码保持用户本轮指定的新密码。
- 生产：插件/主题/上传代码 0 改动；仅主题运行时 `wp-content/zib-temp/FunThrottleData.json|.lock` 有 mtime 变化，非本轮代码。

## 五、接受风险（未改）

- Redis 不可用时 fail-closed：可用性风险，安全上正确。
- 卡密库存 `card_counts()` 仍扫主题卡密表 `other`（longtext，无索引）；不做短缓存，避免超发。
- 后台管理员可查看完整领取 PII：`manage_options` 权限边界内，已加访问审计。
- 多级 CDN 下“最后一个公网 hop”可能仍是 CDN 边缘而非真实客户端；提供 `sakura_lottery_client_ip` filter 供站点覆盖。
- `wp_salt` 轮换会使旧 claims 无法解密；属运维约束，需备份/轮换流程。
- claims 提交无独立限流；同一用户只能覆盖自己的领取信息，风险低。
- `runtime_ready` 有最长 5 分钟陈旧窗口；卸载/激活会清除，手工删表需等缓存过期。
- 迁移/演练脚本需要 shell 与 DB 凭据；已限制 demo/非生产库名，密码走 `MYSQL_PWD` 环境而非命令行。
