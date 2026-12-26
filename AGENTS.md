# sakura-tools · AI 工作指南

给在这个仓库里改代码的 AI 会话与开发者。**本文件只放「必须先知道」和「该去哪儿读」；规则正文在 `docs/开发规则/`，两处冲突以那边为准。** 下文 `01`–`07`、`09`–`15` 指 `docs/开发规则/` 中对应编号的文档（08 已废弃）；动手前至少读 `01` §2–§4 与 `02` §0–§1。

本文件是按本仓库形态填写的成品（单插件仓库，非 monorepo，无 Makefile、无 submodule）；通用模板与参数说明见 [`docs/AGENTS模板.md`](docs/AGENTS模板.md)。

## 1. 项目概述

- **是什么**：WordPress 插件「樱花工具箱」，把图片压缩/缩略图、S3 对象存储与同步、用户文件空间、子比主题增强、抽奖中心拆成独立模块，按需开关。
- **技术栈**：PHP 8.2+（生产跑 8.4）+ WordPress 6.4+ + MySQL 9.7.4（生产）；后台 React 19.3.1（`^19.0.0`）+ esbuild，插件自打包，不读 WP 自带的 18.3.1；Composer 只装开发依赖，运行时唯一自带依赖是 `vendor/s3/`（Strauss 前缀的 AWS SDK）。
- **仓库形态**：单个 WordPress 插件仓库，**不是 monorepo**；三块代码——PHP 插件主体、后台 React 源与已提交产物、文档与生成工具。
- **版本基线**：以 `sakura-tools.php` 头的 `* Version:` 为准（当前 `1.33.4`），分支 `main`；开发期写 `基准-beta-N`，规则见 §5 与 `06` §1。

```
sakura-tools.php        插件头、常量、手写 autoloader、生命周期挂载
uninstall.php           卸载入口；必须先 require 主文件
fast-search.php         前台快速检索（SHORTINIT）
src/                    PHP 主体（PSR-4 风格）
  Plugin.php            组合根：boot() / build_modules()
  Modules/              后台功能模块（实现 Module）
  Admin/                Registry / Menu / Layout / Page_Assets / App_Manifest / Shell
  Contracts/            Module 与资源接口
  Settings/             设置仓储
  Image/ Thumbnail/     压缩与缩略图
  S3/ Sync/             对象存储、同步索引与任务
  UserFiles/            用户文件空间
  Backup/ Filesystem/   备份与文件系统
  Zibll/                子比主题集成与抽奖
  Support/              Hook_Loader / Profiler 等横切
includes/views/         各页 PHP 视图（岛壳与首帧数据），不含类
assets/ui/src/          后台 React 源；dist/admin-app.js 是唯一产物
assets/frontend/        前台用户中心、抽奖页资源
tests/                  PHPUnit（手写最小 WP shim）
docs/                   规则、进行中的方案、验收脚本（不进发布包）
vendor/s3/              AWS SDK（Strauss 前缀，运行时依赖）
```

## 2. 快速命令

```bash
composer install        # PHP 工具链（首次）
npm install             # React / esbuild 构建链（首次）
npm run build           # 构建 assets/ui/dist/admin-app.js；产物必须提交
npm run watch           # 开发期增量构建
npm run fixture         # 改 Shell.php / shared/ui.jsx / Registry 标签后重生成 hydration 夹具
composer test           # PHPUnit（当前 1324 tests / 6867 assertions / 5 skipped）
composer phpstan        # level 5，必须 [OK] No errors
composer lint:strict    # PHPCS，0 error / 0 warning
composer lint:compat    # PHPCompatibility，8.2 语法下限 / 8.4 生产运行时
php -l <file>           # 8.4 语法检查；8.2 下限靠 composer lint:compat
node --check <file>     # 改动的普通 JS（.jsx 由 esbuild 编译）
git diff --check        # 行尾空白
bin/build-plugin-zip.sh --version X.Y.Z --out dist   # 本地打包（dist/ 被忽略）
```

- **没有 `.env`**：运行时配置全部来自 WP option（前缀 `sakura_imgopt_` / `sufm_`）与站点常量；工具配置在 `phpunit.xml.dist`、`phpstan.neon`、`phpcs.xml.dist`、`phpcs-compat.xml.dist`、`package.json`。
- **没有常驻 dev server**：插件跑在 WordPress 站点上，验证环境由开发者指定（见 §6）。
- **没有自动格式化**：PHPCS 的纯格式 sniff 已关闭，`composer lint:fix` 只修可自动修的问题；不要为了「格式化」重排代码或对齐数组。
- **本机 `php` 已默认 8.4（宝塔已切）**：先 `php -v` 确认；若某个 shell/面板仍解析到 8.2，那个 build 的 `disable_functions` 会让 PHPUnit/PHPCS 报 `symlink()` / `Generic.PHP.Syntax`，临时 `export PATH=/path/server/php/84/bin:$PATH` 即可。

## 3. 后端架构（PHP / WordPress）

**启动链**：`sakura-tools.php` → `Plugin::boot()` → `build_modules()` → 各模块 `register_hooks()`。钩子先入队到 `Hook_Loader`，最后统一 `register()`（幂等，注册后再 `add_action` 会立即生效）。

| 层 | 位置 | 职责 |
|---|---|---|
| 组合根 | `src/Plugin.php` | 装配模块；`Admin\Menu` 永远最后 |
| 功能模块 | `src/**/*_Module.php`、`src/**/Module.php` | 实现 `Module`：构造函数只赋值，钩子写 `register_hooks()` |
| 信息架构 | `src/Admin/` | Registry（模块/页签/能力）、Menu、Layout、Page_Assets、App_Manifest、Shell |
| 业务 | `src/Image/`、`src/Thumbnail/`、`src/S3/`、`src/Sync/`、`src/UserFiles/`、`src/Zibll/` | 各模块的服务与 Schema；不直接依赖 `$wpdb` / `get_option()` / 文件系统 |
| 数据 | 各模块的建表类、`src/Settings/` | 表名走归属类入口，option 走仓储，不手拼 |
| 视图 | `includes/views/` | 只出岛壳与首帧数据，不含类 |
| 横切 | `src/Support/`、`src/Backup/`、`src/Filesystem/` | Hook_Loader、Profiler、备份与文件系统 |

- **autoloader 两个命名空间**：`Sakura\ImageOptimizer\` → `src/{rel}.php`；`Nboke\UserFiles\` → `src/UserFiles/{rel}.php`。两者都**没有回落分支**，路径与命名空间对不上就是找不到。
- **装配顺序**：仓储 → admin 模块 → 媒体/缩略图 → 存储与同步 → `Admin\Menu`（最后，遍历已注册的 renderer）→ 队列与 UserFiles。
- **后台路由四层**：`Registry::modules()` → `Admin\Menu` → `Registry::current()` → 先 `register_renderer()` 的回调。页签参数是 `t`，不是 `tab`；判断「当前是不是本插件页」必须走 `Registry::current()`。
- **生命周期四件事**：激活 `Activation::run()`（默认 option → 建表 → 排程 → 最后写版本号）；升级 `Upgrade_Guard`；停用 `Deactivation::run()`（清 cron + 撤能力）；卸载 `uninstall.php` + `Uninstaller::run()`（先 require 主文件；默认保留数据，勾选才删）。
- **数据**：41 张自定义表，表名走归属类的 `table()` / `table_name()`；新增表 / option / cron 必须同时进对应的清理清单。细节见 `01` §6–§7。

## 4. 前端架构（后台 React 岛）

- **技术栈**：React 19.3.1 + esbuild；无 UI 框架、无 CSS-in-JS、无 SSR。`package.json` 写 `^19.0.0`，实际 19.3.1；插件自打包，不读 WordPress 自带的 18.3.1。
- **唯一产物**：`assets/ui/dist/admin-app.js`，23 个路由共用；**产物必须提交**，改完源不重建等于没改。没有 per-page bundle，也没有经典 PHP 视图可回退。
- **渲染分工**：PHP 打首帧标记与骨架 → `hydrateRoot` 接管外壳（顶栏/页签）→ `createRoot` 渲染内容区。hydration 是精确匹配，`src/Admin/Shell.php` / `shared/ui.jsx` / Registry 标签任一改动都要跑 `npm run fixture`。
- **路由**：`Registry::modules()` 的 tabs → `App_Manifest::ROUTES`（页面 id 白名单）→ `admin-app/app.jsx` 的 `APPS` 表。页面 id 由 `Route::page_id( $module, $tab )` 拼成 `{module}-{tab}`；点击走 `data-sakura-route`，壳负责导航，页面不自己写 history。
- **目录**：一页一个目录 `assets/ui/src/{page}/`，`app.jsx` 默认导出、只做外壳调度；壳与路由只在 `assets/ui/src/admin-app/`。
- **私有组件**：本页专用件留在页面目录；只有跨页复用的才进 `shared/ui.jsx`。共享 `Card` 的卡头动作走 `actions` 槽；锁图标只用 `LockIcon`；props 一律来自 payload，不自己命名一套；与 PHP 共享的类名/属性逐字对齐，它们是契约。
- **禁止清单**：用 `Boolean(value)` 判开关、读 `form.action`、保存后不覆盖本地状态等 10 条见 `12` §9；页面契约（payload 六键、REST、禁整页刷新）见 `14`；视觉与验收见 `03`。

## 5. 关键硬性约定（违规即故障）

1. 新代码写 `src/`；`includes/` 里已经没有类，只有 `views/` 页面视图（新增页面的岛壳仍按 `02` §6 加）。→ `01` §1、`02` §6
2. 模块构造函数只赋值，钩子全走 `register_hooks( Hook_Loader $hooks )`。→ `01` §3
3. `Admin\Menu` 永远最后装配。→ `01` §4
4. 一张卡一个表单一个 option group 切片；`Card_Form::guard_options()` 不能省，否则保存一张卡会清空另一张。→ `04` §3
5. 新增 cron 必须同时写进 `Deactivation::run()`。→ `01` §6
6. 新增表 / option 必须同时进 `Uninstaller` 或所属模块 Lifecycle 的清理清单。→ `04` §5
7. 版本号写在 `Activation::run()` 的最后。→ `01` §6
8. 颜色只用令牌，强调色只有 `--g-accent`（`#c7335b`）；视觉改动只写 `assets/ui/`。→ `03` §2
9. 业务代码不直接 `get_option()`，走 `Settings_Repository`；表名走归属类的 `table()` / `table_name()`。→ `04` §2
10. 后台视觉改动必须在 1440 与 390 两个宽度看过，并走完「保存一次 → 开一次弹窗 → 关一次弹窗」。→ `03` §10–§12
11. 所有运行面（后台、REST、前端、AJAX、CLI、cron、worker）的意外失败，必须由最外层边界统一调用 `Support\Error_Logger` 记录一次，包含 `module/surface/operation`、安全上下文、原始异常与 stack，并返回可检索 reference；插件只定义日志语义，输出统一交给 PHP `error_log()` / WordPress / 服务器日志系统，不另建插件日志文件。预期业务失败、状态重试、审计事件和 debug 信息必须分流，禁止重复记录、刷屏和记录 nonce、cookie、凭据、完整请求体或响应体。→ `15`

**发版与产物（同样违规即故障）**：

- 三处版本号必须一致：`sakura-tools.php` 头 `* Version:`、`define( 'SAKURA_TOOLS_VERSION', … )`、`readme.txt` 的 `Stable tag:`。开发期写 `基准-beta-N`（每次动 `.php/.js/.css` +1，纯 `.md` 不动）；正式号只在开发者说「同步到 GitHub」时加；**不自行发版、不把 beta 推到 `main`**。→ `06` §1
- 后台产物 `assets/ui/dist/admin-app.js` 必须提交；`dist/` 与 `node_modules/` 不进版本库；根目录新增 `.md` 会进发布包，要加进 `bin/build-plugin-zip.sh` 的 `rm -f` 列表。→ `06` §5
- 生成物不再提交：代码结构文档与 3D 图谱已从仓库移除；查类/钩子直接读 `src/`，需要重新生成时输出到仓库外。→ `docs/README.md` 维护约定

## 6. 开发验证流程

1. **先定位再动手**：读 `01` §2–§4（启动/装配/Hook_Loader）与 `02` §0–§1（改动分类与落点），写清楚这次改动落到哪几类。
2. **静态门禁**：改 PHP 跑 `php -l`；改 JS 跑 `node --check`（`.jsx` 除外）；改代码跑 §7 的完整清单；`git diff --check` 收尾。
3. **前端改动**：改 `assets/ui/src/**` 必须 `npm run build` 并提交产物；改壳/Registry 标签再跑 `npm run fixture`，确认 `tests/fixtures/` 的 diff 符合预期。
4. **REST / 出口自测**：匿名 `curl` 看 `401`（路由已注册且鉴权生效）/ `404`（没注册）；签名 URL 用 `curl -sSI` 看状态码/`Content-Type`；登录态用页面 payload 的 `rest.refresh` + `rest.nonce` 发 `fetch`；真库/钩子顺序用 `wp eval-file`。三段式命令与前提见 `05` §6，不要手拼 cookie/nonce。
5. **浏览器验收**（开发者指定的环境）：1440 与 390 各看一遍；走完「保存一次 → 开一次弹窗 → 关一次弹窗」；console 0 error；页头/卡片无位移。判据见 `03` §11–§12。
6. **实验站纪律**：整目录同步（排除项写 `/dist` 锚定根目录，别把 `assets/ui/dist` 排掉），同步后 `chown -R www:www`；改过的设置按**原值**还原，不按默认值；beta 号在 `version_compare` 看来是降级，验证新增表/option 前先把 `sakura_imgopt_version` 删掉或改小；没指定环境就不要自行部署。→ `05` §6
7. **纯文档改动**（只改 `.md`）：不动版本号、不跑代码测试、不写 changelog，提交后直接 push `main`。→ `06` §1

## 7. 质量检查（提交前）

```bash
php -v                                      # 应为 8.4；若否，export PATH=/path/server/php/84/bin:$PATH
composer test && composer phpstan && composer lint:strict && composer lint:compat
php -l <每个改动的 PHP>; node --check <每个改动的普通 JS>; git diff --check
```

| 关 | 红线 | 说明 |
|---|---|---|
| PHPUnit | 0 failure / 0 error | 基线 1324 / 6867 / 5 skipped；shim 里没有的 WP 函数先补桩 |
| PHPStan | `[OK] No errors` | level 5；`reportUnmatchedIgnoredErrors` 让豁免失效时报错 |
| PHPCS | 0 error / 0 warning | warning 也算失败；纯格式 sniff 已关，**不要重排对齐** |
| PHPCompat | 0 error / 0 warning | 8.2 语法下限 / 8.4 生产运行时 |
| 产物 | 源与 `dist/admin-app.js` 一致 | 改 JSX 不重建 = 没改 |
| 结构回归 | `ViewManifestTest` / `ShellMarkupTest` 全绿 | 视图清单与 hydration 夹具随 `composer test` 跑 |
| CI | tests（8.2/8.3/8.4）+ PHPStan | **CI 不跑 PHPCS，本地这一关不能省** |

- 仓库没有 Makefile；上面这串 `composer ...` 就是统一门禁。
- 基线数字以最近一次门禁为准；失败对照见 `05` §7。
- 纯文档轮次不跑以上检查（§6 第 7 条）。

## 8. 参考项目与查阅优先级

本仓库**没有 git submodule**。可参考的代码与资料分三层，冲突时按下表从高到低采信：

| 优先级 | 来源 | 用途 / 边界 |
|---|---|---|
| 1 | `docs/开发规则/*` | 当前规则口径；与代码冲突先按 §9 的维护规则修文档 |
| 2 | `src/`、`assets/ui/src/` | 现状实现；行号与行为以这里为准 |
| 3 | `DECISIONS.md` | 为什么这么做、已知边界 |
| 4 | `vendor/`、`node_modules/`、`vendor/php-stubs/wordpress-stubs` | 第三方与 WP 函数签名，**只读**；不修改、不提交、不把代码搬进 `src/` |
| 5 | WordPress 核心 / 子比主题 | 以开发者指定站点的实际版本为准，路径不入库；查钩子与行为时直接读站点源码 |

- `vendor/s3/` 是**运行时依赖**（Strauss 前缀的 AWS SDK），与其它 `vendor/` 包不同，不要删、不要当开发依赖。
- 若以后引入 submodule/参考源码：在 `ref/README.md` 记仓库地址、commit、用途与查阅顺序；submodule 只读、不改、不进发布包。
- `docs/验收脚本/` 是必须跑进真 WordPress 的断言；`docs/设计稿/` 只作视觉参考，不代表当前实现。

## 9. 文档导航

| # | 文档 | 什么时候读 |
|---|---|---|
| 00 | `00-索引.md` | 入口：5 分钟上手路径 + 按任务找文档 + 铁律原文 |
| 01 | `01-架构与装配.md` | 启动、autoloader、模块装配、路由、生命周期、资源加载 |
| 02 | `02-新增功能.md` | 加设置项/页面/AJAX/cron/S3 厂商的逐步清单 |
| 03 | `03-后台UI.md` | 样式分层、令牌、页头、弹窗、控件、移动端、验收 |
| 04 | `04-数据与存储.md` | option、`Card_Form`、建表、迁移、卸载、队列、多站点 |
| 05 | `05-测试与质量.md` | PHPUnit/PHPStan/PHPCS 口径、CI、手工验收、常见失败 |
| 06 | `06-发布流程.md` | 版本号、changelog、打包、Release、部署、回滚 |
| 07 | `07-S3存储生命周期.md` | 存储配置状态机、绑定/锁定、URL 出口、换桶 |
| 09 | `09-删除与结算.md` | 删除准入、台账状态机、容量结算、媒体库直删 |
| 10 | `10-静态资源手册.md` | 某个 CSS/JS 管哪块、令牌、覆盖姿势、调试 |
| 11 | `11-违规处置与用户处罚.md` | 下架后的处罚、执行点、子比小黑屋、邮件 |
| 12 | `12-React代码规范.md` | React 19 写法、组件结构、状态、性能、禁止清单 |
| 13 | `13-PHP代码规范.md` | 8.2–8.4 版本边界、弃用、兼容写法、自查 |
| 14 | `14-后台页面契约.md` | payload 六键、REST 动作、弹窗、契约测试 |
| 15 | `15-日志与诊断.md` | 全插件日志格式、记录边界、severity、敏感信息边界、模块领域字段 |

> **08 已废弃**：OpenList 搬桶方案在 2026-11-18 决定不做，文档已删除，编号不复用；换桶见 `07` §6。

**其它入口**：

- 通用模板：`docs/AGENTS模板.md`（给其它仓库复用；本文件是按本仓库形态填好的成品）。
- 决策与追溯：`DECISIONS.md`（为什么）、git log（当时改了什么）。
- 读者分工：`README.md` / `README.en.md` 面向使用者（安装、功能、部署）；`AGENTS.md` 与 `docs/开发规则/` 面向改代码的人/AI；`readme.txt` 是 WordPress 插件目录格式与完整 changelog。
- 规则迭代与预算：错误驱动——同类错误出现第二次才升级为规则；先写 docs，只有「违规即故障」的才上升到这里；一次只加一条，全文控制在 200 行内，超了先删过时项而不是加节。
- 文档维护：规则只有一个出处；改代码顺手改文档，判据是「新人照文档操作会不会失败」；过时文档先备份到仓库外再删除，不留 `history/`；本文件是索引，冲突以 `docs/开发规则/` 为准。
- **归档对账（硬规则）**：用户说「会话/对话归档」时，先通读本次会话全部记录，再逐篇核对所有文档与实际进度（代码、版本、测试基线、部署、未完成项），修改受影响项并在「实际进度 vs 文档」清单里标出已核对/无需改；不能只改当前聊到的那一篇。→ `00` §文档怎么维护
