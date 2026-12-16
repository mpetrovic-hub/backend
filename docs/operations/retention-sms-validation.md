# SMS retention validation

## Read when

- Validating Variant 2 scheduling, continuation, exact receipts or a large first cleanup.
- Preparing the separately authorized deployment and operational reviews in #233 and #189.

## Local test boundary

Use the existing standalone `tests/retention-engagement-tests.php` harness with a disposable MariaDB and real SQLite. It refuses credentials without an explicit loopback TCP DSN. `KIWI_RETENTION_TEST_CREDENTIALS_FILE` points to a private, untracked JSON file containing `dsn`, `username` and `password`; the DSN has the form `mysql:host=127.0.0.1;port=PORT;charset=utf8mb4`. Never use Production credentials or a forwarded Production connection. The harness creates a random `codex_test_72_...` database and drops only that database in its normal teardown.

The primary actions are the public source scheduler and SMS worker. The audit repository, MySQL originals/summary and SQLite archive/receipt tables are the persistent contract being verified. Inject scheduling failure only at the WordPress boundary and contention through real generation locks. Preserve the original protected-row and full-payload assertions when arranging a smaller work allowance to stop after a copy. No synthetic traffic is sent to Production or external Aggregator endpoints.

Run the applicable modes with the disposable credentials.

```sh
php tests/retention-engagement-tests.php --sms-daily-variant2
php tests/retention-engagement-tests.php --sms-daily-variant2 copy-missing
php tests/retention-engagement-tests.php --sms-daily-variant2 receipt-missing
php tests/retention-engagement-tests.php --sms-daily-variant2 incident-failure
php tests/retention-engagement-tests.php --sms-daily-variant2 changed
php tests/retention-engagement-tests.php --sms-daily-variant2 protection
php tests/retention-engagement-tests.php --sms-archive-batches variant2
php tests/retention-engagement-tests.php --sms-recovery
php tests/retention-engagement-tests.php --sms-scheduling
php tests/retention-engagement-tests.php --sms-continuation
php tests/retention-engagement-tests.php --sms-continuation web
php tests/retention-engagement-tests.php --sms-heartbeat
php tests/retention-engagement-tests.php --sms-timeout-recovery
php tests/retention-engagement-tests.php --sms-throughput budget
php tests/retention-engagement-tests.php --sms-throughput deadline
php tests/retention-engagement-tests.php --sms-throughput interrupted-loop
php tests/retention-engagement-tests.php --sms-publication guards
php tests/retention-engagement-tests.php --sms-publication publisher-held
php tests/retention-engagement-tests.php --sms-publication worker-held
php tests/retention-engagement-tests.php --sms-late-sale
php tests/retention-engagement-tests.php --sms-sales-budget proof
```

Compare the saved run with the independently read MySQL originals, counters and SQLite rows and receipts. Check one audit per live run, the current payload and exact receipt for each deletion, and unchanged older reports and Summary. In both missing-proof cases, retain exactly 123 of 173 originals after 50 confirmed deletes, block the run and record a single critical event. Report tests that deliberately interrupt a callback separately from regular timing.

Also run `php tests/run-tests.php`, PHP lint and `git diff --check`. When testing a Windows checkout on Linux, use a private export with the unchanged native archive-health bundle. With `git -c core.autocrlf=false archive`, verify the read-brake C file matches `source_sha256` in the manifest before running the native checks.

## Real WordPress callback checks

`tests/retention-sms-wordpress-engine.php PRIVATE_ROOT ACTION` uses an actual separately installed WordPress, actual `wp-cron.php`, persisted MySQL options and fresh PHP processes. Validate the official WordPress source/checksums before execution. The static private `wordpress/wp-config.php` must select `DB_NAME=codex_test_198_wp_<12 hex characters>`, `DB_HOST=127.0.0.1:PORT`, `WP_ENVIRONMENT_TYPE=local`, a loopback `WP_HOME`, prefix `s198_`, `DISABLE_WP_CRON=true`, and `WP_HTTP_BLOCK_EXTERNAL=true`. Link the reviewed backend snapshot as the local plugin, keep its archive outside that WordPress directory, disable automatic updates and set the fixture row budget to 1,000. The harness refuses another target before bootstrap; it intercepts installation mail locally. It creates 2,000 synthetic eligible originals plus two protected originals, four groups and nontrivial counters. No real credentials or customer content are used.

Install `tests/fixtures/retention-sms-cron-fault.php` as a MU plugin **only in that private fixture**, and define `KIWI_SMS_WP_FIXTURE_ROOT` as its private root. Its CLI/local/database guards make it inert outside the fixture; the backend never loads or installs it. With `KIWI_SMS_WP_FAULT=abort-start`, it kills its own local PHP child only after the start-marker UPDATE, before readback. With `abort-copy`, it kills only after a positive copy-count checkpoint UPDATE, before readback. The ordinary plugin callback and WordPress's event consumption remain real.

Run `install`, then `fixture`. A cold `php PRIVATE_ROOT/wordpress/wp-cron.php` must repair the deliberately missing SMS continuation despite the existing daily event. Inspect the same audit after each controlled process death. The `expire-lease` action advances only the **local fixture's** transient clock boundary and `due` makes only its own event due, so these checks do not claim real elapsed Cron delays. Continue cold `wp-cron.php` processes through normal completion, then run `verify`: all 2,000 full original payloads and exact receipts, the <=500-ID package bound, protected rows, unchanged summary, unchanged old failed audit, final local archive integrity and exactly one successful-run timeout recovery must pass.

For the approved reference case, keep one isolated WordPress, MariaDB and SQLite copy for the seven scheduled triggers. Use the actual persisted schedule and real WordPress callback path. Keep the 60-second follow-up interval in the simulation. Record requested and executed callbacks, verified counts, remaining rows and any missed or occupied trigger. On the seventh run read the report and both growth observations under the same run ID. Run the separate higher-volume and interruption scenarios on fresh copies. [Agreed fixture and results](https://github.com/mpetrovic-hub/backend/issues/232)

## Shared SMS lifecycle regression cases

With the same disposable loopback credentials, run `--sms-parity CASE` through `tests/retention-engagement-tests.php`. Cases are `after-snapshot`, `after-snapshot-unconfirmed`, `marker`, `no-op`, `receipt`, `receipt-event-failure`, `receipt-audit-failure`, `preview`, `disabled`, `disabled-before-failure`, `disabled-after-failure`, `disabled-commit-ack`, `disabled-begin-ack`, `disabled-reconnect`, and `disabled-nested`.

The receipt fixture actually removes an exact current SQLite receipt at the post-copy verification boundary. MySQL triggers separately refuse the critical event, blocked-audit update or final completion. Require persisted blocking, one critical event, unchanged pending JSON/cursors/originals, no further work on repeated daily/worker invocations and no false timeout recovery. The after-observation failure must retain real completion and exactly one successful-run recovery, while refused final completion must leave that recovery absent. A real no-op must not claim archive verification.

Preview and disabled fixtures compare full original rows and summary values, require both growth observations with the actual candidate count, and check absent archive creation/recovery. Refused observations roll back the entire disabled admission. Test adapters lose actual BEGIN/COMMIT acknowledgements or switch to a second real MariaDB connection before an observation INSERT; no orphan rows or open disabled audit may remain. A caller-owned transaction is neither committed nor rolled back. These controlled local faults are not Production repairs or permission to restore an archive.

Two additional boundaries are `disabled-commit-reconnect` (a successful empty COMMIT on a new connection must not acknowledge rolled-back admission) and `receipt-delete` (remove a confirmed receipt under the held generation lock after an earlier deletion has committed; the remaining packet must block without rotating its receipt identity). Their pre-fix cases reproduce the corresponding gaps. Both original-content changes and valid newer archive versions must still follow the ordinary recopy/recheck path.

## Synthetic volume and historical benchmarks

For a synthetic volume check of Variant 2, run `--sms-scale smoke steady` or `--sms-scale smoke interrupted`. The latter checks a smaller open packet, a shared-file write from another retention source, generation lock contention and daily recovery after a failed continuation registration. The `full` profile retains 659,321 eligible and 26,175 initially protected rows and the same independent verification of every persisted original and SQLite receipt. The profile uses fresh callbacks with persisted state and does not wait for Cron.

The legacy worker's group statistics and deletion-manifest profiles belong to the previous implementation. Reproduce their published evidence with the test driver and backend from the same historical revision. The separate statistics tooling remains available for targeted legacy history analysis. The active Variant 2 worker acceptance follows #232 and does not continue a packet from the previous release. [Previous validation protocol](https://github.com/mpetrovic-hub/backend/blob/9e4f7c4a5dd7af538f30c30ffacdd9764f8a437f/docs/operations/retention-sms-validation.md)

## Controlled deployment and rollback

1. Confirm the reviewed integration revision, local evidence and separately authorized release. Verify Production remains paused and the source retains 90 days. Follow [#233](https://github.com/mpetrovic-hub/backend/issues/233).
2. Before switching versions, check the installed version, frozen settings and open-run state under the existing SMS source lock. Rule out an active or concurrent start. Wait for an open, blocked or unclear run. Keep earlier run reports and all progress intact.
3. Deploy the reviewed version between runs and verify the installed revision, pause, schedule, other retention settings and archive protection. The activation has its own authorization.
4. After the approved resumption, observe the first complete naturally scheduled live run with real candidates. Reconcile MySQL counts, exact SQLite copies and receipts, continuation and events for the same run ID. Link the evidence to [#233](https://github.com/mpetrovic-hub/backend/issues/233) and [#189](https://github.com/mpetrovic-hub/backend/issues/189).
5. A separately approved rollback also waits for a verified no-open-run boundary. Keep receipt-blocked state available for the controlled recovery decision.
