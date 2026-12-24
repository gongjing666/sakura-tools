# 文件管理模块：实现决定（DECISIONS）

方案来源：`/path/to/WordPress/user-files-design/`（README、docs/PROPOSAL.md、docs/SECURITY-DELETE.md、plugin-blueprint/DECISIONS.md、STRUCTURE.md）。本文件只记录落地时真正需要拍板、且以后改代码时必须遵守的决定；与方案冲突时以方案为准，新增项在文末单列。

## 1. 数据归属（对应方案 §12 决策 1）

- 文件身份 = WordPress attachment；虚拟目录只改变展示归属，不改磁盘路径、不改 URL。
- 只纳管 `sufm_files` 中有行、且 `source='userfiles'` 的附件；不按 `post_author` 收编任何已有媒体。
- 表全部 `{$wpdb->prefix}sufm_*`，schema 版本存 `sufm_schema_version`，`dbDelta` 在 `admin_init` / 激活 / WP-CLI 时幂等安装。

## 2. 权限（决策 2）

| 能力 | 谁 | 能做什么 |
| --- | --- | --- |
| `sufm_manage_own_files` | subscriber 及以上 | 上传、查看自己的空间、未锁对象改名/移动、新建目录 |
| `sufm_request_delete_own_files` | subscriber 及以上 | 提交/查看/撤回本人 `pending_review` 申请 |
| `sufm_admin_review_deletions` | administrator | 批准、驳回、撤销批准、标记需核实 |
| `sufm_admin_delete_files` + 每附件 `delete_post` | administrator | 选已批准项、预览范围、二次确认建批次、停止批次 |

写接口一律 `capability → nonce（cookie + X-WP-Nonce）→ 输入白名单`；`owner` 只由服务端 `get_current_user_id()` 决定，请求体里的 owner/approved/job/path 字段直接忽略。

## 3. 失败语义（决策 3、4）

- 上传：先 `Quota::reserve`，失败即中止；`wp_handle_upload` 或建 attachment 失败 → 删临时文件/附件并 `release` 预留，不留下半条记录。
- 删除：逐产物执行，单产物失败记 item `failed`，请求收口 `partial_failed`；已删产物不可撤销，界面明示"已完成部分无法撤回"。
- 通知投递失败只写 outbox 重试，不回滚业务状态。

## 4. 幂等（决策 5）

- 上传幂等键 `upload:{key}`；删除申请幂等键 `idempotency_key`；批次 job `dedupe_key = batch:{id}:{hash 前 24}`。
- 重复幂等键返回原结果，不重复扣额、不重复建 job。

## 5. 任务上下文与领取（决策 6）

- `sufm_jobs.context_json` 存 `{batch_id, requests:[{id,revision}]}`；worker 每次执行/重试前重读 `approval_revision` 与状态，不信任"当前配置"。
- 领取用 `UPDATE … WHERE id=%d AND state='queued'` 并要求影响 1 行；`fence+1`、`lease_until=+180s`；watchdog 把过期 `running` 改回 `queued`；`attempts` 达上限转 `dead`。

## 6. 删除证据与返额（决策 7）

- 返额只在"逐产物核实清理完成"后发生：路径必须 `realpath` 在 `wp_upload_dir()['basedir']` 内、非符号链接；`wp_delete_file` 后 `clearstatcache()` 再断言不存在；附件必须 `get_post()` 为空；随后事务内 `used_bytes -= charged_bytes` 并 `lifecycle='purged'`。
- 目录申请先删子树文件，`recursive_files()` 为空才置目录 `lifecycle='deleted'`（`active_slot=id` 释放唯一键）。
- 批准、撤销、停止都不返额；`stopped` 批次保留未完成项，可重新走审核。

## 7. 开关与默认值（决策 11 / §0.5）

- 唯一默认值来源：`Nboke\UserFiles\Settings::DEFAULTS`（通过 `Settings::defaults()` 暴露）；激活、界面、REST `upload-policy` 都读它。
- 删除策略没有开关：固定"申请 → 审核 → 确认执行"，无自动批准、无到期删除。
- 前台零成本：`init` 上只注册轻量钩子；模板与 `userfiles.css/js` 只在用户中心 `files` tab 或其实时请求里加载。

## 8. 卸载（决策 9）

- 默认保留：`sufm_*` 表、`sufm_settings`、用户额度 usermeta、映射与未完成申请都不删，便于原样重装。
- 只有站点管理员显式勾选"卸载时删除数据"（`sakura_imgopt_delete_data_on_uninstall=1`）才删设置、额度与 `sufm_*` 表；实体文件仍只会由审批后的执行器删除。
- 两条轨道都清的是**运行期残留**，不是用户数据：定时任务、能力、`sio_*` 表、锁（`sakura_imgopt_stats_lock` / `sakura_imgopt_upgrading` / `sakura_imgopt_lock_%`）、`sakura_imgopt_` 与 `sufm_` 命名空间下的 transient（含 `_transient_timeout_`）。保留它们只会让重装后的旧锁与过期缓存继续生效。
- 外观设置 `sakura_imgopt_ui_style` 与按管理员存的提示状态 usermeta 属于设置，只随"删除数据"一起删。

## 9. 通知（决策 10）

- outbox 表 `sufm_notifications`，按 `r{request}:{status}` 去重；投递优先 Zibll `ZibMsg::add()`，没有主题适配器时标记 `no_adapter`，不阻塞业务。
- 通知只写"申请编号 + 状态 + 条数"，不含路径、对象 key、凭证。

## 10. 实现增补（相对方案新增，需评审）

- `sufm_delete_batches`：方案把"批次"作为 REST 资源（`/admin/delete-batches`）和审批代次的载体，但没有给表；这里落成独立表，存 `snapshot_hash`、`approval_revision`、计数与停批时间。
- `sufm_rate_limits`：方案 §11.2 要求"日受理台账与频率计数持久化"，用 `(owner_id,bucket,period_key)` 唯一键 + `count/bytes` 实现，替代瞬态。
- 引用提示版本：`Settings::NOTICE_VERSION = '2026-10-31'`，申请必须带当前版本号并显式确认，服务端记录 `reference_notice_version/reference_confirmed_at`。

## 11. 运行时验证（决策 12）

- 已实测（2026-11-01）：上传 → 申请 → 批准 → 预览 → 二次确认 → `wp sufm tick` → 附件与磁盘文件消失、`used_bytes` 归零、批次 `completed`；泄漏的预留由 lease 回收。
- 单测覆盖纯函数（设置清洗、表名、状态机常量）；浏览器/接口复核见交付说明。

## 增补：功能开关与主题入口（2026-11-01）

`enabled`（`sufm_settings[enabled]`，默认 false）是模块总开关，唯一默认值在 `Settings::DEFAULTS`。

| 开关 | 默认 | 读取方 | 控制范围 | 关闭后的表现 |
|---|---|---|---|---|
| `enabled` | false | `Module::register_hooks`、`Admin\Page`、`Job`/CLI tick | REST `sufm/v1`、媒体库四列与三道筛选、Zibll 用户中心标签、`[sufm_files]` 短代码、`sufm_tick` 定时任务 | 后台仍显示「文件管理」页与开关（便于重新启用）；前台入口、REST、媒体库列、定时任务全部不注册；tick 直接返回 |

改动开关时必须：保存后 `Module::schedule()` 会在下一次 `init` 取消或重建 `sufm_tick`；`Page::flush_entry_cache()` 清掉短代码页缓存。关闭不会删除数据、不会解锁进行中的申请，重新启用后队列继续。

### 主题入口扩展

入口不写死在模块里，统一走 `Nboke\UserFiles\Frontend\Provider`：

- `Providers\Zibll`：`get_stylesheet()/get_template()` 为 `zibll` 且存在 `zib_get_user_center_url()` 时启用；负责 `user_ctnter_main_tabs_array`、`zib_user_center_page_sidebar_button_2_args`、`main_user_tab_content_files`。
- `Providers\Generic`：任何主题的兜底入口，注册 `[sufm_files]` 短代码；资产只在包含短代码的单页加载；入口 URL 通过缓存查找首个包含短代码的已发布页面。
- 新主题 = 新增一个实现 `Provider` 的类，并在 `Entry::providers()` 里排在 Generic 之前；也可用 `sufm_frontend_provider` 过滤器整体替换。

`Entry::status()` 把当前主题名、样式目录、选中的入口与入口 URL 交给后台页渲染；关闭状态下前台不会实例化任何主题函数。

## 2026-11-02 · 媒体库既有附件纳入账本（方案 B）

- 同步容量（Sync_Service）会把媒体库中尚未登记的附件按 `post_author` 登记为 `sufm_files.source = media`，计入容量与文件数；已登记文件只核对字节数。
- 纳入后删除仍需「申请 → 审核 → 执行」：执行器对 `source = media` 走无快照分支（以附件自身为冻结范围，删除后核验、退额），媒体库直接删除被 `pre_delete_attachment` 拦截。
- 无作者（`post_author = 0`）的附件不纳入，因为没有可归属的额度。
- 来源列与筛选区分「用户文件空间」和「媒体库导入」，避免把两种来源混为一谈。

## 媒体库虚拟文件夹（1.18.23，FileBird 融合）

- 数据源：媒体库左侧树直接读 `sufm_folders` / `sufm_files`，与前台用户中心同一套记录；一个文件只属于一个文件夹，按 `owner_id` 隔离。
- 接管：`admin_body_class` 加 `sufm-tree-active`，CSS 隐藏 `#filebird-root` 等第三方面板；可用过滤器 `sufm_media_folders_takeover` 关闭。
- 操作：点击树节点只做一次导航（`sufm_owner` + `sufm_folder` 同时写入）；新建/重命名走 `POST/PATCH /sufm/v1/admin/folders`；拖拽移动走 `POST /sufm/v1/admin/folders/move`，只接受当前用户可管理的文件。
- 不做：不迁移 FileBird 的 `fbv` 数据；不复制更多级文件夹到媒体库之外；不改变前台已上传文件的归属。

## 媒体库文件夹复刻（1.18.25）

- `sufm_folders` 增加 `sort_order`（schema 1.2.0），同级按 10 递增，支持拖拽排序；文件夹可拖到另一个文件夹内实现嵌套。
- 目录操作：新建/重命名/删除（内容上浮到上一层，文件不删）/重排/改父级，全部走 `admin/folders*`，桥接前台同一套记录。
- 面板交互对齐 FileBird：展开折叠（localStorage 记忆）、右键与「⋯」菜单、搜索高亮并自动展开命中分支、路径条与清除筛选、文件夹拖拽（前/内/后三区）、媒体列表多选拖拽。
- 不做：不迁移 `fbv` 数据；删除文件夹不删除文件；不接管媒体上传弹窗的文件夹选择。

## 媒体库上传归属（1.18.26–1.18.27）

- 全页上传器（`media-new.php`）与编辑器媒体弹窗都提供「上传到文件夹」，随 multipart 发送 `sufm_folder` / `sufm_owner`。
- 服务端 `add_attachment` 校验：文件夹属于当前用户、附件作者等于当前用户；未登记附件先 `Sync_Service::adopt()` 再 `Files::move()`，并按字节调整 `sufm_usage`。
- FileBird 迁移走 `wp sufm import-filebird`（`--dry-run` 可预演）；只导入文件夹与归类，不复制 FileBird 设置；非法字符替换为 `·`。
- 媒体库树计数显示子树合计，前端仍按直接归属显示文件列表。

## 统一媒体库目录（1.18.28，2026-11-02）

以下决定覆盖本文件早期同主题的实现描述，方案依据为 `/path/to/WordPress/media-library-design/PLAN.md`。

1. **数据归属**：继续使用 `sufm_folders/files/usage`；用户根是本站成员的投影节点 `owner:{id}`，`folder_id=0`，不插入实体目录或消耗目录数。空用户也显示，注销遗留根不可接收转交。
2. **权限**：目录管理 `sufm_manage_media_folders`，跨用户/首次纳管另需 `sufm_transfer_media_files`；每附件重验 `edit_post`。REST 仍要求 cookie/nonce，普通用户不能指定其它 owner。新增能力通过版本化管理员授权升级，避免依赖重新激活。
3. **失败处理**：同用户批量移动、转交及纳管整批成功或整批回滚；不截断超限输入，不把混批失败伪装成部分成功。复杂远程/优化器附件无法证明纳管字节时拒绝并保留原附件。
4. **原子性**：按固定顺序锁账本、文件及相关目录，重验源与目标祖先冻结、版本、目标空间（含预留）及文件数；事务内同步 files owner/folder/version、post_author 与两侧已用空间。通知失败不回滚提交结果。
5. **幂等**：跨用户和首次纳管使用持久 `sufm_media_operations`，将 actor、输入 hash、操作键和结果绑定；重放返回原结果，键冲突拒绝，不重复扣额。
6. **执行上下文**：移动在有界 REST 事务内完成，不新建移动 cron；通知状态存操作记录并重试，不在事务内调用主题或外部 I/O。
7. **删除边界**：本次移动不删除附件或制品，不改磁盘、URL、GUID、S3 key/profile 或已有存储 manifest；原有删除申请、审核与执行链继续生效。待删对象与相关祖先保持冻结。
8. **升级**：以 schema 版本幂等新增操作记录表；不自动重扫既有媒体、不自动转交现有附件，也不执行 FileBird 迁移。用户根来自本站成员分页，目录展开按用户懒加载。
9. **停用/卸载**：无新增移动队列需要清理；默认保留操作记录与原有账本。现有显式删除插件数据策略应包含新操作记录表，实体文件仍不自动删除。
10. **外部依赖**：移动不调用云存储；可证明的未纳管本地制品首次纳管需显式确认。复杂 offload/缺失本地制品保留现状并给出可操作错误。
11. **开销与开关**：继续读取唯一 `enabled` 开关及 `sufm_media_folders_takeover`；仅媒体库加载面板，手机使用抽屉。筛选通过关联 EXISTS 与原生查询组合，无 3000 附件 ID 截断；原生日期、搜索和 MIME 条件保留。
12. **验证**：发布前验证独立 WordPress 的根目录、多选移动、转交/纳管预览与重放、冻结/超额/权限失败、组合筛选、原生附件详情、桌面及手机布局；所有夹具清理后再作生产只读检查，具体结果随交付记录。

| 开关/选择 | 默认/来源 | 读取方与依赖 | 变更或失效时 |
|---|---|---|---|
| enabled | `Settings::DEFAULTS` | 原有模块入口、媒体库查询和资产 | 关闭保留账本与审批冻结，不产生移动 |
| sufm_media_folders_takeover | 原有过滤器默认值 | 当前管理员媒体库布局 | 关闭面板接管，不写第三方目录数据 |
| 当前范围/来源/申请/日期 | URL 或原生 media query | SQL 交集，原生分页 | 空交集返回零项，不扩大到全部 |
| transfer snapshot/hash | 每次服务器预览 | 事务内版本、作者、冻结、额度再验证 | 过期或变化返回冲突，需刷新预览 |
| notification adapter | 当前主题适配器 | 提交后的操作通知 | 降级/重试状态可见，移动结果不回滚 |


## 媒体库上传目标修复（1.18.36，2026-11-02）

问题：媒体库「上传到文件夹」下拉先出现再消失；管理员上传的附件默认落进「未分配媒体」；上传后看不到结果提示。

1. **根因**：`assets/media-new-folders.js` 与 `media-modal-folders.js` 调 `GET /admin/folders` 时未带 `owner_id`，后端 `Folders::admin_page()` 的 `$this->admin_tree( $ids, $owner_id > 0 )` 因此不加载目录树，所有 owner 的 `tree` 为空；前端判定「没有文件夹」后把刚插入的下拉 `hidden=true`。同时这些脚本依赖 `sufm_manage_media_folders`（管理员能力），普通用户即便带 owner_id 也会 403。
2. **新接口**：`GET /sufm/v1/folders`（权限 `can_use_files` → `sufm_manage_own_files`）返回当前登录用户自己的 `tree/files/rooted`，供三处上传器共用；不再要求管理员能力，也不接受任意 owner 参数。
3. **根目录是合法目标**：`Media_Hooks::assign_uploaded()` 从 `empty($_POST['sufm_folder'])` 改为 `isset(...)`，`folder_id=0` 走 `Sync_Service::adopt()` 把附件纳入账本（folder 0），仅 `folder_id>0` 时校验文件夹并 `Files::move()`。这样「不选文件夹」不再等于「不纳管」。
4. **提示**：上传器绑 `FilesAdded/FileUploaded/UploadComplete/Error`，用 `.sufm-upload-toast`（media-new）与 `.sufm-feedback`（upload.php）显示进度、完成与失败；不覆盖 WP 原生 `#media-items` 成功条目与 `#media-upload-error`，两套提示并存。
5. **网格页内联上传器**：`upload.php` 的 `.uploader-inline .upload-ui` 也注入「上传目标文件夹」，与媒体弹窗共用 `fillTargets()`；注入用存在性判断防重复。列表模式不加载 `.media-frame`，选择器只在网格模式或弹窗中出现。
6. **验证边界**：e2e 站验证 media-new 指定文件夹/根目录、upload.php 网格内联上传、媒体弹窗三处；生产临时管理员会话只读验证下拉 11 项（根目录 + 10 个真实文件夹）与三次上传落位（folder 9/0/10），测试附件与账本记录随后删除，`sufm_usage` 回算到与 active 账本一致（35,874,649 字节）。

## 媒体库上传进度与自动刷新（1.18.37，2026-11-03）

问题：媒体库上传完成后网格不出现新图，多图上传没有进度列表，用户无法判断是否成功。

1. **原生状态不可见**：WP 的 `wp.media.view.UploaderStatus` 只渲染在媒体弹窗的侧栏，`AttachmentsBrowser.createUploader()` 对网格页内联上传器传 `status:false`；`wp.Uploader.queue` 也没有被媒体库的 `library` observe，`fileUploaded()` 结束时会 `queue.reset()`。因此网格页既无进度列表、也不会自动把新附件插入 collection。
2. **进度面板**：插件自己在 `body` 上渲染 `.sufm-upload-progress`（右下角固定、可折叠关闭），逐文件列出 `文件名 / 百分比 / 进度条`，标题处显示「已完成 / 总数」，颜色区分进行中（粉）、完成（绿）、失败（红）。media-new 与 upload.php 共用同一视觉。
3. **自动刷新**：`UploadComplete` 后 350ms 调 `refreshMedia(false)`（网格用 `wp.media.frames.browse.state().get('library').more({reset:true})`，列表用 fetch 替换表格），再 `load(false)` 刷新左侧目录计数；刷新只在全部上传完成后触发一次，不为每个文件重复请求。
4. **不抢原生反馈**：WP 原生 `#media-items` 条目与 `#media-upload-error` 继续显示，插件面板与 toast 并存；失败时面板标题变红并保留 9 秒，成功时 4 秒后自动收起。
5. **验证**：e2e 网格页 3 文件限速上传，面板显示 `2 / 3` 与逐条 100%，上传后 `.attachment` 20→22、左侧「全部媒体」计数同步；media-new 3 文件上传显示 `3 / 3` 且 toast「3 个文件已上传完成。」；媒体弹窗与网格选择器根目录文案统一为「我的文件（根目录）」。

## 媒体库直接删除（1.18.38，2026-11-03）

问题：管理员在媒体库勾选图片点「永久删除」，确认框过了但图片还在——`pre_delete_attachment` 一律拦截。

1. **根因**：`Media_Hooks::guard_delete()` 用 `Files::is_managed()` 判断，而它只看 `get_by_attachment()` 是否存在且非 purged，不区分来源。媒体库同步进来的附件全部是 `source = media`，于是被当成「用户文件」一并锁死；`preflight_bulk_delete()` 同样用 `is_managed()`。
2. **分源放行**：只有 `source = media`、`lifecycle = active`、无待处理申请、当前用户同时具备 `sufm_admin_delete_files` 与 `delete_post` 时才放行，并把这个附件 ID 记进 `$direct_deletes`。`userfiles` 来源仍返回 `false` —— 这条路必须走申请 → 审核 → 执行。
3. **删除后的账本收尾**：`pre_delete_attachment` 发生在文件与 meta 仍在时，退额不能放这里。改为监听 `deleted_post`，只处理本次放行过的 ID：删 `artifacts` 行、`Quota::adjust_used()` 扣回 `charged_bytes`、`Files::set_lifecycle(..., 'purged', 'deleted')`，并写一条 `action = media_delete / result = purged / safe_detail = direct` 的事件。三步包在一个事务里，避免出现「附件没了、额度没退」。
4. **列表模式同步**：`preflight_bulk_delete()` 的拦截条件从 `is_managed()` 改成 `is_managed_attachment()`（只认 `userfiles`），这样媒体列表的批量删除与网格删除行为一致；被拦时仍跳 `sufm_delete_blocked` 并给出「请让文件所有者提交删除申请」的提示。
5. **执行器不受影响**：它通过 `sufm_allow_attachment_delete` 过滤器先放行，再自己完成清除，与这条直接删除路径互不重叠，不会重复退额。
6. **验证**：e2e 站网格删除 `media` 源附件后附件消失、账本 `lifecycle = purged`、`sufm_usage` 减少、事件新增一条；把同一条改成 `userfiles` 源后网格删除返回失败、列表批量删除跳 `sufm_delete_blocked` 并显示提示。生产临时管理员会话删除 1 张（附件 280），账本 `lifecycle = purged`、`storage_state = deleted`、配额从 40,015,641 降到 39,760,281（正好 -255,360）、事件 1 条，`used_bytes` 与 active 账本之和保持一致。

## 上传目标选择器重设计 + 删除反馈（1.18.39，2026-11-03）

问题：媒体库内联上传器里的「上传到文件夹」下拉沿用 WordPress 后台原生的灰底、直角 select，夹在白底虚线拖拽区中间像一块补丁；另外管理员能删掉图片了，但页面不给任何反馈，不知道删成功没有。

1. **控件本体**：不用原生外观。`appearance: none` + 自绘 SVG 箭头（`data:image/svg+xml` 内联，不额外发请求），8px 圆角、1px `#e3e6ea` 浅边、白底、32px 高、右内边距 30px 给箭头留位。
2. **容器**：外圈换成 `#f8f9fb` 的 12px 圆角浅灰底 + 极淡边框，与 WordPress 后台卡片接近，去掉原来那条粉色左边线——它把注意力全吸到控件上，反而更突兀。三处（上传媒体页 / 媒体库内联上传器 / 编辑器媒体弹窗）共用同一套规则，只按 `body.upload-php` 与页面本身区分作用域。
3. **对齐**：内联上传器的 `.upload-ui` 是 `text-align:center` 的容器，控件直接插进去会悬在中间。加一层 `.sufm-inline-folder-bar`（`display:flex;justify-content:flex-start;text-align:left`）让它贴左，与下方拖拽提示的居中排版不冲突。
4. **焦点与悬停**：`focus` 用粉色描边 + 3px 半透明外环（与前台 `.sufm` 的焦点风格一致），`hover` 只加深边框，不做位移，避免在拖拽区里抖动。
5. **删除反馈**：WordPress 媒体网格删除走 `action=delete-post`，成功返回 `1`、被拦返回 `0`。插件在 `jQuery.ajaxSuccess` 上按这个动作计数，420ms 内合并成一次提示：全成功「已删除 N 个文件。」，有失败「已删除 %d 个文件，%s 个未能删除（可能是用户中心上传的文件）。」，随后刷新网格与左侧目录计数。合并窗口是为了多选批量删除时不要弹 N 次。
6. **验证**：e2e 站三处控件实测 `border-radius: 8px`、`appearance: none`、容器 `12px` + `rgb(248,249,251)`；生产管理员会话删除一张临时测试图（附件 283）后 toast 显示「已删除 1 个文件。」，账本 `lifecycle = purged`、事件 `media_delete/purged`、`used_bytes` 与 active 账本之和的差值为 0。

## 跨账户边界复核（1.18.40，2026-11-03）

在 1.18.39 上做了一轮前端「文件管理」的跨账户安全复核（代码通读 + 独立子智能体审计 + e2e 三账号实测）。

**结论**：用户侧 35 条 `sufm/v1` 路由的 owner 全部取自会话，读 SQL 强制 `owner_id=%d`，写路径在仓储层二次校验归属；删除申请经 `plan()` 逐目标 `get($owner,$id)`、`approve()` 按 item 落库 owner 重取、`purge_file()` 以 `request_id + object_version + attachment_id` 三重锁，未发现可被普通订阅者利用的跨账户读写。用户两条硬要求（不显示他人文件、申请列表不含他人文件）在 REST 层成立。

**本轮补的纵深防御**（均为"上游已校验、此处再收紧"）：

1. `Requests::items()` 的 `file_name`/`folder_name` 联表补 `AND f.owner_id=i.owner_id`（同理 folders）。实测把 item 篡改指向他人文件后，名字返回 `null` 而不泄漏。
2. `Requests::create()` 的 `pending_request_id` 锁写入补 `owner_id=%d`；`unlock()` 增加 `?int $owner_id` 并在三个调用点传 `$request->owner_id`，未传时从 `delete_requests` 读 owner，永不按请求号全域释放。实测他人行上的伪造锁在撤回后保持不变。
3. `Folders` 的 `rename_locked` / `move_locked` / `delete_locked` / `reorder_locked` 落库条件统一带 `owner_id`（此前只有 `id`）。
4. `Module::maybe_install()` 补调 `Capabilities::grant()`：角色是站点选项而非 schema 版本，新装站点此前不会补授 `sufm_manage_own_files` / `sufm_request_delete_own_files`，普通用户会 403。grant() 幂等。
5. `Media_Hooks::add_summary_field()`：非本人附件只在具备 `sufm_manage_media_folders` 时才渲染「所有者 / 虚拟目录」摘要，`editor` 不再能通过媒体库附件详情看到他人文件归属。

**验证**：e2e 用 alice(3)/bob(4) 双账号跑越权矩阵（读目录、改文件、改目录、移入他人目录、自己的 `/folders` 树、`/admin/*` 403）全部 404/403；自己的重命名/移动/新建目录/申请/撤回仍 200；`php -l` 四文件通过、`phpunit --filter UserFiles` 18 tests / 80 assertions OK。生产未改数据。

## 媒体库上传前置校验（1.18.41，2026-11-03）

1. **为什么不是"上传完再读库"**：记账确实可以事后做（`assign_uploaded()` 已经在用 `get_post()->post_author`、`Sync_Service::adopt()` 用真实文件大小），但**拒绝**超额/超类型的文件无法事后补——`add_attachment` 触发时文件已落盘、附件行已存在、`media_handle_upload()` 已把成功返回给浏览器。所以校验必须挂在落盘之前，用的就是 WordPress 官方的 `wp_handle_upload_prefilter`（`wp-admin/includes/file.php` 里 `apply_filters( "{$action}_prefilter", $file )`），plupload 的 `async-upload.php` 与 `media_handle_upload()` 全部经过它，不需要改上传链路。
2. **与主题共存**：zibll 自己也在同一过滤器上挂了两条（`zib_brush_limit_upload` 优先级 99、`zib_upload_disallow_unlisted_filetype` 优先级 0）。我们的 `guard_media_upload()` 用优先级 50 居中，只写 `$file['error']`，不打断其它回调。
3. **放行条件**：`Settings::enabled()` 未开、无登录用户、无 `upload_files`/`sufm_manage_own_files`（导入、cron、CLI 场景）、`$file['error']` 已有值、`Uploader::in_pipeline()` 为真（前台 REST 上传管道已经校验过配额与类型，避免二次判定）——命中任意一条直接原样返回。
4. **三条拒绝**：类型不在 `allowed_types` 白名单、`$size > max_file_bytes`、剩余空间为 0 或不足，分别给中文提示，`$file['error']` 会被 `async-upload.php` 原样回显。
5. **面板不能误报**：被拒绝的上传仍然返回 HTTP 200（`success:false` 或 `<pre>` 包裹的错误 HTML），plupload 依旧触发 `UploadComplete`。两个前端脚本各加 `uploadAccepted( response )`（判 `success === false` 或匹配 `media-upload-error|error-div`），失败行标红计入 `uploadFailed`；`UploadComplete` 时按面板里 `.sufm-upload-item.is-error` 的**实际行数**决定标题与颜色，因此"先失败后成功"的一批仍显示「上传失败」。
6. **验证**：e2e 把 `max_file_bytes` 临时改成 4096 传 481KB PNG → 未产生附件、`#media-items` 显示「单个文件不能超过 4 KB。」、网格面板「上传失败 0 / 1」；先拒一个再传一个 600B gif → 面板「上传失败 1 / 2」且原生列表里同时有错误项与成功项。

## 未纳管附件补漏（1.18.42，2026-11-03）

用户指出：「未纳管附件（从来没进过账本的）依旧可以绕过配额，因为 guard_delete 与配额都对『查不到记录』放行」。

**缺口是怎么来的**（四处叠加，每一处单独看都"合理"）：

1. `Media_Hooks::guard_delete()` 的开头是 `if ( ! $file || 'purged' === $file['lifecycle'] ) { return $delete; }`——把"账本里没有"当成"不归我管"，直接放行。
2. `Media_Hooks::assign_uploaded()` 开头 `if ( ! isset( $_POST['sufm_folder'] ) ) { return; }`——只有经过插件上传选择器的上传才会被纳管；REST `/wp/v2/media`、主题的媒体弹窗、选择器未注入的页面全部漏掉。
3. `Sync_Service::tick()` 虽然能把孤儿附件补登（`adopt()` + `adjust_used()`），但只在 `sufm_sync_state.state === 'running'` 时推进，而 `running` 需要手动 `start()`；没同步过的站点，积压永远不补。
4. `Quota::snapshot()` 的 `available` 只按账本算——未纳管附件的字节根本不参与，于是"实际占满磁盘、配额显示全空"。

**修法（一律"先补登、再判定"，不新增后台任务）**：

1. `assign_uploaded()` 去掉 `sufm_folder` 早退，改为：`Uploader::in_pipeline()` 时早退（前台 REST 管道自己记账，避免 UNIQUE 抢写）；归属**只认 `$post->post_author`**，不再读表单里的 `sufm_owner`（表单可伪造，post_author 是 WordPress 记录的）；只有当前用户就是作者且带了 `sufm_folder` 时才把文件放进所选目录，否则留在根目录；最后无条件 `adopt_unmanaged()`。
2. 新增 `private adopt_unmanaged( int $attachment_id )`：无账本行时调 `Sync_Service::adopt()`（它用真实文件大小算 `charged_bytes`）并 `Quota::adjust_used( owner, charged )`，返回账本行或 `null`。
3. 新增 `public adopt_owner_backlog( int $owner_id, int $limit = 50 ): int`：`LEFT JOIN {files} f ON f.attachment_id = p.ID WHERE p.post_author = %d AND f.id IS NULL`，逐条 `adopt_unmanaged()`，返回补登条数。`limit` 防止一次请求里补几千条。
4. `guard_delete()` 的第一行改为 `$file = $this->adopt_unmanaged( $post_id );`——"查不到记录"不再等于"放行"，而是先纳管再按 source 判定：media 源按 1.18.38 的规则处理，userfiles 源仍走申请→审核→执行。
5. `guard_media_upload()` 在 `Quota::snapshot()` 之前先 `adopt_owner_backlog( $owner )`，让积压占用计入剩余空间。

**为什么不顺手把 `Sync_Service::tick()` 改成自动跑**：`tick()` 是 keyset 全表扫描（`BATCH = 200`、`budget 600ms`），在大站上每分钟跑一遍会变成常态化的慢查询；而"上传/删除这两个真正需要准确的时刻"各补一次 50 条就够了——配额是软约束，积压迟早会被这两个入口吸收。

**验证（e2e，`wp eval-file` 直接调服务层）**：

1. 用 `$wpdb` 直插 `posts` + 真实文件造出「有文件、无账本行」的附件（绕过 `add_attachment` 钩子）→ `adopt_owner_backlog(1)` 返回 `1`，账本 `charged_bytes = 8192`，`used_bytes` 4166 → 12358，`SUM(charged_bytes)` 与 `used_bytes` 一致。
2. 把配额设成 `used_before_adopt + 4196`（忽略积压时 4KB 文件刚够）→ 补登 8KB 后 `available = 0`，`guard_media_upload()` 返回 `文件空间已用满，请先删除部分文件或联系管理员扩容。`——补登前同样的上传会放行。
3. subscriber（alice，无 `upload_files`）对自己未纳管的附件调 `guard_delete()` → 修前 `true`（放行），修后 `false`，且账本被补登为 `source = media / lifecycle = active`。
4. 已纳管附件的正常路径未受影响：`phpunit --filter UserFiles` 全绿，`php -l` 通过。

**遗留**：`Sync_Service::finish()` 仍会在同步结束后按 `SUM(charged_bytes)` 重写 `used_bytes`，如果站点在两次同步之间删过文件，`used_bytes` 与账本会有小幅漂移（e2e 实测 owner 1 漂移 392 字节，来自 1.18.38 之前历史数据）。这是既有行为，不在本次范围内。

## 媒体归属转交的清单证明（1.18.43，2026-11-03）

用户问「我可以在后台自己文件设置归属吗？」——入口一直是有的：媒体库左侧「用户文件」树里选中文件 → 底部「移动到…」→ 选目标账号 → 二次确认，后端是 `Media_Mover::execute()` 的原子事务（同时改 `post_author`、账本归属、`used_bytes`，并写 `sufm_events`）。但生产上这个按钮对几乎所有媒体都点不动，卡在两道闸门：

1. **元数据白名单**：`Adoption_Manifest::build()` 原来「不在白名单就 `return error()`」。白名单只有 7 个键，而生产 124 张附件里 `fb_filesize`(118)、`sakura_imgopt_log`(117)、`_sakura_imgopt_backup`(117)、`_sakura_imgopt_s3_*`(6 个, 各 27)、`views`(1) 全都不在里面——**任何装了图像优化/S3/浏览量插件的站点，首次纳管永久失败**，附件永远停在「WordPress 原库」。
2. **转交要求清单**：`Media_Mover::plan()` 的跨账号分支要求 `manifest_version >= 1` + 有 `sufm_artifacts` 行 + `SUM(logical_bytes) === charged_bytes` + 全部 `cleanup_state='present'`。生产 129 条账本里 `source=media` 的 127 条 **`manifest_version` 全是 0**（历史上传与 1.18.42 的补登都只记金额、不记清单），`sufm_artifacts` 只有 2 个 userfiles 文件共 9 行。于是「转给别人」= 100% 报 `sufm_manifest_unproven`。

**为什么不能简单放开**：`charged_bytes` 是配额扣费依据。如果清单字节数与账本不一致仍然放行，就等于允许"账本写 1KB、磁盘 100MB"的文件免费转手，配额从此不可信。所以放宽的只是**是否愿意去磁盘核对**，不是**核对的结果**。

**修法**：

1. `Adoption_Manifest`：白名单提为 `private const OWNED_META`，语义改为"本插件理解的、参与哈希的键"；删除"外键即否决"的循环。新增 `REMOTE_PREFIX = '_sakura_imgopt_s3_'` 与 `is_remote_marker()`，这类键表示"有异地副本"，只影响展示，不改变计费字节（生产实测 27 个 S3 附件本地文件全在，`s3_local_missing = 0`）。符号链接、越出 uploads 目录、派生尺寸缺失仍然是硬错误——这些是真实的文件系统异常。（2026-11-08 清理：`REMOTE_PREFIX` / `is_remote_marker()` 始终无调用，已删除；此处保留决策记录。）
2. `Media_Mover::plan()`：`$proven` 成立（有清单且字节吻合）走原路；无清单但有 `charged_bytes` 时**从磁盘重建**清单，并要求 `array_sum(logical_bytes) === charged_bytes` 才继续，不等仍报 `sufm_manifest_unproven`；已存在清单但字节对不上时直接拒绝，绝不覆盖——「账本与磁盘打架」必须停下。
3. `Media_Mover::execute()`：重建成功的项在转交事务内把 artifacts 落库、`manifest_version` 升到 1，结果里返回 `promoted` 列表。这样第二次转交读记录即可，不必每次重算哈希。
4. `Sync_Service::adopt()` 改为补登后立即 `record_artifacts()`：新方法同样要求磁盘字节与 `charged_bytes` 完全一致，一致才写清单并把版本升到 1，否则保持 0（不证明就不放行）。1.18.42 补登出来的「二等公民」行从此也能跨账号转交。
5. 前端：「未分配媒体」视图的选择工具条按钮由「移动到」改为「指定归属」，措辞对准这一步真正在做的事（把无主媒体分配给某个账号）；其余视图不变。

**验证**：

1. 生产只读：`source=media AND manifest_version<1` 共 122 行，用新 manifest 重建后 **122/122 字节数与 `charged_bytes` 完全一致、0 错误**——说明"重建补全"在本站是安全的，不会因放宽而放过漂移。
2. 生产实跑（附件 234，`post_author=0` 的无人认领 webp 74826B）：预览从报错变为 `incoming=74826`；执行后 `adopted=[234] transferred=[234]`、`post_author` 0→1、账本新行 `manifest_version=1`、artifacts 1 行、`used_bytes` 与 `SUM(charged_bytes)` 漂移 0。
3. e2e：直接插一条「有账本、`manifest_version=0`、无 artifacts」的旧式记录 → 转交成功且返回 `promoted=[111]`、`manifest_version` 变 1、artifacts 1 行 5000 字节与 `charged_bytes` 相等；随后反向再预览一次直接读记录，不再报错。
4. e2e：`adopt()` 补登 → `manifest_version=1` + artifacts 写入（3000 字节吻合）；故意声明一个不存在的派生尺寸再补登 → `manifest_version` 保持 0、artifacts 0 行、不可转交（`transferable=no`），确认漂移仍然被挡住。
5. `phpunit`：388 tests / 1089 assertions，5 skipped（原有跳过项）；`php -l` 六文件全绿。

**遗留**：`post_author = 0` 的孤儿附件在 1.18.42 下仍不会被自动补登（没有账号可归属、没有配额可扣），需要管理员先用「指定归属」显式转交——这正是本次入口存在的意义。

## 媒体库两处界面缺陷（1.18.44，2026-11-03）

用户反馈：「『指定归属』这个设置项在哪里啊，没看见；还有这个打开附件详情，左上角为什么会有上传的样式？」

**缺陷一：附件详情里混进了「上传目标文件夹」**

- 现象：打开单张附件的详情，左栏「附件详情」标题下面挂着一行浅灰胶囊「上传目标文件夹 / 我的文件（根目录）」。
- 根因：`assets/media-folders.js` 的 `uploadPicker()` 用 `modal.querySelector( '.media-toolbar' ) || modal.querySelector( '.media-frame-content' )` 找宿主。真正的上传弹窗里确实有 `.media-toolbar`；但 WordPress 的附件详情（`attachment-details` 视图）复用了同一个 `.media-frame-content`，内部没有 `.media-toolbar`，于是回退分支命中，把 `label.sufm-modal-folder` 插进了详情左栏。
- 为什么不能在打开详情时"补救"：选择器在**点击卡片之前**就已经挂载好了（实测点卡片那一瞬间 picker 计数已经是 1），事后移除会让上传面板下次打开时缺少控件。必须在**找宿主**这一步就只认真正的上传容器。
- 修法：`var modalHost = modal && modal.querySelector( '.upload-ui' );`——`.upload-ui` 是上传面板独有的类，附件详情不会出现。改完实测 `.attachment-details .sufm-modal-folder` 由 1 → 0，`.uploader-inline .sufm-inline-folder` 仍为 1（栅格页内联上传不受影响）。

**缺陷二：找不到「指定归属」**

- 它的真实身份是**批量操作按钮**，不是设置项：`makeToolbar()` 里 `var assigning = unassignedView(); button( assigning ? t( 'assignOwner' ) : t( 'moveTo' ), … )`。出现条件有两个——①URL 带 `sufm_unassigned=1`（左侧树的「未分配媒体」）；②已勾选至少一个文件（`updateSelection()` 里 `toolbar.hidden = n === 0`）。而「未分配媒体」在新站通常是空的（新上传都会归到作者名下），空列表连卡片都没有，自然无从勾选，于是这条路径等于死路。
- 修法：在未分配视图里把工具条**常驻**，并用占位文案说明下一步；空列表时补一段说明。具体是 `toolbar.hidden = n === 0 && ! idle;`（`idle` 即未分配视图），计数标签在无选择时显示 `assignHint`，按钮 `disabled` 直到真的勾了东西，取消按钮也在无选择时隐藏。新增 `unassignedNotice()`：未分配视图且 `.no-media` 存在时插入 `p.sufm-unassigned-note`。
- 新增两条文案（`Media_Hooks` 的 strings）：`assignHint`「勾选下方媒体，再点「指定归属」把它们分给某个账号」、`unassignedNote`「这里列出还没有归属账号的媒体。勾选要分配的文件，点上方「指定归属」，选择目标账号即可。」

**走过的弯路**：一度加过 `detailsOpen()`（判 `wp.media.frame.state().id === 'edit-attachment'`）来在详情打开时隐藏工具条，理由是"别挡住属性栏"。实测把栅格模式的选择条也藏了——栅格卡片点一下就进详情态，等于选择功能失效。已回退，`readme` 里那句也一并删掉。教训：**选择条不能按 frame 状态隐藏**，frame 状态描述的是模态框在干什么，不是页面上有没有选中项。

**验证（生产浏览器，1600×1000）**：

1. 附件详情：`wp.media.frame.setState('edit-attachment')` 后 `.attachment-details .sufm-modal-folder` = **0**。
2. 内联上传：`.uploader-inline .sufm-inline-folder` = **1**，控件仍在。
3. 栅格勾选：`.attachment .check` 点 1 个 → 工具条 `hidden:false`、`已选 1 项`；点 2 个 → `已选 2 项`。
4. 列表勾选：勾 1 个 → `hidden:false`、`已选 1 项`、按钮「移动到」、取消按钮可见；勾 2 个 → `已选 2 项`。
5. 未分配视图（`?sufm_unassigned=1`，当前为空）：工具条 `hidden:false`、文案为 `assignHint`、按钮「指定归属」`disabled:true`、取消按钮隐藏、空态说明存在。
6. 全程 `pageerror` 为空。

**运维注意**：nginx 给 `.js` 发 `cache-control: max-age=2592000`，改完刷新可能仍拿旧文件（旧版会报 `Unexpected end of input`）。插件的 `?ver=` 已带 `1.18.44.<filemtime>.<filesize>`，正常刷新即自动换新；手工复核时需带 cache-busting 参数。

## 媒体库文件夹栏：一条通到底的列（1.18.45，2026-11-03）

用户反馈：「竖线左侧的背景颜色要么填充满要么取消使用WP原本的背景色」——截图里树面板是白色圆角卡片，左边留了一条 20px 的 WordPress 灰底缝隙，一直通到屏幕底部。

**两个选项，选了「填满」**：

1. 填满：把面板左侧那 20px 也涂白，分割线成为唯一的分界。
2. 取消背景色：让面板与 WP 灰底同色。

不选第 2 条是因为树里靠浅色底区分层级（悬停 `#f0f0f1`、选中 `#e8f0fe`），底色一旦与灰底同色，这些状态就糊在一起了。填满保留了原来的白色面板语言，只是把缝一起吃掉。

**改法**：

```css
body.upload-php.sufm-tree-active #sufm-tree { top: var(--wp-admin--admin-bar--height, 32px); bottom: 0; border: 0; border-right: 1px solid #dcdfe4; border-radius: 0; padding-top: 16px; }
body.upload-php.sufm-tree-active #sufm-tree::before { content: ""; position: absolute; top: 0; bottom: 0; right: 100%; width: 20px; background: #fff; }
```

三处细节：

1. `::before` 而不是给 `#wpcontent` 加背景——面板是 `position: fixed`，伪元素跟着它走，折叠/展开/切页都不用额外同步。
2. `top` 从写死 48px 改成 `var(--wp-admin--admin-bar--height, 32px)`，面板正好从工具栏下沿开始，上方不留灰条。
3. `@media (max-width: 782px)` 里 `::before { display: none }`——手机上树是贴左边缘的抽屉，没有缝可填。

**顺带修掉一个真实缺陷**：横向偏移原来在两处各写一遍（宽屏 `left:180px`、中屏 `left:56px`），而 961–1199px 区间菜单还是展开的 160px 宽，面板却已经移到 56px——被菜单压住，搜索框和「新文件夹」按钮都被遮。现在提成一个变量：

```css
body.upload-php.sufm-tree-active { --sufm-tree-left: 180px; }
body.upload-php.sufm-tree-active.folded { --sufm-tree-left: 56px; }
@media (min-width: 783px) and (max-width: 960px) { body.upload-php.sufm-tree-active { --sufm-tree-left: 56px; } }
```

960px 是 WordPress 侧栏自动折叠的分界（`auto-fold`），所以变量跟着它切。折叠把手、展开按钮、`.sufm-tree-collapsed` 的定位全部改用这个变量，删掉了四条写死 180/56 的规则。

**验证（生产浏览器）**：1600 / 1280 / 1100 / 1000 / 960 / 900 / 820 / 783 八个宽度下，面板左边缘与菜单右边缘的间隔**恒为 20px**（菜单 160px 时面板 left=180，菜单 36px 时 left=56），`::before` 宽度 20px；像素采样确认原灰缝位置已是纯白，面板从 y=32 起到底部连续；折叠态把手落在面板左缘、展开按钮同轴；390px 抽屉 `::before` 为 `none`、x=0 展开正常。

**已知**：面板宽度在所有桌面宽度下都是 300px。1150 行附近的 `@media (min-width:783px) and (max-width:1199px)` 里原本有个 `--sufm-tree-width:232px`，但被后面的 density 块重新声明成 300px，是**死代码**，本次已删并加注释说明；窄屏想要更窄的列，改 density 块那一处即可。

## 媒体库文件夹菜单：右键呼出 + 收紧行高（1.18.46，2026-11-03）

用户反馈：「现在的多功能选项显示大小不合理，占用太多空间和空白，其次优化成和前端一样的鼠标悬浮在对应文件夹上右键就能展开多功能选项」。

**为什么每项 56px**：菜单项是 `button( label, run, a[2] ? 'is-danger' : '' )` 造出来的，而 `button()` 这个工具函数默认套 WordPress 的 `.button` 类。`.button` 有约 26px 的上下内边距，782px 断点里还有一条 `min-height:44px`，两者叠加把每行推到 56px。五项 = 274px 的一整块，看起来像五个按钮而不是一张菜单。

**为什么不是简单缩小 padding**：根子是**用按钮的视觉语言表达菜单项**。菜单项是标签列表，应该只有文字行高与悬停底色；按钮才有边框、内边距、阴影。所以给菜单项换了独立的类 `.sufm-menu-item`，明确 `border:0; background:none; box-shadow:none; min-height:30px; padding:5px 9px; font-size:13px; line-height:20px`，不再继承 `.button` 的外观。删除项保留 `is-danger` 的红色文字，并补了浅红悬停底，避免只剩红字没有反馈。菜单容器 `min-width` 从 170px 收到 156px，实测 168px（五项里最长的是「新建子文件夹」）。移动端 `@media(max-width:782px)` 里把 `.sufm-menu-item` 单独提回 `min-height:44px; padding:10px 9px; font-size:14px`，触控目标不缩水。

**右键怎么做**：`menuFromRow( node, x, y, actions )` 是唯一入口，三条路都走它——

1. 行上的 `⋯` 按钮：锚在按钮下缘（`bottom + 4`）。
2. `contextmenu` 事件：`event.preventDefault()` 后在光标处打开。
3. 键盘：行上有焦点时 `ContextMenu` 键或 `Shift+F10`，在行内偏移 14px 处打开；菜单打开后焦点落在第一项，`Esc` 关闭。

`placeMenu( x, y )` 负责夹取边界：水平方向 `Math.max(8, Math.min(x, innerWidth - w - 8))`，垂直方向若 `y + h > innerHeight - 8` 就翻到光标上方 `y - h`。菜单是 `position:fixed`，所以滚动（捕获阶段）与 resize 都要收起——否则菜单会浮在离它所属行很远的地方。

**踩过的坑**：`openMenuAt()` 原来第一行调 `closeMenu()`，而 `closeMenu()` 在 1.18.46 里还负责移除行的 `is-menu-open` 高亮。于是 `menuFromRow()` 先加高亮、紧接着 `openMenuAt()` 又把它清掉，右键后那一行没有任何视觉反馈。修法是把 `closeMenu()` 提到调用方（`menuFromRow` 已经先调了），`openMenuAt()` 只负责建 DOM。**顺序敏感的副作用要放在同一条链上，不能让被调函数顺手清理调用方的状态。**

**验证（生产 1600×950 / 390×844）**：

1. `⋯` 入口：菜单 168×**162**px，五项各 **30px**（原 184×274，每项 56px）。
2. 右键文件夹行：菜单在光标处打开、5 项、所属行 `is-menu-open` 高亮 `rgb(240,240,241)`、`⋯` 按钮 `opacity:1`。
3. 底部翻转：靠近视口下缘打开时 `top=831 bottom=903`（视口 950），未溢出。
4. 收起：`Esc` 后菜单与高亮都清空；滚动树容器 / 触发 window scroll 后菜单数归 0。
5. 键盘：行聚焦后 `Shift+F10` 打开 2 项菜单（用户节点）。
6. 手机 390px：菜单项 `min-height:44px`、字号 14px、菜单右缘 382 < 视口 390，不出界。
7. 全程 `pageerror` 为空；`node --check` 通过。

## 文件夹样式与配色（1.18.47，2026-11-03）

用户要求：「后台页面新增一个卡片，能选择虚拟文件夹样式，先做一套 Windows 11 和苹果 Mac 的，默认 Windows 11 样式，然后媒体库那边虚拟文件夹的图标颜色能自定义」。

**为什么是「样式类 + 一组 CSS 变量」而不是两套模板**：树是同一份 DOM（`row()` 逐节点渲染，`icon()` 用同一条 `<path>` 画文件夹）。如果按样式切换 DOM，就得维护两份渲染逻辑和两套拖拽/右键/键盘绑定。改成在 `body` 上挂 `sufm-tree-style-windows` / `sufm-tree-style-mac` 和 `sufm-accent-<key>`，样式只改颜色与几何变量：`--sufm-folder-ink`（描边）、`--sufm-folder-fill`（填充）、行高与圆角。切换即改 class，无需重建 DOM、不丢选中态。

**Windows 11 与 Finder 的差别不是换个颜色**：
- Windows：实心文件夹（`fill` 有值）、`border-radius:5px`、选中行 `#e8f0fe` 配 `#12457f` 文字——资源管理器的「浅蓝行」。
- Finder：描边文件夹（`fill:none`）、`border-radius:6px`、行高 34px（比 Windows 的 38px 紧一档）、选中行 `#e8ecf2` 配中性深灰——访达的「灰蓝行」。
- 两者的选中行都**不重染图标**：资源管理器里选中的文件夹图标颜色并不变，重染会跟用户选的主题色打架。

**为什么 Mac 样式强制空心**：最初让 `fill` 变量随 accent 一起变，结果「Finder + 湖蓝」变成实心蓝文件夹，与访达观感不符。修法是在文件末尾再声明一次 `body.upload-php.sufm-tree-active.sufm-tree-style-mac{--sufm-folder-fill:none}`——**最后一条声明赢**，这样 accent 只改描边色。

**配色只作用于图标**：`--sufm-folder-ink` 只喂给 `.sufm-node-ico`，标题文字仍是 `--sufm-ink`。理由是文件夹树里文字密度高，整行跟着变色会让「找文件」变成「读彩虹」。

**保存互不干扰**（这是本次真正的坑）：
1. 样式卡片是独立 `<form>`，只提交 `_partial=1` 与 `tree_style`、`folder_accent` 两个字段。`Settings::sanitize()` 见到 `_partial` 时先 `get_option()` 读回已存值再 `array_merge`，否则 `register_setting` 会把整份设置**重置成默认值**——配额、白名单、开关全被抹掉。e2e 已验证：先存 `quota=123456789` + `allowed_types=[image/png]`，再用 `_partial` 只提交样式，保存后配额与白名单原样保留。
2. 反向也要成立：策略表单提交的是全量字段，会把 `tree_style`/`folder_accent` 一起写回默认值。所以在策略表单里补了两个 hidden 字段带上当前样式值。
3. 非法值兜底：`tree_style` 不在 `[windows, mac]` 内回落到 Windows；`folder_accent` 不在白名单内回落 `''`（跟随样式）。

**验证**：
1. e2e 单元级：`defaults()['tree_style'] = windows`、`folder_accent = ''`；`_partial` 保存保留配额与白名单；`gnome`/`rainbow` 被拒绝并回落；`accent_choices()` 七项。
2. 生产浏览器：样式卡片渲染正常（两张预览卡、七个色板，默认勾选 Windows + 跟随样式）；点 macOS + 湖蓝保存后，`body` 类变为 `sufm-tree-style-mac sufm-accent-blue`，图标 `stroke: rgb(59,125,216)` / `fill: none`（空心）、行高 36px；切到 Windows + 琥珀后图标 `stroke: rgb(200,147,43)` / `fill: rgb(247,220,154)`、行高 38px，选中行仍保持琥珀图标不被重染；保存策略页后样式未被覆盖。无 `pageerror`。
3. 生产设置已恢复为默认（`tree_style=windows`、`folder_accent=''`），其余策略值（`enabled=1`、`quota=536870912`、`max_file_bytes=52428800`、9 个白名单）未受影响。

## 前台与后台文件夹样式统一（1.18.48，2026-11-03）

用户要求：「将前台的虚拟文件夹样式与后台媒体库虚拟文件夹样式统一吧」。

**问题不是「颜色不一样」，是两条绘制路线**：后台媒体库的树用 `media-folders.js` 的 `icon()` 画一条 SVG 路径（`M3 7V5a2 2 0 0 1 2-2h5l3 4h6…`），颜色来自 `--sufm-folder-ink` / `--sufm-folder-fill`；前台用户中心用的是纯 CSS 拼的文件夹——`.sufm-folder-art` 一个橙色渐变方块 + `::before` 一个 Tab 形状 + `::after` 一条高光横线。1.18.47 里新加的样式与配色只改了后台那一侧，所以前台看起来仍是「原版橙色文件夹」。

**修法：一个图形、一套变量、两个宿主类**。

1. 前台改用同一个 SVG 路径。`assets/userfiles.js` 新增 `folderArt()`，返回的 `<span class="sufm-folder-art">` 里装 `<svg viewBox="0 0 24 24"><path d="…"/></svg>`——路径字符串与 `media-folders.js` 的 `icon()` **逐字一致**，这样两边画的是同一个形状，而不是"看起来差不多"。原来三处 `'<span class="sufm-folder-art" aria-hidden="true"></span>'`（列表卡、桌面行、网格缩略图）统一走 `folderArt()`。
2. 前台 CSS 去掉 `::before`/`::after` 那套拼图，改为：
   ```css
   .sufm { --sufm-folder-ink: #c8932b; --sufm-folder-fill: #f7dc9a; }
   .sufm .sufm-folder-art svg { fill: var(--sufm-folder-fill); stroke: var(--sufm-folder-ink); stroke-width: 1.6; stroke-linejoin: round; }
   ```
   并补齐 `.sufm-style-mac` 与六个 `.sufm-accent-*` 变量组，色值与后台 `media-folders.css` 完全对齐（琥珀 `#c8932b/#f7dc9a`、湖蓝 `#3b7dd8/#cfe0f7`…）。
3. 后台的 class 挂在 `body`（`sufm-tree-style-mac` / `sufm-accent-blue`），前台挂在 `#sufm-app`（`sufm-style-mac` / `sufm-accent-blue`）——两处作用域互不干扰，但读的是同一个 `Settings::tree_style()` / `Settings::folder_accent()`。`Tab::content()` 把两个值塞进视图数据，模板拼出 `$app_classes`。

**为什么前台不直接复用 `media-folders.css`**：那份样式全部以 `body.upload-php.sufm-tree-active` 为前缀，是媒体库专用；前台是卡片式布局，`.sufm-folder` 在两边是完全不同的盒子。共用的是**变量名与色值**，不是选择器——把选择器强行合并会让两边互相污染。

**顺带修的两处**：
1. 网格缩略图底色原来是 `linear-gradient(160deg, #fff5e6, #ffe9c9)`，专门为橙色文件夹调的；换成任意配色后底色会和图标打架。改成 `var(--sufm-soft)`（中性浅灰），颜色交给图标本身；深色主题从 `#3a3327→#443a28` 的暖褐改为 `#33353f`。
2. 尺寸从"CSS 方块的比例"改成"图标盒子"：卡片 26×26、桌面行 20×20、网格缩略图 44×44、移动端 24×24。原来那些 `::before` 的偏移量全部删除。

**Mac 样式仍强制空心**：前台同样在 accent 规则之后再声明一次 `.sufm.sufm-style-mac{--sufm-folder-fill:none}`，并配 `stroke-width:1.4`（比 Windows 的 1.6 细）。与后台 1.18.47 的处理方式一致——**后声明赢**，配色只改描边。

**验证**：
1. 生产前台 `?user_center=files`：`#sufm-app` 类为 `sufm sufm-style-windows`（默认），8 个文件夹图标全部渲染为 SVG，`stroke rgb(200,147,43)` / `fill rgb(247,220,154)`；切到网格视图，缩略图内图标 44×44、同样的颜色。
2. 手动切 `mac-blue` / `windows-rose` / `mac`：分别得到 `rgb(59,125,216)/none`、`rgb(212,84,127)/rgb(248,215,226)`、`rgb(138,143,152)/none`——空心/实心与配色都符合预期。
3. 往返验证：把设置改成 macOS + 湖蓝后，前台 `#sufm-app` 类是 `sufm-style-mac sufm-accent-blue`、后台 `body` 类是 `sufm-tree-style-mac sufm-accent-blue`，两边图标计算样式**完全相同**（`stroke rgb(59,125,216)` / `fill none`）。改回默认后生产设置已恢复 `tree_style=windows`、`folder_accent=''`。
4. `phpunit` 388 tests / 1089 assertions（5 skipped）；`php -l` 与 `node --check` 通过；无 `pageerror`。

## 前端文件管理的读写预算（1.18.49，2026-11-03）

用户要求「检查文件管理的前端 UI 性能，在尽量少用数据库的前提下优化数据展示与操作流畅性」。

**先测量，再动手**（生产，`rest_do_request` + `$wpdb->num_queries`）：

| 路由 | 改前 | 改后 |
| --- | --- | --- |
| `GET /sufm/v1/items` | 5 条查询 / 1.3–1.6ms | **3 条** |
| `GET /sufm/v1/summary` | 6 条查询 / 8.7ms | **2 条** / 0.7ms |
| `GET /sufm/v1/items?folder_id=N` | 5 条 | 4 条（多一次面包屑） |

**五处改动，每一处都对着一条具体的浪费**：

1. **`Quota::snapshot()` 先读后写**。原来无条件 `ensure()`，即每次页面浏览都对 `sufm_usage` 执行一次 `INSERT IGNORE` —— 读请求写库，既多一条语句、又把账本行弄脏给并发读者。改成先 `SELECT`，只有行确实不存在时才补建并重读。`ensure()` 本身保留，因为写路径（`reserve()`/`adjust_used()`）仍然需要它先建行。
2. **目录列表与计数合一**。新增 `Folders::children_with_counts()`：`LEFT JOIN` 一个按 `folder_id` 分组的子查询，一次拿到子目录和各自的文件数。原来的两步（`children()` + `Files::counts_in_folders()`）合成一步，`items` 的响应字段不变（`folders[].count`）。
3. **去掉独立的存在性校验**。`items()` 原先先 `Folders::get()` 验 404，再 `breadcrumb()` 取路径 —— 后者本来就会逐级 `get()`。改成只走 `breadcrumb()`，链为空即 404（根目录不参与校验）。语义等价：被删/不属于自己的目录仍然 `sufm_folder_missing`。
4. **概览计数合并**。`summary()` 的四个 `COUNT(*)`（文件、文件夹、待审、已批准）来自三张表但互不依赖，合成一条带四个标量子查询的语句，用 `overview_counts()` 封装。
5. **列表只取该取的列**。`Files::query()` 的 `SELECT f.*` 收成 `f.id,f.folder_id,f.display_name,f.charged_bytes,f.pending_request_id,f.created_at` 加 `p.post_mime_type,p.guid` —— REST 转换器只读这些字段，清单版本、来源、存储状态都被无谓地拉过网络。

**前端流畅性**：

1. **首屏两个请求并行**。`refresh()` 与启动流程原来是 `loadSummary().then(loadItems)`，两次往返串起来；两者读不同表、互不依赖，改成 `Promise.all`。
2. **`content-visibility: auto`** 加到 `.sufm-file-card`，配 `contain-intrinsic-size: auto 168px`。首屏 40 张卡片（该站平均 326KB/张原图）不再全部参与布局与绘制，滚到才渲染；声明内在尺寸是为了滚动条不跳。
3. **`decoding="async"`** 加到栅格与桌面行两处 ``，解码移到主线程之外，避免大图解码卡住滚动与点击。

**为什么不顺手生成缩略图**：抽样附件的 `_wp_attachment_metadata['sizes']` 是空数组——该站在上传阶段就不生成任何派生尺寸（缩略图模块把尺寸全关了）。前端因此没有更小的图可换。要真正减流量得先恢复派生尺寸生成，那是另一个决定（涉及磁盘与备份），不在本次「少用数据库」的范围里，已在结论中告知用户。

**EXPLAIN 观察**：根目录列表（`folder_id=0`）走 `PRIMARY` 全索引扫描 62 行（`Using where`），因为 `lifecycle='active'` 不在复合索引前缀里但排序按 `f.id DESC`；进入具体文件夹时命中 `owner_folder_lifecycle`（`ref`，4 行）。数据量在这个量级（130 行）时两者都远低于 1ms，暂不重建索引——复合索引 `(owner_id,folder_id,lifecycle,id)` 已存在，只是优化器对根目录这条更愿意用主键顺序免排序。

**验证**：`items` 3 条 / `summary` 2 条，四类过滤（根目录、搜索、类型、分页）与文件夹视图、越界 `cursor`、不存在的 `folder_id`（仍 404 `sufm_folder_missing`）全部通过，计数与直接 SQL 逐项一致；浏览器实测 `/user/files`：列表 40 行、栅格 48 卡（含 8 个文件夹）、`content-visibility: auto`、`decoding: async`、右键菜单可开、搜索可用、无 `pageerror`；`phpunit` 388 tests / 1089 assertions（5 skipped）全绿。

## 搜索索引：mime_group 冗余 + 二元组倒排（schema 1.5.0 / 1.6.0）

用户要求「先把 mime_group 冗余掉（分类页去 JOIN）→ 再上 bigram 倒排做搜索」。两件事分开上线，每一步都先用同构 bench 表（`{prefix}bench_files` / `{prefix}bench_posts`，5 万行/用户，MariaDB 12.3.2，测完 DROP）量过再写代码。

**先测量**（5 万行、单用户、全库搜索）：

| 方案 | 耗时 | 结论 |
| --- | --- | --- |
| 现状 `display_name LIKE '%x%'` | 50–81ms | 基线 |
| `display_name` 加覆盖索引 | 80ms | 无效，前导通配走不了索引 |
| 派生表 `GROUP BY file_id HAVING COUNT(*)=N` | 217ms | 更慢（派生表约 57 万行） |
| 上述 + `FORCE INDEX (PRIMARY)` | 159ms | 仍慢 |
| 派生表前置 + `STRAIGHT_JOIN` | 78.6ms | 与 LIKE 持平 |
| FULLTEXT + 二元组转十六进制（绕最小词长） | 125–144ms | 更慢，弃用 |
| **稀有 token 预筛 + 单 token join** | **0.2–5ms** | 采用 |

1. **`mime_group` 落列（1.5.0）**。分类筛选原来要 JOIN `wp_posts` 读 `post_mime_type`，加 `mime_group varchar(16)` 与 `owner_group_lifecycle(owner_id,lifecycle,mime_group,id)` 后只听本表；`Files::mime_group_for()` 是唯一推导入口（`image/`、`video/`、`audio/` 用前缀，文档/压缩走 `type_groups()` 白名单，其余 `other`）。
2. **倒排表而不是 FULLTEXT**。MariaDB 没有 ngram 解析器，InnoDB FULLTEXT 的最小词元长度是 3，2 字中文二元组会被直接丢掉；把二元组转十六进制确实能塞进去，但实测比 LIKE 还慢（FTS + filesort 开销）。
3. **先探针、再决定走不走倒排**。`SELECT token,COUNT(*) ... GROUP BY token` 全量计数要 43–48ms，比 LIKE 还贵；改成有界探针 `SELECT COUNT(*) FROM (SELECT 1 FROM tokens WHERE token=%s LIMIT 1500) p`（约 0.75ms/token，最多探 4 个），只有命中「稀有」（<1500 条 posting）才用倒排，否则直接 LIKE。
4. **LIKE 始终保留**。二元组 AND 命中会有假阳性（`扫描X全能` 同时含 `扫描/描全/全能`），所以倒排只负责缩小候选集，`display_name LIKE '%原词%'` 仍作精确校验；候选集很小，代价可忽略，换来的是结果永远和以前一致。
5. **readiness 护栏**。`token_index_ready()` 要求 schema 版本一致且 `MAX(sufm_files.id) <= sufm_tokens_after`（水位选项），不满足就整条搜索退回 LIKE —— 批量导入或旁路写入的行不会「藏起来」搜不到。
6. **回填与扫尾**。install 期分批（20 × 500），`sufm_tick` 每分钟再扫一轮（水位法，每行只处理一次），`wp sufm backfill` 一次跑完 mime_group + tokens；`set_lifecycle('purged')` 同时删该文件的 token；uninstall 清 `sufm_backfill_pending` / `sufm_tokens_pending` / `sufm_tokens_after`，表由 `Schema::tables()` 统一 drop。
7. **写入路径**。`create()` 与 `rename()` 内联同步 token（`sync_tokens()` 先删后插、`INSERT IGNORE`）；`Media_Mover` 等纯 update 路径不重复实现，靠 tick 扫尾覆盖。

**验证**：`Schema::maybe_install()` 幂等（1.6.0、`after=165`）；`{prefix}sufm_file_tokens` 2498 行 / 134 个文件全部有 token；REST 冒烟 `扫描`→1（深层 `测试文件夹` 内）、`21`→4、`jpg`→1、`jjpg`→0（错误组合被 LIKE 滤掉）、`a`→5、`2026`→5，每次 2–3 条 SQL；前端 `/user/files` 与写作面板搜索均正常，面包屑显示 `全部文件 / 搜索「…」` 且文件夹区隐藏。最坏情况（无稀有 token）与改前同价，另加 ≤3ms 探针成本。

## 「全部文件」= 根目录；搜索与分类才跨目录

**历史**：先按「整个文件柜」实现过一版。用户随后反馈：把文件整理进虚拟文件夹后，「全部文件」仍然把它们列出来，「整理看起来根本没生效」（2026-11-07）。当次改回根目录语义。

**定案**

1. **根视图只列根目录**。`items()` 的 `scope` 只在「有搜索」或「有分类」时为 `all`；根视图与进入子目录一样，只查 `folder_id` 的 active 文件。归档进文件夹的文件从根列表消失，这是整理生效的唯一信号。
2. **搜索/分类跨整个文件柜**。一次搜索要能找到深层文件，所以这两种请求一律 `all_folders`，并且不返回文件夹卡片；列表项带 `folder` 字段，前端追加文件夹名（`.sufm-in-folder`）。
3. **数字说真话**。根视图首屏的 `total` 取 `Files::count( $owner, 0 )`（当前目录总数，`cursor = 0` 时才查），前端显示「71 个文件」而不是「已加载 40 个」；翻页、筛选、子目录都不付这笔 COUNT。
4. **面包屑不重复**。根视图不追加 scope chip；搜索时显示 `全部文件 / 搜索「…」`，分类时显示分类名。
5. **文件夹是归档，不是副本**。一个文件只能在一个文件夹里；移动就是移动，根目录与文件夹不会同时出现同一条记录。

## 不接入 MeiliSearch 做文件检索（2026-11-07 评估，暂缓）

用户提问「服务器上装的 MeiliSearch 能不能加速文件检索」。结论：**能接，但现在不接**；先记录实测与触发条件，真有需求再启动。

**本机实例实测**（只读探测，未改任何配置）：

| 项 | 实测 |
| --- | --- |
| 版本 | meilisearch 1.55.0，单二进制约 357MB，数据目录 31MB |
| 进程 | 以 Web 用户常驻，RSS ≈736MB；仅监听 `127.0.0.1:7700` 与 `[::1]:7700` |
| 索引 | 一个站点的文章索引 41 文档（该站文章搜索在用），其余索引为空 |
| 启动 | 无 systemd unit、无 crontab 条目 —— 重启后不会自动拉起 |

**语义实测（关键）**：Meili 对中文做分词，只在「整词 + 前缀」层匹配，**不支持任意子串**。

| 查询 | 结果 | 含义 |
| --- | --- | --- |
| `媒体工具` | 2 条 | 分词有效 |
| `Saku` | 1 条 | 前缀匹配有效 |
| `体工` | **0 条** | 词中间片段搜不到 |

文件名是 `20261106-233155-aQ4zj.webp` 这类机器生成串，用户常搜中间片段（`Q4zj`、`5KV`）。要在 Meili 上支持，只能自己把名字预切成二元组塞进字段——等于把现有 bigram 索引搬进另一个进程再加一层 HTTP，收益为零。

**速度账**：现状 `bigram 倒排 + 稀有 token 预筛` 是 0.2–5ms（最坏退化 LIKE 50–80ms/5 万行）；Meili 引擎 0–1ms，但从 PHP 发 HTTP 端到端约 2–4ms。**同一量级，换过去最多打平。**

1. **不接入的第一理由是多一个真相源**。`sufm_files` 现在是唯一真相；接入就得在 `create / rename / set_lifecycle(purged) / 移动` 每个写路径同步，并重建「同步落后」的水位——和 tokens 回填同类工程，但要多维护一个外部服务（还无 systemd 守护）。
2. **多租户过滤是安全边界**。每个用户只能搜到自己的文件，必须 `filterableAttributes: [owner_id]` 且每次查询带 filter；漏一次即越权。
3. **必须有降级路径**。Meili 不可用时不能让搜索变空，沿用 `token_index_ready()` 的思路：探活失败自动回退现有 SQL。
4. **密钥不能出现在前端**。前端只走 `sufm/v1`，key 只存在于服务端；索引里只放 `id / display_name / folder / mime_group / owner_id`，不放大字段。

**将来的触发条件**（任一成立再启动，届时按派生缓存实现）：

- 要搜**正文内容**（PDF 抽取文本、OCR）——这是 LIKE 与二元组都做不到的；
- 需要**错字容忍 / 拼音**检索；
- 单站文件量到 **20 万+**，SQL 退化路径不可接受；
- 想做**统一全站搜索**（文章 + 帖子 + 文件 + 页面），复用同一实例。

接入时的正确姿势：DB 仍是唯一真相，Meili 只是派生缓存；`wp sufm reindex` 全量重建且可重复执行；同步水位可观测；服务不可用时自动回退 SQL；owner 过滤在服务端强制。

**自托管 Meili 的部署要点**（通用，接入前先满足）：master key 不要写在进程命令行里——本机任何用户 `ps` 都能看到，应改为权限 0600 的配置文件或环境变量注入；实例若要跨机访问，前面加反向代理并配 IP 白名单，默认只监听 loopback；补一个 systemd unit 或等效守护，否则重启后搜索服务会静默消失，而依赖它的前台查询只会表现为「搜不到东西」。

## 空间扩容支付收口与对账（2026-11-08，2026-11-09 补齐）

**背景**：空间扩容订单原来走 Zibll 的 `payment_order_success`，`Space_Store::grant_from_order()` 把 `source`/`channel` 固定写成 `'points'`，并把 `order_id`/`order_num`/`price`/`points` 清零。现金（含余额）购买因此被记成积分兑换，既污染订单/收入字段，也会占用 `points_used_bytes()` 的积分日限额。与此同时，主题对所有支付方式共用一个成功钩子，插件无法从钩子上区分余额与外部扫码。

**决策**：

1. **空间扩容只开放后台勾选的支付方式，默认仅余额**。默认值在 `Space_Settings::defaults()` 的 `allowed_methods = ['balance']`（`src/UserFiles/Space_Settings.php:71`）；`get()`（`:170-171`）对已存值整体覆盖，避免 `array_merge` 把数字索引追加成两项；`allowed_methods()`（`:265`）读取并规范化该设置；`payment_methods()`（`Space_Store.php:194`）末尾经 `filter_payment_methods()`（`:249`）与主题通道取交集，`purchase()`（`:311`）再用过滤后的 map 做服务端硬校验（`:347-351` 返回 `sufm_space_method_missing`）。`sufm_space_allowed_payment_methods` 过滤器只能继续收窄，不能重新启用未勾选通道；外部扫码必须由管理员在「支付方式」卡片勾选，风险自担。
2. **订单发放按渠道记账**。`normalise_order()`（`:999`）解析 `points`（`other.points` 优先，`pay_detail.points` 次之，积分渠道可用 `round(price)` 回退）与 `pay_detail`；`grant_ledger_fields()`（`:846`）输出 `source/channel/order_id/order_num/price/points`；`grant_from_order()`（`:881`）参数化 INSERT（`:948-966`）。余额单写 `purchase/balance` 且订单字段齐全；积分单写 `points/points` 且保留积分；其他渠道写 `purchase/<pay_type>`。
3. **保留防重复发放**：积分直兑会创建 `sufm_space_points` 订单并触发同一个成功钩子；该订单的 `plan('points')` 不存在、`bytes=0`，`grant_from_order()` 返回 `false`，不会重复发放。任何改写都必须保留这条断言。
4. **退款按订单渠道补偿钱包**。`order_refunded`（`Space_Store::register_hooks()`，`:3014`）→ `on_order_refunded()`（`:1268`）先把匹配 grant 原子置 `refund_pending`，再释放配额，然后 `settle_refund()`（`:1407`）：`balance` 加 `order_price`，`points` 加积分（缺失时 `round(price)`），其他渠道只释放授权。成功置 `refunded`；失败 `attempts+1`，满 5 次置 `refund_failed`。重试由 `retry_refunds()`（`:1672`）在 tick 中执行，先用条件 UPDATE 抢占订单，避免两个 worker 重复加钱。
5. **退款查重使用主题 meta 路由**。`wallet_refund_recorded()`（`:1632`）优先 `zib_get_user_meta()`，检查同 `order_num`、`type='space_expand_refund'`、`value>0` 的记录，覆盖「钱包已加钱、grant 状态未写回」的崩溃窗口；主题记录最多 50 条且无唯一键，这是弱幂等边界。
6. **每日自动对账改为租约 + 指数退避**。`maybe_reconcile()`（`:1838`）先读 `reconcile_state()`（`:1932`），未到 `next_attempt` 直接返回；到点先写租约（`last_attempt=now`、`next_attempt=now+900`）再调用 `reconcile(true,100)`（`:2173`）。成功且 `missing<=healed` 且没有更多页时写 `last_success`、`failures=0`、`next_attempt=now+86400`；成功但仍有更多页时 15 分钟后继续排空；失败或 `ready=false` 时 `failures+1`，按 `RECONCILE_BACKOFF`（`:48`，900/1800/3600/7200/14400/21600 秒）取 `reconcile_delay()`（`:1995`），封顶 6 小时。`save_reconcile_state()`（`:1971`）把五项状态写回 option `sufm_space_reconcile_last`；旧的标量时间戳会迁移为 `last_attempt=旧值`、`next_attempt=旧值+86400`。`space.reconcile.alert` 每天最多一条，写 `last_alert`。手动 REST 对账保留。
7. **面板空态**。`Space_Panel::build_data()` 用 `cash_ready = 现金套餐非空 && 支付方式非空`（`src/UserFiles/Space_Panel.php:137`）与 `points_ready = points_state.enabled && 积分套餐非空`（`:141`）；两者都 false 才不渲染。无现金时默认积分，`confirmPurchase()` 在积分模式下不建现金单。
8. **支付方式与积分入口由后台显式开关**。管理员在「支付方式」卡片勾选主题通道（默认仅 `balance`），全部取消勾选即关闭现金收银台；`Space_Settings::sanitize()`（`:386`）用 `allowed_methods_present` 区分「全部取消」与「表单未提交该字段」，`sanitize_methods()`（`:770`）负责去空去重。积分入口由独立的 `points[enabled]` 控制，`points_enabled()`（`:280`）读取开关，`points_state()`（`Space_Store.php:3050`）同时要求开关打开且单价大于 0，`redeem_points()`（`:3221`）在关闭时返回 `sufm_points_off`。不能再靠清空积分套餐或把单价设为 0 来「关闭」积分。
9. **历史订单授权只审计、按需回填订单字段**。`audit_legacy_order_grants()`（`:2326`）只查 `grant_key LIKE 'order:%'` 且 `order_id=0` 或 `order_num=''` 的行，逐行交给 `audit_legacy_order_grant()`（`:2414`）；校验订单存在、已支付、owner 一致、商品前缀 `sufm_space_`，再按当前渠道规则重算字段。默认 dry-run；`wp sufm grants --apply` 才写入，且只更新 `order_id/order_num/price/points/source/channel/updated_at`，绝不改 `bytes/expires_at/state/label/grant_key/meta`。找不到订单/订单未支付/owner 不符/商品不符/字段不一致分别返回 `missing_order`/`order_not_paid`/`owner_mismatch`/`not_space_product`/`key_mismatch`，不做猜测。
10. **`refund_failed` 仍人工处理，不自动复活**。退款重试只处理 `refund_pending` 且 `attempts<5`（`:1672`）；第 5 次失败置 `refund_failed` 并写 `space.grant.refund_failed`（`:1522`）。主题订单已置 `status=-2`，不会再次触发 `order_refunded`。自动复活需要订单级互斥和钱包幂等键；当前主题钱包没有唯一键，强行自动可能重复加钱，因此保留人工确认入口。

**测试与运行证据**：

- 2026-11-08 单测 `SpaceStorePaymentTest` / `SpaceStoreRefundTest` / `SpaceRulesTest` = 20 tests / 69 assertions；余额退款 100→130（+30），重复回调不再加钱；积分退款 520→610（+90）；崩溃窗口预写退款记录后不重复加钱；外部 `alipay` 只释放授权；失败重试 `refund_pending/attempts=1` 恢复后到 `refunded/attempts=2`，连续 5 次失败置 `refund_failed`；面板四态 8251 / 6408 / 6195 / `null`。
- 2026-11-09 支付设置 UI：1440 宽两列，1024/782 宽单列，无横向溢出；只提交积分开关时价格保留（777/11/22 实测），全部取消现金后 `allowed_methods=[]`，前台无现金入口；恢复后 `['balance']`。
- 2026-11-09 对账运行期：旧标量 `1794152631` 迁移为 `recon_next=1794239031`；成功后 `next=+86400`；同进程临时重命名 grants 表制造失败，`failures=1`、`next=+900`、`last_alert` 写入且立即再 tick 被租约挡住；第二次失败 `failures=2`、`next=+1800`、无第二条告警。
- 2026-11-09 历史回填：测试站合成 `order:9900000000000000001` + grant id18，dry-run 返回 `pending`，`--apply` 返回 `filled`，库中变为 `purchase/balance/order_id=21/order_num=9900000000000000001/price=30.00/points=0`，`bytes/state/label` 不变；第二次运行 0 candidates；`points:` 授权不被选中。测试数据与 option 已清理。
- 2026-11-09 质量门：PHPUnit 423 tests / 1257 assertions / 5 skipped；PHPStan `[OK] No errors`；PHPCS 177 files 0 errors / 0 warnings。
- 生产只读核对：`{prefix}sufm_space_grants` 4 行，其中 `order:` 行字段完整、2 行 `points:` 是直兑回退无主题订单；当前待回填现金行为 0，因此部署后只跑 dry-run。

**已知边界**：

- 预充值余额仍由主题的支付宝/微信充值产生，站点仍是收款方；退款、发票、消费者权益与资金合规责任不因「空间只收余额」消失。本决策是支付入口收口，不是零风险。
- 外部渠道退款不代付，必须在主题/支付平台完成；插件只释放授权。
- 主题 `balance_record`/`points_record` 最多 50 条且无唯一键，查重可能被挤出；不是强幂等。
- `refund_failed` 不会自动复活，需要人工处理；`wp sufm grants` 默认 dry-run，历史回填必须由操作员确认。
- 对账失败按 15 分钟到 6 小时退避，不保证立即重试；告警每天最多一条。旧的标量水位迁移后会先等一个 24 小时窗口。
- 历史回填只处理 `order:` 且订单字段缺失的行；`points:` 直兑没有主题订单，保持原样。
- 积分入口由 `points[enabled]` 独立控制，但已售出的积分授权不受关闭影响。

**维护动作**：改支付/发放/退款/对账代码必须同步 `tests/Services/SpaceStorePaymentTest.php`、`SpaceStoreRefundTest.php`、`SpaceStoreReconcileTest.php`、`tests/SpaceSettingsTest.php`，跑 `phpunit`/`phpstan`/`phpcs`，并按《图谱同步说明》重扫图谱。

## 上传目标指纹以「桶身份」为准，profile 行 id 不参与（1.28.1-beta-5，2026-11-16）

**背景**：同一家厂商、同一个桶、同一套凭据存成两条配置（换服务商测试后新建的那条，就是原配置的副本），切换后 130 张已同步附件的 CDN 地址全部回退成站点域名；同步中心的附件详情跟着加载站点域名；缩略图「立即测试」报「服务器返回 404，请求被拒绝。」。

**决策**：

1. **上传指纹 = 目的地**，不再包含配置行 id。`Synchronous_Uploader::target_hash_for()`（`src/S3/Synchronous_Uploader.php:496`）现在算 `sha256("v2|provider|bucket|endpoint|upload_path")`。两条配置指向同一个桶就是同一个目标；换了桶、换了 endpoint、换了对象前缀仍然是换目标。
2. **旧指纹继续被接受，不重写全站 post meta**。`target_hashes_for()`（`:519`）返回当前身份加每个已知配置行的旧写法别名（`sha256(profile_id|provider|bucket|endpoint|upload_path)`），`target_matches()`（`:554`）按集合判断。生产存量 130 张附件写的是旧值，靠别名命中，立即恢复 CDN 地址。
3. **判定点统一走 `target_matches()`**：`Storage::revert_unsynced_url()`（`src/S3/Storage.php:677`）、`Synchronous_Uploader::finalize()`（`:226`）、`Action_Worker::run()`（`:102`）与 `write_back()`（`:235`，多收一个 profile id，用于队列行所属配置已被删除的情形）、`History_Migrator::run_batch()`（`:158`）。任何一处改回 `hash_equals` 都会把同桶换配置重新判成换桶。
4. **上传侧与删除侧仍然不互比**。`Delete_Jobs::target_hash()`（`src/S3/Delete_Jobs.php:61`）继续算 `provider|bucket|endpoint|region`，语义是「这条删除任务属于哪个桶」，改了会让 `sio_s3_deletes.target_hash` 全部 drift。本次只改上传侧。
5. **预览与探测用媒体域名**。`Sync_Center_Module::preview_payload()`（`src/S3/Sync_Center_Module.php:1577`）对已同步的公开对象优先给 CDN 地址；`Probe::sample()`（`src/Thumbnail/Probe.php:377`）优先取已同步附件，并把取样 URL 经 `Storage::map_local_to_cdn()`（`src/S3/Storage.php:734`）换到 CDN 域名。命名样式 `/siothumb` 只在 CDN 域名存在，用站点域名探测必然 404。

**已知边界**：别名表只覆盖「当前站点还知道 id」的配置行。队列行里记录的 profile 已从 `s3_options.profiles` 删除时，靠 `target_matches()` 的第三个参数（队列行自己的 profile id）兜住；两者都拿不到时按换目标处理，宁可停止动作也不写错桶。

**维护动作**：改 `target_hash_for()` 的字段集合必须同时改 `target_hashes_for()` 的旧别名构造，并跑 `tests/TargetFingerprintTest.php`（6 条）与 `tests/StorageUrlGateTest.php`（含 `map_local_to_cdn` 两条）。

## 换桶后 URL 用同步索引自愈，指纹纠正不重启同步时钟（1.28.1-beta-6，2026-11-17）

**背景**：从腾讯云切到缤纷云（真正的换桶）后，130 张已同步附件的地址全部退回站点域名，而不是 `bf.example.com`。上一版（beta-5）只解决了「同一个桶存成两条配置」，换桶这一步仍然按「不是同一目标」把 URL 拉回本地。

**根因**：`Storage::revert_unsynced_url()`（`src/S3/Storage.php:660`）只相信附件 post meta 里的目标指纹（`_sakura_imgopt_s3_target`）。换桶后指纹必然不匹配，于是 `should_keep_local()` 判定回退；而切换配置（`Profile_Manager::switch_profile()`）根本不碰 post meta，所以没有任何路径把指纹改写成新的，URL 永远不会自愈。生产实测证明对象其实已经在缤纷云桶里：`{prefix}sio_sync_index` 中 130 行对该 profile 全部 `status=synced`、`seen_local=1`、`seen_remote=1`、`local_size=remote_size`，抽查 10 个 key 两个 CDN 都返回 200。

**决策**：

1. **指纹不匹配时用同步索引作证据，而不是直接回退本地**。`confirmed_in_active_bucket()`（`:711`）先走 `target_matches()` 快路径（同桶别名，零查询）；不命中且附件有本地文件时才进 `index_confirms()`（`:742`）：把该附件 `_sakura_imgopt_s3_objects` 记录的每个 key，到 `{prefix}sio_sync_index` 里按当前活动 profile 查行，任何一行不是 `synced` 就判不确认，全部是 `synced` 才认为对象确实已经在新桶，保留 CDN 地址。
2. **`status='synced'` 这一条就够，不再自己比大小**。`Index_Repository::reconcile()`（`src/Sync/Index_Repository.php:858`）的 UPDATE 已经保证 `synced` 蕴含 `seen_local=1 AND seen_remote=1 AND local_size=remote_size`；重复判断只会引入两套口径。
3. **确认后一次性改写指纹，把慢路径收敛回快路径**。`Sync_Status::retarget()`（`src/S3/Sync_Status.php:95`）只写 `_sakura_imgopt_s3_target`，**不动 `_sakura_imgopt_s3_synced_at`**。不能用 `mark_synced()`（`:69`）：它会刷新同步时间，界面会显示成「刚刚重新上传过」，而实际上一个字节都没上传。改写之后 `wp_get_attachment_url` 回到纯 post meta 判断，不再查库。
4. **每请求缓存 miss 与 hit 两种结论**。`Storage::$index_confirmed` 保证一张附件在一个请求里最多查一次索引；命中后因为指纹已改写，下一个请求走快路径。
5. **开关与未装索引都退回旧行为**。`Sync\Feature::enabled()` 为假（同步索引被关闭）、或 `Sync\Schema::VERSION` 与 `sakura_imgopt_sync_schema` 不一致（表没建）时 `index_confirms()` 直接返回 false，行为与 beta-5 完全一致：换桶即回退本地域名。宁可显示站点域名，也不要在没有证据时把 URL 指向可能不存在的对象。
6. **对象 key 允许多种写法**。`key_candidates()`（`:802`）接受完整对象键、去掉 `ABSPATH` 的相对路径、补上 `upload_path` 前缀的写法，因为历史数据里 `_sakura_imgopt_s3_objects` 三种形态都出现过。生产现存的是完整对象键。

**已知边界**：索引只能证明「扫描看到的云端对象」，不能证明对象可公开读取；CDN 域名本身是否可用仍由 `Probe` 那一侧验证。索引被 `Settings_Saver` 在换桶保存时 `purge_index()` 清空后，在下次扫描完成前，URL 会退回站点域名——这是有意的降级，不是回归。

**维护动作**：改索引判定必须同时跑 `tests/StorageBucketSwitchTest.php`（11 条，含「指纹改写后同步时间不变」「索引缺证据时回退本地」「索引功能关闭时回退本地」「索引未安装时不查库」）与 `tests/StorageUrlGateTest.php`（11 条）、`tests/SyncStatusTest.php`（11 条，含 `retarget()` 不刷新时间）。

## 启用开关只由配置卡片写入，保存表单不再决定 S3 开没开（1.28.1-beta-7，2026-11-17）

**背景**：「启用 S3 存储」原本是连接设置卡里的一个复选框，与「用哪一份配置」分开存放。两个控件可以各自为真，于是出现半应用状态：站点图片地址已被改写、上传却仍在暂停；或反过来，配置看着在用、地址却指向站点域名。beta-1 修换服务商覆盖、beta-6 修换桶 URL 也是同一个形状——状态没被显式建模，只能靠填表时顺手带过去。

**决策**：

1. **一张卡片就是一次操作意图**。点非活动卡片 = 切换并启用（`Profile_Manager::enable_profile()`，`src/S3/Profile_Manager.php:49`）；点当前活动卡片 = 关闭但保留 `active_profile_id`（`:62` 的 `disable()`）。三者共用私有 `activate( $id, ?bool $enabled )`（`:87`），`switch_profile()`（`:35`）只是 `$enabled = null` 的别名，保留给不接受开关语义的调用方。
2. **`Settings_Saver::save()` 不再读 `$_POST['enabled']`**，一律沿用库里旧值（`src/S3/Settings_Saver.php:237`）。保存表单只负责配置内容，启停与切换都不归它管。
3. **AJAX 就地重绘，不整页刷新**。`wp_ajax_sakura_s3_toggle_profile`（`includes/class-s3-storage-module.php:82`，处理函数 `:146`）校验 `manage_options` 与 `sakura_s3_toggle_profile` nonce 后，回传 `S3_Storage_Page::state_payload()`（`src/S3/S3_Storage_Page.php:720`）——卡片深浅、徽章、删除按钮文案、顶部状态卡一次往返全换，前端不重新取页面。
4. **保存非活动配置不动活动镜像**。`keep_live_mirror()`（`src/S3/Settings_Saver.php:145`）保留 `MIRROR_FIELDS`（`:127`：provider/bucket/space/region/endpoint/key/secret/object_acl/upload_path/upload_url_path）。这些键同时驱动上传、状态卡与附件 URL 改写，让一份没在用的配置覆盖它们等于把整站点指向没人选过的桶。
5. **连接卡回归「新增 + 编辑」**。删掉复选框后，连接卡只剩新增与回填两种用途；表单默认留空，「新增账户配置」会清空残留的 `profile_id`，避免「新增」变成「覆盖」。
6. **停用提示跟着 `enabled` 走**。`Config_Notice::should_prompt_paused()`（`src/S3/Config_Notice.php:105`）在 `is_enabled()` 为真时不再提示，卡片是唯一开关后，这条提示的语义才与界面一致。

**已知边界**：`enabled` 与 `active_profile_id` 仍然可以各自独立地写进 option（例如 CLI 直接改库），`disable()` 不清 `active_profile_id` 是刻意的——重新点回那张卡片不该要人重选桶。

**维护动作**：改开关语义必须同时跑 `tests/ProfileManagerTest.php`（含 `switch_profile()` 不改 `enabled` 的回归断言）与 `tests/ConfigNoticePausedTest.php`；`state_payload()` 增删字段要让前端 `initProfileToggle()`（`assets/ui/js/pages/storage-connection.js:579`）同步。

## 连接表单不接受空桶名：宁可退回，也不要存出半份配置（1.28.1-beta-8，2026-11-17）

**背景**：beta-7 把连接卡改成「新增配置」的空白表单后，直接点保存会拿顶层凭据存下一份没有桶名的配置，卡片永久停在「配置不完整」，还会占住 `profiles` 里的一行。

**决策**：`Settings_Saver::save()` 在 `'' === $bucket_raw` 时立即 `redirect( array( 'saved' => '0', 'error' => 'bucket' ) )`（`src/S3/Settings_Saver.php:201-202`），错误文案指向「去点已保存的配置小卡片」。空白表单的默认保存是误操作，不是半成品草稿——草稿只在**编辑**一份已有配置时才允许不完整。

**已知边界**：「活动且启用的配置必须完整」是另一道守卫（`:353`，`error=config`），两者不重叠：前者拦新增，后者拦切换/启用。

**维护动作**：放宽这条守卫等于允许 `profiles` 里出现无桶名行，届时所有按 `bucket` 过滤的渲染（`Options::saved_profiles()`）都要同步处理。

## 保存一份没在用的配置，不能把活动凭据写成明文（1.28.1-beta-9，2026-11-17）

**背景**：beta-7 加 `keep_live_mirror()` 时，回填来源是 `Options::all()`——那是解密后的视图。于是每次保存非活动配置，顶层 `key`/`secret` 都以明文写进 `s3_options`，下一次请求才由 `Credential_Cipher::migrate_legacy_option()` 重新加密。表现有两层：明文落库的窗口确实存在；即使不看安全，sodium 每次用新 nonce，顶层密文每次都变，逐字段 diff 无法判断是否真的改了凭据（beta-9 验收就是靠 diff 只有一条 `saved_at` 才证明保存没副作用）。

**决策**：`keep_live_mirror( array $stored, array $raw )` 的第二个参数改成**从 `get_option()` 取到的原始值**，密文原样搬过去，绝不经 `Options` 的解密视图。逻辑从 `save()` 内联抽成独立静态方法，便于单测（`tests/SettingsSaverTest.php` 两条用例：密文原样、缺键不回填）。

**已知边界**：这条规则只保护「非活动配置保存」这条路径；`save_behaviour()`、`Profile_Manager::activate()` 写的是各配置自己的字段，本来就不是密文视图。

**维护动作**：任何「把 option 里的值搬到另一个键」的新逻辑，来源必须是 `get_option()` 的原始数组，不是 `Options::all()`。

## 配置文件卡片直接跑连接测试，不改活动配置也不写库（1.28.1-beta-10，2026-11-17）

**背景**：已保存的配置卡底部原本只有一枚通栏「删除此配置」。想确认「这份配置还活着吗」的唯一办法是切过去、传一张图、再看结果——而切换本身会改活动配置与站点图片地址，是一个有副作用的诊断手段。

**决策**：

1. **只读探测**。`wp_ajax_sakura_s3_probe_profile`（`includes/class-s3-storage-module.php:81`，处理函数 `:366`）只收 `profile_id`，用该配置自己的密钥建客户端跑 `Connection_Probe::diagnose()`（`src/S3/Connection_Probe.php:51`），全程不切配置、不写 option、不触发上传。
2. **快照是密文，必须先过 `Options`**。`Options::profile_options()` 返回的是库里的原始快照（`key`/`secret` 仍是密文），而 `Client_Factory::make()` 直接从数组读 `key`/`secret` 去签名。因此处理函数先 `new Options( $snapshot )->all()` 解密再交给工厂——否则会把密文当 Access Key 使用。多吉云不走这一步：工厂把 `credentials` 传成闭包，临时凭据在真正签名时才取（见本文件「临时凭据必须按需续期」条）。
3. **慢但可用要单独说**。往返超过 800ms 报「能用但偏慢」，避免一次跨地域重试被读成健康；失败与缺字段分别给「找不到这份配置」与 `missing_fields_message()` 的原文。
4. **按钮是删除表单的兄弟节点，不是 `<button type="submit">`**。放表单里点测试会提交删除。样式上两按钮等分卡片宽度的两列网格（`assets/ui/pages/storage.css:156` 起），都带可见边框与底色，不用 `.btn--quiet`。

**已知边界**：探测用的是配置里存的凭据，密钥失效或桶已删除都会如实报错，但**不校验桶里是否还有本插件的对象**——那需要列举，属于核对而不是连接测试。

**维护动作**：改 `Connection_Probe::diagnose()` 的返回结构要同步前端 `initProfileProbe()`（`assets/ui/js/pages/storage-connection.js:1106`）的 tone 判定。

## 卡片动作按钮：等分两列、静止态就有边框、禁用态自己管透明度（1.28.1-beta-11 / beta-12，2026-11-17）

**背景**：两枚动作按钮原本都挂 `.btn--quiet`——透明底、透明边框、`--g-muted` 文字，读起来像说明文字而不是控件；宽度按文字收缩贴左侧，行宽 252px 里右侧空 57–82px。更麻烦的是子比主题 `admin-main.min.css` 有一条全局 `[disabled] { opacity: .6 !important }`，把「使用中不可删除」压到 60%，插件自己的 opacity 规则被 `!important` 盖掉，灰色禁用文字看起来像消失了一半。

**决策**：

1. **等分两列网格**（`assets/ui/pages/storage.css:156` 起：`grid-template-columns: minmax(0,1fr) minmax(0,1fr)`），按钮各占一半、文字居中，卡片左右不留空档。
2. **静止态就有可见边框与底色**：测试按钮 `--g-card` 底 + `--g-line-strong` 框 + `--g-ink-soft` 字（对比度 12.56），hover 才转强调色；删除按钮静止态即危险色（`--g-bad` 字 + `--g-bad-bg` 底 + `--g-bad-line` 框，5.64），hover 反白填满。**不用 `.btn--quiet` 承载需要被认出的控件**。
3. **禁用态写 `opacity: 1 !important`**（`:188` 起），覆盖主题那条全局规则——禁用的原因文案（「使用中不可删除」）必须可读，对比度 6.17。CSS 里留了注释说明为什么需要 `!important`，免得被当成冗余删掉。
4. **测试按钮必须是删除表单的兄弟节点**，不是 `<button type="submit">`，否则点测试会提交删除。

**已知边界**：主题升级若把那条 `!important` 改成更高特异度选择器，覆盖会失效；验收时量一下禁用按钮的实际对比度。

**维护动作**：这条规则已写进 `docs/开发规则/03-后台UI.md` §4，改插件卡片动作样式时对照那一节。

## 卡片点击不回填表单，表单只用于新增（1.28.1-beta-13，2026-11-17）

**背景**：配置卡片原本是一个提交表单（`sakura_s3_switch`），点一下整页往返；换成 AJAX 之后又出现新的歧义——点卡片到底是在「切换」还是「把这份配置载入下面的表单准备修改」？两种语义混在一个点击上，就会出现「我只是想切一下，表单却被填满了」。

**决策**：

1. **职责切开**：配置卡（`[data-sakura-role="profiles"]`）= 启用、停用、切换；连接卡里的 chip（`.profile-chip`）= 载入表单准备修改。点配置卡片不改写任何表单字段，实测点完 `profile_id` 仍为空。
2. **连接卡更名「添加存储配置」，kicker `NEW PROFILE`，保存按钮「保存为新配置」**（`src/S3/S3_Storage_Page.php:332-333`）。名字必须与它现在唯一的职责一致，否则「连接设置」这个名字会让人以为 S3 连接是在这里管的。
3. **服务商与其已存配置并到同一行**（`:396-413` 的 `.s3-provider-row` 两半结构）：左半是标签 + 下拉框 + 测试按钮，右半是「服务商的已保存配置」标签 + chip 列表。两半各自「标签 → 控件」竖排，标签同字号同粗细，控件落在同一条基线；chip 固定 `height: var(--g-ctl-h)` 单行显示，才能和 38px 下拉框等高。
4. **chip 列表不加 `max-height` / 内部滚动**。chip 是进入编辑的唯一入口，藏在滚动条后等于让人找不到；让它自然换行，左侧控件靠 `align-items: start` 钉在首行。
5. **没有已存配置时右列整体收起**（`.s3-provider-row.is-empty` 改单列、`hidden` 隐藏），避免右侧挂一个空标签。

**已知边界**：宽度断点里改 `grid-template-columns` 的媒体查询必须写在这条规则**之后**——同特异度下后写的赢，写在前面的会被基础规则整体覆盖，表现成「窄屏下选择框溢出自己的单元格」（beta-14 就是这么修的）。

**维护动作**：`.profile-chip` 的尺寸与 `.field__row` 里控件高度耦合（都取 `--g-ctl-h`），改任一处要在 1440 与 390 下同时看标签基线与控件等高。
## 撤回已发布的版本号时必须同时降低数据库里的版本标记（1.28.2，2026-11-17）

**背景**：这一批发版时先按 MINOR 语义发成了 1.29.0（提交 0504dd3、tag v1.29.0、Release、生产部署俱全），随后开发者拍板应走 PATCH，于是把三处版本号收敛为 1.28.2（提交 20cb55c）并重新发布。代码回退了，但生产数据库里的 `sakura_imgopt_version` 还停在 **1.29.0**。

**决策**：

1. **版本标记不跟着代码走，必须手工降下来**。`Upgrade_Guard::needs_upgrade()`（`src/Upgrade_Guard.php:55-61`）只在 `version_compare( $installed, $current, '<' )` 时返回 true。库里标记 1.29.0、代码 1.28.2 时比较为假，`Activation::run()` 再也不会执行——之后任何一次真正的升级（例如 1.28.3）都会因为「已装版本看起来更高」而跳过建表、补 option、排 cron。
2. **回滚动作清单里必须包含改标记**：`wp --allow-root option update sakura_imgopt_version <目标版本>`。这条已写进 `docs/开发规则/06-发布流程.md` §9。
3. **撤回版本号 = 删 Release + 删 tag + 改标记**，三件事一件都不能省。只删 Release 与 tag 只是止住了外部分发，站点内部的升级链是独立断的。

**已知边界**：`needs_upgrade()` 有意把「库里版本更高」当作降级（`upgrade_guard` 的注释里写明 *« A newer stored version is a downgrade and must not be rewritten »*），所以这个守卫**不会**自我纠正。它只在 `$installed` 为空时无条件返回 true，也就是说只有彻底删掉这个 option 才会强制重跑一次升级。

**维护动作**：发布前先确认版本号语义（PATCH / MINOR / MAJOR）再改三处数字——一旦 push 出 Release 就要走完整的撤回流程，代价比发版前多问一句大得多。

## 临时凭据必须按需续期，不在构造期取（1.28.2-beta-5，2026-11-18）

**背景**：多吉云只签发两小时有效的 S3 临时凭据（`POST https://api.dogecloud.com/auth/tmp_token.json`，`ttl` 上限 7200 秒，接口 80000 次/天，永久 S3 密钥只对存储量或日流量超过 10TB 的客户开放）。原来的 `Client_Factory::make()` 在构造客户端时取一次 token、塞进静态数组当永久凭据用。传一张图没事，但「全量重建 / 跨桶迁移 / 重试队列」这些真会跑过两小时的批量任务——尤其是 WP-CLI（`includes/class-s3-cli.php:45`）——会在中途突然全部失败。另一个方向的方案是挂 wp-cron 提前续期，但 WP-Cron 只在有请求时触发，命令行与低流量时段都不准，正是「最需要续期的时候不跑」。

**决策**：

1. **把 `credentials` 传成 callable，而不是数组**。`ClientResolver::_apply_credentials()`（`vendor/s3/vendor-prefixed/aws/aws-sdk-php/src/ClientResolver.php:677`）对 callable 原样放行，`Middleware::signer()`（同目录 `Middleware.php:186-190`）每次请求都会调它——这是 SDK 给出的正规挂载点，不需要我们自己起定时器。
2. **两条硬约束**：闭包必须返回 Promise（`Create::promiseFor()` / `Create::rejectionFor()`），且 `new Credentials( $key, $secret, $token, $expires )` 的第四个参数不能省。`memoize()` 不能用：它的 `REFRESH_WINDOW` 写死 60 秒（`CredentialProvider.php:63`），而我们要在剩余 30 分钟时就换。
3. **续期判定在 `S3_Doge_Cloud` 内部**：`REFRESH_MARGIN = 1800`（`includes/class-s3-doge-cloud.php:26`），`response()` `:257` 先看缓存剩余有效期，够用就直接返回、不发请求。缓存 TTL 不再像旧代码那样扣 60 秒——那等于把「安全窗口」从缓存里削掉，续期失败时连退路都没有。
4. **续期失败要能降级，不能一失败就整站传不上去**。旧凭据还没过期 → 静默继续用，只写日志；真的过期了才返回 false，并且错误码是独立的 `sakura_s3_token_expired`，文案指向「续期失败」而不是「检查 Access Key/Secret」。失败后 60 秒内不再打接口（`RETRY_BACKOFF` / `arm_backoff()`），否则一次接口抖动会被每一次签名放大。
5. **「用户在等结论」的入口要显式预检**：连接测试、配置卡探测、同步中心测试在 `make()` 之后补一次 `Client_Factory::preflight()`。惰性化的代价是构造客户端不再联网，坏密钥不会在那里暴露；不预检的话失败会被推迟到第一次真实请求，并被 `Connection_Probe` 报成「Endpoint 没有响应」。

**已知边界**：

- 预签名 URL 也走同一条凭据链（`S3Client::createPresignedRequest` 会 `getCredentials()->wait()`），所以签出的链接同样受 `REFRESH_MARGIN` 约束；但**链接一旦签出就固定**，签出后凭据过期不会让已发出的链接失效（S3 签名只校验签名时刻的凭据有效性）。
- 缓存放在 transient；站点用外部对象缓存（生产是 Redis）时它不在 `wp_options` 里，排查时要用对象缓存命令而不是翻表。
- 退避窗口是进程外的 transient，但判断与写入之间没有加锁——多进程同时发现过期时会各打一次接口。80000 次/天的额度下这个量级不需要精确互斥，`add_option()` 在 WP 里也不是严格互斥的。
- 目前只有多吉云走这条路。其他厂商若将来也改短效凭据，直接复用同一套：工厂分支 + callable + `$expires` + `S3_Credential_Error` + preflight。

**维护动作**：改 `REFRESH_MARGIN` 要同时看服务商的最小 `ttl` 与任务的最长单次停顿；改 `Credentials` 的构造参数顺序要回看 AWS SDK 的 `CredentialsInterface`，第四个才是 `$expires`；新增入口若会「让用户等一个结论」，记得补 `preflight()`。
## 切桶之后同步中心封存，直到跑完整核对（1.28.2-beta-6 / beta-7，2026-11-18）

**背景**：从多吉云点另一张配置卡片切到缤纷云，页面只给了一条左下角 toast「已启用这份配置。」，同步中心照旧显示上一个桶的 132/132、100.0% 覆盖率、0 待处理——那些数字全是旧桶的结论，而用户看不出这一点。缩略图那边的提醒更晚：要刷新一次页面，才在顶部出现一条 WordPress admin notice。

**决策**：

1. **状态落 option，不落 transient**。`s3_options['reconcile_pending']`（形如 `array( profile_id, at, bucket, from )`）。transient 会过期，页面就会在某个时刻自己假装恢复；封存必须显式解除。`Options::reconcile_pending()`（`src/S3/Options.php:271`）返回 `null` 表示没封存（老站升级也走这条），返回数组表示封存中。
2. **置位与改指向在同一次 `update_option` 里发生**。`Profile_Manager::activate()`（`src/S3/Profile_Manager.php`）在 `$moved = self::target_moved( $previous_target, $raw )` 为真时把 `reconcile_pending` 一并写进同一个 `$raw`，杜绝「新桶 + 旧数字」的中间窗口。`target_moved()`（`:311`）比对 `provider` / `bucket` / `space` / `region` / `endpoint` / `upload_path`——**后来 beta-8 按 R19.3 去掉了 `space`**，它是纯展示字段，多吉云的「存储空间名称」与真桶名毫无关系。
3. **解锁只认「两端全量」**：`Scan_Service::finalize()` 里 `if ( $scan && in_array( (string) $scan->mode, array( 'full', 'resume' ), true ) )` → `Options::clear_reconcile_pending( $profile )`。带上 `resume` 是因为 `Index_Repository::resume_scan()` 会把 mode 改写成 `'resume'`，但那一趟仍然两端全量。`clear_reconcile_pending()` 只认闸门自己记录的 profile（owner 不同直接 return）。
4. **闸门判据只有一条**：*这个动作会不会按索引里的旧数字去向桶里写或删*。禁用：刷新差异、继续核对、重试失败、批量上传/下载/删除、所有行内动作；放行：「开始完整核对」「重新核对（本地+云端）」、立即校准、toggle-index、测试连接、忽略规则保存、补建媒体库记录。前端另有一份 `GATE_ALLOWED`（`assets/ui/js/pages/storage-sync.js`），用 `Object.prototype.hasOwnProperty.call` 判断，避免原型链上的同名键误放行。
5. **服务端也要拦，不能只靠按钮 disabled**。`sakura_s3_retry` 在 `includes/class-s3-storage-module.php:501-513` 补了 409 + `sio_reconcile_required`：失败清单属于旧桶，而旧标签页手里的 nonce 仍然有效。`ajax_resume` / `ajax_refresh` / `ajax_action` 三处同样拦。
6. **切桶提醒走插件弹窗，不走 admin notice**。`S3_Storage_Page::switch_modal_html()`（`:1058-1091`）渲染一张 `OBJECT STORAGE / SWITCHED` 卡片，三条列表（缩略图改写已关 / 同步中心数据是上一个桶的 / 上传行为两开关仍按原绑定），走 AJAX 返回体的 `switchModal` 字段就地弹出；缩略图页那边同样从顶部 notice 改成 `#sakura-thumb-switch-modal`，transient 读一次即删，只弹一次。

**顺带修掉的老缺陷**：`Sync_Center_Module::ajax_scan()` 原本 `$scan_id = $this->scanner->start();` 不传 mode，而 `Scan_Service::start( $profile_id = '', $mode = 'incremental' )` 的默认值是增量——**「开始完整核对」按钮从 v1.22.8（55cb935）起一直发的是增量扫描**，不可能重建新桶全貌。现在改成 `start( '', 'full' )`。

**已知边界**：封存只覆盖「同步索引与它的展示」，不阻止上传（上传会自己写 synced 行）。也就是说封存期间新传的文件是可信的，旧数字才是不可信的。这一点由 R19.5 的「渲染不写库」配合：页面上的数字只读索引，不在渲染时偷偷改指纹。

**维护动作**：新增任何「按索引旧数字动作」的 AJAX 入口，都必须同时进 `guard_reconcile_gate()` 与前端 `GATE_ALLOWED`，并补一条服务端 409 用例；改 `target_moved()` 的字段集合要同步 `tests/ReconcileGateTest.php`（15 条，含「space 不封存 / region 仍封存」两条）。

## 桶身份只有一处定义，三档字段不许混用（1.28.2-beta-8 / beta-9，2026-11-18）

**背景**：同一件事——「这是哪个桶」——在仓库里有五套互相矛盾的定义：附件指纹 v2 用 `provider|bucket|endpoint|upload_path`、legacy 别名多一段 profile id、删除队列 `Delete_Jobs::target_hash()` 用 `provider|bucket|endpoint|region`、切桶判定 `target_moved()` 用六项（含 `space`）、绑定判定 `Options::IDENTITY_FIELDS` 用五项（含 `region`、不含 `space`）。表现是三个真实的 bug：`space` 是纯展示字段却被当成换桶（多吉云改个显示名就封存同步中心）；索引按 `profile_id` 分区，同一桶换一份配置行就再也确认不了对象；`lost_local_count()` 用 `hash_equals` 精确比对，legacy 形式存下的指纹在破坏性确认框里被漏掉、弹窗报 0。

**决策**：

1. **字段分三档**（`docs/开发规则/07-S3存储生命周期.md` R19.2）：A 档寻址 `provider|bucket|endpoint|upload_path`（决定对象在哪、URL 长什么样）；B 档可用性 `region|key|secret|object_acl`（能不能连上，不影响寻址）；C 档展示 `space|upload_url_path|name`（只给人看）。**只有 A 档能当桶身份。**
2. **`Bucket_Identity` 是唯一定义**（`src/S3/Bucket_Identity.php`）。`ADDRESS_FIELDS` / `REACH_FIELDS` / `VERSION = 'v2'`，`from_options()` / `from_profile()` / `hash()` / `fields()` / `same_as()` / `differences()`。`Synchronous_Uploader::target_hash_for()` 与 `target_hashes_for()` 委托它，**输出逐字节不变**（V28 验收：手写旧算法与委托后哈希相同）。
3. **确认走唯一入口** `Bucket_Confirmation`（`src/S3/Bucket_Confirmation.php`）：`confirms( int )` / `confirms_key( string )` / `confirms_many( array )`，顺序固定「指纹 → 索引批量 → 否定」。结果按 `(桶身份, key)` 进 `wp_cache` 组 `sakura_imgopt_bucket`，`flush()` 用 generation 计数整组退休；`Index_Repository` 惰性构造，只有真要查库时才碰 `$wpdb`。
4. **索引按桶身份分区**（Schema 1.9.0，beta-9）。`sio_sync_index` 唯一键从 `(profile_id, object_key_hash)` 改成 `(target_hash, object_key_hash)`，`sio_sync_counts` 主键改 `(target_hash, status)`。**桶是分区键，配置行只是标签**：`profile_id` 降级为「最后一次确认它的配置行」，每次 `upsert` 的 `ON DUPLICATE KEY UPDATE` 把它刷成最新写入者。过渡版（beta-8）先让 `find_many()` 接受「所有指向同一桶身份的配置行」集合，beta-9 再收拢成单值。
5. **渲染期绝不写库**。`Storage::confirmed_in_active_bucket()`（`src/S3/Storage.php:844`）原来命中索引后直接 `status->retarget()` 改 post meta，而这个函数挂在 `wp_get_attachment_url`（`:145`）与 `wp_calculate_image_srcset`（`:174`）上——**每浏览一次文章就写一次库**，生产实测指纹分布随浏览从 126/6 漂到 132/0。现在渲染只读，回填改由 `Scan_Service::finalize()` 的 `backfill_fingerprints()` 做（只在 `full` / `resume` 时进）。
6. **指纹升级成带出处的确认记录**：`_sakura_imgopt_s3_target` 保持裸字符串（旧代码继续比对），另写 `_sakura_imgopt_s3_target_meta = { hash, confirmed_at, confirmed_by: upload|scan, profile_id }`。只有两个写入者：`mark_synced()`（upload）与 `retarget()`（scan），都由私有 `write_target_info()` 生成。`synced_at` 仍然不刷新——没重传就不该假装刚同步。

**踩过的坑**：`wp_cache_get()` 未命中返回 `false`，与「缓存的否定答案」不可区分——必须按引用取 `$found` 才能分清，否则索引兜底永不触发、7 个用例一起红。`Index_Repository` 的构造函数读 `$wpdb->prefix`，任何「构造即 new」在 CLI/REST 下会 `Attempt to read property "prefix" on null`，必须惰性。

**已知边界**：`fast-search.php` 走 SHORTINIT、没有 autoloader，只能就地重写同一套哈希（`hash('sha256', implode('|', array('v2', provider, bucket, endpoint, upload_path)))`）。**改 `Bucket_Identity::hash()` 必须同步改这一处**，代码里有注释标注。

**维护动作**：改 A 档字段要同时动 `Bucket_Identity`、`fast-search.php`、`Delete_Jobs::target_hash()`（它是另一套语义，只加注释不合并）与 `tests/IndexPurgeTest.php` / `tests/StorageBucketSwitchTest.php` / `tests/ReconcileGateTest.php`；Schema 迁移的验收见 07 文档 §9 的 V28j / V28k。

## `includes/` 不搬迁：评估结论（2026-11-18，未执行）

**背景**：`includes/` 是 1.3–1.9 的兼容层，14 个类（6,740 行）加 14 个视图（6,249 行），共 12,989 行，仍在生产承重。文档长期把它当历史遗留，于是反复出现「为什么不搬到 `src/`」。这次按代码实测评估了一遍（对照 `src/` 179 文件 61,187 行；生产 PHP 共 210 文件 74,641 行）。

**决策**：不搬。若将来搬，只做「同 FQCN、仅换文件路径」（方案 A），一次搬完 14 个类；不重排子命名空间（方案 C）。

1. **外部耦合为零**。生产站 themes / mu-plugins / 其他插件里 grep `Sakura\ImageOptimizer` 与旧类名均无命中，同 FQCN 迁移不会破坏站点侧扩展代码——这是「风险不高」的主要依据。
2. **只搬类解决不了问题**。`includes/` 目录仍会留着 14 个视图与 `SAKURA_TOOLS_INC`；要彻底清场得连视图一起搬，而 8 处 src 侧按路径 `include`（`src/S3/Sync_Center_Module.php:369`、`src/S3/Url_Rewrite_Panel.php:102`、`src/S3/Cost_Panel.php:79`、`src/UserFiles/Frontend/Tab.php:164`、`src/UserFiles/Admin/Space_Page.php:225`、`src/UserFiles/Admin/Page.php:389`、`src/UserFiles/Space_Panel.php:265`、`src/UserFiles/Editor/Picker.php:44`）、`System_Settings_Module.php:101`、视图嵌套（`editor-picker-app.php` → `userfiles-tab.php`）与 4 个测试断言都得跟着动，失败面从「类加载」扩到「每个页签的渲染」。
3. **真风险集中在四处**：(a) autoloader 无 classmap，文件位置就是类契约；(b) `__DIR__` 相对视图路径 3 处（`class-image-optimizer-module.php:955` / `:1002` / `:1094`、`class-media-library-module.php:486`、`class-thumbnail-optimizer-module.php:404`）；(c) `tests/bootstrap.php` 手工 require 且不加载 autoloader，765 tests 全绿也证明不了映射；(d) PSR-4 大小写（`GD_Handler.php`、`S3_Doge_Cloud.php`）与 `bin/build-plugin-zip.sh:156` 的必需文件断言。
4. **不做方案 C**。`Backup` 类与 `Sakura\ImageOptimizer\Backup` 命名空间、`Stats` 类与 `src/Stats/` 现已同名共存，子命名空间化必须给这两个高频类改名，牵动约 65 行 src 引用与约 75 行 tests 引用，换来的只是目录观感。
5. **成本主要在文档与生成物**。`07-S3存储生命周期.md` 39 处 `includes/` 引用（含 20+ 个带行号的 `class-*.php:N`）；当时的代码结构文档 239 处（已移除），生成器还硬编码了模块标签与配色；另有 3D 图谱两个文件（已移除）与 README / readme.txt / 本文件。代码改动半天能完，文档与验证还要一天。
6. **失败怎么暴露决定验收方式**。`Thumbnail_Manager` / `Image_Processor` / `Thumbnail_Optimizer_Module` 在 `Plugin::build_modules()` 的 always 分支，错则整站 500；`Image_Optimizer_Module` / `Media_Library_Module` / `S3_Storage_Module` 仅后台加载；`Backup` 走每日清理 cron 与恢复服务；`S3_CLI` 只在 WP_CLI 由 `src/Plugin.php:104` 加载，可能潜伏一天。所以「后台 4 个模块逐页签 + 触发一次 cron + 跑一次 WP-CLI + 前台开一个页面」是必须的。

**已知边界**：迁移不修任何现存缺陷——`includes/` 是活代码，1.28.x 仍在改 `S3_Storage_Module` / `S3_Doge_Cloud` / `Thumbnail_Optimizer_Module`；`.agents/worktrees/` 下还有 6 个副本，搬迁必须避开在途分支，否则冲突会落在 rename 上。

**维护动作**：短期守卫是「`includes/` 下不新增文件、不新增类」（CI 或 pre-commit 检查），新代码一律 `src/`；若决定执行方案 A，做法与验收按本条目第 2–6 点办，并同步更新 `01-架构与装配.md` §1、`00-索引.md` 铁律 1、`AGENTS.md` 骨架与 `bin/build-plugin-zip.sh`。


## 删除与结算：闸门按能力判定，结算收敛为一个结算点（2026-11-19，P1 已实施）

**背景**：插件在 `pre_delete_attachment`（`src/UserFiles/Media/Media_Hooks.php:557`）与 `rest_pre_dispatch`（同文件 `:668`）两处否决 WordPress 的删除，但放行条件写死成「文件来源是 `source=media`」，于是「是不是管理员」根本没参与判断：管理员删不掉前台用户上传的附件，而作者删自己的图能否通过取决于来源而不是角色。另一方面，两套结算（`finalize_deleted_attachment()` 与 `Executor::complete_purge()`）靠进程内 `$direct_deletes` 标记避免双扣，任何第三条删除路径都会让台账停在 `active`：文件没了、容量不退、没有审计。

**决策**：

1. **闸门保留，判据换掉**：放行条件从「`source=media`」改为「台账 `active` + 操作者有 `sufm_admin_delete_files` + `delete_post`」。管理员（当前唯一持有该能力的角色）可直接删任何附件，其余角色一律拒绝并引导「提交删除申请」。
2. 容量结算收敛为一个互斥点：`Files::settle_purged()`（`src/UserFiles/Repositories/Files.php:731`，`lifecycle <> 'purged'` → `purged`，`affected === 1` 为胜者）决定谁是唯一扣减者，`Quota::adjust_used()` 只对胜者调用。`Deletion::settle()` 是公开入口；`Executor::complete_purge()` 因为已经在自己开启的事务与申请单行锁里，**不**调 `settle()`（会嵌套事务、把单据状态与容量的原子性拆散），而是复用同一个互斥函数与同一条扣减规则。
3. 插件自己的删除入口收敛为一个内核 `Deletion::delete()`（审核队列、同步中心、后台按钮、CLI 全部经它）。
4. 同步中心的「删除远端」升级为「有附件就整链删」，只有解析不到附件的孤儿对象才保留仅删远端。

**理由**：① 产品规则是「管理员权限最大，其余人只能申请」，这条规则按操作者能力表达才准确，按文件来源表达必然过拦或漏拦；② 「谁能删」是产品策略，「删了怎么记账」是数据完整性，两者要分层——闸门只做准入，记账只在结算点；③ 进程内标记无法覆盖脚本、CLI 与其他插件的删除，行级条件更新才是跨进程互斥，且不需要新增表。

**代价**：插件成为删除的必经通道——作者/编辑（核心层本来能删自己的附件）、第三方插件、不带 `--user` 的 `wp post delete` 都会被拦；每新增一条删除路径都要记得带对身份或走内核。配套：管理员的后台直删入口已由 P1 满足（媒体库直删，判据即第 1 条），带理由与通知的「违规下架」动作放在 P2；CLI 文档写明 `--user`、非管理员提示指向申请流程仍待补。

**落点与验收**：`docs/开发规则/09-删除与结算.md`。**实施状态**：P1 已落地于 1.28.5-beta-1（本地提交 0e82e39）；P2 已落地于 1.28.5-beta-3 并在生产 www.example.com 实测通过；P3/P4 见该文档 §7。单测 `tests/DeletionSettlementTest.php`、`tests/CloudStateTest.php`。

## 删除入口不新建页面：媒体库增强（2026-11-19，已实现 P2）

**背景**：删除分期里原本有一期「后台附件管理页」（列表 + 批量删 + 下架）。提出后发现它与 WordPress 媒体库重复：媒体库已经挂着插件自己的四列（文件来源 / 所有者 / 虚拟目录 / 容量）、三个筛选（所有者 / 来源 / 删除申请）与一个批量动作（提交删除申请），再建列表页等于把分页、搜索、缩略图、权限、批量动作重写一遍，还要跟着 WP 与子比主题升级维护。

**决策**：不新建附件管理页。P2 只给媒体库补三样：①「云端状态」列（只读，数据源 `{prefix}sio_sync_index` 与 `{prefix}sio_s3_deletes`，口径沿用 07 与同步中心）；② 批量动作「违规下架（删除本地与云端）」，仅 `sufm_admin_delete_files` 可见，弹窗必填理由，走 WordPress 内核删除 + P1 结算 + `{prefix}sufm_events` 审计 + 作者通知；③ 可选的「处置记录」筛选（复用 `action=delete` 事件，不建页）。

**理由**：① 管理员缺的是「有理由、有审计、有通知」的处置手续，不是第二个列表；② 删除本身已经由官方内核 + P1 观察者负责，多一个入口只会多一条要维护的删除路径；③ 媒体库的列与筛选是既有扩展点，增量最小、回归面最大程度可控。

**实现补充（1.28.5-beta-3）**：① 列表表格的批量表单是 GET 提交，下架的 `reason` / `note` 必须从 `$_REQUEST` 读，只读 `$_POST` 会整批判成「未选理由」；② 通知 payload 必须带 `reason`，否则 `Notifier::body()` 的 `moderation` 分支拼不出「原因：…」；③ 远端对象真正删除后要删同步索引行（`sakura_imgopt_s3_object_deleted` → `Attachment_Indexer::forget_remote()`），否则同步中心会长期把已删对象显示成「仅云端」；④ 下架结果不能用 `admin_notices`（媒体库页面上它会被固定文件夹栏盖住，DOM 有字但看不见），改由 `sufmFolders.notice` 交给 `assets/media-folders.js` 弹 15 秒 toast 并清掉 URL 参数（1.28.5-beta-4）。

**已知边界**：媒体库的批量删除是目前唯一不需要理由的直删通道，它与 P2 的下架在审计里必须靠 `reason` 区分（`operator` vs `moderation`），界面文案也要区分，否则事后分不清「清理」与「处置」。CDN 刷新不在本期（缺多吉云刷新 API 密钥）。
## 上传目标文件夹跟随左侧目录树（2026-11-19，已修复）

**背景**：媒体库的上传器另有一个「上传目标文件夹」下拉（`assets/media-folders.js` 的 `uploadFolder`），它只在自身 `change` 事件里更新，从不理会左侧目录树的当前选中项。于是管理员在左侧点开「分类图」、再到上方虚线框拖文件时，下拉仍写着「我的文件（根目录）」，文件落进根目录——用户看到的目录与文件实际去向不一致。

**决策**：把两个控件做成**双向同步**，而不是让它们各自为政。
- 树 → 下拉：`syncUploadTarget()` 在页面初始化、`go()`（树节点点击）与 `popstate` 之后执行，把 `uploadFolder` 同步成 `folderId()`，并刷新已经挂载的下拉（媒体弹窗与内联上传器各一处）。
- 下拉 → 树：`navigateUploadTarget()` 在任一下拉的 `change` 里执行，把目录树导航到所选文件夹（`go( { sufm_owner: data.userId, sufm_folder: id } )`，选根目录时带 `sufm_folder_mode=all`），否则「我在看 A、却把文件传去 B」时两处界面会长期互相矛盾。
- **只在浏览自己名下的目录树时同步**：服务端 `assign_uploaded()` 只接受 `get_current_user_id() === post_author` 时的 `sufm_folder`（防伪造、防串号），所以浏览别人的树时下拉回到根目录，而从下拉选自己的文件夹会把树切回自己的 owner。

**理由**：① 「我在看哪个目录」与「文件要传到哪里」默认应是同一个答案，需要例外时用户仍可改下拉（`change` 后以下拉为准，直到下一次点击树）；② 服务端的授权边界不变，前端只是把默认值对齐到它本来就会接受的那个值；③ 不新增请求、不改上传协议，`sufm_folder` 一直随 multipart 发送。

**已知边界**：连续上传会一直用当前下拉值（不会每次上传后弹回树的选择）；在没有目录树的页面（如块编辑器的媒体弹窗、`media-new.php`）只有「下拉」这一侧存在，`navigateUploadTarget()` 直接返回。

## 前台文件列表：内置文件类型图标 + 显示名去扩展名（2026-11-19，已实现 1.28.5-beta-10）

**背景**：用户中心「文件管理」的列表里，有的文件名带 `.webp`、有的不带（上传行存 `display_name` 保留扩展名，媒体库收养的行用附件标题、本来就没有扩展名）；非图片文件只有一个「类型缩写」色块，PDF 与压缩包在视觉上几乎一样。用户要求：文件名统一不带扩展名（列表已有专门的位置展示类型），并给非图片文件配一套「细致、易区分」的 SVG 图标。

**决策**：① 展示层统一去掉扩展名，物理文件名与下载名一律不动（下载仍用 uploads 里的真实文件名）；只去掉**白名单内**的扩展名，避免把「扫描全能王 2026-11-18 18.58」这类标题的 `.58` 当成后缀切掉。② 图标随插件内置：从 vscode-icons（MIT）取 23 个子集放进 `assets/file-icons/`，逐个文件而不是内联 sprite——每张 SVG 自带 gradient/filter 的 id，合并进同一文档会互相借色。③ 图标判定按「扩展名 → 探测到的 mime → mime 前缀族」三级回退：文件名不可靠（上面的 `.58` 其实是 PDF），mime 才是 WordPress 从字节里看出来的事实。

**理由**：① 扩展名与图标展示的是同一条信息，重复一遍只会把名称挤窄；② 内置图标不依赖 CDN，离线与内网也一致，且统一视觉风格；③ mime 兜底解决「扩展名不认识但类型明确」的全部情形（PDF、Office、压缩包、音视频），不需要为怪异文件名堆特例。

**落点与验收**：缩略图尺寸（`.sufm .sufm-cell-thumb` 28×32）必须写在全局作用域——移动端列表把缩略图直接放在 `.sufm-row` 下，只写在 `@media (min-width:1200px)` 里会让手机上的图片按原始尺寸铺满整行（1.28.5-beta-11 修）。`src/UserFiles/Frontend/Tab.php` 的 `script_data()['fileIcons']`（带 `Assets::version()` 缓存串）；`assets/userfiles.js` 的 `extOf/displayName/iconKey/fileIconHtml/fileMark`；`assets/userfiles.css` 的 `.sufm-fileicon` 四档尺寸；`assets/file-icons/LICENSE`；单测 `tests/FileIconsTest.php`（23 个文件、SVG 结构、许可、清单一致性）。生产实测：PC 列表/网格、390 列表/网格四档，PDF 图标与图片缩略图各自正确，移动端无横向溢出，重命名弹窗预填与提示语同步更新。

**编辑器文件面板是同一套逻辑的第二份实现**：前台文章/帖子编辑页（`/newposts`、`/posts-edit/`）用的是 `assets/editor-picker-manager.js` + `assets/editor-picker.css`，它们从用户中心那一对文件派生而来，**没有共享模块**。因此 `displayName / extOf / iconKey / fileIconHtml / fileMark / ICON_BY_EXT / ICON_BY_MIME` 与 `#sufm-picker .sufm-fileicon` 的尺寸规则在两边各存一份（1.28.5-beta-12 已同步：面板列表 28×32、面板网格 44×50、大预览 44×54）；改其中一侧必须同步另一侧，否则两个入口会开始漂移。

**已知边界**：白名单外的扩展名（如 `.58`、`.bak`）照旧显示原样；没有对应 mime 也没有族前缀的未知二进制仍回落文字色块；图标只覆盖 23 类，新增类型要同时改 `Tab::file_icons()` 名单与 `FileIconsTest` 的一致性断言。

## 后台 UI V2：同步中心补上「樱前线」弧线（2026-11-20，1.28.5-beta-19）

**背景**：V2 试点落地后，设计稿里最能说明「三方是否一致」的元素——一条从左到右、带三个节点的弧线——一直没有进真实页面。票根给的是数字，弧线给的是关系：读者扫一眼就知道本地、云端、索引停在同一点。

**决策**：把视觉稿的弧线原样搬进 `src/Admin/UI/Frontline.php`（900×150 视图框、三个锚点 86/452/818、青→紫→樱→金渐变、虚线、两片静止花瓣），但**数字写在弧线下面的图例里**，不写进 SVG：真实站点的数值可能是 `12,345`，SVG 文本以固定锚点居中，第一站会直接被左边界裁掉。桌面端图例按锚点百分比绝对定位（9.6% / 50.2% / 90.9%），窄屏隐藏弧线、图例改成竖排三站 + 渐变连接线（设计稿的 `.stations` 写法）。

**理由**：① 关系用图形、数值用文本，两者各自得到最合适的载体；② 花瓣保持静止——这一页「会动的只有一个」（汽水进度条），再加飘落就会抢注意力；③ 三站不足时整条不渲染（`Frontline::render()` 里 `count($stations) !== 3` 直接 return），半条弧线会撒谎。

**边界**：这条 rail 只出现在「S3 同步中心」，没有做成通用页面头的一部分——别的页面没有「三方一致」这个语义。新增单测 `tests/FrontlineTest.php`（4 例）：三站渲染、缺站不渲染、内容转义、色调回落。

## 后台 UI V2：确认框按视觉稿重做（2026-11-20，1.28.5-beta-29）

**背景**：`SakuraAdmin.ui.confirm()` 的确认框还是 V1 的浅描边小卡（440px、8px 圆角、纯白底、危险按钮是 `--g-bad` 实色），与已经换过皮的同步中心放在一起像两个产品。开发者要求「美化弹窗样式，复用设计稿的样式」。

**决策**：把视觉稿 `docs/设计稿/s3-sync-center-sakura.html` 的 `.modal / .modal__card` 直接搬进共享组件层：`dialog` 宽 540px、26px 圆角、右下樱雾背景、很低的大投影；遮罩用原生 `::backdrop` + `rgba(74,43,58,.38)` + `blur(6px)`；标题 20px/800；后果清单改成淡粉便签（虚线分隔 + 粉方块项目符）；按钮右对齐、间距 10px；`.btn--danger` 换成视觉稿的 `140deg #ff7fa8 → #d8285c`。同一套观感也给了 `.sakura-modal`（PHP 侧提示框）：26px 圆角、樱雾、20px/800 标题、右对齐按钮。

**理由**：① 确认框是删除这类不可逆操作的最后一屏，它和页面不是一个风格时，人会怀疑自己点错了地方；② 用原生 `<dialog>` + `::backdrop` 而不是自绘遮罩，键盘陷阱与遮罩点击由浏览器负责，不引入新脚本；③ 危险按钮用渐变而不是纯色，是为了和淡粉主按钮同族——纯 `--g-bad` 在这一版的浅色环境里显得像另一套调色板。

**已知边界**：`.sakura-modal__actions` 默认改成右对齐，靠 `:has(> :first-child:not(.btn))` 保住「左边有复选框、右边是按钮」的老提示框；390 下卡片宽 356px、按钮并排不换行，清单里的「— 249.38 KB」会折行（条目是纯文本，不拆结构）。

## 后台 UI V2 试点：先在「S3 同步中心」落地（2026-11-19，1.28.5-beta-14）

**背景**：设计稿（`docs/设计稿/s3-sync-center-sakura.html`）与真实页面并排看，差距主要在两点：一是系统设置的「页面背景 / 自定义页面背景色 / 卡片背景色」会把分层樱雾和和纸卡片覆盖成一块平涂色；二是按钮与眉标仍是 V1 的深樱实底与灰色小字，和设计稿的粉调不一致。

**决策**：① 移除上述三个背景项（`Appearance::DEFAULTS` 与 `sanitize()` 一并删掉这两个键，旧站点保存过的值会被丢弃，不会再覆盖令牌），只保留页面宽度、边框粗细、圆角、阴影四个开关；② 画布改成「右上樱雾 + 左上冷光 + 底部暖粉」三层径向 + 近白基色，和设计稿的层次一致；③ 主按钮改成左→右的樱粉渐变，两个色标都压在白字 4.5:1 以上（#d23a66 = 4.67、#b02a4f = 6.36）；④ 试点页的卡片眉标改用强调色；⑤ **布局不动**——hero、状态卡、票根条、页签的位置仍是插件现有的信息架构，设计稿里的樱前线弧线属于版式改动，暂不引入。

**范围**：样式只落在 `assets/ui/{tokens,base,components}.css`，页签胶囊、票根条、汽水进度条都用 `[data-sakura-page="storage-sync"]` 限定；其他页面只继承新令牌（颜色、圆角、阴影），版式保持 V1。

**验收**：1440/390 无横向溢出；`wp plugin list` 1.28.5-beta-14；系统设置「布局设置」只剩 6 个字段（左右/上下间隔、页面宽度、边框粗细、圆角大小、边框阴影）。

**补充（2026-11-20，1.28.5-beta-15）**：删掉画布上的「花瓣微尘」层（`.sakura-admin::before` 的 7 个椭圆斑点与 `--sakura-dust` 令牌）。它在真实 1440 屏幕上被读成脏点/污渍，与设计稿的纯色渐变画布相悖；背景现在只有三层径向 + 一条线性渐变。

## 同步中心存储桶状态卡：改成实时延迟胶囊（2026-11-20，1.28.5-beta-16）

**背景**：设计稿右上角是一个「● example · 多吉云连接正常」的胶囊，插件现在是一张三行状态卡。用户要求把这张卡做成设计稿的样式，并让圆点真正有意义：进入页面先测一次「服务器 → 当前存储桶」的往返延迟，<200ms 绿「优秀」、200–500ms 黄「缓慢」、>500ms 红「卡顿」，停留期间定时复测。

**决策**：① 探测用 `Storage_Adapter::probe_latency()`：一次带签名的 `list_objects( '', 1 )`（max-keys=1）。选 LIST 而不是 HEAD 某个猜测的键，是因为空桶时 HEAD 会返回 404，用 404 当「健康」需要额外区分；LIST 是每次部署都已有的读权限，且一次请求就能覆盖 DNS、TLS、签名、桶策略整条链。② 走 `admin-ajax` 的 `sakura_s3_latency`（nonce `sakura_s3_sync_action`、`manage_options`、要求对象存储已启用且已配置），返回 `{ms, at}`。③ 轮询间隔 **30 秒**：一次 LIST 是轻量请求，30 秒在「够快发现抖动」与「不给桶和服务器添无谓流量」之间取中；标签页隐藏时停止，回到前台立刻补测一次。④ 前端只写「词 + 数值 + 圆点颜色」，阈值写死在 `storage-sync.js` 的 `stateFor()`，与本文档的表格一致；颜色取最近 3 次采样的中位数，避免单次抖动。⑤ 计时前先发一次不计时的 LIST 做预热：首次调用还要付短效凭据（多吉云 STS）的交换时间，冷缓存时能到数秒，把它算进「桶延迟」会让圆点无端变红。

**边界**：延迟是「这台服务器 → 桶」的往返，不代表访客到 CDN 的速度；CDN 命中率与边缘节点延迟是另一条链路，不能拿这个数字解释前台慢。探测固定做两次 LIST：第一次用来把短效凭据缓存与连接预热好（不计时），第二次才计时，否则冷缓存那一次的 2–5 秒会被误判成「桶卡顿」。

## 任务中心按设计稿复刻：气泡改成真实元素、柱子改成叠放的粗圆角柱（2026-11-20，1.28.5-beta-23）

**背景**：汽水进度条上一版用「平铺径向渐变 + `background-position` 平移」画气泡，用户反馈「不够连贯，会有明显的停顿感」。原因是图案宽度与动画位移不整除，循环点必然出现一次跳变，而所有气泡又在同一时刻归零——看起来就像整条液体卡了一下。

**决策**：① 气泡改成**真实 DOM 元素**：`.progress__fizz i` 22 颗（液面里上升）、`.progress__pop i` 7 颗（升出液面后破掉），由 `assets/ui/js/pages/storage-sync.js` 在 `admin.ready` 时注入，每颗的 left / 尺寸 / 时长 / 延迟都随机，**延迟取负值**，页面一打开它们就处在各自的相位，永远不会同时归零。② 近 7 天柱状图从「两根 8px 细柱并排」改成设计稿的「一叠粗圆角柱」：宽 100%、`max-width:26px`、`border-radius:7px`、列内 `flex-direction:column`、`gap:3px`，正常柱在下、失败柱叠上，颜色分别是 `--g-petal-1 → --g-petal-3` 与 `#ffd3a8 → #ff9f68`。③ 按钮加「悬浮抬起 1px + 投影加深」（`transition: transform .16s`），按下归位，禁用态与 `prefers-reduced-motion` 下不位移。

**理由**：① 连贯性来自「不同相位」，不是更快的动画——加快只会让停顿更频繁；② 设计稿的柱子是「一根柱子分成正常/失败两段」，细柱并排会读成两天的数据；③ 1px 抬升足够表达「被指尖碰到」，再大就会和同一行相邻按钮错位。

**边界**：主按钮的渐变**没有照抄**视觉稿那支 `#ff9dbf → #e75a8b`——它配白字只有 3.1:1，达不到 AA；实际用的是同一色相的 4.5:1 下限版本（`#d23a66 → #c7335b → #b02a4f`），把「亮」留在渐变的左端与悬浮态，把可读性留在文字上。气泡数量上限仍是 44 颗（22 + 7 + 泡沫），再多会让 24px 高的条体看起来像雪。

**验收**：`wp plugin list` 1.28.5-beta-23；生产页 `#tasks` 卡片 1440 实测 —— 气泡 22 + 7 颗、left/时长/延迟各不相同；柱子宽 26px、圆角 7px、`flex-direction:column`；主按钮 hover 计算值 `matrix(1,0,0,1,0,-1)`；`scrollWidth=1440`。

**补充（2026-11-20，1.28.5-beta-24/25）：改用视觉稿的淡粉。** 开发者反馈「按钮、柱状图、百分比条的气泡，粉色颜色太深了」。于是三处一起换成视觉稿的原色：主按钮 `140deg #ffa7c6 → #f2739f 48% → #e75a8b`（悬浮再浅一档）、柱子 `#ffb4d0 → #e75a8b`、汽水条 `#ff9ec6 → #ff5f95 52% → #ef3f79`，`--g-fill`（所有百分比条的通用填充）一并改淡。**代价**：白字压在 `#e75a8b` 上只有 ~3.4:1，13px 常规字不满足 AA（此前那版 `#d23a66 → #b02a4f` 是 4.67/6.36）。这是明确的可读性取舍，不是疏忽——若要回到 AA，最小改法是把按钮最右色标压到 `#c94370`（≈4.7），其余保持不变；这条退路已写进 `03-后台UI.md` 的按钮规范里。

## 后台 UI V2：所有提示框统一成同一副面孔（2026-11-20，1.28.5-beta-36 / beta-37）

**背景**：插件里有两套提示框——JS 的 `ui.confirm()`（原生 `<dialog>`，已按视觉稿做过）与 PHP 的 `UI::modal()`（`.sakura-modal`，V1 的「色块图标 + 居中标题 + 无遮罩」）。开发者看到同一页两种样子，要求「插件的所有弹窗提示统一改为文件核对的删除弹窗」。

**决策**：两套都收敛到同一个骨架——左上小鲸鱼、标题与正文左对齐、清单行带纸片图标与右对齐体积、结论走粉底说明条、按钮右对齐；遮罩统一成 `rgba(74,43,58,.38)` + `blur(6px)`。`tone` 参数保留（十几处调用点不动）但不再影响外观，V1 的五种色块图标与 `Modal::tone()` 一并删除；`ui.confirm()` 默认就带小鲸鱼，传 `mascot:false` 可退回纯文字。

**理由**：① 同一个动作在不同页面长得不一样，会让人怀疑是不是两个功能；② 遮罩是「先停一下再回答」的一部分，PHP 弹窗原先无遮罩可点背后，在「要删什么」这种场合是错的；③ 吉祥物只做一件事——把「这是插件的提示」和 wp-admin 自己的提示区分开；④ 两套实现共享同一只鲸鱼的 path，改一处就必须改另一处（已在注释里写死这条）。

**落点**：`assets/ui/js/ui.js`（`mascotSvg()`、`fileGlyph()`、`confirm()` 的 `note`/`items`/`mascot`）、`src/Admin/UI/Modal.php`（`head`/`copy` 结构 + `mascot()` + `close_icon()`）、`assets/ui/components.css`（`.sakura-modal__head/__mascot/__copy`、`.dialog__*`、遮罩）。

**前台两个面板也补了同一只鲸鱼（1.28.5-beta-39）**：用户中心「文件空间」的 `assets/userfiles.js` 与编辑器面板的 `assets/editor-picker-manager.js` 各有一份 `ensureMascot()`，在第一次打开 `#sufm-modal` / `#sufm-picker` 的 `<dialog>` 时把 38px 的小鲸鱼插进 `.sufm-dialog-head`（CSS：`.sufm-dialog-mascot { flex:none }` + 标题 `flex:1`）。只插一次、复用节点；两个面板的卡片与按钮仍是各自的 CSS（前台是用户界面，不需要和后台像素对齐），统一的只是「这是插件的弹窗」这个记号。

**已知边界**：`.sakura-modal` 仍是无障碍上的「浮层」而非原生 `<dialog>`（键盘陷阱靠 ui.js），若以后要 Esc/Tab 循环交给浏览器，应把它换成 `<dialog>` 而不是继续加 JS。

## 弹窗动效与遮罩：从「贴上」改成「长出来」（2026-11-20，1.28.5-beta-41）

**背景**：开发者看过别家产品后反馈「弹窗动画好古老……都没有说弹窗有遮罩，突然出现和消失」。原实现是 `dialog::backdrop` 用 `rgba(74,43,58,.38) + blur(6px)` 的灰色玻璃，卡片无进场动画、关闭是 `dialog.close()` 一帧消失。

**决策**：① 遮罩降到 `rgba(74,43,58,.14) + blur(3px) saturate(1.02)`——它只回答「这里不是正文」，不再把整页压黑；② 进场 `240ms cubic-bezier(.16,1,.3,1)`、`translateY(8px) scale(.96) → 0/1`，出场 `140ms cubic-bezier(.4,0,1,1)`、`translateY(-4px) scale(.985)`，快出慢进是因为「确认」这个动作已经结束，多留 100ms 只是拖沓；③ 关闭统一走 `closeDialog()`：加 `.is-closing` → 听 `animationend` → `dialog.close()`，并留 220ms 定时器兜底（后台标签页不派发 `animationend`，否则浮层关不掉）。

**理由**：动效的意义是解释「从哪里来、到哪里去」，`scale(.96) → 1` 说明卡片是从页面里长出来的，`translateY` 说明重心在上方；而 0.38 的灰罩会把注意力从卡片上撕开，薄雾保留上下文又不抢戏。整个改动只动 CSS 关键帧与一个 JS 辅助函数，没有引入动画库。

**边界**：`prefers-reduced-motion: reduce` 下三条动画全部 `animation: none`，`closeDialog()` 直接 `dialog.close()`；`.sakura-modal`（PHP 提示框）与原生 `<dialog>` 共用同一组曲线，但前者由 JS 管键盘陷阱，仍是独立实现。

## 子比增强模块与 Zibll 授权缓存迁移（2026-11-21，1.28.7-beta-1）

**背景**：开发者决定把 `zibll-site-enhance`（下称 zse）的功能逐步迁进樱花工具箱——zse 借用子比的 CSF 框架，扩展成本高。迁移第一步是新建「子比增强」模块，第一个迁过来的功能是 zse 性能优化里的「启用 Zibll 授权缓存」。

**决策**：新模块 id `zibll`、slug `sakura-tools-zibll`、能力 `manage_options`，目前只有一个页签 `performance`（页面 id `zibll-performance`），页签 gate 用 `License::is_zibll_theme()`，非子比主题显示 403 说明而不是空白页。设置落在 `sakura_imgopt_zibll` 数组（只有一个键 `license_cache`），缓存落在 `sakura_imgopt_zibll_license_cache`（`autoload=false`），每日复验 cron 是 `sakura_imgopt_zibll_revalidate`。真实验证只发生在三处：后台保存时、后台手动复验时、每日 cron；请求旁路仅在缓存有效且当前请求是 GET/HEAD 的只读页面请求时 `remove_action( 'init', 'zib_init_add_action' )`（1.28.7-beta-7 起含 wp-admin 页面请求，见下一条）。

**理由**：子比 8.8+ 的 Z5 加密层把授权校验挂进每个前台请求（`init:10` 的 `zib_init_add_action → ZibAut::is_aut()`），实测单次 33–47 ms，且其中大段 `eval` 无法被 OPcache 缓存。缓存的是「主题自己已经判定通过」这个结论而不是伪造授权：命中缓存只是不再重复跑同一个校验，校验结果仍然来自主题。缓存写在自己的 option 而不是读 zse 的 `zse_zibll_perf_cache`——两个插件会并存一段时间，读别人的 option 会让「停用谁」变成隐患。

**边界**：缓存有效要同时满足四件事——主题版本、`untrailingslashit(home_url('/'))`、`hash('sha256', zibll_code.'|'.post_zat_end_time)`（用 `hash_equals` 比）、以及 `post_zat_next` 到期。**不监听 `post_zat_next` 的更新**：主题自己会频繁刷新到期时间，跟着清缓存等于永远冷；只有主题切换、站点地址、`zibll_code`、`post_zat_end_time` 变化才清。验证必须看返回值（`(bool) ZibAut::is_aut()`，返回 false 就是拒绝，绝不写成功缓存）；主题在输出后 `exit` 时由 shutdown 钩子写一条错误提示、缓存不写入。旧 mu-plugin（`/wp-content/mu-plugins/zibll-performance.php`）的冲突检测曾要求先改名才能启用，2026-11-21 开发者确认该 mu-plugin 方案已弃用、不再开发，检测与页面上的展示一并移除。主题版本不在 `9.1 / 9.2` 范围内时，需要在同一次保存里勾选确认才允许启用。

**验收**：`wp option get sakura_imgopt_zibll` 只有 `license_cache`；启用后 `wp option get sakura_imgopt_zibll_license_cache` 含 `ok/theme_version/home_url/auth_fingerprint/expires_at/created_at/created_by/source`；只读页面请求里 `has_action('init','zib_init_add_action')` 为 `false`；`wp-json`、`xmlrpc.php`、`wp-login.php`、`wp-cron.php`、admin-ajax、带 POST 的请求里仍为 `10`（wp-admin 页面请求自 beta-7 起也跳过，见下一条）；保存失败时页面弹「设置未保存」并附主题/授权返回的原因，开关自动回落到关闭。

## 授权缓存覆盖后台页面请求（2026-11-21，1.28.7-beta-7）

**背景**：上线后开发者看 Query Monitor 时间线，发现后台每个页面的 `init` 仍要 56 ms 左右（前台命中缓存后是 17 ms）——后台请求一直在跑主题的 `zib_init_add_action → ZibAut::is_aut()`。原迁移照搬 zse，只放行前台只读请求（`is_admin()` 直接判 false）。

**决策**：把 `is_admin()` 从排除条件里拿掉，只保留「CLI / REST / XML-RPC / cron / admin-ajax / 请求体非空（POST、上传）/ wp-login、wp-cron、wp-json、xmlrpc 路径」这些硬边界；类从 `Frontend_Guard` 改名为 `Request_Guard`（它的职责本来就不止前台）。代价不变：真实验证仍然只发生在保存、手动复验、每日 cron 三处，只是后台页面视图也开始复用同一个缓存结论。

**理由**：① 后台实测 56.4 / 57.1 / 57.4 ms，移除主题回调后 14.0–17.8 ms，收益约 40 ms/次，和前台同一量级；② 后台对这些页面并不额外消费校验的「副作用」——在 `zibll_options` 的「主题&授权」页实测仍显示「恭喜您! 已完成授权 / 授权域名 example.com / 授权有效期 永久授权」，说明该页自己取授权状态，不依赖 init 回调写下的结果；③ 写操作、AJAX、REST 仍然完整校验，主题设置保存、撤销授权这些路径不受影响；④ 缓存本来就会在主题版本、站点地址、`zibll_code`、`post_zat_end_time` 变化时清空，并用每日 cron 兜底。

**边界**：`wp-admin` 的 POST（`options.php`、`admin-post.php`）与 admin-ajax 都不跳过，`wp-login.php` / `wp-cron.php` / `wp-json` / `xmlrpc.php` 也不跳过。后台页面在缓存无效或开关关闭时行为与从前完全一致。验证方式：后台页面 QM 的 `init` 从 ~56 ms 降到 ~15 ms，且 `zibll_options` 授权页仍显示已完成授权。

**验收**：启用且缓存有效时，`/wp-admin/edit.php`、`/wp-admin/admin.php?page=zibll_options` 都命中缓存（`init` ≈15 ms、`has_action('init','zib_init_add_action')` 为 false），而 `POST /wp-admin/options.php` 仍为 10；主题授权页状态不变；关闭开关后后台恢复到每次真实验证。

## 授权缓存的缓存时长可配置（2026-11-21，1.28.7-beta-9）

**背景**：开发者要求在「Zibll 授权缓存」卡片里能自己定缓存多久，单位按小时 / 天 / 周 / 月 / 年，以及「永久」。

**决策**：开关下面加一行「缓存时长 + 单位」，存进同一个 `sakura_imgopt_zibll` option（`duration`、`unit`，默认 `1 / 永久`，即迁移时的行为）。缓存数组多一个 `cache_until`：`created_at + lifetime`，`0` 表示不设时间上限。`License_Cache::is_valid()` 在原有的主题版本、站点地址、授权指纹、授权到期之外，再加一道 `cache_until`。复验从固定 `daily` 改成**单次事件**：下一个时点优先对齐「当前缓存到期时刻」；没有缓存时排 `now + 有效期`（永久时仍是每日）；每次复验成功或失败后自排下一次。

**理由**：把「多久信一次这个结论」交回操作者，同时保持安全方向不变——缓存到期只是先回到主题自己的校验，不会伪造授权。用单次事件而不是注册一堆动态的 `cron_schedules` 间隔，是因为间隔跟着设置变，注册表里会越堆越多，还得在停用时逐个清；单次事件只有一个钩子，停用/卸载沿用现有的 `wp_clear_scheduled_hook` 即可。改时长时用 `retune()` 改写 `cache_until` 而不是丢掉结论，只有把时长缩到比缓存年龄还短才会当场重新验证一次（此时确实等于换了一个更严的约束）。

**边界**：① 有效期只约束「缓存被信任多久」，不改变授权到期（`post_zat_next`）这个硬条件；② 有效期跨过复验间隔的那一小段时间里，页面请求会先回落主题校验，等 cron 跑完再恢复——这是有意的，宁可慢一点也不放大过期结论；③ WP-Cron 靠访问触发，选「年」只保证不会提前失效，不保证准点复验；④ 「永久」不是不发复验，而是每日复验一次、缓存本身不按时间过期。

**验收**：把时长改成 `6 小时` 并保存，状态卡「缓存有效期」显示 `6 小时` 与具体到期时间，`wp cron event list` 里该钩子下次执行约在 6 小时后；改成「永久」后数量框置灰、状态行显示「不设时间上限，仅受授权到期约束」、下次复验回到每日；把时长缩到比缓存年龄还短时，保存会真的重跑一次校验并刷新 `created_at`。

## 设置卡原地保存：保存后不再整页往返（2026-11-23，1.28.8-beta-2）

**背景**：开发者反复反馈「点系统设置的『保存布局设置』，页面先抖一下再出现弹窗」，并认定现在的 JS 弹窗不该这样。此前的五轮修法（`6ab9b64`、`10369e7`、`70a1ec9`、`5df107b`、`15505c4`）都在优化「POST + 302 + 重载之后把滚动恢复回去」，文档里甚至写下「恢复发生在首帧之前」。

**实测**：在本地实验站（demo.example.com，插件与工作树逐字节一致）用 rAF 逐帧采样 + `PerformanceObserver(layout-shift)`：点保存后 first-contentful-paint 在 t≈404 ms，此刻 `scrollY=0`；`readyState` 变 `interactive`（≈449 ms）时仍是 0；到 `complete`（≈473 ms）才变成提交前的 1922。`layout-shift` 为空——不是布局抖动，是**新文档先画了页顶**。页脚脚本最早只能在 `DOMContentLoaded` 执行，所以「首帧前恢复」在该路径上不可能成立，任何修补都只是把跳变推迟几十毫秒。

**决策**：设置卡改走**原地保存**。`Form` 加 `'inplace' => true` → `Card::form_open()` 输出 `data-sakura-inplace="1"` → `ui.js` 的 `initInPlaceSaves()` 在捕获阶段接管 submit，用 `fetch`（`admin.api.post` 新增 `type:'text'`）发同一份 `FormData` 到同一个 `options.php`，服务端、nonce、`Card_Form::guard_options()` 全部不动。拿回整页 HTML 后只抄三样：根节点行内样式 + head 里 `style[id$="-inline-css"]` 的内容（页面宽度、卡片圆角、卡片间隔当场生效）、服务端实际保存的控件值（`sanitize()` 会 clamp，输入 3000 宽回写 1920）、服务端渲染的那份提示弹窗（去掉 `autoshow` 后 `openModal()` 打开）。首个 opt-in 是系统设置的「布局设置」卡。

**理由**：抖动来自「新文档从 0 开始画」，不重载就没有这一帧；而弹窗、焦点、`<main>` 的 180ms 进场都只在导航时才会重来。不做整块 `<main>` 或单卡节点的替换，是因为页面脚本直接绑在节点上（`storage-*`、`files-*`），换节点会让它们变聋；只同步值、样式和弹窗，绑定的东西一个都不动。

**边界**：① 只有「保存结果不影响同页其它卡派生读数」的卡才 opt-in，其它卡（对象存储绑定态、成本估算、重写预览）继续整页提交；② 回退是显式的——fetch 失败、返回的不是本插件页、或重定向到别的 `page=`，就放开按钮让浏览器照常提交，`sessionStorage` 里那份滚动记录此时还在；③ 原地保存成功后必须删掉那份记录，否则下一次加载会被过期偏移拽走；④ `components.css:1616-1622` 的遮罩自 2026-11-20 起存在，本次不动它，只把文档里「不加遮罩」的过时说法改掉；⑤ 顺手修了一个真 bug：`HTMLFormElement` 是 OverrideBuiltIns，卡片表单里 `<input type="hidden" name="action" value="update">` 会把 `form.action` 盖成那个 input，读它拿到的是元素不是 URL（`action.indexOf is not a function`），异常抛在 `preventDefault()` 之前 → 整页提交照旧发生。因此一律读 `getAttribute('action')` / `getAttribute('method')`。

**验收**：实验站注入新脚本后点两次保存：`window.__alive` 哨兵未丢（没有导航）、`__trace` 全程 1922（无一次 0）、`layout-shift` 为空、`admin:saved` 事件触发两次、`.sakura-modal` 始终只有 1 个且 `data-sakura-modal-autoshow` 已被摘掉、根节点 `style` 从 `--g-page-max:1500px;--g-radius-card:22px` 变回空（恢复默认）、输入框回写 1480/18、`sessionStorage.sakuraAdminSaveScroll` 为 null。

## 系统设置改为 React 岛 + REST 保存（2026-11-23，1.28.8-beta-3）

**背景**：开发者决定「换 React 框架和 REST API」，理由是长期看 PHP 整页直出会被淘汰，先拿系统设置做第一个模块（见同日「设置卡原地保存」——抖动本身已经治好，这条讲的是架构）。2026-11-14 曾定过「不引入 Bootstrap / Alpine / Vue」，本次是它的正式翻转，不是悄悄破例。

**决策**：系统设置页拆成三层——① PHP 输出页壳（`UI::page()` 的页头、页签、菜单、翻译、权限照旧）加 `#sakura-system-root` 与 `<script type="application/json" id="sakura-system-bootstrap">`，数据由新增的 `System_Payload::build()` 生成；② 界面由 `assets/ui/src/system/` 的 React 岛渲染（`index.jsx` 挂载、`boot.js` 读引导数据并写 CSS 变量、`components.jsx` 复刻 `card`/`field`/`sakura-modal` 标记、`app.jsx` 持有草稿与保存状态）；③ 保存走 `POST /wp-json/sakura-tools/v1/system/layout`，服务端 `System_Layout_Settings::merge()` 把入参并到现值后 `save()`，响应 `{ layout, notice }`。构建用 `bin/build-ui.mjs`（esbuild，无配置文件依赖），产物 `assets/ui/dist/system.js` 提交进版本库，因为发布包由 `git archive` 只取已跟踪文件。

**理由**：抖动的根因是「保存=导航=重建文档」，不在渲染层，所以 React 本身不解决它——真正换到的是**传输层**：保存只返回受影响的读数和一份提示文案，页面不再重载。REST 的价值是契约（`permission_callback`、参数 schema、返回结构固定、能被 curl 复现），比「解析整页 HTML 挑三样」可测得多。岛屿只接管内容区而不是整页接管，是为了不让菜单、页签、翻译与权限判断跟着重写一遍：那部分没有性能与交互问题，改它只是增加失败面。

**边界**：① **REST 路由不能挂在 `is_admin()` 里装配的模块上**——`/wp-json/` 请求不是 admin 屏幕，那个模块根本不存在，`rest_api_init` 回调也不会注册，症状是保存 404、`/wp-json/` 的 `namespaces` 里没有本插件命名空间。为此单列 `src/Admin/Rest/System_Routes.php`，在 `Plugin::build_modules()` 里无条件加入（`sufm/v1` 之所以一直在，是因为 `\Nboke\UserFiles\Module` 本来就无条件装配）。② 岛屿内弹窗必须 portal 到 `.sakura-admin`：模态选择器带 `.sakura-admin` 前缀，且 `main` 的进场 `transform` 会成为 `fixed` 的包含块。③ 保存成功后按钮因「没有改动」而 `disabled`，关闭弹窗时焦点收不回去，因此回落到卡片标题（`tabIndex="-1"` + `data-sakura-return-target`）。④ 岛屿不导航，但 `ui.js` 仍会在 submit 上写 `sakuraAdminSaveScroll`，保存成功后必须删掉，否则会被之后某次刷新重放。⑤ 首个落地只做系统设置：其余页面（对象存储、文件空间、媒体库）仍是 PHP 渲染 + 整页提交，`form.inplace` 只解决单卡保存，不解决跨卡派生值。

**验收**：`composer test` 878 tests / 3752 assertions（新增 `SystemLayoutTest` 5 例与「岛屿渲染顺序与 `Layout::PAGES` 一致」1 例）、`phpstan` 无错误、`phpcs` 8/8 干净。实验站（1.28.8-beta-3）：1440 与 390 下首屏直接有内容、无横向溢出；保存 `POST /wp-json/sakura-tools/v1/system/layout` 返回 200（173 ms），`window.__alive` 未丢、`navigation` 条目仍为 1、每帧 `scrollY` 恒定、`layout-shift` 为空或仅 0.0002（来源是按钮自身的状态变化）；圆角 22 → 根节点立刻出现 `--g-radius-card: 22px`，改回 18 → 行内样式消失；390 下弹窗卡片 354px 位于 390 视口内（18–372），Esc / 点遮罩 / 按钮均可关闭，关闭后焦点落在卡片标题「布局设置」，`sessionStorage` 已清空；未登录 `GET /wp-json/sakura-tools/v1/system` 返回 401。

## 图像优化 rules 页签迁到整页 React（2026-11-23，1.28.8-beta-15）

**背景**：系统设置整页 React 验收通过后，开发者指定下一个迁移对象是「图像优化」（`admin.php?page=sakura-tools-image`，四个页签 rules / thumb / backup / stats），先做 rules。四条页签的字段、保存契约、前端行为与已知不一致先由子代理整理成规格（`/tmp/image-page-spec.md`），再由主会话写 PHP 与岛屿。

**决策**：① 复用系统设置那套（整页接管 + `Page::head_data()` / `Shell::header_data()` 双渲染 + `Page::render(['island' => true])` 画空壳与页头），共享组件抽到 `assets/ui/src/shared/ui.jsx`（`Badge` / `Topbar` / `Tabs` / `PageHead` / `Stamp` / `StatusCard` / `BusyLabel` / `Card` / `Field` / `Prompt`），系统设置的 `components.jsx` 改为从这里 re-export 并只保留本页专用的 `RuntimeTable` / `ChecksTable` / `ExtensionGrid` / `KpiBoard`。② 服务端拆成四个小类：`Image_Report`（引擎名、尺寸清单与三源合并的扫描行）、`Image_Settings`（按卡划分的 option 归属 + 写库）、`Image_Payload`（页头、四张卡的字段描述符、扫描与重命名区块、文案）、`Rest\Image_Controller` + `Rest\Image_Routes`（`GET /image/rules`、`POST /image/rules/scan`、`POST /image/rules/cards/{card}`）。③ 扫描不再返回拼好的长句、也不要求前端靠 DOM 找行，直接给 `rows` / `scan_summary` / `wp_config` / `warnings`。

**踩到的两个真问题**：
1. **保存 500 + 页面顶部「此站点遇到了致命错误」**：`Image_Settings::notice()` 调用了 `get_settings_errors()`，那是 wp-admin 的函数，REST 请求没有加载 `wp-admin/includes/template.php`。更深一层：模块的 `register_settings()` 挂在 `admin_init`、内部还调用 `add_settings_section()` / `add_settings_field()`，所以 REST 请求上 `register_setting()` **从未执行**——`update_option()` 拿不到任何 `sanitize_callback`，`quality=500`、`batch_size=99` 这种越界值会原样进库。原文档里「`update_option()` 会跑同一个 sanitize」的假设只在 `options.php` 路径上成立。
2. **数字输入越界时「点保存没反应」**：字段带 `min/max`，浏览器约束校验会拦下 submit，`submit` 事件根本不触发（不是 JS bug）。这是浏览器行为，保留即可；服务端 clamp 是给直连 REST 与其它客户端兜底的。

**收敛方式**：不把 `register_settings()` 挪到 `init`（会因 `add_settings_section()` 未定义而致命），改为在 `Image_Settings` 里自带校验替身：`RANGES`（quality 1–100、batch_size 1–20、ajax_delay 0–2000、max_file_size_mb 0–1024、max_image_width/height 0–20000、retention/max_mb ≥ 0）、`ENUMS`（compression_mode / convert_format）、`source_formats` 与 `disabled_sizes` 白名单、重命名规则与固定文本清洗；`notice` 改为比较「提交值 vs 落库值」，被收敛过就给 warn（「有 N 项超出允许范围或格式不符，已按最近的合法值写入」），不再读 `get_settings_errors()`。这些边界由 `tests/Admin/ImageSettingsTest.php` 锁住（6 例：范围、枚举、格式白名单、重命名清洗、卡片归属、notice 两态）。

**顺手修正**：`sakura_imgopt_source_formats` 的注册默认原来是 8 项（含 `svg`），而 `Settings_Repository::DEFAULT_SOURCE_FORMATS` 是 7 项——`get_option()` 用注册默认、仓储显式回落，两边对不上；注册默认改为引用仓储常量。

**验收**：`composer test` 890 tests / 3794 assertions / 6 skipped、`phpstan` 无错误、`phpcs` 8/8、`git diff --check` 干净。实验站（1.28.8-beta-15）：rules 页首屏四卡渲染（thumbs 满宽 + 尺寸表 + 扫描摘要、rename 规则编辑器、compress 两列、bulk 满宽），改质量 88 保存 → 弹窗「设置已保存」、`scrollY` 不动、无导航；直连 REST 传 `{fields:{quality:500, compression_mode:'bogus'}}` → 200，落库 `quality=100` / `compression_mode=compress_only`、notice 变 warn；`disabled_sizes` 传白名单外的名字被丢弃。测试后把实验站的 quality / batch / delay / 模式 / 格式 / 源格式 / 禁用尺寸全部还原。

## 缩略图页签迁到整页 React（2026-11-23，1.28.8-beta-16）

**背景**：图像优化页的 rules 页签已在 beta-15 改成整页 React（见上一条）。剩下 thumb（`admin.php?page=sakura-tools-image&t=thumb`，旧视图 `includes/views/thumb-settings.php`，447 行、8 张卡、由 `Thumbnail_Optimizer_Module` 单独渲染）继续用服务端表单。

**决策**：① 复用 rules 的接线——`Page::render([...'island' => true])` 画空壳与页头、`includes/views/settings-island.php` 输出引导 JSON、`assets/ui/dist/image.js` 一个 bundle 管四个页签（`index.jsx` 按 `.sakura-admin[data-sakura-page^="image-"]` 找挂载点）。② thumb 的渲染入口在另一个模块，`Thumbnail_Optimizer_Module::render_page()` 里 `is_readable( assets/ui/dist/image.js )` 时走岛、否则回落旧视图（与 rules 的兜底一致）。③ 服务端新增 `Thumb_Settings`（按卡保存 + sizes 合并 + 提示）与 `Thumb_Payload`（页头、8 张卡、告警、一次性提示），REST 仍是 `Rest\Image_Controller` 里加 `GET /image/thumb` 与 `POST /image/thumb/cards/{card}`。④ 前端把 rules 从 `app.jsx` 拆成 `rules.jsx`，`app.jsx` 只做外壳（顶栏 + 页签 + 页头 + 区块切换 + 弹窗），新增 `thumb.jsx` 与 `transport.js`。

**踩到的三个真问题**：
1. **整页白屏**：`Card` 用 `const [row, col, span] = card.placement` 解构，而 `Thumb_Payload` 先给的是 `{row:…, col:…, span:…}` 对象 → `object is not iterable`，React 首个渲染就抛错、根节点被清空。payload 一律给三元数组，和 `Image_Payload` 对齐。
2. **尺寸表保存后按钮一直灰**：dirty 判定写成 `!same(rows, card.rows)`，而 `card.rows` 根本不存在（行在 `fields[0].rows` 里），比较永远相等。改成用 `baseline` 状态承接初始行、保存成功后更新基线。
3. **每次保存都报「部分数值按规则调整」**：`notice()` 拿落库后的整行去比保存前的整行，而落库行多了 `format: auto`、`style` 又被搬进 `style_map` → 永远不等。改成只比可编辑的六项（宽 / 高 / 模式 / 位置 / 质量 / 命名样式），且与「本次请求提交的值」比，不是与旧值比。

**保存标记**：`Thumbnail\Settings::sanitize()` 依赖 `_sakura_card` + `_sakura_partial` 判断本次提交拥有哪张卡，缺了会把整表覆盖、把 `enabled` 与没提交的高级开关写成 0。`Thumb_Settings::save()` 在 `sanitize()` 之前补这两个标记与 `schema`，前端只发 `{fields:{…}}`。

**验收**：`composer test` 890 tests / 3794 assertions / 6 skipped（新增 `LayoutTest::test_thumb_payload_matches_the_declared_card_order`）、`phpstan` 无错误、`phpcs` 8/8、`git diff --check` 干净。实验站（1.28.8-beta-16）：8 张卡按 Layout 顺序渲染（switches → cache），1440 / 390 均无横向溢出、无 console 报错；切「生效位置」保存后不导航、`singular` 生效而 `enabled` / `advanced` / `sizes` / `style_map` 全部保持原样；尺寸表把 medium 改 480 / 85 再改回 500 / 82，`format` 始终是 `auto`、命名样式仍在 `style_map`；提示「设置已保存」与「已保存，部分数值按规则调整」两态都对；测试后实验站的 `oss_thumb` 已还原（scopes 只剩 archive、sizes 回到 250/500/800/640 与质量 82）。

## 备份页签迁到整页 React：动作类按钮回传读数，不整页刷新（2026-11-23，1.28.8-beta-17）

**背景**：图像优化的 rules（beta-15）与 thumb（beta-16）已是整页 React；backup（`admin.php?page=sakura-tools-image&t=backup`）还留在 `includes/views/settings-backup.php`（213 行，三张卡：占用概览 / 备份目录访问保护 / 自动清理策略）。

**决策**：
1. 复用同一套接线：`render_backup_page()` 在 `assets/ui/dist/image.js` 可读时 `require views/settings-island.php`（与 rules / thumb 的兜底一致），否则回落旧视图。
2. 服务端新增 `src/Admin/Backup_Payload.php`（页头 + 三张卡：`usage` 的两个 KPI 与两个按钮、`policy` 的探测状态 / Nginx 片段 / 探测按钮、`access` 的表单与三个字段描述符）与 `src/Admin/Backup_Settings.php`（读三个 option、保存时把负数夹到 0、`notice()` 比「提交值 vs 落库值」给 ok / warn）。字段 id 由 payload 给出（`sakura_imgopt_backup_retention_days` 等），前端不再用 `sakura_imgopt_` + `name` 拼，`label[for]` 与 `aria-describedby` 才不会指错。
3. REST：`GET /image/backup`、`POST /image/backup/cards/access`、`POST /image/backup/{refresh|clean|purge|probe}`。前三个动作都返回 `{ usage, message }`，探测返回 `{ probe, usage }`——**读数由服务端回传**，前端只负责把它写回 KPI 与页头状态卡（`app.jsx` 的 `head` 改成 state，`onUsage` 覆写 `status.value/sub`），不 reload 页面。
4. 前端 `assets/ui/src/image/backup.jsx`：`usage` / `policy` 是只读卡（`ReadOnlyBody` 渲染 kpis / message / hint / code），按钮行用整行一个 busy 标记；`access` 是 `PolicyCard`（`draft` / `saved` 两份状态、`BusyLabel`、保存后回写服务端 clamp 过的值）。

**踩到的问题**：
1. **白屏 + 「本网站出现严重错误」**：`Backup_Payload` 把控制器写成 `Sakura\ImageOptimizer\Rest\Image_Controller`（真实位置在 `Admin\Rest` 下），`build()` 直接抛 `Class not found`，页面只剩 die 页；`debug.log` 没有新行。改用 `php /tmp/probe-backup.php`（`wp-load.php` + 直接 `build()`）一次就定位到文件与行号。
2. **探测完 KPI 还是「待检测」**：`probe` 只改了提示文案，卡片的两个 KPI 是 payload 里的静态值。改成 `shownPolicy` 派生对象，按 `probe.state`（`protected` / `exposed`）覆写第二个 KPI 的文字与 tone，与提示同级更新。
3. 一次编辑失误把 `max_mb` / `delete_data` 两个字段描述符复制成两份（两个同 id 输入框），页面照旧渲染但 `label[for]` 只认第一个。清理重复项后恢复正常——这类重复在静态检查里看不出来，只能靠读 payload。

**验收**：`composer test` 891 tests / 3795 assertions / 6 skipped、`phpstan` 无错误、`phpcs` 8/8、`git diff --check` 干净。实验站（1.28.8-beta-17）：三张卡按 Layout placement（`usage` 1/1/8、`policy` 1/9/4、`access` 2/1/8）渲染，控制台 0 error；把保留天数改成 15 保存 → 不导航（`performance` navigation 条目仍 1、`window.__alive` 存活）、逐帧位移扫描 `moves = []`、`scrollY` 643 不变、弹窗「设置已保存 / 清理策略已保存，下一次计划任务会按新规则执行。」、值回写 15；探测按钮返回「已保护：服务器拒绝访问备份目录（HTTP 403…）」，提示转 ok、KPI「目录保护」同步变成「已拦截」；清理按钮返回「已清理 0 个过期备份，释放 0.00 B。」并把页头状态卡与 KPI 一起刷新；390 宽下三张卡各 358px、按钮不越界（右边界 356）、Nginx 片段在 `.code-block` 内横向滚动、`scrollWidth = 390 = innerWidth`。测试后实验站保留天数已还原为 10、容量上限 100、卸载删除关闭。

## 统计页签迁到整页 React：分页与重置走 REST，行数据不再拼 HTML（2026-11-23，1.28.8-beta-18）

**背景**：图像优化的 rules（beta-15）、thumb（beta-16）、backup（beta-17）已整页 React；stats（`admin.php?page=sakura-tools-image&t=stats`）仍是 `includes/views/settings-stats.php`（198 行：6 个 KPI + 一张历史表 + 分页 + 重置），分页靠 `wp_ajax_sakura_imgopt_stats_page` 返回拼好的 `<tr>`，重置走 `admin-post.php` 跳转回来。

**决策**：
1. 新增 `src/Admin/Stats_Payload.php`：`build( int $page = 1, int $per_page = 25 )` 产出 KPI 数组（最后一项带 `progress`）、历史卡（`columns` / `rows` / `pagination` / `wide`）、页头（含「返回图像优化」动作）与字符串；行是结构化的 `{time,name,url,format,engine,source,size,badge:{label,tone,title}}`，不再由 PHP 拼 `<tr>`。
2. 新增两条路由：`GET /image/stats`（`page` / `per_page`，`enum` 25 / 50 / 100）与 `POST /image/stats/reset`（返回 `{payload, notice}`，只清聚合、明细随附件保留）。
3. `render_stats_page()` 加与其它三个页签一致的岛分支（`is_readable( assets/ui/dist/image.js )` → `Stats_Payload` + `views/settings-island.php`），否则回落旧视图。
4. 前端 `assets/ui/src/image/stats.jsx`：`Kpi`（含进度条）、`History`（自己持有 rows / pagination，切每页与翻页都只调 `GET /image/stats`）、重置按钮放在页面底部的 `.page-savebar`，确认后 `POST /reset`，用返回的 `kpis` / `history` / `head` 一次性刷新。

**取舍**：重置不再用 `admin-post.php` 跳转，也不再在 URL 上挂 `?reset=1` 让 PHP 渲染「统计已重置」弹窗——那条路径在整页 React 下会重新加载整页。`handle_reset_stats()` 保留给旧的 `admin-post` 入口做兜底（视图文件也还在），但岛屿不再指向它。

**验收**：`composer test` 892 tests / 3796 assertions / 6 skipped、`phpstan` 无错误、`phpcs` 8/8、`git diff --check` 干净。实验站（1.28.8-beta-18）：1440 下 6 个 KPI（平均压缩率带进度条）、25 行历史、行高 46px、表宽 1168px；切每页 50 → 1 页 33 行、按钮自动禁用；翻到第 2 页 → 8 行、`1 / 2` → `2 / 2`、`performance` navigation 条目仍 1（没有导航）、`scrollY` 不变；点「重置统计」→ 原生 confirm（文案与旧页一致）→ KPI 全归零、页头「已统计 0 / 平均压缩率 0.0%」同步刷新、弹窗「统计已重置」、历史行仍在，关闭后无位移。测试后实验站的 `sakura_imgopt_stats` 已用脚本还原（43 / 19 / 11 / 13 / 6344337 / 1849384）。390 宽：KPI 两列、卡片 358px、表格按 `data-label` 折行、`scrollWidth = 390 = innerWidth`，重置按钮右边界 374 与卡片对齐。

## 图像优化全卡片功能测试：开关值、复选框 id 与批量参数的排版（2026-11-24，1.28.8-beta-26）

**背景**：用户要求按「压缩卡片」的排版规则把「批量优化性能」也收成「数字 + 单位」并列，并要一次覆盖全页卡片的功能测试（用他给的五张真实图片走上传链路）。批量参数先改：`batch_size` / `ajax_delay` 的字段描述符改为 `'width' => 'fit'`、`step` 都为 1、单位分别是「张」「毫秒」，`number` 分支在 `onBlur` 里把小数四舍五入（2.6 → 3），与限值那组同一口径。

**测试方案**（在实验站真实点击 + 真实上传，不靠合成事件）：
1. 基线：237 个附件、`sakura_imgopt_stats` 44 次、备份目录 2 个文件。
2. 配置：`enable_compression=1`、模式 `compress_convert`、目标 `webp`、质量 82、源格式 `jpg/jpeg/png/webp/avif/apng`、备份开启、限值 24 MB / 3840×2160。
3. 上传五张图（1601×2619、1665×2516、1689×2482、1723×2433、2896×1448），逐张走 `media-new.php` 的表单上传。
4. 逐页签验证：rules（扫描、尺寸勾选、重命名）、thumb（八个卡、开关、保存）、backup（清理、读数）、stats（分页、行数据）。

**结果**：
- 五张图全部转成 WebP 并保留原尺寸：431→240 KB、455→217 KB、406→186 KB、368→176 KB、390→267 KB（节省 31%–54%），`stats` 从 44 涨到 49、成功 20→25，备份目录新增五份原图（`2026/11/`）。竖图没有被 2160 的高度上限误杀——`File_Processor::exceeds_resolution_limit()` 允许宽高互换，与文档「竖图同样适用」一致。
- 尺寸表、扫描摘要、重命名规则拼接（补 `-` / `{ext}` 用 `.`）、固定文本 220px、缩略图开关保存、备份清理读数、统计分页与重置都按预期工作；保存全程不导航、卡片几何不动。

**测试中发现并修掉的两个真问题**：
1. **开关显示与实际相反**：`rename_enabled` 在库里是字符串 `"0"`，岛屿用 `checked={ Boolean( value ) }`，`Boolean("0") === true`，于是「上传文件重命名」显示为已启用而功能是关的（上传后文件名不变，`ceshi-1.webp`）。修法两层：`Image_Settings::rules_values()` 对 `FLAG_OPTIONS` 做 `(int)`；前端新增 `isOn( value )`（`true` / `1` / `'1'`），`fields.jsx` 与 `thumb.jsx` 的开关都改用它。修后重命名开关显示为关，开启并保存后上传得到 `20261123-165003-yNTjw-Sakura.webp`。
2. **缩略图页 13 个复选框的 `id` 为空**：`Checkbox` 组件接了 `id` 参数但调用处没传，`label[for=""]` 绑不上——点文字不切换、读屏没有名字。修法：`field.id` 优先，缺省用 `sakura_imgopt_{键}`，多选组再追加 `_{item.key}`；13 个开关全部有了可解析的 `label[for]`。

**教训**：选项表里所有布尔项都是字符串，`Boolean()` 转出来永远是 `true`；岛屿里任何「读选项 → 绑控件」的地方都要经过 `isOn()`（或服务端 `(int)`），别指望 `tracker` 帮你分辨。另外「保存后没生效」的故事里，至少这次是读值错了，不是写值错了——功能测试要先核对「界面显示的状态」与「数据库里的值」，不能只看保存按钮的反应。

**验收**：`composer test` 895 tests / 3807 assertions / 6 skipped、`phpstan` 无错误、`phpcs` 8/8、`git diff --check` 干净。实验站 1.28.8-beta-26：批量卡两个输入 93×38 与 109×38 同 `top`（713）并列、单位「张」「毫秒」、2.6 失焦变 3、保存回写 2 / 300 且其它卡不变；改名验证、缩略图 scopes 保存与还原、备份清理、统计分页均通过；测试后已把重命名（关闭、`{date}-{time}-{rand}`、固定文本空）、缩略图 scopes（仅 archive）恢复原状。

## 岛屿页不再重播进场动画：6px 的升起只属于 PHP 直出页（2026-11-24，1.28.8-beta-27）

**背景**：用户报「切页签时 React 页会闪烁，页面往下抖动再归位，PC 与移动端都有」，并问这是框架问题还是 CSS 问题。逐帧测量（`requestAnimationFrame` 里读 `<main>` 的 `getBoundingClientRect().top`）：岛屿页在 1440 下得到 13 个不同的值（`240.23 → 245.98 → 243.77 → … → 239.98`），PHP 直出页（对象存储）只有一次单调的 `245.98 → 239.98`；`animationstart` 监听显示岛屿页有**两个不同元素**在跑 `sakura-main-in`——PHP 首帧的 `<main class="sakura-admin__main">` 与 React 挂载后新建的 `<main>`。

根因不是框架：`assets/ui/base.css` 的 `.sakura-admin__main { animation: sakura-main-in 180ms var(--g-ease) backwards }`（`@keyframes` 从 `opacity: 0; transform: translateY(6px)` 到 `opacity: 1; transform: none`）在岛屿页被播放两次——首帧一次、挂载替换元素又一次，读者看到内容升到一半又从头升。浏览器侧的两个排除项：wp-admin 下 `html` / `body` 的 `overflow-y` 都是 `visible`、`innerWidth === clientWidth`（1440 与 390 都成立），所以不是滚动条出现/消失造成的位移；`Emulation` 降到 4× CPU 后现象不变，也不是丢帧。

**决策**：
1. `Page::render()` 的 `island` 分支在根节点上打 `data-sakura-island="1"`，`base.css` 用 `.sakura-admin[data-sakura-island] > .sakura-admin__main { animation: none }` 关掉这一页的入场动画。PHP 直出页不受影响，仍保留一次 6px 升起（有意为之：那是服务端渲染唯一的「到来」提示）。
2. 只关位移、不关「到来」的感觉：`.sakura-admin[data-sakura-island] .page-body { animation: sakura-body-in 140ms var(--g-ease) both }`，keyframes 只动 `opacity`。文档里写死**这里不许出现 `transform`**，否则等于把刚去掉的位移加回来。
3. 首帧标记只在页头有按钮行时出现：`Page::head()` 改为 `self::actions( $head['actions'], empty( $head['actions'] ) ? '' : $slot )`。此前没有动作按钮的页（缩略图、备份）会为标记单开一行，挂载后整行消失，390 下 `body` 的 top 从 710.5 跳到 653.9（39px 上跳）。
4. 失败提示补落点：`assets/ui/src/image/index.jsx` 在没有 `.sakura-boot` 的页上，把「页面数据加载失败，请刷新重试。」写进 `.page-body`（用 `role="alert"`）。

**验收**：`composer test` 896 tests / 3810 assertions / 6 skipped、`phpstan` 无错误、`phpcs` 退出码 0、`git diff --check` 干净。实验站 1.28.8-beta-27：
- 390×844 延迟加载对比：`thumb` 的 `head` / `body` / `main` 各只有一个值（295.4 / 653.9 / 316.5），修复前是 334.3 → 295.4、692.8 → 653.9；`backup`、`rules`、`stats` 同样单值。
- 整页 90 帧采样：岛屿页 `distinctMainTops` 只有 `[null, 240.2]`、`animNames` 只有 `[null, 'none']`；PHP 直出页仍是 6 个运动帧、共 6px。4× CPU 降速下岛屿页 `motionFrames: 0`。
- 真实点击页签（`t=rules` → `t=thumb`，1440 与 390）：`motionFrames: 0`、`scrollY` 恒 0、Layout Shift 全 0。
- `.page-body` 淡入：1440 下 opacity 序列 `0 → 0.46 → 0.75 → 0.88 → 0.94 → 0.97 → 1`（6 帧、140ms），`main` 的 top 全程不变。

**测量上的教训**：上一轮我在同一个标签页里用 `evaluate` 注入过 `.sakura-admin[data-sakura-island] > .sakura-admin__main { animation: sakura-main-in … }` 做对照实验，随后读到「挂载后仍是 `sakura-main-in`」是那条内联样式造成的假象；同理控制台的 `window.__anims.push is not a function` 来自更早注入的探针。一次会话里注入的 CSS / JS 会持续污染同一标签页的读数，关键结论前要么新开标签页，要么先清掉注入物。

## 顶栏与页签交回 PHP，页签切换只换内容（2026-11-24，1.28.8-beta-29）

**背景**：1.28.8-beta-11 起，系统设置与图像优化改由「整页 React」渲染，连顶栏（品牌、模块胶囊）、页签条、页头一起交给岛屿。用户在 beta-28 验收后指出：切换页签时这三块区域会闪一下，而它们本该固定不动。

**根因**：这三块在模块内每一页都完全一样。PHP 打印一次、React 挂载后整块替换，浏览器就要把同一份标记重绘一遍——像素位置没变，但在切换的那一瞬间看得出「重新画过」。上一轮的骨架屏把这段空窗填得更满，反而让这次重绘更显眼。

**决策**：
1. `Page::render()` 的 `island` 分支改为先 `Shell::header( $module, $tab, $chrome )` 输出**真实**顶栏与页签，再输出 `<main class="sakura-admin__main">`、页头与骨架。React 挂载点从 `.sakura-admin` 下移到 `.sakura-admin > .sakura-admin__main`，只画页头与卡片；顶栏与页签从此没有任何 React 节点（实测 `Object.keys(topbar).filter(k => k.startsWith('__react'))` 为空）。
2. 随之撤回 beta-13 的「空壳顶栏 / 空壳页签条」：它们只为「岛屿自己画导航」那套架构服务。`data-sakura-island` 保留，但只用于骨架容器样式；`.sakura-admin[data-sakura-island] > .sakura-admin__main { animation: none }` 删除——`<main>` 不再被整体替换，`sakura-main-in` 与 PHP 直出页一样只播一次。
3. 页签之间切换走客户端：岛屿在 `document` 上拦 `.sakura-tabs a` / `.sakura-mods a`（只接本模块的链接，组合键与中键放行），读取目标页签的载荷（`GET /wp-json/sakura-tools/v1/image/{tab}`），替换页头与 `.page-body`、`pushState`、把 `is-active` 与 `aria-current` 挪到被点的页签、`scrollTo(0, 0)`。首个历史条目用 `replaceState` 补种载荷，后退/前进是重渲染；任何失败回落到 `location.href = url` 的真实导航。
4. 只用同一份载荷换内容，不复用旧页签的 React 状态：各页组件带 `key={payload.tab}`，切换即重挂载（表单草稿不该跨页签残留）。

**验收**（实验站 1.28.8-beta-29）：
- 1440：连点「统计 → 缩略图 → 后退」，`performance` 的 navigation 条目恒为 1；`.sakura-topbar`、`.sakura-tabs`、`.sakura-admin__main` 三次都是同一个节点；`main.top` 恒为 240；页头依次是「优化统计 / 缩略图优化 / 优化统计」，卡片 1 / 8 / 1。
- 390：`scrollWidth = 390 = innerWidth`，从「优化规则」切到「备份还原」同样零导航、`scrollY` 归 0、卡片 4 → 3。
- 保存链路不受影响：图像优化「压缩」卡把质量改成 91 保存，弹窗「设置已保存」、导航条目仍 1；随后改回 82 并关闭弹窗。
- 系统设置页：五个模块胶囊与页签仍由 PHP 渲染，`main` 上是 React 根，5 张卡 + 4 个 KPI，无控制台错误。
- `composer test` 897 tests / 3816 assertions / 6 skipped、`phpstan` 无错误、`phpcs` 退出码 0、`git diff --check` 干净。

**代价**：页头仍有两个实现（`Page::head()` 与岛屿的 `PageHead`），`tests/Admin/PageHeadTest.php` 的 `test_island_first_paint_draws_the_head_and_the_boot_marker` 锁住首帧结构（真实顶栏与页签、页头、按钮行里的标记、`page-body--boot`，且不得出现 `--boot` 空壳）。跨模块跳转（图像优化 → 对象存储）仍是真实导航：那些页是不同 bundle，也确实是不同页面。

## React 版本跟随 WordPress 自带的那一份（2026-11-24，1.28.8-beta-30）

**背景**：后台两个页面（系统设置、图像优化四页签）已经改成 React 岛屿，`package.json` 当时写的是 `react@^19.0.0` / `react-dom@^19.0.0`，实际装到 19.3.1。开发者提出「插件使用的版本尽量与 WordPress 官方的 React 对齐」——担心的是「插件吃最新版、写最新写法，而站点跑的是另一套」。

**核对**：WordPress 7.1.4 的 `wp-includes/js/dist/vendor/react.js` 里 `ReactVersion = '18.3.1'`，`react-dom.js` 同；同目录另有 `react-jsx-runtime-19.js`（19 的 JSX 运行时已预置，说明核心正在向 19 过渡，但默认那份仍是 18.3.1）。

**决策**：

1. `package.json` 两个版本号改成**写死** `18.3.1`（不带 `^`），与核心一致；升级时机由核心决定，不由插件决定。
2. 19 专属 API（`useActionState` / `useOptimistic` / ref 当普通 prop / `<Ctx value>` / ref 回调清理）在 18.3.1 上**一律不用**，等核心换版本再按 `docs/开发规则/12-React代码规范.md` §1.1 的流程跟进。
3. 所以保存路径继续手写 `saving` + `try/catch`；`startTransition` 只包同步切换，不包 async。
4. 版本对齐写进规则文档与 `AGENTS.md` 的入口行，避免下一个人再装 19。

**代价与收益**：失去 19 的 Actions 写法（挂起/错误态还得自己写）；换来的是同页只有一种 React 语义，以及**包体显著变小**——`image.js` 253,935 → 180,083 字节、`system.js` 237,162 → 157,181 字节（19 的产物本身更大，而这一层用不到它的新 API）。

**验收**：`node bin/build-ui.mjs` 后产物内 `O.version="18.3.1"`；实验站 1.28.8-beta-30 上系统设置与图像优化四页签全部正常渲染、控制台 0 error；页签切换 `performance` 导航条目仍为 1；系统设置保存圆角边框 1→2 → 弹窗「设置已保存」、关闭图标/吉祥物/知道了齐全、`scrollY` 不变、无导航，再改回 1 复原；`composer test` 897 / 3816 / 6 skipped、`phpstan` 无错误、`phpcs` 退出码 0、`git diff --check` 干净。

## React 版本改回最新 19，并把「通用技巧」逐条对照写进规范（2026-11-24，1.28.8-beta-31）

**背景**：同一天早些时候按「与 WordPress 官方的 React 对齐」降到 18.3.1（上一条）。开发者随后改主意：「算了，还是以 react 最新版本为基准吧」；同时问「文档关于代码编写技巧是否太少，我发的那个链接写了十几条技巧方法，是我们用不上还是什么？」

**关键事实（决定追最新的依据）**：插件把 React 打进自己的 bundle（`bin/build-ui.mjs` 用 esbuild `bundle` + `format: iife` + `globalName: 'SakuraUI'`），**不读 `window.React`**，所以与 wp-admin 自带的 18.3.1 不是同一份代码、不会互相覆盖。先前担心的「同页两个副本」风险在 IIFE 自包含下不成立；真正需要注意的只有一条——两棵 React 树不能互相渲染对方的元素，而 wp-admin 不会碰我们的 DOM。

**决策**：

1. `package.json` 回到 `"react": "^19.0.0"` / `"react-dom": "^19.0.0"`（实际解析 19.3.1）；`node bin/build-ui.mjs` 重出 `image.js` 260,084 B / `system.js` 237,162 B。
2. 19 的能力不再禁用：§1 表格改成「旧 React → React 19」，`useActionState` / `useOptimistic` / `ref` 当 prop / `<Ctx value>` / ref 回调清理都可用。但**「可用」不等于「要用」**：现有四个页签保持手写 `saving`，按页签逐个迁移（§5），不批量重写。
3. 规范文档新增**附录 A**：把开发者给的那篇文章逐条对照本仓库。核出两个事实——文章正文实际只有 13 条编号技巧（渲染 7 + 加载 4 + 内存 2，标题的「15」把案例重复项与工具清单也算进去了），示例基于 `react-router` / `antd` / `react-window`，与本项目栈无关。结论：5 条已在做、3 条等具体场景再做（`useMemo` / `useReducer` / 预取）、5 条不适用（`memo`、context、虚拟列表、路由懒加载、组件懒加载）。A.2 后来换成**有原文出处的对照**（从 `reactjs/react.dev` 的 Markdown 源读到的四段引文，含「coarse interactions：替换一整页/一整块时通常不需要 memoization」——正好命中我们的交互形状），A.3 把官方那五条「让 memo 不必要」的原则逐条对我们代码（其中「状态尽量留在局部」我们没做到：`app.jsx` 持整页 draft，但实测规模内无可感知延迟，因此记为例外而非整改项）。
4. 开发者给的那篇文章正文是客户端渲染的 SPA，先两次抓取都只拿到 CSS 壳；后来开发者直接提供了本地保存的完整 HTML（177 KB），已读全文并按它的原编号逐条对照，不再依赖二手转述。

**代价**：包体比 18.3.1 版大 74 KB / 80 KB（`image.js` 180,083 → 260,084、`system.js` 157,181 → 237,162）。对后台页面（每页只加载其中一个 bundle，gzip 后约 70 KB）可接受。

**验收**：产物内 `O.version="19.3.1"`；实验站 1.28.8-beta-31 上系统设置与图像优化四页签正常渲染、控制台 0 error；页签切换 `performance` 导航条目仍为 1；保存仍不导航、弹窗齐全；`composer test` / `phpstan` / `lint:strict` / `git diff --check` 全绿。
## 窄屏尺寸表拆成逐条记录，而不是横向滚动（2026-11-24，1.28.8-beta-37）

**背景**：开发者发来 378px 截图：「禁止 WordPress 裁剪」卡片在窄宽下只露出前 5 列，第 6 列「来源」完全看不见，`medium_large` 还在词中折行。

**实测根因**：React 版 `SizeTable`（`assets/ui/src/image/fields.jsx`）把 `table.sakura-imgopt-size-table` 直接放在卡片里，`image.css` 的 `min-width: 660px`（窄屏 600px）让它固定 600px 宽；卡片 `section.card.card--wide` 是 `overflow-x: clip`，可见右边界只有 358px——「来源」整列表头宽 196.5px，直接落在裁剪区外。旧的 PHP 版（`src/Image_Optimizer_Module.php:584`）外面套了 `.sakura-imgopt-size-scroll`，React 重写时漏掉了这层容器。页面本身没有横溢（`documentElement.scrollWidth` 等于 `clientWidth`），问题只出在卡片内部裁剪。

**决策**：

1. JSX 把表格套进库存的 `<div className="table-scroll">`（与 `thumb.jsx` / `stats.jsx` / `system/components.jsx` 同一惯例）：783–1100px 这种「卡片比表格窄一点」的区间靠容器内部横滚，不再被卡片裁掉。
2. ≤782px（`03-后台UI.md` §7 的移动端断点）不横滚，改成逐条记录：`thead` 视觉隐藏，每行 `display: grid` 排成三行——「名称 + 生成状态」/「宽×高 + 裁剪方式」/「来源」，来源列用 `data-label` + `::before` 补出「来源：」前缀。与 `system.css` 的 `table--records` 同思路：卡片里的内容表在窄屏读作记录列表，而不是让人左右拖动。
3. 列语义只加类名（`col-name` / `col-dims` / `col-status` / `col-crop` / `col-sources`）与一个 `data-label`，表单 `name`、option 键、`data-size`、`aria-label` 一个不动（守住 `03-后台UI.md` §10.1）。

**代价**：`image.css` 多一段本页专用的窄屏网格规则；同一张表在三档宽度下有三种呈现（记录 / 横滚 / 表格），以后加列要三处都看。

**验收**：实验站 1.28.8-beta-37 上 320 / 390 / 768 / 800 / 850 / 900 / 1024 / 1440 八档实测 `documentElement.scrollWidth === clientWidth`，「来源」列右边界始终落在卡片内（320 下 282 ≤ 304）；`medium_large`、`2560px 缩放版` 在 390 与 768 下都是单行；390 下点复选框 `true → false → true` 可正常切换；console 0 error、页面无 Deprecated / Warning；`composer test` 897 / 3816 / 6 skipped、`phpstan` 无错误、`lint:strict` 与 `lint:compat` 0 error / 0 warning、`git diff --check` 干净。

## 状态卡用徽章说出状态，而不只给副行上色（2026-11-24，1.28.8-beta-40）

**背景**：开发者指出缩略图优化页右上角健康卡（缩略图引擎 / bf.example.com / 命名样式）的状态只靠「命名样式」这一行的字色区分——绿色是启用、灰色是停用，色弱用户与快速扫视都读不出来。

**决策**：

1. `status` 数组加可选的 `badge`（`text` + `tone`）：`Page::status()` 有徽章时输出 `.status-card__top` 一行（label 在左、徽章在右），没有徽章时保持原来的 label 单行。徽章色走 `--g-*-bg` / `--g-*-line` / `--g-*` 同族令牌，11px/700 胶囊。
2. React 的 `StatusCard`（`assets/ui/src/shared/ui.jsx`）用同名同结构；PHP 与 React 是同一套标记的两份实现，改一处必须改另一处。
3. 有徽章时 `.status-card__sub` 回到中性色——颜色只表达语气，词本身表达状态。其余 16 处状态卡没有徽章，外观一字不变。
4. `tone` 与 `badge.tone` 分开：`tone` 继续给卡片既有配色与告警语义用，`badge.tone` 决定徽章颜色。缩略图页三态：已停用（neutral）/ 已启用（ok）/ 未生效（warn），「未生效」的判据与 `alerts()` 完全一致（`enabled && engine === 'url' && effective_mode() === 'none'`）——开着地址改写却解析不出方式时给绿等于说它工作正常，违反 03 篇「不要用绿色表示等待配置」。
5. 页头状态卡是 `status` 的一次性副本，必须过 `Page::status_data()` 的白名单。第一版徽章就是因为漏了这一步：`boot.page.status` 里有 `badge`，`boot.head.status` 里没有，React 读后者，页面上什么都没有。规则已写进 03 篇 §5 与 12 篇 §3。
6. `Thumb_Payload::status()` 的返回类型从 `array<string,string>` 放宽到 `array<string,mixed>`（`badge` 是一项嵌套数组），否则 PHPStan level 5 直接报 `return.type`。

**代价**：状态卡多一层（top / 徽章）标记，PHP 与 React 两处都要维护；`.status-card__sub` 的 tone 配色在带徽章的卡上让位给中性色。

**验收**：实验站 1.28.8-beta-40 上 1440 与 390 实测——徽章「已启用」`status-card__badge--ok`（47×20.5、右边缘 1394 落在卡片 1410 内、底 `rgb(233,247,239)`、字 `rgb(47,107,74)`），点开关保存后立刻变「已停用」`--neutral`（无刷新），再点回去恢复「已启用」；`documentElement.scrollWidth === clientWidth`（1440 / 390 都对），徽章不越出卡片；系统设置、图片优化、对象存储、备份还原、统计、文件空间六处状态卡仍无徽章、副行仍按 tone 上色、高度仍是 84.5–84.6px；页面无 Deprecated / Warning；`composer test` 903 / 3831 / 6 skipped、`phpstan` 无错误、`lint:strict` 与 `lint:compat` 0 error / 0 warning、`git diff --check` 干净。

## 对象存储页迁到 React 岛，服务端决策抽成三个服务（2026-11-24，1.28.8-beta-41）

**背景**：「S3 存储」页是对象存储模块的第一个页签，五张卡（已保存的配置 / 添加存储配置 / 上传行为 / 上传吞吐 / 监控与告警）。它原来是 PHP 直出 + 两套脚本（admin-post 表单 + admin-ajax），与已经迁完的「系统设置」「图像优化」在交互上差一截：保存整页刷新、提示靠 ?saved=1 回读、切桶提醒是刷新后才出现的弹窗。

**决策**：

1. **整页迁成一个岛**，与 image / system 同一套骨架：PHP 打面包屑、模块页签、子页签与页头首帧，React 只替换 main 里的 head 与五张卡。少了 dist/storage.js 时 render() 直接回落旧 PHP 表单，不打印一个脚本必然 404 的空壳。
2. **五张卡全部走 REST，但决策搬进服务类，不搬进控制器**。新增 `S3\Profile_Actions`（toggle / delete）、`S3\Probe_Runner`（表单探针 / 配置探针 / 多吉云空间）、`S3\Save_Refused`（保存被拒的异常），`Settings_Saver::save()` 拆成 `apply( array $input, string $card )` + 一层薄壳。旧的 admin-post / admin-ajax 处理器改为调用同一批服务，于是三条传输（表单、AJAX、REST）不会各写一遍 R2 风险确认、R11 冻结、R18 封存、R19 桶身份这些守卫。
3. **删除仍是破坏性单动作，但改走 REST + 弹窗**；确认文案、需要手打名字的守卫（高风险解绑时）全部由 `S3_Storage_Page::delete_confirm()` 继续生成，前端只负责显示与回传。
4. **服务端算出来的东西保存后必须回传**：每次写接口的响应都带重算过的 status / alerts / 受影响的 section，前端合并进 head.status 与 payload，不靠整页刷新。这是 F20 定的规矩在对象存储页的延续。
5. **两张卡的文件所有权按「一卡一文件」切开**：上传吞吐与监控告警各带自己的 Payload/Card 类与控制器，`Storage_Routes` 按类名探测注册，缺一个文件只少一条路由。省得五张卡挤在一个 900 行的 Controller 里。
6. **卡片宽度与位置仍由 `Layout::PAGES['s3']` 决定**，payload 把 `Layout::card()` 的结果直接带下去；React 只把 placement 转成 CSS 变量，不在前端另写一套栅格。

**代价**：

- 页头状态卡与五张卡各有一份 PHP/React 双实现，改样式或新字段必须两边同时改（`Page::status_data()` 白名单是已知的坑，F21 踩过）。
- 旧的 `assets/ui/js/pages/storage-connection.js` 仍会被 Page_Assets 入队（与 image 页同样的现状），岛挂载后它找不到节点，等于空跑一次；彻底停用要等旧页签全部迁完再统一收口。
- 五张卡的数据在同一份 payload 里，页面首屏比旧页多约 40KB JSON；换来的是保存、切换、删除都不再整页刷新。

**验收**（2026-11-24，demo.example.com，1.28.8-beta-41）：1440 下五张卡按 Layout 排成四行（profiles / connection 整行，behaviour 与 upload-metrics 各半行，monitoring 整行），reset 后 docW = clientW = 1440；390 下五卡单列、右边界 374 < 390、无横溢；切桶关闭再开启时状态卡徽章「已启用 → 已停用 → 已启用」与 tone 同步变化；行为卡并发数 1→2→1 保存均 200 且落库值回写；新建一份配置出现在列表里、删除弹窗文案与确认按钮正常、删除后列表回到一份；探针、多吉云、监控三张卡的控制台 0 error / 0 warning，debug.log 无新增。

## 「输入框 + 按钮」行收进一个字段列，按钮停在列边界（2026-11-24，1.28.8-beta-42）

**背景**：开发者截图指出「添加存储配置」卡切到多吉云时两行布局不合理——「服务商 + 测试连接」「存储空间名称 + 获取 SDK 参数」。

**根因**（实测，1440）：
1. React 把 `field__grow` 加在外层 span 上，CSS 的 `select.field__grow { max-width: 360px }` 与 `.field__row .field__grow { flex: 1 1 220px }` 都匹配不到控件本身，服务商下拉被撑到 1075px、铺满整行；旧 PHP 页（`src/S3/S3_Storage_Page.php` 的 select / input）是把类加在控件上的。
2. 多吉云按钮把整句提示 `strings.dogePick` 当 BusyLabel 的忙碌文案，BusyLabel 的 grid 叠层按最长文案定宽，按钮被撑到 499×38；同时它用的是 `.btn--small`（30px），比旁边 38px 的输入框矮 8px。

**决策**：
1. `field__grow` 加回控件本身（`<select className="field__grow">` / `<input className="field__grow">`），让既有 CSS 生效。
2. 忙碌文案换成短句 `strings.dogeBusy`（获取中…），提示整句只留给多空间弹窗标题。
3. 同一行的按钮统一抬到 `--g-ctl-h`（38px），与输入框同圆角——这条已写进 03 篇 §10.2。
4. **两行收进一个字段列**：`.s3-provider-row.is-empty .field__row` 与 `.field__row--column` 在 `min-width:1101px` 下设 `max-width: calc((100% - 26px) / 2)`。不收的话按钮被推到卡片最右边（1170px 行的末端），上下两列字段的左缘完全对不上。
5. 上限**只对没有并列 chips 的行**生效：有已保存配置时，拾取行自己的单元格已经是半行（572px），再按 50% 收一次会压到 273px 并把按钮挤到下一行——第一版就是这样，实测发现后改成 `.s3-provider-row.is-empty` 才正确。

**代价**：多吉云（无已保存配置）时服务商行右半边留白，与「配置名称」等占一格的字段一致；这是有意的，不为了填满而把输入框拉长。

**验收**（2026-11-24，demo.example.com，1.28.8-beta-42）：1440 / 1912 下两行都是 572px（1912 下 712px）宽、按钮右缘等于同列字段（region）右缘（1440 是 787、1912 是 1023），间距 10px、控件全部 38px 高；bitiful（带 chips）与 dogecloud（is-empty）两种状态一致；390 下两行换行成「控件整行 + 按钮整行」、竖向间距 10px，docW = clientW = 390 / 1440 / 1912，两行都没有游离文本节点，console 0 error / 0 warning，debug.log 无新增。
## 上传行为卡的锁与并发说明（2026-11-24，1.28.8-beta-44）

**背景**：开发者截图指出「上传行为」卡两处问题——冻结行的锁形图标不见了，只剩一个空格子；「云端传输并发数」下方的说明只占一半宽度，下拉却横跨整行。

**根因**（实测）：
1. 锁是迁 React 岛时丢的：旧 PHP 页 `src/S3/S3_Storage_Page.php` 在 `.check__lock` 里输出 `UI::lock_icon()`（`src/Admin/UI.php` 的那段 svg path），React 的 `assets/ui/src/storage/behaviour.jsx` 只写了一个空的 `<span className="check__lock" />`，CSS 给它的 22×22 底色块就成了一个无意义的方格。
2. 说明「只占一半」不是说明自己的宽度问题：上传行为卡在 `Layout::PAGES['s3']` 里是半宽（`array( 3, 1, 6 )`），卡内 `.field-list` 只剩一列 322px，而并发字段没有 `field--full`，所以说明和下拉都只吃半个卡片内容宽；下拉还被 `.field--select` 拉成 100%（322px），选项文字只有几个字却占一整行。

**决策**：
1. 共享件 `assets/ui/src/shared/ui.jsx` 新增 `LockIcon`（与 `UI::lock_icon()` 同一段 svg path、同一个 `viewBox`），冻结行改用它；`title` 走 payload 的 `strings.lockTitle`，与 PHP 那句「已随绑定锁定，不能在这里切换。」一致。
2. 图标只能有一个来源：页面里不手画第二个锁，也不留空 span。规则写进 12 篇 §2。
3. 并发字段加 `field--full`（说明吃满卡片内容宽）与 `field--w-fit`（下拉按内容收，min-width 168px）——两个类都加在 `.field` 包裹层上，说明的宽度跟着字段占几格走，不单独给 `field__hint` 设宽度。规则写进 03 篇 §10.2。
4. `fallbackNote`（不支持并行时的橙色告警）从 `.field-list` 里移到字段网格外层、`card__savebar` 之前：卡变宽或字段网格变两列时，它仍然占整行而不是被并进半列。

**代价**：并发下拉在桌面只有 168px，右侧留白较大；这是有意的——「按内容宽度」优先于「填满列」。卡内说明的宽度从此由字段占几格决定，页面 CSS 不能单独调说明的宽度。

**验收**（2026-11-24，demo.example.com，1.28.8-beta-44）：1440 下 `.check__lock` 22×22 含 1 个 13×13 的 svg、title 为「已随绑定锁定，不能在这里切换。」、fill 取 `--g-muted`，两个 `.check__state` 仍是「已关闭」；并发字段 550px（= `.field-list` 整行）、说明 550×41、下拉 168×38；390 下说明 322 宽、右缘 356 落在卡片 374 内，下拉 168×38，docW = clientW = 390。并发数 1→2 保存后弹窗「已保存」并回写 2，再改回 1 保存回写 1、保存按钮重新 disabled；console 0 error / 0 warning，debug.log 无新增。
## `includes/` 搬迁：方案 A 已对两个类执行（2026-11-26，1.29.0-beta-10）

**背景**：上一条「不搬迁」的结论是 2026-11-18 的评估，当时把搬迁当成纯收益工程；此后图片优化的四个页签全部改为 REST + 岛渲染，`Image_Optimizer_Module` 从 1,588 行瘦到 113 行、`Thumbnail_Optimizer_Module` 从 354 行瘦到 333 行，两页的 classic 分支与 Dead Settings API 已删。开发者决定：剩下的技术债与搬迁一起还。

**执行**（方案 A：同 FQCN、只换文件路径）：

- `includes/class-image-optimizer-module.php` → `src/Image_Optimizer_Module.php`
- `includes/class-thumbnail-optimizer-module.php` → `src/Thumbnail_Optimizer_Module.php`
- 4 处 `__DIR__ . '/views/settings-island.php'` 改为 `SAKURA_TOOLS_INC . 'views/settings-island.php'`（文件不在 includes/ 后相对路径失效）
- `tests/bootstrap.php` 与 `tests/ThumbnailSwitchNoticeTest.php` 的 require 路径同步；autoloader 的旧类清单删掉这两行
- `phpstan.neon` 同时扫描 `includes` 与 `src`，无需改

**验证**：928 tests / 3,952 assertions 全绿、phpstan `[OK]`、phpcs / PHPCompatibility 0 错；实验站四个图像页签 + 批量优化回归通过。

**第二批**（1.29.0-beta-12，同样按方案 A）：`Stats` → `src/Stats.php`、`Backup` → `src/Backup.php`、`File_System` → `src/File_System.php`、`Animation_Detector` → `src/Animation_Detector.php`。这四个类没有 `__DIR__` 相对路径、不注册任何钩子，只被仓储/管线通过 FQCN 调用，改动面只有 4 行测试 require、autoloader 清单与两处注释。

**第三批**（1.29.0-beta-13）：`Thumbnail_Manager` → `src/Thumbnail_Manager.php`、`Image_Processor` → `src/Image_Processor.php`、`GD_Handler` → `src/GD_Handler.php`、`Imagick_Handler` → `src/Imagick_Handler.php`。这四个是图片优化菜单的执行者：`Thumbnail_Manager` 挂 `intermediate_image_sizes` / `wp_generate_attachment_metadata` 实现「尺寸裁剪」，`Image_Processor` 挂 `wp_handle_upload*` / `wp_handle_sideload*` / `delete_attachment` 实现重命名、压缩与附件删除，GD/Imagick 是转换后端。搬完用「上传 → 转 WebP → 生成子尺寸 → 备份还原」跑了一遍回归。

**第四批**（1.29.0-beta-14）：`Media_Library_Module` → `src/Media_Library_Module.php`（1,029 行，媒体库批量优化/还原的入口与进度页）。只有一处 `__DIR__ . '/views/media-progress.php'`，改成 `SAKURA_TOOLS_INC`。回归：批量优化队列、进度页、单附件还原、媒体库列表与网格。

**未做**：其余 3 个旧类仍在 `includes/`（`S3_Storage_Module`、`S3_Doge_Cloud`、`S3_CLI`）。它们都在上传/删除/S3 主链路上，或依赖 CLI 入口，搬家前要先跑一轮上传与前台回归。

## `includes/` 搬迁：beta-15 按骨架二次归位（2026-11-26）

**问题**：beta-10~14 的搬迁只做「同 FQCN、只换路径」（方案 A），11 个类因此全部落在 `src/` 根目录，与 `01-架构与装配.md` §2 的骨架（根目录只放 5 个生命周期类）不符，并出现 `src/Stats.php` 与 `src/Stats/`、`src/Backup.php` 与 `src/Backup/` 两处同名并列。

**根因**：autoloader 是 `Sakura\ImageOptimizer\{rel}` → `src/{rel}.php`，物理路径与命名空间一一对应；方案 A 不改命名空间，就只能放根目录。

**做法**（1.29.0-beta-15，纯改名不动逻辑）：

| 旧位置 | 归位后 | 命名空间 |
|---|---|---|
| `src/Stats.php` | `src/Stats/Stats.php` | `…\Stats` |
| `src/Backup.php` | `src/Backup/Backup.php` | `…\Backup` |
| `src/File_System.php` | `src/Filesystem/File_System.php` | `…\Filesystem` |
| `src/Animation_Detector.php` | `src/Image/Animation_Detector.php` | `…\Image` |
| `src/Image_Processor.php` | `src/Image/Image_Processor.php` | `…\Image` |
| `src/GD_Handler.php` `src/Imagick_Handler.php` | `src/Image/Handlers/…` | `…\Image\Handlers` |
| `src/Thumbnail_Manager.php` | `src/Thumbnail/Thumbnail_Manager.php` | `…\Thumbnail` |
| 三个 `*_Module.php` | `src/Modules/…` | `…\Modules` |

连带修改：约 30 处 `use`/FQCN、`tests/bootstrap.php` 与 3 个测试文件的 require、同命名空间里已多余的 `use`（`Stats_Repository` 的别名、`Backup_Repository` / `Exposure_Probe` / `File_System_Repository` / `File_Processor`）、以及 4 个「搬到别的命名空间后仍以非限定名调用 `File_System`」的文件（补 `use`）。

**为什么改命名空间而不是用 class_alias 兼容旧名**：这些类只被插件自身引用，没有外部消费者；漏改的地方由 PHPStan 的 `class.notFound` 与运行时 fatal 立刻暴露，比留一层别名更干净。

**验证**：928 tests / 3,952 assertions、phpstan `[OK]`、phpcs 与 PHPCompatibility 0 错；`src/` 根目录回到文档规定的 5 个文件；实验站跑上传→转 WebP→四页签→媒体库→批量还原。

## `includes/` 搬迁收尾：beta-16（2026-11-26）

**第五批（最后 3 个类）**：

| 旧位置 | 新位置 | 新 FQCN |
|---|---|---|
| `includes/class-s3-storage-module.php` | `src/S3/Storage_Module.php` | `…\S3\Storage_Module` |
| `includes/class-s3-doge-cloud.php` | `src/S3/Doge_Cloud.php` | `…\S3\Doge_Cloud` |
| `includes/class-s3-cli.php` | `src/S3/CLI.php` | `…\S3\CLI` |

连带的真清理（都已确认零引用 / 有 REST 对应）：

- `Storage_Module` 删掉 7 个被 REST 取代的端点：`save`（`admin_post_sakura_s3_save`）、`delete_profile`（`admin_post_sakura_s3_delete`）、`upload_metrics`、`doge_buckets`、`probe_connection`、`probe_profile`、`toggle_profile`，以及随之失去调用方的 `saver()` / `redirect()` 与 `$saver` 属性。保留仍活的：`admin_post_sakura_s3_alerts_{save,test}`、`admin_post_sakura_s3_prometheus_rotate`（`S3\Monitoring_Panel` 仍是 classic 表单）、`wp_ajax_sakura_s3_retry`（同步中心）、`admin_enqueue_scripts`。
- `S3_CLI` 文件末尾的 `WP_CLI::add_command()` 改成 `CLI::register()`，`Plugin::boot()` 里删掉手工 `require_once`，改调 `\Sakura\ImageOptimizer\S3\CLI::register()`。
- 删掉 `class_alias(…'S3_Storage_Module', …'S3_Settings')`（1.7.0 更名兼容名，全仓零引用，且原名已不存在会直接告警）。
- **删掉 autoloader 的 `includes/class-{snake}.php` 回落分支**：`includes/` 已没有任何类文件，留着只会让人以为还有第二套映射。

**现状**：`src/` 根目录 5 个生命周期类 + 主题目录；`includes/` 只有 `views/`。

**验证**：928 tests / 3,952 assertions、phpstan `[OK]`（含 `method.unused`）、phpcs 与 PHPCompatibility 0 错；实验站上传 4 张真实图片跑通转码 → S3 同步 → URL 改写，连接页保存/切换/探测/删除走 REST 并还原，`wp sakura-s3` 命令可用。

## 修复：还原后再优化，删除附件会留下孤儿索引行（2026-11-26，1.29.0-beta-17）

**症状**：同步中心「补建媒体库记录（N）」显示还有 N 条，但本地/云端/已同步三个数字互相矛盾；受影响的是「一键还原 → 再优化 → 删除」这条路径上的文件。

**根因**：`Restore_Service` 还原时把原图扩展名写回（`.webp` → `.jpg`），随后再优化又把附件指回 `.webp`。索引里因此同时存在同一 stem 的两行（`.jpg` 与 `.webp`）。`Attachment_Indexer::forget_attachment()` 只用 `_wp_attached_file`（此时是 `.webp`）反查键，`.jpg` 那行匹配不上，删除附件后 `seen_local` 永远停在 1，被当成「已同步」永久计入。

**修复**（不改数据模型）：

- `Index_Repository::stem()`：去掉扩展名取 stem（含 dotfile / 目录名带点号的边界）。
- `Index_Repository::keys_by_stem()`：按 `target_hash` + `LIKE <stem>.%` 取同一 bucket 内同 stem 的所有键。
- `Attachment_Indexer::forget_attachment()`：在原有精确键之外，再按主文件 stem 取兄弟键，统一交给既有的 `forget_local()` 处理（状态与计数的逻辑不复制）。

**测试**：`tests/IndexStemTest.php`（3 个用例锁住 stem 的三种边界）。

**实验站验证**（完整复现原场景）：上传 → 还原（索引出现 `.jpg` + `.webp` 两行）→ 再优化（附件回到 `.webp`）→ 删除附件 → **两行都降到 `seen_local=0`**，`count_missing()` 保持 0；修复前 `.jpg` 行会停在 `seen_local=1`。

## 同步中心迁移到 REST：第一阶段（2026-11-26，1.29.0-beta-18）

**背景**：同步中心是最后一块 admin-ajax 区域（12 个 `wp_ajax_sakura_s3_sync_*` + 3 个 `admin_post_*`）。原注释写明「故意复用 admin-ajax，避免两套代码漂移」，所以迁移的第一条约束是**不复制业务逻辑**：把处理器从 ajax 回调里提取成 `handle_*()`（返回数组或 `WP_Error`），ajax 与 REST 两个入口共用同一份实现。

**本阶段迁移（按端点为单位，整体搬完再验证）**：

| 端点 | 旧 | 新 |
|---|---|---|
| 开新扫描 | `wp_ajax_sakura_s3_sync_scan` | `POST /wp-json/sakura-tools/v1/storage/sync/scan` |
| 推进扫描 | `wp_ajax_..._scan_step` | `POST .../storage/sync/scan/step` |
| 停止扫描 | `wp_ajax_..._sync_cancel` | `POST .../storage/sync/scan/cancel` |
| 继续扫描 | `wp_ajax_..._sync_resume` | `POST .../storage/sync/scan/resume` |
| 重算差异 | `wp_ajax_..._sync_refresh` | `POST .../storage/sync/refresh` |

- 新增 `src/Admin/Rest/Sync_Controller.php`，由 `Storage_Routes::register()` 无条件挂上（`/wp-json` 不是 admin screen，挂 admin 模块里会 404）。
- `page_config()` 补 `restUrl` / `restNonce`；`assets/ui/src/sync/transport.js` 新增 `post()`；`app.jsx` 的 5 处调用切到 REST。
- 旧的 5 个 `ajax_*` 适配器与钩子注册一并删除（不留双入口）；`send_json()` 在其余端点迁完前暂时移除。

**验证**：`POST .../refresh` → 200 `{counts:{synced:13}, total:13}`；`POST .../scan/step` 传 `scan_id=0` → 500 `sio_scan_missing`（错误映射正确）；无 nonce → 401 `rest_forbidden`；UI 点「开始完整核对」→ `POST .../scan` 200，最近核对时间更新为当天；旧的 `admin-ajax.php?action=sakura_s3_sync_scan` 返回 400/`0`。

**剩余**：`page` / `preview` / `latency` / `test` / `action`（含批量上传下载删除）/ `toggle` / `config_notice`，以及两个文件下载入口（CSV 导出、下载到媒体库）与忽略规则表单——下载类继续留在 admin-post（流式文件，不适合 REST）。

## 同步中心迁移到 REST：第二阶段（2026-11-26，1.29.0-beta-19）

再迁 5 个端点，同样按「提取 `handle_*()` → 加 REST 路由 → 前端切换 → 删旧 ajax 注册」整体搬：

| 端点 | 新路由 |
|---|---|
| 文件核对分页 | `POST /storage/sync/page` |
| 单文件预览 | `POST /storage/sync/preview` |
| 存储桶延迟 | `POST /storage/sync/latency` |
| 持久索引开关 | `POST /storage/sync/toggle` |
| 配置提示静音 | `POST /storage/sync/notice` |

`page` 的过滤参数改为数组入参（`handle_page( array $filters )`），REST 侧从 JSON body 取，不再读 `$_POST`。

**验证**：`page` 200 返回 13 行；`toggle` 关闭/开启各 200 且消息正确（测试后已恢复开启）；`notice` 200 `{dismissed:true}`；`preview` 从详情按钮触发 200；延迟胶囊由 REST `latency` 驱动（85–90 ms）。旧 ajax 动作 `page/preview/latency/toggle_index/config_notice` 全部返回 400/`0`。测试产生的「提示已静音」用户 meta 已删除。

**仍留在旧通道**：`sakura_s3_sync_test`（连接测试）、`sakura_s3_sync_action`（批量上传/下载/删除）、忽略规则保存（admin-post 表单）、CSV 导出与「下载到媒体库」两个文件响应入口。

## 同步中心迁移到 REST：第三阶段（2026-11-27，1.29.0-beta-20）

迁移最后 4 个非批量端点，同步中心至此只剩 `action`（批量上传/下载/删除）在 admin-ajax：

| 端点 | 新路由 | 说明 |
|---|---|---|
| 连接测试 | `POST /storage/sync/test` | 与设置页同一套 `Connection_Probe`，错误码/状态保留 |
| 忽略规则保存 | `POST /storage/sync/ignored` | 表单改为 JS 提交，成功后 reload+toast |
| CSV 导出 | `GET /storage/sync/export?_wpnonce=…` | `rest_pre_serve_request` 逃生口 + `serve_export()` 原样流式输出 |
| 下载到媒体库 | `GET /storage/sync/media?key=…&_wpnonce=…` | 同上，`serve_media()` 原样流式输出 |

两个下载入口按「B 方案」迁：不重写响应体，路由回调通过 `rest_pre_serve_request` 调用原来的流式方法并 `exit`，因此 CSV 与文件下载的代码路径与迁移前完全一致；认证改用 REST 的 cookie + `_wpnonce` 查询参数（链接无法带 `X-WP-Nonce` 头）。

**验证**：`test` 200 `{latency:203}`；`ignored` 200 `{saved:true}`；`export` 200 `text/csv` 且首行为表头；`media` 200 `image/webp`、`Content-Disposition: attachment`、199,282 字节；旧 `ajax.php?action=sakura_s3_sync_test` 400/`0`，旧 `admin-post.php?action=sakura_s3_sync_export` 400。

**测试数据**：下载测试新建的 3 个附件已删除（媒体库删除守卫会拒绝直接删除，验证清理用 `remove_all_filters('pre_delete_attachment')` 绕过），`s3_options` 备份后恢复，统计复原 35/34。

## 清理：同步中心 payload 里失效的 nonce（2026-11-27，1.29.0-beta-21）

REST 迁移后，页面配置里 8 个 camelCase nonce（`scan`/`test`/`page`/`preview`/`cancel`/`resume`/`refresh`/`toggle`）与 5 个 snake_case 视图键已无人引用，一并删除；`Sync_Payload::strings()` 里的 `ignoredNonce`（原 admin-post 表单用）也删除。

保留下来的只有三个：`restNonce`（REST cookie 认证）、`actionNonce` 与 `retryNonce`（批量动作与重试仍是 admin-ajax）。

**验证**：页面 13 行、0 错误；`config` 的 nonce 只剩 `restNonce` / `retryNonce` / `actionNonce`。

## 同步中心迁移到 REST：第四阶段（action）（2026-11-27，1.29.0-beta-22）

最后一个 admin-ajax 端点 `sakura_s3_sync_action` 迁到 `POST /storage/sync/action`，按「处理器提取 + 路由 + 前端切换 + 删注册」整体搬。

**做法**：300 行的 `ajax_action()` 用脚本按括号匹配整体转换——`wp_send_json_error( array( 'message' => X ), N )` → `return new WP_Error( 'sio_action', X, array( 'status' => N ) )`，`wp_send_json_success( Y )` → `return Y`，`$_POST` → `$params`；两处 `array( 'code' => … )` 形式的错误由脚本手工修正（`$job->get_error_code()` / `$result->get_error_code()`）。

前端 4 处 `ajax( 'sakura_s3_sync_action', … )` 改 `post( config, 'action', … )`；`page_config()` 的 `actionNonce` 删除，`retryNonce` 保留（重试仍是 admin-ajax）。

**验证（实验站）**：

- `{sync_action:'bogus'}` → 400「操作参数不完整。」
- `{sync_action:'delete', keys:[…], confirm:''}` → 400「批量删除需要输入 DELETE 二次确认。」
- `{sync_action:'adopt', seconds:5}` → 200 `{total:3, adopted:0, skipped:3}`
- 真实单条删除：上传 `verify-2.jpg`（附件 81）→ `{sync_action:'delete', keys:[key], confirm:'DELETE'}` → 200 `{queued:1, skipped:0}`；触发 `sakura_imgopt_sync_job_tick` 后**索引行消失**
- 旧 `admin-ajax.php?action=sakura_s3_sync_action` → 400/`0`

**关于「队列删除不删附件」的更正**：复查 Sync_Actions::delete() 后确认，删除范围由 removes_attachment() 决定——只有归入用户文件账本（Files 生命周期为 active/deleting）的附件才走 MODE_FULL（删附件、本地文件、退容量），普通媒体库附件一律 MODE_REMOTE_ONLY（只删远端对象）。实测行内删除普通附件返回「云端对象已删除。」而非「…一并释放」，与队列行为一致。**此前记录的「两条路径不一致」是误判，已更正。**

## 文案：批量删除入队提示补上作用范围（2026-11-27，1.29.0-beta-24）

批量删除的**确认弹窗**本来就写明了范围（`batchDeleteDesc` / `batchDeleteNote`：「属于用户文件空间的附件会连同附件记录、本地文件与容量一起删除；其它对象只删云端副本」），实测确实渲染。缺的是**入队后的结果提示**：过去只说「已将 N 个对象加入后台队列。」，没有说明普通附件的本地文件仍在。

现在 delete 分支的 message 追加一句：「队列只删除云端副本；属于用户文件空间的附件才会连同附件记录、本地文件与容量一并释放。」（`delete` 是走到该分支的唯一动作，upload/download 早已 return，所以不再写 `if` 判断，否则 PHPStan 会报 always-true。）

**验证**：`POST /storage/sync/action` 批量删除一个测试附件 → 200，message 为「已将 1 个对象加入后台队列。队列只删除云端副本；属于用户文件空间的附件才会连同附件记录、本地文件与容量一并释放。」

**更正**：此前两条记录分别写「两条路径不一致」「界面上读不出来」，复查源码与实测后均为误判，已在本文档更正。

## 修复：同步中心删除只进同步队列，删除队列页永远为空（2026-11-27，1.29.0-beta-25）

**现象**：在同步中心删除只存在于云端的对象，提示「已加入后台队列」，但「删除队列」页（`storage&t=deletes`）没有任何记录；只有过一会儿在同步日志卡片里刷新才能看到已完成。

**根因**：两个队列。同步中心的批量删除写进同步 `jobs` 表（`Action_Worker` 处理），而「删除队列」页读的是 `Delete_Jobs`（`wp_sio_s3_deletes`，由 `delete_attachment` 钩子填充）。纯云端对象没有附件，永远不会进 `Delete_Jobs`，所以那页为空。

**修复**：`handle_action()` 的批量删除按归属分流——`Sync_Actions::removes_attachment()` 为假（无用户文件账本的云端副本）的走 `Delete_Jobs::enqueue()`，其余仍走同步队列，保证容量结算路径不变。`Delete_Worker` 完成时会触发 `sakura_imgopt_s3_object_deleted`，既有的 `Attachment_Indexer::forget_remote()` 会清掉同步索引行。

**踩到的两个坑**：

1. `target_hash` 传错。同步队列用 `Synchronous_Uploader::target_hash_for()`，删除队列要 `Delete_Jobs::target_hash( profile_options )`；传错会让 worker 判定「存储目标已变更」，任务永远 queued（`last_error` 写明「已停止删除以避免误删」）。
2. PHPStan 的 always-true/false：`'delete' === $type`（upload/download 已提前 return）与 `'' === $profile`（`active_profile_id()` 此时非空）都会报，按提示去掉。

**验证（实验站，beta-25）**：

- 用生产备份目录 `/path/to/wordpress/.../sakura-imgopt-backup/2026/11/` 复制一张图（未改动源目录），上传为无附件的云端对象 → 扫描得到 cloud-only 行
- REST 删除 → `wp_sio_s3_deletes` 新增一行（`attachment_id=0`, `state=queued`），同步 `jobs` 表无记录
- 删除队列页**立即**渲染出该行：`#120 … 排队 0 / 8 等待执行`
- 执行 worker → `state=done`；对象不存在（`exists=[]`）；同步索引行被清（`index_rows=0`）

## 同步中心收尾：retry 迁 REST + 全页回归（2026-11-27，1.29.0-beta-27）

`Storage_Module::retry_failed()` 提取为 `handle_retry( int $attachment_id )`（返回数组或 `WP_Error`），新增 `POST /storage/sync/retry`；前端 `post( config, 'retry', { attachment_id: 0 } )`。同时删除 `wp_ajax_sakura_s3_retry` 注册、`retryNonce` 配置，`transport.js` 里已无人使用的 `ajax()` 包装与那段「故意保留 admin-ajax」的注释一并删除。

至此同步中心 **13 个端点全部 REST**，页面配置只剩一个 `restNonce`（`actionNonce`/`retryNonce` 都已消失）。

**验证**：`POST .../retry` → 400 `sio_nothing_to_retry`「没有可重试的上传或删除任务。」（当前确实没有失败任务）；旧 `admin-ajax.php?action=sakura_s3_retry` → 400/`0`；`config` nonce 列表只剩 `restNonce`。

**全页回归（12 个页面逐一加载）**：`sakura-tools`、`image&t=rules|thumb|backup|stats`、`storage&t=connection|sync|deletes|rewrite|cost`、`files`、`zibll` —— 全部 `skeleton=false`、`fatal=false`、顶栏存在、卡片正常渲染，版本号一致。

**交互抽测**（本轮改动相关）：扫描开跑与最近核对时间刷新、延迟胶囊（REST）、分页、预览、忽略规则保存、索引开关、批量删除入队（进删除队列）、CSV 导出（`text/csv`）、下载到媒体库（`image/webp` + `Content-Disposition`）、retry 端点错误分支。图片规则页「保存设置」在无改动时被禁用（脏状态守卫），未触发请求，属预期。

## 删除队列收口：同步中心的删除全部登记到队列（2026-11-27，1.29.0-beta-31）

**设计冲突**：`Delete_Worker` 只删孤儿对象——只要还有附件引用该 key 就判 `kept` 并结束。所以「先进队列再等 worker 删有引用的对象」行不通（实测两条任务都 `done/kept`，对象仍在）。

**最终实现**：

1. 同步中心每一条删除（批量/行内）**先** `Delete_Jobs::enqueue()` 登记一行，队列页立刻可见；
2. 有附件的行仍由内核 `Sync_Actions::delete()` 同步删除（附件、本地文件、容量、远端）；
3. 内核对远端是同步删除（`Deletion::enqueue_remote_retry` 只在失败时补队），所以成功后用新增的 `Delete_Jobs::settle_deleted()` 把登记行直接结算为 `done/deleted`，不留 `kept` 幽灵；删除失败则保持 `queued`，由 worker 按退避重试；
4. 内核删完不会触发 `object_deleted`（那是 worker 发的），因此这条路径额外调用 `Index_Repository::apply_action(...,'delete')` 清索引行；
5. 纯云端对象（无附件）仍直接入队，由 worker 删除 + 重试。

**验证（实验站 beta-31，图片来自生产备份目录的副本）**：

| 检查 | 结果 |
|---|---|
| 批量删除 2 个已同步附件 | `{queued:2}` |
| 队列行 | `#127/#128 → done / deleted`（不再是 kept） |
| 云端对象 | `objects_exist → []` |
| 同步索引 | `idx=0` |
| 媒体库记录 | 保留（`MODE_REMOTE_ONLY` 设计如此） |

此前 β-29 的失败尝试已回滚，本轮为最终实现；测试附件 95–98 已清理，统计复原，生产备份目录未改动（38 个文件）。

## 删除队列批量调度（2026-11-27，1.29.0-beta-35）

按当时的「删除队列发车」方案实现，React 卡片 + REST 保存，无 PHP 直出、无 admin-ajax。

**四层改动**：

1. 数据层：`Delete_Jobs::VERSION` 1.2.3 → 1.3.0，新增 `object_bytes` 列；`enqueue()` 增加第 6 个参数 `$bytes`；新增 `queued_stats()` 返回「可执行件数 / 累计体积 / 最早等待时间」。
2. 调度层：`Delete_Batch` 选项类（enabled / batch_size / max_wait / batch_time / batch_bytes，带范围钳制）；`Delete_Worker::should_dispatch()` 按「够件数 / 够体积 / 等够时间」三条件放行，不满足时按最早任务的截止时间精确安排单次事件；周期事件保留作兜底。
3. 接口层：payload 增加 `dispatch` 段（policy + queued）；新增 `POST /storage/deletes/dispatch`。
4. 界面层：`assets/ui/src/deletes/dispatch.jsx`，卡片置于「队列明细」上方，开关 + 4 个数值 + 实时状态行。

**验证中发现的真 bug（已修）**：`queued_stats()` 最初用 `UNIX_TIMESTAMP(MIN(created_at))` 取最早时间，而表里存的是 UTC；`UNIX_TIMESTAMP()` 按会话时区（Asia/Shanghai）解析，导致「等了多久」被算早 8 小时，「等够就走」条件永远成立，攒批形同虚设。改为取回原始时间串并用 `strtotime($x . ' UTC')` 解析。

**验收（实验站 beta-35，逐条实测）**：

| 用例 | 结果 |
|---|---|
| 卡片渲染 | 默认 20 / 300 / 500 / 20，开关开 |
| REST 保存 | 200，选项落库 |
| 1 件、每车 5、等待 300s | `should_dispatch=false`，`run()` 后队列仍为 1 件 |
| 补到 5 件 | `run()` 后全部处理，queued=0 |
| 2 件 × 300 MB、每车 500 MB | 体积条件放行（true） |
| 等待 0 秒 | 直接放行（true） |

测试数据（gate-* 假行）已删除，选项已恢复默认。

## 文件夹计数改为「含子文件夹」的递归数（2026-12-04，1.31.4-beta-91）

用户反馈：站点管理员的「嵌套1」里 1 个附件 + 子文件夹「嵌套2」（2 个附件 + 子文件夹「嵌套3」），根目录卡片却只显示「1 个文件」。用户同时问「是一开始就做不了详细计数，还是详细计数会严重影响数据库」。

**都不是**：1.18.49 为了把「目录列表 + 计数」压成一条 SQL，`Folders::children_with_counts()` 只 `LEFT JOIN` 了按 `folder_id` 分组的子查询，天然只数直接子项；而同一份代码里的 `admin_tree()` 早就用「一次读树 + 一次分组计数 + PHP 自底向上累加」算出了递归 `total`。缺的是一次求和，不是索引。

**定案**

1. `children_with_counts()` 保留 `file_count`（直接子项）并新增 `file_total`（含所有后代）。SQL 变成 `children()` 一条 + 「该用户全部目录 LEFT JOIN 一次分组计数」一条，共 2 条，与层级深度无关。
2. 求和在 `Folders::subtree_totals()` 里做，带 64 层上限与环保护——与 `breadcrumb()`、`admin_tree()` 的遍历用同一套护栏；父指针成环时返回有界结果而不是死循环。
3. REST 两个出口（`sufm/v1/items`、编辑器选择器的 items）同时给出 `count` 与 `total`，`count` 语义不变，旧调用方不受影响。
4. 界面显示改用 `total ?? count`：`List.jsx` 的行/卡片、`cabinet/index.jsx` 的非桌面文件夹条、`MediaPicker.jsx` 的树节点与文件夹行，以及后台媒体库侧栏 `assets/media-folders.js`（经典 JS，无需打包）。树节点来自 `admin_tree`，`total` 本来就有，所以选择器与侧栏只是换了取值，没有加查询。
5. `admin_tree()` 的 `count`/`total` 语义不动：后台媒体库一直显示 `total`，前端现在与它一致。

**代价**：`items` 的目录列表从 1 条 SQL 变 2 条（净增 1 条），返回行结构不变；默认上限每人 200 个文件夹，骨架读是 200 行整型，即便把上限开到 10000 也仍是 2 条查询，不会退化成 N+1。

**验证**：新增 `tests/UserFilesSubtreeCountTest.php` 固化「嵌套1=5 / 嵌套2=4 / 嵌套3=2」、空目录、父指针成环、100 层链；实验站 `demo.example.com` 的真实结构（`嵌套1` 直属 1、`嵌套2` 直属 2、`嵌套3` 为空）用 `wp eval --skip-plugins` 只读调用新方法，得到 `count=1 total=3`、整次调用 2 条 SQL；再用打桩 `fetch` 的前台 bundle 渲染，卡片显示「嵌套1 · 3 个文件」「嵌套3 · 0 个文件」。

## 文件夹计数物化（2026-12-04，1.31.4-beta-92，schema 1.10.0）

按当时的「文件夹物化计数」方案落地。触发点：单用户 20 万文件时目录浏览 56.8ms、100 万外推 280ms；后台媒体库一页 50 人 × 20 万 ≈ 2.7s；16 并发压测下当前方案 82ms/请求、物化计数 0.22ms。

**表**：`sufm_folders` 加 `files_direct`、`files_total`（`int unsigned`，默认 0）。不新建表：每行 8 字节，目录列表一次查询直接带出。

**维护**：新增 `Services/Folder_Counters`。所有可见性变化都计数：`Files::create()`、`move_locked()`、`claim_deleting()`、`set_lifecycle()`；`Uploader::discard_upload()` 回滚；`Media_Mover` 的首次纳管与跨用户转移；`Folders::move_locked()`（祖先链平移）与 `delete_locked()`（内容上提到父级）。`files_direct` 只数直接子项，`files_total` 含所有后代，且只把 `lifecycle='active'` 当可见。

**读**：`children_with_counts()` 一条 `SELECT *, files_direct AS file_count, files_total AS file_total`；`admin_tree()` 不再按本页所有用户做 files 分组，只保留 `folder_id=0` 的未归类计数，并在缺 `sufm_usage` 行时按用户回落。

**迁移与对账**：schema 1.10.0；`Schema::backfill_folder_counts(3)` 按 owner 分批，水位 `sufm_folder_counts_after`，分钟 tick 续跑；`Folder_Counters::sweep()` 每分钟修一个 owner（游标 `sufm_folder_sweep_cursor`，跑完一天后再来一轮）；`wp sufm recount [--owner|--all] [--dry-run]` 可现场核对。

**代价**：写多 ≤9 行 UPDATE（实测 0.207ms）；回填 1 万目录 / 20 万文件 165.6ms/owner；`recount` 的差量算法抽成纯函数 `plan_recount()`，有单测（`tests/UserFilesFolderCountersTest.php`）。

## 移除 FileBird 兼容层（2026-12-04，1.31.4-beta-93）

用户确认「FileBird 早就切割了」，要求清掉残留。本次删除：

1. `wp sufm import-filebird` 一次性迁移命令，以及 `.pot` 中两条对应文案。还没迁移过 FileBird 的站点此后没有内置导入通道——这是用户明确选择的兼容性取舍。
2. 媒体库第三方接管开关：`sufm_media_folders_takeover` 过滤器，以及隐藏 `#filebird-root` / `.fbv-filter` / `#filebird-folder-tree` 的 CSS。`sufm-tree-active` 类保留，它是本插件面板布局的锚点。
3. 代码注释里的 FileBird 表述改成中性描述。

`DECISIONS.md` 旧条目与 `readme.txt` 历史 changelog 保留原文，不回写发布历史。

## 文件夹字节合计（2026-12-04，1.31.4-beta-94，schema 1.11.0）

列表模式里文件夹的「文件大小」之前是 `—`。按文件数的同一套物化方案补齐：

- **表**：`sufm_folders` 加 `bytes_direct`、`bytes_total`（`bigint unsigned`）。口径与文件行一致：只算 `lifecycle='active'`，取 `charged_bytes`。
- **维护**：`Folder_Counters` 的每个入口同时带字节增量：新建 / 移动 / 认领删除 / 生命周期切换 / 媒体库纳管与跨用户转移 / 文件夹移动与删除；`Sync_Service` 重算账本字节时按 `delta` 调 `bytes_changed()`。
- **读**：`items` 与选择器的文件夹负载新增 `bytes`（= `bytes_total`）；列表大小列与网格副标题直接渲染。
- **迁移**：schema 1.11.0，复用同一水位 `sufm_folder_counts_after`，回填时数量和字节一起重算；未完成时读路径继续回落旧算法（字节显示 0/—）。
- **对账**：`plan_recount()` 扩展为四元组（直接数量、子树数量、直接字节、子树字节），单测覆盖数量漂移、字节漂移与混合场景。

## 编辑页文件空间改为左侧固定面板（2026-12-04，1.31.4-beta-95）

编辑页（子比 `/newposts`）的文件空间从「参数区顶部卡片 + 写作区左侧挤出的浮层」改为：

- **打开即焦点模式**：面板 `position: fixed` 固定在内容左缘（宽度 `34vw`，夹在 380–520px），写作区 `margin-left` 让出面板宽度 + 16px、`margin-right` 清掉主题为参数区预留的 326px；参数区 `.sidebar` 隐藏。关闭时恢复三者的原值。
- **不再自动展开**：只有点参数区顶部的开关才打开（自动展开会一进编辑页就藏掉参数区）。
- **挂到 `body`**：主题对 `main`/`.content-wrap` 可能加 transform（会让 fixed 退化成相对宿主），body 是唯一安全宿主。
- **移动端/窄屏禁用**：原有 `wp_is_mobile()` 服务端门保留，JS 下限仍是 1360px，另加 CSS `max-width:1359px` 兜底隐藏触发卡与面板。
- 面板内容、文件操作、插入正文全部复用原实现，没有改 React 与管理器逻辑。

## 编辑页改用用户中心 React 文件柜（2026-12-04，1.31.4-beta-97）

- **editor surface**：`assets/frontend/userfiles.js` 增加 `surface=editor`（视图根节点 `data-sufm-surface="editor"`），与前台共用同一个 `Cabinet`；完整 PC（容量条/扩容/容量详情/删除申请页签），不再走紧凑布局。
- **样式只留外壳**：卡片内容用 `assets/userfiles.css`，`assets/editor-panel.css` 只负责固定定位、关闭按钮、侧栏入口卡与移动端隐藏；桌面布局不再复制/反转。删除不再引用的 `assets/editor-picker.css` 与 `assets/editor-picker-manager.js`。
- **整块布局**：打开时 `main`/`.content-wrap` 取消主题内容宽度、用视口减 32px 居中；面板 55%（上限 1030px），写作区 45%；面板 `fixed`，高度按写作卡片高度、超出视口时对齐到折叠线；关闭恢复主题宽度与参数区。
- **插入**：双击文件或批量「插入到正文」派发 `sufm:editor-insert`，`assets/editor-picker.js` 仍负责 TinyMCE 插入；React 不再导航到文件页。
- **移动端**：`wp_is_mobile()` 服务端门、JS 1360px 下限与 CSS `max-width:1359px` 三层兜底。

## 编辑页面板滚动与超宽屏修正（2026-12-04，1.31.4-beta-98）

- **滚动不再放大卡片**：`dock()` 以前每次滚动把高度重算成「视口到底」，卡片会从 822 涨到 992；现在只允许在 `top + height` 超出视口时缩到折叠线，宽度完全不参与滚动重算。
- **超宽屏不再拉伸写作区**：写作区上限 `WRITING_MAX = 900px`；超过时整块宽度改为 `面板 + 16 + 900` 并居中（2560 下左右各 307px，1999 下各 26/27px），面板仍是 55% 且封顶 1030。
- 关闭后主题宽度、参数区、`margin-right:326px` 恢复不变。

## 写作区上限改为原页面宽度（2026-12-04，1.31.4-beta-99）

- 去掉硬编码的 900px：打开前先量 `.content-layout` 的实际宽度（demo 主题设置下是 1044px），存进 `saved.writing`；展开后 `writing = min(可用宽度 - 面板 - 间距, 原宽度)`。
- 结果：1440 下 618（空间不够，只变窄）；1999 下 921（仍小于原宽）；2560 下 1044（正好等于原宽），整块总宽 2090、左右各 235 居中。
- 文字说明：写作区不再被固定值一口咬死，始终以用户主题原本的写作列宽为上限。

## 长文底部卡片收边（2026-12-04，1.31.4-beta-100）

- `dock()` 不再只按视口算高度：`top = max(headerOffset, card.top)`，`bottom = min(viewport, card.bottom - 8)`，`height = max(320, bottom - top)`。
- 效果（?edit=198，1440×900）：页面顶部 88..900；滚到中部 84..860（写作区底 868）；滚到底部 84..690（写作区底 698），页脚 718..900 完整露出。
- 卡片宽度不参与滚动重算，滚动过程中保持 774/1030；关闭恢复不变。

## 写作区尺寸变化时卡片跟随（2026-12-04，1.31.4-beta-101）

- 编辑页移除特色图、切换主题块或 TinyMCE 高度变化时，不会触发 scroll/resize，旧逻辑下卡片高度停在旧值。
- `open()` 时对 `.editor-main-box` 挂 `ResizeObserver`，面板打开期间尺寸一变就在下一帧执行 `dock()`；关闭时断开。
- 实测（1600×1000，?edit=198）：移除特色图后写作区 1030→850，卡片 912→842（88..930，底边比写作区 938 高 8px），页脚 958 起完整露出，宽度 862 不变。

## 主题弹窗时文件面板退层（2026-12-04，1.31.4-beta-102）

- 主题附件选择弹窗是 `.modal`：弹窗 1051、背景 1040，并给 `<body>` 加 `modal-open`；文件面板 9990 会盖住它。
- `editor-panel.css` 增加 `body.modal-open #sufm-picker { z-index: 1030; }`，让面板退到主题背景之下；关闭弹窗后 body 类移除，面板自动回到 9990。
- 实测 1600×1000：打开特色图相机弹窗后面板 1030、弹窗 1051 完整可点；关闭后恢复 9990。

## 编辑页文件插入（2026-12-04，1.31.4-beta-104）

- 取消「单击选中、双击插入」：单击只选中，双击只预览；插入走右键、拖拽、多选。
- 右键菜单按类型新增「插入正文」「设为/更换特色图」「设为/更换特色视频」「取消特色图/视频」；多选显示「插入选中的 N 项」，特色只允许单选，锁定文件禁用插入。
- 插入格式沿用子比：图片每张一段、视频 DPlayer 块、其他与音频用下载框；多选按图片→视频→附件分组，组间空行。
- 右键未选中文件先选中它；插入成功后清空选择（`sufm:editor-inserted`）。
- 拖拽：React 柜体派发 `sufm:drag-files`，编辑页现有 dropzone 在落点插入；拖到文件夹仍是移动。
- 特色图/视频不直接写 postmeta：重新初始化 `.featured-edit`（`featured-args` + `featuredEdit()`），复用主题预览与 `featured_data` 保存链路；取消走主题删除按钮。
- 光标：面板 mousedown 时保存 TinyMCE bookmark，插入时优先恢复；没有书签才追加到正文末尾。
- 预览：图片/视频用编辑页自带灯箱（Esc/关闭按钮），其他文件新标签打开。
- 实测（1600×1000，?edit=198）：菜单、图片/视频/附件插入、多选 2 图、拖拽、光标插入、特色图设置/取消、特色视频设置、双击预览均通过，无 console/pageerror。

## 双击只预览、视频关闭即停（2026-12-04，1.31.4-beta-105）

- 删除 `editor-picker.js` 里遗留的 document 级 dblclick 插入监听：双击现在只走 React 的预览，不再同时插正文。
- `closePreview()` 在隐藏前调用 `stopPreviewMedia()`：`pause()`、`removeAttribute('src')`、`load()`；切换下一张预览前也先停掉上一个媒体。
- 实测（1600×1000，?edit=198）：双击图片正文 6011→6011、图片数 0→0，预览打开；视频预览 Esc 与关闭按钮后 `paused=true`、`src=null`；再次双击仍只预览。

## 双击预览支持相册式切换（2026-12-04，1.31.4-beta-106）

- React 双击时把当前列表的图片/视频按显示顺序传给 shell；预览底部显示文件名与「当前 / 总数」，首尾禁用对应箭头，单项隐藏箭头。
- 切换方式：←/→ 方向键、屏幕左右按钮、横向 pointer 滑动（40px 阈值，捕获指针防止滑出丢事件）。
- 每次切换先 `stopPreviewMedia()`（暂停、移除 src、load），所以视频被切走或关闭都不会继续出声。
- 实测 15 项媒体：5/15 → 6/15 → 滑回 5/15；末项 next 禁用、首项 prev 禁用；视频切走后 `paused=true`、`src=null`。
- 非媒体文件仍走新标签打开，不进相册。

## 相册预览改为末尾懒加载（2026-12-04，1.31.4-beta-107）

- 打开相册只使用当前已加载的媒体；不预读、不补拉整个目录。
- 预览源带上 `folder` / `filter` / `search` / `next`；只有停在已加载最后一项再按 → 时，才请求 `sufm/v1/items`（`folder_id`、`type`、`search`、`per_page=40`、`cursor`）。
- 每页客户端过滤图片/视频并去重追加；若一页没有媒体且还有 next，最多连续翻 3 页，避免一次点击扫全目录。
- 加载中 next 禁用并脉动，计数显示「x / N · 加载中…」；加载完计数增长，可继续切换；cursor 为 0 时 next 禁用。
- 实测：打开/普通切换 0 次 `items` 请求；末尾请求一次 `...cursor=123`，追加后 1/1 → 2/2。demo 根目录只有 15 个媒体、无第二页，增长用受控 cursor 页验证；真实接口同参数返回 200。

## 编辑页批量上移到父目录（2026-12-04，1.31.4-beta-108）

- 批量栏的 `up` 原来只写了 `if ('up' === action && isFront)`，编辑页 `surface=editor` 会直接跳过；右键单项不走这里，所以只有批量栏失效。
- 去掉 `isFront` 限制，目标目录改成当前面包屑的上一级（不再固定根目录），文件/文件夹共用。
- 实测（编辑页 嵌套1 → 嵌套2 → 嵌套3）：勾选文件 115 点「移到上一级」，文件从嵌套3消失、出现在父目录嵌套2，而不是根目录；随后用 API 恢复回嵌套3（folder_id=18 已核对）。

## 待审核文件从普通列表隐藏（2026-12-04，1.31.4-beta-109）

- 删除申请只写 `pending_request_id`，lifecycle 仍是 active，旧列表/计数把它当普通文件。
- `Files::query()` 增加 `pending_request_id=0`；`Files::count()` 与 summary 的 files_total 同步过滤。删除申请页走 requests 表，不受影响。
- 相册/插入基于列表数据，自动隐藏；撤回或管理员驳回落回 active 普通查询后恢复。
- 实测文件 137：pending=254 时列表不显示；撤回后 pending=0、`items?folder_id=13` 重新返回 137；重新提交生成 #254 后再次隐藏。

## 移动弹窗展示完整目录树（2026-12-04，1.31.4-beta-109）

- `loadTree()` 返回的是嵌套树，`MoveDialog` 只 map 了根节点；现在先扁平化并带 depth，子目录按缩进显示。
- `openMove()` 用全量节点计算「选中文件夹及其后代」黑名单；`openMoveFolder()` 排除自身子树。
- 弹窗宽度 560px，列表最大高度 `min(62vh, 460px)` 可滚动；长名称省略。
- 实测：弹窗显示 嵌套1 / 嵌套2 / 嵌套3，padding-left 12/30/48；文件 126 选择「嵌套3」后确认落到 folder 18，再还原到根目录。

## 预览滚轮切图并锁页面滚动（2026-12-04，1.31.4-beta-110）

- 预览打开时在 document 捕获阶段监听 `wheel`，统一 `preventDefault()` + `stopPropagation()`，页面/写作区不会跟着滚。
- deltaY 归一化（行/页模式换算像素），累积 40px 切一项；220ms 节流避免一次滚轮连跳多张；关闭/打开重置累积。
- 首尾继续滚仍被拦截；切换仍走 `previewGo`，末尾可触发懒加载。
- 实测（1440×900，先滚到 scrollY=250）：打开 1/4，滚轮下 2/4、上 1/4，scrollY 始终 250；到 4/4 继续滚仍 250；关闭后面板外空隙滚轮 250→420，页面滚动恢复。

## 相册预览抽成共享脚本（2026-12-04，1.31.4-beta-111）

- 新增 `assets/sufm-preview.js`，编辑页（Editor\Assets）与 `/user/files`（Frontend\Tab）加载同一份；样式放 `assets/userfiles.css` 的 `.sufm-preview*`。
- React 柜体双击统一调用 `window.SUFMPreview.open({file,items,source,actions})`；用户中心 `actions=false`，编辑页 `actions=true`。
- 编辑页预览底部动作：插入正文（`sufm:editor-insert`）、设为/更换特色图或特色视频（`sufm:editor-featured`），执行后关闭预览回到编辑器。
- 预览保留滚轮/方向键/按钮/滑动切换、cursor 懒加载、视频切换与关闭暂停；旧编辑页引擎仅作脚本缺失时回落。
- 实测：编辑页 1/4→2/4 滚轮、插入正文落图、更换特色图、视频设为特色视频；`/user/files` 同一预览 1/4→2/4、动作数 0、页面 scrollY 601 不变；关闭视频 paused=true、src=null。

## 用户中心移动端预览验收（2026-12-05，1.31.4-beta-113）

- 390×844 触屏：原生 `dblclick` 会在两次轻点后触发，不再自造 touch 双击（自造会和原生重复，且第二次 tap 的 click 会立刻关掉刚打开的层）。
- 背景点击关闭加 350ms 保护：打开预览的那次 tap/click 不会把它关掉；之后点背景仍可关闭，按钮与 Esc 不受影响。
- 实测：overlay 390×844、`document.scrollWidth=390`、图片 359px、动作按钮 0、1/4 滑动到 2/4、关闭恢复；截图 `mobile-front-preview.png`。

## 移动端预览滑动修复（2026-12-05，1.31.4-beta-114）

- 原 `.sufm-preview` 只有 `overscroll-behavior`，横向滑动会被浏览器判成滚动手势并触发 `pointercancel`，业务层收不到 `pointerup`；合成 PointerEvent 能过，真实触摸不过。
- `.sufm-preview` 与 `.sufm-preview-body` 增加 `touch-action: none`，图片加 `-webkit-user-drag: none`。
- CDP `Input.dispatchTouchEvent` 实测：320→140 左滑 1/4→2/4，140→320 右滑回 1/4；页面 `scrollY=0`、预览未关闭、关闭按钮可用。

## 上传进度分阶段与云端状态（2026-12-05，1.31.4-beta-116~118）

- 旧实现把 `xhr.upload` 的 0..1 直接铺满整条进度，请求体发完后就停在 100%，而 PHP 落盘、缩略图和 S3 回写还在继续；S3 回写失败时 HTTP 仍是 200（附件保留本地、同步状态 failed），队列只知道成功。
- 前端进度：浏览器字节映射 2–55%；`upload.load`（请求体发完）进入 62%，定时器按指数逼近 94%（云端）/96%（本地）；响应返回后再到 100%。文案随阶段变化：`正在上传到服务器` → `正在写入云端` / `正在写入媒体库`，超过 16s/5s 提示较慢。
- 服务端：`Client_Policy` 增加 `cloud {enabled,configured,active}`；`Uploader` 返回 `storage {mode,status,message}`，读取 S3 `Sync_Status` 的 synced/failed/pending/unknown 与错误原因。
- 队列：云端成功显示「已写入云端并完成校验」；失败显示黄色警告「已保存到本地，云端回写失败：原因」，保留 7 秒；本地成功显示「已保存到本地媒体库」。S3 启用但未配置时提示配置不完整。
- 实测（38,995,914 bytes 视频，CDP 限速 8MB/s）：上传 2→53%，云端 62→72%，完成「已写入云端并完成校验」；关闭 S3 后上传显示 2→54%，写入媒体库 62%，完成「已保存到本地媒体库」；无效 bucket 上传 1.9KB 文本显示警告并带 S3 原因。测试文件 192–196 已删除（purged）、S3 配置已恢复 `text-demo`。

## 上传进度返回链安全审计（2026-12-05，1.31.4-beta-119）

- 新增的 `storage` 只是上传成功后的展示元数据，没有新增 REST 路由、写操作或用户可控 ID；上传路由仍是 `POST /sufm/v1/uploads`，权限 `can_use_files()`（前台入口开启 + 本人文件能力），Cookie 认证走 WordPress REST nonce。
- 浏览器上传进度只在前端计算，不发给服务端；服务端不读取、不信任客户端进度，无法借进度字段伪造上传结果。
- `storage.mode/status` 是服务端固定枚举；失败原因原先可能带 S3 bucket/endpoint/object key/内部路径，现在改为分类文案（拒绝访问/桶不存在/连接失败/配额/通用失败），原始错误只留在管理员同步中心。
- 前端 `storage.message`、`row.detail`、`row.error` 全部按 React 文本/属性渲染（`{label}`、`title`），柜体无 `dangerouslySetInnerHTML`/`innerHTML`/`insertAdjacentHTML`；消息长度前端截断 80 字符。
- 反射验证：AccessDenied/NoSuchBucket/timeout/未知错误均返回分类文案，不含 `http` 或 bucket 名；IDOR/越权：附件 ID 来自本次上传结果，不接受请求参数。

## 编辑页面板关闭按钮避让（2026-12-05，1.31.4-beta-120）

- 关闭按钮固定为 30×30、`right:10px`；此前 `.sufm-tabs` 右端没有避让，删除申请页签 right=771 与关闭按钮 left=749 重叠 22px。
- 编辑页专属：`.sufm-tabs` 增加 `padding-right:56px`（含 scroll padding），`.sufm-toolbar-view` 的右避让从 34px 提到 56px；不改用户中心。
- 实测 1440（面板 774）与 1360（面板 730）：页签 right 733/689，关闭 left 749/705，间距均 16px；点击关闭 hidden=true、body 焦点类移除，重新打开正常。

## 帖子编辑页复用与写作区优先布局（2026-12-05，1.31.4-beta-121~124）

- `Context` 原本已识别 `forum_post_edit`，但个别 BBS 重写/缓存环境不暴露该 query var；新增 `/posts-edit/` 路径兜底（尊重 `$zib_bbs->posts_edit_rewrite_slug`），并在 `SUFM_EDITOR.screen` 暴露 `article|posts`。
- 帖子页 focus：隐藏 `.sidebar` 参数区；把外层 `.container` 的 1400 限制/15px padding 和 `main` 宽度清掉，`.content-wrap` 以 `viewport - 2*EDGE` 居中；面板+写作区整体居中。
- 帖子页写作区优先：先按原始写作宽度保留，再缩面板（下限 620）；1440 实测面板 620 + 写作 772，1920 面板 828 + 写作 1044；文章页逻辑不变（774 + 618）。
- 面板 <700 加 `is-narrow`，解除共享 ≥1200 的 `flex-wrap:nowrap`，工具栏换行（新建文件夹不再被裁）。
- 拖动插入失效的根因是 `.sufm-editor-drop` 样式在当前分支丢失（旧工作副本仍在）：补回 fixed 投放层、`dragover/drop` 高亮和深色/减动效规则；图片拖动后 TinyMCE 正文落 `<img>`。
- 实测新帖 `/posts-edit/` 与临时帖子 `/posts-edit/264`（已删除）均可开面板、插入正文、设置特色图；关闭恢复主题 `.container/.content-wrap/.content-layout` 原始样式。

## 后台媒体库选图器复用共享柜体（2026-12-05，1.31.4-beta-125）

空间套餐图标（`files-zibll`）与奖池奖品图（`lottery-pools`）此前各用一份独立的 `MediaPicker`（812 行，自绘树/列表/分页，没有双击预览，按钮叫「插入」）。用户要求两处**直接复用文章编辑页的文件管理 React 卡片、双击预览与相册样式**，后台不要插入、只要选中，预览页的按钮改为「选中」。

**定案**

1. 选图器本体改为 `assets/ui/src/shared/cabinet/index.jsx` 的 `Cabinet surface="picker"`；两处后台页面直接渲染 `<Cabinet surface="picker">`，弹窗外壳、关闭与焦点循环由组件自己提供。`shared/MediaPicker.jsx` **彻底删除**，不保留第二个文件浏览器或包装层；用户中心、文章编辑页、帖子编辑页、后台两处从此是同一个组件的五个表面。
2. 后台选中回填附件云地址（`Media_Controller::item()` 的 `insert`，即 S3 改写后的 URL）；列表缩略图用本地副本（`thumb`），`List.jsx` 改成 `file.thumb || file.url`，前台行为不变。
3. `assets/sufm-preview.js` 按 `detail.mode` 出按钮：`editor` 保持「插入正文 / 特色图」，`picker` 只出「选中」并派发 `sufm:picker-select`；柜体监听后走 `onPick`。选图器预览只预览当前已加载页，不接跨页懒加载。
4. `createMediaApi` 补齐柜体契约：`title→name`、`insert→url`、`size→bytes`、分页 `pages→next`、文件夹树与面包屑、附件 id 与台账 id 映射；删除同时支持文件与文件夹。
5. `Media_Picker::strings()` 合并 `Tab::ui_strings()` 并覆盖「选中 / 删除」等后台语义；新增 `policy()` 让柜体的上传按钮与限额生效。两页 payload 的 `data.mediaPolicy` 下发。
6. 资源只在两个页面加载：`Page_Assets` 入队 `userfiles.css` 与 `sufm-preview.js`；弹窗壳与「取消/选中」条样式放 `assets/ui/components.css`，旧 `.mp-*` 样式与独立选图实现一并删除。
7. 窄屏：文件夹条限高滚动、底栏单行，390 下文件区从 86px 恢复到 278px；桌面 1180×820、5 列相册。
8. `Media_Controller` 增加 `archive` 筛选（zip/rar/gzip/7z/tar），后台柜体的「压缩包」页签不再是空筛选。
9. 右键菜单按 surface 生成：picker 的文件菜单首项是「选中」、不含「插入正文/特色图」；editor 仍含「插入正文/设为特色图」；用户中心无动作项。菜单宿主改为 `#sufm-picker-dialog`（picker）或 `#sufm-app`（前台/编辑页），修复了后台因找不到宿主而右键无菜单的问题。

**验证**

- demo（`1.31.4-beta-125`）：套餐页选图 → 相册网格（11 文件/3 文件夹）→ 双击视频预览（1/7，按钮「选中」）→ 选中回填 → 保存 → 刷新仍为所选 URL；奖池页选图 → 双击图片（3/7）→ 选中回填 `prize[image_url]` → 加草稿保存 → 刷新奖品行存在 → 删除测试奖品并保存清回。
- 编辑页 `/newposts/?edit=198`：双击图片预览仍为「插入正文 / 更换特色图」，点插入后 TinyMCE 正文 6011→6279 且含 `data-edit-file-id="195"`，撤销后回到 6011。
- 后台右键：套餐页与奖池页的文件菜单为「选中/打开/下载/复制链接/重命名/移动到/删除」，文件夹菜单与空白区菜单均可打开；「选中」实测回填并关闭弹窗。编辑页与帖子编辑页右键仍为「插入正文/设为特色图」，用户中心右键无动作项、预览 0 个动作按钮。
- 1440/390 均无页面横溢、console 0 error/warning；`composer test` / `phpstan` / `lint:strict` / `lint:compat` 与 `npm run build` 全过。

## 后台选图器补回容量并改为直删（2026-12-05，1.31.4-beta-126）

用户反馈后台选图器把「申请删除 / 容量显示 / 扩容 / 容量详情」藏掉了，并要求说明后台直删是否会影响前台。

**结论**：直删**不影响**前台。柜体一直按适配器分支：后台 `createMediaApi` 提供 `deleteFiles`，`useCabinet.deleteSelection()` 直接走 `POST media/delete`；前台 `createSufmApi` 没有该方法，继续提交删除申请。本次只补后台的确认弹窗与文案，前台的理由、引用确认、提交申请原样保留。

**改动**

1. 容量：新增 `media/summary` 与 `media/capacity`，由 `Media_Controller` 通过 `Controller::instance()` 复用同一份配额/明细序列化，绕过前台入口开关但保留 `upload_files` 门禁；适配器补 `summary()`/`capacity()`，工具栏恢复容量计、文件数、扩容、容量详情。扩容按钮打开 `zib_get_user_center_url('files')`，容量详情弹窗显示额度来源与到期。
2. 文案隔离：payload 新增 `data.mediaStrings`（`Media_Picker::strings()`），picker 不再与页面文案共用 `strings`；删除、批量删除在后台是「删除」，前台仍是「申请删除」。
3. 直删弹窗：`DeleteDialog` 增加 `direct` 模式（无理由、无引用勾选、无审核提示，按钮「删除」），仅 `surface=picker` 启用；批量栏删除标签改为读 `strings.batchDelete`，不再被静态「申请删除」覆盖。
4. 窄屏：容量计独占一行、去掉胶囊外框，390 下文件区由 63px 恢复到 152px；容量详情文案与文件数在窄屏也显示。

**验证**：后台摘要有 209 MB / 512 MB、90 个文件；容量详情显示 512 MB、208.8 MB 已用、303.2 MB 可用与 3 条来源；临时上传的 PNG 通过右键「删除」直删，请求 `POST media/delete` 200、列表移除并提示「已删除」；批量删除同样弹直删窗。前台用户中心与编辑页仍出现理由 textarea、引用 checkbox 和「提交申请」。1440/390 console 0 error/warning。

## 壳内切页缺样式：柜体资产必须随壳预载（2026-12-05，1.31.4-beta-127）

现象：从「文件空间 → 设置」等非媒体页点击「子比专属」，打开选图器是裸 DOM（无 `userfiles.css`），双击预览也没有灯箱脚本；整页刷新后恢复。用户问：不都是 React+REST，怎么还会出这种问题。

**根因**：客户端路由只替换 React 内容，**不会重新执行 PHP 的 `wp_enqueue_*()`**。`Page_Assets` 之前只对 `files-zibll` / `lottery-pools` 两个初始页面 id 入队 `userfiles.css` 与 `sufm-preview.js`；直接进入这两页时资源在文档里，从别的页签切过来则不在。`admin-app.js` 能渲染柜体结构，但没有柜体样式，于是看起来像坏掉。页面 CSS 早已通过 `App_Manifest::styles()` 全量预载，这两个文件是漏掉的 document-level 资产。

**定案**：`Page_Assets` 改为在 `App_Manifest::is_route( $page )` 为真时入队这两个资产，即所有壳路由预载、非壳页不加载；与「壳内切页不闪」的既有策略一致，新增壳路由无需再加白名单。代价是每个插件壳页多下载一份柜体样式和预览脚本，这是 SPA 的固定成本。

**验证**：从 `files&t=settings` 点「子比专属」不刷新，文档里已有 `userfiles.css` / `sufm-preview.js`，选图器样式、右键、容量、预览正常；壳内切到 `lottery-pools` 同样；直接整页进入两页仍正常；console 无 404/错误。

## 后台文件图标与前台统一（2026-12-05，1.31.4-beta-129）

现象：后台选图器的视频/文档/压缩包等文件显示为文字色块，前台用户中心/编辑页显示 `assets/file-icons/*.svg`。用户问为什么后台图标是自建的、不跟前台统一。

**根因两层**：

1. 后台两页的 `<Cabinet>` 没传 `icons`；`FileMark` 的兜底是 `.sufm-type` 文字牌，不是第二套 SVG 资源。
2. 只补 icons 还不够：`createMediaApi` 用 `item.title` 当文件名，而附件标题经常没有扩展名；`iconKey()` 先看扩展名再看 MIME，视频等 MIME 不在映射表里，仍会兜底。前台用的是带扩展名的 ledger 文件名。

**定案**：`Media_Picker::icons()` 复用 `Tab::ui_icons()` 下发 `data.mediaIcons`，两页传给 Cabinet；`Media_Controller` 的 item 新增 `filename`（本地路径/云端 URL basename），适配器用它作为 `name`（UI 的 `displayName()` 会去掉扩展名）。图标资源仍只有 `assets/file-icons/` 一套，没有新增/复制 SVG。未知扩展 `iconUrl()` 返回空，`.sufm-type` 兜底保留；上传策略只允许图片/PDF/纯文本/ZIP/MP4/MP3，正常入口不会产生未知扩展。

**验证**：后台 zibll/pools 与前台用户中心逐文件对比：视频→video.svg、文本→text.svg、压缩包→zip.svg、图片→缩略图，文字牌为 0；编辑页视频仍 video.svg。`iconKey('x.xyz')` 返回空、`iconUrl(...)` 返回空，兜底逻辑未动。

## 允许文件类型扩到 2026 主流集合（2026-12-05，1.31.4-beta-132）

用户反馈「上传与配额策略」的允许类型跟不上时代，尤其新视频容器没有覆盖。核对 [MDN 容器格式](https://developer.mozilla.org/en-US/docs/Web/Media/Guides/Formats/Containers)、[caniuse AVIF](https://caniuse.com/avif) / [HEIF](https://caniuse.com/heif) 和站点 WordPress 7.1.5 的 `wp_get_mime_types()` 后，扩为 **45 项 / 61 个扩展名 / 5 组**；默认开启 35 项，旧站已存的白名单不自动改，管理员保存后生效。

**新增类型**

- 图片：AVIF、HEIC、HEIF、TIFF、BMP、ICO（JPEG 同时接受 jpg/jpeg/jpe）。
- 视频：WebM、MKV、MOV、OGV、AVI、MPEG、3GP、WMV、FLV（MP4 同时接受 m4v）；AV1/HEVC/ProRes 是编码而不是容器，已由 MP4/WebM/MKV/MOV 覆盖，不新增假的 `.av1` 扩展名。
- 音频：FLAC、OGG/Opus、WAV、AAC、WMA、MKA（MP3 同时接受 m4a/m4b，WordPress 将 m4a 归到 `audio/mpeg`）。
- 文档：DOC、DOCX、XLS、XLSX、PPT、PPTX、ODT、ODS、ODP、RTF、CSV。
- 压缩包：7Z、RAR、TAR、GZ。

**没有纳入**：JPEG XL（WordPress 无 MIME 映射，浏览器支持仍分裂）、SVG/HTML/JS/PHP（`Settings::is_allowed_type()` 明确拦截）、PSD（WP 返回 `application/octet-stream`，放行等于打开任意二进制）、TS/M2TS 与 raw Opus/AIFF（WP 7.1.5 无核心 MIME）。这符合「服务端能可靠识别才放开」的边界。

**单一来源**：MIME→扩展名表、标签、默认集合、分组全部在 `Settings`（`MIME_EXTENSIONS` / `type_labels()` / `DEFAULT_ALLOWED_TYPES` / `type_group()`）。`Client_Policy::extensions_for()` 与 `Uploader::mime_map()` 直接从它派生；`Settings_Cards` 把 `group` 下发给策略卡，React 按 图片/视频/音频/文档/压缩包 分组渲染。一个 MIME 可以有多个扩展名，之前的单扩展名映射已删除。

**图标**：AVIF 补了 `assets/file-icons/avif.svg`（vscode-icons，MIT）；其余新格式复用已有类别图标（video/audio/image/word/excel/powerpoint/zip/csv/text），没有为每个容器复制一张品牌 logo。61 个扩展名逐一跑 `iconKey()`，0 缺失；未知扩展仍回落到文字 chip。

**验证**：demo 设置页 45 个复选框、5 组，保存 44 项（BMP 故意留空）后刷新保持；上传 WebM/MKV/FLAC 均 200，AVIF 200 但被既有图片管线转成 WebP；BMP 与 SVG 均 415；文件柜里 WebM/MKV 显示 video.svg、FLAC 显示 audio.svg。390 宽无横向溢出（类型区 322px、2 列），1440 用 3 列。`composer test` 1131 通过、PHPStan/PHPCS/PHPCompatibility 与 build 全过。

## 子比上传权限并入插件卡片（2026-12-05，1.31.4-beta-133）

用户要求把子比「功能权限 / 上传权限」收进插件「上传与配额策略」，启用子比时显示，保存一次同时写两边；子比专属项由插件保存覆盖主题，并把插件更宽的允许类型自动转成主题认可的格式。

**纳入范围**：默认角色/管理员两档的图片、视频、其他文件大小（MB），图片批量上限，以及「文件柜也遵守子比角色大小」开关。主题的自定义角色大小行保留不动；格式规则只做一套全局规则（`type=all`），因为插件允许类型是全局的。主题频率沿用原来的「主题上传限制」字段并继续回写。

**格式转换**：`Zibll_Upload_Compat::format_rows()` 从 `Settings::extensions_map()` 生成 `扩展名=MIME` 的 allow，并把 WordPress 核心 MIME 里插件不允许的类型生成 prohibit；`image/svg+xml`、HTML、JS、PHP 额外显式写进 prohibit，即使第三方把它们加进 upload_mimes 也优先禁止。保存后主题的旧 `upload_file_mimes`（包括管理员 SVG 例外）被整体替换。

**安全边界**：插件柜体仍先走自己的 `Settings::is_allowed_type()`；主题格式规则只是外层收紧，不允许扩大插件。主题对同一角色取「默认值 + 符合条件的角色值」的最大值，所以管理员填得比默认小不会降低上限，界面已写明。

**跟随大小**：`Settings.zibll_follow_sizes` 默认 true。开启时 `Uploader` 取 `min(插件 max_file_bytes, 子比角色类型上限)`，超限返回 413 并保留服务端具体原因（例如「子比主题限制该类型最大 5 MB」）；关闭时只把大小写进主题，文件柜仍按插件上限。

**代码**：`src/UserFiles/Services/Zibll_Upload_Compat.php` 负责读/写/格式转换/角色上限；`Settings_Cards` 负责卡片的 zibll 数据和保存顺序；`Uploader` 增加 413 检查与主题格式/大小错误映射；`policy.jsx` + `files.css` 渲染兼容区。

**验证**：demo 保存 5/31/32、21/2049/2050、批量 8 后主题 `zibll_options` 同步、刷新回显；格式函数在管理员侧 SVG/BMP/PHP 拒绝、WebM/AVIF 通过；跟随开启时 5.8MB 图 413 且提示具体上限，关闭后同文件 200（随后删除）；演示值已恢复 3/30/30、20/2048/2048、批量 6，follow=true。

## 文件柜删除弹窗：右键遵循多选 + 列表间距（2026-12-05，1.31.4-beta-134）

问题：前台用户中心 Ctrl/Shift 多选 8 个文件后右键「申请删除」，弹窗只列鼠标所在 1 个；后台选图器同样。根因是 `fileMenu`/`folderMenu` 的删除动作无条件 `selectOnly(id)` 并固定 `count:1`。

修复：新增 `openDelete(kind,id)`：目标已在当前选择中时保留 `state.selection + state.folderSelection`，否则才单选；弹窗的 `deleteItems()` 本来就按选择集合取名称，因此数据和最终 `deleteSelection()` 自动一致。批量栏路径未改。

样式：`.sufm-detail-list` 增加 220px 最大高度、纵向滚动、10px 行内边距、1.6 行高、长名称 `overflow-wrap:anywhere`；新增 `.sufm-detail-summary` 显示「待删除内容 / 共 N 项」。1440 实测弹窗 440px、列表 396px、8 项滚动；390 实测弹窗 366px、列表 330px，均无横向溢出。

验证：前台 8 项右键列出 8 项；未选项右键回落 1 项；文件+文件夹混合多选列出 4 项；后台上传 3 个测试文件后多选直删，列表 14→11、弹窗关闭、提示「已删除」，测试文件已删。

## 两处图片选图器加页面级 MIME 保险（2026-12-05，1.31.4-beta-135）

空间套餐图标（`zibll/plans.jsx`）与奖池奖品图（`lottery-pools/app.jsx`）都只需要图片，但共享 Cabinet 原本对任何 MIME 都显示右键「选中」，底部按钮也会亮。

给 Cabinet 增加页面级 `pickMimePrefixes` prop：两个页面传 `['image/']`；共享默认 `null`，不限制。`pickedFiles`、`pick()`、右键 `pick` 项都走同一个 `isPickable()`，因此非图片（视频/文档/音频/压缩包）即使被 Ctrl 选中，也不会进入回传，底部按钮保持禁用，右键菜单不出现「选中」。混合选择时只回传图片，避免把图片和视频一起写入。

验证：空间套餐页选视频后按钮禁用、右键菜单无「选中」；再 Ctrl 加选 webp 后按钮启用，右键菜单有「选中」，回填 URL 为 `.webp`。奖池页同样操作通过，回填 `prize[image_url]`。其余 surface 没有传该 prop，行为不变。

没有把 MIME 判断写进共享组件或按 URL/页面路径分支；未来需要文档/视频的页面传自己的前缀即可。

## 抽奖前台：展示与抽奖同源，结算前不剧透（2026-12-06，1.31.4-beta-146）

用户反馈三件事：大转盘指针停在「谢谢参与」但实际中了余额红包；转盘/刮刮乐的「今日免费机会」抽完不减少，只有顶部「当前玩法剩余」在变；中奖记录在结算弹窗出现前就露出奖品。

**指针错位**：后台已把三个玩法收进一张共享奖池，按 `pool_items.audience` 区分 wheel/scratch；抽奖快照也从共享奖池生成。但 `Prizes::active()` 仍读旧的分游戏奖池，前台转盘渲染的是一套奖品，抽奖结果却是另一套；中奖的 `catalog_id` 不在转盘里，前端按名字也找不到，最后回落到索引 0，于是永远停在「谢谢参与」。修复是让 `active()` 先读共享奖池并按 `audience` 过滤，共享池为空时才回落到旧分游戏池；新增的 `LotteryRepositoriesTest` 同时覆盖共享读与回落。原则：**前台展示必须与抽奖读同一条共享奖池（抽奖快照由它生成）**，不要再从 `p.game='wheel'/'scratch'` 直接读旧池。

**免费次数不刷新**：卡片里的 `cost_notes` 原本是服务端渲染的静态文案，抽奖后只更新了 `usages` 数字，没重算文案；旧前端是在 draw 回包里带 `usage` 再改写 DOM。现在 draw 响应增加 `cost_notes`（用抽奖后的 `usages` 重算），React 的 `applyDraw()` 合并进 state，卡片文案、顶部剩余、`data-free-left-value` 一起更新；`State::cost_notes()` 因此改为 public。

**提前剧透**：`applyDraw()` 原来立刻把 `record` 插进「我的中奖记录」并把顶部资产更新到「扣费 + 奖品」的最终值，动画还没停、弹窗还没开，积分/余额和奖品名已经露了。现在 draw 响应除了最终 `assets` 还带一个 `assets_at_cost`（服务端在扣费后、发奖前取的真实快照）：`applyDraw()` 只先应用这份扣费快照，顶部立刻显示消费后的积分/余额；`animationDone()`（转盘停稳 / 刮刮乐揭晓 / 跳过动画）再把最终 `assets` 和 `record` 同一次提交，顶部与「我的中奖记录」一起刷新。剩余次数、免费文案不涉及奖品，仍即时更新；重复回放按 `record.id` 去重。回放响应没有 `assets_at_cost` 时，顶部保持原值，等弹窗出现再应用最终资产。

验证：demo 前台 5 个转盘扇区与共享池一致；两次转盘分别中 `余额红包`（`catalog_id=22`）与 `谢谢参与（积分 10）`（`21`），`data-turn` 反算索引分别为 1 / 0，与中奖目录一致，指针截图落在对应扇区；`cost_notes` 同步刷新。付费抽奖实测（成本 10 积分、奖品 10 积分）：动画期间顶部 `898 → 888`、记录仍是 `68`；`result_open` 时顶部回到 `898`、记录同时变为 `69` 且弹窗打开，`assets_at_cost` 与最终 `assets` 均由服务端下发。`composer test` 1156 通过，PHPStan/PHPCS/PHPCompatibility、`node --check` 全过。

## 骰子棋子动画：Web Animations 必须带当前 transform（2026-12-06，1.31.4-beta-146）

用户反馈大富翁骰子的棋子动画「非常诡异」，并明确要求后台「活动与规则 → 玩法动画设置」里的每个值都要和前台一一对应。

**根因**：从旧 `lottery.js` 迁到 React 时，`animateTokenStep()` 的 keyframes 从 `current + ' translate3d(dx,dy,0)'` 退化成裸的 `translate3d(dx,dy,0)`。Web Animations 默认 `composite:replace`，动画一开始就覆盖了棋子的内联 `transform`，于是**每一步都先跳到棋盘左上角，再飞向目标格**；实测 trace 里 token 的 x 出现负值（-173px），keyframes 第一帧是 `translate3d(0,0,0)`。修复为每一帧都拼上 `token.style.transform || 'translate3d(0,0,0)'`，并把旧实现的 0.5 / 0.86 回弹帧、teleport 渐隐帧一并还原。

**设置对齐**：顺带补齐三处「后台有字段、前台没消费」的漂移：`diceJumpStyle='none'` 现在和旧版一样跳过棋子补间（仍保留骰子滚动与最终落点）；`diceMinStepDuration` 进入 `stepDuration` 的下限计算；`fallbackTimeout` 用于轮盘、刮刮乐和骰子的兜底定时器，不再硬编码 +1200/+300。`scratchStyle='none'` 也改为立即揭晓，不再走淡出。

**终点**：`Settlement_Service` 的 board 结果补了 `reached_end`，`DicePanel` 先停在落点格展示结算弹窗，380ms 后再用 teleport 回起点；之前缺这个字段导致落点直接被 `final_position=0` 覆盖，看起来像瞬移。

验证：修复前首帧 keyframes `translate3d(0px,0px,0px)`，token x 最小 -173px；修复后首帧为 `translate3d(615.5px,239.2px,0px) translate3d(0,0,0)`，token 全程在棋盘内，落点/回起点按 `reached_end` 先展示后回退。后台把「骰子跳动样式」改为「无动画」保存后，draw 期间 token 动画数为 0；恢复「轻跳」后 draw 1.6s 正常开弹窗。`composer test` 1156 通过，PHPStan/PHPCS/PHPCompatibility、`node --check` 全过。

## 前台骰子改 3D 立方体、概率卡两列（2026-12-06，1.31.4-beta-147）

用户要求「实时有效概率」只展示幸运大转盘/刮刮乐两列（大富翁没有可展示的概率），并嫌原来的骰子只是一个数字方块、动画太素。

**概率卡**：`State::probabilities()` 本来就只产出 wheel/scratch，三列是 CSS 写死的；`app.jsx` 再显式过滤 wheel/scratch，CSS 改成 `repeat(2,minmax(0,1fr))`，≤700px 单列。1440 实测两列各 651px、390 实测 336px 单列，`scrollWidth == innerWidth`。

**骰子**：参考纯 CSS 3D 骰子方案（[react-roll-the-dice](https://socket.dev/npm/package/react-roll-the-dice)、[FSCSS 3D cube](https://dev.to/fscss/pure-css-3d-dice-cube-module-fscss-34gg#comments#1)、[CSS3 & Flexbox pips](https://codepen.io/shug0/pen/XJJGeW/right#1)）后**没有引入 Three.js/Three 依赖**（为一个骰子增加数百 KB 不划算），而是在 `dice.jsx` 里手写 6 面 CSS 立方体：3×3 pip 网格、象牙渐变、内阴影/高光、地面投影、`perspective + preserve-3d`。JS 只负责把最终点数映射到面朝向，并用 Web Animations 做一次带额外整圈的翻滚，时长直接用后台「骰子滚动时长」；最终落在 `dice` 点数对应的面。`animation.enabled`/减少动态效果时直接显示结果；`diceJumpStyle='none'` 仍按旧版只跳过棋子补间。

**验证**：强制 1–6 六个面逐一截图，pip 数分别 1/2/3/4/5/6，无错位；真实抽奖 dice=2 最终停在 2 点，`aria-label="骰子：2"`，翻滚中 `getAnimations()` 为 1、结束后为 0。1440/390 均无横向溢出。`composer test` 1156 通过，PHPStan/PHPCS/PHPCompatibility、`node --check`、`git diff --check` 全过。

## 棋盘移动/传送触发落点格效果（2026-12-06，1.31.4-beta-148）

用户实测：从起点掷出 4，落在第 4 格「前进 2 格」，棋子走到第 6 格「红包 0.20」，但结算发的是「谢谢参与」，0.20 元没到账。

**根因**：`Board_Simulator::resolve_effects()` 沿用旧插件「移动不触发目标格」的 one-hop 设计，处理完 move/teleport 就 `break`，所以只记录了第 4 格的 move 事件；第 6 格的 `reward_balance` 从未进入事件链。`Settlement_Service::settle_dice()` 的奖励循环只扫事件，自然拿到 `none`，尽管 `final_position` 已经是 6。

**定案**：move/teleport 后不再 `break`，改为 `continue` 处理落点格；`visited` 与 `EVENT_CEILING`/`MAX_EVENTS` 继续负责环路与长链保护。旧插件「不触发」的行为被用户明确否决；现在落点奖励（以及连续移动/传送）会按事件链结算。

**验证**：demo 实际 24 格棋盘，`move(0,4)` → `resolve_effects(4)` 返回 `events=[move(4,前进 2 格), reward_balance(6,红包 0.20)]`，`final_position=6`；测试改名为 `test_effects_trigger_the_move_destination` 并新增 `test_effects_stop_on_a_cycle`；`composer test` 1157 通过，PHPStan/PHPCS 全过。历史请求 84 已按旧逻辑结算，不会自动回填。

## 优惠码类奖品从主题 password 发码（2026-12-06，1.31.4-beta-149）

用户测试刮刮乐时出现一条「主题卡密库存分配失败」的失败记录（请求 48，`fda4039f…`，成本 0，未扣费）。排查发现：命中的是 `coupon`（优惠码）类奖品，而子比主题把优惠码存在 `wp_zibpay_card_password.password`，`card` 字段本来就是空的；`assign_card()` 却和 `zib_card_pass` 共用 `empty($card->card)` 校验，于是 `card` 为空直接报错。事务回滚后优惠码库存没有被消耗，但那一次没有发奖。

**定案**：`coupon` 与 `zib_card_pass` 分开校验/发码——优惠码要求 `password` 非空，返回 `status=coupon_ready`，payload 提供 `coupon_code`（同时补 `code`/`password` 兼容旧读法）、`card_name`、`discount`、`expire_time`；卡密仍要求 `card` 非空、`status=card_ready`。`enrich_items()` 也把优惠码纳入主题库存计数，避免发完还继续命中。

验证：demo 真实优惠码行在事务内走 `assign_card()`，返回 `coupon_ready`、`coupon_code=JSEthHpD`、`card_name=抽奖大促`、`discount={multiply,0.85}`，随后 ROLLBACK，优惠码行恢复为未领取；新增 `test_coupon_award_uses_theme_password`。`composer test` 1158 通过，PHPStan/PHPCS/PHPCompatibility 全过。历史失败记录 48 不回填；后续优惠码会显示可复制的优惠码而不是「分配失败」。

## 前台三玩法统一「左舞台 / 右信息」+ 纯 CSS 骰子（2026-12-06，1.31.4-beta-150）

用户要求三个玩法都沿用幸运大转盘的布局：左边放轮盘/刮刮卡/棋盘，右边统一放玩法名、说明、消耗与主按钮；骰子不要现成库，自己设计 CSS 动画，颜色要和子比主题（页面橙/朱砂令牌）高耦合。

**布局**：新增 `.sakura-lottery-game-layout`（`minmax(0,1.12fr) / minmax(320px,.88fr)`）与 `.sakura-lottery-game-stage`。转盘保留 `.sakura-lottery-wheel-stage`；刮刮乐改为左 `.sakura-lottery-scratch-stage`（卡片限宽 520px）、右 `.sakura-lottery-game-side`；骰子改为左 `.sakura-lottery-board-stage`、右 `.sakura-lottery-game-side`。右侧统一顺序：eyebrow/标题/说明 → `CostNote` → 主按钮 → 各玩法附加信息（转盘奖池、刮刮乐剩余/可能奖品/直接揭晓、骰子位置/圈数/棋盘/骰子）。≤1180px 单列，≤700px 收紧 stage padding；1440 下三页均为 767/603 两列，390 下单列且无横向溢出。

**骰子**：不再用 Web Animations 生成关键帧，改为 CSS `@keyframes sakura-lottery-die-tumble`（720°/1080°/360° 结束回零，`both` 保持），时长由后台「骰子滚动时长」写入 `--sakura-lottery-die-duration`；内层立方体只负责中奖面的朝向。颜色全部取自页面已有令牌：`--sakura-lottery-orange` 做 pips/描边/地面投影，象牙底保留；减少动态效果或关闭动画时直接显示结果。

**顺带修复**：CSS 里上次追加时留下了字面量 `\n`，使下一条选择器被解析成 `n .sakura-lottery-game-layout`（以及页面宽度规则也失效）。改成真实换行后布局规则才生效。

验证：1440 三玩法均为左舞台/右信息两列；390 单列、`scrollWidth==innerWidth`；骰子实测 `getComputedStyle(tumbler).animationName=sakura-lottery-die-tumble`、时长 0.9s、结束 `none`、结果面 2 点且 aria 标签一致，过程中无 Web Animations 动画。`composer test` 1158 通过，PHPStan/PHPCS/PHPCompatibility、`node --check` 全过。

## 前台右栏收窄，骰子状态与骰子并排（2026-12-06，1.31.4-beta-151）

上一版统一成「左舞台 / 右信息」后右栏 603px，用户觉得太空，尤其骰子右侧只有三行状态和一颗骰子。按玩法分别收窄：转盘 400px、刮刮乐 360px、骰子 340px（`--sakura-lottery-side-width`），左侧舞台随之变宽；侧栏 padding 30/34 收到 28/24，≤700px 20/16。

骰子信息区改成 2 列 3 行的 grid：左列「当前位置 / 已完成圈数 / 当前棋盘」，右列骰子跨 3 行（112px，移动端 88px），不再把骰子单独堆在状态下面。实测 1440：转盘 970/400、刮刮乐 1010/360、骰子 1030/340；骰子面板高度 610 → 509，三行状态各 53px、骰子与三行垂直居中；390 单列、`scrollWidth==innerWidth`，骰子 88px，无溢出。

验证：三玩法 1440/390 截图通过，console 0 error；`composer test` 1158 通过，PHPStan/PHPCS/PHPCompatibility、`node --check` 全过。

## 用户中心抽奖入口收敛为一个「抽奖中心」页签（2026-12-06，1.31.4-beta-152）

生产旧插件在子比用户中心「我的服务」里加两个按钮（抽奖记录 / 我的奖品），各自开一个 tab，两份列表的查询与行样式几乎重复。本次按用户要求收敛为一个入口：`Zibll\Lottery\Frontend\Center` 用 `zib_user_center_page_sidebar_button_1_args` 加一个「抽奖中心」按钮，用 `user_ctnter_main_tabs_array` + `main_user_tab_content_lottery` 加一个 `lottery` tab；tab 内部只保留「全部记录 / 中奖记录」两个视图，共用一份行渲染。

**为什么仍用 PHP 首屏 + 小 JS，而不是 React 岛**：这个页签的内容是只读列表加一个领取表单，不需要动画或复杂状态；PHP 首屏能直接输出两份第一页，不会出现骨架屏，也不依赖前端渲染成功。主题的用户中心 tab 在首次点击时用 AJAX 拉整页并只取 `.ajax-item`，`<script>` 会被剥离，所以真正的交互脚本必须在用户中心页本身加载；分页、复制、领取三个动作写成事件委托的小脚本（约 12 KB）即可，不把 `/lucky` 的 80 KB gzip 游戏 bundle 带进用户中心，也不在同一个页面再加载一份 React。类型格式化只保留在 `Center::format_row()` / `row_html()` 一处，REST 分页 `lottery/center/rows` 复用同一份 HTML，新增奖品种类或状态文案不会出现两套。

**入口闭环**：`/lucky` 页「我的中奖记录」的「查看全部 ›」之前是空链接（`view_url` 为空），现在指向 `zib_get_user_center_url('lottery')`，抽奖页与用户中心互跳。

**奖品种类**：行按 `points` / `balance` / `zib_card_pass` / `coupon` / `physical` / `virtual` / `none` 分色分图标；积分与余额把金额放在主标题旁，卡密显示卡号与密码两个可复制字段，优惠券显示 `coupon_code` 与有效期，实物在 `pending_claim` / `claim_submitted` 时给出领取或修改领取信息按钮，虚拟奖品明确「待人工发放」。`none` 统一显示「谢谢参与 / 未中奖」，不再沿用旧的「已发放」。`Labels` 成为 `/lucky` 与用户中心共用的游戏、奖品类型与状态文案来源。

**移动端**：主题在移动端把用户中心内容放进右侧抽屉，并在视口右侧固定一条浮动按钮；页签在 ≤700px 时给列表、面板头与 hero 留出右侧安全间距，避免「加载更多 / 复制 / 修改领取信息」被浮动条覆盖；「我的服务」卡片的四项图标也通过 `slc-has-lottery`（`:has` 不可用时的 JS 兜底）让出 34px。移动端抽屉标题已经显示「抽奖中心」，hero 内重复的 `h2` 在抽屉内隐藏。

**验证**：demo 登录态 1440/390、明/暗主题：用户中心点击「抽奖中心」经 AJAX 载入，两份首屏列表、切换、加载更多（10→20→40，末页替换为「已显示全部 40 条记录」）、复制反馈、实物领取提交与行状态/统计即时更新均通过；`scrollWidth == innerWidth`；console 0 error。清空记录的 `uc-empty` 用户看到空态。`composer test` 1173 通过（新增 `LotteryCenterTest` 13 例与 `Requests` 计数/分页断言），PHPStan、PHPCS、PHPCompatibility、`node --check` 全过。生产旧插件未改动，只读取了其 `class-zse-lottery-frontend.php` 的用户中心实现与 CSS。

## 抽奖中心增加高价值奖品入口与类型筛选（2026-12-06，1.31.4-beta-153）

上一版的「全部记录 / 中奖记录」都是纯时间倒序：积分、余额每次都有，卡密、优惠券、实物、虚拟奖品中奖率低，用户打开抽奖中心时这些真正需要复制或填地址的奖品已经被大量积分/余额记录推到很后面，甚至在「中奖记录」的前几页看不到。仅靠一个筛选按钮仍然要用户先意识到「有东西被淹了」，所以这一版做两层入口：

1. **首屏 spotlight**：`Center::build()` 用 `user_record_type_counts()` 的 `GROUP BY prize_type` 结果算出非自动奖品数量（`zib_card_pass` + `coupon` + `physical` + `virtual`），在 hero 与记录面板之间显示「我的高价值奖品」条：按类型列出数量（卡密 / 优惠券 / 实物 / 虚拟），有待领取实物时再带一个「待领取 N 件」徽标。整条是一个按钮，点击切到「中奖记录」并套用 `high` 筛选，不需要用户自己找筛选。
2. **中奖记录类型筛选**：`Center::FILTERS` 固定 `all` / `high` / 六种奖品类型；筛选条只显示数量大于 0 的类型，全部与高价值排在最前，积分/余额放在最后。筛选走 `GET /lottery/center/rows?view=wins&filter=...`，`Requests::user_records()` 在原有中奖状态集合上追加 `prize_type IN (...)` 或 `prize_type=%s`，仍然只查一页，不把全部记录拉到前端过滤。筛选后的分页、复制、领取都复用同一份 HTML 与事件委托，空结果显示「没有符合条件的奖品」。
- 计数口径与列表统一由 `Requests::user_record_type_counts()` 提供；它和 `user_record_stats()` 共用同一份中奖状态 SQL（`Requests::WIN_STATUS_SQL`），避免徽标数量与筛选结果对不上。
- 筛选值在 `Center::normalize_filter()` 白名单收敛；`view=all` 强制忽略 filter，避免「全部记录」被误筛。
- 移动端筛选条从横向滚动改为换行，所有类型直接可见；spotlight 在 ≤700px 隐藏「查看奖品」文字但整条仍可点，副文案允许换行，避免「卡密/优惠券/实物/虚拟」被截断。

验证：demo 临时插入卡密、优惠券、实物（待领取/待发货）、虚拟奖品与积分/余额混合记录，1440/390、明/暗主题下 spotlight 数量、`high` 筛选、单类型筛选、筛选内加载更多（积分 10→17）、空态与 console 0 error 均通过；测试记录已清理。`composer test` 1175 通过（`LotteryRepositoriesTest` 新增类型计数与筛选 SQL 断言），PHPStan/PHPCS/PHPCompatibility、`node --check` 全过。生产未改动。

## 抽奖中心改用后台同款分页并压查询（2026-12-07，1.31.4-beta-154）

「加载更多」在长列表上既不像插件后台，也不方便回到某一页。这一版把用户中心「抽奖中心」的两个列表都换成后台同款分页：每页 `10 / 20 / 30` 三档，默认 10；左侧「每页」档位、中间「显示 1–10 条 · 共 65 条」、右侧「‹ 1 / 7 ›」。当前档位和当前页都用主题强调色的渐变按下态，未选中态是 34px 高、10px 圆角、带 1px 边框与浅投影的按钮；≤700px 改为两行（档位与翻页一行、摘要一行），≤380px 再叠成三行。分页由 `Center::pager_html()` 服务端渲染，REST 同时返回 `pager_html`，前端只替换列表和分页槽。

**查询收敛**：
- 分页请求原来每页跑 `user_record_stats()` + `user_record_type_counts()` + `user_records()` 三条查询（前两条只是为了算 total）。现在 `Requests::count_user_records()` 和 `user_records()` 共用 `record_where()` 生成同一段 WHERE，分页只跑 **COUNT + LIMIT 两条**；筛选/中奖状态条件不会在计数与列表之间漂移。
- 首屏原来统计与类型计数各扫一遍；现在 `user_record_summary()` 用一条 `GROUP BY prize_type,award_status` 同时得到 draws / wins / pending / types，首屏从 4 条降到 3 条（summary + 两个首屏列表）。`user_record_stats()` 与 `user_record_type_counts()` 保留为 summary 的薄包装，避免旧调用方失效。
- `requests` 表增加 `user_type_status (user_id, prize_type, award_status)` 与 `user_award_created (user_id, award_status, created_at)` 两个索引，Schema 版本 2.5.0 → 2.6.0。`EXPLAIN` 验证 summary 走 `user_type_status` 且 `Using index`，类型筛选也命中该索引；全量列表继续走 `user_created`。

**前端收敛**：分页用 document 级事件委托；`loadPage()` 每次只替换 `[data-slc-list]` 与 `[data-slc-pager-slot]` 两个槽，不重绘 hero、统计、筛选条。每个 root 维护一个 `AbortController`，翻页/换档/换筛选时取消上一请求；请求期间列表和分页槽加 `is-busy`，不会出现旧响应覆盖新页面。每页切换、翻页成功后把面板滚到顶部（`scroll-margin-top: 90px` 避开吸顶导航），筛选变化保持当前页大小。

验证：demo 1440 / 1024 / 390 / 320、明暗主题；全部 65 条（10/20/30 → 7/4/3 页）、中奖 36 条（10 → 4 页）、`points` 筛选 17 条，翻页与换档、筛选状态保持、最后页 5 条、`page=999` 夹到末页、`per_page=50` 回落 10 均通过；console 0 error。`composer test` 1177 通过（新增分页 markup 2 例、类型计数与 COUNT 断言），PHPStan/PHPCS/PHPCompatibility、`node --check`、`git diff --check` 全过。生产未改动。

## 抽奖前台按请求去重并削减查询（2026-12-07，1.31.4-beta-155）

Query Monitor 在 `/lucky/` 上报告 2 次相同查询：`SELECT CAST(other AS CHAR) ... FROM wp_zibpay_card_password WHERE type='points_exchange' AND status='0' AND CAST(other AS CHAR) IN ('choujiang-jifen')`，调用者是 `Wp_Theme_Assets::card_counts()`。原因是 `State::prizes()` 对每个奖池玩法各调一次 `Prizes::active()`，而轮盘与刮刮乐都在同一批卡密奖品上求余量：同一张主题表被数了两遍。顺着这条线做了一轮「一个请求不重复读同一份数据」的收敛。

**阅读模型去重（按请求，不跨请求）**
- `Wp_Theme_Assets::card_counts()` 按 `类型 + 排好序的 key 集合` 做请求级记忆；`flush_card_counts()` 在 `Prizes::claim_card()` 领走一张卡后清空，避免同一请求里「领完再读」拿到领取前的数量。故意用实例属性而不是 static：同一进程（wp-cli 常驻、队列循环）里 static 会跨请求残留。
- `Prizes::active_many()` 用一条查询取 `audience IN ('both', 玩法…)` 的共享奖池，再在 PHP 里按 audience 拆给各玩法；没有共享项的旧站仍回落到原「每玩法一条」的兼容路径。卡密余量在 `active_many()` 里跨玩法只算一次。
- `Snapshots::current()` 请求级记忆；`insert()` / `activate()` 主动 `forget()`。抽奖请求里控制器与抽奖服务原来各查一次当前快照。
- `Pools::table_exists()` 先用 `Schema::VERSION_OPTION` 判断（`get_option` 走 alloptions，零查询），只有版本对不上才回落到 `SHOW TABLES`——安装没跑完的站点仍会被真实探测拦住。
- `Requests::recent_for_user()` 第 1 页返回行数不足 `per_page` 时直接以行数当 total，省掉每次前台访问的 `COUNT(*)`；满页时才查总数（可能还有下一页）。

**读模型进对象缓存**
- `Board_Service::data()` 的三条读（campaign / board / board_tiles）是后台配置，只有 `save()` 会改；结果进 `wp_cache`（组 `sakura_lottery`，key `board_data`，600 秒兜底 TTL），`save()` 提交后 `flush()`。`Lifecycle::install()/maybe_install()/uninstall()` 也会 `Board_Service::flush_cached()`，避免重建活动后缓存里还指向旧 `campaign_id`。抽奖结算读棋盘走仓库原始查询，不经过这层缓存，事务里看到的永远是库里当前值。
- 已验证失效链路：改库里的格子名后 `data()` 仍是旧值，`flush_cached()` 后立刻读到新值。

**首屏少一个 REST 往返**
- `State::build()` 增加 `served_at`（毫秒时间戳）。前台岛挂载时若 `Date.now() - served_at` 在 30 秒内就跳过 `GET /lottery/config`：刚渲染出来的 payload 与 config 返回的是同一份数据，这次请求白白重跑一遍 WordPress 引导。`served_at` 缺失、时间倒退、页面来自 bfcache/整页缓存（年龄 ≥30 秒）时仍照旧拉取；403 nonce 重试路径完全不变。
- 抽奖响应不再回查一次请求行：`Settlement_Service::settle()`／`settle_dice()` 把刚写入的字段合并回传入的锁定行，随结果返回 `request`，`Draw_Controller` 直接使用（`$out['request']` 缺失时仍回落到 `find_by_uuid()`）。

**React 侧**
- `strings` 用 `useMemo` 稳定引用；首屏以下的记录、规则、奖品展示、概率公示拆成 `memo` 组件，toast / phase / 切换玩法不再重渲染它们；奖品图补 `decoding="async"`。
- 这四张卡再加 `content-visibility: auto` + `contain-intrinsic-size: auto <估算高度>`：离屏时跳过布局与绘制。demo 实测 1440 宽度下四张卡渲染前后高度一致（300 / 300 / 241 / 327），页面总高 2060 → 2060，没有滚动条抖动。

**验证**（demo.example.com，1.31.4-beta-155，全量 rsync 后预热一次再计数）
- `/lucky/` 登录态：查询 15 → 9 条（插件自己的 12 → 7），重复查询 2 → 0；匿名：9 → 3。Query Monitor 的「重复查询」面板整个消失。
- 抽奖 `POST /lottery/draw`：快照 JOIN 2 → 1、请求行回查 2 → 1；剩下的重复项都是结构性重复（注册事务与结算事务各一次 START/COMMIT、两处 `FOR UPDATE` 锁、两个事件各一次 `MAX(event_seq)`），不是漏改。
- 浏览器无 `/lottery/*` 请求（首屏不再拉 config），console 0 error；1440 与 390 两个宽度、后台「骰子棋盘 / 独立奖池」页正常渲染（奖池页显示「主题 19 · 有效 4」等卡密余量）。
- 复测方式固化在 `bin/lucky-query-probe.php`（只进仓库、不进发布包）：拷进 `mu-plugins/` 后带 `?sakura-prof=<token>` 访问两三次，报告写到 `/tmp/lucky-prof/*.json`，按「完全相同的 SQL 文本」判重（与 Query Monitor 同口径），`queries` 已含预热后的真实条数。上面的 15 → 9 / 9 → 3 就是用它量的；查完删掉 mu-plugin 与 `/tmp/lucky-prof`。
- `composer test` 1186 通过（新增 `LotteryQueryBudgetTest` 9 例：卡密计数记忆、快照记忆、`active_many` 单查询与 audience 拆分、旧站回落、短页免 COUNT、表存在性快路径）；PHPStan / PHPCS / PHPCompatibility、`node --check` 全过。生产未改动。

## 刮刮乐：涂层收窄、比例 80% 与「直接揭晓」倒计时（2026-12-07，1.31.4-beta-156）

原来的刮刮乐把涂层铺满整张卡片（`inset:53px 16px 16px`），奖品文字只是涂层下面的一行，玩家要刮掉大半张卡才够比例；右侧「直接揭晓」是一颗普通按钮，而 `lottery_scratch_auto_reveal_time`（默认 8000ms）的自动揭晓完全不可见——玩家不知道自己在等什么，也不知道还有多久。这一版把三件事对齐成一个反馈：

1. **涂层就是奖品文字框**：canvas 改为 `.sakura-lottery-scratch-result` 的子元素并 `inset:0`，刮开比例天然按「奖品文字区域」计算，卡片抬头与金边始终可见。`lottery_scratch_reveal_percent` 默认 60 → **80**（demo 上的存量设置也一并改成 80，可在「活动与规则 → 刮刮乐」里调）。
2. **「直接揭晓」兼作倒计时**：拿到服务端回包就开始计时，按钮文字显示「揭晓倒计时 N 秒」并带一条底部进度条；倒计时归零自动揭晓，按钮文字变回「直接揭晓」并置灰。倒计时期间点它 → 立即揭晓并归零；刮到比例 → 同样归零并揭晓。三条路径都走同一个 `reveal()`，所以状态不会分叉。计时用「截止时间 + 200ms 轮询」而不是链式 `setTimeout`，主线程忙时也不会漂移；只有整秒变化才重渲染。
3. **取卡后按钮立即置灰**：「获取刮刮卡」在 `phase !== idle` 之外再叠一层 `cardActive`，回包到手就不可能重复点击；一局结束（弹窗关闭）自动复位涂层、奖品文案与按钮。

配套的两处小修：
- `canvas.getContext('2d', { willReadFrequently: true })`：进度探测每次都要 `getImageData` 读回整块画布，Chrome 已在控制台提示；涂层只是渐变加一行字，CPU 表面没有代价。
- 进度探测从「每次 pointermove 都读」改为 **70ms 最多一次**：刮一次最多几十次读回，不再上百次。

验证（demo.example.com，临时账号，测完已删除）：1440 与 390 两个宽度下涂层与奖品文字框像素级重合（470×210 / 296×150），无横向溢出；三条路径实测——倒计时归零后弹窗且按钮变「直接揭晓」+ disabled；点击按钮在 8 秒内立即弹窗；刮到 80% 后 **4.6 秒**（< 8 秒倒计时）就弹窗，证明走的是比例路径而不是计时器。控制台 0 error、0 warning，`node --check`、`composer test`（1186）、PHPStan、PHPCS、PHPCompatibility 全过。测试账号的积分、每日次数、实物库存（`inventory_buckets` 24 号还原为 5）与卡密行均已还原，没有留下数据。生产未改动。

## 刮刮乐：比例改按奖品文字包围盒计算，倒计时 15 秒（2026-12-07，1.31.4-beta-157）

上一版把涂层收窄到「奖品文字框」（`.sakura-lottery-scratch-result`），但比例仍按整块框统计。实际玩的时候文字只占框中间一条（桌面 470×210 的框里文字约 250×36），玩家把文字刮干净也只清了整框的 20% 出头，80% 永远到不了，只能等倒计时——这正是「文字都刮出来了还在倒计时」的原因。

- **测量口径改成文字本身**：`scratchRevealed( canvas, region )` 支持只统计一块矩形；刮刮乐用 `Range.selectNodeContents()` 取奖品文字的真实字形矩形（自动适应换行与长短奖品名），换算到 canvas 像素后只在这块里取样。刮出文字 ≈ 100% → 立即揭晓。涂层仍然铺满结果框，所以没刮到的灰底会在揭晓淡出时消失，不需要额外处理。
- **倒计时 8 秒 → 15 秒**：`lottery_scratch_auto_reveal_time` 默认值改 15000（demo 上的存量设置同步改），给「找文字、刮文字」留出余量。
- **文案**：右侧说明改成「刮出奖品文字即揭晓（文字面积 80%）；15 秒倒计时结束也会自动揭晓。」，后台「自动揭晓时间」「刮开比例」两个字段的 hint 同步说明倒计时位置与统计口径。

验证（demo，临时账号，测完已删）：只刮文字不碰其它区域 → **1.4 秒**弹窗（远早于 15 秒倒计时）；只刮 35% 文字 → 不弹、倒计时继续，**15.4 秒**自动弹窗；按钮文字全程「揭晓倒计时 15 秒」→ 归零后「直接揭晓」+ disabled；控制台 0 error/0 warning。`composer test` 1186、PHPStan、PHPCS、PHPCompatibility、`node --check`、`git diff --check` 全过。临时账号的抽奖行、每日次数、领取行、审计行已删，库存未受影响（两把都是积分奖），生产未改动。

## 抽奖中心两处按钮外观修复（2026-12-07，1.31.4-beta-158）

两处「看着不对」的按钮，根因都不是配色，而是**规则没生效**：

**1. `/lucky/` 实物领取弹窗的「提交领取信息」是浏览器原生样式。**
`ClaimForm` 用的是 `.sakura-lottery-primary-button`，而这个类在 CSS 里从来没有规则（全仓库 0 处定义），于是按钮退回 `<button>` 的默认外观。改成与弹窗主按钮同一套 `.sakura-lottery-action-button`（橙色实心、6px 圆角、44px 高），并补一条 `.sakura-lottery-claim-form .sakura-lottery-action-button{width:100%;margin-top:4px}` 让它在表单网格里的间距正常；禁用态沿用 `:disabled{opacity:.58}`。

**2. `/user/lottery` 的「填写领取信息」胶囊按钮偏大。**
表面原因是 `border-radius:999px`，真正让它「大」的是另一层：`.sakura-lottery-center button, input, textarea { font: inherit; color: inherit }` 这条重置的选择器权重是 **0,1,1**（类 + 元素），压过了所有组件类（0,1,0），所以 `.slc-action` 自己写的 `font-size:11.5px` / `color:var(--slc-accent)` 全部失效，按钮实际用继承来的 14px 灰色文字，宽度被撑到 106px。同一个坑也压着 `.slc-tab`、`.slc-pager__link`、`.slc-filter__chip`、`.slc-button`。
- 重置改用 `:where(.sakura-lottery-center) button, …`（`:where()` 本身 0 权重，整条选择器降到 0,0,1），组件类重新生效；`:where()` 在 Chrome 88+/Safari 14+/Firefox 78+ 可用，覆盖插件目标浏览器。
- `.slc-action` 本身从胶囊改为 **7px 圆角 + 四边 1px 描边 + 27px 高 + 0 10px 内边距**，文字 11.5px 强调色；桌面 91×27、390px 下同样不溢出。

**特意没动的**：`assets/frontend/lottery.css` 里也有 `.sakura-lottery-page button{font:inherit}` 同样压掉了 `.sakura-lottery-action-button` 的 `font-weight:700`（所以「立即抽奖 / 知道了 / 提交领取信息」都是 400 字重）。它影响首页所有主按钮，属于一次独立的视觉决定，这次只保证弹窗内两个按钮彼此一致，没有顺手改动；要统一成 700 可以单独做一次。

验证：center 页 `.slc-action` 计算样式 91×27 / 11.5px / `rgb(240,68,148)` / 四边 1px 实线 / 7px 圆角（改动前 106×27 / 14px / 灰色），`.slc-tab` 恢复 12.5px，1440 与 390 两个宽度、无横向溢出；`/lucky/` 弹窗用 Playwright 拦截 `POST /lottery/draw` 回一个实物奖品响应，走真实 React 渲染把 `ClaimForm` 显示出来（**不写任何服务端数据**），提交按钮与「知道了」的计算样式完全一致（364×44 / `rgb(255,111,6)` / 白字 / 6px 圆角 / 无边框）。`composer test` 1186、PHPStan、PHPCS、PHPCompatibility、`node --check`、`git diff --check` 全过；demo 与本地三个产物逐文件一致；生产未改动。

## 实物奖品发货闭环：插件自建，不接主题商城订单（2026-12-07，1.31.4-beta-159）

**问题**：用户提交领取信息后记录停在 `claim_submitted`（用户中心「待发货」），后台只能「标记已发放」直接跳到「已完成」——中间没有「已发货」，也没有任何地方能录运单号，等于实物奖品没有发货环节。`claims.tracking_data` 字段和 `Records_Service::update()` 的 `tracking` 入参其实早就预留了，但 REST 没转发、后台没界面、用户端不展示、也没有通知，所以等于是死的。

**为什么不接主题的「发货与物流」**：那一页只读 `zibpay_order` + 订单 meta `shipping_data`，写单号走 `zib_shop_manual_shipping()`、发通知走 `zib_shop_manual_shipping_to_user()`。抽奖记录在 `wp_sakura_lottery_requests` / `claims` 里，不是订单，永远不会出现在那个列表。硬接就得给每次实物中奖伪造一条 0 元、无商品的 zibpay 订单，会污染商城订单/售后/退款语义（用户可以对抽奖奖品发起售后），且依赖主题内部订单结构与筛选条件，主题换版就可能失效。所以选择插件内自建，只在两处复用主题：快递公司清单（`Express_Class::getExpressList()`，带主题自己的承运商代码）与站内消息（`ZibMsg::add()`，进「系统通知」）。

**状态机**：新增 `shipped`（已发货）。`claim_submitted → shipped | fulfilled | cancelled`，`shipped → fulfilled | cancelled`；`shipped` 不能再回到 `shipped`（防重复发货）。`fulfillment_status` 同步写 `shipped`。发货必须同时有快递公司与运单号，缺一项在事务内直接 400 `tracking_required`，不写任何行。

**数据**：`claims.tracking_data` 存 `{company_code,company_name,number,note,shipped_at,shipped_by}`（运单号去空格、公司名与备注截断）。运单号进用户中心之前仍在 `claim_data` 的加密体系之外——它是物流信息不是隐私地址，明文存储便于后台核对与用户复制。

**界面**：后台「中奖记录」在 `领取已提交` 行给出「填写发货信息」（弹窗：快递公司下拉 = 主题清单 + 「其他（手动填写）」、运单号、发货备注），保存后行变「已发货」，操作变成「确认签收 / 取消」；状态筛选里多了「已发货」。用户中心行内显示 `物流 · 快递公司 · 运单号（点击复制）· 备注`，发货后不再显示「修改领取信息」（地址不能改）。发货成功同时给中奖用户发一条系统通知（标题「你的实物奖品已发货」，正文含奖品、公司、单号、备注和用户中心链接）。

**验证**（demo，临时账号 + 临时中奖记录，全程未动开发者自己的中奖数据）：后台点「填写发货信息」→ 选顺丰、填 SF1234567890、备注 → 记录变 `shipped/shipped`、`claims.tracking_data` 写入、`wp_zib_message` 出现系统通知；用户中心显示「已发货」绿色状态 + 物流块（复制按钮取到 SF1234567890）+ 备注 + 「已发货，请注意查收。」；消息中心「系统通知」里能看到完整正文与跳转链接。测完删除临时用户/记录/消息，开发者账号 points 893 / balance 8.55 / 中奖记录 122 均未变化。新增 `tests/Zibll/LotteryShippingTest.php` 三个用例（发货写入、缺单号拒绝、状态机边界），1189 tests 全过；PHPStan / PHPCS / PHPCompatibility / `node --check`（后台 bundle）/ `git diff --check` 全过。

## 独立出「发货与物流」页：发送链接就是发运单，虚拟奖品发内容（2026-12-07，1.31.4-beta-160）

**为什么从「中奖记录」搬出来**：中奖记录是一本账（78 条起步、越积越多），而发货是每天要处理几条的待办队列——筛选状态、找单据、复制地址、填运单，是另一套阅读方式。混在一起两边都别扭：账本为了发货塞进一堆按钮，发货又要在一屏几十条里找那几条待处理的。所以按页签分开，记录页只留「标记已发放 / 取消」这类账本动作。

**防呆（这次真正的问题）**：上一版发货弹窗只有快递公司/单号，管理员根本看不到用户填的收件人、电话、地址——等于让人闭眼发货。现在「领取信息」是队列里的一等公民：行内显示「已提交 · 时间」，点「查看信息」弹出解密后的字段（逐项复制 + 复制全部）；**发货弹窗顶部直接把收件信息铺出来**，再往下才是运单字段；虚拟奖品同位置显示接收账号与补充说明。

**每行的按钮由服务端决定**（`Fulfillment_Service::actions()`）：没有领取信息的行不会出现「发货」，已发货的行只会出现「确认签收 / 取消」，已完成的行只剩「查看信息」。这样前端不需要复刻状态机，也不会出现点下去必然 409 的按钮。

**虚拟奖品补上领取流程**：此前 `virtual` 直接进 `manual_pending`，用户端没有任何填写入口，管理员拿不到 QQ/邮箱/平台账号。现在虚拟奖品在用户中心和 `/lucky/` 结果弹窗都会给出「填写接收信息」（接收账号 + 补充说明），提交后与实物一样进 `claim_submitted`（`Claims_Service::submit` 按 `prize_type` 分流校验；加密 payload 增加 `kind` 字段，旧数据靠奖品类型推断）。状态文案按类型区分：实物 `claim_submitted` = 待发货，虚拟 = 待发放。

**数据**：发货信息仍存 `claims.tracking_data`，用 `kind` 区分 `express`（公司/单号）与 `virtual`（发放内容）。`save_tracking()` 改成 upsert——虚拟奖品可能在用户提交领取信息之前就被人工发放，必须能自己建行；已有行只更新 `tracking_data`，不碰加密的领取信息。

**REST**：一个端点 `/zibll/lottery/fulfillment` 包办三件事——`GET` 列表、`GET ?id=` 单条（解密领取信息）、`POST` 动作（`ship` / `deliver` / `complete` / `cancel`）。id 走查询串与请求体，前端不从 bootstrap URL 拼路径（14 号契约 §3）。

**验证**（demo，临时账号 + 临时记录，全程未动开发者自己的中奖数据）：实物行点「查看信息」拿到解密后的收件人/电话/地址；发货弹窗显示同一份信息并可复制；虚拟奖品从用户端「填写接收信息」（QQ 100200300）→ 后台队列变「待发放」→ 发放内容写兑换码 → 记录 `fulfilled/delivered`、`tracking_data.kind=virtual`、用户收到「你的虚拟奖品已发放」系统通知、用户中心行内出现「发放内容 + 复制」。测完删除临时用户/记录/消息，开发者账号 points 893 / balance 8.55 与中奖记录 122 未变。1440 与 390 两个宽度都看过，390 下统计卡两列、表格在容器内横向滚动、页面无横向溢出。新增 `tests/Zibll/LotteryFulfillmentTest.php`（按钮决策、待办归属、类型化文案），1195 tests 全过；PHPStan / PHPCS / PHPCompatibility / `node --check` / `git diff --check` 全过。

## 弹窗表单的字段间距回到文档口径：`.field-list--single`（2026-12-07，1.31.4-beta-161）

**症状**：发货弹窗里「快递公司 / 运单号 / 发货备注」三个字段上下贴在一起——上一个输入框的底边直接挨着下一个字段的标签，测出来字段间距是 **0**，而标签到控件是文档规定的 6px。于是标签看起来属于上面那个框，读起来像三个连体的输入。

**根因**：共享 Dialog 把 children 直接放进 `.sakura-modal__card`，没有 `.field-list` 这一层；`components.css` 的字段行距（18px）是定义在 `.field-list` 上的，所以裸放的 `.field` 之间没有任何间距。

**修法**（守住「间距一处真源」）：`components.css` 的 Field 段加 `.field-list--single`——行距仍是 18px、列宽收成 `minmax(0,1fr)`；新页面的两个弹窗把字段包进 `.field-list.field-list--single`。同时把 `.lf-recipient`、`.lf-claim-row`、`.lf-claim-list` 里的裸 px 换成 `--g-space-1/2/3`（14px 内边距、10px 行距），和 03 篇 §10.2 的令牌表对齐，页面 CSS 不再自己发明间距。

**验收**（demo 实测，1440）：字段间距 18px、标签↔控件 6px、控件高 38px、收件面板内边距 14px；≤782px 时字段间距按 components.css 的窄屏值变 16px，弹窗宽 354px 不横向溢出。03 篇 §10.2 的字段网格一行补了这条用法，测试 1195 条全过，PHPStan / PHPCS / PHPCompatibility / `node --check` / `git diff --check` 全过。

## 虚拟奖品发放区分「兑换码」与「代充」（2026-12-07，1.31.4-beta-162）

开发者补充了真实场景：虚拟奖品多数是**用户交手机号或账户 ID、管理员去对方站点代充**，其次才是发兑换码。上一版只有一个「发放内容」文本框，把代充硬塞进「内容」里，语感不对。

**发放方式变成显式选择**（弹窗内分段按钮，默认「代充」）：

| 方式 | 管理员要填 | 用户端展示 |
|---|---|---|
| 代充 | 到账说明（可选）+ 备注 | 「已代充」+ 到账说明 + 备注，**没有复制按钮** |
| 兑换码 | 兑换码（必填） | 「兑换码」+ 卡密 + 复制按钮 |
| 其他说明 | 发放说明（可选）+ 备注 | 「发放内容」+ 说明 |

存储仍是 `claims.tracking_data`，新增 `mode`（`code` / `recharge` / `note`）；`kind` 继续区分实物 `express` 与虚拟 `virtual`。校验按方式分流：兑换码必须有内容，代充/说明只要内容或备注其一。站内消息文案跟着变——代充是「已完成代充」，兑换码是「兑换码：…」。

**验证**（demo，临时记录）：代充链路实测 `mode=recharge`、用户中心显示「已代充 已为你的手机号 … 充值 1 个月黄金会员 / 充值单号 …」且无复制按钮、消息正文为「已完成代充」；三种方式在弹窗里切换时字段标签与占位符各自正确（代充→到账说明、兑换码→兑换码、其他说明→发放说明）。1196 tests 全过，PHPStan / PHPCS / PHPCompatibility 全过；测完删除临时用户与记录。

## 代充凭证：复用插件的文件柜，而不是再造一个上传框（2026-12-07，1.31.4-beta-163）

**背景**：虚拟奖品代充后需要留一张凭证图（充值成功截图/订单截图），中奖用户能看到，出问题也能对账。

**第一版做错的地方**：自己在弹窗里塞了 `<input type="file">` + 一个专用上传端点。开发者的意见是「复用插件的文件管理卡片，后台已经有案例了」——奖池奖品图与 zibll 套餐图标都是 `shared/cabinet` 的 `surface="picker"`，共享同一个文件柜（容量条、文件夹、图片/文档筛选、上传、批量选择）。再造一套上传框意味着第二套上传校验、第二套清理逻辑、第二套交互。

**现在的实现**：发货弹窗的「充值凭证（可选）」就是打开文件柜（`Cabinet` + `createMediaApi`，`pickMimePrefixes=['image/']`），选中的文件回传 `{id, url, thumb}`；发放时只存 `proof_id`，用户端用 `wp_get_attachment_image_url()` 取缩略图（点开看原图）。被替换掉的旧凭证会真的删除——文件空间有 `pre_delete_attachment` 守卫，这里用 `sufm_allow_attachment_delete` 过滤器只对「刚被替换的那一张」放行（与删除执行器同一机制），否则凭证图会在媒体库里越攒越多。

**验证**（demo，临时记录）：打开「发放」→ 点「选择图片」→ 文件柜弹出（209MB/512B 容量条、90 个文件、上传/新建文件夹/图片筛选齐全）→ 用文件柜自带的上传传了一张 PNG → 选中 → 预览出现「更换图片 / 移除」→ 确认发放后 `tracking_data` 写入 `proof_id:278`，中奖用户在抽奖中心看到「已代充 + 到账说明 + 凭证缩略图 + 查看充值凭证」。测完删除临时用户、中奖记录与三张测试附件（确认媒体库无残留）。1196 tests、PHPStan、PHPCS、PHPCompatibility、`node --check` 全过。

## 凭证改成弹窗查看：列表里不再放缩略图（2026-12-07，1.31.4-beta-164）

**问题**：凭证缩略图放在用户中心的列表行里，56×56 的图片把行高从 168 撑到 220，同一屏里带凭证的行和普通行高度对不齐，看起来乱。

**改法**：列表里去掉 `<img>`，只留一个文字入口「查看充值凭证」，并且**和备注放在同一行**（`充值单号 20261207002 · 查看充值凭证`），行高回到 173；点入口弹出 `.slc-dialog` 弹窗看原图（最大 62vh，`object-fit: contain`），关按钮、点遮罩、Esc 三条都能关。

**顺手修的**：原生 `<dialog>` 的 Esc 在这个主题里被吞掉（`dialog.showModal()` 后焦点在关闭按钮上，但按 Esc 不触发 cancel）。在 `lottery-center.js` 里加了统一的 keydown 收口：Esc 关闭当前打开的 `dialog.slc-dialog[open]`——领取信息弹窗同时受益。

**验证**（demo，临时记录，凭证借用媒体库里已有的一张图）：列表行 `listImgs=0`、行高 173、入口在备注行内；点开弹窗 `open=true` 且图片加载成功（1280×1707 的 webp 按 contain 缩放）；Esc 与关闭按钮都能关闭。测完删除临时用户与中奖记录，凭证明细只存 `proof_id`，没有新增媒体文件。

## 弹窗输入被打断 + 「可选」与校验自相矛盾（2026-12-07，1.31.4-beta-165）

两个都是输入体验的硬伤，一起修：

**1. 输入一个字符就被打断。** 共享 `Dialog` 的副作用依赖写成 `[ onClose ]`，而调用方普遍直接写 `onClose={ () => setX( null ) }`——每次渲染都是新函数，于是每敲一个字都会重跑副作用，里面那个 40ms 的「聚焦弹窗卡片」定时器随即把焦点从输入框抢回卡片。表现就是「输入一个字符插进去，下一个字符没了」。改成 `onClose` 走 ref、副作用只依赖挂载（键盘处理器从 ref 取最新的 onClose），弹窗打开时的那次聚焦只发生一次。发货弹窗的运单号、发放弹窗的说明、以及所有用共享 Dialog 的页面都一起修好。

**2. 标着「可选」却校验不过。** 发放弹窗里「到账说明（可选）」「备注（可选）」都写着可选，但提交时空着会被拦（服务端要求内容或备注至少一个）。两处对齐：`到账说明` / `发放说明` 去掉「可选」（它们就是发放记录，必须写），备注保持可选；前后端校验统一成「主字段必填、备注可空」，提示语按方式区分（请填写兑换码 / 到账说明 / 发放说明）。兑换码本来就是这个规则，现在三种方式一致。

**验证**（demo，临时记录）：发放弹窗里以 30ms/字逐字输入整句「已为你的手机号 13800000000 充值 1 个月会员」，`activeElement` 始终是输入框、值完整；只填到账说明、备注留空 → 确认发放成功（`fulfilled/delivered`，`tracking_data` 写入）。发货弹窗逐字输入 `SF1234567890` 同样正常，Esc 能关闭。测完删除临时用户与中奖记录。

## 凭证入口不再硬换行 + 队列查询的 prepare() 告警（2026-12-07，1.31.4-beta-166）

**1. 「查看充值凭证」被固定网格挤到第二行。** 代充块用的是四列网格（标签 / 内容 / 单号 / 复制），备注用 `grid-column: 1 / -1` 永远独占一行——于是内容只有「测试」两个字时，凭证入口还是掉到下一行。虚拟奖品的块只有三段，改成 `display:flex; flex-wrap:wrap`：内容短时入口跟内容同一行，放不下才换行；内容本身允许断词（`overflow-wrap:anywhere`），不会撑破卡片。实测「已代充 测试 🖼 查看充值凭证」一行 37px 高。

**2. Query Monitor 「wpdb::prepare 的调用方法不正确」。** `Fulfillment_Service::queue()` 的 COUNT 查询在没有任何筛选条件时（默认 `status=open` 就是这种情况）`$args` 为空，却仍然调了 `prepare()`，而 SQL 里没有占位符——WP 6.2+ 会 `_doing_it_wrong`，QM 记一条用法错误。改成有参数才 `prepare()`，没参数直接执行。

验证：用 `doing_it_wrong_run` 钩子捕获，`queue(['status'=>'open'])`、`queue([])`、`queue(['type'=>'virtual','status'=>'claim_submitted'])` 三种条件与**按页面路径完整构建 payload**（`Fulfillment_Payload::build()`）全部 0 条告警；队列结果不变（total 1 / 4 / 0）。

## 抽奖中心卡片加「刷新」按钮：只刷新组件，不整页重载（2026-12-07，1.31.4-beta-167）

开发者指出的问题：既然卡片走 PHP 首屏 + REST 行分页，改完数据还得按 F5 才能看到最新统计，等于组件白做。补一个**右下角 34×34 圆角方框刷新按钮**（`border-radius: 10px`，1px 边框，hover 樱色）。

**数据链路**：新增 `GET /lottery/center/summary`（`Center::summary()`，复用 `user_record_summary` + `spotlight` + `filter_options`），返回原始数字与 `number_format_i18n` 后的展示值；点按钮 → 取 summary → 写回三个数字、按 `pending>0` 切换「待领取」高亮、更新高价值奖品文案与筛选 chip 计数 → 再按当前视图调 `center/rows` 刷新列表（第一页、当前筛选）→ 顶部 `toast`「数据已更新。」。按钮期间 `disabled` + 图标旋转（`prefers-reduced-motion` 下不动），失败走红色 toast。

**避开主题的右侧浮动工具条**：zibll 的 `.float-right` 是 `position:fixed`，会在卡片右下角压住 ~25px。按钮位置用 CSS 变量 `--slc-refresh-right`，JS 在加载与 resize 时量一次「卡片右边界 − 工具条左边界」，有重叠就 +8px 让开（实测 1440 下 inset 33px、留 9px 间隙），工具条不存在或收起时保持默认 16px；≤700px 按钮收成 32×32、缩进 12px（此时工具条本身是抽屉，不占位）。

**验证**（demo）：按钮 34×34 / 圆角 10px / 距右 17px；点击触发 `summary` + `rows` 两个请求，用拦截伪造 summary（999/123/2）验证数字写回与「待领取」高亮切换，toast 正常；390 下按钮 32×32、`right:12px`。

## 共用奖池重做：紧凑两列、标签改名、卡密/优惠券改成「主题库存批次」（2026-12-07，1.31.4-beta-168）

开发者指出奖池页「说不清道不明的畸形」。拆下来是四个独立问题，一起处理：

**1. 卡片内布局没有遵守两列网格。** 奖品名称、奖品图片、虚拟说明被页面 CSS 硬写成跨两列，1440 下名称输入框 1170px；`.lottery-fieldgrid` 又把 `.field` 从共享的 `justify-content:flex-end` 改成 `flex-start`，于是同一行里「奖品类型（无 hint）+ 奖品数值（有 hint）」两个控件相差 23.6px——标题齐、边框不齐。改法：表单改成显式字段行（`lottery-fieldrow`，两列 `minmax(0,1fr)`），所有 hint 走 `hint_after` 放到控件下方，标题带恒为一行；宽度交给 `field--w-short`（360）、`field--w-url`（560）、`field--w-fit`（数字 140）三个共享描述符，页面不再写 `max-width`。1440 实测标题与控件左缘同 x、同行控件 top 相同；1101 两列、1099 单列、390 无横向溢出。

**2. 奖品类型改名并合并卡密/优惠券。** 选项变成：谢谢参与 / 积分奖励 / 余额奖励 / 卡密/优惠券 / 虚拟奖品 / 实物奖励。卡密与优惠券在界面上是一个选项，真正入库的 `prize_type`（`zib_card_pass` 或 `coupon`）由所选批次类型决定；表格、类型标签同步。奖品数值只对积分/余额显示，其他类型由服务端强制归零；虚拟说明只在虚拟奖品时显示，其他类型保存时清掉。

**3. 「允许重复获得」删除。** 旧实现是全局开关（`lottery_allow_repeat`）与单项 `allow_repeat` 的 AND：全局关闭时单项勾不勾都只中一次；全局开启时单项的「不勾」等价于 `per_user_limit=1`。它和「单用户该奖池项上限」完全重叠，且勾上没有任何额外效果。删除单项字段，保留全局开关与 `per_user_limit`；为不改变升级前语义，`Pool_Service::normalize()` 会把旧行 `allow_repeat=false` 且 `per_user_limit=0` 迁成 `per_user_limit=1`（demo 上 23–26、29 号项已实测迁移）。

**4. 「独立总库存」对卡密/优惠券删除，改成主题库存批次。** 旧字段对卡密没有任何独立意义：主题卡数已经限制发得出去多少，插件再存一个数字只会制造两份会漂移的库存（旧代码里卡密 `-1` 还会被算成 0，等于永远不可发）。新规则：

- 卡密/优惠券只绑定子比主题卡密表的一个 `(type, other)` 批次，不再存插件库存（bucket 写 `-1`）。生效库存 = 主题未使用数；旧行仍保留 `min(插件剩余, 主题可用)` 兼容，表格标注「插件上限」。
- 一个批次只能绑一个奖池项。共享奖池只有一个，原子占卡已经能保证不超发，再允许多个奖池项共享同一批次只会让展示库存与概率偏乐观；需要拆量就在主题后台建两个批次。
- 批次列表按 `type + other` 实时聚合，`_shipped_` 投递标记折回原批次，因此发完的批次仍留在下拉里，编辑旧奖品不会丢绑定；已消耗的卡不计入可用（`status='0'` 且非 `_shipped_`），总数为批次全部行。
- 保存时校验：批次必须存在、类型在白名单、key 不含 `_shipped_`、同批次不能重复绑定；中奖时再按实时卡数过滤 + 单条条件 `UPDATE ... WHERE type=? AND status='0' AND other=? ORDER BY id LIMIT 1` 原子占卡，失败按「库存刚刚变化」回滚、不扣费不计次（原实现已具备，本次只把 `-1` 的生效值接上）。
- 表单下方显示「主题可用 N 张 / 共 M 张」并可手动刷新；刷新走 `GET pools/shared` 只取 `stocks` 与各项主题数，不覆盖未保存的草稿。保存响应也回传同一份 `stocks`。

**为什么不用旧插件的「投放额度」**：旧插件每个 bucket 的 `stock_total` 是跨玩法分配配额，还要在保存时把同批次其他桶的已投放加总去和主题库存比。新版只有一个共用奖池，配额没有分配对象，只剩「和主题库存同步」这一件事；把配额删掉、让主题表当唯一事实源，少一个会漂移的数字。旧实现里「配额大于主题库存」靠发卡时抢卡兜底的现象也随之消失。

**文档**：`docs/开发规则/03-后台UI.md` §10.2 新增「卡片内两列网格」五条与宽度档位的 `short`/`url` 两档，§10.3 加字段实测项，§12 自检清单加一条；`docs/开发规则/12-React代码规范.md` 补「字段优先用共享 Field + hint_after + width 描述符」。

**验证**（demo 实机）：1440 下名称 360 / 数字 140 / 类型与归属 168–182，图片行 ≤560；同一行控件 `top` 相同，标题左缘与控件左缘同 x；1101 两列 407+407，1099 单列，390 无横向溢出。类型切卡密/优惠券出现批次下拉与实时库存，切虚拟出现说明，切谢谢参与隐藏数值/库存/说明。保存后 DB 里卡密/优惠券 bucket 为 `-1/-1`、`fulfillment_json` 只剩 `payload`；重复绑定同一批次返回 400「同一主题库存批次只能绑定一个奖品」；把一张优惠码的 `other` 临时改成 marker 后点「刷新库存」从 9 变 8、表格同步，再还原。前端 `/lucky` 冒烟 200，卡密与优惠码都显示「当前可发 N 份」。`composer test` 1206 tests / 6055 assertions / 5 skipped（新增 `LotteryCardsTest`、`LotteryPoolNormalizeTest` 与 card_batches 记忆化用例），PHPStan、PHPCS（8/8）、PHPCompatibility 全过，`npm run build` 通过。

## 投放数量改小后显示 99/10、保存报「库存数值无效」（2026-12-07，1.31.4-beta-169）

开发者要改 29 号「QQ SVIP 一个月」的库存：原 99/100，把投放数量填 10，表格却变成 **99 / 10**，保存直接报「库存数值无效」。

**根因**：表单只编辑 `stock_total`，`stock_remaining` 仍带着旧值 99；客户端更新草稿时没有重算，服务端 `remain > total` 校验就把它拦成一句笼统的库存错误。已发放数（100−99=1）才是应该保留的量。

**修法（客户端 + 服务端两层）**：

- 客户端编辑已有实物/虚拟奖品时，按「已发放 = 旧 total − 旧 remaining」重算：`新 remaining = 新 total − 已发放`（`total=-1` 时保持 -1）。投放数量小于已发放数时直接提示「已发放 N 份，投放数量不能小于已发放数量」，不再生成 99/10 这种草稿。
- 服务端在事务内重读 DB 行再算一次已发放数（`Pool_Service::reconcile_stock()`），覆盖客户端可能已经过期的数字；改小到低于已发放量返回 400 和同一句明确文案。这样即使另一个抽奖在编辑期间又发出去一份，保存后的 remaining 仍然正确。
- 编辑时字段下方显示「已发放 N 份；修改投放数量会保留已发放数，剩余自动重算」；表格库存列补「已发放 N 份」，让 9/10 一眼能解释。

**验证**（demo 29 号项）：编辑时输入 10 → 草稿显示 9/10 → 保存成功，DB 为 `stock_total=10, stock_remaining=9`；输入 0 → 立即提示「已发放 1 份，投放数量不能小于已发放数量」；24 号实物项同样显示「4 / 5 已发放 1 份」。`composer test` 新增 reconcile 三条用例（含 total=-1 与非库存类型），全量 1209 tests / 6062 assertions / 5 skipped；PHPStan、PHPCS、PHPCompatibility、`npm run build` 全过。

## 一个主题库存批次禁止拆给两个奖品（含轮盘/刮刮乐）（2026-12-07，1.31.4-beta-170）

开发者明确要求：同一个批次不能同时拆给轮盘和刮刮乐两个奖品，并且要在操作上禁止，不只是保存时才发现。

**三层防呆**：

1. **列表层**：每个批次选项实时查占用者，已被别的奖品绑定的选项直接 `disabled`，文案追加「已被「奖品名」占用」；编辑当前奖品时自己的批次不算占用。占用者来自 `pool.bindings`（整个 campaign 所有池），不只看共用奖池。
2. **草稿层**：点「添加到草稿 / 更新到草稿」时再查一次——当前草稿里其他奖品、以及旧轮盘/刮刮乐池的绑定都算；命中就提示「该批次已被「X」占用；同一个批次不能拆给两个奖品（轮盘与刮刮乐也不行）」，不进草稿。
3. **服务端层**：保存事务里用 `Pools::card_bindings()` 读整个 campaign 的卡密绑定（含已停用项和两套旧池），排除本次草稿拥有的条目后逐条比对；命中返回 400 并点名占用者。保存入口本来就锁 campaign 行（`campaign_for_update`），两个管理员同时保存不同池也会串行，不会两边都通过。

**规则边界**：

- 一个奖品把「归属」设为「通用（轮盘 + 刮刮乐）」仍然允许——这是一个奖品同时出现在两个玩法，不是把批次拆给两个奖品。
- 停用项也占用批次（避免重新启用时悄悄重复）；要释放就先删除该奖池项。
- 不做“共享批次 + 各自配额”：配额正是上一版被删掉的会漂移的数字；要拆量请在子比后台建两个批次。

**验证**：单测覆盖「同一草稿里 audience=wheel 与 audience=scratch 绑同一批次 → `pool_item_card_stock_duplicate`」；`binding_conflict()` 覆盖跨池命中与不同批次不冲突；demo 实机在旧轮盘池临时插入一条绑定 `balance_charge/choujiang-yue` 的奖品，再从共用奖池提交同批次草稿，服务端返回 400「主题库存批次「balance_charge / choujiang-yue」已被「轮盘批次防呆测试」占用…」，事务回滚、无快照写入；随后删除临时行。UI 上编辑卡密奖品时，另一个奖品的批次选项为 `disabled` 且显示「已被「优惠码-网购立减」占用」。全量 1213 tests / 6072 assertions / 5 skipped，PHPStan、PHPCS、PHPCompatibility、`npm run build` 全过。

## 只读的「重复绑定检查」（2026-12-07，1.31.4-beta-171）

上一版只做到「新的重复绑定进不来」；历史库里如果已经有重复（旧轮盘/刮刮乐池、人工改库），页面会一直拒绝保存，但看不出是哪两个奖品在抢同一批次。补一个**只读检查**，方便一次性清理。

**数据来源**：不新增端点，复用 `GET /zibll/lottery/pools/shared` 返回的 `data.bindings`（整个 campaign 的卡密绑定，含旧池和停用项）。检查本身只读：打开弹窗和点「重新检查」都只发 GET，不写库、不发布快照。

**交互**：

- 卡片右上角「检查重复绑定」按钮，发现重复时按钮追加数量（如「检查重复绑定 · 2」），统计行追加「发现 N 个重复批次」。
- 点开弹窗按 `type|key` 分组列出：「优惠码 / choujiang-youhuima：#26 优惠码-网购立减（共用奖池）、#32 重复绑定探测奖品（刮刮乐池）」。没有重复时显示「没有发现重复绑定」。
- 弹窗主按钮是「重新检查」（重新 GET 后原地刷新列表），次按钮/ Esc / 遮罩关闭；关闭后焦点回到检查按钮。
- 只读展示，不提供一键解除；解除绑定仍然走各奖品的编辑流程，避免误操作写坏数据。

**验证**（demo）：无重复时弹窗为「没有发现重复绑定。」；临时插入一条绑定 `coupon/choujiang-youhuima` 的刮刮乐项后，统计行出现「发现 1 个重复批次」、按钮变「检查重复绑定 · 1」、弹窗列出 `#26` 与 `#32` 两个占用者；删除临时行后点「重新检查」恢复「没有发现重复绑定」。关闭弹窗后 `document.activeElement` 回到检查按钮；操作期间 console 0 error。`npm run build` 通过，全量 1213 tests / 6072 assertions / 5 skipped，PHPStan / PHPCS / PHPCompatibility 全过。

## 抽奖并发 P0：1020/死锁重试 + 同 UUID 重放补全（2026-12-07，1.31.4-beta-173）

demo 真实 HTTP 并发压测发现：库存/扣费/预算/卡密锁在 8 路并发下频繁报 MariaDB **1020 `Record has changed since last read`** 和死锁，被吞成「奖池库存不存在」「资产不足或扣除失败」「预算已用尽」等错误（全部回滚，不超发，但失败率高、文案误导）；同一 UUID 的真并发重放还会返回 `request_id=0`、`prize=""` 的「成功」响应，用户会以为没中奖再点一次。

**修复**：

- 新增 `Support\Db_Errors`，统一识别 1213/1205/1020/deadlock/lock-wait/record-changed；`Draw_Service` 的 `is_retryable_error()` 优先读 `WP_Error` 的 `retryable` 数据，不再只靠中文文案猜。
- `Settlement_Service` 在 `rollback()` 和 audit 查询**之前**保存 `$wpdb->last_error`（否则后续成功查询会把错误清空，1020 被误判成业务失败），并把 `retryable` + 503/409 回传；`Draw_Service::execute()` 的 3 次退避重试因此能真正覆盖结算阶段的 1020。
- `Settlement_Service::replay_result()` 在「请求已结算」早退分支重建 `request_id/prize/award/cost/board`，并发重放与顺序重放返回同一份完整结果。
- Admission 限流 429、保护服务 503；结算业务失败 409；真正可重试的数据库失败 503。

**验证**（demo，真实登录）：同 UUID 5 并发 → 5 个响应全部带同一 `request_id` 与完整奖品，DB 只有 1 条 request/1 次扣费；6 并发（2 用户 × 3）→ 6/6 成功，修复前同类请求会出现 409/500。日志仍会记录 1020（第一次查询失败），但重试后请求成功，最终库存/积分/每日次数一致。`composer test` 1216 tests / 6090 assertions / 5 skipped（新增 `LotteryDbErrorsTest` 与「已结算请求重放带完整奖品」）；PHPStan、PHPCS、PHPCompatibility、`npm run build` 全过。测试账号与测试数据已删除，库存/卡密/预算/设置/快照指针已恢复。

**尚未修**：卡密表 `CAST(other AS CHAR)` 的全表锁热点、Recovery 覆盖写、快照冻结/骰子棋盘、预算跨零点、事件序号竞争；详见当时的抽奖并发压测记录第 4、7 节。

## 卡密表恢复索引 + Recovery 失败守卫（2026-12-07，1.31.4-beta-174）

并发压测里发卡密/优惠码时的 1020、锁等待，很大一部分来自 `Prizes` 的三条 SQL 用 `CAST(other AS CHAR)=%s`：`other` 上的前缀索引用不上，`SELECT ... FOR UPDATE` 会扫/锁大量卡密行，锁等待又被包装成「库存刚刚发生变化」。现在统一改成 `other=%s`（`claim_card` / `claimed_card` / `update_card_meta`）；主题资产侧的 `card_counts` / `card_batches` 也去掉 `CAST`，`GROUP BY other` 照常工作。demo `EXPLAIN` 已走 `other` 索引（rows 9，key_len 3075）；临时卡行实测 claim→find→meta 三步均成功，统计仍为 9/10、19/20。**没有改主题表结构**，不依赖额外索引。

`Recovery_Service::fail()` 原来按 id 无条件把请求写成 `failed`，CLI recovery 与在线 settlement 并发时可能覆盖已成功的记录。新增 `Requests::fail_admitted()`：`WHERE id=%d AND request_status='admitted' AND award_status='processing'`，只有实际改到 1 行才计数并写 recovery 审计；Recovery 的两个失败分支都改走它。单测覆盖「守卫命中/未命中」，全量 1217 tests / 6096 assertions / 5 skipped，PHPStan、PHPCS、PHPCompatibility、`npm run build` 全过。

**仍待做**：快照冻结/骰子棋盘、预算跨零点、事件序号竞争；详见审计文档第 8 节。

## 快照/棋盘/预算/事件第三批加固（2026-12-07，1.31.4-beta-175）

继续收上一轮列出的四项：

1. **过期请求复核下架状态**：`Settlement_Service` 只对 `created_at` 超过 120 秒的请求调用 `Prizes::is_active_item()`，命中 `pools.status=1 / pool_items.status=1 / prize_catalog.status=1 / purpose='main'` 才发奖；否则「奖品已下架，本次不扣费也不计次数」，整单回滚。正常 1 秒内结算不增加查询。
2. **骰子棋盘冻结进 admission**：`Draw_Service` 对 dice 在准入事务内把 board 行、tiles、rules、snapshot_hash 写进 `result_json.board_snapshot`；`settle_dice()` 优先用冻结副本，旧请求才回退实时棋盘。demo 实测：准入请求 218 后删除在线 board/tiles，结算仍成功 `board_id=1 / dice=6`，证明不再依赖实时棋盘；测试后已恢复。
3. **预算 period 贯穿**：`Budgets`/`Budget_Service` 支持显式 `$period`；结算事务开始取一次 `$today`，reserve 与 spend 用同一个 key，避免跨零点预占/核销分裂。
4. **事件序号命名锁**：`Events::add()` 用 `GET_LOCK('sakura_lottery_events_<request_id>', 2)` 串行化 `MAX(event_seq)+1` 与 insert，`finally` 释放；非事务的 grants/claims/records 不再并发抢同序号。

验证：1221 tests / 6114 assertions / 5 skipped；PHPStan、PHPCS、PHPCompatibility、`npm run build` 全过；demo 测试账号与棋盘/预算已恢复，生产未动。剩余小项：控制器 UUID 正则与服务层不一致（非 v4 返回 500 而非 400）、`daily` 一例未复现、命名锁超时极端竞争仍可能丢一条事件（不影响账）。

## 抽奖收尾：UUID 统一、事件锁补强（2026-12-07，1.31.4-beta-176）

`Draw_Service::is_valid_uuid()` 现在是唯一 UUID 校验源（v4）；`Draw_Controller` 直接调用，非 v4 在任何事务前返回 400 `request_id_invalid`，不再出现控制器收下、服务层拒绝导致的 500。demo 实测 v1 UUID → 400，两个 v4 顺序请求 → 200 且 `daily.total_used=2`。

`Events::add()` 的命名锁改为两次 1 秒尝试；拿不到锁时 insert 最多重试 3 次并退避（锁内仍只 insert 一次）。两个独立进程同时对 request 219 写 probe 事件，均成功，`event_seq=3/4` 无重复。`daily` 的「2 settled / total=1」用新账号顺序 2 次复测为 2/2、早前并发 5 次为 5/5，未复现；结合测试期间 item 29 被外部改动，暂按外部改库/人工操作处理，不改代码。

全量 1222 tests / 6117 assertions / 5 skipped；PHPStan、PHPCS、PHPCompatibility、`npm run build` 全过；demo 已恢复（请求 79、卡密 9/19、快照 31），测试账号/事件清理。

## 后台卡片放置与字段契约收口（2026-12-10，1.33.3）

**背景**：后台 23 个页签的卡片宽度长期靠 Layout::PAGES 手写 span，8/4、7/5 这类值与内容不匹配时，复合控件被压成半列；字段说明放在标签带里又会把同排控件的基线推下去。两类问题在系统、存储、文件、缩略图四页反复出现。

**决策**：

1. **卡片能否半列由内容形态决定**：Layout::shape() 先看卡片显式 shape，再按图表 / 表格 / 字段类型推断；composite、table、chart 恒整行，form、prose、unknown 可配对，短只读卡显式声明 readout 参与并排。Layout::plan() 一次算出每页行 / 列 / 跨度，Payload_Contract::replate() 在 payload 出口覆盖 placement，手写 span 退役。
2. **字段统一三带**：标签 / 控件 / 说明；PHP Field 与 React Field 同一口径，说明固定在控件下方。宽度用 field--w-short / url / fit 描述符（short ≤360px、url ≤560px、fit 按内容），单位用 span.field__unit + 输入 aria-label（03 §10.2.4 / §10.2.5）。
3. **外观默认值必须与 tokens.css 逐项相等**：Appearance::DEFAULTS 的圆角 18 改成令牌的 22，行内样式「等于默认值就不输出」改读常量，避免某个取值填了无效。

**落点**：src/Admin/Layout.php、Payload_Contract.php、UI/Field.php、UI/Card.php、Appearance.php；assets/ui/src/shared/ui.jsx、tokens.css、components.css 与各页面；新增 6 个契约测试（LayoutPlanTest、AppearanceTokenTest、CardKickerTest、StorageCardsTest、SystemLayoutCardTest、ThumbCardTokensTest）。

**验证**：1257 tests / 6473 assertions / 5 skipped；PHPStan、PHPCS、PHPCompatibility、npm run build 全过；demo 1440/390 逐页核对，无横向溢出、console 0 error。本批不含表结构、option、REST 路由与钩子语义变更。

## MySQL 9 导入与环境自检兼容（2026-12-20，1.33.3-beta-1）

MariaDB 12.3.2 导出的备份在 MySQL 9.7 导入时，`nb_zib_message` 等 10 张主题表使用 MariaDB 专有排序规则 `utf8mb4_uca1400_ai_ci`，在第 13164 行报 `Unknown collation`，导致这些表（5 张 `nb_` 为空、5 张 `ut_` 缺失）没有恢复。另有一条 MariaDB 的 sandbox 模式头注释。修正后的备份把 10 处排序规则改为两边都支持的 `utf8mb4_unicode_520_ci`，并移除 sandbox 头注释；在临时 MySQL 9.7 实例完整导入 129 张表验证通过，当前站点的 10 张受影响表也按备份恢复了行数据，其余表保留导入后的新数据。

插件侧的根因在 `Environment_Service::table_meta()`：MySQL 8/9 的 `information_schema` 结果列名是 `TABLE_NAME` / `ENGINE`，MariaDB 是小写；旧代码按 `$row->table_name` / `$row->engine` 读取，在 MySQL 上永远得到空数组，因此 16 张表被报成 0 / 16，活动、棋盘、卡密表也连带判空。「修复」动作其实执行成功并写了审计，但重新检测仍走同一错误读取。现改为在 SQL 中把两列显式别名为 `name` / `storage_engine`，结果键不再依赖数据库实现。

**验证**：临时 MySQL 9.7 导入修正备份 129 张表通过；www.nboke.com 环境自检 13 项全部通过（16 / 16 表、活动 #13、快照 #122、棋盘 13 格、卡密表已存在），`tables` 与 `all` 两个修复动作均返回成功；PHPUnit 1258 tests / 6477 assertions / 5 skipped，PHPStan、PHPCS、PHPCompatibility 全过。备份原件保留，MySQL 兼容副本为 `nboke_2026-12-12_08-48-22_mysql_data_LuHMD_mysql9.sql`。

## 环境自检元数据查询去重（2026-12-20，1.33.3-beta-2）

Query Monitor 在环境自检页报同一条 `information_schema` 单表查询重复 5 次：`Environment_Service::table_meta()` 没有请求内缓存，`checks()` 先查 16 张总表，随后每个 `scalar()` 又各自查 `campaigns` / `board_tiles`，其中 `scalar()` 内还会再查一次 `campaigns`。改为按表名缓存「引擎或不存在」，一次批量查询后所有后续读取命中缓存；`repair()` 开始前清空缓存，避免修复建表后复检仍读旧状态。验证：同一测试 double 下 `checks()` 只发出 2 次 `get_results`（16 张表一次 + 卡密表一次），再次调用仍为 2 次；全量 1258 tests / 6479 assertions / 5 skipped，PHPStan、PHPCS、PHPCompatibility 全过。

## 环境概览内存上限随进入方式变化（2026-12-20，1.33.3-beta-3）

「服务器运行环境」首次显示 128M、整页刷新后显示 256M：页面的 SPA 导航走 `GET /wp-json/sakura-tools/v1/pages/system-settings`，REST 请求不经过 `wp-admin/admin.php`，因此没有执行 WordPress 对管理员关卡的 `wp_raise_memory_limit( 'admin' )`；php.ini 的 `memory_limit = 128M` 原样上报。整页刷新走 admin.php，管理员请求被抬到 `WP_MAX_MEMORY_LIMIT = 256M`，所以显示 256M。现在 `System_Payload::build()` 在采集报告前调用同一个 `wp_raise_memory_limit( 'admin' )`，两种入口读到一致的内存上限；新增测试锁定该调用。验证：CLI 的 REST 等价上下文调用 payload 后 `memory_limit` 为 256M，线上整页与 `/pages/system-settings` 同为 256M；1259 tests / 6480 assertions / 5 skipped，PHPStan、PHPCS、PHPCompatibility 全过。

同日核对「PHP 扩展」：本机活动 Web PHP 是 `/www/server/php/84`（nginx `enable-php-84.conf` → `/tmp/php-cgi-84.sock`，FPM 配置 `/www/server/php/84/etc/php-fpm.conf`），其 php.ini 的 `memory_limit = 128M`，`;extension=exif`、`;extension=fileinfo`、`;extension=zip` 三行仍是注释；扩展目录下 `exif.so` / `fileinfo.so` / `zip.so` 存在，`php -i` 的 Configure Command 也确实是 `--enable-exif=shared` 等（与 PHP 管理器插件 PHPinfo 一致）。`=shared` 只表示编译成共享模块，不等于加载。插件用 `extension_loaded()` 判断，结果为未加载是正确的；未改检测逻辑与任何 PHP 配置。要启用需在活动 php.ini（及需要时的 php-cli.ini）取消这三行注释并重载 PHP-FPM。

## 表前缀统一为 `{prefix}sakura_*`（2026-12-22，1.33.3-beta-4）

**决定**：插件表统一进 `{prefix}sakura_*` 命名空间，按数据域分段（`sakura_sync_*` / `sakura_s3_*` / `sakura_userfiles_*` / `sakura_lottery_*`）。`sio_*` / `sufm_*` 冻结为升级迁移输入，以后新表不再使用。抽奖 16 张 `sakura_lottery_*` 不变；需要改的是 25 张：`sio_sync_*`（6）→ `sakura_sync_*`、`sio_s3_upload_events` / `sio_s3_deletes` → `sakura_s3_*`、`sio_url_rewrites` → `sakura_s3_url_rewrites`、`sufm_*`（16）→ `sakura_userfiles_*`。不动 option / 钩子 / 能力前缀（`sufm_settings`、`sufm_schema_version`、`sakura_lottery_*`、`sakura_imgopt_*`、`s3_options` 仍按 04 §2）。

**迁移**：`Support\Table_Prefix` 保存当前运行模式，`Support\Table_Prefix_Migration::run()` 在 `Plugin::boot()`（早于 Upgrade_Guard / 模块）与 `Activation::run()` 开头执行。有旧表且无旧/新冲突时，用一条 `RENAME TABLE` 原子改掉全部待迁移表，成功后写 `sakura_imgopt_table_prefix_version=1`；全无旧表视为全新/已迁移，直接写 marker；冲突或失败时 `Table_Prefix::legacy()` 置 true、保留旧表名继续访问并下次重试，不切到新名。`fast-search.php`（SHORTINIT）按同一 marker 选 `sio_sync_*` 或 `sakura_sync_*`；`Uninstaller` 新旧前缀的表都删并清理 marker/错误 transient。业务代码统一走 `Schema::table()` / `table_name()`，旧表名只留在归属类与迁移/卸载代码中。

**验证**：www.nboke.com 上 41 张表全部为 `nb_sakura_*`（25 张迁移，抽奖 16 张不动），迁移 marker 为 `1`、无错误 transient；抽奖环境自检 13/13，首页 / 文章页 / `/lucky` 均 200、匿名 REST 401、fast-search 403、`debug.log` 无新增；PHPUnit 1265 tests / 6617 assertions / 5 skipped，PHPStan、PHPCS、PHPCompatibility 全过。

## 抽奖环境自检 Redis 集群 PING 误报（2026-12-24，1.33.3-beta-5）

**现象**：www.nboke.com 的抽奖「环境自检」在「Redis 限流」一行显示「响应异常 / 对象缓存对象存在，但 PING 没有返回：抽奖可能被限流层拒绝。」，但限流实际正常。站点为 Object Cache Pro 1.26.1 + Redis 8.12.2 三主三从集群（7001–7006）。

**根因**：`Environment_Service::redis_state()` 调 `Wp_Redis_Connection::command( 'ping', array() )`；Object Cache Pro 的 `PhpRedisClusterConnection::command()` 把空参数转发给 `RedisCluster::ping()`，PhpRedis 要求至少一个 key 或节点地址，抛出 `RedisCluster::ping() expects at least 1 argument, 0 given`，异常被 catch 后统一落成「响应异常」。集群连接本身提供无参 `ping()` 并会自己选节点；限流脚本的多 key 都带 `{sakura-lottery}` hash tag，`EVAL` 在集群下合法，不受这次 PING 影响。

**修改**：`Wp_Redis_Connection` 新增 `ping(): bool`：底层连接有 `ping()` 时优先调用，否则回退 `command( 'ping', array() )`；`Environment_Service::redis_state()` 改调 `$connection->ping()`。

**验证**：新增 `tests/Zibll/LotteryRedisConnectionTest.php` 覆盖集群 helper 优先、单机命令回退、环境自检行返回「连接正常」；1268 tests / 6626 assertions / 5 skipped，PHPStan、PHPCS、PHPCompatibility 全过。www.nboke.com 上以新封装实测 `Wp_Redis_Connection::ping()` 为 true，升级后环境自检 Redis 行为「连接正常」，首页/文章页 200、`debug.log` 无新增。
