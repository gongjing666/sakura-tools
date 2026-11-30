# 媒体库「用户文件夹」活跃度排序与待办徽标（期一方案）

> 状态：设计定稿，待开工（本轮未写代码、未改版本号、未部署）  
> 日期：2026-11-28  
> 来源：与开发者的讨论（方向提案 → 三轮修订，已确认 4 条决策）  
> 目标：sakura-tools 1.30.1 → 1.30.1-beta-N，PHP 8.2+ / WP 6.4+  
> 作用页面：媒体库（upload.php）左侧「用户文件夹」面板  

## 0. 一句话

把「用户文件夹」从一份按 ID 排列的用户名清单，改成「最近谁在上传、谁有删除申请等我处理」的视图。
**排序键用可索引的时间戳，不用聚合值；时间窗只做过滤；待办用强调色徽标。**

## 0.1 定稿的四条决策（开发者已确认）

| # | 决策 | 原话/依据 |
|---|---|---|
| C2 | 时间窗一律**滚动窗口**：近 7 / 30 / 365 天，不用自然周/月/年 | 滚动窗口（近 7/30/365 天） |
| C3 | 「待审」徽标用强调色 `--g-accent`，不整行染色、不加红绿状态色 | 1.可以 |
| C4 | 默认排序「最近上传」，默认范围「近 30 天」；「全部」为显式选择 | 2.认可 |
| K1 | 量级：现状 1w 用户 / 1w 文件，但 **10w 用户要提前纳入设计** | 10w量级可提前考虑 |

## 1. 背景

开发者提出的方向（原文要点）：

- 文件管理在后台媒体库新增了虚拟文件夹列表，现在只展示用户虚拟文件夹和对应的文件数量。
- 场景：注册用户很多、上传权限放得比较开，会生成很多用户根文件夹，但不是所有用户都会上传文件。
- 想法：左侧列表做筛选和自动排序；用户行增加上传数/申请删除数；红绿标识，申请删除用红色，形如「+ 数量/- 数量」。
- 默认按天新增数量降序；管理员可查「新增 / 申请删除」按周、按月、按年升序降序排列。

本方案保留其中的**信息需求**（谁在动、谁在等我处理），改掉了**承载方式**（不用聚合值排序、不做两排共 12 种组合的控件）。

## 2. 现状（已核对的代码与数据）

### 2.1 树是怎么长出来的

- 面板由 PHP 打壳：`src/UserFiles/Media/Media_Hooks.php:1451` 输出 `<aside class="sufm-tree">` 与空的 `<ul id="sufm-tree-list">`；文案表在 `:1330-1460`。
- 数据由纯 JS 拉取：`assets/media-folders.js:180` 的 `load()` 请求 `GET /sufm/v1/admin/folders?per_page=50&page=N&search=`。
- 服务端：`src/UserFiles/Repositories/Folders.php::admin_page()` `:297`
  - 用户根集合 = 有 `wp_capabilities` 的站点成员 ∪ `sufm_files` 里的 owner_id（未 purged）∪ 活跃 `sufm_folders` 的 owner_id（`:303`）——**空用户是刻意包含的**，所以「注册一万就是一万行」是设计后果，不是 bug。
  - 分页：`ORDER BY roots.id ASC LIMIT 50 OFFSET n`（`:314`）+ 一次 `COUNT(*)`（`:313`）+ 多取一行判 has_more（`:317`）。
  - 每页计数：`admin_tree()` `:323` 的一次 `GROUP BY owner_id, folder_id`（`:330`）。
  - 搜索：服务端对全量 union 搜索昵称/登录名/ID/文件夹名（`:306-310`）。
- 单个用户的目录树按需加载：`loadOwner()` → `admin/folders?owner_id=N`。
- REST 入口：`src/UserFiles/Rest/Controller.php::admin_folders()` `:1574`。

### 2.2 已经存在但没被这个面板用起来的东西

| 能力 | 位置 | 现状 |
|---|---|---|
| 删除申请状态机 + 索引 | `Schema.php:339`（`owner_status(owner_id,status,id)`） | 树里完全没体现 |
| 按 owner 统计待审 | `Requests::pending_counts_by_owner()` `:185` | 只在 `admin_users` 用过（`Controller.php:2238`） |
| 媒体列表按申请过滤 | `sufm_request` / `sufm_request_status`（`Media_Hooks.php:412-420`、`:1756`；SQL 在 `Library_Filter::where()` `:58-71`） | 已可用，树没接上 |
| 每用户一行账本 | `sufm_usage`，PK `owner_id`（`Schema.php:273-280`） | 有字节、无时间 |
| 独立的用户表 | `assets/ui/src/files-queue/users.jsx` + `GET /sufm/v1/admin/users`（`Controller.php:2208`），列含 files/folders/pending/quota/处罚 | 排序固定按 ID |

### 2.3 缺什么

1. **没有时间维度**：`sufm_files.created_at` 存在但**没有索引**（生产 `SHOW INDEX` 实见：只有 `attachment_id`、`owner_folder_lifecycle`、`owner_lifecycle`、`owner_group_lifecycle`）。
2. **没有每用户的时间戳**：不知道谁「最后一次上传」是什么时候。
3. **树上没有待审信息**：管理员必须离开媒体库去「文件管理 → 用户」才知道谁有申请。
4. **默认排序 `roots.id ASC` 对人没有意义**。

### 2.4 规模

- 2026-11-28 生产只读实查：**5 个用户 / 136 个附件 / 162 条 `sufm_files` / 3 个有文件的 owner**。
- 设计量级：现状 1w 用户 / 1w 文件；**10w 用户必须提前考虑**。
- 结论：这件事现在是「未来规模」的假设而非当下故障，所以按分期做，别为假想压力预支复杂度。

## 3. 结论：做什么、不做什么

### 3.1 采纳

1. 用户行加「近 N 天新增」与「待审申请」两个数（形态见 4.3）。
2. 默认按「最近上传」降序 + 默认范围「近 30 天」。
3. 滚动窗口 7 / 30 / 365 天。
4. 排序一个下拉、范围一个下拉（不铺按钮墙）。

### 3.2 不采纳，及理由

| 提案 | 不采纳的理由 |
|---|---|
| 默认按「新增数量」降序 | 聚合值做排序键 = 数据库必须先对全部用户算完聚合才能比较，10w 下无法索引；改用 `last_upload_at` 标量 |
| 周/月/年 × 升/降两排按钮 | 12 种组合，面板约 240px 放不下；真正有用的不超过 5 种 |
| 红色标「申请删除」 | 违反铁律 8（颜色只用令牌，强调色只有 `--g-accent`）；待办用强调色徽标表达 |
| 绿/红双色文件标识 | 同上；「绿 = 正常」在后台没有既有语义，加了等于制造一套新语义 |
| 自然周/月/年 | 已定滚动窗口（C2） |

### 3.3 两个被推翻的中间判断（留作推理记录）

1. 「默认按活跃排序会破坏位置记忆」→ **在 1w–10w 用户下不成立**：没人靠第 37 页的位置找用户，都靠搜索（服务端全量搜索已具备）；而现在的默认是 id 升序，本来就不承载可读意义。
2. 「跨时间窗聚合是主要成本」→ **在 1w 文件下不成立**（几毫秒）。10w 下真正的成本是**根列表 union 的物化与 `COUNT(*)`**，它现在就存在，与本功能无关。

换句话说：这个方向值得做，但不是按「按日新增数量排序」做，而是按「最近活跃 + 待办徽标」做。

## 4. 设计

### 4.1 排序键：`sufm_usage.last_upload_at`

- 类型 `datetime NOT NULL DEFAULT '0000-00-00 00:00:00'`，加 `KEY last_upload_at (last_upload_at)`。
- 写入点：`Quota.php:364`（提交字节的那条 UPDATE）补 `last_upload_at = %s`。
- **不写**：`Quota.php:497`（释放/删除）——否则删文件会把「最近上传」推到未来。
- 语义：表示「最后一次字节提交成功」的时间，不表示文件仍存活。用户把文件删光后时间戳保留——这正是「最近活跃」该有的语义，而不是「最新文件时间」。

### 4.2 查询形态

```sql
SELECT roots.id
FROM (<union: 见 admin_page>:303) roots
LEFT JOIN {usage} u ON u.owner_id = roots.id
WHERE roots.id > 0
  [AND 搜索条件]
  [AND u.last_upload_at >= %s]        -- 仅当 range != all
ORDER BY u.last_upload_at DESC, roots.id ASC
LIMIT 51 OFFSET n
```

- `last_upload_at` 为 0/NULL（从未上传）时，DESC 天然排在最后，不需要 COALESCE。
- **必须带 `roots.id ASC` 兜底**：大量用户并列，缺少兜底键时 `LIMIT/OFFSET` 会漏行或重行——这是本功能最容易出的 bug。
- 范围收窄到近 30 天时，优化器可从 `last_upload_at` 索引驱动取前 50 就停；选「全部」时退化为 10w 行 filesort（显式选择，可接受）。

排序选项（开发者 2026-11-28 定稿的 5 项，第四轮改动后）：

| 选项 | `sort` 值 | ORDER BY 键 |
|---|---|---|
| 按用户 ID（列表第一项） | `id` | `roots.id ASC` |
| 新增（多→少，默认） | `recent_desc` | `us.recent_<窗口> DESC, roots.id ASC` |
| 新增（少→多） | `recent_asc` | `us.recent_<窗口> ASC, roots.id ASC` |
| 申请删除（多→少） | `pending_desc` | `us.pending_requests DESC, roots.id ASC` |
| 申请删除（少→多） | `pending_asc` | `us.pending_requests ASC, roots.id ASC` |
| （范围下拉：近 7 天 / 近 30 天 / 近一年 / 全部） | — | 决定 `recent_<窗口>` 取哪一列；`全部` 用 `files_total` |

`recent_<窗口>` 指 `recent_7d` / `recent_30d` / `recent_365d`：**计数列跟着范围走**，选「近 7 天」就按 7 天计数排序，不需要重算 SQL。

### 4.3 UI

面板宽约 240px，布局：

```
┌ 用户文件夹              [新文件夹][×]
│ [重命名][删除][子文件夹]
│ [搜索用户昵称、登录名或 ID      ]
│ [新增（多→少）▾] [近 30 天 ▾]
│ 全部媒体                  136
│ 未分配媒体                  0
│ ▸ admin #1            +8  -1  11
│ ▸ 未归类
│ [加载更多]
```

- 两个下拉并排在搜索框下，沿用 `.sufm-tree-actions` 的 `display:flex; gap:6px; padding:0 6px`（`assets/media-folders.css:143`）。
- 用户行右侧是一组计数（`.sufm-node-metrics`），**放在总数左边**：`+N` 绿（`--sufm-success`，窗口内新增）、`-N` 红（`--sufm-danger`，待审申请，可点击跳待审筛选）；总数仍在最右。
  - 色值集中定义在 `body.upload-php.sufm-tree-active`（`--sufm-success:#00a32a` / `--sufm-danger:#d63638`，即 WP 后台的成功色与错误色），要改只改这一处。
  - 间距统一 10px：组内 `gap:10px`；到总数因行内 flex gap 是 7px，再补 `margin-right:3px`（CSS 里有注释），实测两处都正好 10px。
  - 保留 `+` / `-` 符号：不依赖颜色也能读懂，色弱场景不丢信息。
  - 注：`upload.php` 不加载 `assets/ui/tokens.css`，`--g-accent` 在该页取不到值，所以这一页的色值必须落在柜体自己的变量上。
- 点徽标 → `go({ sufm_owner: id, sufm_folder: '', sufm_folder_mode: '', sufm_request_status: 'pending_review' })`。`queryValues()`（`media-folders.js:79`）已含该键，筛选表单的隐藏域会自动带上，不需要新过滤逻辑。
- 选择持久化：localStorage 键 `sufmTreeSort` / `sufmTreeRange`（照 `sufmTreeOpen` 的写法）。
- 空态：范围内 0 人时显示「最近 30 天没有用户上传」+ 「查看全部」按钮（把范围切到全部），避免看起来像坏了。
- 390 宽：面板是抽屉，两个下拉各占一半，`min-width: 0` 防溢出。

### 4.4 计数口径（必须统一）

| 数字 | 定义 |
|---|---|
| 文件数（已有） | `sufm_files` JOIN `wp_posts`，排除 `trash` / `auto-draft`（`Folders.php:330`） |
| 近 N 天新增 | 同口径 + `sufm_files.created_at >= 截止` |
| 待审 | `delete_requests.status = 'pending_review'`，**不受窗口影响**（40 天前的申请比昨天的更该处理） |

已知技术债（记录，不在期一修）：`Files::counts_by_owner()`（`Files.php:656-681`）不 JOIN `wp_posts`、也没排除回收站，`UsersCard` 用的这套数字与树里的可能不一致。期一新增的计数一律走**树的口径**。

## 5. 施工清单（期一）

### 5.1 数据层

1. `src/UserFiles/Schema.php`
   - `usage` 表（`:273-280`）加 `last_upload_at` 与 `KEY last_upload_at`；
   - `VERSION`（`:29`）`1.7.0` → `1.8.0`；
   - 升级路径已存在：`admin_init` → `Module::maybe_install()`（`Module.php:70`）→ `Schema::maybe_install()`（`Schema.php:79`），不需要新钩子。
2. `src/UserFiles/Services/Quota.php:364` 提交语句补 `last_upload_at = %s`。
3. 历史回填：升级时一次性 `UPDATE usage u JOIN (SELECT owner_id, MAX(created_at) AS t FROM sufm_files GROUP BY owner_id) f ON f.owner_id = u.owner_id SET u.last_upload_at = f.t`，用 option 锁防重跑。**不回填的后果**：老用户全部排在末尾，直到他们再传一次文件。建议回填。

### 5.2 查询层

4. `Folders::admin_page()` 增加参数 `$sort = 'recent'`、`$range = 30`：白名单校验后从映射数组取 ORDER BY 片段，**绝不拼接请求里的字符串**。
5. `admin_tree()` 返回值补 `last_upload_at` / `recent` / `pending` 三个字段。
6. 新增一个按 owner 批量取 `recent` 与 `pending` 的方法，并把现有 `:330` 的聚合合并进去（同一 JOIN 里用 `SUM(CASE WHEN created_at >= %s THEN 1 ELSE 0 END)`），避免为同一页发三次查询。
7. `Controller::admin_folders()`（`:1574`）透传 `sort` / `range`：`sanitize_key` + `in_array` 双校验。

### 5.3 前端

8. `Media_Hooks.php` 面板壳里加两个 `<select>`（带 id 与 aria-label），文案进 `strings` 数组。
9. `assets/media-folders.js`：
   - 启动读 localStorage 作为初始值；`change` 时存下 + `page = 1` + 重新 `load(false)`；
   - `load()`（`:180`）拼上 `&sort=…&range=…`；
   - 行渲染处（`:141` 计数旁）加徽标节点与点击跳转。
10. `assets/media-folders.css` 新增 `.sufm-tree-sort` 行与 `.sufm-node-badge` pill（只用令牌，不新增色值）。
11. `languages/sakura-imgopt.pot` 重新生成。

### 5.4 与上一轮口头清单的差异（需开发者确认一次）

- 上一轮口头说「排序下拉 6 项」（含文件最多/最少、待审最多）；期一只做 4 项。
- 原因：那 3 项同样需要全量聚合，等于把 10w 风险提前引入；它们是**非默认**选项，可以放到期二用「仅在显式选择时才聚合」的方式补。

## 6. 验证

### 6.1 静态

```
php -l <改动的每个 PHP 文件>
node --check assets/media-folders.js
composer test && composer phpstan && composer lint:strict
composer lint:compat
git diff --check
```

### 6.2 单测（新增）

- 非法 `sort` / `range` 回落默认；
- 并列时按 id 稳定：构造两个 `last_upload_at` 相同的 owner，翻两页无重复、无遗漏；
- `range` 过滤生效；`pending` 不受 range 影响；
- `recent` 与树里的「文件数」口径一致（回收站附件不计入）。

### 6.3 真机（需开发者指定环境）

- 1440 与 390 两个宽度；
- 切换排序/范围后列表与计数一致，刷新后选择仍在；
- 三个空态：0 待审、0 新增、范围内 0 人；
- 点徽标落到媒体列表且已按 `pending_review` 过滤。

## 7. 风险与已知限制

| 风险 | 说明 | 处理 |
|---|---|---|
| 分页漂移 | 期间有人上传导致顺序变化，翻页可能看到重复项 | 接受：这是活跃度视图的固有语义；兜底键保证不丢行 |
| 「全部」范围慢 | 10w 用户下 filesort | 显式选择；默认近 30 天 |
| 根 union 本身 | 10w 下 `COUNT(*)` + 物化是主成本 | 不在本方案内，单独立项（物化 owner 表或短 TTL 缓存） |
| 口径不一致 | 树与 `UsersCard` 的文件数定义不同 | 期一统一走树口径，另记技术债 |
| 历史数据 | 老用户 `last_upload_at = 0` 排末尾 | 升级时一次性回填 |

## 8. 后续（期二 / 期三）

- **期二**：「文件管理 → 用户」表加「近 7 天新增」「待审」两列与表头排序（那里 `per_page` 25/50，排序按需查询）；媒体树补「文件最多/最少、待审最多」三个选项。
- **期三**：只有需要「精确的新增排行」时才上 `sufm_activity(owner_id, day, uploads)` 汇总表；当前量级不需要，做了就是拿空表换复杂度。
- **独立项**：根 union 的物化与 `COUNT(*)` 优化（10w 时的主要成本，与本功能无关）。

## 9. 已定（2026-11-28 开发者确认）

1. **验收环境：`demo.example.com`**（实验站，PHP 8.4 / MariaDB 12.3 / WP 7.1.5，与生产同版本；整目录 rsync 同步，必须带上 `assets/ui/dist/admin-app.js`）。生产站不用于本次验收。
2. **`last_upload_at` 回填历史**：升级时一次性回填，用 option 锁防重跑（见 5.1 第 3 条）。
3. **采用本方案**：期一排序下拉 4 项（最近上传↓ / 最近上传↑ / 按 ID）+ 范围下拉；「文件最多 / 最少、待审最多」按 5.4 留到期二；「有待审」不做 chip，用徽标 + 排序表达。

## 10. 实施与验收记录（2026-11-28）

**状态：期一已实现并在实验站验收通过**（`1.30.1-beta-3`）。计数形态在第二轮按开发者反馈改成「颜色区分 + 放总数左边 + 10px」，见 §4.3 与 §10.2。

### 10.1 落地清单（实际改动）

| 文件 | 改动 |
|---|---|
| `sakura-tools.php` / `readme.txt` | 三处版本号 → `1.30.1-beta-3` |
| `src/UserFiles/Schema.php` | `usage` 加 `last_upload_at` + `KEY`；`VERSION` 1.7.0→1.8.0；安装时一次性回填 |
| `src/UserFiles/Services/Quota.php` | 提交字节的 UPDATE 追加 `last_upload_at`（释放语句未动） |
| `src/UserFiles/Repositories/Folders.php` | 新增 `sort_orders()` / `order_by()` / `range_cutoff()`；`admin_page()` 加 `sort`+`range`；`admin_tree()` 加 `last_upload_at`/`recent`/`pending` |
| `src/UserFiles/Rest/Controller.php` | `admin_folders()` 透传两个参数 |
| `src/UserFiles/Media/Media_Hooks.php` | 面板加排序/范围两个下拉；新增 4 条文案 |
| `assets/media-folders.js` | 选择持久化、请求带参、`.sufm-node-metrics`（`+N` 绿 / `-N` 红，插在总数前）、待审点击跳转、窗口空态 |
| `assets/media-folders.css` | `.sufm-tree-sort` 行、`.sufm-node-metrics`（`gap:10px`）、`.sufm-node-recent`（成功色）、`.sufm-node-badge`（错误色）、两个色变量 |
| `tests/UserFilesFolderSortTest.php` | 4 条：白名单回落、id 兜底、注入不生效、滚动窗口 |

### 10.2 验证结果

- PHPUnit：**1000 tests / 4577 assertions / 5 skipped（全绿）**；PHPStan level 5 `[OK] No errors`；PHPCS 0 error / 0 warning；PHPCompatibility 0 error / 0 warning。
- `php -l` 全部改动文件通过；`node --check assets/media-folders.js` 通过；`git diff --check` 干净。
- demo 升级：`sufm_schema_version=1.8.0`，`wp_sufm_usage` 出现 `last_upload_at`（`MUL` 索引），回填 1/1。
- 浏览器（1440×900）：默认 `recent_desc` + `30d`；`admin #1` 显示 `11` 与 `+11`；切「全部」时 chip 消失（无量窗时不重复报数），切回恢复。
- 待审徽标端到端：建真实申请（request 220）→ 行内出现 accent 色 pill `1`、`title` 正确 → 点击后 URL 变 `?sufm_owner=1&sufm_request_status=pending_review`、媒体网格只剩 1 项 → 撤回后 `status=withdrawn`、`pending_request_id=0`、徽标消失 → 测试数据已删除（requests=0 / locked=0）。
- 390×844：抽屉面板 320px，两个下拉各 138.5px，无横向溢出；控制台 0 error / 0 warning。
- 计数改版（第二轮）：DOM 顺序实测 `… > name > metrics > count > more`；`file-1 #17` 同时出现 `+8`（`rgb(0,163,42)`）与 `-1`（`rgb(214,54,56)`），组内间距 **10px**、到总数 **10px**；`admin #1` 只有 `-1`（红）。点 `-1` → `?sufm_owner=17&sufm_request_status=pending_review`、媒体网格 1 项。测试申请已撤回并删除（`requests=0` / `locked=0`）。
- 版本号：本轮 JS/CSS 改动本身该写 `beta-2`，但工作区里另一个会话已先占用 `beta-2`（它在改 `src/S3/*`），因此本轮把三处推到 `beta-3`；同步到实验站时只拷了本轮的 4 个文件（`assets/media-folders.js|css`、`sakura-tools.php`、`readme.txt`），没有整目录覆盖，避免把别人未完成的 S3 代码带上实验站。

### 10.3 环境注意（不是代码问题）

- 部署后首次请求可能命中 **opcache 未失效**的旧 PHP 类：页面会拿到不含 `recent`/`pending` 的响应，行上不显示 chip。刷新一次即正常；生产部署时若有 opcache，`opcache.validate_timestamps` 相关设置需留意。

### 10.4 未做（有意）

- `languages/sakura-imgopt.pot` **未更新**：仓库惯例是发版时统一重生成（当前 pot 头仍是 1.28.1），本次随发版一起处理。
- 「文件最多/最少、待审最多」三个排序项、期二/期三内容均未动（见 §8）。

### 10.5 截图


## 11. 计数徽标「闪一下又消失」（2026-11-28 第二轮修复）

**现象**：刷新媒体库时，admin 行先画出绿色 `+11`，几百毫秒后消失；直接看接口又能拿到 11。

**成因**：同一份 UI 被两条渲染路径先后写过，而这两条路径对 `range` 的解释不一致。

1. `load()` 拉 `admin/folders?…&range=30d`，owner 行带 `recent: 11` → 画出 `+11`。
2. `load()` 完成后，对「展开中的用户」和「URL 里正在筛选的用户」再各拉一次 `admin/folders?owner_id=1`（`media-folders.js:221`），这条**不带 `range`**。
3. 控制器把缺失的 `range` 原样传成 `''`；`admin_page()` 里 `range_cutoff('')` 返回 `''`，于是 `admin_tree( $ids, …, '' )` 走 `0 AS recent` 分支 → 返回 `recent: 0`。
4. `mergeOwners()` 用 `Object.assign` 覆盖整行 → `recent` 从 11 变 0 → 徽标消失。**不是画错，是被另一次请求擦掉。**

**根因**：同一个参数缺省时有两种含义。签名写着 `$range = '30d'`，但控制器总是显式传值，`''` 又在 `admin_page()` 里被解释成 `all`（无时间窗）——于是「没传」和「用户选了全部」变成同一件事，列表与单用户刷新对同一个用户给出不同的 `recent`。

**修法（同源，不靠延迟显示掩盖）**：

1. `Folders::normalize_range()`：空值/未知值一律回落 `30d`，`7d`/`365d`/`all` 原样通过。**缺省只有一个含义。**
2. `loadOwner()` 带上当前 `range`，展开或筛选某个用户时，计数与列表用的是同一个窗口。
3. `mergeOwners()` 只覆盖「有定义」的字段（跳过 `undefined`），将来任何缺字段的载荷都不会把已有计数抹成空。
4. 单测 `test_missing_range_falls_back_to_the_default_window()` 锁住语义，防回归。

**验证（demo.example.com，`1.30.1-beta-4`）**：

- 接口一致性：`range=30d` 时整表与单用户都返回 `recent: 11`；`7d` 两边也都是 11；`all` 两边都是 0（无窗口不出徽标）。**不带 `range`** 的单用户请求现在也回到 11。
- 首屏采样：在站点副本的脚本顶部临时插 50ms 采样器跑 5 秒，共 99 帧，状态只变一次——`空` → `file-1 #17=+8` / `admin #1=+11`（t=249ms），此后 96 帧完全稳定，不再出现「先有后无」。采样器验证后已从站点副本移除（仓库代码本来就不含它）。
- 自动化：`composer test` 1008 tests / 4601 assertions / 5 skipped 全绿；PHPStan `[OK]`；PHPCS、PHPCompatibility 无告警；`php -l`、`node --check`、`git diff --check` 通过。

**顺带记下的判据**：一个 REST 参数只要能被省略，就必须在服务端有唯一缺省语义；「省略 = 关掉某个过滤」这种写法迟早会让两条渲染路径打架。

## 12. 排序改成计数排序：汇总列方案（2026-11-28 第四轮）

**开发者的决定**：排序只保留 5 项——用户 ID 第一，其余四种是「新增 降序/升序」「申请删除 降序/升序」；计数不再每次聚合，改成**维护汇总列**（TTL 5 分钟自愈）。

### 12.1 数据

`sufm_usage`（schema `1.8.0 → 1.9.0`）新增：`recent_7d`、`recent_30d`、`recent_365d`、`files_total`、`pending_requests`、`counters_at`，加 `KEY recent_30d`。装/升级时一次性回填（`backfill_counters()`，`counters_at = 0` 做幂等闸门）。

### 12.2 写入（增量）

| 事件 | 位置 | 动作 |
|---|---|---|
| 上传提交 | `Quota::commit()` 的 usage UPDATE | `recent_7d/30d/365d +1`、`files_total +1` |
| 新建删除申请 | `Requests::create()` | `pending_requests +1` |
| 撤回 / 批准 / 驳回 | `Requests::withdraw/approve/reject` | `pending_requests −1`（`GREATEST(0,…)` 防负） |

**文件被删除/清退时没有接减量**：计数会在下一次刷新（≤5 分钟）自动纠正。这是 TTL 方案的既定取舍，不是遗漏；要立刻准确就在清理路径调 `Counters::release_upload( $owner, $created_at )`（方法已写好，按窗口判断该减哪几列）。

### 12.3 读取（徽标与排序同源）

- `admin_tree()` 不再聚合文件表算 `recent`/`pending`，直接读 usage 列；全表页也只多一条按 owner_id 的 IN 查询。
- `admin_page()` 的窗口筛选从 `us.last_upload_at >= cutoff` 换成 `us.recent_<窗口> > 0`（命中索引，选「全部」时不过滤）。
- `Folders::sort_orders( $range )` 按范围选列；`order_by( $sort, $range )` 白名单 5 键。

### 12.4 自愈刷新

`Counters::maybe_refresh()`：`sufm_counters_refreshed_at` 超过 **300 秒**就跑一次全量重算（`UPDATE … LEFT JOIN (SELECT … GROUP BY owner_id)`，两条语句），用 `sufm_counters_lock` 抢锁、60 秒可抢占，防并发重复。这是唯一还会扫文件表的地方。

### 12.5 验证（demo.example.com，`1.30.1-beta-5`）

- 回填：owner 1 = `11/11/11/11`，owner 17 = `8/8/8/8`（files_total / 7d / 30d / 365d），pending 均 0。
- 五种排序实测：`id` → #1,#17；`recent_desc` → #1(11),#17(8)；`recent_asc` → #17,#1；`pending_desc` → #1(-1),#17(0)；`pending_asc` → #17,#1。浏览器下拉 5 项与顺序一致，选择能持久化。
- 增量与回减：建一条申请 → owner 1 的 `pending_requests` 变 1；撤回后回到 0。
- 四关：PHPUnit **1009 tests / 4609 assertions / 5 skipped**；PHPStan `[OK]`；PHPCS、PHPCompatibility 无告警；`php -l`、`node --check`、`git diff --check` 通过。

### 12.6 取舍

- **过期只能靠重算**：30 天前上传的文件不会自己从 `recent_30d` 掉出去，所以 TTL 是必须的，不是优化。
- **数字最多旧 5 分钟**：这是开发者选的节奏；想更实时就把 TTL 调小，代价是重算更频繁。
- **排序键仍是标量**：`ORDER BY us.recent_30d DESC, roots.id ASC` 是普通排序，不需要 GROUP BY，10 万用户时不再出现物化聚合。

## 13. 统计与存储桶无关：实测（2026-11-28）

**问题**：这套「新增 / 申请删除 / 总数」是本地库算的，还是读存储桶？换桶会不会让它失效？

**结论**：只读本地库，换桶不影响。数据源只有三张表：

| 数 | 来源 | 条件 |
|---|---|---|
| `files_total` / `recent_7d/30d/365d` | `wp_sufm_files` JOIN `wp_posts` | `lifecycle <> 'purged'`、`post_type='attachment'`、`post_status NOT IN ('trash','auto-draft')` |
| `pending_requests` | `wp_sufm_delete_requests` | `status = 'pending_review'` |

全程没有一次 S3 请求；桶里有多少对象、桶切到谁，都不参与计算。

**实测（demo，两个国内桶）**：启用的腾讯云 `example-bucket-…`，另一个是缤纷云 `<bucket>`。

| 步骤 | bucket / active | owner 计数（files/7d/30d/365d/pending） | lifecycle | 面板 |
|---|---|---|---|---|
| A 切换前 | tencent | #1=11/11/11/11/p0  #17=5/5/5/5/p0 | active:20 purged:35 | 11/11, 5/5 |
| B 切到缤纷云 | bitiful | 同上，**逐项相同** | 同上 | 同上 |
| C 缤纷云下强制重算 | bitiful | 同上 | 同上 | 同上 |
| D 切回腾讯云 | tencent | 同上 | 同上 | 同上 |

换桶只改 `s3_options` 的镜像字段（`bucket`、`active_profile_id`、`upload_url_path`、`binding` 等），不碰 `wp_sufm_files` 与 `wp_posts`。测完与备份逐项比对：`enabled / bucket / active_profile_id / upload_url_path / no_local_saving / binding` 全部 same，两个 profile 都在。

**会变的情况（与桶无关，是文件本身变了）**：

1. 附件被清退/删除 → `lifecycle='purged'` 或 post 进回收站 → 计数**应该**变小；面板数的是「本地索引里还活着、附件仍是有效 post 的文件」，不是「桶里有多少对象」。
2. TTL 内（≤5 分钟）的增删还没进计数 → 数字暂时滞后，与桶无关。

**排查口径**：数字对不上时先看 `SELECT lifecycle, COUNT(*) FROM wp_sufm_files GROUP BY lifecycle` 与 `wp_posts` 的 `post_status`，再看 `sufm_counters_refreshed_at` 是否超过 300 秒；不需要去看桶。

**备份**：切换前的表备份在 `/tmp/demo-sufm-backup.sql`（5 张 sufm 表）与 `/tmp/s3_options.bak.json`（配置快照，含密钥，未外传）。

## 附：本轮核对过的生产数据（只读）

```
wp eval + SHOW INDEX（2026-11-28，prefix={prefix}）
users=5  attachments=136  sufm_files=162  owners_with_files=3  max_created=2026-11-22 13:04:23
sufm_files 索引：PRIMARY(id) attachment_id(attachment_id)
  owner_folder_lifecycle(owner_id/folder_id/lifecycle/id)
  owner_lifecycle(owner_id/lifecycle/id)
  owner_group_lifecycle(owner_id/lifecycle/mime_group/id)
  —— 没有 created_at 索引，确认 4.1 的判断
```
