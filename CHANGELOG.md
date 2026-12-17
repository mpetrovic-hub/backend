# Changelog

Changes are listed by date (newest first). Only medium-impact or higher updates are included.

2026-12-17:
- [Landing statistics cleanup] Provide a versioned external check/apply artifact for the later separately approved legacy-table removal. Reuse the early WP-CLI lifecycle; gate on compatible application and full schema, stop on unavailable locks, and verify absence plus full schema without transferring or archiving the discarded totals. (#241)
- [Landing statistics] Remove legacy per-landing KPI totals and the public KPI report from the application and regular schema setup. Keep session, CTA, SMS handoff, Sale attribution, daily Statistics and CSV paths, including exactly-once SMS variant CTA1 counting with truthful response fields. Existing legacy totals remain for the separately approved external removal and Production checks. (#239, #240)

2026-12-08:
- [SMS retention lifecycle] Preserve confirmed completion and timeout recovery when only the final growth observation fails; share the existing critical receipt-incident producer, persist receipt blocks and stop ordinary continuation until controlled recovery. Record verified-receipt audit status and both growth observations for preview/disabled starts, with guarded atomic disabled admission. Extend real-engine fault, WordPress and full-volume validation. Merge, deployment and operational acceptance remain separate. (#198)

2026-12-07:
- [SMS retention recovery] Restore missing continuations from an open audit at the next ordinary WordPress cron bootstrap, confirm a start heartbeat before data work, and report bounded wait/failure reasons. Separate comparison definitions from the server release label so a proven label-only change forces a full safe group recheck with scope, baselines and receipts retained; unknown or materially changed checking bases remain blocked. Add real WordPress process-death and actual MariaDB-version transfer checks. Merge, deployment and operational acceptance remain separate. (#198)

2026-12-04:
- [SMS retention continuation] Process multiple verified packages within one bounded worker, preserve resumable review phases after a missing event, wait without invalidating unchanged history on temporary archive-lock contention, and confirm the next SMS cron event. Bound repeated history transfer with an invocation-local validated cache and use the existing evidence-page allowance. Preserve the 500-ID package/lookup cap, frozen scope, current-row receipts and accepted tracking/statistics rules; add real-engine recovery and complete-volume validation. Merge, deployment and operational acceptance remain separate. (#192)

2026-12-03:
- [Handoff raw-context compaction] Add an explicit preview/apply WP-CLI artifact for one signed, bounded packet. Remove only device hints proven redundant with the seven dedicated columns, preserve retained JSON bytes, recheck current age/settings/archive ownership and report estimated versus confirmed byte savings. Keep rollout manual, require separate authorization after the production preview, and preserve existing archives and regular retention. (#134)

2026-12-02:
- [Landing-page favicons] Add optional validated per-page PNG metadata and a shared renderer icon link using the existing media base. Configure the four approved motifs across eight pages, preserving shared files for related designs and keeping invalid or missing favicon settings nonblocking. Media upload and deployment remain separately authorized. (#191)

2026-11-27:
- [SMS assignment retention] Add a disabled-by-default 90-day cleanup for SMS variant assignments. Dry-runs measure all seven group counters across MySQL and verified SQLite history. Live runs use the approved conditional correction, store the group finding and verify each original before deletion. Late SMS and confirmed sales retain their original variant association. Blocked groups appear in the retention status. Deployment, the production dry-run and activation follow the separate checklist in #189. (#183–#188)

2026-11-12:
- [DB Retention Archive Health] Implement the weekly VPS copy-verification capability with bounded restricted SSH export, durable generation-bound Pending/results, safe abort, idempotent acceptance and independent daily freshness monitoring. Prepare the controlled runner, limits and inactive scheduling artifacts; retire the regular Hostinger check while retaining explicit diagnosis, confirmed recovery, native read brake and all retention protection. Deployment, live functional checks and activation remain separate pending operations. (#157, #160–#165)

2026-10-20:
- [Engagement Retention] Accept a missing TK-zone daily summary only after a separate complete empty-day proof across live/archived Sessions and completed Sales. Preserve rejection for Sessions without Engagement/Page Load, missing or failed sources, Main coverage and existing Session cleanup. Checkpoint bounded probes and revalidate archive growth before the final live query so resumed proofs cannot overlook Sessions transferred into an archive. Keep the absent-summary evidence and proof result in the existing daily audit. (#72)

2026-10-15:
- [Engagement Retention] Persist disabled new starts as complete terminal audits in their guarded INSERT, preserving source retries after insert failure and frozen settings for existing active runs. Avoid abandoned skipped audits and false cron timeouts after a failed finalization update. (#72)
- [Engagement Retention] Separate the Engagement worker from the Session/Handoff cleanup implementation through a shared worker-support base without source/worker flows. Preserve the dispatcher and safety contracts; clarify the independently bounded before/after audit observations and their distinction from committed delete counts. Commit initial source schema, batch identity, snapshots and receipts atomically; expose a new generation only after its complete first commit without replacing an existing archive. Bound live coverage pair pages to their day while retaining date-independent Session protection and complete conflict checks. (#72)

2026-10-13:
- [Engagement Retention] Add default-off `landing_session_engagements` after Sessions/Handoffs, with a 14-day `updated_at` calendar cutoff, resumable preparation/Dry-run, separate complete-day Main/TK 2-% / five-CTA-event gates, and the fixed historical statistics exception. Preserve live-session protection, verify complete mutable snapshots/receipts before guarded delete plus atomic audit progress, and lock the unique key during engagement writes. Add external NOCASE archive read-index preparation, MySQL-first/newest-generation Engagement version selection, stale-checkpoint protection and smaller-budget/post-delete recovery. Serialize Engagement audit creation across connections, retain start retries on preparation failure, and bind renewed snapshots to their current receipt with atomic bounded counter updates. Include real SQLite/MariaDB concurrency/interruption checks and the separate rollout/Fraud/Billing activation contract. (#72)

2026-10-06:
- [DB Retention Archive Health] Require a repository-owned Linux read brake in the actual PHP/PDO health child, prove both fixture rates before each full archive scan, and fail closed on missing pacing, file identity or supported read path. Preserve the full SQLite check, WAL gates, generation lock and corruption contract. Raise the default/maximum supervision and corruption handoff budget to 7,200 seconds; document reproducible native builds and a rollback that keeps the external check stopped until safe. (#138)

2026-09-24:
- [FR NTH SMS Allocation] Select the eight approved weighted `fr_sms_v2` entries from an NTH-owned configuration for eligible France one-off landings. Keep selection generic, preserve existing assignments/tokens and experiment switches, and document tested application-only return to the version-aware #122 release with both generations retained. Production rollout remains separately authorized.

2026-09-21:
- [SMS Assignment Generations] Prepare version-aware assignments, summary identities and all seven counters while preserving the original legacy allocation. Retain stored bodies/tokens including future download phrases. Add the separate resumable online migration and explicitly selected permanent schema metadata checks; no Production rollout or new FR allocation is included.

2026-08-31:
- [NTH Premium SMS] Treat `submitMessage` as accepted only for readable HTTP-2xx XML with `resultCode=100`; persist rejected result diagnostics as terminal `mt_submit_failed`, avoid false pending blocks, and track service-correlated NTH submit incidents through the shared Operational Event lifecycle without request credentials or subscriber/session data.

2026-08-26:
- [Operational Events] Added source-correlated `retention_cleanup_skipped` incidents for real, durably audited `coverage_gate_failed` Session cleanup runs. Events carry bounded diagnostics already produced by the gate, repeat per later affected run, and resolve once after a real persisted completion; disabled, lock-active, Dry-Run, and no-gate Handoff paths remain excluded.

2026-08-25:
- [DB Retention Cleanup] Registered `landing_handoff_events` as a second normalized retention source with a default-off, dry-run, 21-day policy and no landing-summary coverage gate. The daily scheduler and bounded worker now dispatch source-keyed jobs in stable registry order while preserving argumentless landing-session worker compatibility; Handoff cleanup reuses the shared frozen-scope, SQLite receipt, corruption-gate, lock, cursor, and archive-before-delete contract.

2026-08-24:
- [Database Deployments] Corrected the Issue #96 landing-session engagement rename preflight to accept the one verified complete historical `2026-07-20-1` physical column order alongside the canonical contract order. Column metadata remains strict per name, index metadata remains strict, rename snapshots continue to preserve physical order, and arbitrary third orders fail closed. Added regression coverage and clarified the required fresh rehearsal fixture.

2026-08-20:
- [Database Deployments] Fixed the landing-session engagement rename preflight to normalize MariaDB/WordPress `information_schema`'s unquoted `NULL` default marker while preserving quoted `'NULL'` values as contract drift. Added regression coverage for both representations.
- [Landing Session Engagements] Renamed the shared landing-engagement repository and canonical table contract to `Kiwi_Landing_Session_Engagement_Repository` and `wp_kiwi_landing_session_engagements`, centralized the active table name, and separated the generic repository from the explicitly injected Premium-SMS soft-flag evaluator without changing fraud rules.
- [Database Deployments] Added the external, versioned `landing-session-engagements` check/apply/rollback artifact for the atomic table rename from schema `2026-07-20-1` to `2026-07-23-1`. It verifies complete column/index metadata, rebuilds and validates both managed analytics views for apply and rollback, and blocks partial target-table/predecessor-version states from the generic database apply. The generic runner never performs the historical rename.

2026-08-04:
- [DB Retention Archive Health] Registered the missing `kiwi retention` WP-CLI command container so the external `kiwi retention archive-health` command and its `check`, `diagnose`, and `unblock` modes are available under WP-CLI 2.12. The command-registration test double now rejects missing parent command containers to cover the production bootstrap contract.
- [DB Retention Archive Health] Opened Health PRAGMA checks through an immutable read-only SQLite URI so `diagnose` and scheduled checks no longer create WAL/SHM sidecars. A pre-existing non-empty WAL or rollback journal now fails closed before the PRAGMA instead of letting an immutable snapshot ignore uncheckpointed committed rows or pages requiring crash rollback.

2026-08-01:
- [DB Retention Archive Health] Moved archive-wide SQLite health checks out of retention WP-Cron into an external WP-CLI process. Retention cleanup remains archive-before-delete and resumes safely from persisted SQLite receipts after interrupted runs. (#112)
- [DB Retention Archive Health] Replaced the broad controller, campaign, quarantine, and automatic-recovery design with the lean external `check`, read-only `diagnose`, and confirmed `unblock` contract. Only a completed non-`ok` SQLite check may block retention writes; availability faults remain separate. (#114)
- [DB Retention Archive Health] Hardened the corruption and recovery handoff: health checks and cleanup share non-waiting generation locks, unavailable safety gates fail closed, and repair or replacement requires explicit, verified operator action.

2026-07-23:
- [Database Deployments] Replaced the external runner's unbundled `eval-file --hook` dependency with a repository-owned WP-CLI 2.12 command loaded through `--require`. Database `status`/`apply` now schedule on `plugins_loaded`, fail closed on lifecycle/API errors, and terminate before normal `init` side effects.

2026-07-22:
- [Database Deployments] Removed automatic schema and historical one-time migrations from normal WordPress runtime. Added an explicit WP-CLI `status`/`apply` deployment gate with real schema postconditions, legacy-structure blocking, exclusive apply locking, verified static seeds, and schema-version persistence only after complete success.

2026-07-20:
- [Operational Events] Added the append-only `wp_kiwi_operational_events` foundation with centralized credential masking, incident lifecycle/correlation, idempotent writes, bounded reads, Retention stale/recovery events, and a daily batched 180-day cleanup.

2026-07-15:
- [DB Retention Cleanup] Added 30-minute stale-run detection and job-boundary audit heartbeats for scheduler/worker phases. Before-cleanup snapshot failures now fail closed; after-cleanup snapshot failures remain visible as completed-run warnings after successful archive/delete work.

2026-07-13:
- [Landing Pages] Completed the filesystem-only landing-page migration: removed retired configuration/template fallbacks, kept the registry-root override, and updated runtime documentation and regression coverage. Rollback is now deployment-based.

2026-07-07:
- [Auth Cache] Extended the frontend tool auth gate to mark protected tool responses as LiteSpeed no-cache via `litespeed_control_set_nocache` and purge auth redirect targets with `litespeed_purge_url`, preventing stale cached login pages from persisting after timeout re-login.

2026-07-06:
- [Landing Analytics] Added a safe default-off/dry-run worker for compacting old `wp_kiwi_landing_page_sessions.raw_context` rows into `landing_session_raw_context_compact_v1`. The worker uses bounded set-based SQL, persists its last result in `wp_options`, and leaves existing SQLite retention archives untouched.

2026-07-02:
- [DB Retention Cleanup] Split landing-page-session retention cleanup into a bounded scheduler/worker flow. The daily scheduler now freezes a gated `target_max_primary_key`, writes pending worker state to `wp_kiwi_retention_cleanup_runs`, and schedules `kiwi_retention_cleanup_worker`; the worker archives/deletes chunks by archived primary-key evidence, resumes by persisted cursors, and records partial/completed/failed worker phases.
- [DB Retention Coverage Gate] Made the landing-page-session coverage gate use the intended selective deep-compare policy: hard light totals still run for every candidate date, while dimension deep compares are limited to the retention edge, the first hard blocker, and up to two CTA-warning dates. TK-zone light totals now restrict handoff aggregation to the current PID allow-list's landing sessions before joining handoff events, keeping the read-only production gate path well below cron timeout limits.
- [DB Retention Archive] Optimized SQLite archiving for landing-page-session retention by wrapping archive-row and archive-batch-row inserts in one transaction, reusing prepared statements, and using a single batch archive timestamp. Production-like measurement against the 135,322-row backlog cut the archive step from roughly 112.6 seconds to roughly 24.1 seconds without weakening archive-before-delete.

2026-06-30:
- [DB Retention Coverage Gate] Reworked the landing-page-session retention coverage gate to use date-bounded Main/TK-zone checks with `passed`, `partial`, and `failed` outcomes. Partial coverage now archives/deletes only up to the effective verified cutoff, persists requested/effective diagnostics in `gate_results_json`, and treats small CTA diffs plus sales diffs according to the documented warning policy.

2026-06-29:
- [Landing Funnel Daily Summary Refresh] Split the combined landing-funnel daily summary cron into independent Main and TK-zone refresh jobs with separate hooks, locks, last-result options, and log prefixes. The legacy combined hook is unscheduled during normal bootstrap.
- [Landing Funnel Daily Summary Refresh] Optimized the Main summary handoff aggregation by joining handoff events directly to canonical landing sessions with cross-midnight latest-landing anti-join protection, while keeping sales facts on durable `attribution_metric_date` snapshots and preserving the retention coverage gate's fail-closed comparison contract.

2026-06-17:
- [DB Retention Audit] Added a read-only production database size, growth, dry-run retention, and summary-coverage report for the cleanup planning sequence. The report identifies raw landing analytics as the main storage pressure, recommends a 14-day storage-pressure window for landing raw tables, confirms no click-attribution TTL backlog, and documents summary coverage gaps that must block later cleanup until resolved or accepted.

2026-06-08:
- [Premium SMS Fraud / NTH FR One-off] Replaced the old blanket MO-based 24h duplicate block with a pending-MT guard plus configurable `completed_sale_cooldown_days` after completed one-off sales. Terminal failed MT reports such as NTH `-9 Delivery failed` can now retry, while fraud snapshots are subscriber-only and include billing outcome, sale correlation, and normalized aggregator status fields.

2026-06-01:
- [Landing Device Dimensions] Seeded the exact device model-to-brand map from the UA device research notes, added a daily observed-unknown model harvester with a configurable distinct-session threshold, and cached per-request exact model lookups so repeated model keys avoid duplicate database reads. Observed `(unknown)` mappings remain review placeholders and do not block safe normalizer heuristics.
- [Landing Funnel Daily Tkzone Summary Refresh] Changed the tkzone daily summary refresh to join engagement rows directly by canonical `landing_key` and `session_token` instead of materializing an `engagement_sessions` CTE. Production read-only timing on a large day dropped from roughly 109 seconds to roughly 3 seconds with identical aggregate totals. Tkzone refreshes now also use the `KIWI_LANDING_FUNNEL_TKZONE_SUMMARY_PIDS` allow-list, defaulting to pid `106`, so affiliate traffic without zones is excluded by design.

2026-05-31:
- [Landing Funnel Daily Summary Refresh] Changed the main daily summary refresh to join engagement rows directly by canonical `landing_key` and `session_token` instead of materializing an `engagement_sessions` CTE. On production-sized day chunks this lets MariaDB use the existing landing-session engagement lookup and avoids the slow derived-table join that could exceed `max_statement_time`.

2026-05-30:
- [Landing Funnel Daily Summary] Slimmed the main `wp_kiwi_landing_funnel_daily_summary` contract around canonical landing-session facts. The main summary no longer stores or filters by `tkzone`, no longer calculates `median_hidden_seconds`, counts handoff metrics with the handoff event uniqueness contract, assigns next-day handoff carryover to the latest matching landing-session day before the handoff event, and includes completed sales only through `wp_kiwi_sales.attribution_metric_date`; schema migration rolls existing main-summary rows up to the new slim `dimension_hash` basis before dropping retired columns, and leaves those columns in place if consolidation fails so the rollup can be retried safely.
- [Landing Analytics] Added a trusted-proxy client-IP resolver controlled by `KIWI_TRUSTED_PROXY_CIDRS`. Landing sessions now persist coarse `client_ip_version` and `client_ip_prefix` buckets from the resolved client IP, sales snapshots copy only those stored buckets, and daily summary refreshes read stored session buckets instead of parsing raw IPs in SQL. Trusted proxy requests without a usable forwarded client and legacy sessions without stored buckets remain `(unknown)` for sales and summary IP dimensions. The Statistics table and CSV still expose only coarse buckets, while normal IP dropdown filters were removed.
- [Landing Analytics] Added temporary `KIWI_CLIENT_IP_RESOLUTION_DEBUG` diagnostics for trusted-proxy rollout. During rollout this is enabled by default and can be disabled with `KIWI_CLIENT_IP_RESOLUTION_DEBUG=false`; landing-session raw context records only safe metadata such as supported/unsupported client-IP header names, candidate counts, proxy-trust state, and resolution reason. Raw forwarded header values and candidate IPs are not stored.

2026-05-29:
- [Landing Device Dimensions] Added a shared device-context normalizer plus exact model-to-brand map table for landing analytics. Landing sessions, sales snapshots, daily summary rows, Statistics filters, and CSV export now use normalized `device_brand`, `os`, `os_version`, and `browser` buckets instead of the legacy `android_version` summary dimension.
- [Landing Analytics] Added canonical landing-session dimensions on `wp_kiwi_landing_page_sessions` for provider, flow, country, `pid`, `tksource`, `tkzone`, and normalized `browser_language`. Landing-session rows now preserve source parameters even without `click_id`, and the daily summary uses those session columns instead of repairing dimensions from engagement or handoff events.

2026-05-28:
- [Landing Funnel Daily Summary] Added coarse IP dimensions to `wp_kiwi_landing_funnel_daily_summary`: `client_ip_version` and `/24` or `/48` `client_ip_prefix` buckets are now part of aggregation, filtering, Statistics UI, and CSV export while raw `client_ip` and `client_ip_hash` remain excluded from summary reporting.

2026-05-27:
- [Landing Funnel Daily Summary Refresh] Changed the production refresh from one multi-day aggregate query to per-day chunks with per-day transactions, date+step failure diagnostics, source-table composite indexes, and index-friendly completed-sales date filters. Handoff grouping keeps adjacent cross-midnight attempted/hidden events attributed to the first handoff date, and hourly refreshes always include a prior-day carryover even when the configured lookback is zero. The default seven-day rolling window remains supported.
- [Landing Funnel Daily Summary Refresh] Fixed prepared SQL wildcard escaping in the daily summary aggregation refresh so device/browser LIKE patterns no longer break `$wpdb->prepare()`. Empty database error details during refresh delete/insert failures now persist a diagnostic fallback error for operations.

2026-05-26:
- [Statistics Daily Summary Read Path] Switched the protected Statistics UI and CSV export to read from `wp_kiwi_landing_funnel_daily_summary`, adding date, landing/source/device filters plus CTA1/CTA2/CTA3, handoff, and sales summary columns while keeping legacy statistics views available for debug. Added summary-table indexes for the device/browser filters used by the new read path.
- [Landing Funnel Daily Summary Refresh] Added an hourly WP-Cron rolling refresh for the daily funnel summary with a default seven-day lookback plus today, transient locking, persisted last-run status, and visible success/failure logging.
- [Landing Funnel Daily Summary] Added the schema-managed `wp_kiwi_landing_funnel_daily_summary` table plus a bounded recompute service for daily landing/source/device funnel aggregates. The summary counts distinct landing/session traffic with engagement fallback, step-specific CTA1/CTA2/CTA3 engagement, handoff diagnostics, and completed sales from durable `wp_kiwi_sales` snapshots with `(unknown)` buckets for missing dimensions.

2026-05-22:
- [Landing Analytics] Added additive CTA1/CTA2/CTA3 engagement columns and `cta_step` capture so per-session landing engagement can separate multi-step CTA clicks while continuing to maintain the legacy generic CTA fields for existing fraud and statistics consumers.
- [Sales Attribution Snapshot] Added durable `wp_kiwi_sales` attribution snapshots for confirmed sales, including service/landing/session/source fields, normalized device dimensions, metric date, and landing-session client-IP prefix/hash context. Statistics views now prefer sales snapshot dimensions and only fall back to temporary attribution rows for legacy records.

2026-05-21:
- [Affise Operator] Switched Affise operator reporting from `sub7` to `custom_field1`, mapping the normalized `operator_name` into templates or appending it when absent. Updated attribution/postback documentation, environment guidance, and regression coverage for the dispatcher and persisted-sale enrichment flow.

2026-05-20:
- [Landing Analytics] Added a generic landing UA tracking mode (`disabled`, `onclick`, `onload`), engagement-table UA Client Hints persistence, and a plugin-managed `kiwi_v_one_for_all` analytics view for device/source funnel pivots. Follow-up changes made `onload` the default mode so page-load sessions can be clustered by available device context.

2026-05-19:
- [Statistics UI] Improved the protected statistics report with compact table styling, selectable service/source filters, and datetime-local controls that preserve wall-clock seconds. Added repository support and regression coverage for filter options, malformed datetime rejection, and datetime normalization.
- [Submodule Removal] Removed the `external/codex-control` submodule and cleared the repository submodule metadata from `.gitmodules`. This returns the control repository linkage to a non-submodule state while keeping the backend tree free of the nested dependency.

2026-05-18:
- [Handoff Dedupe] Fixed landing handoff event persistence to use duplicate-safe inserts that return the stored row instead of surfacing duplicate-key `wpdb::insert` errors. Added DB-backed regression coverage for duplicate handoff events while preserving a single stored row.

2026-05-17:
- [Statistics] Added a protected `[kiwi_statistics]` traffic-source funnel report backed by a plugin-managed `kiwi_v_load_to_cta_by_tksource_tkzone` view, with timeframe/source filters, median Load-to-CTA metrics, completed-sales rates, CSV export, tests, and operations/architecture documentation.

2026-05-16:
- [Statistics Windowing] Fixed the traffic-source funnel statistics view so completed-sale metrics are timestamped and filtered by `wp_kiwi_sales.completed_at` instead of `created_at`. This keeps delayed callback/retry conversions in the reporting window where the sale actually completed.

2026-05-15:
- [Legacy Fallback] Disabled legacy `KIWI_LANDING_PAGES` fallback by default so active landing routes resolve from filesystem entries unless the rollback switch is explicitly enabled. Updated production behavior docs and regression coverage for active filesystem routes and explicit legacy rollback.
- [UA Hints] Added optional UA Client Hints telemetry for click-to-SMS handoff events, including schema migration coverage, REST sanitization, tracker injection, and a server-side disable switch. Follow-up coverage ensures disabled telemetry clears stored UA hint fields and raw context.
- [LP6 V2] Refined the `lp6-fr-v2` cookie popup layout, typography, spacing, and selection control, replacing the static selection marker with an actual checkbox input and checked-state styling.

2026-05-14:
- [No Changes] No medium-impact or higher commits landed in repository history on 2026-05-14.

2026-05-13:
- [LP6 V2] Added the `lp6-fr-v2` France one-off Premium SMS landing-page variant with dedicated markup, NTH integration metadata, responsive hero assets, CTA tracking, service disclosures, and cookie popup behavior. Follow-up styling tightened the cookie popup sizing, typography, spacing, and mobile layout.

2026-05-12:
- [Schema Version] Bumped the plugin DB schema version to `2026-05-12-1` so existing installs rerun `dbDelta` migrations for the `tksource`/`tkzone` columns introduced with traffic-source tracking.

2026-05-11:
- [Affise Params] Updated the click-attribution/postback architecture contract to use the real Affise sale template (`clickid`, `secure`, `goal`, `status`) and documented supported optional parameters with `action_id` uniqueness guidance. Clarified dispatcher behavior so only template-declared parameters are emitted and `secure={secure}` is required in Affise sale templates.

2026-05-10:
- [Logging Cleanup] Removed temporary DIMOCO/NTH debug `error_log` instrumentation from callback handling, digest generation, client request/response paths, and blacklist batch polling to reduce production log noise while keeping behavior intact. Deleted obsolete debug-only callback/patch artifacts that were no longer part of the active integration path.

2026-05-09:
- [Rate Accuracy] Fixed SMS-body variant summary updates so event increments no longer distort derived conversion-rate fields during the same write. Added repository regression coverage with a `wpdb`-backed test double to verify persisted counters and recalculated rates remain consistent.

2026-05-08:
- [SMS Variants] Added the FR click-to-SMS SMS-body variant experiment with stable visible-token assignment mapped back to internal `transaction_id`, including new assignment/summary persistence and adapter/service wiring. Extended KPI and conversion attribution handling plus docs so assignment, handoff, and conversion events are recorded and analyzable by variant.

2026-05-07:
- [Control Submodule] Replaced the in-repo `codex-control` directory with an `external/codex-control` submodule and updated prompt content through subsequent same-day commits. This keeps prompt governance versioned at the integration boundary while preserving repository wiring via `.gitmodules`.
- [Review Workflow] Added a dedicated `codex-reviewer-dispatcher` GitHub Actions workflow and refined planner/implementer dispatcher instructions, naming, and prompt-posting behavior. These changes standardize multi-role Codex orchestration in CI-facing automation flows.

2026-05-04:
- [LP5 Variant] Introduced the new `lp5-fr_v2` landing-page variant by replacing the previous LP4 preload-test assets with dedicated LP5 v2 HTML/CSS/integration files. Follow-up commits normalized the variant directory naming to `lp5-fr-v2` and refined its stylesheet presentation.

2026-05-03:
- [LP6 Polish] Refined the `lp6-fr` landing-page presentation by emphasizing key SMS action words in the hero heading and tightening hero/image spacing. Also adjusted LP6 typography and visual balance to improve above-the-fold clarity.

2026-05-02:
- [No Changes] No medium-impact or higher commits landed in repository history on 2026-05-02.

2026-04-30:
- [LP2 Refresh] Updated `lp2-fr` landing-page content and presentation by switching hero/logo assets, tightening layout styling, and aligning premium-SMS disclosure/contact details with current FR copy. Follow-up integration updates normalized host routing defaults for LP2/LP6 to use the shared `your.joy-play.com` hostname.

2026-04-29:
- [No Changes] No medium-impact or higher commits landed in repository history on 2026-04-29.

2026-04-28:
- [Asset Rewrite] Extended filesystem landing-page rendering to rewrite local `./...` candidates in `srcset` and `imagesrcset` through the effective asset base URL while preserving non-local candidates, with regression coverage for router and gallery preview paths. Updated LP3/LP4 hero markup and docs to align responsive preload and image candidate handling with the renderer behavior.
- [Fraud Signals] Changed Premium SMS MO engagement evaluation so `unknown_link` is recorded as link-audit context and no longer treated as an engagement soft-flag reason. Updated fraud monitor/shortcode behavior and tests so flagged views exclude unknown-link-only rows while keeping genuine soft-flag reasons visible.

2026-04-26:
- [No Changes] No medium-impact or higher commits landed in repository history on 2026-04-26.

2026-04-25:
- [LP Variant] Added the `lp4-fr-img-preload-test` landing-page variant and expanded landing-page registry naming support to accept optional `-<variant>` suffixes, with docs updated for variant path/hostname behavior. Added regression coverage to ensure suffix-based filesystem entries are discovered and parsed correctly.
- [Auth Cache] Hardened frontend tool authentication responses by sending explicit no-cache headers on tool access checks and login-form rendering in `Kiwi_Frontend_Auth_Gate`. This prevents stale cached auth pages and aligns behavior across origin and CDN cache layers.

2026-04-24:
- [Hero LCP] Improved Joyplay LP4 hero-image loading behavior by adding explicit intrinsic dimensions and `fetchpriority="high"` on the main visual in `landing-pages/lp4-fr/index.html`. This reduces layout uncertainty and prioritizes hero delivery for faster Largest Contentful Paint.

2026-04-23:
- [Fraud Monitor] Wired the hidden `kiwi_fraud_flow_key` request filter through the Premium SMS fraud shortcode so backend filtering applies consistently to fraud-signal and landing-engagement rows, with regression coverage. The shortcode UI remains unchanged and intentionally does not expose a visible flow field.

2026-04-22:
- [Fraud Docs] Updated architecture and operations documentation to describe premium-SMS fraud monitoring as a combined volume-and-engagement capability with source-context snapshots (`pid`, `click_id`). Added explicit propagation notes from attribution through landing engagement telemetry into fraud snapshots and updated production validation guidance for the fraud shortcode.

2026-04-21:
- [Fraud Monitor] Added Premium SMS fraud-monitoring foundations with a dedicated signal repository/service, shortcode UI, and plugin/config wiring, then extended the shortcode with service dropdown filtering and all-services loading. Follow-up commits added click/page-load derived fraud metrics and exposed `signal`, `click_id`, and `delta` fields with regression coverage.
- [PID Tracking] Extended tracking attribution to persist `pid` through capture, KPI routes, repositories, and fraud/engagement services so monitoring outputs retain partner context end-to-end. Included test updates across the touched service and shortcode paths.

2026-04-19:
- [Gallery Routing] Updated landing-pages gallery URL derivation to align with proxy/public-host routing by preferring `https://<hostname><backend_path>` outside URLs over dedicated-root host links.
- [Test Coverage] Added regression coverage for NTH sales persistence-failure handling and DIMOCO blacklist batch lookup callback gating around authoritative `request_id` behavior.

2026-04-18:
- Hardened Lily HLR success handling by separating transport success (`http_success`, any HTTP 2xx) from business success (`status=OK` and `hlrStatus` in `OK|SUCCESS`).
- Preserved richer failure diagnostics for Lily HLR outcomes by keeping `status_code`, provider `messages`, and raw response body context in non-success cases.
- Added end-to-end Lily client+parser tests covering `200 + OK + SUCCESS`, `2xx + OK`, `2xx + bad/empty body`, and `non-2xx` behavior to prevent regressions.

2026-04-17:
- Updated FR landing-page integration configs for VPS/public-host deployment across LP2/LP3/LP4/LP5, including dedicated-path handling for LP5.
- Added VPS endpoint runbook documentation and linked it from the docs index to standardize production endpoint verification.

2026-04-16:
- Added a frontend auth gate for internal tool shortcodes (HLR lookup, DIMOCO refunder/blacklister, landing-pages gallery), including login/logout flow and regression tests.
- Expanded multi-domain DNS/CNAME routing guidance and test coverage for host-agnostic backend-path resolution behind proxy setups.
- Fixed NTH operator-name resolution fallback by using `operator_code` when no mapped operator name is available.
- Added `pid` persistence into sales attribution flow (including sanitization, repository write path, and tests), enabling durable partner-ID retention.
- Stabilized LP5 integration metadata syntax for multi-host deployment so configuration remains parse-safe.

2026-04-15:
- Added the new `lp5-fr` landing-page variant with HTML, styles, and integration metadata.
- Hardened NTH FR submit-message contract by propagating `session_id` to `sessionId`, requiring it in strict template validation, and blocking MT submission when missing.
- Improved DIMOCO callback resolution for shared-secret ambiguity by accepting safely verifiable callbacks, preserving resolution metadata, and expanding tests.

2026-04-14:
- Fixed DIMOCO refund callback handling when order ID is missing by adding digest-based service fallback resolution with repository-routing test coverage.
- Added async refunder callback polling by `request_id` to surface callback results after submit instead of relying only on transaction-id lookup.
- Added postback enrichment with `sub7=operator_name` and resolver/dispatcher persistence to improve attribution payload quality.
- Refactored landing KPI reporting to use summary-table aggregation flow and updated KPI routing/service tests accordingly.
- Corrected NTH FR one-off behavior by fixing operator-code fallback and aligning default MT text output.

2026-04-13:
- Introduced landing KPI tracking foundations (router hooks, KPI REST routes, repositories/services, and end-to-end tests).
- Added `lp4-fr` landing page assets and integration wiring.
- Fixed local landing-page asset path resolution in the router with explicit regression coverage.
- Added landing-page variant-agent implementation and related integration documentation/tests.
