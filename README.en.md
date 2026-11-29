<div align="center">

# 🌸 Sakura Tools

**WordPress media handling, split into modules you can switch on separately**

Image compression · Thumbnail control · S3 object storage · Sync index · User file space

[![Version](https://img.shields.io/badge/version-1.31.1-e85d8b?style=flat-square)](https://github.com/gongjing666/sakura-tools/releases/latest)
[![PHPUnit](https://img.shields.io/badge/PHPUnit-10.5-4c1?style=flat-square)](https://github.com/gongjing666/sakura-tools/actions/workflows/tests.yml)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%205-4c1?style=flat-square)](https://github.com/gongjing666/sakura-tools/actions/workflows/phpstan.yml)
![WordPress](https://img.shields.io/badge/WordPress-6.4%2B-21759b?style=flat-square&logo=wordpress&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.2%2B-777bb4?style=flat-square&logo=php&logoColor=white)
![React](https://img.shields.io/badge/React-19.3.1-61dafb?style=flat-square&logo=react&logoColor=white)
[![License](https://img.shields.io/badge/license-GPL--2.0--or--later-e85d8b?style=flat-square)](LICENSE)

[简体中文](README.md) · [Features](#features) · [Architecture](#architecture) · [Install](#install) · [Quick start](#quick-start) · [Docs](#documentation) · [Development](#development)

</div>

> **Sakura Tools (sakura-tools)** is a media toolbox that runs inside your own WordPress: compress and convert images on your server, disable the thumbnail sizes you never use, mirror media to S3-compatible storage you control, and give contributors a quota-limited file space with a review workflow. Everything is split into modules — turn off what you do not need.

## Why modules

The plugin splits media handling into five subsystems. Each has its own settings, database tables and failure path, and each can be enabled independently:

- **Image optimization** — compress on upload, or convert to WebP / AVIF; control quality, dimensions and size ceiling; optionally back up originals.
- **Thumbnails** — decide which sizes are generated, add size parameters to thumbnail URLs, and use different sizes for lists, sidebars and post content.
- **Object storage** — mirror attachments to Cloudflare R2, MinIO and other S3-compatible services, with deletion compensation and upload metrics.
- **Sync index** — scan local and remote objects, maintain a resumable index, an action queue and verification results.
- **User file space** — virtual folders, storage quotas, upload permissions and a deletion review flow for contributors.

So you can run image compression alone without cloud storage, or use the file space without touching your existing image pipeline. The admin is organised into five modules — System, Image, Object storage, File space, Zibll enhancements — and since 1.31.0 the content area of all 15 admin tabs is rendered by React 19 islands.

**Good fit if you**

- have a large image library and want to control compression quality, formats and backups yourself instead of handing originals to a third-party image service;
- use Cloudflare R2, MinIO or a regional S3-compatible provider and want the media library to stay in step with your own bucket;
- run the Zibll theme and want to hand contributors a file space with quotas and deletion review;
- maintain a plugin long-term and want code-structure docs, static analysis and a test harness.

## Recent changes

- **1.31.1** — Fixed the layout of the sanction dialog under *File space → Users & review*. The "suggested next step" line was rendered as a field hint with no horizontal padding, so it sat flush against the dialog's left edge, 26px away from the selects above it; it is now a dialog-level note (caption plus body) sharing the fields' gutter. The typed-confirmation input for permanent bans was also 4px left of the fields; both are aligned now. Copy key split so the note no longer repeats its own prefix. Rendering and copy only — no data, route or hook changes.
- **1.31.0** — Admin list capability and file-space navigation rework: server-side sorting across image stats, the sync reconciliation table and the delete queue; configurable retry policy (attempts, first delay, ceiling) for batch dispatch; the media-library "user folder" view sorts by recent additions or pending requests with time-window filters. *File space → Review & execute* became *Users & review* (`t=review`); cards reflowed to full width and the user-capacity card became "User management" with the sanction entry point. React sources moved to `assets/ui/src/files-review/`. Multipart uploads verify parts per provider ETag capability; attachments show "pending recheck" after a bucket switch.
- **1.29.0** — All 16 admin screens moved their content area to React islands. Top bar, tab strip, page head and first paint stay in PHP; the content area mounts from `*_Payload` plus a bootstrap JSON. Old PHP views and `assets/ui/js/pages/*.js` are only a fallback when the bundle is unreadable. No new tables, no option-key or hook-semantics changes; no manual migration on upgrade.

[Full changelog](readme.txt) · [All releases](https://github.com/gongjing666/sakura-tools/releases)

## Features

| Capability | Highlights | Where |
| --- | --- | --- |
| **Image optimization** | Compress on upload; keep the original format or convert to WebP / AVIF; quality, max edge and size ceiling; original backup with single-image restore; animated images skipped; batch optimize from the media library with progress | Image → Rules / Backup / Stats |
| **Thumbnails** | Disable sizes you do not use; add size parameters to thumbnail URLs; pick different sizes for lists, sidebars and content | Image → Thumbnails |
| **Object storage** | 10 S3-compatible presets; upload on attachment creation; failed deletions go to a compensation queue; Prometheus metrics and webhook alerting | Object storage → Connection / Sync center / Delete queue |
| **Storage tools** | Batch rewrite of attachment URLs (with a ledger and one-click rollback); monthly cost estimate across 10 providers; connection parameters and compatibility notes on one card | Object storage → Link rewrite / Cost estimate |
| **Sync index** | Local and remote scanning; resumable; MD5 / ETag verification; action queue with result reconciliation | Object storage → Sync center |
| **User file space** | Virtual folders; per-file, daily, per-user and site-wide quotas; request → review → execute deletion flow; ownership, usage and sanctions in the media library | File space → Style & policy / Users & review / Recent activity / Zibll |
| **Zibll enhancements** | License-check caching (read-only requests skip the theme's remote check); performance switches with re-verification status | Zibll → Performance |
| **Editor file panel** | Drag into the post; insert via context menu; Shift / Ctrl multi-select; batch action bar | Zibll compose / edit screen |

A few behaviours worth knowing up front:

- **Back up before processing.** Original backups have configurable retention and a size ceiling, and support single-image restore. Once backups are cleared, optimized images cannot be rolled back.
- **No gain, no write.** If compressing does not make the file smaller, the original is kept — no "compressed to something bigger".
- **Deletion is not one click.** Contributors can only submit a deletion request; an administrator reviews it and then confirms execution in the admin. The lock, preview hash and stop flag are re-checked before execution.
- **Bytes in the database, MB in the UI.** Storage, REST payloads and quota maths use bytes; admin capacity fields take and show MB.

## Architecture

```mermaid
flowchart LR
    UP["Upload / media library"] --> IMG["Image optimization<br/>compress · format · backup"]
    IMG --> THUMB["Thumbnail policy<br/>sizes · URL rewrite"]
    IMG --> S3["Object storage<br/>upload · delete queue"]
    S3 --> IDX["Sync index<br/>scan · verify"]
    UF["User file space<br/>quota · review · Zibll"] --> S3
    UF --> UP
    ADMIN["Five admin modules"] -.-> IMG
    ADMIN -.-> THUMB
    ADMIN -.-> S3
    ADMIN -.-> IDX
    ADMIN -.-> UF
```

This is one typical path; the modules do not have to be enabled together. The code is layered by responsibility:

| Layer | Location | Responsibility |
| --- | --- | --- |
| Entry and lifecycle | `sakura-tools.php`, `uninstall.php` | Constants, autoloading, activate / deactivate / uninstall |
| Composition root | `src/Plugin.php` | Creates repositories and modules, hands every hook to `Hook_Loader` |
| Subsystems | `src/Image`, `src/Thumbnail`, `src/S3`, `src/Sync`, `src/UserFiles`, `src/Zibll` | Images, thumbnails, object storage, index, file space, Zibll |
| Admin information architecture | `src/Admin/Registry.php`, `src/Admin/Menu.php` | Five modules, 15 tabs, capabilities and renderer dispatch |
| Admin UI stack | `src/Admin/UI.php`, `src/Admin/UI/`, `src/Admin/Page_Assets.php`, `assets/ui/`, `assets/ui/src/` | Page chrome, cards and controls, appearance tokens, per-page assets; 15 content areas rendered by React islands |
| Compatibility layer | `includes/`, `includes/views/` | Legacy implementation and admin view / island shells; still loaded, do not delete blindly |

<details>
<summary><strong>Code size and repository layout (1.31.1)</strong></summary>

| Metric | Value |
| --- | --- |
| Production PHP | 263 files / 90,432 lines |
| Classes and interfaces | 263 (static count under `src/`) |
| Registered hooks | 212 (`add_action` / `add_filter` static count) |
| Custom tables | 25 |
| Admin modules | 5 (15 tabs, 1 React bundle) |
| Admin CSS/JS | 99 files / 30,784 lines (including `assets/ui/src/` and the committed `assets/ui/dist/`) |
| Tests | 138 files / 25,042 lines; 1021 tests / 4,638 assertions / 5 skipped |

```text
sakura-tools/
├── sakura-tools.php          # Plugin entry: constants, autoload, bootstrap
├── uninstall.php             # Uninstall entry
├── src/
│   ├── Plugin.php            # Composition root
│   ├── Admin/                # Admin information architecture, menu, UI core, assets
│   ├── Image/                # Image processing
│   ├── Thumbnail/            # Thumbnail policy
│   ├── S3/                   # Object storage
│   ├── Sync/                 # Sync index
│   ├── UserFiles/            # User file space
│   └── Zibll/                # Zibll enhancements (license cache, performance)
├── includes/                 # Compatibility layer and admin views (still load-bearing)
├── assets/
│   ├── ui/                   # The only admin style stack: tokens, components, page CSS, dist bundle
│   ├── ui/src/               # React island sources (15 pages, single admin-app.js entry)
│   ├── css/ js/              # Front-end and media library assets
│   └── wp-media/             # Media library extension styles
├── docs/                     # Code structure, UI rules, static graph
├── tests/                    # PHPUnit
└── vendor/s3/                # Bundled, namespace-isolated AWS SDK
```

</details>

## Requirements

| Item | Requirement |
| --- | --- |
| WordPress | 6.4 or later |
| PHP | 8.2 or later |
| Image handling | Imagick preferred, GD as fallback; AVIF output requires server support and fails explicitly when unavailable |
| Database | MySQL / MariaDB with InnoDB |
| Object storage | Optional; any S3-compatible service, 10 built-in presets |
| Theme | Optional; the Zibll theme unlocks the full user centre and compose-screen integration |
| Multisite | Supported; each site keeps its own settings, stats and upload directory |
| WP-CLI | Optional; used for scanning, verification, migration and license audit |

## Install

### From a release (recommended)

1. Open [Releases](https://github.com/gongjing666/sakura-tools/releases/latest) and download `sakura-tools-<version>.zip`.
2. In WordPress go to Plugins → Add New → Upload Plugin and pick the zip; or unpack it into `wp-content/plugins/`.
3. Activate **Sakura Tools**.
4. Open *Sakura Tools → System → Environment check* and confirm the PHP version, Imagick / GD, database and scheduled tasks.

Back up your database and `wp-content/uploads/` before upgrading. The release zip already contains the `vendor/s3/` runtime dependency and excludes development files and tests.

### From source

```bash
cd wp-content/plugins
git clone https://github.com/gongjing666/sakura-tools.git
```

Then activate it in the admin. A source checkout includes `tests/`, `docs/` and other development files; prefer the release zip in production.

## Quick start

| Step | Screen | Suggested action |
| --- | --- | --- |
| 1 | System → Environment check | Confirm PHP, Imagick / GD, database and scheduled tasks; deal with anything red first |
| 2 | Image → Rules | Enable compression on upload, choose keep-format or WebP / AVIF, set quality and size ceiling |
| 3 | Image → Thumbnails | Turn off sizes you do not need; enable URL size parameters only if you want them |
| 4 | Image → Backup | Set retention and size ceiling, then run "check public exposure" once |
| 5 | Object storage → Connection | Pick a provider, fill in bucket, endpoint and credentials, run the connection test |
| 6 | Object storage → Sync center | Run the first full reconciliation; use verification and the action queue afterwards |
| 7 | File space → Style & policy / Users & review | Enable the entry point, set quotas, upload policy and deletion review |

For image optimization alone, steps 1–4 are enough; object storage and the file space are both optional. Integration with Zibll makes the file-space entry point richer, and `[sufm_files]` can place it on any ordinary page.

## Data and security boundaries

Read this before exposing the file space or cloud storage to real users.

- **Uploaded files in the file space are public.** A successful upload returns a standard attachment URL (`wp_get_attachment_url()`). Once object storage takes over, that becomes a direct link on your storage / CDN domain, e.g. `https://bf.example.com/wp-content/uploads/2026/11/xxx.webp`. Filenames use a timestamp plus a random string so they cannot be guessed, but **anyone holding the link can open it without logging in**. The plugin does not authenticate each request. Enable hotlink protection (Referer allow-list) on the storage / CDN side, keep genuinely private documents (contracts, ID scans, internal material) out of the file space, or leave "delete local file after upload" off.
- **Backups can be reachable over HTTP.** The plugin drops an access-restriction file into the backup directory, but only Apache reads it. Nginx, OpenResty, IIS, Caddy and PHP's built-in server ignore it — deny the path in your site config. The Backup screen has a "check public exposure" button that really requests a file in that directory (writing and deleting a temporary one when the directory is empty): a downloadable response means exposed, 401/403/404/410 means protected.
- **Paid downloads through a theme are not fully protected once storage takes over.** Themes such as Zibll validate the purchase and nonce, then check whether the link falls under the local `uploads/` directory. When the file has moved to cloud storage and the local copy is gone, the theme falls back to a 302 redirect to the storage / CDN URL — the purchase check is effectively bypassed. Keep "delete local file after upload" off if you need that layer.
- **Cloud credentials are encrypted at rest.** Access key and secret are encrypted before they are stored; neither the UI nor the source prints them. Set a fixed encryption key in wp-config.php — if you rotate the encryption key or the site's security salts, credentials must be re-entered.
- **Uninstall keeps your data by default.** Sync index and queue tables are always dropped. Settings, cloud credentials, stats and backup files are kept unless "delete data on uninstall" is enabled under Backup → Automatic cleanup.

## Documentation

| Document | Contents |
| --- | --- |
| [docs/开发规则/00-索引.md](docs/开发规则/00-索引.md) | Rules index — **start here before changing code** (Chinese) |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Environment, pre-commit commands, commit messages, PR requirements (Chinese) |
| [AGENTS.md](AGENTS.md) | Skeleton, boot order, ten hard rules, verification commands (Chinese) |
| [DECISIONS.md](DECISIONS.md) | Design trade-offs and known boundaries — the "why", not the "what" |
| [SECURITY.md](SECURITY.md) | How to report a vulnerability privately |
| [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) | Community expectations |

The in-depth rule documents are written in Chinese. English-speaking contributors are welcome — open an issue and we will help you navigate them.

> The development rule docs and `AGENTS.md` are Chinese-only by design: they encode project-specific conventions with a lot of nuance, and keeping a second copy in sync is a maintenance trap. If you need a specific rule explained, ask in an issue.

## Development

### Local checks

```bash
composer install
npm ci                 # only when you changed assets/ui/src
composer test
composer phpstan
composer lint:strict
composer lint:compat
npm run build          # rebuilds the single admin-app.js into assets/ui/dist/
```

The project uses PHPUnit 10.5, PHPStan 2.x (level 5) and WPCS 3.4.1; the PHP syntax floor is 8.2 and production is verified on 8.4. CI runs the Tests and PHPStan workflows. Current baseline: 1021 tests / 4,638 assertions / 5 skipped.

### Conventions in brief

- New business code goes in `src/` (PSR-4); `includes/` is the compatibility layer and still load-bearing — confirm nothing references it before deleting.
- A module implements `register_hooks(Hook_Loader $hooks): void` and never registers hooks in its constructor; `Admin\Menu` is always assembled last.
- A new admin tab touches `src/Admin/Registry.php` (module and tabs) *and* `src/Admin/Layout.php` (`PAGES`, card placement).
- New cron events go into `Deactivation::run()`; new tables and options go into `Uninstaller`'s cleanup list.

The full rules live under [`docs/开发规则/`](docs/开发规则/00-索引.md) — read `01` (architecture) and `02` (adding features) before your first change.

## Packaging and release

Version numbers must agree in three places: `Version` in `sakura-tools.php`, the `SAKURA_TOOLS_VERSION` constant, and `Stable tag` in `readme.txt`. Add the matching changelog entry to `readme.txt` before releasing.

```bash
bin/build-plugin-zip.sh --version 1.31.1 --out dist
```

Pushing to `main` triggers `.github/workflows/release.yml`, which reads the version, validates `Stable tag`, and — when no `v<version>` release exists yet — builds the plugin zip and creates the tag and release. The artefact is `sakura-tools-<version>.zip` plus a matching `.sha256`. The zip keeps `vendor/s3/` and excludes `tests/`, `docs/`, `.github/`, `bin/`, Composer / PHPCS / PHPStan / PHPUnit configuration and development documents.

## Contributing

Issues and pull requests are welcome — that is how the rough edges get found.

- **Bug reports**: use the *Bug report* template and include the plugin version, WordPress and PHP versions, web server, theme and the relevant `debug.log` lines (redact keys, bucket names and internal hostnames).
- **Feature requests**: use the *Feature request* template and describe the problem before the solution.
- **Usage and setup questions**: the [quick start](#quick-start) and [data and security boundaries](#data-and-security-boundaries) sections cover most of them.
- **Security vulnerabilities**: do **not** open a public issue — use [GitHub private advisories](https://github.com/gongjing666/sakura-tools/security/advisories/new).
- **Pull requests**: read [CONTRIBUTING.md](CONTRIBUTING.md) first (Chinese). Layout changes need screenshots at 1440 and 390 px; changes to tables, options, cron or routes need the upgrade and uninstall path spelled out.

## License

[GPL-2.0-or-later](LICENSE). Third-party components, the isolated S3 SDK namespace and S3 Uploads compatibility are documented in [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md).

---

<p align="center">Questions, suggestions or feedback — please open an issue or a PR. Read <a href="CONTRIBUTING.md">CONTRIBUTING.md</a> before a PR; report vulnerabilities through the private channel in <a href="SECURITY.md">SECURITY.md</a>.</p>
