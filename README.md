<div align="center">

# 🌸 樱花工具箱

**把 WordPress 媒体处理拆成可组合的模块**

图片压缩 · 缩略图治理 · S3 对象存储 · 同步索引 · 用户文件空间 · 抽奖中心

[![版本](https://img.shields.io/badge/version-1.33.4-e85d8b?style=flat-square)](https://github.com/gongjing666/sakura-tools/releases/latest)
[![PHPUnit](https://img.shields.io/badge/PHPUnit-10.5-4c1?style=flat-square)](https://github.com/gongjing666/sakura-tools/actions/workflows/tests.yml)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%205-4c1?style=flat-square)](https://github.com/gongjing666/sakura-tools/actions/workflows/phpstan.yml)
![WordPress](https://img.shields.io/badge/WordPress-6.4%2B-21759b?style=flat-square&logo=wordpress&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.2%2B-777bb4?style=flat-square&logo=php&logoColor=white)
![React](https://img.shields.io/badge/React-19.3.1-61dafb?style=flat-square&logo=react&logoColor=white)
[![License](https://img.shields.io/badge/license-GPL--2.0--or--later-e85d8b?style=flat-square)](LICENSE)

[English](README.en.md) · [功能](#功能) · [架构](#架构一览) · [安装](#安装) · [快速开始](#快速开始) · [后台导航](#后台导航) · [文档](#文档) · [开发](#开发)

</div>

> **樱花工具箱（sakura-tools）** 是一个运行在你自己 WordPress 里的媒体工具箱：在站点内完成图片压缩与格式转换，按需关闭多余缩略图，把媒体同步到自有 S3 兼容存储，并给投稿者提供带容量配额与审核流程的文件空间。功能按模块拆分，不需要的模块可以保持关闭。

## 为什么是模块化

樱花工具箱把媒体处理拆成五个子系统。每个子系统有自己的设置、数据表与失败处理路径，可以独立启用：

- **图片优化**：上传时压缩，或转成 WebP / AVIF；质量、尺寸、体积上限可控；处理前可备份原图。
- **缩略图**：决定生成哪些尺寸，给缩略图地址加尺寸参数，并让列表、侧栏、正文使用不同尺寸。
- **对象存储**：把附件同步到 Cloudflare R2、MinIO 等 S3 兼容服务，处理删除补偿与上传指标。
- **同步索引**：扫描本地与远端对象，维护可断点续跑的索引、动作队列与校验结果。
- **用户文件空间**：给投稿者提供虚拟文件夹、容量配额、上传权限和删除审核。

所以可以只开图片压缩，不启用云存储；也可以只用文件空间，不改变现有图片处理方式。后台按「系统设置、图片优化、对象存储、文件空间、子比增强、抽奖中心」六个模块组织；23 个后台页签的内容区全部由 React 19 岛渲染。

**适合这些场景**

- 图片量大，想自己掌控压缩质量、格式与备份，而不是把原图交给第三方图片服务。
- 使用 Cloudflare R2、MinIO 或国内 S3 兼容存储，希望媒体库与自有桶保持一致。
- 使用 Zibll 主题，需要给投稿者分配文件空间、配额和删除审核。
- 需要长期维护，希望有代码结构文档、静态分析与测试护栏的开发者。

## 版本变更

每个版本的说明、下载包与逐版更新记录统一维护在 [GitHub Releases](https://github.com/gongjing666/sakura-tools/releases)。本 README 不再重复粘贴更新日志，保持项目首页可读。

插件内的 `readme.txt` 保留逐版 changelog（WordPress 后台更新页会读取），从 Releases 页面也能按版本查看与下载。

## 功能

| 能力 | 关键点 | 后台入口 |
| --- | --- | --- |
| **图片优化** | 上传压缩；保持原格式或转 WebP / AVIF；质量、最大边长与体积上限；原图备份与单张还原；动图跳过；媒体库批量优化与进度 | 图片优化 → 优化规则 / 备份还原 / 统计 |
| **缩略图** | 禁用不需要的尺寸；给缩略图地址加尺寸参数；列表、侧栏、正文可分别指定 | 图片优化 → 缩略图 |
| **对象存储** | 10 家 S3 兼容服务；附件创建时同步上传；删除失败进补偿队列；Prometheus 指标与 webhook 告警 | 对象存储 → 连接配置 / 同步中心 / 删除队列 |
| **存储工具** | 附件链接批量改写（带账本与回滚）；10 家云存储费用估算；连接参数与兼容性说明集中在一张卡 | 对象存储 → 链接改写 / 费用估算 |
| **同步索引** | 本地与远端扫描；断点续跑；MD5 / ETag 校验；动作队列与结果核对 | 对象存储 → 同步中心 |
| **用户文件空间** | 虚拟文件夹；单文件、每日、用户与站点配额；删除申请 → 审核 → 执行；媒体库归属与容量/处罚 | 文件空间 → 样式与策略 / 用户与审核 / 最近操作 / 子比专属 |
| **子比增强** | 授权校验缓存（只读请求跳过主题远程校验）；性能相关开关与复验状态 | 子比增强 → 性能优化 |
| **编辑页文件面板** | 拖到正文插入；右键插入；Shift / Ctrl 多选；批量操作条 | Zibll 发帖 / 编辑页 |

几个不显眼但重要的行为：

- **先备份，再处理**：原图备份可配置保留时间与容量上限，支持单张还原；清空备份后已优化图片无法回滚。
- **没有收益就不写入**：压缩结果没有变小时保留原图，避免“越压越大”。
- **删除不是一键**：用户只能提交删除申请，管理员审核后还要在后台确认执行；执行前会重新校验锁、预览哈希与停止标记。
- **配额按字节、界面按 MB**：数据库、REST 与配额计算使用字节，后台容量字段统一用 MB 输入和展示。

## 架构一览

```mermaid
flowchart LR
    UP["上传 / 媒体库"] --> IMG["图片优化<br/>压缩 · 格式 · 备份"]
    IMG --> THUMB["缩略图策略<br/>尺寸 · URL 重写"]
    IMG --> S3["对象存储<br/>同步上传 · 删除队列"]
    S3 --> IDX["同步索引<br/>扫描 · 校验"]
    UF["用户文件空间<br/>配额 · 审核 · Zibll"] --> S3
    UF --> UP
    ADMIN["后台六个模块"] -.-> IMG
    ADMIN -.-> THUMB
    ADMIN -.-> S3
    ADMIN -.-> IDX
    ADMIN -.-> UF
```

这是一条典型链路，不代表模块必须一起启用。代码按职责分层：

| 层 | 位置 | 职责 |
| --- | --- | --- |
| 入口与生命周期 | `sakura-tools.php`、`uninstall.php` | 常量、自动加载、启用 / 停用 / 卸载 |
| 组合根 | `src/Plugin.php` | 创建仓储与模块，统一交给 `Hook_Loader` 注册 |
| 业务子系统 | `src/Image`、`src/Thumbnail`、`src/S3`、`src/Sync`、`src/UserFiles`、`src/Zibll` | 图片、缩略图、对象存储、索引、文件空间、子比增强 |
| 后台信息架构 | `src/Admin/Registry.php`、`src/Admin/Menu.php` | 六个模块、23 个页签、权限与 renderer 分发 |
| 后台 UI 栈 | `src/Admin/UI.php`、`src/Admin/UI/`、`src/Admin/Page_Assets.php`、`assets/ui/`、`assets/ui/src/` | 页面骨架、卡片与控件、外观令牌、按页加载资源；23 个路由的内容区由 React 岛渲染 |
| 视图层 | `includes/views/` | 各页 PHP 视图（岛壳与首帧数据），不含类 |

<details>
<summary><strong>代码规模与仓库结构（1.33.4）</strong></summary>

| 指标 | 数值 |
| --- | --- |
| 生产 PHP | 378 文件 / 119,395 行（`src/` + `includes/`） |
| 类与接口 | 350（`src/` 静态计数） |
| 注册钩子 | 230（`add_action`/`add_filter` 静态计数） |
| 自定义表 | 41 |
| 后台模块 | 6（23 个页签，1 个 React bundle） |
| 后台 CSS/JS | 127 文件 / 47,719 行（含 `assets/ui/src/` 与提交进仓库的 `assets/ui/dist/`） |
| 测试 | 184 文件 / 35,808 行；1324 tests / 6,867 assertions / 5 skipped |

```text
sakura-tools/
├── sakura-tools.php          # 插件入口：常量、autoload、启动
├── uninstall.php             # 卸载入口
├── src/
│   ├── Plugin.php            # 组合根
│   ├── Admin/                # 后台信息架构、菜单、UI 内核与资源加载
│   ├── Modules/              # 后台功能模块（实现 Module）
│   ├── Contracts/            # Module 与资源接口
│   ├── Settings/             # 设置仓储
│   ├── Image/                # 图片处理
│   ├── Thumbnail/            # 缩略图策略
│   ├── S3/                   # 对象存储
│   ├── Sync/                 # 同步索引
│   ├── UserFiles/            # 用户文件空间
│   ├── Backup/ Filesystem/   # 备份与文件系统
│   └── Zibll/                # 子比主题增强与抽奖
├── includes/views/           # 各页 PHP 视图（岛壳与首帧数据）
├── assets/
│   ├── ui/                   # 后台唯一样式栈：令牌、组件、页面 CSS、dist bundle
│   ├── ui/src/               # React 岛源码（23 个路由，单入口 admin-app.js）
│   ├── css/ js/              # 前台与媒体库资源
│   └── wp-media/             # 媒体库扩展样式
├── docs/                     # 规则、生成物、历史（不进发布包）
├── tests/                    # PHPUnit
└── vendor/s3/                # 内置、命名空间隔离的 AWS SDK
```

</details>

## 环境要求

| 项目 | 要求 |
| --- | --- |
| WordPress | 6.4 或更高 |
| PHP | 8.2 或更高 |
| 图像处理 | 优先 Imagick，缺失时回退 GD；输出 AVIF 需要服务器支持，不支持时会明确失败 |
| 数据库 | MySQL / MariaDB，使用 InnoDB |
| 对象存储 | 可选；任意 S3 兼容服务，内置 10 家预设 |
| 主题 | 可选；Zibll 主题可获得用户中心与写作页的完整集成 |
| 多站点 | 支持；每个站点独立设置、统计与上传目录 |
| WP-CLI | 可选；用于扫描、校验、迁移与授权审计 |

## 安装

### 从 Release 安装（推荐）

1. 打开 [Releases](https://github.com/gongjing666/sakura-tools/releases/latest)，下载 `sakura-tools-<版本>.zip`。
2. WordPress 后台 → 插件 → 安装插件 → 上传插件，选择 zip；或解压到 `wp-content/plugins/`。
3. 启用「樱花工具箱」。
4. 打开「樱花工具箱 → 系统设置 → 环境概览」，确认 PHP 版本、Imagick / GD、数据库与计划任务状态。

升级前建议备份数据库与 `wp-content/uploads/`。Release 包已经包含 `vendor/s3/` 运行时依赖，不包含开发文件与测试。

### 从源码安装

```bash
cd wp-content/plugins
git clone https://github.com/gongjing666/sakura-tools.git
```

然后在后台启用。源码目录包含 `tests/`、`docs/` 等开发文件；生产环境优先使用 Release 包。

## 快速开始

| 顺序 | 页面 | 建议动作 |
| --- | --- | --- |
| 1 | 系统设置 → 环境概览 | 确认 PHP、Imagick / GD、数据库与计划任务；有红色项先处理 |
| 2 | 图片优化 → 优化规则 | 开启上传压缩，选择保持原格式或 WebP / AVIF，设置质量与尺寸上限 |
| 3 | 图片优化 → 缩略图 | 关掉不需要的尺寸；需要 URL 尺寸参数时再开启重写 |
| 4 | 图片优化 → 备份还原 | 设置保留时间与容量上限，点一次「检测是否可被公网访问」 |
| 5 | 对象存储 → 连接配置 | 选择服务商，填写 bucket、endpoint 与密钥，执行连接测试 |
| 6 | 对象存储 → 同步中心 | 首次扫描并核对索引；后续按需执行校验与动作队列 |
| 7 | 文件空间 → 样式与策略 / 用户与审核 | 打开入口，设置配额、上传策略与删除审核 |

只做图片优化时，完成 1–4 即可；对象存储与文件空间都是可选模块。文件空间与 Zibll 集成时入口更完整，也可以通过 `[sufm_files]` 短代码放到普通页面。

## 后台导航

| 模块 | 页面 |
| --- | --- |
| 系统设置 | 环境概览 |
| 图片优化 | 优化规则、缩略图、备份还原、统计 |
| 对象存储 | 连接配置、同步中心、删除队列、链接改写、费用估算 |
| 文件空间 | 样式与策略、用户与审核、最近操作、子比专属（Zibll 可用时） |
| 子比增强 | 性能优化（仅 Zibll 主题可用） |
| 抽奖中心 | 环境自检、规则、奖池、看板、履约、记录、审计、经济模型（子比主题可用时） |

「文件空间」需要审核或执行权限；「子比专属」只在主题可用时出现。需要命令行维护时：

| 命令 | 用途 |
| --- | --- |
| `wp sakura-sync` | 扫描、索引、校验与对账 |
| `wp sakura-thumb` | 缩略图探测与批量处理 |
| `wp sakura-s3` | 连接测试、迁移与删除队列处理 |
| `wp sufm` | 文件空间诊断、对账、历史授权审计与导入 |

具体参数用 `wp help <command>` 查看。

## 用户文件空间

把投稿者的文件从“直接丢进媒体库”变成有归属、有配额、有审核的受管空间。

### 入口

- **短代码**：`[sufm_files]`，可以放在用户中心页或普通页面。
- **Zibll 用户中心**：开启后增加文件页签，展示容量、文件与申请状态。
- **Zibll 写作页**：发帖 / 编辑页右侧文件面板，支持拖到正文插入、右键插入与快捷多选。

### 权限与配额

- 文件按所有者隔离；普通用户只能管理自己的文件，管理员通过「用户管理」与「用户与审核」处理全站。
- 配额覆盖单文件上限、每日上传量、用户容量与站点总预算；后台按 MB 展示，底层按字节计算。
- 删除必须走「申请 → 审核 → 后台确认执行」；执行前重新校验锁、预览哈希与停止标记，避免误删正在使用或已变化的文件。
- 媒体库可以直接查看文件归属、容量占用与申请状态。

### 空间扩容

- 扩容套餐分现金与积分两种；现金默认走余额，订单通过 Zibll 主题的订单与钱包钩子完成。
- **默认只启用余额**。外部支付渠道必须在「文件空间 → 子比专属 → 支付方式」显式勾选后才会出现在前台；未勾选的渠道不能通过过滤器重新启用。
- 积分入口有独立开关；关闭后前台隐藏入口，兑换请求也会被拒绝。
- 退款失败（`refund_failed`）不会自动重试。这是刻意保留的人工边界：主题钱包流水没有唯一键，自动重试可能重复退款，需要在订单与用户余额之间人工核对后处理。

## 对象存储与同步

支持 Cloudflare R2、MinIO、多吉云、阿里云 OSS、腾讯云 COS、七牛云 KODO、又拍云 USS、百度云 BOS、Backblaze B2、缤纷云。所有服务走 S3 兼容 API。

- **凭据加密**：Access Key 与 Secret 以 `sio1s:` 前缀的密文存入数据库，页面不显示明文；更换加密密钥或站点安全密钥后需要重新填写。
- **同请求上传**：附件创建时同步上传，不依赖后台队列。成功与失败都会写入上传事件表；远端删除失败进入 `sakura_s3_deletes` 补偿队列。
- **同步中心**：扫描本地与远端对象，支持断点续跑、动作队列、MD5 / ETag 校验与结果核对；大库可以分页处理。
- **可观测性**：提供 Prometheus 指标与 webhook 告警；上传事件表按天聚合成功、失败与耗时。
- **兼容性**：保留与 S3 Uploads 1.3.1 的路径和元数据兼容；内置 AWS SDK 使用独立命名空间，避免与其他插件冲突。

## 安全与数据边界

> [!WARNING]
> **文件空间不是私有网盘。** 上传成功后返回的是标准附件地址；云存储接管后会变成存储 / CDN 直链。文件名虽然随机，但**拿到链接的人不需要登录就能访问**。不要把合同、证件、内部资料放进去；需要真正私有的文件，请使用自建存储并自行配置鉴权，或不要开启「上传后删除本地文件」。

> [!IMPORTANT]
> **启用云存储并删除本地副本后，主题的付费附件校验可能失效。** Zibll 等主题的下载按钮先校验购买状态，再解析本地 `uploads/` 路径；文件只剩远端直链时，主题会退化为 302 跳转，购买校验可能被绕过。插件目前没有接管这个跳转。需要这层保护时，请保留本地文件，或在主题之前自行代理 / 签发短时预签名地址。

其他部署边界：

- **备份目录**：Apache 会读取插件写入的 `.htaccess`；Nginx、OpenResty、IIS、Caddy 与 PHP 内置服务器不会。使用这些服务器时请在站点配置中拒绝备份目录：

  ```nginx
  location ^~ /wp-content/uploads/sakura-imgopt-backup/ {
      deny all;
  }
  ```

  部署后用「备份还原 → 检测是否可被公网访问」确认。

- **卸载**：同步索引与队列表总会删除；设置、云存储密钥、统计与备份文件默认保留。只有在「备份还原 → 自动清理策略」开启「卸载时删除数据」，才会逐站删除这些持久数据。
- **多站点**：每个站点独立保存设置、统计与上传目录；卸载按站点分别处理。
- **升级**：涉及数据库或对象存储的版本，升级前先备份数据库与 `uploads/`，再在测试环境验证扫描与删除路径。

## 文档

完整索引见 [docs/README.md](docs/README.md)。常用入口：

| 文档 | 内容 |
| --- | --- |
| [AGENTS.md](AGENTS.md) | 给 AI 会话的工作指南：项目概述、前后端架构、硬约束、验证命令（规则正文见开发规则） |
| [开发规则索引](docs/开发规则/00-索引.md) | **改代码从这里开始**：五分钟上手路径、按任务找文档、十一条铁律 |
| [DECISIONS.md](DECISIONS.md) | 关键设计取舍与已知边界，记录「为什么」而不是「现在有什么」 |
| [CONTRIBUTING.md](CONTRIBUTING.md) | 环境、提交前必跑的命令、提交信息与 PR 要求 |
| [README.en.md](README.en.md) | 英文版 README：功能、安装、数据与安全边界、开发与贡献 |

十四篇开发规则（08 已废弃）各自覆盖一块，边界不重叠：

| 文档 | 覆盖 |
| --- | --- |
| [00 索引](docs/开发规则/00-索引.md) | 五分钟上手、按任务找文档、十一条铁律、文档维护约定 |
| [01 架构与装配](docs/开发规则/01-架构与装配.md) | 目录、autoloader、启动顺序、`Module` 契约、模块装配、路由、生命周期 |
| [02 新增功能](docs/开发规则/02-新增功能.md) | 改动分类、契约先行、服务类、AJAX/REST、React 岛新页面九处必改、命名、i18n、测试 |
| [03 后台 UI](docs/开发规则/03-后台UI.md) | 样式分层、设计令牌、间距、边框、页头、弹窗、控件、React 岛接入、移动端、验收清单 |
| [04 数据与存储](docs/开发规则/04-数据与存储.md) | option、`Card_Form`、建表、迁移、卸载、文件、队列、多站点 |
| [05 测试与质量](docs/开发规则/05-测试与质量.md) | PHPUnit / PHPStan / PHPCS / PHPCompatibility 口径、CI、手工验收 |
| [06 发布流程](docs/开发规则/06-发布流程.md) | 版本号、changelog、门禁、打包、Release、部署、回滚 |
| [07 S3 存储生命周期](docs/开发规则/07-S3存储生命周期.md) | 连接、启用/切换、绑定锁定、删除、R1–R19 与生产验收 |
| [09 删除与结算](docs/开发规则/09-删除与结算.md) | 删除顺序、容量退还、媒体库直删、P1–P4 |
| [10 静态资源手册](docs/开发规则/10-静态资源手册.md) | CSS/JS 文件地图、加载顺序、覆盖方式、前台样式坑 |
| [11 违规处置与用户处罚](docs/开发规则/11-违规处置与用户处罚.md) | 下架后处罚、通知、禁上传、期限、撤销、子比小黑屋 |
| [12 React 代码规范](docs/开发规则/12-React代码规范.md) | 岛结构、状态与保存、副作用、Actions、性能、DOM 契约、禁止清单 |
| [13 PHP 代码规范](docs/开发规则/13-PHP代码规范.md) | PHP 8.2–8.4 语法边界、8.4 弃用、向下兼容、自查清单 |
| [14 后台页面契约](docs/开发规则/14-后台页面契约.md) | payload 六键、REST 动作、禁整页刷新、共享 Dialog、契约测试 |
| [15 日志与诊断](docs/开发规则/15-日志与诊断.md) | 全插件 Error_Logger、severity、记录边界、敏感信息边界、模块领域字段；六类最外层边界经 Boundary / Rest_Route 接入 |

> **08 已废弃**：OpenList 搬桶方案在 2026-11-18 决定不做，文档已删除，编号不复用；换桶见 07 §6。

文档只保留当前有效内容：历史归档与已完成的方案不再留档，**为什么这么做**看 [DECISIONS.md](DECISIONS.md)，**当时改了什么**看 git log。代码规模、节点数与钩子数会随版本变化；需要结构时直接读 `src/`。

## 开发

### 本地检查

```bash
composer install
npm ci                 # 改过 assets/ui/src 时需要
composer test
composer phpstan
composer lint:strict
composer lint:compat
npm run build          # 重打单一 admin-app.js 并提交 assets/ui/dist/
```

项目使用 PHPUnit 10.5、PHPStan 2.x（level 5）与 WPCS 3.4.1；PHP 语法下限 8.2，生产按 8.4 验证。CI 运行 Tests 与 PHPStan 两个 workflow；提交前至少跑一遍测试、静态分析、代码规范与 PHP 版本兼容检查。当前基线：1324 tests / 6,867 assertions / 5 skipped。

### 代码约定

开发规范不在这里重复，按下面的路径查：

- **判断改动落在哪、按什么顺序写** → [02 新增功能](docs/开发规则/02-新增功能.md)
- **启动顺序、`Module` 契约、路由与生命周期** → [01 架构与装配](docs/开发规则/01-架构与装配.md)
- **option / 建表 / 迁移 / 卸载** → [04 数据与存储](docs/开发规则/04-数据与存储.md)
- **测试口径与静态分析红线** → [05 测试与质量](docs/开发规则/05-测试与质量.md)

最常被违反的四条，先记住：

- 新业务代码放 `src/`（PSR-4）；`includes/` 只剩 `includes/views/` 的页面视图（岛壳与首帧数据），不再放类或其它文件。
- 模块实现 `register_hooks(Hook_Loader $hooks): void`，构造里不挂钩子；`Admin\Menu` 永远最后装配。
- 新增后台页签要同时改 `src/Admin/Registry.php`（模块与页签）与 `src/Admin/Layout.php` 的 `PAGES`（卡片位置）。
- 新增 cron 要写进 `Deactivation::run()`，新增表 / option 要写进 `Uninstaller` 的清理清单。

## 打包与发布

完整流程（版本号规则、changelog 写法、三关检查、部署与回滚）见 [06 发布流程](docs/开发规则/06-发布流程.md)。**只记一句**：版本号以 `sakura-tools.php` 的 `Version` 为准，必须与 `SAKURA_TOOLS_VERSION`、`readme.txt` 的 `Stable tag` 三处一致，发布前在 `readme.txt` 顶部补对应版本的 changelog。

本地构建（默认当前 HEAD）：

```bash
bin/build-plugin-zip.sh --version 1.33.4 --out dist
```

补建历史版本包：

```bash
bin/build-plugin-zip.sh --ref c8e6b4a --version 1.22.9 --out dist
```

推送到 `main` 后，`.github/workflows/release.yml` 会在插件头、`readme.txt`、打包脚本或 workflow 变化时触发：读取版本号、校验 `Stable tag`，如果对应的 `v<版本>` Release 不存在，就构建插件包并创建标签与 Release；已存在的版本会跳过。如需重建同一版本，先删除对应的 Release 与标签，再重新运行。也可以在 Actions 里手动运行 `Release plugin`。

构建产物包含 `sakura-tools-<版本>.zip` 与同名 `.sha256` 校验文件。包内顶层目录为 `sakura-tools/`，保留运行时依赖 `vendor/s3/`，不包含根 `vendor/`、`tests/`、`docs/`、`.github/`、`bin/`、Composer / PHPCS / PHPStan / PHPUnit 配置和开发文档。

## 许可

[GPL-2.0-or-later](LICENSE)。第三方组件、S3 SDK 的命名空间隔离与 S3 Uploads 兼容说明见 [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md)。

---

<p align="center">问题、建议或使用反馈，欢迎提交 Issue 或 PR。提 PR 前请先看 <a href="CONTRIBUTING.md">CONTRIBUTING.md</a>；安全漏洞请走 <a href="SECURITY.md">SECURITY.md</a> 的私有通道。</p>
