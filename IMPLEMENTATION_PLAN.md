# Implementation plan

1. Verify pinned APIs in ARCHITECTURE.md. Scaffold using official redirect example. Gate on lint, SDK checks, build and ZIP inspection.
2. Independent encrypted storage and catalog. Test truncation, tampering, bounded memory and deletion independence. Queue stopped/live capture with quota refusal, restart and crash reconciliation.
3. Restore to a fresh allocation or explicitly confirmed existing target. Validate before writes, reject unsafe entries and test cross-node startup/data equality on disposable servers. No automatic destination deletion.
4. Add policy scheduling, retention and deletion guard. Require proven complete capture including databases before destructive automation. Test concurrent pruning, interrupted workers and failure injection.
5. Prove database round trips, portability, malicious import rejection, catalog reconstruction and recovery from independently stored keys. Test access isolation, schedules disabled until success and low disk conditions.

Release requires real integration tests. Source review and local fixtures alone cannot satisfy these gates.

## 0.1.0 status

| Phase | Implemented and checked locally | Remaining acceptance gates |
|---|---|---|
| 0 | Pinned Panel and daemon source, native provider, permissions, routes, SQLite migrations, SDK build, official stage and ZIP extraction | Install and upgrade on the official image, scheduler discovery, browser rendering and user sessions |
| 1 | AES-GCM streaming, authenticated manifest, 64 MiB fixture with 8 MiB PHP peak, space preflight, wrong key and corruption rejection, metadata with real egg export, access filtering | Live remote backup and native cleanup, stopped and running consistency, actual disk exhaustion, retries after forced worker interruption |
| 2 | Source row deletion, reconstruction, fake new provisioning and HTTP write with expected bytes, tar validation, disabled schedule creation code | Real cross-node startup, existing empty target, schedule timing and interrupted replay. In-place nonempty replacement, automatic recovery snapshot, subuser mapping, egg import, startup automation and complete resource rollback are outstanding |
| 3 | Protected and active archive retention tests, registered guard invoked directly against forced deletion, opt-in restricted deletion code, cron policies | Live UI and Application API guard, verify every failed capture keeps source, concurrent races, automatic stage resumption, cancellation, usage ceilings, automated purge, global policy, notifications and complete audit history |
| 4 | Portable encrypted round trip with synthetic SQL, truncated inputs, CLI offline recovery and catalog rebuild | Real MariaDB and MySQL exports/imports, malicious SQL and schema review, credentials and TLS compatibility, host remapping, cross-panel tests and lost-pool recovery |

PHP lint, Pint, TypeScript, Vite and the upstream package checker passed. Standalone PHPStan level 3 reported unresolved dynamic Eloquent properties and query methods. No Larastan-clean result. No Docker runtime was available. Do not promote this preview based on mocked results.

## Disposable integration protocol

1. Install the ZIP on a clean Panel 2.0.0 with isolated Redis, SQL, a private archive dataset and two HTTPS Wings 1.13.6 nodes. Create distinct admin, owner, subuser and unrelated identities. Check denial for unrelated UUIDs, application keys on admin routes and non-admin download sessions.
2. Create a server with a spare backup slot, deterministic application fixture, nested and large files, additional allocations, variables, disabled tasks and an associated database. Record byte hashes, database row counts, startup output and native backup IDs. Capture stopped, live and stop/restart variants. Check source state, credential redaction and original backup preservation. Repeat at quota and with a full staging dataset.
3. Verify the catalog and an independent offline export. Delete only the disposable source through the Panel. Rebuild the catalog, select replacement IDs on the second node and verify the fresh UUID, skipped scripts, disabled schedules, file hashes and database contents after explicit SQL import. Remap secrets, start manually and verify the application. Repeat with an empty existing target. Confirm nonempty targets are refused.
4. Kill a worker during each transfer, revoke access, break TLS, corrupt a frame, change an allocation and force a failed native backup. Verify no false success, no unsafe replay, no source deletion and no automatic deletion of destinations. Check quarantine under a competing restore and a protected archive. Test the contracted delete action only with expendable data and a verified second copy.
5. Restore a snapshot on another pool with the independent key. Check that key loss and unknown formats fail closed. Record exact image digests, runtime versions, logs stripped of sensitive values, hashes and pass/fail results before release.
