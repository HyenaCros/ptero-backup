<?php

namespace ServerArchives;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;

final class CheckCapture extends Command
{
    protected $signature = 'server-archives:check-capture {uuid : Full server UUID}';

    protected $description = 'Check the worker, native quota and Wings power state without starting a backup';

    public function handle(): int
    {
        $uuid = $this->argument('uuid');
        $server = Str::isUuid($uuid) ? Server::query()->without('allocation')->where('uuid', $uuid)->first() : null;
        if (! $server) {
            $this->error('No server found. Supply the full server UUID.');

            return self::FAILURE;
        }
        $failed = false;
        if ($server->status !== null) {
            $this->error('The server is not ready. Check its status in the Panel.');
            $failed = true;
        }
        foreach (ArchiveConfig::diagnostics(false)['errors'] as $message) {
            $this->error($message);
            $failed = true;
        }
        try {
            $this->info(CaptureChecks::quota($server));
        } catch (OperationBlocked $e) {
            $this->error($e->getMessage());
            $failed = true;
        }
        try {
            CaptureChecks::transport($server->node);
            $this->info('Wings over '.strtoupper($server->node->scheme).' reports '.CaptureChecks::power($server).'.');
        } catch (OperationBlocked $e) {
            $this->error($e->getMessage());
            $failed = true;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
