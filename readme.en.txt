=== Sakura Tools ===
Contributors: nboke
Tags: image optimization, webp, avif, imagick, media library
Requires at least: 6.4
Tested up to: 7.1.5
Requires PHP: 8.2
Stable tag: 1.33.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sakura Tools splits image compression, thumbnail control, media library clean-up and S3 cloud storage into independent modules: enable what you need, disable the rest, and settings and data stay out of each other's way.

== Description ==

Sakura Tools is for sites that want to stay in control of how images are handled:

* Compress images automatically on upload, or convert them to WebP / AVIF, or keep the original format.
* Decide which thumbnail sizes are generated; unused sizes stop being created, saving disk space.
* Back up originals before processing, with single-image restore, and check whether the backup directory is reachable from the web.
* Filter the media library by format, batch-optimize, and watch the progress.
* Optionally mirror images to S3-compatible cloud storage (Cloudflare R2, MinIO, and others).
* The object storage module also ships link rewriting and cost estimation: after moving to a new storage domain, rewrite the old attachment URLs in the database in bulk (with a ledger and one-click rollback), and compare monthly bills across 10 providers by storage, traffic and request volume.
* Optionally append size parameters to thumbnail URLs, and use different sizes for lists, sidebars and post content.
* The System screen reports PHP-FPM runtime parameters, image engine and extension status, and lets you adjust card surface colour, corner radius and border, so you can confirm the environment before enabling features.
* User file space: virtual folders, storage quotas and upload permissions for contributors. Deletion must go through request → review → confirmed execution in the admin, and the media library shows ownership, usage and request status. The content area of all 15 admin tabs is rendered by React 19 islands.

== Installation ==

1. Upload the `sakura-tools` directory to `/wp-content/plugins/`, or install the release zip through Plugins → Add New → Upload Plugin.
2. Activate the plugin on the Plugins screen.
3. Open Sakura Tools → System → Environment check to confirm PHP and the image engine, then configure processing mode and formats under Image → Rules.
4. We recommend confirming on Image → Backup that the backup directory is not directly reachable from the web.

== Frequently Asked Questions ==

= Which image component do I need? =

Imagick is preferred and GD is the fallback. AVIF output requires server support; when it is unavailable the plugin reports the failure explicitly rather than pretending it worked.

= Will backups take a lot of space? =

You can set a retention period and a size ceiling under Backup, and clean up manually. Once backups are cleared, images that were already optimized can no longer be restored.

= Can other people download my original backups directly? =

The plugin writes an access-restriction file into the backup directory, but only Apache reads it. Nginx, OpenResty, IIS, Caddy and PHP's built-in server all ignore it, so you need to deny that path in your site configuration. After deploying:

* Apache: no extra work; the restriction takes effect automatically;
* Nginx / OpenResty: deny the path in the site configuration, for example `location ^~ /wp-content/uploads/sakura-imgopt-backup/ { deny all; }`, then reload;
* IIS / Caddy: deny the same path in the site configuration.

The Backup screen has a "check public exposure" button: it really requests a file inside the backup directory (preferring an existing backup, or writing and deleting a temporary file when the directory is empty). If the file can be downloaded, the directory is reported as exposed; a 401/403/404/410 response is treated as protected.

= Is multisite supported? =

Yes. Each site keeps its own settings, statistics and upload directory. On uninstall the sync index and queue tables are always dropped; settings, cloud credentials, statistics and backup files are kept by default, and are removed site by site only when "delete data on uninstall" is enabled under Backup → Automatic cleanup.

= How are cloud storage credentials stored? =

The access key and secret are encrypted before being written to the database. Neither the UI nor the source code shows them. We recommend setting a fixed encryption key in your site configuration; after changing the encryption key or the site security salts, the credentials must be entered again.

= Are the files in the file space public? =

Yes. A successful upload returns a standard attachment URL (`wp_get_attachment_url()`). Once cloud storage takes over, that becomes a direct link on the storage / CDN domain, for example `https://bf.example.com/wp-content/uploads/2026/11/xxx.webp`.

Filenames consist of a timestamp and a random string, so they cannot be guessed by pattern; but **anyone holding the link can open it without logging in**. Links can be shared, recorded in access logs, or forwarded off-site, and the plugin does not authenticate each request. We recommend:

* enabling hotlink protection (Referer allow-list) on the storage / CDN side to reduce embedding by other sites;
* keeping genuinely private documents (contracts, ID scans, internal material) out of the file space — it is meant for post images and public attachments;
* for files that must stay private, use storage you control with your own authentication, or leave "delete local file after upload" disabled.

= Are paid downloads through my theme still safe when I use cloud storage? =

Not completely. Attachment download buttons in themes such as Zibll usually validate the purchase state and nonce first, then check whether the link falls under the site's own `uploads/` directory:

* While the file is still local, PHP streams it out and the permission check is effective;
* Once cloud storage has taken over and the local copy has been deleted, the theme cannot resolve a local path and degrades to a 302 redirect to the storage / CDN URL — **the purchase check is effectively bypassed**.

The plugin does not intercept that redirect today. When a real need for both direct-link protection and purchase validation appears, the intended direction is to intercept the download before the theme does and have the plugin proxy the output or issue a short-lived presigned URL. Meanwhile, disable "delete local file after upload" so files stay local if you need that layer.

== Screenshots ==

The plugin's screens are in Chinese at present. An English localisation is not shipped yet; the admin UI is rendered from server-side strings, so an English release is possible once a translation is contributed.

== Changelog ==

= 1.33.4 =

* Changed: **plugin tables now share the `{prefix}sakura_*` prefix** — `Support\Table_Prefix` + `Table_Prefix_Migration` run before any query in `Plugin::boot()` / `Activation::run()` and move the 25 legacy tables (`sio_sync_*` x6, `sio_s3_*` x2, `sio_url_rewrites`, `sufm_*` x16) with one atomic `RENAME TABLE` to `sakura_sync_*` / `sakura_s3_url_rewrites` / `sakura_userfiles_*`; the 16 `sakura_lottery_*` tables are unchanged. Success writes `sakura_imgopt_table_prefix_version=1`; on conflict or failure the legacy names stay and the migration retries; `fast-search.php` picks the prefix by marker and `Uninstaller` drops both names.
* Fixed: **the lottery environment self-check now works with Redis cluster PING** — `Wp_Redis_Connection::ping()` calls the underlying connection's `ping()` first and falls back to `command('ping', [])` when it is missing, so `RedisCluster::ping() expects at least 1 argument` is no longer reported as an abnormal response.
* Fixed: **the Environment Overview failure chain now leaves searchable diagnostics** — layout saves are read back and rolled back on partial writes instead of reporting false success; environment probes fail independently; bootstrap / manifest encoding failures no longer print empty JSON; React save, navigation and error boundaries retain page/card/action, status, reference, original cause and stack without logging nonces, cookies or complete request bodies.
* Changed: **logging and diagnostics are now one plugin-wide contract** — added `15-日志与诊断.md`, unifying `Support\Error_Logger`, severity, event naming, logging boundaries and sensitive-data rules; added the `recovered()` warning channel and a severity argument on `sakura_tools_error_log`; business code no longer calls `error_log()` directly, `Folders.php` uses the shared entry point, and `S3\Log` is explicitly a debug / compatibility channel.
* Changed: **logging boundaries now cover all six outermost runtime surfaces** — all 145 REST routes wrap callback and permission_callback through `Rest_Route`, admin renderers are guarded by the `Menu` boundary, and 9 AJAX hooks, 9 admin-post hooks, 31 CLI commands, 16 cron hooks and 13 worker entries go through `Support\Boundary`; one failure is recorded once with a reference and a generic user message, while expected business failures stay unlogged.
* Fixed: **first-paint JSON failures no longer print an empty node** — the 20 views encode bootstraps through `Support\Bootstrap::encode()`, which records a reference and stops with 500; a renderer with no payload no longer renders a blank page.
* Fixed: **the sync screen's missing-media count failed on MySQL 8.0.22+** — `object_key` is varbinary and `regexp_like` refuses a binary column with a utf8mb4 pattern (ERROR 3995); the three derived-suffix patterns in `Attachment_Adopter::missing()` / `count_missing()` are now bound as `CAST(%s AS BINARY)`. Before, `missing_media` was silently 0, "restore media rows" did nothing, and WP_DEBUG_DISPLAY printed the error into the REST response.
* Tests / docs: new table-prefix migration tests, Redis cluster ping tests, logging contract and boundary tests (`Error_Logger` / `Boundary` / `Rest_Route` / `Bootstrap` / registration-point scan) and `AttachmentAdopterQueryTest` (predicate-shape lock and a plugin-wide varbinary column scan); 02 / 03 / 04 / 05 / 06 / 10 / 14 / 15, DECISIONS and the READMEs updated.
* Scope: no option-key, REST-route or hook-semantics changes; table names move atomically from the legacy `sio_*` / `sufm_*` prefixes to `sakura_*` (automatic migration, legacy names kept and retried on conflict); still 6 modules and 23 admin tabs. Tests: 1324 / 6867 assertions / 5 skipped.
= 1.33.3 =

* Changed: **card placement is derived from content shape** — Layout::shape() / plan() decide whether a card may take half a row from its declared shape or field structure, and Payload_Contract::replate() recalculates every card's row/column/span at the payload boundary; hand-written spans are retired. A new readout shape lets the four system diagnostics pair 2x2, while composite / table / chart always take a full row.
* Changed: **fields share a three-band layout (label / control / notes)** — the PHP Field and React shared/ui.jsx follow one contract, notes moved below the control; new field--w-short / url / fit width descriptors, the span.field__unit unit convention and card--stack two-band cards. Numbers, selects and URL fields across System, Image, Storage, Files, Lottery and Queue size to content and declare units.
* Changed: **the System tab is renamed Environment Overview**; the layout card joins it as the closing row, so page width, card style and gaps sit beside the four diagnostics; all five layout numbers use width=fit with a px unit.
* Changed: **Storage** — the monitoring card takes a full row with the three alert thresholds side by side; connection fields cap short inputs at 360px and URLs/keys at 560px with provider and key notes; upload-advanced selects size to content and its numbers gain units and accessible labels.
* Changed: **File space** — policy numbers gain MB / count / % / depth / request units and shrink to 80px; the Zibll table uses field__unit and stacks per role on narrow screens instead of overflowing; the appearance hex input sizes to content and the apply button matches the swatch height.
* Changed: **Thumbnails** — the scenes card runs three columns and the size table declares px / % units; Lottery rules, board and fulfilment, queue dispatch, sync ignore and Zibll controls reuse the same fields and spacing tokens.
* Fixed: **the card-radius default (18) disagreed with the token (22)** — Appearance::DEFAULTS and the inline-style check now follow --g-radius-card, so a radius of 18 actually takes effect.
* Polish: more admin CSS is tokenised (components, System, Storage, Files, Image, Lottery); added --g-field-cols and --g-check-gap field variables.
* Tests / docs: six new admin contract tests (placement invariants, appearance defaults, kickers, storage card descriptors, system layout card, thumbnail card tokens); 03 / 02 / 10 and the READMEs updated.
* Scope: no table, option-key, REST-route or hook-semantics changes; still 6 modules and 23 admin tabs (the System tab is renamed only). Tests: 1257 / 6473 assertions / 5 skipped.

= 1.33.2 =

* Fixed: the 1.33.1 sender backfill only covered rows linked from the outbox. Early notifications sent before the outbox existed (for example "删除已完成") had no `theme_message_id` to join, so they still showed sender `0`. The repair now updates outbox-linked rows first, then matches the plugin's own notification title set; the `sufm_notification_sender` marker moves to `2`, so sites that already ran 1.33.1 run it once more.
* Scope: one-time sender backfill and its marker only; no table changes, option-key renames, REST routes or hook-semantics changes.

= 1.33.1 =

* Unified: the three dialog implementations (PHP `Modal`, React `Prompt` / `Dialog`, native `confirm()`) now share one header — the mascot and uppercase kicker are removed, the title is centred on the card axis, and card radius/inset are 15px via new `--g-dialog-*` tokens. The scrim, Esc, focus return and Tab cycling are unchanged. The file cabinet's rename / new folder / move / delete dialogs lose the pink mascot as well.
* Fixed: save bars are disabled again until something changes — object storage (connection, upload advanced, sync ignore list, queue dispatch), the seven Zibll cards, performance and thumbnail scene fields compare the draft against the server value with a shared `same()`; after a successful save the draft is re-seeded from the response, so clamped or normalised values also return to the disabled state.
* Fixed: thumbnail scene fields wrote to the wrong path (`draft.thumb.thumb` instead of `draft.scenes.*`), which made every scene appear empty after saving.
* Fixed: the "Users & review" tab had no active item — the legacy `files-queue` page id maps to the `review` tab now; a page-contract test asserts exactly one active tab per page.
* Fixed: in-app notifications showed `0` as the sender when deletion ran from cron (`send_user` defaulted to user 0). Messages now set `send_user='admin'`, which Zibll renders as "系统消息"; delivered rows linked from the plugin outbox are backfilled once.
* Database: no table changes; one new option `sufm_notification_sender` (backfill marker) is removed by the uninstaller. No manual migration.
* Scope: dialog chrome, save bars, thumbnail fields, review tab and notification sender; no option-key, REST-route or hook-semantics changes. Tests: 1242 / 6347 assertions / 5 skipped.

= 1.31.1 =

* Fix: the "suggested next step" line in the sanction dialog sat flush against the dialog's left edge. It was rendered as a field hint with no horizontal padding; it is now a dialog-level note (caption plus body) sharing the fields' gutter (18px at 782px and below). All three ladder messages verified.
* Fix: the typed-confirmation input for permanent bans was 4px left of the fields. `.dialog__gate` pads 22px to compensate for `.dialog__body`'s 26px in the shared `confirm()`, but in this dialog it is a sibling of the form grid; the padding is now scoped to this dialog and `confirm()`'s geometry is untouched.
* Fix: copy key split — `sanctionSuggestLabel` added and `sanctionSuggest` reduced to a bare `{reason}` placeholder, so the note no longer reads "suggested next step: recommendation: …". Key names do not break existing values; no data, route or hook changes.
* Docs: 23 references pointed at a non-existent `assets/ui/src/files-queue/` directory (that is the page id; the directory is `files-review/`) and are corrected; UI rules gained a section on padding for form dialogs.
* Chore: internal hosts and absolute paths in tests and helper SQL replaced with placeholders. No runtime behaviour changes.
* Tests: 1021 tests / 4638 assertions / 5 skipped; PHPStan level 5 clean; PHPCS and PHPCompatibility both 0 errors / 0 warnings.

= 1.31.0 =

For the full changelog of previous versions, see README.md and the releases page. Entries before 1.31.1 are maintained in Chinese in the canonical readme.txt.

== Upgrade Notice ==

= 1.31.1 =

Layout fix for the sanction dialog under File space → Users & review, plus documentation corrections. No data, route or hook changes; no migration needed.
