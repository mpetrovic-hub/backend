# SMS retention validation

## Read when

- Validating SMS worker continuation, review recovery, exact receipts or a large first cleanup.
- Preparing the separately authorized deployment and operational review in #189.

## Local test boundary

Use the existing standalone `tests/retention-engagement-tests.php` harness with a disposable MariaDB and real SQLite. It refuses credentials without an explicit loopback TCP DSN. `KIWI_RETENTION_TEST_CREDENTIALS_FILE` points to a private, untracked JSON file containing `dsn`, `username` and `password`; the DSN has the form `mysql:host=127.0.0.1;port=PORT;charset=utf8mb4`. Never use Production credentials or a forwarded Production connection. The harness creates a random `codex_test_72_...` database and drops only that database in its normal teardown.

The primary actions are the public source scheduler and SMS worker. The audit repository, MySQL originals/summary and SQLite archive/receipt tables are the persistent contract being verified. Inject scheduling failure only at the WordPress boundary and contention through real generation locks. Preserve the original protected-row and full-payload assertions when arranging a smaller work allowance to stop after a copy. No synthetic traffic is sent to Production or external Aggregator endpoints.

Run the relevant real-engine modes with this private environment:

```sh
php tests/retention-engagement-tests.php --sms-recovery
php tests/retention-engagement-tests.php --sms-scheduling
php tests/retention-engagement-tests.php --sms-continuation
php tests/retention-engagement-tests.php --sms-continuation web
php tests/retention-engagement-tests.php --sms-heartbeat
php tests/retention-engagement-tests.php --sms-version-recheck
php tests/retention-engagement-tests.php --sms-version-recheck legacy-missing
php tests/retention-engagement-tests.php --sms-version-recheck legacy-same
php tests/retention-engagement-tests.php --sms-version-recheck invalid-proof
php tests/retention-engagement-tests.php --sms-version-recheck weights
php tests/retention-engagement-tests.php --sms-version-recheck unconfirmed
php tests/retention-engagement-tests.php --sms-version-recheck unknown-phase
php tests/retention-engagement-tests.php --sms-version-recheck definition-type
php tests/retention-engagement-tests.php --sms-version-recheck definition-nullable
php tests/retention-engagement-tests.php --sms-throughput version-in-loop
php tests/retention-engagement-tests.php --sms-preview
php tests/retention-engagement-tests.php --sms-inventory busy
php tests/retention-engagement-tests.php --sms-inventory page-busy
php tests/retention-engagement-tests.php --sms-inventory correction-busy
php tests/retention-engagement-tests.php --sms-inventory package-busy
php tests/retention-engagement-tests.php --sms-inventory busy-changed
php tests/retention-engagement-tests.php --sms-throughput budget
php tests/retention-engagement-tests.php --sms-throughput deadline
php tests/retention-engagement-tests.php --sms-throughput schema-in-loop
php tests/retention-engagement-tests.php --sms-throughput interrupted-loop
```

The original live, archive-batch, publication, group comparison, protection and sale-history modes remain relevant. Also run `php tests/run-tests.php`, PHP lint and `git diff --check`. On Linux, retain the verified native archive-health test bundle with canonical LF sources; missing build artifacts or a raw source hash mismatch must not be counted as a passing suite.

## Real WordPress callback and database-release checks

`tests/retention-sms-wordpress-engine.php PRIVATE_ROOT ACTION` uses an actual separately installed WordPress, actual `wp-cron.php`, persisted MySQL options and fresh PHP processes. Validate the official WordPress source/checksums before execution. The static private `wordpress/wp-config.php` must select `DB_NAME=codex_test_198_wp_<12 hex characters>`, `DB_HOST=127.0.0.1:PORT`, `WP_ENVIRONMENT_TYPE=local`, a loopback `WP_HOME`, prefix `s198_`, `DISABLE_WP_CRON=true`, and `WP_HTTP_BLOCK_EXTERNAL=true`. Link the reviewed backend snapshot as the local plugin, keep its archive outside that WordPress directory, disable automatic updates and set the fixture row budget to 1,000. The harness refuses another target before bootstrap; it intercepts installation mail locally. It creates 2,000 synthetic eligible originals plus two protected originals, four groups and nontrivial counters. No real credentials or customer content are used.

Install `tests/fixtures/retention-sms-cron-fault.php` as a MU plugin **only in that private fixture**, and define `KIWI_SMS_WP_FIXTURE_ROOT` as its private root. Its CLI/local/database guards make it inert outside the fixture; the backend never loads or installs it. With `KIWI_SMS_WP_FAULT=abort-start`, it kills its own local PHP child only after the start-marker UPDATE, before readback. With `abort-copy`, it kills only after a positive copy-count checkpoint UPDATE, before readback. The ordinary plugin callback and WordPress's event consumption remain real.

Run `install`, then `fixture`. A cold `php PRIVATE_ROOT/wordpress/wp-cron.php` must repair the deliberately missing SMS continuation despite the existing daily event. Inspect the same audit after each controlled process death. The `expire-lease` action advances only the **local fixture's** transient clock boundary and `due` makes only its own event due, so these checks do not claim real elapsed Cron delays. Continue cold `wp-cron.php` processes through normal completion, then run `verify`: all 2,000 full original payloads and exact receipts, the <=500-ID package bound, protected rows, unchanged summary, unchanged old failed audit, final local archive integrity and exactly one successful-run timeout recovery must pass.

For an actual server-release transition, retain a genuine pending copy checkpoint on one disposable MariaDB instance, logically copy that same named fixture database to a second isolated loopback instance, and update **only the private test configuration** to its port. The executed reference check uses MariaDB 11.8.9 and 12.3.4. The next real WordPress callback must persist `sms_recheck` with a changed full schema token, the same definition token, unchanged frozen scope/baselines/pending packet/receipts, no extra copy/delete and no old released groups. Finish and run `verify`. This is a local database-transfer test, never a deployment migration or repair recipe for Production. The standalone `metadata_version` tests separately isolate label-only changes and rejected changed weights; they are not described as an actual engine upgrade.

An engine-version change during the initial `sms_statistics` phase must restart that initial measurement, so its complete archive inventory and first MySQL baseline are admitted before correction. Run `--sms-inventory version-initial-publication` and `--sms-inventory version-partial-publication`: both use a real guarded publication in a separate process after remeasurement and prove that the newly published history is checked before any summary increase.

## Shared SMS lifecycle regression cases

With the same disposable loopback credentials, run `--sms-parity CASE` through `tests/retention-engagement-tests.php`. Cases are `after-snapshot`, `after-snapshot-unconfirmed`, `marker`, `no-op`, `receipt`, `receipt-event-failure`, `receipt-audit-failure`, `preview`, `disabled`, `disabled-before-failure`, `disabled-after-failure`, `disabled-commit-ack`, `disabled-begin-ack`, `disabled-reconnect`, and `disabled-nested`.

The receipt fixture actually removes an exact current SQLite receipt at the post-copy verification boundary. MySQL triggers separately refuse the critical event, blocked-audit update or final completion. Require persisted blocking, one critical event, unchanged pending JSON/cursors/originals, no further work on repeated daily/worker invocations and no false timeout recovery. The after-observation failure must retain real completion and exactly one successful-run recovery, while refused final completion must leave that recovery absent. A real no-op must not claim archive verification.

Preview and disabled fixtures compare full original rows and summary values, require both growth observations with the actual candidate count, and check absent archive creation/recovery. Refused observations roll back the entire disabled admission. Test adapters lose actual BEGIN/COMMIT acknowledgements or switch to a second real MariaDB connection before an observation INSERT; no orphan rows or open disabled audit may remain. A caller-owned transaction is neither committed nor rolled back. These controlled local faults are not Production repairs or permission to restore an archive.

Two additional boundaries are `disabled-commit-reconnect` (a successful empty COMMIT on a new connection must not acknowledge rolled-back admission) and `receipt-delete` (remove a confirmed receipt under the held generation lock after an earlier deletion has committed; the remaining packet must block without rotating its receipt identity). Their pre-fix cases reproduce the corresponding gaps. Both original-content changes and valid newer archive versions must still follow the ordinary recopy/recheck path.

## Large historical Sales profile

The large first-run profile below does not populate confirmed historical NTH Sales. It cannot alone establish bounded Sales processing on a large existing deletion history. Run this additional public scheduler/worker profile with real MariaDB/SQLite and fresh PHP processes:

```sh
php tests/retention-engagement-tests.php --sms-sales-budget
php tests/retention-engagement-tests.php --sms-sales-budget proof
# KIWI_SMS_OTHER_CODE_ROOT is an explicit reviewed pre-fix private source snapshot.
php tests/retention-engagement-tests.php --sms-sales-budget old-to-new
php tests/retention-engagement-tests.php --sms-sales-budget new-to-old
php -d memory_limit=512M tests/retention-engagement-tests.php --sms-sales-scale smoke
php -d memory_limit=512M tests/retention-engagement-tests.php --sms-sales-scale full
```

`full` prepares 660,902 synthetic historical deletion IDs in two audits (249,000 acknowledged deletions from a failed run and 411,902 from a completed successor), real complete SQLite snapshots/receipts, at least 32 million JSON bytes, 300 existing confirmed NTH Sales with self-contained original-MO evidence, 4,242 new candidates and 26,176 protected originals across 126 groups. The actual NTH Sale decoder/original-lookup path must process those Sales; no substitute proof provider or production content is used. It introduces a deliberate Summary deficit, persists five processed Sales, kills only the owned fresh PHP child during the next callback's second Sale, confirms the old durable cursor/hash, then resumes through the public source/worker entries to completion. The final checks cover all original fields, exact unique deletion receipts, all counters/rates, protected rows, unchanged history, archive integrity and ordinary timeout recovery. `smoke` executes the same two-audit flow with 5,000 historical IDs, 40 candidates and 100 protected originals; it still has 300 historical Sales. The focused `proof` regression also warms the older audit before a descending multi-audit read and changes the newer audit while the older receipt is cached.

Record `SALES_SCALE_FIXTURE`, `SALES_SCALE_PROGRESS` and `SALES_SCALE_RESULT`; `KIWI_SMS_SALES_RESULT` can point to a private result file. The report separates actual callback computation and driver wall time, includes real Sale/history read counts from returned callbacks, memory limits/peaks and the saved pre-abort cursor; the killed callback's two begun lookups are recorded separately at its owned-process boundary. It excludes Cron sleep and cannot establish a Production ETA. The baseline regression is the same `--sms-sales-budget` test with `KIWI_RETENTION_TEST_CODE_ROOT` naming the previous reviewed source; its whole-page behavior must fail the partial-cursor assertion. The `proof` case separately checks full-history changes outside the requested ID, changed/missing archive rows, source-lock loss/reacquisition, reconnects and MySQL-first hits. The two compatibility cases save three Sales with one version, then resume the same run with the other version through complete cleanup and exact conversion checks.

When testing a Windows checkout on Linux, use a private source copy whose unchanged read-brake C/library bytes match its existing manifest. Normalize the C source to LF in that private copy only when the resulting SHA-256 exactly matches `source_sha256`; never change the manifest or production bundle to bypass its verification.

## Full first-run profile

`--sms-scale full interrupted` creates 659,321 eligible originals plus 26,175 cutoff-equal/recent rows. Twenty-four gaps in the original IDs put the frozen upper key at 685,520, matching the first Production scope size. A later old import above that frozen key must remain. The deterministic data represents 126 groups, about 92 groups in each 500-ID page, all original columns, UTF-8/quotes/newlines, seven nontrivial counters and approximately 1 KiB of synthetic JSON context per original. It contains no customer content. Source dates span January through August 2026; the frozen cutoff is `2026-08-30 00:00:00` in the controlled WordPress calendar.

The driver starts a fresh PHP process and real database connection for each scheduler/worker invocation. Each child inherits the parent's PHP memory allowance. It includes a real shared-file write by another retention source, waits at the outer and inner lock boundaries, rejected scheduling, next-day source recovery without replacing the run, a genuine small-budget open packet, and a fresh baseline-code worker consuming that new checkpoint. The final candidate continues afterwards. No Cron delay is slept; report callback computation, process/driver wall time and requested wakeups separately.

Prepare an explicit old code snapshot without a worktree, for example by extracting `git archive BASE_COMMIT` into a temporary directory. Set `KIWI_SMS_OTHER_CODE_ROOT` to that directory. The harness loads the snapshot's production classes while retaining the current test driver. This setting must refer to a reviewed local snapshot, not downloaded executable code.

```sh
# KIWI_RETENTION_TEST_CREDENTIALS_FILE points to the disposable loopback database.
# KIWI_SMS_OTHER_CODE_ROOT points to the explicit reviewed baseline snapshot.
php -d memory_limit=3072M tests/retention-engagement-tests.php --sms-scale smoke interrupted
php -d memory_limit=3072M tests/retention-engagement-tests.php --sms-scale full interrupted
php -d memory_limit=3072M tests/retention-engagement-tests.php --sms-scale full steady
KIWI_SMS_SCALE_PARITY=1 php -d memory_limit=3072M tests/retention-engagement-tests.php --sms-scale full steady
```

`smoke` uses the identical flow with 5,000 candidates and 250 recent rows. `steady` omits the injected interruptions and does not require the other snapshot. To run the steady baseline against identical data, set `KIWI_RETENTION_TEST_CODE_ROOT` explicitly to the baseline before starting the same harness. Cross-version small cases are `--sms-throughput old-to-new` and `--sms-throughput new-to-old`, using `KIWI_SMS_OTHER_CODE_ROOT` for the other side.

`SCALE_FIXTURE` identifies the private fixture and `SCALE_PROGRESS` emits phase/count/size/timing observations. `SCALE_RESULT` includes actual callbacks, PHP CPU time, PHP/RSS peaks, state/archive sizes and fingerprints; the per-callback report also contains process I/O deltas. `KIWI_SMS_SCALE_RESULT` can name an explicit local report file outside the repository. Large synthetic archives, context and progress files remain in the reported private temporary fixture directory for inspection; do not commit them. For an intentional developer stop, create `stop-requested` in that exact owned fixture root: the next child refuses to start its callback. An interrupted or stopped run is incomplete evidence and must not be reported as a passing full-volume test.

Acceptance requires exact final totals, no frozen eligible originals left, byte-identical protected originals, unchanged summary counters/rates, an independently computed full-column source/archive fingerprint, an exact current batch receipt and unique deletion-manifest owner for every deleted ID, 500-ID maximum packages, final passed findings and retained initial baselines for all groups, and SQLite `integrity_check=ok`. A profile containing 659,321 IDs or a few sampled pages is not a completed full-flow test. Local elapsed times do not establish Hosting CPU/I/O limits, customer latency or a Production ETA.

## Controlled deployment and rollback

Before a separately approved rollback, inspect the current SMS status. Older SMS code does not understand the new durable receipt-block contract and must not consume a `blocked/receipt_blocked` run. Keep stop-compatible code until the operator approves controlled recovery or a safe no-open-run boundary; do not reset or discard the blocked checkpoint to make rollback possible.

1. Keep merge and deployment separately authorized. Record the reviewed artifact/commit and all local evidence before publication. No SQL schema migration or new persistent checkpoint format is introduced.
2. Immediately before approved deployment, read actual installed code, source settings, open run ID, phase, cutoff, upper key, archive path, counts and current protection. A historical snapshot identifying run 323 is not proof it remains open at rollout time. Never reopen failed run 310 or erase progress/receipts.
3. Use the existing controlled deployment procedure to publish the complete matching PHP bundle at a safe worker boundary. Coordinate active callbacks and the existing Cron/source locks; do not assume setting `enabled=false` cancels a frozen run. Do not edit the server cadence or other retention settings as part of this code change.
4. Read the resulting state and observe naturally scheduled continuation of that same open run. Check counter/cursor progression, exact receipts, group findings, scheduling acknowledgement and operational events. Inspect actual Hosting CPU/I/O/RAM and natural customer response while the denser worker runs; no synthetic SMS, Sale, purchase, replay or postback is permitted on Production.
5. If rollback is approved, restore the prior complete code artifact and retain the compatible stored run/checkpoint. Old code retains its slow single-step behavior and old stale-review vulnerability; monitor it explicitly. An unconfirmed write, missing receipt or protection gate is a stop/inspection reason, not permission to reset a run or restore an archive.
6. Finish #189 only from actual post-deployment regular-run evidence and the operator's acceptance decision. Local success does not authorize activation, restoration, migration, repair, merge or deployment.
