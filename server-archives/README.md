# Server Archives

**Development preview for disposable testing only.** Built against Panel 2.0.0, SDK 2.0.0 and Wings 1.13.6 source. Live Docker, Wings and SQL recovery have not been certified. Keep independent tested backups. Leave deletion disabled during evaluation.

## TrueNAS SCALE with the official Panel Docker image

Use a dedicated ZFS dataset. The following host-to-container mappings assume /mnt/tank/pterodactyl. Apply them in the TrueNAS app configuration. Mount the same directories at the same paths in every separate Panel worker or scheduler. Never mount them into game servers or Wings. No Docker socket or privileged container is needed.

| Host suffix | Panel mount | Purpose |
|---|---|---|
| archives | /archives | Archive data, staging, locks and quarantine |
| extensions | /app/extensions | Installed native code |
| extension-assets | /app/public/assets/extensions | Published UI assets |
| var | /app/var | Docker entrypoint environment and persisted Panel settings |

Keep normal Panel database, Redis and other existing service persistence. Inspect the actual container with `id nginx` and provision the archive dataset for that UID and GID, mode 0700 with no additional ACL grants. The official image uses nginx for PHP and manages extension directory ownership. Run maintenance commands as the same user so that archives remain accessible. Use a canonical path without a trailing slash. Reserve capacity for Wings staging, archive ciphertext, SQL, imports, snapshots and quarantine. A 64 MiB safety margin on estimated capture space cannot guarantee free space during concurrent transfers or ZFS quota changes.

## Extension settings

After installing and enabling the package, open **Admin → Extensions → Server Archives → Settings**. Panel stores these settings in its database. No SERVER_ARCHIVES_* variables are required. Set the directory to the path inside the containers. The host dataset must still be mounted into the Panel and workers.

For a first installation, generate a key once with `openssl rand -base64 32`, save a separate copy in a secure password manager and paste it into **Archive encryption key**. Panel encrypts this setting using APP_KEY and masks it on subsequent visits. Keep APP_KEY and the archive key backed up independently. Offline recovery needs the original archive key. Save the settings and run **Test storage** on the administrator Server Archives page.

For an upgrade, leave existing environment variables in place until you save the current values, including the **same key**, in Settings. An empty key field preserves a saved key or falls back to SERVER_ARCHIVES_KEY. It does not copy the environment key to the database. After saving, remove optional legacy variables from all containers together and verify an existing archive. The form blocks replacing a configured key while catalog rows exist. Changing directories does not relocate files. Drain operations and move the complete dataset before changing paths.

| Native setting | Behavior |
|---|---|
| Archive directory | Defaults to /archives |
| Archive encryption key | Required 32-byte key encoded in Base64 |
| Maximum expanded size in bytes | Per tar or SQL dump, default 107374182400 |
| Maximum import size in bytes | Combined portable members, default 107374182400 |
| Allow HTTP Wings nodes | Off by default. Applies to ordinary captures and restores for all nodes configured with HTTP. Archive & Delete still requires HTTPS. |
| Enable Archive & Delete | Off by default. Enable only for disposable tests |
| Block ordinary server deletion | Off by default. Blocks contracted deletion except installing servers. Enabling this alone blocks both deletion paths |

Panel-wide settings remain in the deployment. Use PTERODACTYL_EXTENSIONS_ENABLED=true and APP_BACKUP_DRIVER=wings.

Use a real asynchronous queue. The pinned image includes a scheduler and a worker listening to high,standard,low. Jobs use low and a 7200 second timeout. Configure REDIS_QUEUE_RETRY_AFTER or DB_QUEUE_RETRY_AFTER above that, for example 7500, and sufficient worker shutdown grace. Keep a scheduler running every minute. Recycle worker processes after installation or configuration changes. Do not allow two scheduler installations to run different configurations. Use trusted HTTPS Wings endpoints and certificates. A free native backup slot is required. There is no quota override.

Copy the ZIP into the Panel container and use these commands from /app.

```sh
php artisan p:extension:install /tmp/server-archives.zip --enable
php artisan queue:restart
php artisan schedule:list
```

The enable operation runs migrations. Reload the Panel. Use the admin storage test to check configuration, writability and free space. Run a small disposable capture and restore before testing retention. There is no automatic mount discovery. Verify the dataset remains present after a container recreation.

## Diagnose a failed backup

In the worker container, run `php artisan server-archives:check-capture SERVER_UUID` from /app with the full server UUID. This read-only command checks storage, native backup slots and the Wings power state. It does not create a backup, change the limit, start or stop the server, or test the initiating user's permissions.

For a node configured with HTTP, prefer HTTPS. On an isolated trusted network you can opt in under **Admin → Extensions → Server Archives → Settings → Allow HTTP Wings nodes**. This applies to every HTTP node and leaves HTTPS nodes unchanged. HTTP transmits credentials, signed download links and server data without transport encryption. Local archive encryption only protects stored data. Do not use HTTP over a public or shared network.

After an upgrade, restart queue workers to load the new code. Save the setting and use **Retry capture** on the failed ordinary archive. A server with zero native backup slots needs at least one. When all slots are used, increase the limit by one to preserve existing backups.

## Diagnose the archive directory

If Settings rejects a new path, check the error on **Archive directory**. The Panel needs the absolute container path, for example `/archives`. A missing path can also mean PHP cannot traverse a parent directory. A canonical path error shows the resolved location. Check the mount before accepting any change.

Open **Server Archives → Scheduled captures and local storage → Test storage** to inspect the saved path. The report includes the resolved path, available space, Unix mode, directory and process UID/GID when available, and read, write and traversal checks. A private writable directory also gets a temporary file creation, write, sync and removal test. The key check reports only format validity. It cannot prove the key decrypts previous archives.

Run `php artisan server-archives:check-storage` from /app inside each separate worker container as the worker user. Compare the results with the Panel report. Check bind mounts, read-only flags, parent permissions and TrueNAS ACLs when they differ. Matching reports alone cannot establish that containers share the same underlying dataset. The command returns a nonzero exit code on failure. Keep reports private because they include filesystem paths and numeric identities.

## Operator workflow

Administrators use Server Archives. Server owners and subusers with ext.server-archives.view or ext.server-archives.create use the server page. Stop and restart additionally require the corresponding control permissions. Root administration is required for cross-server operations, downloads, deleted sources, policies, lifecycle changes, imports and SQL capture. The server screen requires view permission. Do not grant create to untrusted users without storage monitoring.

1. Select a source by full UUID, name the archive and set optional exclusions. Empty exclusions send a comment to suppress the default .pteroignore. Native Wings file collection can omit sockets and empty directories. Stop first for a more consistent snapshot. Prevent SFTP access, external writes and scheduled tasks during maintenance. An active application can change files during backup.
2. Follow the stage and status. The archive and latest operation have separate states. A cleanup failure can leave a complete archive and temporary Wings backup. Check power after failures. Retry a failed ordinary capture only after inspecting the reported stage. An ambiguous native request, hard worker termination, interrupted provisioning or partial restore requires operator reconciliation. Never remove the only backup. Inspect UUID.part staging and locked native backups during maintenance with workers paused.
3. Review archive details. Download the encrypted SAR1 file via an authenticated administrator session. Import on a system with the same trusted archive key. Browser imports are synchronous and capped at 128 MiB or the lower reverse proxy/PHP limits. For large files run `php artisan server-archives:import /private/archive.sar` inside the container. Use `php artisan server-archives:rebuild` to recover missing catalog rows.
4. For new servers supply current numeric owner, egg, node and allocation IDs. Resolve and review the egg manually. The primary allocation determines the actual node. New servers skip installation scripts and automatic startup. Existing targets must be empty, have no active schedules and be confirmed by UUID. Take a separate recovery archive first. Existing restores write files only. Do not use this on a live target. The file API rejects denylisted paths. Links, special entries, PAX and GNU extensions are rejected before replay. An authenticated archive containing unsupported entries can require offline recovery.
5. Confirm data, startup settings, credentials and resource limits. Optionally recreate schedules disabled on new servers. Review every task and grant subuser access manually. Mounts are informational. Reconnect external resources and start manually only when ready. Compare application data against a known fixture. The extension cannot prevent an operator or user from starting or editing a destination independently.
6. Schedules use Panel time and create live unprotected files-and-metadata archives. Re-saving a source replaces its policy. Set enabled off to stop scheduled captures. A zero count or age disables that limit. Count covers unprotected scheduled captures. Age is recorded when each archive is created. Protected and busy archives are skipped. Expired archives are renamed to UUID.expired. Quarantine consumes space until separately purged by the administrator. Confirm off-pool recovery before any purge.

## Permanently delete an archive

In **Admin → Server Archives**, open **Details** and verify the archive UUID. Select **Unprotect** first if needed. Choose **Delete permanently**, enter the full archive UUID and confirm. This removes the local archive files, catalog entry, artifact records and associated operation history. You can also delete quarantined archives and clear failed captures with partial files. The original server, native Wings backups, scheduled policies, downloaded copies and ZFS snapshots remain untouched. Snapshots can retain disk space. Empty lock files may remain for synchronization.

Deletion is irreversible. Quarantine remains available when you want to retain the files. Protected archives, active operations and in-progress downloads block deletion. Unexpected files, symlinks or an invalid completed manifest require inspection. If deletion stops after some files were removed, correct the underlying filesystem or database issue and use **Retry permanent deletion**. Do not restore or reimport that UUID until deletion finishes.

## Experimental SQL support

Only the admin creation form can request database dumps. Only associated Panel definitions are discovered. The stock Dockerfile specifies mysql-client. Verify that /usr/bin/mariadb-dump and /usr/bin/mariadb exist and support the options before use. The per-database account must be able to connect from workers using verified TLS and have sufficient privileges for triggers, events and routines. The worker needs writable /dev/shm for private temporary option files. Inspect orphaned sar- files after forced termination. The client timeout is 1800 seconds within the overall job timeout.

See the [MariaDB dump manual](https://mariadb.com/docs/server/clients-and-utilities/backup-restore-and-import-clients/mariadb-dump) and [client manual](https://mariadb.com/docs/server/clients-and-utilities/mariadb-client/mariadb-command-line-client). Single-transaction dumps cannot guarantee consistent nontransactional tables, concurrent DDL or a single snapshot across files and databases. Definers and routines may require manual intervention. SQL restore requires a new server, a selected database host and a client address permitted by the host. Use only trusted exports. The Panel generates fresh accounts and databases named sID_restored_N in definition order. Inspect the destination database page, update credentials and configuration manually and verify every import. No connection strings are rewritten. Failed provisioning or import can leave partial resources.

## Deletion and maintenance

The optional deletion action requires typing DELETE followed by a space and the full UUID. It stops the source, checks a protected indefinite file archive, authenticates the tar and calls the wrapped Panel deletion service. It rejects attached databases, mounts, active schedules and transfers. Failure can leave the source stopped. Standard deletion normally bypasses archiving. The optional guard covers the enabled contract paths only. Disabled extensions, installing servers, direct calls and external changes can bypass it. No distributed fence spans the entire Panel and Wings. Never rely on this guard as your sole protection.

Snapshot the dataset, database and keys before upgrades. Replicate snapshots to another pool or independent system and test recovery. Local storage alone cannot survive pool loss. Drain jobs and pause policies before replacing the package with `php artisan p:extension:install /tmp/server-archives.zip --replace --enable`. Restart workers and revalidate. To uninstall, drain jobs, disable with `php artisan p:extension:disable server-archives`, then use `php artisan p:extension:remove server-archives`. Keep the dataset, application sources and keys. The extension contains no uninstall routine that erases archives. See the source distribution FORMAT.md for offline recovery.
