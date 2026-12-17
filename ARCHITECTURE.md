# Server Archives architecture

Source review before implementation, 16 December 2026

| Component | Pinned source | Evidence |
|---|---|---|
| Panel and SDK 2.0.0 | 21303c33a5202a54a65ca01fdd13bbae56174805 | app/Extensions/ExtensionProvider.php, packages/sdk, app/Services/Extensions/Scaffolding |
| Wings 1.13.6 | 4ff4cae99a0c84c3823013ec91d381701d232a2d | router/router.go, router/router_server_backup.go, server/backup.go |
| Official extensions | 2a1232df2f0a374e5f9efe492822d3e2b0999e12 | redirect, scripts/check.mjs and stage.mjs, build.yml |

Source compatibility targets only. Wings branch v2 is an old development branch. No live pairing verified.

ExtensionProvider boot defers registerApiRoutes, registerPermissions (ext.server-archives.*), registerSchedule and wrapAction. Use loadExtensionMigrations, native manifest screens and SDK setup. Server routes need explicit authorization beyond membership. Use Laravel ShouldQueue with persistent operation rows and scheduler reconciliation. A shared local filesystem lock serializes extension work per UUID. No source foreign keys. A disabled extension cannot enforce policy or process work reliably.

Panel app/Actions/Backups/InitiateBackup supports locking and explicit ignores. Never override quota, which could rotate backups. Require spare capacity. Wings uses .pteroignore when ignore is empty. Use a nonempty comment for full collection. CompleteBackup stores SHA1 and bytes. GenerateBackupDownloadLink issues a temporary node URL. Verify against completion data and independently authenticate local artifacts before DeleteBackup. Poll boundedly instead of relying on OperationCompleted delivery.

RestoreBackup passes a local backup identifier to Wings. No supported local backup upload route. For portability validate archive entries before writing via authenticated Wings file endpoints. Reject links, special entries and over-budget expansion. CreateServer::create accepts skip_scripts and start_on_completion, derives node from allocation and generates UUID. Never auto-run imported egg scripts. Keep schedules disabled. Explicitly resolve identities again.

Admin and Application ServerController both inject DeletesServers. ExtensionProvider::wrapAction permits a contract guard including withForce. DeleteServer calls Wings before model deletion and emits OperationCompleted afterwards. Model events cannot protect this path. No guarantee for direct calls, disabled extensions, concurrent writes or external node access. Standard deletion bypasses protection unless a guard is active.

DatabaseHostGateway targets MySQL/MariaDB. Dumps require matching client binaries and isolated credentials. Never feed untrusted SQL to a privileged connection. Live snapshots can be inconsistent and even stopped servers lack atomicity across external writers. External mount contents are outside scope.

Trust boundary includes panel operators, workers, node endpoints and local archive directory. Protect keys independently. A valid checksum alone cannot authenticate imports. Never expose environment, signed URLs or raw exceptions in status. Publication via same-filesystem rename precedes catalog commit. Reconcile from authenticated manifests after a crash.
