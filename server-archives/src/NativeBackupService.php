<?php

namespace ServerArchives;

use GuzzleHttp\Client;
use Pterodactyl\Contracts\Backups\DeletesBackups;
use Pterodactyl\Contracts\Backups\GeneratesBackupDownloadLinks;
use Pterodactyl\Contracts\Backups\InitiatesBackups;
use Pterodactyl\Contracts\Backups\TogglesBackupLocks;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

final class NativeBackupService
{
    public function begin(Server $s, string $id, array $ignore): Backup
    {
        LocalArchiveStorage::check(config('backups.default') === Backup::ADAPTER_WINGS);

        return app(InitiatesBackups::class)->setIsLocked(true)
            ->setIgnoredFiles($ignore ?: ['# full server archive'])->initiate($s, "Server Archives $id", false);
    }

    public function collect(Backup $b, User $actor, LocalArchiveStorage $store, string $id, array $metadata): void
    {
        LocalArchiveStorage::check($b->disk === Backup::ADAPTER_WINGS && $b->is_successful);
        $url = app(GeneratesBackupDownloadLinks::class)->generate($b, $actor);
        self::validateDownload($b->server->node, $url);
        $response = (new Client)->get($url, ['stream' => true, 'allow_redirects' => false, 'decode_content' => false,
            'connect_timeout' => 15, 'read_timeout' => 60, 'timeout' => 3600]);
        LocalArchiveStorage::check($response->getStatusCode() === 200);
        $stream = $response->getBody();
        try {
            $dumps = isset($metadata['databaseDumps']) ? app(DatabaseBackupService::class)->dumps($b->server, $metadata['databaseDefinitions']) : [];
            $store->publish($id, $metadata, fn () => $stream->read(1048576), $b->bytes, $b->checksum, $dumps);
        } finally {
            $stream->close();
        }
    }

    public static function validateDownload(Node $node, string $url): void
    {
        CaptureChecks::transport($node);
        if (! str_starts_with($url, $node->getConnectionAddress().'/download/backup?token=')) {
            throw new OperationBlocked('The backup download link does not match the configured Wings node.');
        }
    }

    public function cleanup(Backup $b): void
    {
        if ($b->is_locked) {
            $b = app(TogglesBackupLocks::class)->toggle($b);
        }
        app(DeletesBackups::class)->delete($b);
    }
}
