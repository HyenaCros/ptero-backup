<?php

namespace ServerArchives;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use ServerArchives\LocalArchiveStorage as Storage;
use Throwable;

final class RunOperation implements ShouldQueue
{
    use Queueable;

    public int $timeout = 7200;

    public int $tries = 3;

    public function __construct(public string $id)
    {
        $this->onQueue('low');
    }

    public static function stop(Server $s): void
    {
        $daemon = Daemon::server($s);
        $state = $daemon->details()['state'] ?? '';
        Storage::check(in_array($state, ['offline', 'running', 'stopping'], true));
        if ($state === 'running') {
            $daemon->power('stop');
        }
        for ($i = 0; $i < 90; $i++) {
            if (($daemon->details()['state'] ?? null) === 'offline') {
                return;
            }
            sleep(2);
        }
        throw new \RuntimeException('Stop timed out');
    }

    public function handle(): void
    {
        $op = Operation::find($this->id);
        if (! $op || $op->status !== 'queued') {
            return;
        }
        $archive = Archive::findOrFail($op->archive);
        try {
            $store = new Storage;
            $lock = fopen($store->path($op->target ?: $archive->source).'.lock', 'c');
            $read = fopen($store->path($archive->uuid).'.use', 'c');
            if (! flock($lock, LOCK_EX | LOCK_NB) || ! flock($read, LOCK_SH | LOCK_NB)) {
                return;
            }
            if (! Operation::whereKey($this->id)->whereStatus('queued')->update(['status' => 'running'])) {
                return;
            }
            $op->refresh()->increment('attempts');
            $actor = User::findOrFail($op->actor);
            if ($op->type === 'capture') {
                try {
                    $this->capture($op, $archive, $actor, $store);
                } catch (Throwable $failure) {
                    if ($op->restart) {
                        try {
                            $s = Server::whereUuid($archive->source)->firstOrFail();
                            if ($actor->can('control.start', $s) && $actor->can('ext.server-archives.create', $s)
                                && $s->status === null && (Daemon::server($s)->details()['state'] ?? '') === 'offline') {
                                Daemon::server($s)->power('start');
                                $op->update(['restart' => false]);
                            }
                        } catch (Throwable) {
                            $op->stage('manual power check required');
                        }
                    }
                    throw $failure;
                }
            } else {
                Storage::check($actor->root_admin && $archive->refresh()->status === 'complete');
                app(RestoreService::class)->run($op, $store);
            }
            $op->stage('finished', ['status' => 'complete', 'error' => null]);
        } catch (Throwable $e) {
            if ($op->type === 'capture' && $archive->refresh()->status !== 'complete') {
                $archive->update(['status' => 'failed']);
            }
            $op->update(['status' => 'failed', 'error' => $e instanceof OperationBlocked
                ? $e->getMessage()
                : 'Failed during '.$op->stage.' ('.class_basename($e).'). Inspect power state and temporary backup before retry.']);
        } finally {
            if (isset($read) && is_resource($read)) {
                fclose($read);
            }
            if (isset($lock) && is_resource($lock)) {
                fclose($lock);
            }
        }
    }

    private function capture(Operation $op, Archive $a, User $actor, Storage $store): void
    {
        $native = app(NativeBackupService::class);
        $s = Server::whereUuid($a->source)->firstOrFail();
        Storage::check($actor->can('ext.server-archives.create', $s) && $s->status === null && $s->owner_id == $a->owner);
        $options = $op->options;
        $op->stage('checking Wings connection settings');
        CaptureChecks::transport($s->node, ! empty($options['delete']));
        $daemon = Daemon::server($s);
        if (! empty($options['delete'])) {
            Storage::check($actor->root_admin && ! $op->backup && $options['stop'] && ! $options['restart'] && ! $options['ignore']);
            $this->checkDeletion($s, $a);
        }
        if (! $op->backup) {
            $op->stage('checking archive free space');
            CaptureChecks::space(@disk_free_space($store->root));
            $op->stage('checking native backup quota');
            CaptureChecks::quota($s);
            $op->stage('reading Wings power state');
            $state = CaptureChecks::power($s);
            if ($options['stop'] && $state === 'running') {
                if (! $actor->can('control.stop', $s) || ($options['restart'] && ! $actor->can('control.start', $s))) {
                    throw new OperationBlocked('Your account lacks the power permissions required by the selected stop and restart options.');
                }
                $op->stage('stopping', ['restart' => $options['restart']]);
                self::stop($s);
            }
            $op->stage('collecting metadata');
            $options['metadata'] = app(ServerMetadataService::class)->capture($s->refresh());
            $op->update(['options' => $options]);
            $op->stage('requesting native backup');
            $b = $native->begin($s, $a->uuid, $options['ignore']);
            $op->stage('waiting for Wings', ['backup' => $b->uuid]);
        }
        $b = $s->backups()->whereUuid($op->backup)->firstOrFail();
        for ($i = 0; ! $b->completed_at && $i < 600; $i++) {
            sleep(min(5, 1 << min(3, $i)));
            $b->refresh();
        }
        Storage::check((bool) $b->is_successful);
        if (! is_dir($store->path($a->uuid))) {
            $op->stage('collecting metadata');
            $metadata = $options['metadata'];
            if (! empty($options['databases'])) {
                Storage::check($actor->root_admin);
                $metadata['databaseDumps'] = count($metadata['databaseDefinitions']);
            }
            $metadata['exclusions'] = $options['ignore'];
            $metadata['label'] = $a->only(['name', 'description']);
            $op->stage('streaming and verifying');
            $native->collect($b, $actor, $store, $a->uuid, $metadata);
        }
        $op->stage('checking archive');
        $meta = $store->metadata($a->uuid);
        for ($i = 0; $i < ($meta['databaseDumps'] ?? 0); $i++) {
            foreach (app(DatabaseBackupService::class)->sql($store->chunks($a->uuid, "database-$i")) as $chunk) {
            }
        }
        foreach ($store->chunks($a->uuid, 'files') as $chunk) {
        }
        $a->indexManifest($store->manifest($a->uuid));
        if ($op->restart) {
            $op->stage('restarting');
            Storage::check($actor->can('control.start', $s));
            if (($daemon->details()['state'] ?? '') === 'offline') {
                $daemon->power('start');
            }
            $op->update(['restart' => false]);
        }
        unset($options['metadata']);
        $op->update(['options' => $options]);
        $op->stage('cleaning native backup');
        if (! empty($options['delete'])) {
            (new TarReader)->walk($store->chunks($a->uuid, 'files'), ArchiveConfig::values()['max_expanded']);
        }
        $native->cleanup($b);
        if (! empty($options['delete'])) {
            $op->stage('verifying recovery before deletion');
            $metadata = $store->metadata($a->uuid);
            Storage::check($metadata['source'] === $s->uuid && ! $metadata['exclusions'] && ! $metadata['databaseDefinitions'] && ! $metadata['mounts']);
            $op->stage('deleting verified source');
            $this->checkDeletion($s->refresh(), $a->refresh());
            Storage::check($a->status === 'complete' && $actor->refresh()->root_admin && ($daemon->details()['state'] ?? '') === 'offline');
            Storage::check(! Operation::whereArchive($a->uuid)->where('uuid', '!=', $op->uuid)->whereIn('status', ['queued', 'running'])->exists());
            DeleteGuard::afterVerification($s);
        }
    }

    private function checkDeletion(Server $s, Archive $a): void
    {
        Storage::check(ArchiveConfig::values()['allow_delete'] && $a->protected && ! $a->expires_at
            && $s->uuid === $a->source && $s->owner_id == $a->owner && $s->status === null
            && ! $s->databases()->exists() && ! $s->mounts()->exists() && ! $s->transfer()->exists()
            && ! $s->schedules()->where('is_active', true)->exists());
    }
}
