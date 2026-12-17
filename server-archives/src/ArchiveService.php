<?php

namespace ServerArchives;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;

final class ArchiveService
{
    public function request(Server $server, int $actor, array $data): Operation
    {
        return DB::transaction(function () use ($server, $actor, $data) {
            $server = Server::whereKey($server->id)->lockForUpdate()->firstOrFail();
            abort_if(Operation::whereTarget($server->uuid)->whereIn('status', ['queued', 'running'])->exists(), 409);
            $a = Archive::create([
                'uuid' => (string) Str::uuid(), 'source' => $server->uuid, 'owner' => $server->owner_id,
                'scheduled' => $data['scheduled'] ?? false, 'original' => $server->name, 'egg' => $server->egg->name, 'name' => $data['name'],
                'description' => $data['description'] ?? null, 'status' => 'pending', 'protected' => $data['protected'] ?? true,
                'expires_at' => empty($data['days']) ? null : now()->addDays((int) $data['days']),
            ]);

            return $this->queue($a, $actor, $server->uuid, 'capture', [
                'databases' => $data['databases'] ?? false, 'delete' => $data['delete'] ?? false, 'stop' => $data['stop'] ?? false, 'restart' => $data['restart'] ?? false, 'ignore' => $data['ignore'] ?? [],
            ]);
        });
    }

    public function queue(Archive $a, int $actor, ?string $target, string $type, array $options): Operation
    {
        abort_if(in_array(config('queue.default'), ['sync', 'null'], true), 503, 'Configure an asynchronous Panel queue.');
        $op = Operation::create(['uuid' => (string) Str::uuid(), 'archive' => $a->uuid, 'target' => $target,
            'actor' => $actor, 'type' => $type, 'stage' => 'queued', 'status' => 'queued', 'options' => $options]);
        RunOperation::dispatch($op->uuid)->afterCommit();

        return $op;
    }
}
