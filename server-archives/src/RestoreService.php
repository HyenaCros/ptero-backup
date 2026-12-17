<?php

namespace ServerArchives;

use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Pterodactyl\Actions\Schedules\CreateScheduleTask;
use Pterodactyl\Contracts\Schedules\CreatesSchedules;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use ServerArchives\LocalArchiveStorage as Storage;

final class RestoreService
{
    public function run(Operation $op, Storage $store): void
    {
        $options = $op->options;
        $metadata = $store->metadata($op->archive);
        $tar = new TarReader;
        $max = ArchiveConfig::values()['max_expanded'];
        $op->stage('checking files');
        $bytes = $tar->walk($store->chunks($op->archive, 'files'), $max);
        if (isset($options['database_host_id'])) {
            Storage::check(! $op->target && isset($metadata['databaseDumps']) && $metadata['databaseDumps'] === count($metadata['databaseDefinitions']));
            foreach ($metadata['databaseDefinitions'] as $i => $definition) {
                foreach (app(DatabaseBackupService::class)->sql($store->chunks($op->archive, "database-$i")) as $chunk) {
                }
            }
        }
        if (! $op->target) {
            CaptureChecks::transport(Node::query()->findOrFail($options['node_id']));
            $input = array_replace(Arr::only($metadata['server'], [
                'name', 'description', 'image', 'startup', 'memory', 'swap', 'cpu', 'disk', 'threads', 'io',
                'oom_disabled', 'database_limit', 'allocation_limit', 'backup_limit',
            ]), $options);
            $input['environment'] = array_replace($metadata['environment'], $options['environment'] ?? []);
            $input['skip_scripts'] = true;
            $input['start_on_completion'] = false;
            $ids = [$input['allocation_id'], ...($input['allocation_additional'] ?? [])];
            Storage::check(Allocation::whereIn('id', $ids)->whereNull('server_id')->where('node_id', $options['node_id'])->count() === count($ids));
            Storage::check(! $input['disk'] || $bytes <= $input['disk'] * 1048576);
            $op->stage('provisioning');
            $server = app(CreatesServers::class)->create($input);
            $op->stage('waiting for installation', ['target' => $server->uuid]);
        } else {
            $server = Server::whereUuid($op->target)->firstOrFail();
        }
        for ($i = 0; ! $server->isInstalled() && $i < 90; $i++) {
            sleep(2);
            $server->refresh();
        }
        CaptureChecks::transport($server->node);
        Storage::check($server->status === null && ! $server->schedules()->where('is_active', true)->exists());
        Storage::check(! $server->disk || $bytes <= $server->disk * 1048576);
        $daemon = Daemon::server($server);
        $op->stage('stopping destination');
        RunOperation::stop($server);
        $files = $daemon->files();
        Storage::check($files->getDirectory('/') === []);
        $connection = DaemonConnection::forNode($server->node);
        $op->stage('writing files');
        $tar->walk($store->chunks($op->archive, 'files'), $max,
            function ($path, $directory, $size, $mode, $pull) use ($server, $connection, $files) {
                if ($directory) {
                    $files->createDirectory(basename($path), dirname('/'.$path));

                    return;
                }
                $body = $size ? new PumpStream($pull, ['size' => $size]) : '';
                $response = $connection->request('POST', "/api/servers/{$server->uuid}/files/write", [
                    'query' => ['file' => '/'.$path], 'body' => $body, 'timeout' => 1800, 'allow_redirects' => false,
                ]);
                Storage::check($response->status() === 204);
                $files->chmodFiles('/', [['file' => $path, 'mode' => decoct($mode)]]);
            });
        Storage::check(($daemon->details()['state'] ?? null) === 'offline');
        if (isset($options['database_host_id'])) {
            app(DatabaseBackupService::class)->restore($op, $store, $server, $metadata);
        }
        if (! empty($options['schedules']) && empty($options['target'])) {
            $op->stage('restoring disabled schedules');
            $this->schedules($server, $metadata['schedules']);
        }
    }

    private function schedules(Server $server, array $schedules): void
    {
        DB::transaction(function () use ($server, $schedules) {
            foreach ($schedules as $record) {
                $settings = $record['settings'];
                $input = ['name' => $settings['name'], 'is_active' => false, 'only_when_online' => $settings['only_when_online']];
                foreach (['minute', 'hour', 'day_of_month', 'month', 'day_of_week'] as $name) {
                    $input[$name] = $settings['cron_'.$name];
                }
                $schedule = app(CreatesSchedules::class)->create($server, $input);
                Storage::check(! $schedule->is_active && count($record['tasks']) <= config('pterodactyl.client_features.schedules.per_schedule_task_limit'));
                foreach ($record['tasks'] as $task) {
                    // The Panel task action logs the payload, which may contain credentials.
                    $validated = Validator::validate($task,
                        CreateScheduleTask::rules($task['action'] === 'power'));
                    Storage::check($task['action'] !== 'backup' || $server->backup_limit > 0);
                    $schedule->tasks()->create($validated);
                }
            }
        });
    }
}
