<?php

namespace ServerArchives;

use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

final class CaptureChecks
{
    public static function transport(Node $node, bool $delete = false): void
    {
        if ($node->scheme === 'https') {
            return;
        }
        if ($node->scheme !== 'http') {
            throw new OperationBlocked('The Wings node must use HTTP or HTTPS.');
        }
        if ($delete) {
            throw new OperationBlocked('Archive & Delete requires HTTPS. Use an ordinary capture for HTTP nodes.');
        }
        if (ArchiveConfig::values()['allow_http'] !== true) {
            throw new OperationBlocked('Wings uses HTTP. Configure HTTPS or, on an isolated trusted network, enable “Allow HTTP Wings nodes” in Server Archives settings.');
        }
    }

    public static function space(float|false $free): void
    {
        if ($free === false) {
            throw new OperationBlocked('The worker cannot read free space. Run server-archives:check-storage in the worker container.');
        }
        if ($free <= 67108864) {
            throw new OperationBlocked('The archive directory needs more than 64 MiB free plus space for the backup.');
        }
    }

    public static function quota(Server $server): string
    {
        if (config('backups.default') !== Backup::ADAPTER_WINGS) {
            throw new OperationBlocked('The Panel backup driver must be wings. Check APP_BACKUP_DRIVER on the Panel and workers.');
        }
        $limit = (int) $server->backup_limit;
        if ($limit < 1) {
            throw new OperationBlocked('Native backups are disabled for this server. Set its backup limit to at least 1.');
        }
        $used = $server->backups()->nonFailed()->count();
        if ($used >= $limit) {
            throw new OperationBlocked("Native backup slots used: $used/$limit. Increase the server backup limit to at least ".($used + 1).' for the temporary archive backup.');
        }

        return "$used/$limit native backup slots used";
    }

    public static function power(Server $server): string
    {
        try {
            $state = Daemon::server($server)->details()['state'] ?? null;
        } catch (DaemonConnectionException) {
            throw new OperationBlocked('The worker could not read the Wings power state. Check node connectivity, port and TLS settings.');
        }
        if (! in_array($state, ['offline', 'running'], true)) {
            throw new OperationBlocked('Wings did not report a stable power state. Wait until the server is running or offline and retry.');
        }

        return $state;
    }
}
